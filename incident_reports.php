<?php
// incident_reports.php
session_start();
require_once 'db.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'Employee';

// Fetch the current user's precise approval permissions for incidents
$perm_stmt = $conn->prepare("SELECT CanEvaluateIncident, CanNoteIncident, CanBudgetNoteIncident, CanApproveIncident FROM Users WHERE UserID = ?");
$perm_stmt->bind_param("i", $user_id);
$perm_stmt->execute();
$perms = $perm_stmt->get_result()->fetch_assoc();
$can_evaluate = !empty($perms['CanEvaluateIncident']) ? 1 : 0;
$can_note = !empty($perms['CanNoteIncident']) ? 1 : 0;
$can_budget = !empty($perms['CanBudgetNoteIncident']) ? 1 : 0;
$can_approve = !empty($perms['CanApproveIncident']) ? 1 : 0;
$has_approval_rights = ($can_evaluate || $can_note || $can_budget || $can_approve) ? true : false;
$perm_stmt->close();

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// --- BULLETPROOF AUDIT LOG HELPER ---
function recordAuditLog($conn, $asset_id, $action, $user_id, $notes = '') {
    if (empty($asset_id) || $asset_id == 0) return false; 
    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr($_SERVER['REMOTE_ADDR'], 0, 45) : 'UNKNOWN';
    $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : 'UNKNOWN';
    $asset_id_int = (int)$asset_id;
    $user_id_int = (int)$user_id;
    
    $log_stmt = $conn->prepare("INSERT INTO AssetAuditLog (AssetID, Action, ChangedBy, IPAddress, UserAgent, Notes) VALUES (?, ?, ?, ?, ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param("isisss", $asset_id_int, $action, $user_id_int, $ip, $user_agent, $notes);
        $log_stmt->execute();
        $log_stmt->close();
    }
}

// --- CSV EXPORT ---
if ($action === 'export') {
    $search = $_GET['search'] ?? '';
    $type = $_GET['type'] ?? '';
    $status = $_GET['status'] ?? '';

    $where = ["1=1"];
    $params = [];
    $types = "";

    // Elevate query view if user does not have approval rights
    if ($user_role !== 'Admin' && !$has_approval_rights) {
        $where[] = "i.ReportedBy = ?";
        $params[] = $user_id;
        $types .= "i";
    }

    if (!empty($search)) {
        $where[] = "(a.AssetTag LIKE ? OR a.AssetName LIKE ? OR u.Username LIKE ? OR u.FullName LIKE ? OR i.Description LIKE ? OR i.AdminComments LIKE ?)";
        $searchTerm = "%$search%";
        array_push($params, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
        $types .= "ssssss";
    }
    if (!empty($type)) {
        $where[] = "i.IncidentType = ?";
        $params[] = $type;
        $types .= "s";
    }
    if (!empty($status)) {
        $where[] = "i.Status = ?";
        $params[] = $status;
        $types .= "s";
    }

    $whereClause = implode(" AND ", $where);

    $sql = "
        SELECT i.IncidentID, a.AssetTag, a.AssetName, 
               COALESCE(u.FullName, u.Username) as ReporterName,
               i.IncidentType, i.Description, i.Status, i.ReportDate, i.AdminComments
        FROM AssetIncidents i
        JOIN Assets a ON i.AssetID = a.AssetID
        LEFT JOIN Users u ON i.ReportedBy = u.UserID
        WHERE $whereClause
        ORDER BY i.ReportDate DESC
    ";
    
    $stmt = $conn->prepare($sql);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    
    recordAuditLog($conn, null, 'VIEW', $user_id, "Exported Incident Reports to CSV.");
    
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Incident_Reports_' . date('Y-m-d') . '.csv');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Incident ID', 'Asset Tag', 'Asset Name', 'Reported By', 'Incident Type', 'Description', 'Status', 'Date Reported', 'Admin Resolution / Comments']);
    
    while ($row = $result->fetch_assoc()) {
        fputcsv($output, [
            '#INC-' . $row['IncidentID'],
            $row['AssetTag'],
            $row['AssetName'],
            $row['ReporterName'],
            $row['IncidentType'],
            $row['Description'],
            $row['Status'],
            $row['ReportDate'],
            $row['AdminComments']
        ]);
    }
    fclose($output);
    exit();
}

// --- AJAX GET HANDLERS (Server-Side Pagination) ---
if (isset($_GET['ajax'])) {
    if ($_GET['ajax'] == 'get_incidents') {
        $page = max(1, intval($_GET['page'] ?? 1));
        $limit = max(1, intval($_GET['limit'] ?? 10));
        $offset = ($page - 1) * $limit;

        $search = $_GET['search'] ?? '';
        $type = $_GET['type'] ?? '';
        $status = $_GET['status'] ?? '';

        $where = ["1=1"];
        $params = [];
        $types = "";

        if ($user_role !== 'Admin' && !$has_approval_rights) {
            $where[] = "i.ReportedBy = ?";
            $params[] = $user_id;
            $types .= "i";
        }

        if (!empty($search)) {
            $where[] = "(a.AssetTag LIKE ? OR a.AssetName LIKE ? OR u.Username LIKE ? OR u.FullName LIKE ? OR i.Description LIKE ? OR i.AdminComments LIKE ?)";
            $searchTerm = "%$search%";
            array_push($params, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
            $types .= "ssssss";
        }
        if (!empty($type)) {
            $where[] = "i.IncidentType = ?";
            $params[] = $type;
            $types .= "s";
        }
        if (!empty($status)) {
            $where[] = "i.Status = ?";
            $params[] = $status;
            $types .= "s";
        }

        $whereClause = implode(" AND ", $where);

        $countSql = "
            SELECT COUNT(*) as total 
            FROM AssetIncidents i
            JOIN Assets a ON i.AssetID = a.AssetID
            LEFT JOIN Users u ON i.ReportedBy = u.UserID
            WHERE $whereClause
        ";
        $countStmt = $conn->prepare($countSql);
        if (!empty($params)) {
            $countStmt->bind_param($types, ...$params);
        }
        $countStmt->execute();
        $totalResult = $countStmt->get_result()->fetch_assoc();
        $totalRecords = $totalResult['total'];
        $totalPages = ceil($totalRecords / $limit);

        $sql = "
            SELECT i.*, 
                   a.AssetTag, a.AssetName, a.AssetPhoto, a.ImagePath,
                   COALESCE(u.FullName, u.Username) as ReporterName,
                   COALESCE(uE.FullName, uE.Username) as EvaluatorName,
                   COALESCE(uN.FullName, uN.Username) as NoterName,
                   COALESCE(uB.FullName, uB.Username) as BudgetNoterName,
                   COALESCE(uA.FullName, uA.Username) as ApproverName
            FROM AssetIncidents i
            JOIN Assets a ON i.AssetID = a.AssetID
            LEFT JOIN Users u ON i.ReportedBy = u.UserID
            LEFT JOIN Users uE ON i.EvaluatedBy = uE.UserID
            LEFT JOIN Users uN ON i.NotedBy = uN.UserID
            LEFT JOIN Users uB ON i.BudgetNotedBy = uB.UserID
            LEFT JOIN Users uA ON i.ApprovedBy = uA.UserID
            WHERE $whereClause
            ORDER BY i.ReportDate DESC
            LIMIT ? OFFSET ?
        ";
        
        $stmt = $conn->prepare($sql);
        $queryParams = $params;
        $queryParams[] = $limit;
        $queryParams[] = $offset;
        $queryTypes = $types . "ii";
        
        $stmt->bind_param($queryTypes, ...$queryParams);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $incidents = [];
        while ($row = $result->fetch_assoc()) {
            $incidents[] = $row;
        }
        
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'data' => $incidents,
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'total_records' => $totalRecords,
                'limit' => $limit
            ]
        ]);
        exit();
    }
}

