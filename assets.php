<?php
// assets.php - Asset Management
session_start();
require_once 'db.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
    header("Location: index.php");
    exit();
}

$user_role = $_SESSION['role'] ?? 'Employee';

// Audit Log Helper Function (Kept for backend logging of actions)
function recordAuditLog($conn, $asset_id, $action, $user_id, $notes = '') {
    $ip = $_SERVER['REMOTE_ADDR'] ?? null;
    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? null;
    
    $log_stmt = $conn->prepare("INSERT INTO AssetAuditLog (AssetID, Action, ChangedBy, IPAddress, UserAgent, Notes) VALUES (?, ?, ?, ?, ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param("isisss", $asset_id, $action, $user_id, $ip, $user_agent, $notes);
        $log_stmt->execute();
    }
}

// --- AJAX HANDLER - MUST BE BEFORE ANY HTML OUTPUT ---
$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action) {
    // Clear any output buffers
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    
    // Handle CSV Export
    if ($action === 'export') {
        $search = $_GET['search'] ?? '';
        $status = $_GET['status'] ?? '';
        $category = $_GET['category'] ?? '';
        
        $where = ["a.IsActive = 1"]; 
        $params = [];
        $types = "";
        
        if (!empty($search)) {
            $where[] = "(a.AssetName LIKE ? OR a.AssetTag LIKE ? OR a.SerialNumber LIKE ? OR l.LocationName LIKE ?)";
            $searchTerm = "%$search%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
            $types .= "ssss";
        }
        if (!empty($status)) {
            $where[] = "a.Status = ?";
            $params[] = $status;
            $types .= "s";
        }
        if (!empty($category)) {
            $where[] = "a.CategoryID = ?";
            $params[] = $category;
            $types .= "i";
        }
        
        $whereClause = implode(" AND ", $where);
        // Changed ORDER BY from CreatedAt to AssetID to prevent SQL crashes
        $sql = "SELECT a.AssetTag, a.AssetName, a.SerialNumber, c.CategoryName, l.LocationName, s.SupplierName, 
                       a.Brand, a.Model, a.Color, a.PurchaseDate, a.PurchasePrice, a.CurrentValue, a.WarrantyExpiry, a.Status, a.Condition 
                FROM Assets a 
                LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID 
                LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID 
                LEFT JOIN AssetSuppliers s ON a.SupplierID = s.SupplierID 
                WHERE $whereClause 
                ORDER BY a.AssetID DESC";
                
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            echo json_encode(['success' => false, 'message' => 'Export query prep failed: ' . $conn->error]);
            exit;
        }

        if (!empty($params)) {
            $stmt->bind_param($types, ...$params);
        }
        $stmt->execute();
        $result = $stmt->get_result();
        
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=Asset_Inventory_Report_' . date('Y-m-d') . '.csv');
        header('Pragma: no-cache');
        header('Expires: 0');
        
        $output = fopen('php://output', 'w');
        fputcsv($output, ['Asset Tag', 'Asset Name', 'Serial Number', 'Category', 'Location', 'Supplier', 'Brand', 'Model', 'Color', 'Purchase Date', 'Purchase Price (PHP)', 'Current Value (PHP)', 'Warranty Expiry', 'Status', 'Condition']);
        
        while ($row = $result->fetch_assoc()) {
            $purchasePrice = is_numeric($row['PurchasePrice']) ? number_format($row['PurchasePrice'], 2) : '0.00';
            $currentValue = is_numeric($row['CurrentValue']) ? number_format($row['CurrentValue'], 2) : '0.00';
            
            fputcsv($output, [
                $row['AssetTag'], $row['AssetName'], $row['SerialNumber'], $row['CategoryName'], 
                $row['LocationName'], $row['SupplierName'], $row['Brand'], $row['Model'], 
                $row['Color'], $row['PurchaseDate'], $purchasePrice, $currentValue, 
                $row['WarrantyExpiry'], $row['Status'], $row['Condition']
            ]);
        }
        fclose($output);
        exit;
    }
    
    // Handle Get All Assets (Server-Side Pagination & Filtering)
    if ($action === 'get_all') {
        $page = max(1, intval($_GET['page'] ?? 1));
        $limit = max(1, intval($_GET['limit'] ?? 10));
        $offset = ($page - 1) * $limit;
        
        $search = $_GET['search'] ?? '';
        $status = $_GET['status'] ?? '';
        $category = $_GET['category'] ?? '';
        
        $where = ["a.IsActive = 1"]; 
        $params = [];
        $types = "";
        
        // Build dynamic WHERE clause
        if (!empty($search)) {
            $where[] = "(a.AssetName LIKE ? OR a.AssetTag LIKE ? OR a.SerialNumber LIKE ? OR l.LocationName LIKE ?)";
            $searchTerm = "%$search%";
            $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm]);
            $types .= "ssss";
        }
        if (!empty($status)) {
            $where[] = "a.Status = ?";
            $params[] = $status;
            $types .= "s";
        }
        if (!empty($category)) {
            $where[] = "a.CategoryID = ?";
            $params[] = $category;
            $types .= "i";
        }
        
        $whereClause = implode(" AND ", $where);
        
        // 1. Get Total Count (for pagination math)
        $countSql = "SELECT COUNT(*) as total 
                     FROM Assets a 
                     LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID 
                     WHERE $whereClause";
        
        $countStmt = $conn->prepare($countSql);
        if (!$countStmt) {
            echo json_encode(['success' => false, 'message' => 'Count query prep failed: ' . $conn->error]);
            exit;
        }

        if (!empty($params)) {
            $countStmt->bind_param($types, ...$params);
        }
        $countStmt->execute();
        $totalResult = $countStmt->get_result()->fetch_assoc();
        $totalRecords = $totalResult['total'];
        $totalPages = ceil($totalRecords / $limit);

        // 2. Get Actual Data for the requested page
        // Changed ORDER BY to AssetID to prevent crashes on missing 'CreatedAt' column
        $sql = "SELECT a.*, c.CategoryName, l.LocationName, s.SupplierName 
                FROM Assets a 
                LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID 
                LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID 
                LEFT JOIN AssetSuppliers s ON a.SupplierID = s.SupplierID 
                WHERE $whereClause 
                ORDER BY a.AssetID DESC 
                LIMIT ? OFFSET ?";
                
        $stmt = $conn->prepare($sql);
        if (!$stmt) {
            echo json_encode(['success' => false, 'message' => 'Main query prep failed: ' . $conn->error]);
            exit;
        }
        
        // Append limit and offset to parameters
        $queryParams = $params;
        $queryParams[] = $limit;
        $queryParams[] = $offset;
        $queryTypes = $types . "ii";
        
        $stmt->bind_param($queryTypes, ...$queryParams);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $data = [];
        while ($row = $result->fetch_assoc()) {
            $row['PurchasePrice'] = floatval($row['PurchasePrice']);
            $row['CurrentValue'] = floatval($row['CurrentValue']);
            $data[] = $row;
        }
        
        echo json_encode([
            'success' => true, 
            'data' => $data,
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'total_records' => $totalRecords,
                'limit' => $limit
            ]
        ]);
        exit;
    }
    
    // Handle Get Asset History
    if ($action === 'get_asset_history') {
        $asset_id = intval($_POST['asset_id']);
        
        $assign_stmt = $conn->prepare("
            SELECT aa.AssignmentID, aa.AssignedDate, aa.ActualReturnDate, aa.Status, aa.Purpose, aa.ReturnCondition,
                   COALESCE(u.FullName, u.Username) as AssignedToName
            FROM AssetAssignments aa
            LEFT JOIN Users u ON aa.AssignedTo = u.UserID
            WHERE aa.AssetID = ?
            ORDER BY aa.AssignedDate DESC
        ");
        $assign_stmt->bind_param("i", $asset_id);
        $assign_stmt->execute();
        $assignments = $assign_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        $maint_stmt = $conn->prepare("
            SELECT MaintenanceID, MaintenanceType, MaintenanceDate, Status, Description 
            FROM AssetMaintenance 
            WHERE AssetID = ? 
            ORDER BY MaintenanceDate DESC
        ");
        $maint_stmt->bind_param("i", $asset_id);
        $maint_stmt->execute();
        $maintenance = $maint_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        echo json_encode(['success' => true, 'assignments' => $assignments, 'maintenance' => $maintenance]);
        exit;
    }
    
    // Handle Delete
    if ($action === 'delete') {
        if ($user_role !== 'Admin') {
            echo json_encode(['success' => false, 'message' => 'Unauthorized action.']);
            exit;
        }
        $id = (int)($_POST['id'] ?? 0);
        
        $stmt = $conn->prepare("SELECT AssetTag, AssetPhoto, Status FROM Assets WHERE AssetID = ?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $asset_data = $stmt->get_result()->fetch_assoc();
        
        if (!$asset_data) {
            echo json_encode(['success' => false, 'message' => 'Asset not found.']);
            exit;
        }

        if ($asset_data['Status'] !== 'Available' && $asset_data['Status'] !== 'Retired') {
            echo json_encode(['success' => false, 'message' => "Cannot delete asset. It is currently in use or under maintenance."]);
            exit;
        }
        
        $stmt = $conn->prepare("DELETE FROM Assets WHERE AssetID = ?");
        $stmt->bind_param("i", $id);
        if ($stmt->execute()) {
            
            // Record Audit Log for Deletion
            recordAuditLog($conn, $id, 'DELETE', $_SESSION['user_id'], "Deleted Asset Tag: " . $asset_data['AssetTag']);
            
            if (!empty($asset_data['AssetPhoto']) && file_exists($asset_data['AssetPhoto'])) {
                unlink($asset_data['AssetPhoto']);
            }
            echo json_encode(['success' => true, 'message' => 'Asset deleted successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to delete asset.']);
        }
        exit;
    }
    
    // Handle Add/Update
    if ($action === 'add' || $action === 'update') {
        $asset_id = $_POST['asset_id'] ?? null;
        $asset_tag = $_POST['asset_tag'] ?? '';
        $asset_name = $_POST['asset_name'] ?? '';
        $serial_number = $_POST['serial_number'] ?? '';
        $asset_description = $_POST['asset_description'] ?? '';
        $category_id = !empty($_POST['category_id']) ? $_POST['category_id'] : null;
        $location_id = !empty($_POST['location_id']) ? $_POST['location_id'] : null;
        $supplier_id = !empty($_POST['supplier_id']) ? $_POST['supplier_id'] : null;
        $model = $_POST['model'] ?? '';
        $brand = $_POST['brand'] ?? '';
        $color = $_POST['color'] ?? '';
        $purchase_date = !empty($_POST['purchase_date']) ? $_POST['purchase_date'] : null;
        $purchase_price = !empty($_POST['purchase_price']) ? $_POST['purchase_price'] : 0;
        $current_value = !empty($_POST['current_value']) ? $_POST['current_value'] : 0;
        $warranty_expiry = !empty($_POST['warranty_expiry']) ? $_POST['warranty_expiry'] : null;
        $status = $_POST['status'] ?? 'Available';
        $condition = $_POST['condition'] ?? 'New';
        $notes = $_POST['notes'] ?? '';

        $photo_path = null;
        $upload_dir = 'uploads/';
        
        if (!file_exists($upload_dir)) {
            mkdir($upload_dir, 0777, true);
        }

        if (isset($_FILES['asset_photo']) && $_FILES['asset_photo']['error'] === UPLOAD_ERR_OK) {
            $file_ext = strtolower(pathinfo($_FILES['asset_photo']['name'], PATHINFO_EXTENSION));
            $allowed_exts = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
            
            if (in_array($file_ext, $allowed_exts)) {
                $new_filename = uniqid('asset_') . '.' . $file_ext;
                $target_file = $upload_dir . $new_filename;
                if (move_uploaded_file($_FILES['asset_photo']['tmp_name'], $target_file)) {
                    $photo_path = $target_file;
                }
            } else {
                echo json_encode(['success' => false, 'message' => 'Invalid image format.']);
                exit;
            }
        }

        $params = [
            $asset_tag, $asset_name, $serial_number, $asset_description, $category_id, 
            $location_id, $supplier_id, $model, $brand, $color, $purchase_date, 
            $purchase_price, $current_value, $warranty_expiry, $status, $condition, $notes
        ];
        $types = str_repeat("s", count($params));

        if ($action === 'add') {
            $sql = "INSERT INTO Assets (AssetTag, AssetName, SerialNumber, AssetDescription, CategoryID, LocationID, SupplierID, Model, Brand, Color, PurchaseDate, PurchasePrice, CurrentValue, WarrantyExpiry, Status, `Condition`, Notes, AssetPhoto) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
            $params[] = $photo_path;
            $types .= "s";
            
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                echo json_encode(['success' => false, 'message' => 'Insert Prep Error: ' . $conn->error]);
                exit;
            }
            $stmt->bind_param($types, ...$params);
            $msg = "Asset added successfully.";
        } else {
            if ($photo_path) {
                $sql = "UPDATE Assets SET AssetTag=?, AssetName=?, SerialNumber=?, AssetDescription=?, CategoryID=?, LocationID=?, SupplierID=?, Model=?, Brand=?, Color=?, PurchaseDate=?, PurchasePrice=?, CurrentValue=?, WarrantyExpiry=?, Status=?, `Condition`=?, Notes=?, AssetPhoto=? WHERE AssetID=?";
                $params[] = $photo_path;
                $params[] = $asset_id;
                $types .= "ss";
            } else {
                $sql = "UPDATE Assets SET AssetTag=?, AssetName=?, SerialNumber=?, AssetDescription=?, CategoryID=?, LocationID=?, SupplierID=?, Model=?, Brand=?, Color=?, PurchaseDate=?, PurchasePrice=?, CurrentValue=?, WarrantyExpiry=?, Status=?, `Condition`=?, Notes=? WHERE AssetID=?";
                $params[] = $asset_id;
                $types .= "s";
            }
            
            $stmt = $conn->prepare($sql);
            if (!$stmt) {
                echo json_encode(['success' => false, 'message' => 'Update Prep Error: ' . $conn->error]);
                exit;
            }
            $stmt->bind_param($types, ...$params);
            $msg = "Asset updated successfully.";
        }

        if ($stmt->execute()) {
            // Record Audit Log for Creation / Update
            $inserted_or_updated_id = ($action === 'add') ? $conn->insert_id : $asset_id;
            $audit_action = ($action === 'add') ? 'CREATE' : 'UPDATE';
            recordAuditLog($conn, $inserted_or_updated_id, $audit_action, $_SESSION['user_id'], "Asset $audit_action via AssetFlow Web");

            echo json_encode(['success' => true, 'message' => $msg]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database execution error: ' . $stmt->error]);
        }
        exit;
    }
    
    // If no action matched
    echo json_encode(['success' => false, 'message' => 'Invalid action']);
    exit;
}

// --- END AJAX HANDLER ---
// --- FROM HERE ON, ONLY HTML OUTPUT (NO MORE JSON) ---

// Pre-fetch Data for Searchable Dropdowns
$categories = $conn->query("SELECT CategoryID, CategoryName FROM AssetCategories ORDER BY CategoryName");
$locations = $conn->query("SELECT LocationID, LocationName FROM AssetLocations ORDER BY LocationName");
$suppliers = $conn->query("SELECT SupplierID, SupplierName FROM AssetSuppliers WHERE IsActive = 1 ORDER BY SupplierName");

$catOptions = ""; 
$catFilterOptions = "<option value=''>All Categories</option>";
while($cat = $categories->fetch_assoc()) {
    $catOptions .= "<div class='custom-option' data-value='{$cat['CategoryID']}'>".htmlspecialchars($cat['CategoryName'])."</div>";
    $catFilterOptions .= "<option value='{$cat['CategoryID']}'>".htmlspecialchars($cat['CategoryName'])."</option>";
}
$locOptions = ""; 
while($loc = $locations->fetch_assoc()) {
    $locOptions .= "<div class='custom-option' data-value='{$loc['LocationID']}'>".htmlspecialchars($loc['LocationName'])."</div>";
}
$supOptions = ""; 
while($sup = $suppliers->fetch_assoc()) {
    $supOptions .= "<div class='custom-option' data-value='{$sup['SupplierID']}'>".htmlspecialchars($sup['SupplierName'])."</div>";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Asset Management - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7;
            --brand-blue-light: #e0f2fe; --success: #10b981; --warning: #f59e0b; --danger: #ef4444;
            --modal-overlay: rgba(15, 23, 42, 0.4);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; transition: all 0.3s ease; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; }
        .search-box { flex: 1; min-width: 250px; position: relative; }
        .search-box i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); }
        .search-box input { width: 100%; padding: 0.75rem 1rem 0.75rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); outline: none; transition: 0.2s;}
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .filter-box select { padding: 0.75rem 2.5rem 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); cursor: pointer; outline: none; appearance: none; background: url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e") no-repeat right 1rem center / 1em; }

        .action-buttons { display: flex; gap: 0.75rem; flex-wrap: wrap; }
        .btn-action { border: none; padding: 0.75rem 1.25rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; white-space: nowrap; font-size: 0.95rem; }
        .btn-add { background: var(--brand-blue); color: white; }
        .btn-add:hover { background: var(--brand-blue-hover); box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }
        .btn-export { background: #10b981; color: white; }
        .btn-export:hover { background: #059669; }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px;}
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.05em;}
        tr:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.3rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 600; display: inline-block; background: #f8fafc; border: 1px solid var(--border-color); }
        .badge-available { color: #059669; border-color: #a7f3d0; background: #ecfdf5; }
        .badge-assigned { color: #0284c7; border-color: #bae6fd; background: #f0f9ff; }
        .badge-undermaintenance { color: #d97706; border-color: #fde68a; background: #fffbeb; }
        .badge-retired { color: #64748b; background: #f1f5f9; border-color: #cbd5e1; }
        .badge-lost, .badge-damaged { color: #dc2626; border-color: #fca5a5; background: #fef2f2; }
        
        .action-wrapper { display: flex; gap: 0.5rem; align-items: center; }
        .btn-icon { background: var(--brand-blue-light); border: none; color: var(--brand-blue); cursor: pointer; transition: 0.2s; font-size: 0.9rem; width: 32px; height: 36px; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; }
        .btn-icon:hover { background: var(--brand-blue); color: white; box-shadow: 0 2px 4px rgba(14, 165, 233, 0.2); }
        .btn-icon.delete-btn { background: #fee2e2; color: var(--danger); }
        .btn-icon.delete-btn:hover:not([disabled]) { background: var(--danger); color: white; box-shadow: 0 2px 4px rgba(220, 38, 38, 0.2); }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .custom-dropdown { position: relative; }
        .dropdown-search { width: 100%; padding: 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; outline: none; background: #fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E") no-repeat right 1rem center / 1em; cursor: text; }
        .dropdown-search:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .dropdown-list { display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; max-height: 200px; overflow-y: auto; background: var(--card-bg); border: 1px solid var(--brand-blue); border-radius: 0.5rem; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1); z-index: 100; }
        .dropdown-list.show { display: block; }
        .custom-option { padding: 0.75rem 1rem; cursor: pointer; border-bottom: 1px solid var(--border-color); font-size: 0.9rem; color: var(--text-primary); }
        .custom-option:last-child { border-bottom: none; }
        .custom-option:hover { background: var(--brand-blue-light); color: var(--brand-blue); }
        .custom-option.hidden { display: none; }
        .no-results-option { padding: 0.75rem 1rem; font-size: 0.9rem; color: var(--text-secondary); font-style: italic; text-align: center; }

        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: var(--modal-overlay); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 1rem; }
        .modal-content { background: var(--card-bg); border-radius: 1rem; width: 100%; max-width: 800px; max-height: 90vh; display: flex; flex-direction: column; position: relative; border: 1px solid var(--border-color); box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); animation: modalPopIn 0.2s ease-out; overflow: hidden; }
        @keyframes modalPopIn { 0% { transform: scale(0.95); opacity: 0; } 100% { transform: scale(1); opacity: 1; } }
        
        .modal-header { padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: var(--card-bg); flex-shrink: 0; }
        .modal-header h2 { font-size: 1.25rem; font-weight: 600; display: flex; align-items: center; gap: 0.5rem; color: var(--text-primary); margin: 0; }
        .close-modal { background: #f1f5f9; border: none; color: var(--text-secondary); font-size: 1.2rem; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s;}
        .close-modal:hover { background: #e2e8f0; color: var(--danger); }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; background: #f8fafc; }
        .modal-body { padding: 1.5rem 2rem; overflow-y: auto; flex: 1; overflow-x: visible; }
        
        .form-section { background: var(--card-bg); padding: 1.5rem; border-radius: 0.75rem; border: 1px solid var(--border-color); margin-bottom: 1.5rem; box-shadow: 0 1px 2px rgba(0,0,0,0.02); }
        .form-section:last-child { margin-bottom: 0; }
        .form-section h3 { font-size: 0.9rem; margin-bottom: 1.25rem; color: var(--brand-blue); display: flex; align-items: center; gap: 0.5rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px dashed var(--border-color); padding-bottom: 0.5rem;}
        
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 1.25rem; }
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-size: 0.85rem; font-weight: 600; margin-bottom: 0.5rem; color: var(--text-secondary); }
        .form-group input, .form-group select, .form-group textarea { padding: 0.75rem 1rem; background: #fff; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.95rem; color: var(--text-primary); font-family: 'Inter', sans-serif; transition: all 0.2s ease; outline: none; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .form-group textarea { resize: vertical; min-height: 80px; }

        .input-group { position: relative; display: flex; align-items: center; }
        .input-group-text { position: absolute; left: 1rem; color: var(--text-secondary); font-weight: 600; }
        .input-group input { padding-left: 2rem; width: 100%; }

        .photo-upload-container { display: flex; gap: 1.5rem; align-items: center; background: #f8fafc; padding: 1rem; border-radius: 0.5rem; border: 1px dashed var(--border-color); }
        input[type="file"]::file-selector-button { background: #e2e8f0; border: none; padding: 0.5rem 1rem; border-radius: 0.375rem; color: var(--text-primary); cursor: pointer; margin-right: 1rem; transition: 0.2s; font-weight: 500; }
        input[type="file"]::file-selector-button:hover { background: #cbd5e1; }

        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem; background: var(--card-bg); flex-shrink: 0; }
        .btn-submit, .btn-cancel { border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; transition: 0.2s; font-size: 0.95rem; }
        .btn-submit { background: var(--brand-blue); color: white; }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); }
        .btn-submit:disabled { opacity: 0.7; cursor: not-allowed; }
        .btn-cancel { background: #e2e8f0; color: var(--text-secondary); }
        .btn-cancel:hover { background: #cbd5e1; color: var(--text-primary); }

        .asset-detail-layout { display: flex; flex-direction: column; gap: 1.5rem; }
        @media (min-width: 640px) { .asset-detail-layout { flex-direction: row; align-items: flex-start; } }
        
        .asset-image-wrapper { 
            width: 100%; 
            height: 260px; /* Fixed Height to match width */
            border-radius: 0.75rem; 
            overflow: hidden; 
            border: 1px solid var(--border-color); 
            background: #f1f5f9; 
            display: flex; 
            align-items: center; 
            justify-content: center; 
            flex-shrink: 0; 
        }
        .asset-image-wrapper img { 
            width: 100%; 
            height: 100%; 
            object-fit: cover; 
            display: block; 
        }
        .asset-image-placeholder { padding: 3rem 0; color: #cbd5e1; font-size: 3rem; display: flex; align-items: center; justify-content: center; width: 100%; background: #f8fafc; }
        .asset-info-content { flex: 1; min-width: 0; width: 100%; }

        .view-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.75rem; text-transform: uppercase; margin-bottom: 0.35rem; letter-spacing: 0.05em; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; word-break: break-word;}

        .tabs-container { margin-top: 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; gap: 1rem; overflow-x: auto; white-space: nowrap; }
        .tab-btn { background: transparent; border: none; padding: 0.75rem 0.5rem; cursor: pointer; font-weight: 600; color: var(--text-secondary); font-family: 'Inter', sans-serif; font-size: 0.9rem; border-bottom: 2px solid transparent; transition: 0.2s; outline: none; display: flex; align-items: center;}
        .tab-btn:hover { color: var(--brand-blue); }
        .tab-btn.active { color: var(--brand-blue); border-bottom-color: var(--brand-blue); }
        .tab-btn.active .badge { background: var(--brand-blue-light); color: var(--brand-blue); border: none; }
        .tab-content { display: none; padding-top: 1.5rem; }
        .tab-content.active { display: block; animation: fadeIn 0.3s ease; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }

        .status-inprogress { color: #0284c7; border-color: #bae6fd; background: #f0f9ff; }
        .status-completed { color: #059669; border-color: #a7f3d0; background: #ecfdf5; }
        .status-cancelled { color: #64748b; background: #f1f5f9; border-color: #cbd5e1; }
        .status-returned { color: #059669; border-color: #a7f3d0; background: #ecfdf5; }
        .status-active { color: #0284c7; border-color: #bae6fd; background: #f0f9ff; }
        
        .history-scroll::-webkit-scrollbar { width: 6px; }
        .history-scroll::-webkit-scrollbar-track { background: #f1f5f9; border-radius: 4px; }
        .history-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
        .history-scroll::-webkit-scrollbar-thumb:hover { background: #94a3b8; }

        .pagination { display: flex; justify-content: center; gap: 0.5rem; margin-top: 2rem; }
        .pagination button { padding: 0.5rem 1rem; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 0.5rem; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-weight: 500; }
        .pagination button:hover:not(:disabled) { background: #f8fafc; color: var(--brand-blue); }
        .pagination button.active { background: var(--brand-blue-light); color: var(--brand-blue); border-color: var(--brand-blue-light); }

        [data-tooltip] { position: relative; cursor: pointer; }
        [data-tooltip]::before {
            content: attr(data-tooltip); position: absolute; bottom: 130%; left: 50%; transform: translateX(-50%) translateY(5px);
            background-color: #1e293b; color: #fff; padding: 0.4rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem;
            font-weight: 500; white-space: nowrap; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none;
        }
        [data-tooltip]::after {
            content: ''; position: absolute; bottom: 110%; left: 50%; transform: translateX(-50%); border-width: 5px;
            border-style: solid; border-color: #1e293b transparent transparent transparent; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none;
        }
        [data-tooltip]:hover::before { opacity: 1; visibility: visible; transform: translateX(-50%) translateY(0); }
        [data-tooltip]:hover::after { opacity: 1; visibility: visible; }

        @media (max-width: 768px) {
            .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; }
            .controls-card { flex-direction: column; align-items: stretch; }
            .search-box, .filter-box select { width: 100%; }
            .action-buttons { justify-content: space-between; }
            .view-grid { grid-template-columns: 1fr; }
            .photo-upload-container { flex-direction: column; align-items: center; text-align: center; }
            .asset-detail-layout { flex-direction: column !important; }
            .visual-sidebar { width: 100% !important; }
            .asset-image-wrapper { height: auto; aspect-ratio: 1/1;} /* maintain square ratio on mobile */
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-laptop" style="color: var(--brand-blue);"></i> Asset Inventory</h1>
                <p>Track and manage your company's physical assets seamlessly.</p>
            </div>
        </div>
        
        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search by name, tag, serial, or location..." autocomplete="off">
            </div>
            
            <div class="filter-box">
                <select id="category-filter">
                    <?= $catFilterOptions ?>
                </select>
            </div>

            <div class="filter-box">
                <select id="status-filter">
                    <option value="">All Statuses</option>
                    <option value="Available">Available</option>
                    <option value="Assigned">Assigned</option>
                    <option value="Under Maintenance">Under Maintenance</option>
                    <option value="Retired">Retired</option>
                </select>
            </div>
            
            <div class="action-buttons">
                <button type="button" class="btn-action btn-export" onclick="exportAssets()">
                    <i class="fas fa-file-csv"></i> Export
                </button>
                <button type="button" class="btn-action btn-add" onclick="openAddModal()">
                    <i class="fas fa-plus"></i> Add Asset
                </button>
            </div>
        </div>
        
        <div class="table-card">
            <div id="table-container">
                <div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Loading inventory...</p></div>
            </div>
        </div>
        <div id="pagination-container" class="pagination"></div>
    </div>
</div>

<div id="asset-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 id="modal-title"><i class="fas fa-box"></i> Add New Asset</h2>
            <button type="button" class="close-modal" onclick="closeModal('asset-modal')"><i class="fas fa-times"></i></button>
        </div>
        
        <form id="asset-form" enctype="multipart/form-data" class="modal-form-wrapper">
            <input type="hidden" id="asset_id" name="asset_id">
            <input type="hidden" id="action" name="action">
            
            <div class="modal-body">
                <div class="form-section">
                    <h3><i class="fas fa-info-circle"></i> Basic Information</h3>
                    <div class="form-grid">
                        <div class="form-group" style="grid-column: 1 / -1;">
                            <label>Asset Photo</label>
                            <div class="photo-upload-container">
                                <div id="photo-preview-container" style="width: 80px; height: 80px; border-radius: 0.5rem; background: #e2e8f0; display: flex; align-items: center; justify-content: center; overflow: hidden; flex-shrink: 0; border: 1px solid var(--border-color);">
                                    <i class="fas fa-image" style="font-size: 2rem; color: #94a3b8;" id="photo-placeholder"></i>
                                    <img id="photo-preview" src="" style="width: 100%; height: 100%; object-fit: cover; display: none;">
                                </div>
                                <div style="flex: 1;">
                                    <input type="file" id="asset_photo" name="asset_photo" accept="image/*" onchange="previewImage(this)">
                                    <p style="font-size: 0.75rem; color: var(--text-secondary); margin-top: 0.5rem;">Upload JPG or PNG. Max size 5MB.</p>
                                </div>
                            </div>
                        </div>
                        <div class="form-group"><label>Asset Tag <span style="color:var(--danger)">*</span></label><input type="text" id="asset_tag" name="asset_tag" required placeholder="e.g. AST-2026-001"></div>
                        <div class="form-group"><label>Serial Number</label><input type="text" id="serial_number" name="serial_number" placeholder="Manufacturer SN"></div>
                        <div class="form-group"><label>Asset Name <span style="color:var(--danger)">*</span></label><input type="text" id="asset_name" name="asset_name" required placeholder="e.g. Dell XPS 15"></div>
                        <div class="form-group"><label>Description</label><textarea id="asset_description" name="asset_description" rows="2" placeholder="Brief details about the asset"></textarea></div>
                    </div>
                </div>
                
                <div class="form-section">
                    <h3><i class="fas fa-list-ul"></i> Categorization & Details</h3>
                    <div class="form-grid">
                        <div class="form-group custom-dropdown" id="dropdown-category">
                            <label>Category</label>
                            <input type="hidden" name="category_id" id="category_id">
                            <input type="text" class="dropdown-search" id="category_search" placeholder="Select Category..." autocomplete="off">
                            <div class="dropdown-list"><?= $catOptions ?></div>
                        </div>
                        <div class="form-group custom-dropdown" id="dropdown-location">
                            <label>Location</label>
                            <input type="hidden" name="location_id" id="location_id">
                            <input type="text" class="dropdown-search" id="location_search" placeholder="Select Location..." autocomplete="off">
                            <div class="dropdown-list"><?= $locOptions ?></div>
                        </div>
                        <div class="form-group custom-dropdown" id="dropdown-supplier">
                            <label>Supplier</label>
                            <input type="hidden" name="supplier_id" id="supplier_id">
                            <input type="text" class="dropdown-search" id="supplier_search" placeholder="Select Supplier..." autocomplete="off">
                            <div class="dropdown-list"><?= $supOptions ?></div>
                        </div>
                        <div class="form-group"><label>Brand</label><input type="text" id="brand" name="brand"></div>
                        <div class="form-group"><label>Model</label><input type="text" id="model" name="model"></div>
                        <div class="form-group"><label>Color</label><input type="text" id="color" name="color"></div>
                    </div>
                </div>
                
                <div class="form-section">
                    <h3><i class="fas fa-money-bill-wave"></i> Financials</h3>
                    <div class="form-grid">
                        <div class="form-group"><label>Purchase Date</label><input type="date" id="purchase_date" name="purchase_date"></div>
                        <div class="form-group">
                            <label>Purchase Price (₱)</label>
                            <div class="input-group">
                                <span class="input-group-text">₱</span>
                                <input type="number" step="0.01" id="purchase_price" name="purchase_price" placeholder="0.00">
                            </div>
                        </div>
                        <div class="form-group">
                            <label>Current Value (₱)</label>
                            <div class="input-group">
                                <span class="input-group-text">₱</span>
                                <input type="number" step="0.01" id="current_value" name="current_value" placeholder="0.00">
                            </div>
                        </div>
                        <div class="form-group"><label>Warranty Expiry</label><input type="date" id="warranty_expiry" name="warranty_expiry"></div>
                    </div>
                </div>
                
                <div class="form-section" style="margin-bottom:0;">
                    <h3><i class="fas fa-heartbeat"></i> Lifecycle</h3>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Status</label>
                            <select id="status" name="status">
                                <option value="Available">Available</option>
                                <option value="Assigned">Assigned</option>
                                <option value="Under Maintenance">Under Maintenance</option>
                                <option value="Retired">Retired</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Condition</label>
                            <select id="condition" name="condition">
                                <option value="New">New</option>
                                <option value="Excellent">Excellent</option>
                                <option value="Good">Good</option>
                                <option value="Fair">Fair</option>
                                <option value="Poor">Poor</option>
                                <option value="Damaged">Damaged</option>
                                <option value="For Repair">For Repair</option>
                            </select>
                        </div>
                        <div class="form-group" style="grid-column: 1 / -1;">
                            <label>Internal Notes</label>
                            <textarea id="notes" name="notes" rows="2"></textarea>
                        </div>
                    </div>
                </div>
            </div>
            
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeModal('asset-modal')">Cancel</button>
                <button type="submit" class="btn-submit" id="submit-btn"><i class="fas fa-save" style="margin-right: 6px;"></i> Save Asset</button>
            </div>
        </form>
    </div>
</div>

<div id="view-modal" class="modal">
    <div class="modal-content" style="max-width: 900px;">
        <div class="modal-header">
            <h2><i class="fas fa-laptop" style="color: var(--brand-blue); margin-right: 8px;"></i> Asset Profile</h2>
            <button type="button" class="close-modal" onclick="closeModal('view-modal')"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-form-wrapper" style="background: var(--bg-color);">
            <div class="modal-body" id="view-content" style="padding: 2rem;"></div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('view-modal')" class="btn-cancel">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
    let currentAssetsOnPage = [];
    let currentPage = 1;
    const itemsPerPage = 10;
    let searchTimeout;

    function generateNextAssetTag() {
        const year = new Date().getFullYear();
        const randomNum = Math.floor(1000 + Math.random() * 9000); 
        return `AST-${year}-${randomNum}`;
    }

    function setupDropdown(dropdownId) {
        const container = document.getElementById(dropdownId);
        if(!container) return;
        const searchInput = container.querySelector('.dropdown-search');
        const hiddenInput = container.querySelector('input[type="hidden"]');
        const list = container.querySelector('.dropdown-list');
        const options = container.querySelectorAll('.custom-option');

        searchInput.addEventListener('focus', () => { list.classList.add('show'); searchInput.value = ''; options.forEach(o => o.classList.remove('hidden')); });
        searchInput.addEventListener('input', (e) => {
            const val = e.target.value.toLowerCase();
            list.classList.add('show');
            let visibleCount = 0;
            const existingNoRes = list.querySelector('.no-results-option');
            if (existingNoRes) existingNoRes.remove();

            options.forEach(opt => {
                if (opt.textContent.toLowerCase().includes(val)) { opt.classList.remove('hidden'); visibleCount++; } 
                else { opt.classList.add('hidden'); }
            });
            if (visibleCount === 0) {
                const noRes = document.createElement('div');
                noRes.className = 'no-results-option'; noRes.textContent = 'No results found';
                list.appendChild(noRes);
            }
        });
        options.forEach(opt => {
            opt.addEventListener('click', () => {
                hiddenInput.value = opt.getAttribute('data-value');
                searchInput.value = opt.textContent;
                list.classList.remove('show');
            });
        });
        document.addEventListener('click', (e) => {
            if (!container.contains(e.target)) {
                list.classList.remove('show');
                let matched = false;
                options.forEach(opt => {
                    if(opt.getAttribute('data-value') === hiddenInput.value && hiddenInput.value !== "") {
                        searchInput.value = opt.textContent; matched = true;
                    }
                });
                if(!matched) { searchInput.value = ''; hiddenInput.value = ''; }
            }
        });
    }

    setupDropdown('dropdown-category');
    setupDropdown('dropdown-location');
    setupDropdown('dropdown-supplier');

    function previewImage(input) {
        const preview = document.getElementById('photo-preview');
        const placeholder = document.getElementById('photo-placeholder');
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = function(e) { preview.src = e.target.result; preview.style.display = 'block'; placeholder.style.display = 'none'; }
            reader.readAsDataURL(input.files[0]);
        } else {
            preview.src = ''; preview.style.display = 'none'; placeholder.style.display = 'block';
        }
    }
    
    function loadAssets(page = 1) {
        currentPage = page;
        const container = document.getElementById('table-container');
        container.innerHTML = '<div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Loading inventory...</p></div>';
        
        const search = encodeURIComponent(document.getElementById('live-search').value);
        const status = encodeURIComponent(document.getElementById('status-filter').value);
        const category = encodeURIComponent(document.getElementById('category-filter').value);
        
        const url = `${window.location.pathname}?action=get_all&page=${page}&limit=${itemsPerPage}&search=${search}&status=${status}&category=${category}`;

        fetch(url)
            .then(response => response.json())
            .then(data => { 
                if (data.success) { 
                    currentAssetsOnPage = data.data; 
                    renderTable(currentAssetsOnPage);
                    renderPagination(data.pagination.total_pages, data.pagination.current_page);
                } else { 
                    container.innerHTML = '<div class="loading-container"><p style="color: red;">Error: ' + (data.message || 'Unknown error') + '</p></div>';
                }
            })
            .catch(err => { 
                console.error(err); 
                container.innerHTML = '<div class="loading-container"><p style="color: red;">Failed to load assets. Please refresh the page.</p></div>';
            });
    }
    
    function applyFilters() {
        loadAssets(1);
    }

    document.getElementById('live-search').addEventListener('input', () => {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(applyFilters, 400); 
    });
    document.getElementById('status-filter').addEventListener('change', applyFilters);
    document.getElementById('category-filter').addEventListener('change', applyFilters);
    
    function renderPage(page) {
        loadAssets(page);
    }

    function renderTable(assets) {
        const container = document.getElementById('table-container');
        if (!assets || assets.length === 0) {
            container.innerHTML = `<div style="text-align: center; padding: 5rem 2rem;"><i class="fas fa-boxes" style="font-size: 3.5rem; color: #cbd5e1; margin-bottom: 1.5rem;"></i><h3 style="color: var(--text-primary); font-size: 1.25rem;">No assets found</h3></div>`;
            return;
        }
        let html = `<table><thead><tr><th style="width: 60px; text-align: center;">Img</th><th>Asset Tag & Details</th><th>Category & Location</th><th>Status</th><th>Value</th><th>Actions</th></tr></thead><tbody>`;
        assets.forEach(asset => {
            const statusClass = (asset.Status || '').toLowerCase().replace(/ /g, '');
            const photoHtml = asset.AssetPhoto ? `<img src="${escapeHtml(asset.AssetPhoto)}" style="width: 40px; height: 40px; object-fit: cover; border-radius: 0.375rem; border: 1px solid var(--border-color);">` : `<div style="width: 40px; height: 40px; background: #f1f5f9; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; color: var(--text-secondary);"><i class="fas fa-image"></i></div>`;
            
            let deleteBtn = '';
            if (asset.Status === 'Available') {
                deleteBtn = `<button type="button" class="btn-icon delete-btn" data-tooltip="Delete Asset" onclick="deleteAsset(${asset.AssetID})"><i class="fas fa-trash"></i></button>`;
            } else {
                deleteBtn = `<button type="button" class="btn-icon" data-tooltip="Cannot delete ${asset.Status} asset" style="opacity: 0.4; cursor: not-allowed;" disabled><i class="fas fa-trash"></i></button>`;
            }

            html += `<tr>
                <td style="text-align: center;">${photoHtml}</td>
                <td>
                    <div style="font-weight: 700; color: var(--brand-blue); letter-spacing: 0.5px;">${escapeHtml(asset.AssetTag)}</div>
                    <div style="font-weight: 600; color: var(--text-primary); margin-top: 2px;">${escapeHtml(asset.AssetName)}</div>
                    <div style="font-size: 0.8rem; color: var(--text-secondary); font-family: monospace;">${escapeHtml(asset.SerialNumber || 'No SN')}</div>
                </td>
                <td>
                    <div style="font-weight: 500;">${escapeHtml(asset.CategoryName || 'Uncategorized')}</div>
                    <div style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 2px;"><i class="fas fa-map-marker-alt" style="margin-right: 4px;"></i>${escapeHtml(asset.LocationName || 'No Location')}</div>
                </td>
                <td><span class="badge badge-${statusClass}">${escapeHtml(asset.Status)}</span></td>
                <td><div style="font-weight: 600; color: var(--text-primary);">₱${parseFloat(asset.CurrentValue || 0).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</div></td>
                <td>
                    <div class="action-wrapper">
                        <button type="button" class="btn-icon" data-tooltip="View Profile & History" onclick="viewAsset(${asset.AssetID})"><i class="fas fa-eye"></i></button>
                        <button type="button" class="btn-icon" data-tooltip="Edit Details" onclick="editAsset(${asset.AssetID})"><i class="fas fa-edit"></i></button>
                        ${deleteBtn}
                    </div>
                </td>
            </tr>`;
        });
        html += `</tbody><table>`;
        container.innerHTML = html;
    }
    
    function renderPagination(totalPages, current) {
        const container = document.getElementById('pagination-container');
        if (totalPages <= 1) { container.innerHTML = ''; return; }
        let html = '';
        if (current > 1) html += `<button onclick="renderPage(${current - 1})"><i class="fas fa-chevron-left"></i></button>`;
        for (let i = 1; i <= totalPages; i++) {
            if (i === current) html += `<button class="active" disabled>${i}</button>`;
            else if (Math.abs(i - current) <= 2 || i === 1 || i === totalPages) html += `<button onclick="renderPage(${i})">${i}</button>`;
        }
        if (current < totalPages) html += `<button onclick="renderPage(${current + 1})"><i class="fas fa-chevron-right"></i></button>`;
        container.innerHTML = html;
    }

    function exportAssets() {
        if (!currentAssetsOnPage.length) return Swal.fire('Info', 'No data to export', 'info');
        const search = encodeURIComponent(document.getElementById('live-search').value);
        const status = encodeURIComponent(document.getElementById('status-filter').value);
        const category = encodeURIComponent(document.getElementById('category-filter').value);
        window.location.href = window.location.pathname + `?action=export&search=${search}&status=${status}&category=${category}`;
    }
    
    function openAddModal() {
        document.getElementById('modal-title').innerHTML = '<i class="fas fa-plus-circle" style="color:var(--brand-blue);"></i> Add New Asset';
        document.getElementById('asset-form').reset();
        document.getElementById('asset_id').value = '';
        document.getElementById('action').value = 'add';
        ['category', 'location', 'supplier'].forEach(t => { 
            const hiddenEl = document.getElementById(t+'_id');
            const searchEl = document.getElementById(t+'_search');
            if(hiddenEl) hiddenEl.value = ''; 
            if(searchEl) searchEl.value = ''; 
        });
        document.getElementById('photo-preview').style.display = 'none';
        document.getElementById('photo-placeholder').style.display = 'block';
        document.getElementById('asset_tag').value = generateNextAssetTag();
        document.getElementById('asset-modal').style.display = 'flex';
    }
    
    function editAsset(id) {
        const asset = currentAssetsOnPage.find(a => a.AssetID == id);
        if(!asset) return;
        document.getElementById('modal-title').innerHTML = '<i class="fas fa-edit" style="color:var(--brand-blue);"></i> Edit Asset';
        document.getElementById('asset-form').reset();
        document.getElementById('action').value = 'update';
        document.getElementById('asset_id').value = asset.AssetID;
        document.getElementById('asset_tag').value = asset.AssetTag;
        document.getElementById('serial_number').value = asset.SerialNumber || '';
        document.getElementById('asset_name').value = asset.AssetName;
        document.getElementById('asset_description').value = asset.AssetDescription || '';
        document.getElementById('category_id').value = asset.CategoryID || '';
        document.getElementById('category_search').value = asset.CategoryName || '';
        document.getElementById('location_id').value = asset.LocationID || '';
        document.getElementById('location_search').value = asset.LocationName || '';
        document.getElementById('supplier_id').value = asset.SupplierID || '';
        document.getElementById('supplier_search').value = asset.SupplierName || '';
        document.getElementById('brand').value = asset.Brand || '';
        document.getElementById('model').value = asset.Model || '';
        document.getElementById('color').value = asset.Color || '';
        document.getElementById('purchase_date').value = asset.PurchaseDate || '';
        document.getElementById('purchase_price').value = asset.PurchasePrice || '';
        document.getElementById('current_value').value = asset.CurrentValue || '';
        document.getElementById('warranty_expiry').value = asset.WarrantyExpiry || '';
        document.getElementById('status').value = asset.Status;
        document.getElementById('condition').value = asset.Condition;
        document.getElementById('notes').value = asset.Notes || '';
        
        const preview = document.getElementById('photo-preview');
        const placeholder = document.getElementById('photo-placeholder');
        if (asset.AssetPhoto) { preview.src = asset.AssetPhoto; preview.style.display = 'block'; placeholder.style.display = 'none'; }
        else { preview.src = ''; preview.style.display = 'none'; placeholder.style.display = 'block'; }
        document.getElementById('asset-modal').style.display = 'flex'; 
    }
    
    function viewAsset(id) {
        const asset = currentAssetsOnPage.find(a => a.AssetID == id);
        if(!asset) return;
        
        document.getElementById('view-content').innerHTML = '<div class="loading-container"><div class="spinner"></div></div>';
        document.getElementById('view-modal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_asset_history');
        formData.append('asset_id', id);

        fetch(window.location.pathname, { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let statusClass = (asset.Status || '').toLowerCase().replace(/ /g, '');
                let imageHtml = `<div class="asset-image-placeholder" style="padding: 4rem 0;"><i class="fas fa-box-open"></i></div>`;
                if (asset.AssetPhoto && asset.AssetPhoto.trim() !== '') {
                    // Fixed 100% width and height relies on the parent's strictly defined 260x260 boundaries
                    imageHtml = `<img src="${escapeHtml(asset.AssetPhoto)}" style="width: 100%; height: 100%; object-fit: cover; display: block;" onerror="this.onerror=null; this.parentNode.innerHTML='<div class=\\'asset-image-placeholder\\'><i class=\\'fas fa-box-open\\'></i></div>';">`;
                }

                // Bigger Dynamic QR Code generation (180x180)
               	let borrowUrl = 'https://acccitasset.unaux.com/borrow.php?tag=' + encodeURIComponent(asset.AssetTag);
				let qrCodeUrl = `https://api.qrserver.com/v1/create-qr-code/?size=180x180&data=${encodeURIComponent(borrowUrl)}`;
                
                // Visual Validation for Borrowing Capability
                let borrowStatusHtml = '';
                if (asset.Status === 'Available') {
                    borrowStatusHtml = `<div style="font-size: 0.85rem; color: var(--success); font-weight: 600; margin-bottom: 1rem;"><i class="fas fa-check-circle"></i> Available to Borrow</div>`;
                } else {
                    borrowStatusHtml = `<div style="font-size: 0.85rem; color: var(--danger); font-weight: 600; margin-bottom: 1rem;"><i class="fas fa-times-circle"></i> Cannot Borrow (${escapeHtml(asset.Status)})</div>`;
                }

                let html = `
                    <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid var(--border-color); padding-bottom: 1rem; margin-bottom: 1.5rem;">
                        <div>
                            <div class="view-label">Asset Tag</div>
                            <div style="font-size: 1.6rem; font-weight: 700; color: var(--brand-blue); font-family: monospace; letter-spacing: 1px;">${escapeHtml(asset.AssetTag)}</div>
                        </div>
                        <div>
                            <span class="badge badge-${statusClass}" style="font-size: 0.95rem; padding: 0.5rem 1rem;">${escapeHtml(asset.Status)}</span>
                        </div>
                    </div>
                    
                    <div class="asset-detail-layout">
                        <div class="visual-sidebar" style="display: flex; flex-direction: column; gap: 1.25rem; width: 260px; flex-shrink: 0;">
                            <div class="asset-image-wrapper">
                                ${imageHtml}
                            </div>
                            
                            <div style="background: #fff; border: 1px solid var(--border-color); border-radius: 0.75rem; padding: 1.5rem; text-align: center; box-shadow: 0 1px 2px rgba(0,0,0,0.02);">
                                <img src="${qrCodeUrl}" alt="QR Code" style="width: 160px; height: 160px; margin: 0 auto 0.75rem auto; display: block;">
                                ${borrowStatusHtml}
                                <button type="button" class="btn-action" style="width: 100%; justify-content: center; background: #f8fafc; color: var(--text-primary); border: 1px solid var(--border-color);" onclick="printQR('${escapeHtml(asset.AssetTag)}', '${escapeHtml(asset.AssetName).replace(/'/g, "\\'")}', '${qrCodeUrl}')">
                                    <i class="fas fa-print"></i> Print Label
                                </button>
                            </div>
                        </div>

                        <div class="asset-info-content">
                            <div class="view-grid" style="background: #fff; padding: 1.5rem; border-radius: 0.75rem; border: 1px solid var(--border-color); margin-bottom: 1.25rem;">
                                <div class="view-row" style="grid-column: 1 / -1;">
                                    <div class="view-label">Asset Name</div>
                                    <div class="view-value" style="font-weight: 700; font-size: 1.2rem; color: var(--text-primary); margin-bottom: 0.5rem;">${escapeHtml(asset.AssetName)}</div>
                                </div>
                                <div class="view-row"><div class="view-label">Serial Number</div><div class="view-value" style="font-family: monospace;">${escapeHtml(asset.SerialNumber || '-')}</div></div>
                                <div class="view-row"><div class="view-label">Condition</div><div class="view-value">${escapeHtml(asset.Condition || '-')}</div></div>
                                <div class="view-row"><div class="view-label">Category</div><div class="view-value">${escapeHtml(asset.CategoryName || '-')}</div></div>
                                <div class="view-row"><div class="view-label">Location</div><div class="view-value">${escapeHtml(asset.LocationName || '-')}</div></div>
                                <div class="view-row"><div class="view-label">Brand / Model</div><div class="view-value">${escapeHtml(asset.Brand || '-')} ${escapeHtml(asset.Model ? '/ ' + asset.Model : '')}</div></div>
                                <div class="view-row"><div class="view-label">Supplier</div><div class="view-value">${escapeHtml(asset.SupplierName || '-')}</div></div>
                            </div>
                            
                            <div style="background: #fff; padding: 1.5rem; border-radius: 0.75rem; border: 1px solid var(--border-color); margin-bottom: 1.25rem;">
                                <div class="view-label" style="color: var(--brand-blue); margin-bottom: 1rem;"><i class="fas fa-money-bill-wave" style="margin-right:4px;"></i> Financials & Lifecycle</div>
                                <div class="view-grid" style="grid-template-columns: repeat(auto-fit, minmax(150px, 1fr));">
                                    <div class="view-row"><div class="view-label">Purchase Date</div><div class="view-value">${asset.PurchaseDate ? new Date(asset.PurchaseDate).toLocaleDateString() : '-'}</div></div>
                                    <div class="view-row"><div class="view-label">Warranty Expiry</div><div class="view-value">${asset.WarrantyExpiry ? new Date(asset.WarrantyExpiry).toLocaleDateString() : '-'}</div></div>
                                    <div class="view-row"><div class="view-label">Purchase Price</div><div class="view-value">₱${parseFloat(asset.PurchasePrice || 0).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</div></div>
                                    <div class="view-row"><div class="view-label">Current Value</div><div class="view-value" style="color:var(--text-primary); font-weight:700;">₱${parseFloat(asset.CurrentValue || 0).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2})}</div></div>
                                </div>
                            </div>
                            
                            <div style="background: #fff; padding: 1.5rem; border-radius: 0.75rem; border: 1px solid var(--border-color);">
                                <div class="view-label" style="color:var(--text-secondary); margin-bottom: 0.25rem;">Asset Description</div>
                                <div class="view-value" style="font-weight:500; margin-bottom: 1rem; font-size: 0.95rem;">${escapeHtml(asset.AssetDescription) || '-'}</div>
                                <div class="view-label" style="color:var(--brand-blue); margin-bottom: 0.25rem;">Internal Notes</div>
                                <div class="view-value" style="white-space: pre-wrap; font-size: 0.95rem; color: var(--text-secondary);">${escapeHtml(asset.Notes) || 'No internal notes.'}</div>
                            </div>
                        </div>
                    </div>
                `;

                let assignmentsCount = response.assignments ? response.assignments.length : 0;
                let maintenanceCount = response.maintenance ? response.maintenance.length : 0;

                let asgHtml = '';
                if(assignmentsCount > 0) {
                    asgHtml += `<div class="history-scroll" style="max-height: 250px; overflow-y: auto; padding-right: 0.5rem; text-align: left;">`;
                    response.assignments.forEach(asg => {
                        let aStatusClass = asg.Status === 'Active' ? 'status-inprogress' : (asg.Status === 'Returned' ? 'status-completed' : 'status-cancelled');
                        let returnDate = asg.ActualReturnDate ? new Date(asg.ActualReturnDate).toLocaleDateString() : 'Present';
                        asgHtml += `
                            <div style="background: #fff; border: 1px solid var(--border-color); border-radius: 0.5rem; padding: 1rem; margin-bottom: 0.5rem; display: flex; justify-content: space-between; align-items: center;">
                                <div>
                                    <div style="font-weight: 600; color: var(--text-primary); font-size: 0.9rem;">#ASG-${asg.AssignmentID} - Assigned to <i class="fas fa-user" style="color:var(--text-secondary); font-size: 0.75rem; margin-left: 2px;"></i> ${escapeHtml(asg.AssignedToName)}</div>
                                    <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 4px;">${new Date(asg.AssignedDate).toLocaleDateString()} to ${returnDate} &bull; ${escapeHtml(asg.Purpose || 'No Purpose')}</div>
                                </div>
                                <div style="text-align: right;"><span class="badge ${aStatusClass}">${escapeHtml(asg.Status)}</span></div>
                            </div>
                        `;
                    });
                    asgHtml += `</div>`;
                } else {
                    asgHtml = `<div style="padding: 1.5rem; color: var(--text-secondary); font-style:italic; font-size: 0.85rem; text-align: center; background: #fff; border-radius: 0.5rem; border: 1px solid var(--border-color);"><i class="fas fa-info-circle"></i> No assignment history for this asset.</div>`;
                }

                let mntHtml = '';
                if(maintenanceCount > 0) {
                    mntHtml += `<div class="history-scroll" style="max-height: 250px; overflow-y: auto; padding-right: 0.5rem; text-align: left;">`;
                    response.maintenance.forEach(m => {
                        let mStatusClass = `status-${m.Status.toLowerCase().replace(' ', '-')}`;
                        mntHtml += `
                            <div style="background: #fff; border: 1px solid var(--border-color); border-radius: 0.5rem; padding: 1rem; margin-bottom: 0.5rem; display: flex; justify-content: space-between; align-items: center;">
                                <div>
                                    <div style="font-weight: 600; color: var(--text-primary); font-size: 0.9rem;">#MNT-${m.MaintenanceID} - ${escapeHtml(m.MaintenanceType)}</div>
                                    <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 4px;">${new Date(m.MaintenanceDate).toLocaleDateString()} &bull; ${escapeHtml(m.Description || 'No description')}</div>
                                </div>
                                <div style="text-align: right;"><span class="badge ${mStatusClass}">${escapeHtml(m.Status)}</span></div>
                            </div>
                        `;
                    });
                    mntHtml += `</div>`;
                } else {
                    mntHtml = `<div style="padding: 1.5rem; color: var(--text-secondary); font-style:italic; font-size: 0.85rem; text-align: center; background: #fff; border-radius: 0.5rem; border: 1px solid var(--border-color);"><i class="fas fa-info-circle"></i> No maintenance history for this asset.</div>`;
                }

                html += `
                    <div style="margin-top: 1.5rem;">
                        <div class="tabs-container">
                            <button class="tab-btn active" onclick="switchAssetTab('assignments')" id="btn-tab-assignments"><i class="fas fa-people-carry" style="margin-right: 6px;"></i> Assignments <span class="badge badge-assigned" style="margin-left:4px; padding: 0.1rem 0.4rem;">${assignmentsCount}</span></button>
                            <button class="tab-btn" onclick="switchAssetTab('maintenance')" id="btn-tab-maintenance"><i class="fas fa-tools" style="margin-right: 6px;"></i> Maintenance <span class="badge badge-undermaintenance" style="margin-left:4px; padding: 0.1rem 0.4rem;">${maintenanceCount}</span></button>
                        </div>
                        <div id="tab-assignments" class="tab-content active">${asgHtml}</div>
                        <div id="tab-maintenance" class="tab-content">${mntHtml}</div>
                    </div>
                `;
                document.getElementById('view-content').innerHTML = html;
            } else {
                closeModal('view-modal');
                Swal.fire('Error!', response.message || 'Could not load asset history.', 'error');
            }
        }).catch(err => {
            console.error(err);
            closeModal('view-modal');
            Swal.fire('Error!', 'Network error while loading asset history.', 'error');
        });
    }

    function switchAssetTab(tabName) {
        document.querySelectorAll('.tab-content').forEach(el => el.classList.remove('active'));
        document.querySelectorAll('.tab-btn').forEach(el => el.classList.remove('active'));
        document.getElementById('tab-' + tabName).classList.add('active');
        document.getElementById('btn-tab-' + tabName).classList.add('active');
    }

    function printQR(assetTag, assetName, qrUrl) {
        const printWindow = window.open('', '_blank', 'width=450,height=550');
        printWindow.document.write(`
            <html>
            <head>
                <title>Print Asset Label - ${assetTag}</title>
                <style>
                    body { 
                        font-family: 'Arial', sans-serif; 
                        text-align: center; 
                        margin: 0; 
                        padding: 40px; 
                        display: flex; 
                        justify-content: center; 
                        align-items: center; 
                        min-height: 100vh; 
                        background: #f1f5f9; 
                    }
                    .label-container { 
                        border: 2px dashed #333; 
                        padding: 30px; 
                        background: #fff; 
                        width: 300px; 
                        border-radius: 8px; 
                        box-sizing: border-box;
                    }
                    img { 
                        width: 200px; 
                        height: 200px; 
                        margin-bottom: 15px; 
                    }
                    .tag { 
                        font-size: 24px; 
                        font-weight: bold; 
                        color: #000; 
                        margin-bottom: 5px; 
                        font-family: monospace; 
                    }
                    .name { 
                        font-size: 16px; 
                        color: #555; 
                        font-weight: 600;
                    }
                    @media print {
                        body { background: #fff; align-items: flex-start; padding: 0; margin: 0; }
                        .label-container { border: none; padding: 0; border-radius: 0; }
                    }
                </style>
            </head>
            <body>
                <div class="label-container">
                    <img src="${qrUrl}" alt="QR Code">
                    <div class="tag">${assetTag}</div>
                    <div class="name">${assetName}</div>
                </div>
                <script>
                    window.onload = function() {
                        setTimeout(function() {
                            window.print();
                            window.close();
                        }, 500); // Slight delay to ensure the remote QR image is fully loaded before printing
                    }
                <\/script>
            </body>
            </html>
        `);
        printWindow.document.close();
    }
    
    function deleteAsset(id) {
        Swal.fire({ title: 'Delete Asset?', text: 'This action cannot be undone.', icon: 'warning', showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Yes, Delete' }).then((r) => {
            if (r.isConfirmed) {
                fetch(window.location.pathname, { method: 'POST', body: new URLSearchParams({action: 'delete', id: id}) })
                .then(res => res.json())
                .then(d => { 
                    if(d.success) { 
                        Swal.fire('Deleted!', d.message, 'success'); 
                        loadAssets(currentPage); 
                    } else { 
                        Swal.fire('Error!', d.message, 'error'); 
                    } 
                });
            }
        });
    }
    
    document.getElementById('asset-form').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('submit-btn');
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...'; btn.disabled = true;
        fetch(window.location.pathname, { method: 'POST', body: new FormData(this) })
            .then(res => res.json())
            .then(d => { 
                if (d.success) { 
                    closeModal('asset-modal'); 
                    Swal.fire({title: 'Success!', text: d.message, icon: 'success', timer: 1500, showConfirmButton: false}); 
                    loadAssets(currentPage); 
                } else { 
                    Swal.fire('Error!', d.message, 'error'); 
                } 
            })
            .catch(err => {
                Swal.fire('Error!', 'Network error occurred. Please try again.', 'error');
                console.error(err);
            })
            .finally(() => { 
                btn.innerHTML = '<i class="fas fa-save" style="margin-right: 6px;"></i> Save Asset'; 
                btn.disabled = false; 
            });
    });
    
    function closeModal(id) { document.getElementById(id).style.display = 'none'; }
    function escapeHtml(str) { if (!str) return ''; const div = document.createElement('div'); div.textContent = str; return div.innerHTML; }
    window.onclick = function(e) { if (e.target.classList.contains('modal')) e.target.style.display = 'none'; }
    
    // Initial Load
    document.addEventListener('DOMContentLoaded', () => loadAssets(1));
</script>
</body>
</html>