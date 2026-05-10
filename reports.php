<?php
// reports.php
session_start();
require_once 'db.php';

// Check if user is logged in (Admin only for reports)
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Admin') {
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
    header('Location: index.php');
    exit();
}

$user_id = $_SESSION['user_id'];

// --- BULLETPROOF AUDIT LOG HELPER ---
function recordAuditLog($conn, $asset_id, $action, $user_id, $notes = '') {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr($_SERVER['REMOTE_ADDR'], 0, 45) : 'UNKNOWN';
    $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : 'UNKNOWN';
    $user_id_int = (int)$user_id;
    $asset_id_val = (!empty($asset_id) && $asset_id > 0) ? (int)$asset_id : null;
    
    $log_stmt = $conn->prepare("INSERT INTO AssetAuditLog (AssetID, Action, ChangedBy, IPAddress, UserAgent, Notes) VALUES (?, ?, ?, ?, ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param("isisss", $asset_id_val, $action, $user_id_int, $ip, $user_agent, $notes);
        $log_stmt->execute();
        $log_stmt->close();
    }
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// Handle Dropdown Data
if ($action === 'get_dropdowns') {
    $categories = $conn->query("SELECT CategoryID, CategoryName FROM AssetCategories ORDER BY CategoryName")->fetch_all(MYSQLI_ASSOC);
    $location_types = $conn->query("SELECT DISTINCT LocationType FROM AssetLocations WHERE LocationType IS NOT NULL AND LocationType != '' ORDER BY LocationType")->fetch_all(MYSQLI_ASSOC);
    
    // Get all locations initially (will be filtered by JS based on location type)
    $locations = $conn->query("SELECT LocationID, LocationName, LocationType FROM AssetLocations ORDER BY LocationName")->fetch_all(MYSQLI_ASSOC);
    $suppliers = $conn->query("SELECT SupplierID, SupplierName FROM AssetSuppliers ORDER BY SupplierName")->fetch_all(MYSQLI_ASSOC);
    
    header('Content-Type: application/json');
    echo json_encode([
        'categories' => $categories, 
        'locations' => $locations, 
        'suppliers' => $suppliers,
        'location_types' => $location_types
    ]);
    exit();
}

// Build Query Function (Shared by Generate and Export)
function buildReportQuery($conn, $report_type, $filters) {
    $where = ["1=1"];
    $params = [];
    $types = "";

    // Extract filters
    $start_date = $filters['start_date'] ?? '';
    $end_date = $filters['end_date'] ?? '';
    $status = $filters['status'] ?? '';
    
    // Inventory specific
    $category_id = $filters['category_id'] ?? '';
    $location_id = $filters['location_id'] ?? '';
    $location_type = $filters['location_type'] ?? '';
    $supplier_id = $filters['supplier_id'] ?? '';
    $condition = $filters['condition'] ?? '';
    $min_price = $filters['min_price'] ?? '';
    $max_price = $filters['max_price'] ?? '';

    // Maint/Audit specific
    $maint_type = $filters['maint_type'] ?? '';
    $audit_action = $filters['audit_action'] ?? '';

    $sql = "";

    switch ($report_type) {
        case 'inventory':
            $where[] = "a.IsActive = 1";
            if (!empty($category_id)) { $where[] = "a.CategoryID = ?"; $params[] = $category_id; $types .= "i"; }
            if (!empty($location_id)) { $where[] = "a.LocationID = ?"; $params[] = $location_id; $types .= "i"; }
            if (!empty($location_type)) { 
                $where[] = "l.LocationType = ?"; 
                $params[] = $location_type; 
                $types .= "s"; 
            }
            if (!empty($supplier_id)) { $where[] = "a.SupplierID = ?"; $params[] = $supplier_id; $types .= "i"; }
            if (!empty($status)) { $where[] = "a.Status = ?"; $params[] = $status; $types .= "s"; }
            if (!empty($condition)) { $where[] = "a.Condition = ?"; $params[] = $condition; $types .= "s"; }
            if (!empty($start_date)) { $where[] = "a.PurchaseDate >= ?"; $params[] = $start_date; $types .= "s"; }
            if (!empty($end_date)) { $where[] = "a.PurchaseDate <= ?"; $params[] = $end_date; $types .= "s"; }
            if ($min_price !== '') { $where[] = "a.PurchasePrice >= ?"; $params[] = $min_price; $types .= "d"; }
            if ($max_price !== '') { $where[] = "a.PurchasePrice <= ?"; $params[] = $max_price; $types .= "d"; }
            
            $whereClause = implode(" AND ", $where);
            $sql = "SELECT a.AssetTag, a.AssetName, a.AssetPhoto, a.ImagePath, a.SerialNumber, c.CategoryName, l.LocationName, l.LocationType, s.SupplierName,
                           a.PurchaseDate, a.PurchasePrice, a.CurrentValue, a.Status, a.Condition 
                    FROM Assets a 
                    LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID 
                    LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID 
                    LEFT JOIN AssetSuppliers s ON a.SupplierID = s.SupplierID
                    WHERE $whereClause 
                    ORDER BY a.CategoryID, a.AssetName";
            break;

        case 'assignments':
            if (!empty($status)) { $where[] = "aa.Status = ?"; $params[] = $status; $types .= "s"; }
            if (!empty($start_date)) { $where[] = "DATE(aa.AssignedDate) >= ?"; $params[] = $start_date; $types .= "s"; }
            if (!empty($end_date)) { $where[] = "DATE(aa.AssignedDate) <= ?"; $params[] = $end_date; $types .= "s"; }
            if (!empty($location_type)) { 
                $where[] = "l.LocationType = ?"; 
                $params[] = $location_type; 
                $types .= "s"; 
            }
            if (!empty($location_id)) { 
                $where[] = "l.LocationID = ?"; 
                $params[] = $location_id; 
                $types .= "i"; 
            }
            
            $whereClause = implode(" AND ", $where);
            $sql = "SELECT aa.AssignmentID, a.AssetTag, a.AssetName, a.AssetPhoto, a.ImagePath, c.CategoryName, l.LocationName, l.LocationType,
                           COALESCE(u.FullName, u.Username) as AssignedTo, 
                           aa.AssignedDate, aa.ExpectedReturnDate, aa.ActualReturnDate, aa.Status, aa.Purpose 
                    FROM AssetAssignments aa 
                    JOIN Assets a ON aa.AssetID = a.AssetID 
                    LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID
                    LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
                    LEFT JOIN Users u ON aa.AssignedTo = u.UserID 
                    WHERE $whereClause 
                    ORDER BY aa.AssignedDate DESC";
            break;

        case 'maintenance':
            if (!empty($status)) { $where[] = "m.Status = ?"; $params[] = $status; $types .= "s"; }
            if (!empty($maint_type)) { $where[] = "m.MaintenanceType = ?"; $params[] = $maint_type; $types .= "s"; }
            if (!empty($start_date)) { $where[] = "m.MaintenanceDate >= ?"; $params[] = $start_date; $types .= "s"; }
            if (!empty($end_date)) { $where[] = "m.MaintenanceDate <= ?"; $params[] = $end_date; $types .= "s"; }
            if (!empty($location_type)) { 
                $where[] = "l.LocationType = ?"; 
                $params[] = $location_type; 
                $types .= "s"; 
            }
            if (!empty($location_id)) { 
                $where[] = "l.LocationID = ?"; 
                $params[] = $location_id; 
                $types .= "i"; 
            }
            
            $whereClause = implode(" AND ", $where);
            $sql = "SELECT m.MaintenanceID, a.AssetTag, a.AssetName, a.AssetPhoto, a.ImagePath, l.LocationName, l.LocationType,
                           m.MaintenanceType, m.MaintenanceDate, m.PerformedBy, m.Status, m.Description, m.Cost 
                    FROM AssetMaintenance m 
                    JOIN Assets a ON m.AssetID = a.AssetID 
                    LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
                    WHERE $whereClause 
                    ORDER BY m.MaintenanceDate DESC";
            break;

        case 'incidents':
            if (!empty($status)) { $where[] = "i.Status = ?"; $params[] = $status; $types .= "s"; }
            if (!empty($start_date)) { $where[] = "DATE(i.ReportDate) >= ?"; $params[] = $start_date; $types .= "s"; }
            if (!empty($end_date)) { $where[] = "DATE(i.ReportDate) <= ?"; $params[] = $end_date; $types .= "s"; }
            if (!empty($location_type)) { 
                $where[] = "l.LocationType = ?"; 
                $params[] = $location_type; 
                $types .= "s"; 
            }
            if (!empty($location_id)) { 
                $where[] = "l.LocationID = ?"; 
                $params[] = $location_id; 
                $types .= "i"; 
            }
            
            $whereClause = implode(" AND ", $where);
            $sql = "SELECT i.IncidentID, a.AssetTag, a.AssetName, a.AssetPhoto, a.ImagePath, i.IncidentType, i.Status, i.Description, l.LocationName, l.LocationType,
                           COALESCE(u.FullName, u.Username) as ReportedBy, i.ReportDate 
                    FROM AssetIncidents i 
                    JOIN Assets a ON i.AssetID = a.AssetID 
                    LEFT JOIN Users u ON i.ReportedBy = u.UserID
                    LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
                    WHERE $whereClause 
                    ORDER BY i.ReportDate DESC";
            break;
            
        case 'audit':
            if (!empty($audit_action)) { $where[] = "al.Action = ?"; $params[] = $audit_action; $types .= "s"; }
            if (!empty($start_date)) { $where[] = "DATE(al.ActionDate) >= ?"; $params[] = $start_date; $types .= "s"; }
            if (!empty($end_date)) { $where[] = "DATE(al.ActionDate) <= ?"; $params[] = $end_date; $types .= "s"; }
            if (!empty($location_type)) { 
                $where[] = "l.LocationType = ?"; 
                $params[] = $location_type; 
                $types .= "s"; 
            }
            if (!empty($location_id)) { 
                $where[] = "l.LocationID = ?"; 
                $params[] = $location_id; 
                $types .= "i"; 
            }
            
            $whereClause = implode(" AND ", $where);
            $sql = "SELECT al.LogID, a.AssetTag, a.AssetName, a.AssetPhoto, a.ImagePath, al.Action, al.ActionDate, 
                           al.IPAddress, al.Notes, COALESCE(u.FullName, u.Username) as ChangedBy, l.LocationName, l.LocationType
                    FROM AssetAuditLog al 
                    LEFT JOIN Assets a ON al.AssetID = a.AssetID 
                    LEFT JOIN Users u ON al.ChangedBy = u.UserID
                    LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
                    WHERE $whereClause 
                    ORDER BY al.ActionDate DESC";
            break;
    }

    $stmt = $conn->prepare($sql);
    if (!empty($params) && $stmt) {
        $stmt->bind_param($types, ...$params);
    }
    return $stmt;
}

// Handle Report Generation (JSON)
if ($action === 'generate') {
    $report_type = $_GET['report_type'] ?? 'inventory';
    
    // Validate date requirements on server side too
    $start_date = $_GET['start_date'] ?? '';
    $end_date = $_GET['end_date'] ?? '';
    
    if (empty($start_date) || empty($end_date)) {
        echo json_encode(['success' => false, 'message' => 'Start Date and End Date are required for all reports.']);
        exit();
    }
    
    $stmt = buildReportQuery($conn, $report_type, $_GET);
    
    if (!$stmt) {
        echo json_encode(['success' => false, 'message' => 'Invalid report parameters.']);
        exit();
    }

    $stmt->execute();
    $result = $stmt->get_result();
    
    $data = [];
    $summary = [
        'total_records' => 0, 
        'total_current_value' => 0, 
        'total_purchase_value' => 0, 
        'total_cost' => 0
    ];

    while ($row = $result->fetch_assoc()) {
        $data[] = $row;
        $summary['total_records']++;
        if ($report_type === 'inventory') {
            $summary['total_current_value'] += floatval($row['CurrentValue']);
            $summary['total_purchase_value'] += floatval($row['PurchasePrice']);
        }
        if ($report_type === 'maintenance') {
            $summary['total_cost'] += floatval($row['Cost'] ?? 0);
        }
    }
    
    // Log report generation
    recordAuditLog($conn, null, 'VIEW', $user_id, "Generated comprehensive '$report_type' report. Rows found: " . $summary['total_records']);

    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'data' => $data, 'summary' => $summary, 'type' => $report_type]);
    exit();
}