// Log View Action
if (isset($_POST['action']) && $_POST['action'] == 'log_view') {
    $asset_id = intval($_POST['asset_id']);
    $incident_id = intval($_POST['incident_id']);
    recordAuditLog($conn, $asset_id, 'VIEW', $user_id, "Viewed details for Incident Report #INC-{$incident_id}.");
    echo json_encode(['success' => true]);
    exit();
}

// --- AJAX POST HANDLERS FOR PROCESSING INCIDENT ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && $action == 'process') {
    if ($user_role !== 'Admin' && !$has_approval_rights) {
        echo json_encode(['success' => false, 'message' => 'Unauthorized action.']);
        exit();
    }

    $incident_id = intval($_POST['incident_id']);
    $asset_id = intval($_POST['asset_id']);
    $status = $_POST['status']; // Evaluated, Noted, Budget Noted, Approved, Approve All, Rejected, Cancelled, Resolved
    $asset_status = $_POST['asset_status'];
    
    // STRICT OVERRIDE CHECK: Only Admins can use 'Approve All'
    if ($status === 'Approve All' && $user_role !== 'Admin') { 
        echo json_encode(['success' => false, 'message' => 'Only Administrators can override and bypass the approval steps.']); 
        exit; 
    }

    // Strict Backend Validation against the DB Permissions
    if ($status === 'Evaluated' && $can_evaluate != 1 && $user_role !== 'Admin') { echo json_encode(['success' => false, 'message' => 'You do not have permission to Evaluate incident reports.']); exit; }
    if ($status === 'Noted' && $can_note != 1 && $user_role !== 'Admin') { echo json_encode(['success' => false, 'message' => 'You do not have permission to Note incident reports.']); exit; }
    if ($status === 'Budget Noted' && $can_budget != 1 && $user_role !== 'Admin') { echo json_encode(['success' => false, 'message' => 'You do not have permission for Budget Notation on incident reports.']); exit; }
    if (in_array($status, ['Approved', 'Resolved']) && $can_approve != 1 && $user_role !== 'Admin') { echo json_encode(['success' => false, 'message' => 'You do not have permission to Final Approve/Resolve incident reports.']); exit; }

    // Compile Investigation Data into JSON
    $investigation_data = [
        'cause' => $_POST['cause'] ?? 'Unknown',
        'responsibility' => $_POST['responsibility'] ?? 'Unknown',
        'policy_followed' => isset($_POST['policy_followed']) ? 'Yes' : 'No',
        'recoverable' => isset($_POST['recoverable']) ? 'Yes' : 'No',
        'cctv' => isset($_POST['cctv']) ? 'Yes' : 'N/A',
        'police' => isset($_POST['police']) ? 'Yes' : 'N/A',
        'wiped' => isset($_POST['wiped']) ? 'Yes' : 'N/A',
        'repair_cost' => $_POST['repair_cost'] ?? '0.00',
        'replacement_cost' => $_POST['replacement_cost'] ?? '0.00',
        'insurance' => isset($_POST['insurance']) ? 'Yes' : 'No',
        'liability' => isset($_POST['liability']) ? 'Yes' : 'No',
        'writeoff' => isset($_POST['writeoff']) ? 'Yes' : 'No',
        'resolution_action' => $_POST['resolution_action'] ?? 'Pending',
        'admin_notes' => trim($_POST['admin_notes'] ?? '')
    ];
    $admin_comments_json = json_encode($investigation_data);
    
    $conn->begin_transaction();
    try {
        if ($status === 'Approve All') {
            $update_sql = "UPDATE AssetIncidents SET Status = 'Approved', AdminComments = ?, 
                           EvaluatedBy = IFNULL(EvaluatedBy, ?), EvaluatedDate = IFNULL(EvaluatedDate, NOW()),
                           NotedBy = IFNULL(NotedBy, ?), NotedDate = IFNULL(NotedDate, NOW()),
                           BudgetNotedBy = IFNULL(BudgetNotedBy, ?), BudgetNotedDate = IFNULL(BudgetNotedDate, NOW()),
                           ApprovedBy = ?, ApprovalDate = NOW() 
                           WHERE IncidentID = ?";
            $params = [$admin_comments_json, $user_id, $user_id, $user_id, $user_id, $incident_id];
            $types = "siiiii";
        } else {
            $update_sql = "UPDATE AssetIncidents SET Status = ?, AdminComments = ? ";
            $params = [$status, $admin_comments_json];
            $types = "ss";

            if ($status === 'Evaluated') {
                $update_sql .= ", EvaluatedBy = ?, EvaluatedDate = NOW() ";
                array_push($params, $user_id); $types .= "i";
            } elseif ($status === 'Noted') {
                $update_sql .= ", NotedBy = ?, NotedDate = NOW() ";
                array_push($params, $user_id); $types .= "i";
            } elseif ($status === 'Budget Noted') {
                $update_sql .= ", BudgetNotedBy = ?, BudgetNotedDate = NOW() ";
                array_push($params, $user_id); $types .= "i";
            } elseif (in_array($status, ['Approved', 'Rejected', 'Resolved'])) {
                $update_sql .= ", ApprovedBy = ?, ApprovalDate = NOW() ";
                array_push($params, $user_id); $types .= "i";
            }
            
            $update_sql .= " WHERE IncidentID = ?";
            array_push($params, $incident_id); $types .= "i";
        }

        $stmt = $conn->prepare($update_sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        
        // Always update the Physical Asset Status as designated by the workflow
        $update_asset = $conn->prepare("UPDATE Assets SET Status = ? WHERE AssetID = ?");
        $update_asset->bind_param("si", $asset_status, $asset_id);
        $update_asset->execute();
        
        $log_status = ($status === 'Approve All') ? 'Approved (Fast-Tracked)' : $status;
        recordAuditLog($conn, $asset_id, 'UPDATE', $user_id, "Processed Incident #INC-{$incident_id}. Status advanced to: {$log_status}. Action: {$investigation_data['resolution_action']}.");

        $conn->commit();
        echo json_encode(['success' => true, 'message' => 'Incident ticket and asset status updated successfully.']);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    }
    exit();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Incident Reports - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7;
            --brand-blue-light: #e0f2fe; --success: #10b981; --warning: #f59e0b; --danger: #ef4444;
            --purple: #8b5cf6;
            --modal-overlay: rgba(15, 23, 42, 0.5);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; display: flex; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; transition: all 0.3s ease; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.25rem 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; gap: 1rem; align-items: center; justify-content: space-between; flex-wrap: wrap; }
        
        .search-filters-group { display: flex; gap: 1rem; flex: 1; flex-wrap: wrap; align-items: center; }
        
        .search-box { flex: 1; min-width: 250px; position: relative; }
        .search-box i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); }
        .search-box input { width: 100%; padding: 0.65rem 1rem 0.65rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); outline: none; transition: 0.2s;}
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .filter-box select { padding: 0.65rem 2rem 0.65rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); cursor: pointer; outline: none; appearance: none; background: #fff url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e") no-repeat right 0.75rem center / 1em; }
        .filter-box select:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .action-buttons { display: flex; gap: 0.75rem; flex-wrap: wrap; margin-left: auto; }
        .btn-action { border: none; padding: 0.65rem 1.25rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; font-size: 0.95rem; }
        .btn-export { background: #10b981; color: white; }
        .btn-export:hover { background: #059669; box-shadow: 0 4px 6px -1px rgba(16, 185, 129, 0.2); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.05em;}
        tr.incident-row { transition: background-color 0.2s; }
        tr.incident-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.3rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 600; display: inline-block; background: #f8fafc; border: 1px solid var(--border-color); }
        .status-pending { color: #64748b; border-color: #e2e8f0; background: #f8fafc;}
        .status-evaluated { color: #d97706; border-color: #fde68a; background: #fffbeb;}
        .status-noted { color: #0284c7; border-color: #bae6fd; background: #f0f9ff;}
        .status-budget-noted { color: #4f46e5; border-color: #c7d2fe; background: #faf5ff;}
        .status-approved, .status-resolved { color: #10b981; border-color: #6ee7b7; background: #ecfdf5;}
        .status-rejected { color: #dc2626; border-color: #fecaca; background: #fef2f2;}
        .status-inprogress { color: #8b5cf6; border-color: #ddd6fe; background: #f3e8ff;}
        .status-cancelled { color: #64748b; text-decoration: line-through;}
        
        .type-badge { font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px; padding: 0.2rem 0.5rem; border-radius: 0.25rem; background: var(--bg-color); border: 1px solid var(--border-color); color: var(--text-secondary); }
        .type-lost { color: var(--danger); border-color: #fca5a5; background: #fef2f2; }

        .btn-icon { background: #f1f5f9; border: none; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-size: 0.9rem; width: 36px; height: 36px; border-radius: 0.5rem; display: inline-flex; align-items: center; justify-content: center; margin-right:4px;}
        .btn-icon:hover { background: #e2e8f0; color: var(--brand-blue); }

        .loading-container { display: flex; flex-direction: column; align-items: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .pagination { display: flex; justify-content: center; gap: 0.5rem; margin-top: 2rem; }
        .pagination button { padding: 0.5rem 1rem; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 0.5rem; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-weight: 500; }
        .pagination button:hover:not(:disabled) { background: #f8fafc; color: var(--brand-blue); }
        .pagination button.active { background: var(--brand-blue-light); color: var(--brand-blue); border-color: var(--brand-blue-light); }

        /* Unified Premium Modal */
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: var(--modal-overlay); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 1rem; }
        .modal-content { background: var(--card-bg); border-radius: 1.25rem; width: 100%; max-width: 900px; max-height: 90vh; display: flex; flex-direction: column; position: relative; border: 1px solid rgba(255,255,255,0.5); box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); animation: modalPopIn 0.3s cubic-bezier(0.16, 1, 0.3, 1); overflow: hidden; }
        @keyframes modalPopIn { 0% { transform: scale(0.95) translateY(10px); opacity: 0; } 100% { transform: scale(1) translateY(0); opacity: 1; } }
        
        .modal-header { padding: 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: #ffffff; flex-shrink: 0; }
        .modal-header h2 { font-size: 1.25rem; font-weight: 700; color: var(--text-primary); margin:0; display: flex; align-items: center; gap: 0.5rem;}
        .close-modal { background: #f1f5f9; border: none; color: var(--text-secondary); font-size: 1.1rem; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s;}
        .close-modal:hover { background: #fee2e2; color: var(--danger); transform: rotate(90deg); }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; background: #f8fafc; }
        .modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; }
        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem; background: #ffffff; flex-shrink: 0; }

        .form-section { background: #ffffff; padding: 1.5rem; border-radius: 1rem; border: 1px solid var(--border-color); margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(0,0,0,0.02);}
        .form-section-title { font-size: 0.95rem; font-weight: 700; color: var(--brand-blue); margin-bottom: 1.25rem; display: flex; align-items: center; gap: 8px; border-bottom: 1px dashed var(--border-color); padding-bottom: 0.75rem;}

        .form-row { display: grid; gap: 1rem; margin-bottom: 1rem; }
        .form-row.double { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); }
        
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-size: 0.8rem; font-weight: 600; margin-bottom: 0.4rem; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.05em; }
        .form-group select, .form-group input, .form-group textarea { padding: 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.95rem; font-family: 'Inter', sans-serif; outline: none; transition: 0.2s; background: #f8fafc; color: var(--text-primary); font-weight: 500;}
        .form-group select:focus, .form-group input:focus, .form-group textarea:focus { border-color: var(--brand-blue); background: #ffffff; box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .form-group textarea { resize: vertical; min-height: 80px; }

        .checkbox-group { display: flex; align-items: center; gap: 0.5rem; margin-bottom: 0.5rem;}
        .checkbox-group input { width: 16px; height: 16px; accent-color: var(--brand-blue); cursor: pointer;}
        .checkbox-group label { font-size: 0.9rem; font-weight: 500; color: var(--text-primary); text-transform: none; letter-spacing: normal; margin: 0; cursor: pointer;}

        .btn-submit, .btn-cancel { border: none; padding: 0.8rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; font-size: 0.95rem; transition: 0.2s; display: flex; align-items: center; gap: 6px;}
        .btn-submit { background: var(--brand-blue); color: white; box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); transform: translateY(-1px); }
        .btn-cancel { background: #f1f5f9; color: var(--text-secondary); }
        .btn-cancel:hover { background: #e2e8f0; color: var(--text-primary); }

        /* Layout for Profile-Style Modals */
        .modal-body-top { display: flex; gap: 1.5rem; align-items: stretch; margin-bottom: 1rem; }
        .incident-photo-sidebar { width: 180px; flex-shrink: 0; display: flex; flex-direction: column; }
        .incident-photo-preview { width: 100%; flex: 1; min-height: 200px; border-radius: 0.75rem; border: 1px solid var(--border-color); background: #f1f5f9; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; position: relative; }
        .incident-photo-preview img { width: 100%; height: 100%; object-fit: cover; display: block; position: absolute; top:0; left:0;}
        .incident-photo-preview i { font-size: 2.5rem; color: #cbd5e1; margin-bottom: 0.5rem; }
        .incident-fields-main { flex: 1; display: flex; flex-direction: column; }

        .view-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.75rem; text-transform: uppercase; margin-bottom: 0.35rem; letter-spacing: 0.05em; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; word-break: break-word;}
        
        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; align-items: center; justify-content: center; }

        /* Timeline specific CSS */
        .approval-timeline { margin-top: 1rem; padding-left: 0.5rem; border-left: 2px solid var(--border-color); }
        .timeline-item { position: relative; padding-left: 1.5rem; margin-bottom: 1.5rem; }
        .timeline-item:last-child { margin-bottom: 0; }
        .timeline-item::before {
            content: ''; position: absolute; left: -0.55rem; top: 0.25rem; width: 1rem; height: 1rem;
            border-radius: 50%; background: #fff; border: 2px solid var(--border-color);
        }
        .timeline-item.completed::before { background: var(--brand-blue); border-color: var(--brand-blue); }
        .timeline-item.approved::before { background: var(--success); border-color: var(--success); }
        .timeline-item.rejected::before { background: var(--danger); border-color: var(--danger); }
        .timeline-item.pending::before { background: #f8fafc; border-color: #e2e8f0; }
        
        .timeline-item-title { font-weight: 600; font-size: 0.9rem; color: var(--text-primary); margin-bottom: 0.25rem; }
        .timeline-item.pending .timeline-item-title { color: var(--text-secondary); }
        .timeline-item-meta { font-size: 0.8rem; color: var(--text-secondary); }

        @media (max-width: 768px) { 
            .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } 
            .view-grid { grid-template-columns: 1fr; } 
            .modal-body-top { flex-direction: column; }
            .incident-photo-sidebar { width: 100%; }
            .incident-photo-preview { min-height: 180px; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-exclamation-circle" style="color: var(--danger);"></i> Incident Reports</h1>
                <p>Review, investigate, and process employee reports for lost, stolen, or damaged assets.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-filters-group">
                <div class="search-box">
                    <i class="fas fa-search"></i>
                    <input type="text" id="live-search" placeholder="Search by ID, asset, reporter, or status..." autocomplete="off">
                </div>

                <div class="filter-box">
                    <select id="type-filter">
                        <option value="">All Types</option>
                        <option value="Lost">Lost / Stolen</option>
                        <option value="Damaged">Damaged</option>
                        <option value="Malfunctioning">Malfunctioning</option>
                    </select>
                </div>

                <div class="filter-box">
                    <select id="status-filter">
                        <option value="">All Statuses</option>
                        <option value="Pending">Pending</option>
                        <option value="Evaluated">Evaluated</option>
                        <option value="Noted">Noted</option>
                        <option value="Budget Noted">Budget Noted</option>
                        <option value="Approved">Approved</option>
                        <option value="In Progress">In Progress</option>
                        <option value="Resolved">Resolved</option>
                        <option value="Cancelled">Cancelled</option>
                    </select>
                </div>
            </div>

            <div class="action-buttons">
                <button class="btn-action btn-export" onclick="exportReport()"><i class="fas fa-file-csv"></i> Export Data</button>
            </div>
        </div>

        <div class="table-card">
            <div id="table-container">
                <div class="loading-container"><div class="spinner"></div></div>
            </div>
        </div>
        <div id="pagination-container" class="pagination"></div>
    </div>
</div>

<div id="viewProcessModal" class="modal">
    <div class="modal-content" style="max-width: 900px;">
        <div id="vp-loader" class="modal-loader-overlay"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2><i class="fas fa-exclamation-circle" style="color: var(--danger); margin-right: 8px;"></i> Incident Details</h2>
            <button type="button" onclick="closeModal('viewProcessModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <div class="modal-form-wrapper">
            <div class="modal-body">
                <div id="vp-viewContent"></div>

                <?php if ($user_role === 'Admin' || $has_approval_rights): ?>
                <form id="processForm" style="display:none; margin-top: 1.5rem; border-top: 2px dashed var(--border-color); padding-top: 1.5rem;">
                    <input type="hidden" name="action" value="process">
                    <input type="hidden" id="process_incident_id" name="incident_id">
                    <input type="hidden" id="process_asset_id" name="asset_id">
                    
                    <div class="form-section-title" style="color:var(--brand-blue);"><i class="fas fa-tasks" style="margin-right:4px;"></i> Admin Processing & Investigation</div>
                    
                    <div class="form-row double">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Next Step / Action <span style="color:var(--danger)">*</span></label>
                            <select name="status" id="process_status" required style="border-color: var(--brand-blue); border-width: 2px; font-weight: 600;">
                                </select>
                        </div>
                    </div>

                    <div style="margin-top: 1rem;">
                        <div class="form-row double">
                            <div class="form-group">
                                <label>Root Cause</label>
                                <select name="cause">
                                    <option value="Unknown">Unknown / Pending Investigation</option>
                                    <option value="Accident">Accident</option>
                                    <option value="Negligence">Employee Negligence</option>
                                    <option value="Wear and Tear">Normal Wear & Tear</option>
                                    <option value="Theft">Theft / Break-in</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Primary Responsibility</label>
                                <select name="responsibility">
                                    <option value="Unknown">Unknown</option>
                                    <option value="Employee">Assigned Employee</option>
                                    <option value="Third Party">Third Party / Public</option>
                                    <option value="Company">Company Liability</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-row double" style="margin-top: 1rem;">
                            <div class="checkbox-group"><input type="checkbox" name="policy_followed" id="policy_followed"><label for="policy_followed">Company Policy Followed</label></div>
                            <div class="checkbox-group"><input type="checkbox" name="recoverable" id="recoverable"><label for="recoverable">Asset is Recoverable / Repairable</label></div>
                        </div>
                        
                        <div id="stolen_checklist" style="display: none; margin-top: 1rem; padding: 1rem; background: #fef2f2; border: 1px solid #fca5a5; border-radius: 0.5rem;">
                            <div class="view-label" style="color: var(--danger); margin-bottom: 0.5rem;"><i class="fas fa-shield-alt"></i> Security Protocol (Lost/Stolen)</div>
                            <div class="form-row double" style="margin-bottom:0;">
                                <div class="checkbox-group"><input type="checkbox" name="cctv" id="cctv"><label for="cctv">CCTV Checked</label></div>
                                <div class="checkbox-group"><input type="checkbox" name="police" id="police"><label for="police">Police Report Filed</label></div>
                                <div class="checkbox-group"><input type="checkbox" name="wiped" id="wiped"><label for="wiped">Device Remotely Wiped</label></div>
                            </div>
                        </div>
                    </div>

                    <div style="margin-top: 1.5rem; border-top: 1px dashed var(--border-color); padding-top: 1.5rem;">
                        <div class="form-section-title" style="color:var(--purple);"><i class="fas fa-money-bill-wave" style="margin-right:4px;"></i> Financial & Compliance Review</div>
                        <div class="form-row double">
                            <div class="form-group">
                                <label>Est. Repair Cost (₱)</label>
                                <input type="number" step="0.01" name="repair_cost" placeholder="0.00">
                            </div>
                            <div class="form-group">
                                <label>Replacement Cost (₱)</label>
                                <input type="number" step="0.01" name="replacement_cost" placeholder="0.00">
                            </div>
                        </div>
                        <div class="form-row double" style="margin-top: 1rem;">
                            <div class="checkbox-group"><input type="checkbox" name="insurance" id="insurance"><label for="insurance">Insurance Claim Eligible</label></div>
                            <div class="checkbox-group"><input type="checkbox" name="liability" id="liability"><label for="liability">Employee Financially Liable</label></div>
                            <div class="checkbox-group"><input type="checkbox" name="writeoff" id="writeoff"><label for="writeoff">Write-off / Impair Value</label></div>
                        </div>
                    </div>

                    <div style="margin-top: 1.5rem; border-top: 1px dashed var(--border-color); padding-top: 1.5rem;">
                        <div class="form-row double">
                            <div class="form-group" style="margin-bottom:1rem;">
                                <label>Resolution Action Taken</label>
                                <select name="resolution_action" required>
                                    <option value="Pending">Pending Action</option>
                                    <option value="Repair Asset">Repair Asset</option>
                                    <option value="Replace Asset">Replace Asset</option>
                                    <option value="Recover Item">Recover Item</option>
                                    <option value="Dispose">Dispose (Written Off)</option>
                                    <option value="Charge Employee">Charge Employee for Value</option>
                                </select>
                            </div>
                            <div class="form-group" style="margin-bottom:1rem;">
                                <label>New Physical Asset Status</label>
                                <select name="asset_status" id="process_asset_status" required style="border-color: var(--brand-blue); background: #f0f9ff;">
                                    <option value="Lost">Lost / Missing</option>
                                    <option value="Damaged">Damaged (Unusable)</option>
                                    <option value="Under Maintenance">Under Maintenance (Repairing)</option>
                                    <option value="Available">Available (Recovered/Fixed)</option>
                                    <option value="Assigned">Assigned (Still with user)</option>
                                    <option value="Retired">Retired (Disposed)</option>
                                </select>
                            </div>
                        </div>
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Admin Comments / Notes</label>
                            <textarea name="admin_notes" id="process_comments" placeholder="Summarize findings or notes for the next approver..."></textarea>
                        </div>
                    </div>
                </form>
                <?php endif; ?>
            </div>
            
            <div class="modal-actions">
                <button type="button" onclick="closeModal('viewProcessModal')" class="btn-cancel">Close</button>
                <?php if ($user_role === 'Admin' || $has_approval_rights): ?>
                <button type="button" id="btn-save-process" onclick="document.getElementById('processForm').dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));" class="btn-submit" style="display:none;"><i class="fas fa-save"></i> Save & Proceed</button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
    const userRole = '<?php echo $user_role; ?>';
    const hasApprovalRights = <?php echo $has_approval_rights ? 'true' : 'false'; ?>;
    
    const userPerms = {
        canEvaluate: <?= $can_evaluate ?>,
        canNote: <?= $can_note ?>,
        canBudget: <?= $can_budget ?>,
        canApprove: <?= $can_approve ?>
    };

    let currentIncidentsOnPage = [];
    let currentPage = 1;
    const itemsPerPage = 10;
    let searchTimeout;

    function tryParseJSON(jsonString) {
        try {
            var o = JSON.parse(jsonString);
            if (o && typeof o === "object") return o;
        } catch (e) { }
        return false;
    }

    function formatTime(timeString) {
        if (!timeString) return '';
        let parts = timeString.split(':');
        if (parts.length < 2) return timeString;
        let d = new Date();
        d.setHours(parts[0], parts[1], 0);
        return d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' });
    }

    function loadIncidents(page = 1) {
        currentPage = page;
        const container = document.getElementById('table-container');
        container.innerHTML = '<div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Loading incidents...</p></div>';

        const search = encodeURIComponent(document.getElementById('live-search').value);
        const type = encodeURIComponent(document.getElementById('type-filter').value);
        const status = encodeURIComponent(document.getElementById('status-filter').value);

        const url = `incident_reports.php?ajax=get_incidents&page=${page}&limit=${itemsPerPage}&search=${search}&type=${type}&status=${status}&_t=` + new Date().getTime();

        fetch(url)
            .then(res => res.json())
            .then(data => { 
                if (data.success) {
                    currentIncidentsOnPage = data.data; 
                    renderTable(currentIncidentsOnPage); 
                    renderPagination(data.pagination.total_pages, data.pagination.current_page);
                } else {
                    container.innerHTML = '<div class="loading-container"><p style="color: red;">Error: ' + (data.message || 'Unknown error') + '</p></div>';
                }
            })
            .catch(err => {
                console.error(err);
                container.innerHTML = '<div class="loading-container"><p style="color: red;">Failed to load incidents. Please refresh the page.</p></div>';
            });
    }

    function applyFilters() { loadIncidents(1); }
    function renderPage(page) { loadIncidents(page); }

    document.getElementById('live-search').addEventListener('input', () => {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(applyFilters, 400);
    });
    document.getElementById('type-filter').addEventListener('change', applyFilters);
    document.getElementById('status-filter').addEventListener('change', applyFilters);
    
    function renderTable(incidents) {
        const container = document.getElementById('table-container');
        if (!incidents || !incidents.length) {
            container.innerHTML = `<div style="text-align: center; padding: 5rem 2rem;"><i class="fas fa-shield-alt" style="font-size: 3.5rem; color: #cbd5e1; margin-bottom: 1.5rem;"></i><h3 style="color: var(--text-primary); font-size: 1.25rem;">No incidents reported</h3></div>`;
            return;
        }
        
        let html = `<table><thead><tr><th>ID & Date</th><th>Asset Details</th><th>Reported By</th><th>Issue Type</th><th>Status</th><th>Actions</th></tr></thead><tbody>`;
            
        incidents.forEach(inc => {
            let statusClass = `status-${inc.Status.toLowerCase().replace(' ', '-')}`;
            let typeClass = inc.IncidentType === 'Lost' ? 'type-lost' : '';
            let dateFormatted = new Date(inc.ReportDate).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year:'numeric' });
            
            html += `
                <tr class="incident-row">
                    <td>
                        <div style="font-weight: 700; color: var(--danger);">#INC-${inc.IncidentID}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top:2px;">${dateFormatted}</div>
                    </td>
                    <td>
                        <div style="font-weight: 600; font-family: monospace; color: var(--brand-blue);">${escapeHtml(inc.AssetTag)}</div>
                        <div style="font-size: 0.85rem; font-weight: 500; color: var(--text-secondary); margin-top:2px;">${escapeHtml(inc.AssetName)}</div>
                    </td>
                    <td><div style="font-weight: 500; color: var(--text-primary);"><i class="fas fa-user" style="color:var(--text-secondary); margin-right:4px;"></i>${escapeHtml(inc.ReporterName)}</div></td>
                    <td><span class="type-badge ${typeClass}">${escapeHtml(inc.IncidentType)}</span></td>
                    <td><span class="badge ${statusClass}">${escapeHtml(inc.Status)}</span></td>
                    <td class="action-icons" style="white-space:nowrap;">
                        <button type="button" onclick="viewProcessIncident(${inc.IncidentID})" class="btn-icon" data-tooltip="View / Process"><i class="fas fa-eye"></i></button>
                    </td>
                </tr>`;
        });
        html += `</tbody></table>`;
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

    function exportReport() {
        if (currentIncidentsOnPage.length === 0) return Swal.fire('Info', 'No data to export.', 'info');
        const search = encodeURIComponent(document.getElementById('live-search').value);
        const type = encodeURIComponent(document.getElementById('type-filter').value);
        const status = encodeURIComponent(document.getElementById('status-filter').value);
        window.location.href = `incident_reports.php?action=export&search=${search}&type=${type}&status=${status}`;
    }

    function viewProcessIncident(id) {
        document.getElementById('vp-viewContent').style.display = 'none';
        
        if (userRole === 'Admin' || hasApprovalRights) {
            document.getElementById('processForm').style.display = 'none';
            document.getElementById('btn-save-process').style.display = 'none';
        }
        
        document.getElementById('vp-loader').style.display = 'flex';
        document.getElementById('viewProcessModal').style.display = 'flex';

        const inc = currentIncidentsOnPage.find(i => i.IncidentID == id);
        if(!inc) {
            closeModal('viewProcessModal');
            return;
        }

        fetch('incident_reports.php', {
            method: 'POST',
            headers: {'Content-Type': 'application/x-www-form-urlencoded'},
            body: `action=log_view&incident_id=${inc.IncidentID}&asset_id=${inc.AssetID}`
        });

        let statusClass = `status-${inc.Status.toLowerCase().replace(' ', '-')}`;
        let typeClass = inc.IncidentType === 'Lost' ? 'type-lost' : '';
        
        let imageHtml = `<i class="fas fa-exclamation-triangle"></i>`;
        let photoPath = inc.IncidentPhoto || inc.AssetPhoto || inc.ImagePath; 
        if (photoPath && photoPath.trim() !== '') {
            imageHtml = `<img src="${escapeHtml(photoPath)}" onerror="this.onerror=null; this.style.display='none'; this.parentNode.innerHTML='<i class=\\'fas fa-exclamation-triangle\\'></i>';">`;
        }

        let exactTimeHTML = '';
        if (inc.IncidentDate) {
            let exactDate = new Date(inc.IncidentDate).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
            let exactTime = inc.IncidentTime ? formatTime(inc.IncidentTime) : '';
            exactTimeHTML = `<div class="view-row"><div class="view-label">Occurred On</div><div class="view-value" style="color:var(--danger); font-weight:600;"><i class="far fa-clock"></i> ${exactDate} ${exactTime}</div></div>`;
        }

        // Add 4-level timeline HTML 
        let timelineHtml = `<div class="form-section" style="margin-top:1rem; margin-bottom: 0; padding: 1.5rem;">
                            <div class="form-section-title" style="color:var(--brand-blue);"><i class="fas fa-clipboard-check" style="margin-right:4px;"></i> Investigation Approval Progress</div>
                            <div class="approval-timeline">`;
                
        if (inc.EvaluatedBy) {
            timelineHtml += `<div class="timeline-item completed">
                        <div class="timeline-item-title">1. Evaluated By</div>
                        <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(inc.EvaluatorName)} &bull; ${new Date(inc.EvaluatedDate).toLocaleString()}</div>
                     </div>`;
        } else {
            timelineHtml += `<div class="timeline-item pending">
                        <div class="timeline-item-title">1. Evaluated By</div>
                        <div class="timeline-item-meta">Pending Review...</div>
                     </div>`;
        }

        if (inc.NotedBy) {
            timelineHtml += `<div class="timeline-item completed">
                        <div class="timeline-item-title">2. Noted By</div>
                        <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(inc.NoterName)} &bull; ${new Date(inc.NotedDate).toLocaleString()}</div>
                     </div>`;
        } else {
            timelineHtml += `<div class="timeline-item pending">
                        <div class="timeline-item-title">2. Noted By</div>
                        <div class="timeline-item-meta">Pending Review...</div>
                     </div>`;
        }

        if (inc.BudgetNotedBy) {
            timelineHtml += `<div class="timeline-item completed">
                        <div class="timeline-item-title">3. Budget Notation By</div>
                        <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(inc.BudgetNoterName)} &bull; ${new Date(inc.BudgetNotedDate).toLocaleString()}</div>
                     </div>`;
        } else {
            timelineHtml += `<div class="timeline-item pending">
                        <div class="timeline-item-title">3. Budget Notation By</div>
                        <div class="timeline-item-meta">Pending Review...</div>
                     </div>`;
        }

        if (inc.ApprovedBy) {
            let appColor = inc.Status === 'Rejected' ? 'rejected' : 'approved';
            let actionWord = inc.Status === 'Rejected' ? '4. Rejected By' : '4. Final Approved / Resolved By';
            timelineHtml += `<div class="timeline-item ${appColor}">
                        <div class="timeline-item-title">${actionWord}</div>
                        <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(inc.ApproverName)} &bull; ${new Date(inc.ApprovalDate).toLocaleString()}</div>
                     </div>`;
        } else {
            timelineHtml += `<div class="timeline-item pending">
                        <div class="timeline-item-title">4. Final Approved / Resolved By</div>
                        <div class="timeline-item-meta">Pending Review...</div>
                     </div>`;
        }
        timelineHtml += `</div></div>`;


        let html = `
            <div class="form-section modal-body-top" style="padding: 1.5rem;">
                <div class="incident-photo-sidebar">
                    <div class="incident-photo-preview" style="cursor: default; border: 1px solid var(--border-color);">
                        ${imageHtml}
                    </div>
                    <div style="text-align: center; margin-top: 1rem;">
                        <span class="badge ${statusClass}" style="font-size:0.85rem; padding: 0.4rem 1rem;">${escapeHtml(inc.Status)}</span>
                    </div>
                </div>
                
                <div class="incident-fields-main">
                    <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom: 1rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color);">
                        <div>
                            <div style="font-weight: 700; color: var(--danger); font-size: 1.2rem;">#INC-${inc.IncidentID}</div>
                            <div style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">Reported on ${new Date(inc.ReportDate).toLocaleString()}</div>
                        </div>
                        <span class="type-badge ${typeClass}" style="font-size:0.8rem;">${escapeHtml(inc.IncidentType)}</span>
                    </div>

                    <div class="view-grid" style="grid-template-columns: 1fr 1fr; gap: 1rem;">
                        <div class="view-row"><div class="view-label">Asset Tag</div><div class="view-value" style="font-family: monospace; font-weight: 700; color: var(--brand-blue);">${escapeHtml(inc.AssetTag)}</div></div>
                        <div class="view-row"><div class="view-label">Asset Name</div><div class="view-value" style="font-weight: 600;">${escapeHtml(inc.AssetName)}</div></div>
                        <div class="view-row"><div class="view-label">Reported By</div><div class="view-value"><i class="fas fa-user" style="color:var(--brand-blue); margin-right:4px;"></i>${escapeHtml(inc.ReporterName)}</div></div>
                        ${exactTimeHTML}
                    </div>

                    <div class="view-row" style="margin-top: 1rem;"><div class="view-label">Employee Description</div><div class="view-value" style="background:#f8fafc; padding:1rem; border-radius:0.75rem; border:1px solid var(--border-color); white-space: pre-wrap;">"${escapeHtml(inc.Description) || 'No details provided.'}"</div></div>
                </div>
            </div>
            
            ${timelineHtml}
        `;

        document.getElementById('vp-viewContent').innerHTML = html;
        document.getElementById('vp-viewContent').style.display = 'block';

        // --- Handle Process Form Rendering ---
        if (userRole === 'Admin' || hasApprovalRights) {
            let canProcess = !['Resolved', 'Rejected', 'Cancelled'].includes(inc.Status);
            
            if (canProcess) {
                const selectEl = document.getElementById('process_status');
                selectEl.innerHTML = '';
                const btnSave = document.getElementById('btn-save-process');
                btnSave.style.display = 'flex';

                if (inc.Status === 'Pending') {
                    if (userRole === 'Admin' || userPerms.canEvaluate) {
                        selectEl.innerHTML = `<option value="Evaluated">1. Evaluate Investigation</option><option value="Rejected">Reject</option>`;
                        if (userRole === 'Admin') selectEl.innerHTML += `<option value="Approve All">⚡ Override: Final Approve All</option>`;
                    } else {
                        selectEl.innerHTML = `<option value="" disabled selected>Current Step: 1. Evaluate (You lack permission to Evaluate)</option>`;
                        btnSave.style.display = 'none';
                    }
                } 
                else if (inc.Status === 'Evaluated') {
                    if (userRole === 'Admin' || userPerms.canNote) {
                        selectEl.innerHTML = `<option value="Noted">2. Note Report</option><option value="Rejected">Reject</option>`;
                        if (userRole === 'Admin') selectEl.innerHTML += `<option value="Approve All">⚡ Override: Final Approve All</option>`;
                    } else {
                        selectEl.innerHTML = `<option value="" disabled selected>Current Step: 2. Note (You lack permission to Note)</option>`;
                        btnSave.style.display = 'none';
                    }
                } 
                else if (inc.Status === 'Noted') {
                    if (userRole === 'Admin' || userPerms.canBudget) {
                        selectEl.innerHTML = `<option value="Budget Noted">3. Budget Notation</option><option value="Rejected">Reject</option>`;
                        if (userRole === 'Admin') selectEl.innerHTML += `<option value="Approve All">⚡ Override: Final Approve All</option>`;
                    } else {
                        selectEl.innerHTML = `<option value="" disabled selected>Current Step: 3. Budget Notation (You lack permission)</option>`;
                        btnSave.style.display = 'none';
                    }
                } 
                else if (inc.Status === 'Budget Noted') {
                    if (userRole === 'Admin' || userPerms.canApprove) {
                        selectEl.innerHTML = `<option value="Approved">4. Final Approve / Resolve</option><option value="Rejected">Reject</option>`;
                    } else {
                        selectEl.innerHTML = `<option value="" disabled selected>Current Step: 4. Final Approve (You lack permission)</option>`;
                        btnSave.style.display = 'none';
                    }
                } 
                else if (inc.Status === 'Approved') {
                    if (userRole === 'Admin' || userPerms.canApprove) {
                        selectEl.innerHTML = `<option value="Resolved">Mark as Fully Resolved</option>`;
                    } else {
                        selectEl.innerHTML = `<option value="" disabled selected>Pending final resolution.</option>`;
                        btnSave.style.display = 'none';
                    }
                } 
                else if (inc.Status === 'In Progress') {
                    if (userRole === 'Admin' || userPerms.canApprove) {
                        selectEl.innerHTML = `<option value="Resolved">Mark as Fully Resolved</option>`;
                    } else {
                        selectEl.innerHTML = `<option value="" disabled selected>Currently in progress.</option>`;
                        btnSave.style.display = 'none';
                    }
                }

                document.getElementById('process_incident_id').value = inc.IncidentID;
                document.getElementById('process_asset_id').value = inc.AssetID;
                
                // Populate if JSON exists
                let adminData = tryParseJSON(inc.AdminComments);
                if (adminData) {
                    document.querySelector('select[name="cause"]').value = adminData.cause || 'Unknown';
                    document.querySelector('select[name="responsibility"]').value = adminData.responsibility || 'Unknown';
                    document.getElementById('policy_followed').checked = adminData.policy_followed === 'Yes';
                    document.getElementById('recoverable').checked = adminData.recoverable === 'Yes';
                    document.getElementById('cctv').checked = adminData.cctv === 'Yes';
                    document.getElementById('police').checked = adminData.police === 'Yes';
                    document.getElementById('wiped').checked = adminData.wiped === 'Yes';
                    document.querySelector('input[name="repair_cost"]').value = adminData.repair_cost || '';
                    document.querySelector('input[name="replacement_cost"]').value = adminData.replacement_cost || '';
                    document.getElementById('insurance').checked = adminData.insurance === 'Yes';
                    document.getElementById('liability').checked = adminData.liability === 'Yes';
                    document.getElementById('writeoff').checked = adminData.writeoff === 'Yes';
                    document.querySelector('select[name="resolution_action"]').value = adminData.resolution_action || 'Pending';
                    document.getElementById('process_comments').value = adminData.admin_notes || '';
                } else {
                    document.getElementById('process_comments').value = inc.AdminComments || '';
                }

                // Show stolen checklist only if lost
                document.getElementById('stolen_checklist').style.display = (inc.IncidentType === 'Lost') ? 'block' : 'none';

                document.getElementById('processForm').style.display = 'block';
            }
        }

        document.getElementById('vp-loader').style.display = 'none';
    }

    // Process Submit
    if(document.getElementById('processForm')) {
        document.getElementById('processForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const btn = document.getElementById('btn-save-process');
            const origText = btn.innerHTML;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
            btn.disabled = true;

            fetch('incident_reports.php', { method: 'POST', body: new FormData(this) })
            .then(res => res.json())
            .then(response => {
                if (response.success) {
                    Swal.fire({title: 'Updated!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                    closeModal('viewProcessModal'); 
                    loadIncidents(currentPage);
                } else { Swal.fire('Error!', response.message, 'error'); }
            })
            .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
        });
    }

    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    function escapeHtml(str) { if (!str) return ''; const div = document.createElement('div'); div.textContent = str; return div.innerHTML; }
    window.onclick = function(event) { if (event.target.classList.contains('modal')) event.target.style.display = 'none'; }
    document.addEventListener('DOMContentLoaded', () => loadIncidents(1));
</script>
</body>
</html>