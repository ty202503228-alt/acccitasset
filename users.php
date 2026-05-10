<?php
// users.php
session_start();
require_once 'db.php';

// strict Admin-only check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Admin') {
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        echo json_encode(['success' => false, 'message' => 'Unauthorized access. Admins only.']);
        exit;
    }
    header("Location: index.php");
    exit();
}

$current_user_id = $_SESSION['user_id'];

// --- AJAX HANDLER ---
$action = $_GET['action'] ?? $_POST['action'] ?? '';

if ($action) {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');
    
    switch ($action) {
        case 'get_all':
            $page = max(1, intval($_GET['page'] ?? 1));
            $limit = max(1, intval($_GET['limit'] ?? 10));
            $offset = ($page - 1) * $limit;
            
            $search = $_GET['search'] ?? '';
            $role = $_GET['role'] ?? '';
            $status = $_GET['status'] ?? '';
            
            $where = ["1=1"]; // Base condition
            $params = [];
            $types = "";
            
            // Build dynamic WHERE clause
            if (!empty($search)) {
                $where[] = "(u.FullName LIKE ? OR u.Username LIKE ? OR u.EmailAddress LIKE ? OR u.Position LIKE ? OR l.LocationName LIKE ?)";
                $searchTerm = "%$search%";
                $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm]);
                $types .= "sssss";
            }
            if (!empty($role)) {
                $where[] = "u.Role = ?";
                $params[] = $role;
                $types .= "s";
            }
            if ($status !== '') { // Status can be '0' (Inactive)
                $where[] = "u.IsActive = ?";
                $params[] = intval($status);
                $types .= "i";
            }
            
            $whereClause = implode(" AND ", $where);
            
            // 1. Get Total Count
            $countSql = "SELECT COUNT(*) as total 
                         FROM Users u 
                         LEFT JOIN AssetLocations l ON u.LocationID = l.LocationID 
                         WHERE $whereClause";
            
            $countStmt = $conn->prepare($countSql);
            if (!empty($params)) {
                $countStmt->bind_param($types, ...$params);
            }
            $countStmt->execute();
            $totalResult = $countStmt->get_result()->fetch_assoc();
            $totalRecords = $totalResult['total'];
            $totalPages = ceil($totalRecords / $limit);

            // 2. Get Actual Data (INCLUDING ASSET & INCIDENT PERMISSIONS)
            $sql = "SELECT u.UserID, u.FullName, u.Username, u.EmailAddress, u.Position, u.Role, u.IsActive, 
                           u.CanEvaluate, u.CanNote, u.CanBudgetNote, u.CanApprove, 
                           u.CanEvaluateIncident, u.CanNoteIncident, u.CanBudgetNoteIncident, u.CanApproveIncident,
                           u.LastLogin, u.CreatedAt, l.LocationName, u.LocationID 
                    FROM Users u 
                    LEFT JOIN AssetLocations l ON u.LocationID = l.LocationID
                    WHERE $whereClause
                    ORDER BY u.CreatedAt DESC
                    LIMIT ? OFFSET ?";
            
            $stmt = $conn->prepare($sql);
            
            $queryParams = $params;
            $queryParams[] = $limit;
            $queryParams[] = $offset;
            $queryTypes = $types . "ii";
            
            $stmt->bind_param($queryTypes, ...$queryParams);
            $stmt->execute();
            $result = $stmt->get_result();
            
            $data = [];
            while ($row = $result->fetch_assoc()) {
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

        case 'add':
            $full_name = trim($_POST['full_name']);
            $position = trim($_POST['position']);
            $location_id = !empty($_POST['location_id']) ? intval($_POST['location_id']) : NULL;
            $username = trim($_POST['username']);
            $email = trim($_POST['email']);
            $password = $_POST['password'];
            $role = $_POST['role'] ?? 'Employee';
            $is_active = isset($_POST['is_active']) ? intval($_POST['is_active']) : 1;

            // Asset Permissions
            $can_eval = isset($_POST['can_evaluate']) ? 1 : 0;
            $can_note = isset($_POST['can_note']) ? 1 : 0;
            $can_budget = isset($_POST['can_budget_note']) ? 1 : 0;
            $can_appr = isset($_POST['can_approve']) ? 1 : 0;

            // Incident Permissions
            $can_eval_inc = isset($_POST['can_evaluate_incident']) ? 1 : 0;
            $can_note_inc = isset($_POST['can_note_incident']) ? 1 : 0;
            $can_budget_inc = isset($_POST['can_budget_note_incident']) ? 1 : 0;
            $can_appr_inc = isset($_POST['can_approve_incident']) ? 1 : 0;

            $check = $conn->prepare("SELECT UserID FROM Users WHERE Username = ? OR EmailAddress = ?");
            $check->bind_param("ss", $username, $email);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                echo json_encode(['success' => false, 'message' => 'Username or Email already exists!']);
                exit;
            }

            $stmt = $conn->prepare("INSERT INTO Users (FullName, Position, LocationID, Username, EmailAddress, PasswordHash, Role, IsActive, CanEvaluate, CanNote, CanBudgetNote, CanApprove, CanEvaluateIncident, CanNoteIncident, CanBudgetNoteIncident, CanApproveIncident) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("ssissssiiiiiiiii", $full_name, $position, $location_id, $username, $email, $password, $role, $is_active, $can_eval, $can_note, $can_budget, $can_appr, $can_eval_inc, $can_note_inc, $can_budget_inc, $can_appr_inc);
            
            if ($stmt->execute()) {
                echo json_encode(['success' => true, 'message' => 'User created successfully.']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
            }
            exit;

        case 'update':
            $target_user_id = intval($_POST['user_id']);
            $full_name = trim($_POST['full_name']);
            $position = trim($_POST['position']);
            $location_id = !empty($_POST['location_id']) ? intval($_POST['location_id']) : NULL;
            $username = trim($_POST['username']);
            $email = trim($_POST['email']);
            $password = $_POST['password'] ?? '';
            $role = $_POST['role'] ?? 'Employee';
            $is_active = isset($_POST['is_active']) ? intval($_POST['is_active']) : 1;

            // Asset Permissions
            $can_eval = isset($_POST['can_evaluate']) ? 1 : 0;
            $can_note = isset($_POST['can_note']) ? 1 : 0;
            $can_budget = isset($_POST['can_budget_note']) ? 1 : 0;
            $can_appr = isset($_POST['can_approve']) ? 1 : 0;

            // Incident Permissions
            $can_eval_inc = isset($_POST['can_evaluate_incident']) ? 1 : 0;
            $can_note_inc = isset($_POST['can_note_incident']) ? 1 : 0;
            $can_budget_inc = isset($_POST['can_budget_note_incident']) ? 1 : 0;
            $can_appr_inc = isset($_POST['can_approve_incident']) ? 1 : 0;

            if ($target_user_id === $current_user_id) {
                if ($role !== 'Admin') {
                    echo json_encode(['success' => false, 'message' => 'You cannot demote your own Admin account.']);
                    exit;
                }
                if ($is_active === 0) {
                    echo json_encode(['success' => false, 'message' => 'You cannot deactivate your own account.']);
                    exit;
                }
            }

            $check = $conn->prepare("SELECT UserID FROM Users WHERE (Username = ? OR EmailAddress = ?) AND UserID != ?");
            $check->bind_param("ssi", $username, $email, $target_user_id);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                echo json_encode(['success' => false, 'message' => 'Username or Email already exists!']);
                exit;
            }

            if (!empty($password)) {
                $stmt = $conn->prepare("UPDATE Users SET FullName = ?, Position = ?, LocationID = ?, Username = ?, EmailAddress = ?, PasswordHash = ?, Role = ?, IsActive = ?, CanEvaluate = ?, CanNote = ?, CanBudgetNote = ?, CanApprove = ?, CanEvaluateIncident = ?, CanNoteIncident = ?, CanBudgetNoteIncident = ?, CanApproveIncident = ? WHERE UserID = ?");
                $stmt->bind_param("ssissssiiiiiiiiii", $full_name, $position, $location_id, $username, $email, $password, $role, $is_active, $can_eval, $can_note, $can_budget, $can_appr, $can_eval_inc, $can_note_inc, $can_budget_inc, $can_appr_inc, $target_user_id);
            } else {
                $stmt = $conn->prepare("UPDATE Users SET FullName = ?, Position = ?, LocationID = ?, Username = ?, EmailAddress = ?, Role = ?, IsActive = ?, CanEvaluate = ?, CanNote = ?, CanBudgetNote = ?, CanApprove = ?, CanEvaluateIncident = ?, CanNoteIncident = ?, CanBudgetNoteIncident = ?, CanApproveIncident = ? WHERE UserID = ?");
                $stmt->bind_param("ssisssiiiiiiiiii", $full_name, $position, $location_id, $username, $email, $role, $is_active, $can_eval, $can_note, $can_budget, $can_appr, $can_eval_inc, $can_note_inc, $can_budget_inc, $can_appr_inc, $target_user_id);
            }

            if ($stmt->execute()) {
                echo json_encode(['success' => true, 'message' => 'User updated successfully.']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
            }
            exit;

        case 'delete':
            $target_user_id = (int)($_POST['id'] ?? 0);
            
            if ($target_user_id === $current_user_id) {
                echo json_encode(['success' => false, 'message' => 'You cannot delete your own account.']);
                exit;
            }
            
            $stmt = $conn->prepare("UPDATE Users SET IsActive = 0 WHERE UserID = ?");
            $stmt->bind_param("i", $target_user_id);
            
            if ($stmt->execute()) {
                echo json_encode(['success' => true, 'message' => 'User account deactivated safely.']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Failed to delete user.']);
            }
            exit;
            
        case 'get':
            $target_user_id = (int)($_GET['id'] ?? 0);
            $stmt = $conn->prepare("SELECT UserID, FullName, Position, Username, EmailAddress, Role, IsActive, CanEvaluate, CanNote, CanBudgetNote, CanApprove, CanEvaluateIncident, CanNoteIncident, CanBudgetNoteIncident, CanApproveIncident, LastLogin, CreatedAt FROM Users WHERE UserID = ?");
            $stmt->bind_param("i", $target_user_id);
            $stmt->execute();
            $data = $stmt->get_result()->fetch_assoc();
            
            if ($data) {
                echo json_encode(['success' => true, 'data' => $data]);
            } else {
                echo json_encode(['success' => false, 'message' => 'User not found.']);
            }
            exit;
    }
}

$locations = $conn->query("SELECT LocationID, LocationName FROM AssetLocations ORDER BY LocationName");
$locOptionsHtml = ""; 
while($loc = $locations->fetch_assoc()) {
    $locOptionsHtml .= "<div class='custom-option' data-value='{$loc['LocationID']}'>".htmlspecialchars($loc['LocationName'])."</div>";
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>User Management - AssetFlow</title>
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
        .search-box input { width: 100%; padding: 0.75rem 1rem 0.75rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); transition: all 0.2s; outline: none; }
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .filter-box select { padding: 0.75rem 2.5rem 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); cursor: pointer; outline: none; appearance: none; background: url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e") no-repeat right 1rem center / 1em; }
        .filter-box select:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .action-buttons { display: flex; gap: 0.75rem; flex-wrap: wrap; }
        .btn-action { border: none; padding: 0.75rem 1.25rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; white-space: nowrap; font-size: 0.95rem; }
        .btn-add { background: var(--brand-blue); color: white; }
        .btn-add:hover { background: var(--brand-blue-hover); box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-width: 0; min-height: 300px;}
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.85rem; text-transform: uppercase; letter-spacing: 0.05em; background: #f8fafc; }
        td { font-size: 0.95rem; }
        tr:hover td { background-color: #f8fafc; }
        
        .badge { padding: 0.35rem 0.75rem; border-radius: 2rem; font-size: 0.75rem; font-weight: 600; display: inline-block; border: 1px solid var(--border-color); background: #f8fafc; }
        .badge-admin { color: #7c3aed; border-color: #ddd6fe; background: #f3e8ff; }
        .badge-employee { color: #0284c7; border-color: #bae6fd; background: #e0f2fe; }
        .badge-active { color: #16a34a; border-color: #bbf7d0; background: #dcfce7; }
        .badge-inactive { color: #dc2626; border-color: #fecaca; background: #fee2e2; }
        
        /* Compact perm badges */
        .perm-wrapper { display: flex; gap: 4px; align-items: center; margin-bottom: 4px; }
        .perm-wrapper:last-child { margin-bottom: 0; }
        .perm-label { font-size: 0.7rem; color: var(--text-secondary); font-weight: 600; width: 35px; }
        .badge-perm { background: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; font-size: 0.7rem; padding: 0.15rem 0.4rem; border-radius: 0.25rem;}
        .badge-perm.active { background: #e0f2fe; color: #0369a1; border-color: #bae6fd; }
        .badge-perm.inc-active { background: #fef2f2; color: #b91c1c; border-color: #fecaca; }

        .avatar-circle { width: 40px; height: 40px; border-radius: 50%; background: var(--brand-blue-light); color: var(--brand-blue); display: flex; align-items: center; justify-content: center; font-weight: 700; font-size: 1.1rem; text-transform: uppercase; flex-shrink: 0; }

        .action-wrapper { display: flex; gap: 0.5rem; align-items: center; }
        .btn-icon { background: var(--brand-blue-light); border: none; color: var(--brand-blue); cursor: pointer; transition: 0.2s; font-size: 0.9rem; width: 32px; height: 32px; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; }
        .btn-icon:hover:not(:disabled) { background: var(--brand-blue); color: white; box-shadow: 0 2px 4px rgba(14, 165, 233, 0.2); }
        .btn-icon.delete-btn { background: #fee2e2; color: var(--danger); }
        .btn-icon.delete-btn:hover:not(:disabled) { background: var(--danger); color: white; box-shadow: 0 2px 4px rgba(220, 38, 38, 0.2); }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .pagination { display: flex; justify-content: center; gap: 0.5rem; margin-top: 2rem; }
        .pagination button { padding: 0.5rem 1rem; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 0.5rem; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-weight: 500; }
        .pagination button:hover:not(:disabled) { background: #f8fafc; color: var(--brand-blue); }
        .pagination button.active { background: var(--brand-blue-light); color: var(--brand-blue); border-color: var(--brand-blue-light); }

        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: var(--modal-overlay); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 1rem; }
        .modal-content { background: var(--card-bg); border-radius: 1rem; width: 100%; max-width: 650px; max-height: 90vh; display: flex; flex-direction: column; position: relative; border: 1px solid var(--border-color); box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); animation: modalPopIn 0.2s ease-out; overflow: hidden; }
        @keyframes modalPopIn { 0% { transform: scale(0.95); opacity: 0; } 100% { transform: scale(1); opacity: 1; } }
        
        .modal-header { padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: var(--card-bg); flex-shrink: 0; }
        .modal-header h2 { font-size: 1.25rem; font-weight: 600; display: flex; align-items: center; gap: 0.5rem; color: var(--text-primary); }
        .close-modal { background: #f1f5f9; border: none; color: var(--text-secondary); font-size: 1.2rem; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; transition: all 0.2s; display: flex; align-items: center; justify-content: center; }
        .close-modal:hover { color: var(--danger); background: #fee2e2; }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; background: #f8fafc; }
        .modal-body { padding: 1.5rem 2rem; overflow-y: auto; flex: 1; overflow-x: visible; }
        
        .form-section { background: var(--card-bg); padding: 1.5rem; border-radius: 0.75rem; border: 1px solid var(--border-color); margin-bottom: 1.5rem; box-shadow: 0 1px 2px rgba(0,0,0,0.02); }
        .form-section:last-child { margin-bottom: 0; }
        .form-section h3 { font-size: 0.9rem; margin-bottom: 1.25rem; color: var(--brand-blue); display: flex; align-items: center; gap: 0.5rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; border-bottom: 1px dashed var(--border-color); padding-bottom: 0.5rem;}
        
        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.25rem; margin-bottom: 1.25rem; }
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-size: 0.85rem; font-weight: 600; margin-bottom: 0.5rem; color: var(--text-secondary); }
        .form-group input[type="text"], .form-group input[type="email"], .form-group input[type="password"], .form-group select { padding: 0.75rem 1rem; background: #fff; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.95rem; color: var(--text-primary); font-family: 'Inter', sans-serif; transition: all 0.2s ease; outline: none; }
        .form-group input:focus, .form-group select:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .checkbox-group label { display: flex; align-items: center; gap: 8px; font-weight: 500; font-size: 0.9rem; cursor: pointer; color: var(--text-primary); margin-bottom: 0;}
        .checkbox-group input[type="checkbox"] { width: 18px; height: 18px; accent-color: var(--brand-blue); cursor: pointer; }
        
        .incident-checkbox-group input[type="checkbox"] { accent-color: var(--danger); }

        .custom-dropdown { position: relative; }
        .dropdown-search { width: 100%; padding: 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; outline: none; background: #fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E") no-repeat right 1rem center / 1em; cursor: text; }
        .dropdown-search:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .dropdown-list { display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; max-height: 200px; overflow-y: auto; background: var(--card-bg); border: 1px solid var(--brand-blue); border-radius: 0.5rem; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1); z-index: 100; }
        .dropdown-list.show { display: block; }
        .custom-option { padding: 0.75rem 1rem; cursor: pointer; border-bottom: 1px solid var(--border-color); font-size: 0.9rem; color: var(--text-primary); }
        .custom-option:hover { background: var(--brand-blue-light); color: var(--brand-blue); }
        .custom-option.hidden { display: none; }
        .no-results-option { padding: 0.75rem 1rem; font-size: 0.9rem; color: var(--text-secondary); font-style: italic; text-align: center; }

        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem; background: var(--card-bg); flex-shrink: 0; }
        .btn-submit, .btn-cancel { border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; transition: 0.2s; font-size: 0.95rem; }
        .btn-submit { background: var(--brand-blue); color: white; }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); }
        .btn-cancel { background: #e2e8f0; color: var(--text-secondary); }
        .btn-cancel:hover { background: #cbd5e1; color: var(--text-primary); }

        .view-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.75rem; text-transform: uppercase; margin-bottom: 0.35rem; letter-spacing: 0.05em; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; }

        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; flex-direction: column; align-items: center; justify-content: center; }

        [data-tooltip] { position: relative; cursor: pointer; }
        [data-tooltip]::before { content: attr(data-tooltip); position: absolute; bottom: 130%; left: 50%; transform: translateX(-50%) translateY(5px); background-color: #1e293b; color: #fff; padding: 0.4rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 500; white-space: nowrap; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]::after { content: ''; position: absolute; bottom: 110%; left: 50%; transform: translateX(-50%); border-width: 5px; border-style: solid; border-color: #1e293b transparent transparent transparent; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]:hover::before { opacity: 1; visibility: visible; transform: translateX(-50%) translateY(0); }
        [data-tooltip]:hover::after { opacity: 1; visibility: visible; }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-users" style="color: var(--brand-blue);"></i> User Management</h1>
                <p>Manage system access, employee roles, and active accounts.</p>
            </div>
        </div>
        
        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search by name, username, email, or location..." autocomplete="off">
            </div>
            <div class="filter-box">
                <select id="role-filter">
                    <option value="">All Roles</option>
                    <option value="Admin">Admin</option>
                    <option value="Employee">Employee</option>
                </select>
            </div>
            <div class="filter-box">
                <select id="status-filter">
                    <option value="">All Statuses</option>
                    <option value="1">Active</option>
                    <option value="0">Inactive</option>
                </select>
            </div>
            <div class="action-buttons">
                <button class="btn-action btn-add" onclick="openAddModal()">
                    <i class="fas fa-user-plus"></i> Add User
                </button>
            </div>
        </div>
        
        <div class="table-card">
            <div id="table-container">
                <div class="loading-container">
                    <div class="spinner"></div>
                    <p style="margin-top: 1rem;">Loading users...</p>
                </div>
            </div>
        </div>
        <div id="pagination-container" class="pagination"></div>
    </div>
</div>

<div id="user-modal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 id="modal-title"><i class="fas fa-user-plus"></i> Add New User</h2>
            <button type="button" class="close-modal" onclick="closeModal('user-modal')"><i class="fas fa-times"></i></button>
        </div>
        
        <form id="user-form" class="modal-form-wrapper">
            <input type="hidden" id="user_id" name="user_id">
            <input type="hidden" id="action" name="action" value="add">
            
            <div class="modal-body">
                <div id="form-loader" class="modal-loader-overlay" style="display: none;">
                    <div class="spinner"></div>
                </div>

                <div class="form-section">
                    <h3><i class="fas fa-address-card"></i> Personal Information</h3>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Full Name <span style="color:var(--danger)">*</span></label>
                            <input type="text" id="full_name" name="full_name" required placeholder="e.g. Jane Doe">
                        </div>
                        <div class="form-group">
                            <label>Email Address <span style="color:var(--danger)">*</span></label>
                            <input type="email" id="email" name="email" required placeholder="jane@company.com">
                        </div>
                    </div>
                    
                    <div class="form-grid" style="margin-bottom: 0;">
                        <div class="form-group">
                            <label>Position / Title</label>
                            <input type="text" id="position" name="position" placeholder="e.g. Marketing Manager">
                        </div>
                        <div class="form-group custom-dropdown" id="dropdown-location">
                            <label>Assigned Location</label>
                            <input type="hidden" name="location_id" id="location_id">
                            <input type="text" class="dropdown-search" id="location_search" placeholder="Select Location..." autocomplete="off">
                            <div class="dropdown-list"><?= $locOptionsHtml ?></div>
                        </div>
                    </div>
                </div>

                <div class="form-section">
                    <h3><i class="fas fa-shield-alt"></i> System Access</h3>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Username <span style="color:var(--danger)">*</span></label>
                            <input type="text" id="username" name="username" required placeholder="e.g. jdoe">
                        </div>
                        <div class="form-group">
                            <label id="password-label">Password <span style="color:var(--danger)">*</span></label>
                            <input type="password" id="password" name="password" placeholder="Enter secure password">
                            <p id="password-hint" style="font-size: 0.75rem; color: var(--text-secondary); margin-top: 0.5rem; display: none;">Leave blank to keep the current password.</p>
                        </div>
                    </div>

                    <div class="form-grid" style="margin-bottom: 0;">
                        <div class="form-group">
                            <label>System Role <span style="color:var(--danger)">*</span></label>
                            <select id="role" name="role" required>
                                <option value="Employee">Employee (Standard Access)</option>
                                <option value="Admin">Admin (Full Control)</option>
                            </select>
                        </div>
                        <div class="form-group">
                            <label>Account Status <span style="color:var(--danger)">*</span></label>
                            <select id="is_active" name="is_active" required>
                                <option value="1">Active</option>
                                <option value="0">Inactive (Locked)</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="form-section" style="margin-bottom: 0;">
                    <h3><i class="fas fa-check-double"></i> Approval Workflow Permissions</h3>
                    <p style="font-size: 0.85rem; color: var(--text-secondary); margin-bottom: 1rem;">Check the specific steps this user is authorized to perform in the workflows.</p>
                    
                    <div style="background: #f8fafc; padding: 1rem; border-radius: 0.5rem; border: 1px solid var(--border-color); margin-bottom: 1rem;">
                        <div style="font-weight: 600; font-size: 0.85rem; color: var(--brand-blue); margin-bottom: 0.75rem;">Asset Requests (New, Repair, Transfer, etc.)</div>
                        <div class="form-grid checkbox-group" style="margin-bottom: 0;">
                            <label><input type="checkbox" name="can_evaluate" id="can_evaluate" value="1"> 1. Can Evaluate</label>
                            <label><input type="checkbox" name="can_note" id="can_note" value="1"> 2. Can Note</label>
                            <label><input type="checkbox" name="can_budget_note" id="can_budget_note" value="1"> 3. Can Budget Note</label>
                            <label><input type="checkbox" name="can_approve" id="can_approve" value="1"> 4. Can Final Approve</label>
                        </div>
                    </div>

                    <div style="background: #fef2f2; padding: 1rem; border-radius: 0.5rem; border: 1px solid #fecaca;">
                        <div style="font-weight: 600; font-size: 0.85rem; color: var(--danger); margin-bottom: 0.75rem;">Incident Reports (Lost, Stolen, Damaged)</div>
                        <div class="form-grid checkbox-group incident-checkbox-group" style="margin-bottom: 0;">
                            <label><input type="checkbox" name="can_evaluate_incident" id="can_evaluate_incident" value="1"> 1. Can Evaluate</label>
                            <label><input type="checkbox" name="can_note_incident" id="can_note_incident" value="1"> 2. Can Note</label>
                            <label><input type="checkbox" name="can_budget_note_incident" id="can_budget_note_incident" value="1"> 3. Can Budget Note</label>
                            <label><input type="checkbox" name="can_approve_incident" id="can_approve_incident" value="1"> 4. Can Resolve</label>
                        </div>
                    </div>

                </div>

            </div>
            
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeModal('user-modal')">Cancel</button>
                <button type="submit" class="btn-submit" id="submit-btn"><i class="fas fa-save" style="margin-right:6px;"></i> Save User</button>
            </div>
        </form>
    </div>
</div>

<div id="view-modal" class="modal">
    <div class="modal-content" style="max-width: 600px;">
        <div class="modal-header">
            <h2><i class="fas fa-id-badge" style="color: var(--brand-blue); margin-right:8px;"></i> User Profile</h2>
            <button type="button" class="close-modal" onclick="closeModal('view-modal')"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-form-wrapper" style="background: var(--card-bg);">
            <div class="modal-body" style="position: relative; min-height: 150px;">
                <div id="view-loader" class="modal-loader-overlay" style="display: none;">
                    <div class="spinner"></div>
                </div>
                <div id="view-content"></div>
            </div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('view-modal')" class="btn-cancel">Close Profile</button>
            </div>
        </div>
    </div>
</div>

<script>
    let currentUsersOnPage = [];
    let currentPage = 1;
    const itemsPerPage = 10;
    let searchTimeout;
    
    const currentUserId = <?= $_SESSION['user_id'] ?>;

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

    setupDropdown('dropdown-location');
    
    function loadUsers(page = 1) {
        currentPage = page;
        const container = document.getElementById('table-container');
        container.innerHTML = '<div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Loading users...</p></div>';

        const search = encodeURIComponent(document.getElementById('live-search').value);
        const role = encodeURIComponent(document.getElementById('role-filter').value);
        const status = encodeURIComponent(document.getElementById('status-filter').value);
        
        const url = `users.php?action=get_all&page=${page}&limit=${itemsPerPage}&search=${search}&role=${role}&status=${status}`;

        fetch(url)
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    currentUsersOnPage = data.data;
                    renderTable(currentUsersOnPage);
                    renderPagination(data.pagination.total_pages, data.pagination.current_page);
                } else {
                    container.innerHTML = '<div class="loading-container"><p style="color: red;">Error: ' + (data.message || 'Unknown error') + '</p></div>';
                }
            })
            .catch(err => {
                console.error(err); 
                container.innerHTML = '<div class="loading-container"><p style="color: red;">Failed to load users. Please refresh the page.</p></div>';
            });
    }
    
    function applyFilters() { loadUsers(1); }
    function renderPage(page) { loadUsers(page); }

    document.getElementById('live-search').addEventListener('input', () => { clearTimeout(searchTimeout); searchTimeout = setTimeout(applyFilters, 400); });
    document.getElementById('role-filter').addEventListener('change', applyFilters);
    document.getElementById('status-filter').addEventListener('change', applyFilters);
    
    function renderTable(users) {
        const container = document.getElementById('table-container');
        if (!users || users.length === 0) {
            container.innerHTML = `<div style="text-align: center; padding: 4rem 2rem;"><i class="fas fa-users" style="font-size: 3rem; color: var(--border-color); margin-bottom: 1rem;"></i><h3 style="color: var(--text-primary); margin-bottom: 0.5rem;">No users found</h3></div>`;
            return;
        }
        
        let html = `<table><thead><tr><th style="width: 60px; text-align: center;">Avatar</th><th>User Information</th><th>Role & Permissions</th><th>Status</th><th>Last Login</th><th>Actions</th></tr></thead><tbody>`;
        
        users.forEach(u => {
            const initial = u.FullName ? u.FullName.charAt(0).toUpperCase() : u.Username.charAt(0).toUpperCase();
            const roleClass = u.Role === 'Admin' ? 'badge-admin' : 'badge-employee';
            const statusClass = u.IsActive == 1 ? 'badge-active' : 'badge-inactive';
            const statusText = u.IsActive == 1 ? 'Active' : 'Inactive';
            const lastLogin = u.LastLogin ? new Date(u.LastLogin).toLocaleString() : '<span style="color: var(--text-secondary)">Never</span>';
            
            const deleteBtn = u.UserID == currentUserId 
                ? `<button type="button" class="btn-icon" disabled style="opacity:0.3; cursor:not-allowed;" title="Cannot delete self"><i class="fas fa-trash"></i></button>`
                : `<button type="button" class="btn-icon delete-btn" data-tooltip="Deactivate" onclick="deleteUser(${u.UserID}, '${escapeHtml(u.FullName || u.Username)}')"><i class="fas fa-trash"></i></button>`;

            let posLocText = escapeHtml(u.Position || 'No Position');
            if (u.LocationName) posLocText += ` &bull; <i class="fas fa-map-marker-alt" style="margin-left:2px; margin-right:2px;"></i> ${escapeHtml(u.LocationName)}`;

            let permsReqHtml = '';
            if (u.CanEvaluate == 1) permsReqHtml += '<span class="badge badge-perm active" title="Asset: Can Evaluate">E</span> '; else permsReqHtml += '<span class="badge badge-perm">E</span> ';
            if (u.CanNote == 1) permsReqHtml += '<span class="badge badge-perm active" title="Asset: Can Note">N</span> '; else permsReqHtml += '<span class="badge badge-perm">N</span> ';
            if (u.CanBudgetNote == 1) permsReqHtml += '<span class="badge badge-perm active" title="Asset: Can Budget Note">B</span> '; else permsReqHtml += '<span class="badge badge-perm">B</span> ';
            if (u.CanApprove == 1) permsReqHtml += '<span class="badge badge-perm active" title="Asset: Can Final Approve">A</span>'; else permsReqHtml += '<span class="badge badge-perm">A</span>';

            let permsIncHtml = '';
            if (u.CanEvaluateIncident == 1) permsIncHtml += '<span class="badge badge-perm inc-active" title="Incident: Can Evaluate">E</span> '; else permsIncHtml += '<span class="badge badge-perm">E</span> ';
            if (u.CanNoteIncident == 1) permsIncHtml += '<span class="badge badge-perm inc-active" title="Incident: Can Note">N</span> '; else permsIncHtml += '<span class="badge badge-perm">N</span> ';
            if (u.CanBudgetNoteIncident == 1) permsIncHtml += '<span class="badge badge-perm inc-active" title="Incident: Can Budget Note">B</span> '; else permsIncHtml += '<span class="badge badge-perm">B</span> ';
            if (u.CanApproveIncident == 1) permsIncHtml += '<span class="badge badge-perm inc-active" title="Incident: Can Final Approve">A</span>'; else permsIncHtml += '<span class="badge badge-perm">A</span>';

            html += `
                <tr>
                    <td style="text-align: center; vertical-align: middle;"><div class="avatar-circle">${initial}</div></td>
                    <td style="vertical-align: middle;">
                        <div style="font-weight: 600; color: var(--brand-blue); font-size: 1rem;">${escapeHtml(u.FullName || u.Username)} <span style="color: var(--text-secondary); font-weight: 400; font-size:0.8rem; margin-left:4px;">@${escapeHtml(u.Username)}</span></div>
                        <div style="font-size: 0.8rem; color: var(--text-primary); font-weight: 500; margin-top:2px;">${posLocText}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top:2px;">${escapeHtml(u.EmailAddress)}</div>
                    </td>
                    <td style="vertical-align: middle;">
                        <div style="margin-bottom: 6px;"><span class="badge ${roleClass}">${escapeHtml(u.Role)}</span></div>
                        <div class="perm-wrapper"><span class="perm-label">Req:</span> ${permsReqHtml}</div>
                        <div class="perm-wrapper"><span class="perm-label">Inc:</span> ${permsIncHtml}</div>
                    </td>
                    <td style="vertical-align: middle;"><span class="badge ${statusClass}">${statusText}</span></td>
                    <td style="font-size: 0.9rem; color: var(--text-secondary); vertical-align: middle;">${lastLogin}</td>
                    <td style="vertical-align: middle;">
                        <div class="action-wrapper">
                            <button type="button" class="btn-icon" data-tooltip="View Profile" onclick="viewUser(${u.UserID})"><i class="fas fa-eye"></i></button>
                            <button type="button" class="btn-icon" data-tooltip="Edit Details" onclick="editUser(${u.UserID})"><i class="fas fa-edit"></i></button>
                            ${deleteBtn}
                        </div>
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

    function openAddModal() {
        document.getElementById('modal-title').innerHTML = '<i class="fas fa-user-plus" style="color: var(--brand-blue); margin-right:8px;"></i> Add New User';
        document.getElementById('user-form').reset();
        document.getElementById('user_id').value = '';
        document.getElementById('action').value = 'add';
        
        document.getElementById('location_id').value = '';
        document.getElementById('location_search').value = '';

        document.getElementById('can_evaluate').checked = false;
        document.getElementById('can_note').checked = false;
        document.getElementById('can_budget_note').checked = false;
        document.getElementById('can_approve').checked = false;

        document.getElementById('can_evaluate_incident').checked = false;
        document.getElementById('can_note_incident').checked = false;
        document.getElementById('can_budget_note_incident').checked = false;
        document.getElementById('can_approve_incident').checked = false;

        document.getElementById('password').required = true;
        document.getElementById('password-label').innerHTML = 'Password <span style="color:var(--danger)">*</span>';
        document.getElementById('password-hint').style.display = 'none';

        document.getElementById('form-loader').style.display = 'none'; 
        document.getElementById('user-modal').style.display = 'flex';
    }
    
    function editUser(id) {
        const u = currentUsersOnPage.find(x => x.UserID == id);
        if(!u) return;

        document.getElementById('modal-title').innerHTML = '<i class="fas fa-edit" style="color: var(--brand-blue); margin-right:8px;"></i> Edit User Details';
        document.getElementById('user-form').reset();
        
        document.getElementById('action').value = 'update';
        document.getElementById('user_id').value = u.UserID;
        
        document.getElementById('full_name').value = u.FullName || '';
        document.getElementById('position').value = u.Position || '';
        document.getElementById('username').value = u.Username;
        document.getElementById('email').value = u.EmailAddress;
        document.getElementById('role').value = u.Role;
        document.getElementById('is_active').value = u.IsActive;
        
        document.getElementById('location_id').value = u.LocationID || '';
        document.getElementById('location_search').value = u.LocationName || '';

        document.getElementById('can_evaluate').checked = (u.CanEvaluate == 1);
        document.getElementById('can_note').checked = (u.CanNote == 1);
        document.getElementById('can_budget_note').checked = (u.CanBudgetNote == 1);
        document.getElementById('can_approve').checked = (u.CanApprove == 1);

        document.getElementById('can_evaluate_incident').checked = (u.CanEvaluateIncident == 1);
        document.getElementById('can_note_incident').checked = (u.CanNoteIncident == 1);
        document.getElementById('can_budget_note_incident').checked = (u.CanBudgetNoteIncident == 1);
        document.getElementById('can_approve_incident').checked = (u.CanApproveIncident == 1);

        document.getElementById('password').required = false;
        document.getElementById('password-label').innerText = 'New Password (Optional)';
        document.getElementById('password-hint').style.display = 'block';

        document.getElementById('form-loader').style.display = 'none'; 
        document.getElementById('user-modal').style.display = 'flex'; 
    }
    
    function viewUser(id) {
        const u = currentUsersOnPage.find(x => x.UserID == id);
        if(!u) return;

        const roleClass = u.Role === 'Admin' ? 'badge-admin' : 'badge-employee';
        const statusClass = u.IsActive == 1 ? 'badge-active' : 'badge-inactive';
        const statusText = u.IsActive == 1 ? 'Active' : 'Inactive';
        const initial = u.FullName ? u.FullName.charAt(0).toUpperCase() : u.Username.charAt(0).toUpperCase();

        let locDisplay = escapeHtml(u.LocationName || 'No Location Assigned');

        let html = `
            <div style="display: flex; align-items: center; gap: 1.25rem; margin-bottom: 2rem; border-bottom: 1px dashed var(--border-color); padding-bottom: 1.5rem;">
                <div class="avatar-circle" style="width: 70px; height: 70px; font-size: 2rem;">${initial}</div>
                <div>
                    <h3 style="font-size: 1.4rem; font-weight: 700; color: var(--brand-blue); margin:0;">${escapeHtml(u.FullName || u.Username)}</h3>
                    <p style="color: var(--text-primary); font-weight: 500; margin:4px 0 0 0; font-size: 0.95rem;">${escapeHtml(u.Position || 'No Position Set')} &bull; <span style="font-weight: 400; color: var(--text-secondary);">@${escapeHtml(u.Username)}</span></p>
                    <p style="color: var(--text-secondary); margin:4px 0 0 0; font-size: 0.85rem;"><i class="fas fa-envelope" style="margin-right:4px;"></i>${escapeHtml(u.EmailAddress)}</p>
                </div>
            </div>
            <div class="view-grid">
                <div class="view-row"><div class="view-label">Assigned Location</div><div class="view-value" style="font-weight:600;"><i class="fas fa-map-marker-alt" style="color:var(--brand-blue); margin-right:4px;"></i>${locDisplay}</div></div>
                <div class="view-row"><div class="view-label">System Role</div><div class="view-value"><span class="badge ${roleClass}">${u.Role}</span></div></div>
                
                <div class="view-row"><div class="view-label">Asset Request Permissions</div><div class="view-value" style="font-size: 0.85rem;">
                    ${u.CanEvaluate == 1 ? '<i class="fas fa-check" style="color:var(--brand-blue); width: 15px;"></i> Evaluate<br>' : ''}
                    ${u.CanNote == 1 ? '<i class="fas fa-check" style="color:var(--brand-blue); width: 15px;"></i> Note<br>' : ''}
                    ${u.CanBudgetNote == 1 ? '<i class="fas fa-check" style="color:var(--brand-blue); width: 15px;"></i> Budget Note<br>' : ''}
                    ${u.CanApprove == 1 ? '<i class="fas fa-check" style="color:var(--brand-blue); width: 15px;"></i> Final Approve' : ''}
                    ${(u.CanEvaluate==0 && u.CanNote==0 && u.CanBudgetNote==0 && u.CanApprove==0) ? '<span style="color:var(--text-secondary); font-style:italic;">None</span>' : ''}
                </div></div>

                <div class="view-row"><div class="view-label">Incident Permissions</div><div class="view-value" style="font-size: 0.85rem;">
                    ${u.CanEvaluateIncident == 1 ? '<i class="fas fa-check" style="color:var(--danger); width: 15px;"></i> Evaluate<br>' : ''}
                    ${u.CanNoteIncident == 1 ? '<i class="fas fa-check" style="color:var(--danger); width: 15px;"></i> Note<br>' : ''}
                    ${u.CanBudgetNoteIncident == 1 ? '<i class="fas fa-check" style="color:var(--danger); width: 15px;"></i> Budget Note<br>' : ''}
                    ${u.CanApproveIncident == 1 ? '<i class="fas fa-check" style="color:var(--danger); width: 15px;"></i> Final Approve/Resolve' : ''}
                    ${(u.CanEvaluateIncident==0 && u.CanNoteIncident==0 && u.CanBudgetNoteIncident==0 && u.CanApproveIncident==0) ? '<span style="color:var(--text-secondary); font-style:italic;">None</span>' : ''}
                </div></div>

                <div class="view-row" style="margin-top: 1rem;"><div class="view-label">Account Status</div><div class="view-value"><span class="badge ${statusClass}">${statusText}</span></div></div>
                <div class="view-row" style="margin-top: 1rem;"><div class="view-label">Date Created</div><div class="view-value">${new Date(u.CreatedAt).toLocaleDateString()}</div></div>
                <div class="view-row"><div class="view-label">Last Login</div><div class="view-value" style="color: var(--text-secondary);">${u.LastLogin ? new Date(u.LastLogin).toLocaleString() : 'Never logged in'}</div></div>
            </div>
        `;
        
        document.getElementById('view-content').innerHTML = html;
        document.getElementById('view-modal').style.display = 'flex';
    }
    
    function deleteUser(id, name) {
        Swal.fire({
            title: 'Deactivate User?', 
            html: `Are you sure you want to deactivate <strong>${name}</strong>? They will no longer be able to log in.`, 
            icon: 'warning',
            showCancelButton: true, confirmButtonColor: '#ef4444', confirmButtonText: 'Deactivate'
        }).then((result) => {
            if (result.isConfirmed) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('id', id);

                fetch('users.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    if(data.success) { Swal.fire('Deactivated!', data.message, 'success'); loadUsers(currentPage); }
                    else { Swal.fire('Error!', data.message, 'error'); }
                });
            }
        });
    }
    
    document.getElementById('user-form').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('submit-btn');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
        btn.disabled = true;
        
        fetch('users.php', { method: 'POST', body: new FormData(this) })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    closeModal('user-modal');
                    Swal.fire({title: 'Success!', text: data.message, icon: 'success', timer: 1500, showConfirmButton: false});
                    loadUsers(currentPage);
                } else {
                    Swal.fire('Error!', data.message, 'error');
                }
            })
            .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
    });
    
    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    function escapeHtml(str) { return String(str || '').replace(/[&<>"']/g, function(m) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;'}[m]; }); }
    window.onclick = function(e) { if (e.target.classList.contains('modal')) e.target.style.display = 'none'; }
    
    // Initial load
    document.addEventListener('DOMContentLoaded', () => loadUsers(1));
</script>
</body>
</html>