// Handle CSV Export
if ($action === 'export') {
    $report_type = $_GET['report_type'] ?? 'inventory';
    
    // Validate date requirements on server side for export too
    $start_date = $_GET['start_date'] ?? '';
    $end_date = $_GET['end_date'] ?? '';
    
    if (empty($start_date) || empty($end_date)) {
        $_SESSION['error_message'] = 'Start Date and End Date are required for exporting reports.';
        header('Location: reports.php');
        exit();
    }
    
    $stmt = buildReportQuery($conn, $report_type, $_GET);
    
    if($stmt) {
        $stmt->execute();
        $result = $stmt->get_result();

        // Log report export
        recordAuditLog($conn, null, 'VIEW', $user_id, "Exported comprehensive '$report_type' report to CSV.");

        while (ob_get_level()) ob_end_clean();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=AssetFlow_' . ucfirst($report_type) . '_Report_' . date('Y-m-d') . '.csv');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        $output = fopen('php://output', 'w');

        // Headers based on report type
        if ($report_type === 'inventory') {
            fputcsv($output, ['Asset Tag', 'Asset Name', 'Serial Number', 'Category', 'Location', 'Location Type', 'Supplier', 'Purchase Date', 'Purchase Price', 'Current Value', 'Status', 'Condition']);
        } elseif ($report_type === 'assignments') {
            fputcsv($output, ['Assignment ID', 'Asset Tag', 'Asset Name', 'Category', 'Location', 'Location Type', 'Assigned To', 'Assigned Date', 'Expected Return', 'Actual Return', 'Status', 'Purpose']);
        } elseif ($report_type === 'maintenance') {
            fputcsv($output, ['Maintenance ID', 'Asset Tag', 'Asset Name', 'Location', 'Location Type', 'Type', 'Service Date', 'Performed By', 'Status', 'Summary', 'Cost']);
        } elseif ($report_type === 'incidents') {
            fputcsv($output, ['Incident ID', 'Asset Tag', 'Asset Name', 'Location', 'Location Type', 'Incident Type', 'Status', 'Description', 'Reported By', 'Report Date']);
        } elseif ($report_type === 'audit') {
            fputcsv($output, ['Log ID', 'Action Date', 'User', 'Action', 'Asset Tag', 'Asset Name', 'Location', 'Location Type', 'IP Address', 'Notes']);
        }

        while ($row = $result->fetch_assoc()) {
            // Strip out image paths
            unset($row['AssetPhoto']);
            unset($row['ImagePath']);
            fputcsv($output, $row);
        }
        fclose($output);
    }
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Comprehensive Reports - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7;
            --brand-blue-light: #e0f2fe; --success: #10b981; --warning: #f59e0b; --danger: #ef4444;
            --purple: #8b5cf6;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; transition: all 0.3s ease; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        /* TABS */
        .tabs-container { display: flex; gap: 0.5rem; margin-bottom: 1.5rem; overflow-x: auto; padding-bottom: 0.5rem; }
        .tab-btn { background: var(--card-bg); border: 1px solid var(--border-color); color: var(--text-secondary); padding: 0.75rem 1.25rem; border-radius: 0.5rem; font-weight: 600; font-size: 0.95rem; cursor: pointer; transition: 0.2s; white-space: nowrap; display: flex; align-items: center; gap: 0.5rem; }
        .tab-btn:hover { border-color: var(--brand-blue-light); color: var(--brand-blue); }
        .tab-btn.active { background: var(--brand-blue); border-color: var(--brand-blue); color: #fff; box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }

        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; }
        
        .filter-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.25rem; margin-bottom: 1.5rem; }
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-size: 0.8rem; font-weight: 600; margin-bottom: 0.4rem; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.05em; }
        .form-group select, .form-group input { padding: 0.65rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); outline: none; transition: 0.2s; background: #fff;}
        .form-group select { cursor: pointer; appearance: none; background: #fff url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e") no-repeat right 0.75rem center / 1em; }
        .form-group select:focus, .form-group input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }
        
        /* Required field styling */
        .form-group input:required {
            border-left: 3px solid var(--brand-blue);
        }
        .form-group label:has(+ input:required)::after,
        .form-group label:has(+ select:required)::after {
            content: " *";
            color: #ef4444;
            font-weight: bold;
        }

        .action-row { display: flex; justify-content: flex-end; gap: 1rem; border-top: 1px solid var(--border-color); padding-top: 1.25rem; }
        .btn { border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; font-size: 0.95rem; }
        .btn-generate { background: var(--brand-blue); color: white; }
        .btn-generate:hover:not(:disabled) { background: var(--brand-blue-hover); }
        .btn-export { background: #10b981; color: white; }
        .btn-export:hover:not(:disabled) { background: #059669; }
        .btn:disabled { opacity: 0.6; cursor: not-allowed; }

        /* Summary Cards */
        .summary-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1.5rem; margin-bottom: 2rem; }
        .stat-card { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); display: flex; align-items: center; gap: 1.25rem; box-shadow: 0 1px 3px rgba(0,0,0,0.05); }
        .stat-icon { width: 54px; height: 54px; border-radius: 0.75rem; display: flex; align-items: center; justify-content: center; font-size: 1.5rem; flex-shrink: 0; }
        .stat-info h3 { font-size: 0.85rem; color: var(--text-secondary); font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 0.25rem; }
        .stat-value { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 400px; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.05em; }
        tr:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.35rem 0.75rem; border-radius: 2rem; font-size: 0.75rem; font-weight: 600; display: inline-block; background: #f8fafc; border: 1px solid var(--border-color); }
        .status-available { color: #059669; border-color: #a7f3d0; background: #ecfdf5; }
        .status-assigned { color: #0284c7; border-color: #bae6fd; background: #f0f9ff; }
        .status-maintenance { color: #d97706; border-color: #fde68a; background: #fffbeb; }
        .status-danger { color: #dc2626; border-color: #fca5a5; background: #fef2f2; }
        
        .action-badge { padding: 0.3rem 0.7rem; border-radius: 0.375rem; font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;}
        .bg-create { background: #dcfce7; color: #16a34a; border: 1px solid #bbf7d0;}
        .bg-update { background: #e0f2fe; color: #0284c7; border: 1px solid #bae6fd;}
        .bg-delete { background: #fee2e2; color: #dc2626; border: 1px solid #fecaca;}
        .bg-view { background: #f1f5f9; color: #64748b; border: 1px solid #e2e8f0;}
        .bg-assign { background: #fef3c7; color: #d97706; border: 1px solid #fde68a;}

        .loading-container { display: flex; flex-direction: column; align-items: center; justify-content: center; height: 300px; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }
        
        .empty-state { text-align: center; padding: 5rem 2rem; color: var(--text-secondary); }
        .empty-state i { font-size: 4rem; color: #cbd5e1; margin-bottom: 1rem; }

        @keyframes slideIn {
            from { transform: translateX(100%); opacity: 0; }
            to { transform: translateX(0); opacity: 1; }
        }

        .date-requirement-note {
            font-size: 0.75rem;
            color: #64748b;
            margin-top: 0.5rem;
            display: flex;
            align-items: center;
            gap: 0.5rem;
            padding: 0.5rem;
            background: #f0f9ff;
            border-radius: 0.5rem;
            border-left: 3px solid var(--brand-blue);
        }

        @media (max-width: 768px) { .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-chart-pie" style="color: var(--brand-blue); margin-right: 8px;"></i> Comprehensive Reports</h1>
                <p>Generate, analyze, and export deep organizational insights.</p>
            </div>
        </div>

        <div class="tabs-container">
            <button type="button" class="tab-btn active" onclick="switchReportTab('inventory')"><i class="fas fa-laptop"></i> Inventory & Financials</button>
            <button type="button" class="tab-btn" onclick="switchReportTab('assignments')"><i class="fas fa-people-carry"></i> Assignments</button>
            <button type="button" class="tab-btn" onclick="switchReportTab('maintenance')"><i class="fas fa-tools"></i> Maintenance</button>
            <button type="button" class="tab-btn" onclick="switchReportTab('incidents')"><i class="fas fa-exclamation-triangle"></i> Incidents</button>
            <button type="button" class="tab-btn" onclick="switchReportTab('audit')"><i class="fas fa-history"></i> System Audit Log</button>
        </div>

        <div class="controls-card">
            <form id="report-form">
                <input type="hidden" id="report_type" name="report_type" value="inventory">
                
                <div class="filter-grid">
                    <div class="form-group">
                        <label id="date_start_label">Date Range (From) <span style="color: #ef4444;">*</span></label>
                        <input type="date" id="start_date" name="start_date" required>
                    </div>
                    <div class="form-group">
                        <label id="date_end_label">Date Range (To) <span style="color: #ef4444;">*</span></label>
                        <input type="date" id="end_date" name="end_date" required>
                    </div>

                    <div class="form-group filter-status">
                        <label id="status_label">Status Filter</label>
                        <select id="status" name="status"></select>
                    </div>

                    <div class="form-group filter-inv">
                        <label>Category</label>
                        <select id="category_id" name="category_id"><option value="">All Categories</option></select>
                    </div>
                    
                    <!-- Location Type Filter -->
                    <div class="form-group" id="location_type_group">
                        <label>Location Type</label>
                        <select id="location_type" name="location_type">
                            <option value="">All Location Types</option>
                        </select>
                    </div>
                    
                    <!-- Location Filter - Will be dynamically updated based on Location Type -->
                    <div class="form-group filter-inv" id="location_group">
                        <label>Location</label>
                        <select id="location_id" name="location_id">
                            <option value="">All Locations</option>
                        </select>
                    </div>
                    <div class="form-group filter-inv">
                        <label>Supplier</label>
                        <select id="supplier_id" name="supplier_id"><option value="">All Suppliers</option></select>
                    </div>
                    <div class="form-group filter-inv">
                        <label>Condition</label>
                        <select name="condition">
                            <option value="">All Conditions</option>
                            <option value="New">New</option>
                            <option value="Excellent">Excellent</option>
                            <option value="Good">Good</option>
                            <option value="Fair">Fair</option>
                            <option value="Poor">Poor</option>
                            <option value="Damaged">Damaged</option>
                            <option value="For Repair">For Repair</option>
                        </select>
                    </div>
                    <div class="form-group filter-inv">
                        <label>Min Price (₱)</label>
                        <input type="number" step="0.01" name="min_price" placeholder="0.00">
                    </div>
                    <div class="form-group filter-inv">
                        <label>Max Price (₱)</label>
                        <input type="number" step="0.01" name="max_price" placeholder="999999.00">
                    </div>

                    <div class="form-group filter-maint" style="display:none;">
                        <label>Maintenance Type</label>
                        <select name="maint_type">
                            <option value="">All Types</option>
                            <option value="Preventive">Preventive</option>
                            <option value="Corrective">Corrective</option>
                            <option value="Emergency">Emergency</option>
                            <option value="Routine">Routine</option>
                        </select>
                    </div>

                    <div class="form-group filter-audit" style="display:none;">
                        <label>Action Type</label>
                        <select name="audit_action">
                            <option value="">All Actions</option>
                            <option value="CREATE">CREATE</option>
                            <option value="UPDATE">UPDATE</option>
                            <option value="DELETE">DELETE</option>
                            <option value="ASSIGN">ASSIGN / TRANSFER</option>
                            <option value="VIEW">VIEW</option>
                        </select>
                    </div>
                </div>
                
                <div class="action-row">
                    <button type="button" class="btn btn-export" id="btn-export" onclick="exportCSV()" disabled><i class="fas fa-file-csv"></i> Export Data</button>
                    <button type="submit" class="btn btn-generate" id="btn-generate"><i class="fas fa-bolt"></i> Generate Report</button>
                </div>
            </form>
        </div>

        <div class="summary-grid" id="summary-container" style="display: none;">
            <div class="stat-card">
                <div class="stat-icon" style="background: var(--brand-blue-light); color: var(--brand-blue);"><i class="fas fa-list-ol"></i></div>
                <div class="stat-info">
                    <h3>Total Rows Found</h3>
                    <div class="stat-value" id="sum_records">0</div>
                </div>
            </div>
            
            <div class="stat-card" id="card_purchase_value" style="display: none;">
                <div class="stat-icon" style="background: #f3e8ff; color: var(--purple);"><i class="fas fa-tags"></i></div>
                <div class="stat-info">
                    <h3>Total Purchase Value</h3>
                    <div class="stat-value" id="sum_purchase_value">₱0.00</div>
                </div>
            </div>

            <div class="stat-card" id="card_current_value" style="display: none;">
                <div class="stat-icon" style="background: #dcfce7; color: #16a34a;"><i class="fas fa-chart-line"></i></div>
                <div class="stat-info">
                    <h3 id="sum_current_label">Total Current Value</h3>
                    <div class="stat-value" id="sum_current_value">₱0.00</div>
                </div>
            </div>
        </div>

        <div class="table-card">
            <div id="table-container">
                <div class="empty-state">
                    <i class="fas fa-filter"></i>
                    <h3>Ready to Generate</h3>
                    <p>Select your filters above and click "Generate Report".</p>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
    // Store all locations data for dynamic filtering
    let allLocationsData = [];
    
    // Toast notification system
    function showToast(message, type = 'error') {
        let toastContainer = document.getElementById('toast-container');
        if (!toastContainer) {
            toastContainer = document.createElement('div');
            toastContainer.id = 'toast-container';
            toastContainer.style.cssText = `
                position: fixed;
                top: 20px;
                right: 20px;
                z-index: 9999;
                display: flex;
                flex-direction: column;
                gap: 10px;
            `;
            document.body.appendChild(toastContainer);
        }
        
        const toast = document.createElement('div');
        const bgColor = type === 'error' ? '#ef4444' : '#10b981';
        toast.style.cssText = `
            background: ${bgColor};
            color: white;
            padding: 12px 20px;
            border-radius: 8px;
            font-size: 14px;
            font-weight: 500;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            animation: slideIn 0.3s ease;
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 300px;
            max-width: 450px;
        `;
        toast.innerHTML = `<i class="fas ${type === 'error' ? 'fa-exclamation-circle' : 'fa-check-circle'}"></i> ${message}`;
        
        toastContainer.appendChild(toast);
        
        setTimeout(() => {
            toast.style.opacity = '0';
            toast.style.transition = 'opacity 0.3s';
            setTimeout(() => {
                if (toastContainer.contains(toast)) {
                    toastContainer.removeChild(toast);
                }
            }, 300);
        }, 4000);
    }

    // Validate date requirements before any action
    function validateDateRequirements() {
        const reportType = document.getElementById('report_type').value;
        const startDate = document.getElementById('start_date').value;
        const endDate = document.getElementById('end_date').value;
        
        // For ALL report types, require both start and end dates
        if (!startDate || !endDate) {
            let errorMessage = '';
            
            if (!startDate && !endDate) {
                errorMessage = '⚠️ Please select both Start Date and End Date before generating the report.';
            } else if (!startDate) {
                errorMessage = '⚠️ Please select a Start Date before generating the report.';
            } else if (!endDate) {
                errorMessage = '⚠️ Please select an End Date before generating the report.';
            }
            
            showToast(errorMessage, 'error');
            return false;
        }
        
        // Validate that start date is not after end date
        if (new Date(startDate) > new Date(endDate)) {
            showToast('❌ Start Date cannot be later than End Date. Please correct the date range.', 'error');
            return false;
        }
        
        return true;
    }
    
    // NEW: Function to update location dropdown based on selected location type
    function updateLocationDropdownByType() {
        const selectedType = document.getElementById('location_type').value;
        const locationSelect = document.getElementById('location_id');
        
        // Clear current options
        locationSelect.innerHTML = '<option value="">All Locations</option>';
        
        if (selectedType === '') {
            // Show all locations
            allLocationsData.forEach(loc => {
                locationSelect.innerHTML += `<option value="${loc.LocationID}">${escapeHtml(loc.LocationName)}</option>`;
            });
        } else {
            // Filter locations by selected type
            const filteredLocations = allLocationsData.filter(loc => loc.LocationType === selectedType);
            
            if (filteredLocations.length === 0) {
                locationSelect.innerHTML += '<option value="" disabled>No locations found for this type</option>';
            } else {
                filteredLocations.forEach(loc => {
                    locationSelect.innerHTML += `<option value="${loc.LocationID}">${escapeHtml(loc.LocationName)}</option>`;
                });
            }
        }
    }

    // Load Dropdowns on Init
    document.addEventListener('DOMContentLoaded', () => {
        fetch('reports.php?action=get_dropdowns')
            .then(res => res.json())
            .then(data => {
                let catHtml = '<option value="">All Categories</option>';
                data.categories.forEach(c => { catHtml += `<option value="${c.CategoryID}">${escapeHtml(c.CategoryName)}</option>`; });
                document.getElementById('category_id').innerHTML = catHtml;

                // Store all locations data for dynamic filtering
                allLocationsData = data.locations;
                
                // Populate location dropdown initially with all locations
                let locHtml = '<option value="">All Locations</option>';
                data.locations.forEach(l => { 
                    locHtml += `<option value="${l.LocationID}">${escapeHtml(l.LocationName)}</option>`; 
                });
                document.getElementById('location_id').innerHTML = locHtml;

                let supHtml = '<option value="">All Suppliers</option>';
                data.suppliers.forEach(s => { supHtml += `<option value="${s.SupplierID}">${escapeHtml(s.SupplierName)}</option>`; });
                document.getElementById('supplier_id').innerHTML = supHtml;
                
                // Populate Location Type dropdown
                let locTypeHtml = '<option value="">All Location Types</option>';
                if (data.location_types && data.location_types.length > 0) {
                    data.location_types.forEach(lt => { 
                        locTypeHtml += `<option value="${escapeHtml(lt.LocationType)}">${escapeHtml(lt.LocationType)}</option>`; 
                    });
                }
                document.getElementById('location_type').innerHTML = locTypeHtml;
                
                // Add event listener to location type dropdown to update location dropdown
                document.getElementById('location_type').addEventListener('change', updateLocationDropdownByType);
            });
            
        updateDynamicFilters('inventory');
        
        // Add date requirement note
        addDateRequirementNote();
        
        // Set max date attribute to avoid future dates
        const today = new Date().toISOString().split('T')[0];
        document.getElementById('start_date').setAttribute('max', today);
        document.getElementById('end_date').setAttribute('max', today);
    });

    function addDateRequirementNote() {
        const controlsCard = document.querySelector('.controls-card');
        if (controlsCard && !document.querySelector('.date-requirement-note')) {
            const helpText = document.createElement('div');
            helpText.className = 'date-requirement-note';
            helpText.innerHTML = '<i class="fas fa-info-circle"></i> <strong>Note:</strong> Date range is required for all report types before generating or exporting. Please select both From and To dates.';
            controlsCard.appendChild(helpText);
        }
    }

    // Tab Switching Logic
    function switchReportTab(type) {
        document.querySelectorAll('.tab-btn').forEach(btn => btn.classList.remove('active'));
        event.currentTarget.classList.add('active');
        document.getElementById('report_type').value = type;
        updateDynamicFilters(type);
        
        // Reset table and summary
        document.getElementById('table-container').innerHTML = `<div class="empty-state"><i class="fas fa-filter"></i><h3>Ready to Generate</h3><p>Select your filters above and click "Generate Report".</p></div>`;
        document.getElementById('summary-container').style.display = 'none';
        document.getElementById('btn-export').disabled = true;
    }

    function updateDynamicFilters(type) {
        // Toggle Filter Group Visibility
        document.querySelectorAll('.filter-inv').forEach(el => el.style.display = type === 'inventory' ? 'flex' : 'none');
        document.querySelectorAll('.filter-maint').forEach(el => el.style.display = type === 'maintenance' ? 'flex' : 'none');
        document.querySelectorAll('.filter-audit').forEach(el => el.style.display = type === 'audit' ? 'flex' : 'none');
        document.querySelectorAll('.filter-status').forEach(el => el.style.display = type === 'audit' ? 'none' : 'flex');
        
        // Location Type group is always visible for all report types
        document.getElementById('location_type_group').style.display = 'flex';
        // Location group is visible for all types except audit? Keep visible for all for consistency
        document.getElementById('location_group').style.display = 'flex';

        const statusSelect = document.getElementById('status');
        const startLabel = document.getElementById('date_start_label');
        const endLabel = document.getElementById('date_end_label');
        let statusOptions = '<option value="">All Statuses</option>';

        if (type === 'inventory') {
            startLabel.innerHTML = "Purchase Date (From) <span style='color: #ef4444;'>*</span>";
            endLabel.innerHTML = "Purchase Date (To) <span style='color: #ef4444;'>*</span>";
            statusOptions += `
                <option value="Available">Available</option>
                <option value="Assigned">Assigned</option>
                <option value="Under Maintenance">Under Maintenance</option>
                <option value="Retired">Retired</option>
                <option value="Lost">Lost</option>
                <option value="Damaged">Damaged</option>
            `;
        } else if (type === 'assignments') {
            startLabel.innerHTML = "Checkout Date (From) <span style='color: #ef4444;'>*</span>";
            endLabel.innerHTML = "Checkout Date (To) <span style='color: #ef4444;'>*</span>";
            statusOptions += `
                <option value="Active">Active</option>
                <option value="Returned">Returned</option>
            `;
        } else if (type === 'maintenance') {
            startLabel.innerHTML = "Service Date (From) <span style='color: #ef4444;'>*</span>";
            endLabel.innerHTML = "Service Date (To) <span style='color: #ef4444;'>*</span>";
            statusOptions += `
                <option value="Scheduled">Scheduled</option>
                <option value="In Progress">In Progress</option>
                <option value="Completed">Completed</option>
                <option value="Cancelled">Cancelled</option>
            `;
        } else if (type === 'incidents') {
            startLabel.innerHTML = "Report Date (From) <span style='color: #ef4444;'>*</span>";
            endLabel.innerHTML = "Report Date (To) <span style='color: #ef4444;'>*</span>";
            statusOptions += `
                <option value="Pending">Pending</option>
                <option value="In Progress">In Progress</option>
                <option value="Resolved">Resolved</option>
                <option value="Cancelled">Cancelled</option>
            `;
        } else if (type === 'audit') {
            startLabel.innerHTML = "Action Date (From) <span style='color: #ef4444;'>*</span>";
            endLabel.innerHTML = "Action Date (To) <span style='color: #ef4444;'>*</span>";
        }
        
        if(type !== 'audit') statusSelect.innerHTML = statusOptions;
    }

    // Form submit handler with date validation
    document.getElementById('report-form').addEventListener('submit', function(e) {
        e.preventDefault();
        
        // Validate date requirements before proceeding
        if (!validateDateRequirements()) {
            return; // Stop if dates are not selected or invalid
        }
        
        const btn = document.getElementById('btn-generate');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Generating...';
        btn.disabled = true;
        document.getElementById('btn-export').disabled = true;

        const container = document.getElementById('table-container');
        container.innerHTML = '<div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Mining database...</p></div>';

        const formData = new FormData(this);
        const params = new URLSearchParams(formData).toString();

        fetch(`reports.php?action=generate&${params}`)
            .then(res => res.json())
            .then(response => {
                if (response.success) {
                    updateSummaryCards(response.summary, response.type);
                    renderTable(response.data, response.type);
                    document.getElementById('btn-export').disabled = false;
                    showToast(`✓ Report generated successfully! Found ${response.summary.total_records} records.`, 'success');
                } else {
                    container.innerHTML = `<div class="empty-state"><i class="fas fa-exclamation-triangle" style="color:var(--danger)"></i><h3>Error</h3><p>${response.message}</p></div>`;
                    showToast(response.message || 'Error generating report', 'error');
                }
            })
            .catch(err => {
                container.innerHTML = `<div class="empty-state"><i class="fas fa-exclamation-triangle" style="color:var(--danger)"></i><h3>Network Error</h3><p>Failed to generate report.</p></div>`;
                showToast('Network error occurred. Please try again.', 'error');
            })
            .finally(() => {
                btn.innerHTML = origText;
                btn.disabled = false;
            });
    });

    function updateSummaryCards(summary, type) {
        document.getElementById('summary-container').style.display = 'grid';
        document.getElementById('sum_records').innerText = summary.total_records.toLocaleString();

        const purCard = document.getElementById('card_purchase_value');
        const curCard = document.getElementById('card_current_value');
        const curLabel = document.getElementById('sum_current_label');
        
        if (type === 'inventory') {
            purCard.style.display = 'flex'; curCard.style.display = 'flex';
            curLabel.innerText = "Total Current Value";
            document.getElementById('sum_purchase_value').innerText = '₱' + summary.total_purchase_value.toLocaleString('en-US', {minimumFractionDigits: 2});
            document.getElementById('sum_current_value').innerText = '₱' + summary.total_current_value.toLocaleString('en-US', {minimumFractionDigits: 2});
        } else if (type === 'maintenance') {
            purCard.style.display = 'none'; curCard.style.display = 'flex';
            curLabel.innerText = "Total Maintenance Costs";
            document.getElementById('sum_current_value').innerText = '₱' + summary.total_cost.toLocaleString('en-US', {minimumFractionDigits: 2});
        } else {
            purCard.style.display = 'none'; curCard.style.display = 'none';
        }
    }

    function getStatusBadge(status) {
        if (!status) return '-';
        let badgeClass = 'badge ';
        const s = status.toLowerCase();
        if (s === 'available' || s === 'completed' || s === 'resolved') badgeClass += 'status-available';
        else if (s === 'assigned' || s === 'in progress' || s === 'active') badgeClass += 'status-assigned';
        else if (s === 'under maintenance' || s === 'scheduled' || s === 'pending') badgeClass += 'status-maintenance';
        else if (s === 'lost' || s === 'damaged' || s === 'rejected') badgeClass += 'status-danger';
        else badgeClass += 'status-maintenance'; 

        return `<span class="${badgeClass}">${escapeHtml(status)}</span>`;
    }

    function getActionBadge(action) {
        if (!action) return '-';
        let actionLower = action.toLowerCase();
        let actionClass = 'bg-default';
        if (actionLower === 'create') actionClass = 'bg-create';
        else if (actionLower === 'update') actionClass = 'bg-update';
        else if (actionLower === 'delete') actionClass = 'bg-delete';
        else if (actionLower === 'assign' || actionLower === 'transfer') actionClass = 'bg-assign';
        else if (actionLower === 'view') actionClass = 'bg-view';
        return `<span class="action-badge ${actionClass}">${escapeHtml(action)}</span>`;
    }

    function renderTable(data, type) {
        const container = document.getElementById('table-container');
        if (!data || data.length === 0) {
            container.innerHTML = `<div class="empty-state"><i class="fas fa-folder-open"></i><h3>No Results</h3><p>No records found matching your filters.</p></div>`;
            return;
        }

        let html = `<table><thead><tr>`;

        if (type === 'inventory') {
            html += `<th>Asset Details</th><th>Category</th><th>Location</th><th>Location Type</th><th>Supplier</th><th>Financials</th><th>Status & Cond.</th>`;
        } else if (type === 'assignments') {
            html += `<th>Assignment Log</th><th>Asset Details</th><th>Location</th><th>Location Type</th><th>Assigned To</th><th>Dates</th><th>Status</th>`;
        } else if (type === 'maintenance') {
            html += `<th>Record ID</th><th>Asset Details</th><th>Location</th><th>Location Type</th><th>Service Info</th><th>Dates & Cost</th><th>Status</th>`;
        } else if (type === 'incidents') {
            html += `<th>Incident ID</th><th>Asset Details</th><th>Location</th><th>Location Type</th><th>Incident Type & Desc</th><th>Reported By</th><th>Status</th>`;
        } else if (type === 'audit') {
            html += `<th>Timestamp</th><th>User</th><th>Action</th><th>Target Asset</th><th>Location</th><th>Location Type</th><th>IP Address</th><th>Notes</th>`;
        }
        
        html += `</tr></thead><tbody>`;

        data.forEach(row => {
            html += `<tr>`;
            
            // Build the Photo Thumbnail HTML (For Asset related rows)
            let assetDetailCell = '';
            if (type !== 'audit') {
                let photoPath = row.AssetPhoto || row.ImagePath;
                let imageHtml = `<div style="width: 44px; height: 44px; background: #f1f5f9; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; color: var(--text-secondary); flex-shrink: 0;"><i class="fas fa-image"></i></div>`;
                if (photoPath && photoPath.trim() !== '') {
                    imageHtml = `<img src="${escapeHtml(photoPath)}" style="width: 44px; height: 44px; object-fit: cover; border-radius: 0.375rem; border: 1px solid var(--border-color); flex-shrink: 0;" onerror="this.onerror=null; this.parentNode.innerHTML='<div style=\\'width: 44px; height: 44px; background: #f1f5f9; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; color: var(--text-secondary); flex-shrink: 0;\\'><i class=\\'fas fa-image\\'></i></div>';">`;
                }

                assetDetailCell = `
                    <div style="display: flex; align-items: center; gap: 1rem;">
                        ${imageHtml}
                        <div>
                            <div style="font-weight:700; color:var(--brand-blue);">${escapeHtml(row.AssetTag)}</div>
                            <div style="font-weight:600; color:var(--text-primary); margin-top:2px;">${escapeHtml(row.AssetName)}</div>
                            ${type === 'inventory' ? `<div style="font-size:0.8rem; color:var(--text-secondary); font-family:monospace; margin-top:2px;">SN: ${escapeHtml(row.SerialNumber || 'N/A')}</div>` : ''}
                        </div>
                    </div>
                `;
            }

            if (type === 'inventory') {
                html += `
                    <td>${assetDetailCell}</td>
                    <td style="font-weight:500;">${escapeHtml(row.CategoryName || 'Uncategorized')}</td>
                    <td>${escapeHtml(row.LocationName || '-')}</td>
                    <td><span class="badge">${escapeHtml(row.LocationType || '-')}</span></td>
                    <td>${escapeHtml(row.SupplierName || '-')}</td>
                    <td>
                        <div style="font-weight:600;">₱${parseFloat(row.CurrentValue||0).toLocaleString('en-US',{minimumFractionDigits:2})}</div>
                        <div style="font-size:0.8rem; color:var(--text-secondary);">Purchased: ₱${parseFloat(row.PurchasePrice||0).toLocaleString('en-US',{minimumFractionDigits:2})}</div>
                        <div style="font-size:0.75rem; color:var(--text-secondary);">Date: ${row.PurchaseDate ? new Date(row.PurchaseDate).toLocaleDateString() : '-'}</div>
                    </td>
                    <td>
                        ${getStatusBadge(row.Status)}
                        <div style="font-size:0.8rem; margin-top:4px;">Cond: <strong>${escapeHtml(row.Condition)}</strong></div>
                    </td>
                `;
            } else if (type === 'assignments') {
                html += `
                    <td><div style="font-weight:700; color:var(--brand-blue);">#ASG-${row.AssignmentID}</div></td>
                    <td>${assetDetailCell}</td>
                    <td>${escapeHtml(row.LocationName || '-')}</td>
                    <td><span class="badge">${escapeHtml(row.LocationType || '-')}</span></td>
                    <td><i class="fas fa-user"></i> ${escapeHtml(row.AssignedTo || 'Unknown')}</td>
                    <td>
                        <div><strong>Out:</strong> ${new Date(row.AssignedDate).toLocaleDateString()}</div>
                        ${row.ActualReturnDate ? `<div><strong>In:</strong> ${new Date(row.ActualReturnDate).toLocaleDateString()}</div>` : ''}
                    </td>
                    <td>${getStatusBadge(row.Status)}</td>
                `;
            } else if (type === 'maintenance') {
                html += `
                    <td><div style="font-weight:700;">#MNT-${row.MaintenanceID}</div></td>
                    <td>${assetDetailCell}</td>
                    <td>${escapeHtml(row.LocationName || '-')}</td>
                    <td><span class="badge">${escapeHtml(row.LocationType || '-')}</span></td>
                    <td><div style="font-weight:600;">${escapeHtml(row.MaintenanceType)}</div><div class="small">${escapeHtml(row.PerformedBy || 'Internal Tech')}</div></td>
                    <td>
                        <div>Date: ${new Date(row.MaintenanceDate).toLocaleDateString()}</div>
                        <div class="font-bold">Cost: ₱${parseFloat(row.Cost||0).toLocaleString()}</div>
                    </td>
                    <td>${getStatusBadge(row.Status)}</td>
                `;
            } else if (type === 'incidents') {
                let desc = row.Description && row.Description.length > 40 ? escapeHtml(row.Description).substring(0, 40) + '...' : escapeHtml(row.Description || '');
                html += `
                    <td>
                        <div style="font-weight:700; color:var(--danger);">#INC-${row.IncidentID}</div>
                        <div class="small">${new Date(row.ReportDate).toLocaleDateString()}</div>
                    </td>
                    <td>${assetDetailCell}</td>
                    <td>${escapeHtml(row.LocationName || '-')}</td>
                    <td><span class="badge">${escapeHtml(row.LocationType || '-')}</span></td>
                    <td>
                        <div class="font-bold" style="color:var(--danger);">${escapeHtml(row.IncidentType)}</div>
                        <div class="small">${desc}</div>
                    </td>
                    <td>${escapeHtml(row.ReportedBy || 'Unknown')}</td>
                    <td>${getStatusBadge(row.Status)}</td>
                `;
            } else if (type === 'audit') {
                const dateObj = new Date(row.ActionDate);
                const dateStr = dateObj.toLocaleDateString();
                const timeStr = dateObj.toLocaleTimeString();
                const assetInfo = row.AssetTag ? `${escapeHtml(row.AssetTag)}<div class="small">${escapeHtml(row.AssetName)}</div>` : 'System';

                html += `
                    <td>${dateStr}<br><span class="small">${timeStr}</span></td>
                    <td>${escapeHtml(row.ChangedBy || 'Unknown')}</td>
                    <td>${getActionBadge(row.Action)}</td>
                    <td>${assetInfo}</td>
                    <td>${escapeHtml(row.LocationName || '-')}</td>
                    <td><span class="badge">${escapeHtml(row.LocationType || '-')}</span></td>
                    <td class="mono">${escapeHtml(row.IPAddress || '-')}</td>
                    <td class="notes-col">${escapeHtml(row.Notes || '-')}</td>
                `;
            }
            html += `</tr>`;
        });

        html += `</tbody>${'</table>'}`;
        container.innerHTML = html;
    }

    function exportCSV() {
        // Validate date requirements before export
        if (!validateDateRequirements()) {
            return;
        }
        
        const form = document.getElementById('report-form');
        const formData = new FormData(form);
        formData.append('action', 'export');
        const params = new URLSearchParams(formData).toString();
        
        window.location.href = `reports.php?${params}`;
    }

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
</script>
</body>
</html>