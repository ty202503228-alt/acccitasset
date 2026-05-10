<?php
// requests.php
session_start();
require_once 'db.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'Employee';

// Fetch the current user's precise approval permissions
$perm_stmt = $conn->prepare("SELECT CanEvaluate, CanNote, CanBudgetNote, CanApprove FROM Users WHERE UserID = ?");
$perm_stmt->bind_param("i", $user_id);
$perm_stmt->execute();
$perms = $perm_stmt->get_result()->fetch_assoc();
$can_evaluate = !empty($perms['CanEvaluate']) ? 1 : 0;
$can_note = !empty($perms['CanNote']) ? 1 : 0;
$can_budget = !empty($perms['CanBudgetNote']) ? 1 : 0;
$can_approve = !empty($perms['CanApprove']) ? 1 : 0;
$has_approval_rights = ($can_evaluate || $can_note || $can_budget || $can_approve) ? true : false;
$perm_stmt->close();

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

// NEW: Get hierarchical categories with parent-child relationships
function getParentCategories($conn) {
    $result = $conn->query("SELECT CategoryID, CategoryName FROM AssetCategories WHERE ParentCategoryID IS NULL ORDER BY CategoryName");
    $parents = [];
    while ($row = $result->fetch_assoc()) {
        $parents[] = $row;
    }
    return $parents;
}

function getChildCategories($conn, $parent_id) {
    $stmt = $conn->prepare("SELECT CategoryID, CategoryName FROM AssetCategories WHERE ParentCategoryID = ? ORDER BY CategoryName");
    $stmt->bind_param("i", $parent_id);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function buildHierarchicalCategoryOptions($conn) {
    $html = '';
    $parentCategories = getParentCategories($conn);
    
    foreach($parentCategories as $parent) {
        $html .= "<div class='custom-option parent-option' data-value='{$parent['CategoryID']}'>{$parent['CategoryName']}</div>";
        $children = getChildCategories($conn, $parent['CategoryID']);
        foreach($children as $child) {
            $html .= "<div class='custom-option child-option child-of-{$parent['CategoryID']}' data-value='{$child['CategoryID']}' style='display: none; padding-left: 20px;'>&nbsp;&nbsp;&nbsp;↳ {$child['CategoryName']}</div>";
        }
    }
    return $html;
}

// Handle AJAX requests for Server-Side Pagination
if (isset($_GET['ajax']) && $_GET['ajax'] == 'get_requests') {
    $page = max(1, intval($_GET['page'] ?? 1));
    $limit = max(1, intval($_GET['limit'] ?? 10));
    $offset = ($page - 1) * $limit;

    $search = $_GET['search'] ?? '';
    $priority = $_GET['priority'] ?? '';
    $status = $_GET['status'] ?? 'default';
    $dateStart = $_GET['date_start'] ?? '';
    $dateEnd = $_GET['date_end'] ?? '';

    $where = ["1=1"];
    $params = [];
    $types = "";

    // Elevate query view if user has approval rights
    if ($user_role !== 'Admin' && !$has_approval_rights) {
        $where[] = "r.RequestedBy = ?";
        $params[] = $user_id;
        $types .= "i";
    }

    if (!empty($search)) {
        $where[] = "(r.RequestType LIKE ? OR a.AssetTag LIKE ? OR a.AssetName LIKE ? OR c.CategoryName LIKE ? OR r.Justification LIKE ? OR r.Status LIKE ? OR ul.LocationName LIKE ? OR u.FullName LIKE ? OR u.Username LIKE ?)";
        $searchTerm = "%$search%";
        array_push($params, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
        $types .= "sssssssss";
    }

    if (!empty($priority)) {
        $where[] = "r.Priority = ?";
        $params[] = $priority;
        $types .= "s";
    }

    if ($status === 'default') {
        $where[] = "r.Status IN ('Pending', 'Evaluated', 'Noted', 'Budget Noted', 'Approved')";
    } elseif (!empty($status)) {
        $where[] = "r.Status = ?";
        $params[] = $status;
        $types .= "s";
    }

    if (!empty($dateStart)) {
        $where[] = "DATE(r.RequestDate) >= ?";
        $params[] = $dateStart;
        $types .= "s";
    }
    if (!empty($dateEnd)) {
        $where[] = "DATE(r.RequestDate) <= ?";
        $params[] = $dateEnd;
        $types .= "s";
    }

    $whereClause = implode(" AND ", $where);

    $countSql = "
        SELECT COUNT(*) as total
        FROM AssetRequests r
        LEFT JOIN Users u ON r.RequestedBy = u.UserID
        LEFT JOIN AssetLocations ul ON u.LocationID = ul.LocationID
        LEFT JOIN Assets a ON r.AssetID = a.AssetID
        LEFT JOIN AssetCategories c ON r.CategoryID = c.CategoryID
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
        SELECT r.*, 
               COALESCE(NULLIF(u.FullName, ''), u.Username) as RequesterName, u.UserID as RequesterID,
               ul.LocationName as RequesterLocation,
               a.AssetName, a.AssetTag, a.AssetPhoto, a.ImagePath,
               c.CategoryName
        FROM AssetRequests r
        LEFT JOIN Users u ON r.RequestedBy = u.UserID
        LEFT JOIN AssetLocations ul ON u.LocationID = ul.LocationID
        LEFT JOIN Assets a ON r.AssetID = a.AssetID
        LEFT JOIN AssetCategories c ON r.CategoryID = c.CategoryID
        WHERE $whereClause
        ORDER BY r.RequestDate DESC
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
    
    $requests = [];
    while ($row = $result->fetch_assoc()) {
        $requests[] = $row;
    }
    
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'data' => $requests,
        'pagination' => [
            'current_page' => $page,
            'total_pages' => $totalPages,
            'total_records' => $totalRecords,
            'limit' => $limit
        ]
    ]);
    exit();
}

if (isset($_GET['ajax']) && $_GET['ajax'] == 'get_dropdowns') {
    $assets = $conn->query("SELECT AssetID, AssetName, AssetTag, AssetPhoto, ImagePath FROM Assets WHERE IsActive = 1 ORDER BY AssetName")->fetch_all(MYSQLI_ASSOC);
    
    header('Content-Type: application/json');
    echo json_encode(['assets' => $assets]);
    exit();
}

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action == 'add') {
        $request_type = $_POST['request_type'];
        $priority = $_POST['priority'];
        $category_id = !empty($_POST['category_id']) ? intval($_POST['category_id']) : NULL;
        $asset_id = !empty($_POST['asset_id']) ? intval($_POST['asset_id']) : NULL;
        $required_date = !empty($_POST['required_date']) ? $_POST['required_date'] : NULL;
        $estimated_cost = !empty($_POST['estimated_cost']) ? floatval($_POST['estimated_cost']) : NULL;
        
        $justification = trim($_POST['justification']);
        
        // Compile specifications and product link into the specs field
        $product_link = trim($_POST['product_link'] ?? '');
        $specs_raw = trim($_POST['specifications'] ?? '');
        $specifications = $specs_raw;
        if (!empty($product_link)) {
            $specifications .= "\n\n[Reference Link]: " . $product_link;
        }
        
        $photo_path = NULL;
        if (isset($_FILES['request_photo']) && $_FILES['request_photo']['error'] === UPLOAD_ERR_OK) {
            $upload_dir = 'uploads/requests/';
            if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true); 
            
            $file_ext = strtolower(pathinfo($_FILES['request_photo']['name'], PATHINFO_EXTENSION));
            $allowed_exts = ['jpg', 'jpeg', 'png', 'webp'];
            
            if (in_array($file_ext, $allowed_exts)) {
                $filename = 'req_' . time() . '_' . uniqid() . '.' . $file_ext;
                $dest_path = $upload_dir . $filename;
                if (move_uploaded_file($_FILES['request_photo']['tmp_name'], $dest_path)) {
                    $photo_path = $dest_path;
                }
            }
        }
        
        $stmt = $conn->prepare("INSERT INTO AssetRequests (RequestedBy, AssetID, CategoryID, RequestType, Priority, EstimatedCost, RequiredDate, Justification, Specifications, RequestPhoto, Status, RequestDate) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'Pending', NOW())");
        $stmt->bind_param("iiissdssss", $user_id, $asset_id, $category_id, $request_type, $priority, $estimated_cost, $required_date, $justification, $specifications, $photo_path);
        
        if ($stmt->execute()) {
            $req_id = $conn->insert_id;
            recordAuditLog($conn, $asset_id, 'UPDATE', $user_id, "Submitted new $request_type Request (#REQ-$req_id). Priority: $priority. Reason: $justification");
            echo json_encode(['success' => true, 'message' => 'Request submitted successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // Elevate permission check
    if ($action == 'process' && ($user_role === 'Admin' || $has_approval_rights)) {
        $request_id = intval($_POST['request_id']);
        $status = $_POST['status']; // Can be: Evaluated, Noted, Budget Noted, Approved, Approve All, Rejected, Fulfilled
        $approval_comments = trim($_POST['approval_comments']);
        
        // Strict Backend Validation against the DB Permissions
        if ($status === 'Evaluated' && $can_evaluate != 1 && $user_role !== 'Admin') { echo json_encode(['success' => false, 'message' => 'You do not have permission to Evaluate requests.']); exit; }
        if ($status === 'Noted' && $can_note != 1 && $user_role !== 'Admin') { echo json_encode(['success' => false, 'message' => 'You do not have permission to Note requests.']); exit; }
        if ($status === 'Budget Noted' && $can_budget != 1 && $user_role !== 'Admin') { echo json_encode(['success' => false, 'message' => 'You do not have permission for Budget Notation.']); exit; }
        if (in_array($status, ['Approved', 'Approve All']) && $can_approve != 1 && $user_role !== 'Admin') { echo json_encode(['success' => false, 'message' => 'You do not have permission to Final Approve requests.']); exit; }

        $check_req = $conn->prepare("SELECT RequestType, AssetID, RequestedBy, Justification, Specifications FROM AssetRequests WHERE RequestID = ?");
        $check_req->bind_param("i", $request_id);
        $check_req->execute();
        $req_data = $check_req->get_result()->fetch_assoc();
        
        $conn->begin_transaction();
        
        try {
            if ($status === 'Approve All') {
                $update_sql = "UPDATE AssetRequests SET Status = 'Approved', ApprovalComments = ?, 
                               EvaluatedBy = IFNULL(EvaluatedBy, ?), EvaluatedDate = IFNULL(EvaluatedDate, NOW()),
                               NotedBy = IFNULL(NotedBy, ?), NotedDate = IFNULL(NotedDate, NOW()),
                               BudgetNotedBy = IFNULL(BudgetNotedBy, ?), BudgetNotedDate = IFNULL(BudgetNotedDate, NOW()),
                               ApprovedBy = ?, ApprovalDate = NOW() 
                               WHERE RequestID = ?";
                $params = [$approval_comments, $user_id, $user_id, $user_id, $user_id, $request_id];
                $types = "siiiii";
            } else {
                $update_sql = "UPDATE AssetRequests SET Status = ?, ApprovalComments = ? ";
                $params = [$status, $approval_comments];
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
                } elseif ($status === 'Approved') {
                    $update_sql .= ", ApprovedBy = ?, ApprovalDate = NOW() ";
                    array_push($params, $user_id); $types .= "i";
                } elseif ($status === 'Rejected') {
                    $update_sql .= ", ApprovedBy = ?, ApprovalDate = NOW() ";
                    array_push($params, $user_id); $types .= "i";
                } elseif ($status === 'Fulfilled') {
                    $update_sql .= ", FulfilledBy = ?, FulfilledDate = NOW() ";
                    array_push($params, $user_id); $types .= "i";
                }

                $update_sql .= " WHERE RequestID = ?";
                array_push($params, $request_id); $types .= "i";
            }

            $stmt = $conn->prepare($update_sql);
            $stmt->bind_param($types, ...$params);
            $stmt->execute();

            $log_status = ($status === 'Approve All') ? 'Approved (Fast-Tracked)' : $status;
            recordAuditLog($conn, $req_data['AssetID'], 'UPDATE', $user_id, "Processed Request #REQ-$request_id. Status advanced to: $log_status.");
            
            // --- Determine if this is a Maintenance Workflow ---
            $maintenance_types = ['Repair', 'Maintenance', 'Hardware Replacement', 'Repair / Check-up', 'Routine Maintenance'];
            $final_status = ($status === 'Approve All') ? 'Approved' : $status;

            if ($final_status === 'Approved' && in_array($req_data['RequestType'], $maintenance_types) && !empty($req_data['AssetID'])) {
                $maint_type = 'Corrective'; 
                if (in_array($req_data['RequestType'], ['Maintenance', 'Routine Maintenance'])) $maint_type = 'Routine';
                elseif (in_array($req_data['RequestType'], ['Hardware Replacement', 'Replacement'])) $maint_type = 'Upgrade';

                $maint_desc = "Issue Reported via Ticket #REQ-" . $request_id . ": " . $req_data['Justification'];
                $maint_notes = $req_data['Specifications'];
                $maint_status = 'Scheduled';
                $maint_date = date('Y-m-d');
                
                $insert_maint = $conn->prepare("INSERT INTO AssetMaintenance (AssetID, RequestID, MaintenanceType, MaintenanceDate, Description, Notes, Status, CreatedBy) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $insert_maint->bind_param("iisssssi", $req_data['AssetID'], $request_id, $maint_type, $maint_date, $maint_desc, $maint_notes, $maint_status, $user_id);
                $insert_maint->execute();
                $new_maint_id = $conn->insert_id;
                
                $update_asset = $conn->prepare("UPDATE Assets SET Status = 'Under Maintenance' WHERE AssetID = ?");
                $update_asset->bind_param("i", $req_data['AssetID']);
                $update_asset->execute();

                recordAuditLog($conn, $req_data['AssetID'], 'MAINTENANCE', $user_id, "Asset marked Under Maintenance automatically via Request #REQ-$request_id.");

                $conn->commit();
                echo json_encode([
                    'success' => true, 
                    'message' => 'Request fully approved and forwarded to Maintenance Records successfully.', 
                    'is_maintenance' => true,
                    'maint_id' => $new_maint_id,
                    'asset_id' => $req_data['AssetID']
                ]);
                exit();
            }

            $conn->commit();
            echo json_encode([
                'success' => true, 
                'message' => 'Request advanced to ' . $log_status, 
                'requester_id' => $req_data['RequestedBy'],
                'final_status' => $final_status
            ]);
            
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }

    if ($action == 'cancel') {
        $request_id = intval($_POST['request_id']);
        
        $check = $conn->prepare("SELECT RequestedBy, Status, AssetID FROM AssetRequests WHERE RequestID = ?");
        $check->bind_param("i", $request_id);
        $check->execute();
        $req = $check->get_result()->fetch_assoc();

        if (!in_array($req['Status'], ['Pending', 'Evaluated', 'Noted', 'Budget Noted'])) {
            echo json_encode(['success' => false, 'message' => 'Request has progressed too far to be cancelled.']);
            exit();
        }

        if ($req['RequestedBy'] == $user_id || $user_role === 'Admin' || $has_approval_rights) {
            $stmt = $conn->prepare("UPDATE AssetRequests SET Status = 'Cancelled' WHERE RequestID = ?");
            $stmt->bind_param("i", $request_id);
            if ($stmt->execute()) {
                recordAuditLog($conn, $req['AssetID'], 'UPDATE', $user_id, "Cancelled Request #REQ-$request_id.");
                echo json_encode(['success' => true, 'message' => 'Request cancelled successfully.']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Database error.']);
            }
        } else {
             echo json_encode(['success' => false, 'message' => 'Unauthorized action.']);
        }
        exit();
    }
    
    // Elevate fetch logic to allow checking if they have rights
    if ($action == 'get_request') {
        $request_id = intval($_POST['request_id']);
        $stmt = $conn->prepare("
            SELECT r.*, 
                   COALESCE(NULLIF(u.FullName, ''), u.Username) as RequesterName, u.UserID as RequesterID,
                   ul.LocationName as RequesterLocation,
                   a.AssetName, a.AssetTag, a.AssetPhoto, a.ImagePath,
                   c.CategoryName,
                   COALESCE(NULLIF(uE.FullName, ''), uE.Username) as EvaluatorName,
                   COALESCE(NULLIF(uN.FullName, ''), uN.Username) as NoterName,
                   COALESCE(NULLIF(uB.FullName, ''), uB.Username) as BudgetNoterName,
                   COALESCE(NULLIF(u2.FullName, ''), u2.Username) as ApproverName,
                   COALESCE(NULLIF(u3.FullName, ''), u3.Username) as FulfillerName
            FROM AssetRequests r
            LEFT JOIN Users u ON r.RequestedBy = u.UserID
            LEFT JOIN AssetLocations ul ON u.LocationID = ul.LocationID
            LEFT JOIN Assets a ON r.AssetID = a.AssetID
            LEFT JOIN AssetCategories c ON r.CategoryID = c.CategoryID
            LEFT JOIN Users uE ON r.EvaluatedBy = uE.UserID
            LEFT JOIN Users uN ON r.NotedBy = uN.UserID
            LEFT JOIN Users uB ON r.BudgetNotedBy = uB.UserID
            LEFT JOIN Users u2 ON r.ApprovedBy = u2.UserID
            LEFT JOIN Users u3 ON r.FulfilledBy = u3.UserID
            WHERE r.RequestID = ?
        ");
        $stmt->bind_param("i", $request_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $request = $result->fetch_assoc();
        
        if ($request && ($user_role === 'Admin' || $has_approval_rights || $request['RequestedBy'] == $user_id)) {
            recordAuditLog($conn, $request['AssetID'], 'VIEW', $user_id, "Viewed Details for Request #REQ-$request_id.");
            echo json_encode(['success' => true, 'data' => $request]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Request not found or unauthorized.']);
        }
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Asset Requests - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7;
            --brand-blue-light: #e0f2fe; --success: #10b981; --warning: #f59e0b; --danger: #ef4444;
            --modal-overlay: rgba(15, 23, 42, 0.5);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; display: flex; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; transition: all 0.3s ease; display: flex; flex-direction: column; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.25rem 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; gap: 1rem; align-items: center; justify-content: space-between; flex-wrap: wrap; }
        
        .search-filters-group { display: flex; gap: 1rem; flex: 1; flex-wrap: wrap; align-items: center; }
        
        .search-box { flex: 1; min-width: 200px; position: relative; }
        .search-box i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); }
        .search-box input { width: 100%; padding: 0.65rem 1rem 0.65rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); outline: none; transition: 0.2s;}
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .filter-box select { padding: 0.65rem 2rem 0.65rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); cursor: pointer; outline: none; appearance: none; background: #fff url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e") no-repeat right 0.75rem center / 1em; }
        .filter-box select:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .date-filter-box { display: flex; align-items: center; gap: 0.5rem; background: #ffffff; border: 1px solid var(--border-color); border-radius: 0.5rem; padding: 0.5rem 1rem; }
        .date-filter-box span { font-size: 0.85rem; color: var(--text-secondary); font-weight: 500; }
        .date-filter-box input { border: none; background: transparent; outline: none; font-family: 'Inter', sans-serif; font-size: 0.85rem; color: var(--text-primary); cursor: pointer;}
        
        .action-buttons { display: flex; gap: 0.75rem; flex-wrap: wrap; margin-left: auto; }
        .btn-action { border: none; padding: 0.65rem 1.25rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; font-size: 0.95rem; }
        .btn-add { background: var(--brand-blue); color: white; }
        .btn-add:hover { background: var(--brand-blue-hover); box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px; flex: 1; display: flex; flex-direction: column;}
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.05em; }
        tr.request-row { transition: background-color 0.2s; }
        tr.request-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.3rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 600; display: inline-block; background: #f8fafc; border: 1px solid var(--border-color); }
        .status-pending { color: #64748b; border-color: #e2e8f0; background: #f8fafc;}
        .status-evaluated { color: #d97706; border-color: #fde68a; background: #fffbeb;}
        .status-noted { color: #0284c7; border-color: #bae6fd; background: #f0f9ff;}
        .status-budget-noted { color: #4f46e5; border-color: #c7d2fe; background: #faf5ff;}
        .status-approved { color: #10b981; border-color: #6ee7b7; background: #ecfdf5;}
        .status-rejected { color: #dc2626; border-color: #fecaca; background: #fef2f2;}
        .status-fulfilled { color: #059669; border-color: #a7f3d0; background: #ecfdf5;}
        .status-cancelled { color: #64748b; text-decoration: line-through;}
        
        .priority-low { color: #64748b; }
        .priority-medium { color: #d97706; }
        .priority-high { color: #dc2626; }
        .priority-urgent { color: #dc2626; font-weight: 700; border-color: #fca5a5; background: #fef2f2;}

        .type-badge { display: inline-flex; align-items: center; gap: 4px; padding: 0.25rem 0.6rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 700; border: 1px solid currentColor;}

        .btn-icon { background: #f1f5f9; border: none; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-size: 0.9rem; width: 36px; height: 36px; border-radius: 0.5rem; display: inline-flex; align-items: center; justify-content: center; margin-right:4px;}
        .btn-icon:hover:not(:disabled) { background: #e2e8f0; color: var(--brand-blue); }
        .btn-icon.cancel-btn:hover:not(:disabled) { color: var(--danger); background: #fee2e2; }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; justify-content: center; flex: 1; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .pagination { display: flex; justify-content: center; gap: 0.5rem; margin-top: 2rem; }
        .pagination button { padding: 0.5rem 1rem; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 0.5rem; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-weight: 500; }
        .pagination button:hover:not(:disabled) { background: #f8fafc; color: var(--brand-blue); }
        .pagination button.active { background: var(--brand-blue-light); color: var(--brand-blue); border-color: var(--brand-blue-light); }

        /* Custom Searchable Dropdown CSS */
        .custom-dropdown { position: relative; }
        .dropdown-search { width: 100%; padding: 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; outline: none; transition: 0.2s; background: #f8fafc; cursor: text; font-weight: 500; color: var(--text-primary); }
        .dropdown-search:focus { border-color: var(--brand-blue); background: #ffffff; box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .dropdown-list { display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; max-height: 250px; overflow-y: auto; background: var(--card-bg); border: 1px solid var(--brand-blue); border-radius: 0.5rem; box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1); z-index: 100; }
        .dropdown-list.show { display: block; }
        .custom-option { padding: 0.8rem 1rem; cursor: pointer; border-bottom: 1px solid var(--border-color); font-size: 0.95rem; font-weight: 500; color: var(--text-primary); }
        .custom-option:last-child { border-bottom: none; }
        .custom-option:hover { background: var(--brand-blue-light); color: var(--brand-blue); }
        .custom-option.hidden { display: none; }

        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: var(--modal-overlay); backdrop-filter: blur(5px); align-items: center; justify-content: center; padding: 1rem; }
        .modal-content { background: var(--card-bg); border-radius: 1.25rem; width: 100%; max-width: 850px; max-height: 90vh; display: flex; flex-direction: column; position: relative; border: 1px solid rgba(255,255,255,0.5); box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); animation: modalPopIn 0.3s cubic-bezier(0.16, 1, 0.3, 1); overflow: hidden; }
        @keyframes modalPopIn { 0% { transform: scale(0.95) translateY(10px); opacity: 0; } 100% { transform: scale(1) translateY(0); opacity: 1; } }
        
        .modal-header { padding: 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: #ffffff; flex-shrink: 0; }
        .modal-header h2 { font-size: 1.25rem; font-weight: 700; color: var(--text-primary); margin:0; display: flex; align-items: center; gap: 0.5rem;}
        .close-modal { background: #f1f5f9; border: none; color: var(--text-secondary); font-size: 1.1rem; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s;}
        .close-modal:hover { background: #fee2e2; color: var(--danger); transform: rotate(90deg); }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; background: #f8fafc; }
        .modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; }
        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; align-items: center; gap: 0.75rem; background: #ffffff; flex-shrink: 0; }

        .form-section { background: #ffffff; padding: 1.5rem; border-radius: 1rem; border: 1px solid var(--border-color); margin-bottom: 1.25rem; box-shadow: 0 1px 3px rgba(0,0,0,0.02); }
        .form-section-title { font-size: 0.95rem; font-weight: 700; color: var(--brand-blue); margin-bottom: 1.25rem; display: flex; align-items: center; gap: 8px; border-bottom: 1px dashed var(--border-color); padding-bottom: 0.75rem;}

        .form-row { display: grid; gap: 1rem; margin-bottom: 1rem; }
        .form-row.double { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); }
        
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-size: 0.8rem; font-weight: 600; margin-bottom: 0.4rem; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.05em;}
        .form-group input, .form-group select, .form-group textarea { padding: 0.8rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.95rem; font-family: 'Inter', sans-serif; outline: none; transition: 0.2s; background: #f8fafc; color: var(--text-primary); font-weight: 500;}
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: var(--brand-blue); background: #ffffff; box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .form-group textarea { resize: vertical; min-height: 80px; }

        .btn-submit, .btn-cancel, .btn-print { border: none; padding: 0.8rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; font-size: 0.95rem; transition: 0.2s; display: flex; align-items: center; gap: 6px;}
        .btn-submit { background: var(--brand-blue); color: white; box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); transform: translateY(-1px); }
        .btn-cancel { background: #f1f5f9; color: var(--text-secondary); }
        .btn-cancel:hover { background: #e2e8f0; color: var(--text-primary); }
        .btn-print { background: #10b981; color: white; margin-right: auto;}
        .btn-print:hover { background: #059669; }

        .modal-body-top { display: flex; gap: 1.5rem; align-items: stretch; margin-bottom: 1rem; }
        .asset-photo-sidebar { width: 180px; flex-shrink: 0; display: flex; flex-direction: column; }
        .asset-photo-preview { width: 100%; flex: 1; min-height: 200px; border-radius: 0.75rem; border: 1px solid var(--border-color); background: #f1f5f9; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; position: relative; }
        .asset-photo-preview.uploadable { border: 2px dashed var(--brand-blue); cursor: pointer; transition: 0.2s; }
        .asset-photo-preview.uploadable:hover { background: var(--brand-blue-light); }
        .asset-photo-preview img { width: 100%; height: 100%; object-fit: cover; display: block; position: absolute; top:0; left:0;}
        .asset-fields-main { flex: 1; display: flex; flex-direction: column; }

        .view-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.75rem; text-transform: uppercase; margin-bottom: 0.35rem; letter-spacing: 0.05em; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; word-break: break-word; }
        
        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; align-items: center; justify-content: center; backdrop-filter: blur(2px); border-radius: 1.25rem;}
        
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

    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-clipboard-list" style="color: var(--brand-blue); margin-right: 8px;"></i> Asset Requests</h1>
                <p><?php echo ($user_role === 'Admin' || $has_approval_rights) ? 'Manage and process employee asset requests.' : 'Submit and track your requests for new assets or replacements.'; ?></p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-filters-group">
                <div class="search-box">
                    <i class="fas fa-search"></i>
                    <input type="text" id="live-search" placeholder="Search by ID, type, item, or status..." autocomplete="off">
                </div>

                <div class="filter-box">
                    <select id="priority-filter">
                        <option value="">All Priorities</option>
                        <option value="Low">Low</option>
                        <option value="Medium">Medium</option>
                        <option value="High">High</option>
                        <option value="Urgent">Urgent</option>
                    </select>
                </div>

                <div class="filter-box">
                    <select id="status-filter">
                        <option value="default" selected>Active Operations</option>
                        <option value="">All Statuses</option>
                        <option value="Pending">Pending</option>
                        <option value="Evaluated">Evaluated</option>
                        <option value="Noted">Noted</option>
                        <option value="Budget Noted">Budget Noted</option>
                        <option value="Approved">Approved</option>
                        <option value="Fulfilled">Fulfilled</option>
                        <option value="Rejected">Rejected</option>
                        <option value="Cancelled">Cancelled</option>
                    </select>
                </div>
                
                <div class="date-filter-box">
                    <span>From</span>
                    <input type="date" id="date-start" title="Start Date">
                    <span>To</span>
                    <input type="date" id="date-end" title="End Date">
                </div>
            </div>

            <div class="action-buttons">
                <button class="btn-action btn-add" onclick="openAddModal()"><i class="fas fa-plus"></i> New Request</button>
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

<div id="requestModal" class="modal">
    <div class="modal-content">
        <div id="form-loader" class="modal-loader-overlay" style="display: none;"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2><i class="fas fa-plus-circle" style="color: var(--brand-blue); margin-right: 8px;"></i> Submit Request</h2>
            <button type="button" onclick="closeModal('requestModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <form id="requestForm" class="modal-form-wrapper" enctype="multipart/form-data">
            <input type="hidden" name="action" value="add">
            
            <div class="modal-body">
                
                <div class="form-section modal-body-top" style="padding: 1.5rem;">
                    
                    <div class="asset-photo-sidebar">
                        <label style="font-size: 0.8rem; font-weight: 600; color: var(--text-secondary); margin-bottom: 0.4rem; text-transform: uppercase; letter-spacing: 0.05em;">Visual Reference</label>
                        
                        <div id="upload_wrapper" style="display:block; height: 100%;">
                            <label for="request_photo" class="asset-photo-preview uploadable">
                                <i class="fas fa-camera-retro" id="photo_icon"></i>
                                <span id="photo_text" style="color: var(--brand-blue);">Click to Upload</span>
                                <img id="photo_preview" src="" style="display:none;">
                            </label>
                            <input type="file" name="request_photo" id="request_photo" accept="image/*" style="display:none;" onchange="previewImage(this)">
                        </div>
                        
                        <div id="preview_wrapper" style="display:none; height: 100%;">
                            <div class="asset-photo-preview" style="cursor: default;">
                                <i class="fas fa-box-open" id="asset_preview_icon"></i>
                                <img id="asset_preview_img" src="" style="display:none;">
                            </div>
                        </div>
                    </div>

                    <div class="asset-fields-main">
                        <div class="form-row double" style="margin-bottom: 1.25rem;">
                            <div class="form-group">
                                <label>Request Type <span style="color:var(--danger)">*</span></label>
                                <select name="request_type" id="req_type_select" required onchange="toggleAssetFields()">
                                    <option value="">-- Select Type --</option>
                                    <option value="New Asset">New Asset</option>
                                    <option value="Hardware Replacement">Hardware Replacement</option>
                                    <option value="Software / License">Software / License</option>
                                    <option value="Repair / Check-up">Repair / Check-up</option>
                                    <option value="Routine Maintenance">Routine Maintenance</option>
                                    <option value="Transfer / Borrow">Transfer / Borrow</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Priority <span style="color:var(--danger)">*</span></label>
                                <select name="priority" required>
                                    <option value="Low">Low</option>
                                    <option value="Medium" selected>Medium</option>
                                    <option value="High">High</option>
                                    <option value="Urgent">Urgent</option>
                                </select>
                            </div>
                        </div>

                        <!-- NEW: Hierarchical Category Dropdown -->
                        <div class="form-group custom-dropdown" id="category_group" style="margin-bottom: 1.25rem;">
                            <label>Target Category <span style="color:var(--danger)">*</span></label>
                            <input type="hidden" name="category_id" id="cat_id_hidden">
                            <input type="text" class="dropdown-search" id="cat_search_input" placeholder="Search categories..." autocomplete="off">
                            <div class="dropdown-list" id="cat_list_container">
                                <?php echo buildHierarchicalCategoryOptions($conn); ?>
                            </div>
                        </div>
                        
                        <div class="form-group custom-dropdown" id="asset_group" style="display: none; margin-bottom: 1.25rem;">
                            <label>Select Target Asset <span style="color:var(--danger)">*</span></label>
                            <input type="hidden" name="asset_id" id="asset_id_hidden">
                            <input type="text" class="dropdown-search" id="asset_search_input" placeholder="Search specific asset to request..." autocomplete="off">
                            <div class="dropdown-list" id="asset_list_container"></div>
                        </div>
                        
                        <div class="form-row double" style="margin-bottom: 0;">
                            <div class="form-group">
                                <label>Required By Date</label>
                                <input type="date" name="required_date">
                            </div>
                            <div class="form-group" id="budget_group">
                                <label>Est. Cost / Budget (₱)</label>
                                <input type="number" step="0.01" name="estimated_cost" placeholder="0.00">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-section" style="margin-bottom: 0;">
                    <div class="form-section-title"><i class="fas fa-align-left" style="margin-right:4px;"></i> Details & Justification</div>
                    
                    <div class="form-group" style="margin-bottom:1.25rem;">
                        <label>Issue Summary / Justification <span style="color:var(--danger)">*</span></label>
                        <input type="text" name="justification" required placeholder="Brief reason (e.g., 'Need new laptop for field work')">
                    </div>

                    <div class="form-group" id="link_group" style="margin-bottom:1.25rem;">
                        <label>Product Link / Reference</label>
                        <input type="url" name="product_link" placeholder="e.g. https://store.com/item">
                    </div>
                    
                    <div class="form-group" style="margin-bottom:0;">
                        <label>Specifications / Detailed Notes</label>
                        <textarea name="specifications" placeholder="Hardware specs needed or detailed explanation of the issue..."></textarea>
                    </div>
                </div>
            </div>
            
            <div class="modal-actions">
                <button type="button" onclick="closeModal('requestModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit" id="submit-btn"><i class="fas fa-paper-plane"></i> Submit Request</button>
            </div>
        </form>
    </div>
</div>


<div id="viewProcessModal" class="modal">
    <div class="modal-content" style="max-width: 850px;">
        <div id="vp-loader" class="modal-loader-overlay"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2><i class="fas fa-clipboard-list" style="color: var(--brand-blue); margin-right: 8px;"></i> Request Details</h2>
            <button type="button" onclick="closeModal('viewProcessModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <div class="modal-form-wrapper">
            <div class="modal-body">
                <div id="vp-viewContent"></div>

                <?php if ($user_role === 'Admin' || $has_approval_rights): ?>
                <form id="processForm" style="display:none; margin-top: 1.5rem; border-top: 2px dashed var(--border-color); padding-top: 1.5rem;">
                    <input type="hidden" name="action" value="process">
                    <input type="hidden" id="process_request_id" name="request_id">
                    <input type="hidden" id="process_requester_id" name="requester_id">
                    
                    <div class="form-section-title" style="color:var(--brand-blue);"><i class="fas fa-tasks" style="margin-right:4px;"></i> Admin Processing</div>
                    
                    <div class="form-row double">
                        <div class="form-group" style="margin-bottom:0;">
                            <label>Next Action</label>
                            <select name="status" id="process_status" required style="border-color: var(--brand-blue); border-width: 2px; font-weight: 600;">
                                </select>
                        </div>
                    </div>
                    <div class="form-group" style="margin-top:1rem; margin-bottom:0;">
                        <label>Admin Comments / Resolution Notes</label>
                        <textarea name="approval_comments" id="process_comments" placeholder="Add notes for the requester or next approver..."></textarea>
                    </div>
                </form>
                <?php endif; ?>
            </div>
            
            <div class="modal-actions">
                <button type="button" onclick="printRequest()" class="btn-print" id="btn-print"><i class="fas fa-print"></i> Print Request</button>
                <button type="button" onclick="closeModal('viewProcessModal')" class="btn-cancel">Close</button>
                <?php if ($user_role === 'Admin' || $has_approval_rights): ?>
                <button type="button" id="btn-save-process" onclick="document.getElementById('processForm').dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));" class="btn-submit" style="display:none;"><i class="fas fa-save"></i> Save Update</button>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<script>
    const userRole = '<?php echo $user_role; ?>';
    const hasApprovalRights = <?php echo $has_approval_rights ? 'true' : 'false'; ?>;
    
    // Parse DB-backed permissions into JS object
    const userPerms = {
        canEvaluate: <?= $can_evaluate ?>,
        canNote: <?= $can_note ?>,
        canBudget: <?= $can_budget ?>,
        canApprove: <?= $can_approve ?>
    };

    let currentRequestsOnPage = [];
    let loadedAssets = []; 
    let currentPage = 1;
    const itemsPerPage = 10;
    let searchTimeout;
    
    // Global variable to hold data for printing
    let currentRequestDataForPrint = null;
    
    // NEW: Category hierarchy expansion logic for the modal dropdown
    function setupCategoryDropdown() {
        const catListContainer = document.getElementById('cat_list_container');
        if (!catListContainer) return;
        
        const parentOptions = catListContainer.querySelectorAll('.parent-option');
        const childOptions = catListContainer.querySelectorAll('.child-option');
        
        // Initially hide all child categories
        childOptions.forEach(opt => {
            opt.style.display = 'none';
        });
        
        // Function to show/hide children based on selected parent
        function updateChildVisibility() {
            // Get the currently selected value from the hidden input
            const selectedValue = document.getElementById('cat_id_hidden').value;
            const searchInput = document.getElementById('cat_search_input');
            
            // Hide all child categories first
            childOptions.forEach(opt => {
                opt.style.display = 'none';
            });
            
            if (selectedValue) {
                // Show children of the selected parent
                const childrenToShow = catListContainer.querySelectorAll(`.child-of-${selectedValue}`);
                childrenToShow.forEach(opt => {
                    opt.style.display = '';
                });
            }
        }
        
        // Add click handlers to parent options
        parentOptions.forEach(opt => {
            opt.addEventListener('click', () => {
                setTimeout(updateChildVisibility, 50);
            });
        });
        
        // Also update when the search input changes (after selection)
        const observer = new MutationObserver(function() {
            updateChildVisibility();
        });
        
        observer.observe(document.getElementById('cat_id_hidden'), { attributes: true, attributeFilter: ['value'] });
    }
    
    // --- CUSTOM SEARCHABLE DROPDOWN LOGIC ---
    function setupDropdown(dropdownId) {
        const container = document.getElementById(dropdownId);
        if(!container) return;
        
        const searchInput = container.querySelector('.dropdown-search');
        const hiddenInput = container.querySelector('input[type="hidden"]');
        const list = container.querySelector('.dropdown-list');
        const options = container.querySelectorAll('.custom-option');

        searchInput.addEventListener('focus', () => {
            list.classList.add('show');
            searchInput.value = ''; 
            options.forEach(opt => {
                opt.classList.remove('hidden');
                // Reset display for hierarchical options (show/hide based on parent selection)
                if (opt.classList.contains('child-option')) {
                    const selectedParent = hiddenInput.value;
                    if (selectedParent && opt.classList.contains(`child-of-${selectedParent}`)) {
                        opt.style.display = '';
                    } else if (!selectedParent) {
                        opt.style.display = 'none';
                    }
                }
            });
        });

        searchInput.addEventListener('input', (e) => {
            const val = e.target.value.toLowerCase();
            list.classList.add('show');
            let visibleCount = 0;
            
            const existingNoRes = list.querySelector('.no-results-option');
            if (existingNoRes) existingNoRes.remove();

            options.forEach(opt => {
                if (opt.textContent.toLowerCase().includes(val)) {
                    opt.classList.remove('hidden');
                    visibleCount++;
                } else {
                    opt.classList.add('hidden');
                }
            });

            if (visibleCount === 0) {
                const noRes = document.createElement('div');
                noRes.className = 'no-results-option';
                noRes.textContent = 'No matching results found';
                list.appendChild(noRes);
            }
        });

        options.forEach(opt => {
            opt.addEventListener('click', () => {
                hiddenInput.value = opt.getAttribute('data-value');
                searchInput.value = opt.textContent;
                list.classList.remove('show');
                
                // Update child visibility after selection
                if (opt.classList.contains('parent-option')) {
                    setTimeout(() => {
                        const childrenToShow = list.querySelectorAll(`.child-of-${opt.getAttribute('data-value')}`);
                        childrenToShow.forEach(child => {
                            child.style.display = '';
                        });
                    }, 10);
                }
            });
        });

        document.addEventListener('click', (e) => {
            if (!container.contains(e.target)) {
                list.classList.remove('show');
                let matched = false;
                options.forEach(opt => {
                    if(opt.getAttribute('data-value') === hiddenInput.value && hiddenInput.value !== "") {
                        searchInput.value = opt.textContent;
                        matched = true;
                    }
                });
                if(!matched) {
                    searchInput.value = '';
                    hiddenInput.value = '';
                }
            }
        });
    }

    function attachOptionEvents(listId, hiddenInputId, searchInputId, callback = null) {
        const list = document.getElementById(listId);
        const hiddenInput = document.getElementById(hiddenInputId);
        const searchInput = document.getElementById(searchInputId);
        
        Array.from(list.children).forEach(opt => {
            opt.addEventListener('click', () => {
                hiddenInput.value = opt.getAttribute('data-value');
                searchInput.value = opt.textContent;
                list.classList.remove('show');
                if(callback) callback();
            });
        });
    }

    // Initialize dropdowns
    setupDropdown('category_group');
    setupDropdown('asset_group');
    // Initialize category hierarchy for the modal
    setupCategoryDropdown();

    function loadRequests(page = 1) {
        currentPage = page;
        const container = document.getElementById('table-container');
        container.innerHTML = '<div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Loading requests...</p></div>';

        const search = encodeURIComponent(document.getElementById('live-search').value);
        const priority = encodeURIComponent(document.getElementById('priority-filter').value);
        const status = encodeURIComponent(document.getElementById('status-filter').value);
        const dateStart = encodeURIComponent(document.getElementById('date-start').value);
        const dateEnd = encodeURIComponent(document.getElementById('date-end').value);

        const url = `requests.php?ajax=get_requests&page=${page}&limit=${itemsPerPage}&search=${search}&priority=${priority}&status=${status}&date_start=${dateStart}&date_end=${dateEnd}&_t=` + new Date().getTime();

        fetch(url)
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    currentRequestsOnPage = data.data;
                    renderTable(currentRequestsOnPage);
                    renderPagination(data.pagination.total_pages, data.pagination.current_page);
                } else {
                    container.innerHTML = '<div class="loading-container"><p style="color: red;">Error: ' + (data.message || 'Unknown error') + '</p></div>';
                }
            })
            .catch(err => {
                console.error(err);
                container.innerHTML = '<div class="loading-container"><p style="color: red;">Failed to load records. Please refresh the page.</p></div>';
            });
    }

    function applyFilters() { loadRequests(1); }
    function renderPage(page) { loadRequests(page); }

    document.getElementById('live-search').addEventListener('input', () => {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(applyFilters, 400);
    });
    document.getElementById('date-start').addEventListener('change', applyFilters);
    document.getElementById('date-end').addEventListener('change', applyFilters);
    document.getElementById('priority-filter').addEventListener('change', applyFilters);
    document.getElementById('status-filter').addEventListener('change', applyFilters);
    
    function loadDropdowns() {
        return fetch('requests.php?ajax=get_dropdowns')
            .then(res => res.json())
            .then(data => {
                loadedAssets = data.assets; 
                let astHtml = '';
                data.assets.forEach(a => { 
                    astHtml += `<div class="custom-option" data-value="${a.AssetID}">${escapeHtml(a.AssetTag)} - ${escapeHtml(a.AssetName)}</div>`; 
                });
                document.getElementById('asset_list_container').innerHTML = astHtml;
                attachOptionEvents('asset_list_container', 'asset_id_hidden', 'asset_search_input', updateAssetPreview);
            });
    }

    function toggleAssetFields() {
        const type = document.getElementById('req_type_select').value;
        const catGroup = document.getElementById('category_group');
        const astGroup = document.getElementById('asset_group');
        const budgetGroup = document.getElementById('budget_group');
        const linkGroup = document.getElementById('link_group');
        
        const uploadWrapper = document.getElementById('upload_wrapper');
        const previewWrapper = document.getElementById('preview_wrapper');

        // Clear values
        document.getElementById('cat_id_hidden').value = '';
        document.getElementById('cat_search_input').value = '';
        document.getElementById('asset_id_hidden').value = '';
        document.getElementById('asset_search_input').value = '';

        if (type === 'New Asset' || type === 'Hardware Replacement' || type === 'Software / License' || type === '') {
            catGroup.style.display = 'flex';
            astGroup.style.display = 'none';
            budgetGroup.style.display = 'flex';
            linkGroup.style.display = 'flex';
            
            uploadWrapper.style.display = 'block';
            previewWrapper.style.display = 'none';
            document.getElementById('request_photo').value = ''; 
            document.getElementById('photo_preview').style.display = 'none';
            document.getElementById('photo_icon').style.display = 'block';
            document.getElementById('photo_text').style.display = 'block';
            
        } else {
            catGroup.style.display = 'none';
            astGroup.style.display = 'flex';
            budgetGroup.style.display = 'none';
            linkGroup.style.display = 'none';
            
            uploadWrapper.style.display = 'none';
            previewWrapper.style.display = 'block';
            updateAssetPreview(); 
        }
    }

    function previewImage(input) {
        const preview = document.getElementById('photo_preview');
        const icon = document.getElementById('photo_icon');
        const text = document.getElementById('photo_text');
        if (input.files && input.files[0]) {
            const reader = new FileReader();
            reader.onload = function(e) {
                preview.src = e.target.result;
                preview.style.display = 'block';
                icon.style.display = 'none';
                text.style.display = 'none';
            }
            reader.readAsDataURL(input.files[0]);
        }
    }

    function updateAssetPreview() {
        const assetId = document.getElementById('asset_id_hidden').value;
        const imgEl = document.getElementById('asset_preview_img');
        const iconEl = document.getElementById('asset_preview_icon');
        
        if(!assetId) {
            imgEl.style.display = 'none';
            iconEl.style.display = 'block';
            return;
        }

        const asset = loadedAssets.find(a => a.AssetID == assetId);
        if(asset) {
            let photo = asset.AssetPhoto || asset.ImagePath;
            if(photo) {
                imgEl.src = photo;
                imgEl.style.display = 'block';
                iconEl.style.display = 'none';
            } else {
                imgEl.style.display = 'none';
                iconEl.style.display = 'block';
            }
        }
    }
    
    function renderTable(requests) {
        const container = document.getElementById('table-container');
        if (!requests || !requests.length) {
            container.innerHTML = `<div style="text-align: center; padding: 4rem 2rem;"><i class="fas fa-clipboard" style="font-size: 3rem; color: var(--border-color); margin-bottom: 1.5rem;"></i><h3 style="color: var(--text-primary); font-size: 1.25rem;">No requests found</h3></div>`;
            return;
        }
        
        let html = `<table><thead><tr><th>ID & Date</th>${(userRole==='Admin' || hasApprovalRights) ? '<th>Requester</th>' : ''}<th>Target Item & Type</th><th>Purpose / Details</th><th>Priority</th><th>Status</th><th style="text-align:center;">Actions</th></tr></thead><tbody>`;
            
        requests.forEach(req => {
            let statusClass = `status-${req.Status.toLowerCase().replace(' ', '-')}`;
            let prioClass = `priority-${req.Priority.toLowerCase()}`;
            
            let itemText = req.AssetName ? escapeHtml(req.AssetTag + ' - ' + req.AssetName) : (req.CategoryName ? escapeHtml('Category: ' + req.CategoryName) : '<span style="color:#94a3b8; font-style:italic;">General</span>');
            let dateFormatted = new Date(req.RequestDate).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year:'numeric' });
            let reqDateDisplay = req.RequiredDate ? `<span style="font-size:0.8rem; color:var(--brand-blue); display:block; margin-top:2px;">Need by: ${new Date(req.RequiredDate).toLocaleDateString()}</span>` : '';
            
            let summaryText = req.Justification.length > 30 ? escapeHtml(req.Justification).substring(0, 30) + '...' : escapeHtml(req.Justification);
            let costDisplay = req.EstimatedCost > 0 ? `<div style="font-size:0.8rem; font-weight:600; color:var(--success); margin-top:2px;">Est: ₱${parseFloat(req.EstimatedCost).toLocaleString('en-US',{minimumFractionDigits:2})}</div>` : '';
            
            let rTypeStr = (req.RequestType || '').trim();
            if (rTypeStr === '') rTypeStr = 'Unspecified'; 

            let typeIcon = 'fa-circle';
            let typeColor = 'var(--text-secondary)';
            let typeBg = '#f1f5f9';

            if (rTypeStr === 'New Asset') { typeIcon = 'fa-plus-circle'; typeColor = '#0ea5e9'; typeBg = '#e0f2fe'; }
            else if (rTypeStr === 'Hardware Replacement' || rTypeStr === 'Replacement') { typeIcon = 'fa-exchange-alt'; typeColor = '#8b5cf6'; typeBg = '#f3e8ff'; }
            else if (rTypeStr === 'Software / License') { typeIcon = 'fa-laptop-code'; typeColor = '#0d9488'; typeBg = '#ccfbf1'; }
            else if (rTypeStr === 'Repair / Check-up' || rTypeStr === 'Repair') { typeIcon = 'fa-wrench'; typeColor = '#d97706'; typeBg = '#fef3c7'; }
            else if (rTypeStr === 'Routine Maintenance' || rTypeStr === 'Maintenance') { typeIcon = 'fa-tools'; typeColor = '#4f46e5'; typeBg = '#e0e7ff'; }
            else if (rTypeStr === 'Transfer / Borrow' || rTypeStr === 'Transfer') { typeIcon = 'fa-people-carry'; typeColor = '#ec4899'; typeBg = '#fce7f3'; }

            let typeBadge = `<span class="type-badge" style="color: ${typeColor}; background: ${typeBg}; border: 1px solid currentColor;"><i class="fas ${typeIcon}"></i> ${escapeHtml(rTypeStr)}</span>`;

            html += `
                <tr class="request-row">
                    <td>
                        <div style="font-weight: 700; color: var(--brand-blue);">#REQ-${req.RequestID}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top:2px;">${dateFormatted}</div>
                    </td>
                    ${(userRole==='Admin' || hasApprovalRights) ? `<td>
                        <div style="font-weight:600; color: var(--text-primary);"><i class="fas fa-user" style="color:var(--text-secondary); margin-right:4px;"></i>${escapeHtml(req.RequesterName || 'Unknown')}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top:2px;">Dept: ${escapeHtml(req.RequesterLocation || 'Unassigned')}</div>
                    </td>` : ''}
                    
                    <td>
                        <div style="font-size: 0.9rem; font-weight: 600; color: var(--text-primary); margin-bottom: 6px;">${itemText}</div>
                        <div>${typeBadge}</div>
                    </td>
                    
                    <td>
                        <span title="${escapeHtml(req.Justification)}" style="font-weight: 500; font-size: 0.9rem;">${summaryText}</span>
                        ${costDisplay}
                    </td>
                    <td>
                        <span class="badge ${prioClass}">${escapeHtml(req.Priority)}</span>
                        ${reqDateDisplay}
                    </td>
                    <td><span class="badge ${statusClass}">${escapeHtml(req.Status)}</span></td>
                    <td class="action-icons" style="white-space:nowrap; text-align:center;">
                        <button type="button" onclick="viewProcessRequest(${req.RequestID})" class="btn-icon" data-tooltip="View Details"><i class="fas fa-eye"></i></button>
                        ${(req.Status === 'Pending' || req.Status === 'Evaluated' || req.Status === 'Noted' || req.Status === 'Budget Noted') ? `<button type="button" onclick="cancelRequest(${req.RequestID})" class="btn-icon cancel-btn" data-tooltip="Cancel Request"><i class="fas fa-ban"></i></button>` : ''}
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
        document.getElementById('requestForm').reset();
        document.getElementById('form-loader').style.display = 'none';
        document.getElementById('requestModal').style.display = 'flex';
        
        // Reset the category dropdown to hide child options
        const catList = document.getElementById('cat_list_container');
        const childOptions = catList.querySelectorAll('.child-option');
        childOptions.forEach(opt => {
            opt.style.display = 'none';
        });
        
        loadDropdowns().then(() => {
            // Reset defaults
            document.getElementById('req_type_select').value = '';
            toggleAssetFields();
        });
    }
    
    function viewProcessRequest(id) {
        document.getElementById('vp-viewContent').style.display = 'none';
        
        if (userRole === 'Admin' || hasApprovalRights) {
            document.getElementById('processForm').style.display = 'none';
            document.getElementById('btn-save-process').style.display = 'none';
        }
        
        document.getElementById('vp-loader').style.display = 'flex';
        document.getElementById('viewProcessModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_request');
        formData.append('request_id', id);

        fetch('requests.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let r = response.data;
                currentRequestDataForPrint = r;
                
                let statusClass = `status-${r.Status.toLowerCase().replace(' ', '-')}`;
                
                let rTypeStr = (r.RequestType || '').trim();
                if(!rTypeStr) rTypeStr = 'Unspecified';

                let imageHtml = `<i class="fas fa-image"></i>`;
                let photoPath = r.RequestPhoto || r.AssetPhoto || r.ImagePath; 
                
                if (photoPath && photoPath.trim() !== '') {
                    imageHtml = `<img src="${escapeHtml(photoPath)}" onerror="this.onerror=null; this.style.display='none'; this.parentNode.innerHTML='<i class=\\'fas fa-image\\'></i>';">`;
                }

                let costHtml = r.EstimatedCost ? `<div class="view-row"><div class="view-label">Estimated Budget</div><div class="view-value" style="font-weight:600; color:var(--success);">₱${parseFloat(r.EstimatedCost).toLocaleString('en-US', {minimumFractionDigits:2})}</div></div>` : '';

                let html = `
                    <div class="form-section modal-body-top" style="padding: 1.5rem;">
                        <div class="asset-photo-sidebar">
                            <div class="asset-photo-preview" style="cursor: default; border: 1px solid var(--border-color);">
                                ${imageHtml}
                            </div>
                            <div style="text-align: center; margin-top: 1rem;">
                                <span class="badge ${statusClass}" style="font-size:0.85rem; padding: 0.4rem 1rem;">${escapeHtml(r.Status)}</span>
                            </div>
                        </div>
                        
                        <div class="asset-fields-main">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom: 1rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color);">
                                <div>
                                    <div style="font-weight: 700; color: var(--brand-blue); font-size: 1.2rem;">#REQ-${r.RequestID}</div>
                                    <div style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">Submitted on ${new Date(r.RequestDate).toLocaleString()}</div>
                                </div>
                                <span class="badge" style="font-size:0.8rem; background: var(--bg-color); color: var(--text-primary); border: 1px solid var(--border-color);"><i class="fas fa-file-alt" style="color:var(--text-secondary); margin-right:4px;"></i> ${escapeHtml(rTypeStr)}</span>
                            </div>

                            <div class="view-grid" style="grid-template-columns: 1fr 1fr; gap: 1rem;">
                                <div class="view-row"><div class="view-label">Requested By</div><div class="view-value" style="font-weight:600;"><i class="fas fa-user" style="color:var(--brand-blue); margin-right:4px;"></i>${escapeHtml(r.RequesterName) || '-'}</div></div>
                                <div class="view-row"><div class="view-label">Priority Level</div><div class="view-value">${escapeHtml(r.Priority)}</div></div>
                                
                                <div class="view-row"><div class="view-label">Target Category</div><div class="view-value">${escapeHtml(r.CategoryName) || '-'}</div></div>
                                <div class="view-row"><div class="view-label">Target Asset</div><div class="view-value" style="font-family: monospace; font-weight: 600; color: var(--brand-blue);">${r.AssetName ? escapeHtml(r.AssetTag + ' - ' + r.AssetName) : '-'}</div></div>
                                
                                ${costHtml}
                            </div>
                        </div>
                    </div>

                    <div class="form-section" style="margin-bottom: 0; padding: 1.5rem;">
                        <div class="form-section-title"><i class="fas fa-align-left" style="margin-right:4px;"></i> Details & Justification</div>
                        <div class="view-value" style="font-weight:600; margin-bottom: 1rem; font-size: 0.95rem;">${escapeHtml(r.Justification) || '-'}</div>
                        
                        <div class="view-label" style="margin-top:1rem;">Detailed Specifications / Notes / Links</div>
                        <div class="view-value" style="background:#f8fafc; padding:1rem; border-radius:0.75rem; border:1px solid var(--border-color); white-space: pre-wrap; font-size: 0.95rem; color: var(--text-secondary);">${escapeHtml(r.Specifications) || 'No detailed specifications provided.'}</div>
                    </div>
                `;

                html += `<div class="form-section" style="margin-top:1rem; margin-bottom: 0; padding: 1.5rem;">
                            <div class="form-section-title" style="color:var(--brand-blue);"><i class="fas fa-clipboard-check" style="margin-right:4px;"></i> 4-Level Approval Progress</div>
                            <div class="approval-timeline">`;
                
                if (r.EvaluatedBy) {
                    html += `<div class="timeline-item completed">
                                <div class="timeline-item-title">1. Evaluated By</div>
                                <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(r.EvaluatorName)} &bull; ${new Date(r.EvaluatedDate).toLocaleString()}</div>
                             </div>`;
                } else {
                    html += `<div class="timeline-item pending">
                                <div class="timeline-item-title">1. Evaluated By</div>
                                <div class="timeline-item-meta">Pending Review...</div>
                             </div>`;
                }

                if (r.NotedBy) {
                    html += `<div class="timeline-item completed">
                                <div class="timeline-item-title">2. Noted By</div>
                                <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(r.NoterName)} &bull; ${new Date(r.NotedDate).toLocaleString()}</div>
                             </div>`;
                } else {
                    html += `<div class="timeline-item pending">
                                <div class="timeline-item-title">2. Noted By</div>
                                <div class="timeline-item-meta">Pending Review...</div>
                             </div>`;
                }

                if (r.BudgetNotedBy) {
                    html += `<div class="timeline-item completed">
                                <div class="timeline-item-title">3. Budget Notation By</div>
                                <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(r.BudgetNoterName)} &bull; ${new Date(r.BudgetNotedDate).toLocaleString()}</div>
                             </div>`;
                } else {
                    html += `<div class="timeline-item pending">
                                <div class="timeline-item-title">3. Budget Notation By</div>
                                <div class="timeline-item-meta">Pending Review...</div>
                             </div>`;
                }

                if (r.ApprovedBy) {
                    let appColor = r.Status === 'Rejected' ? 'rejected' : 'approved';
                    let actionWord = r.Status === 'Rejected' ? '4. Rejected By' : '4. Final Approved By';
                    html += `<div class="timeline-item ${appColor}">
                                <div class="timeline-item-title">${actionWord}</div>
                                <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(r.ApproverName)} &bull; ${new Date(r.ApprovalDate).toLocaleString()}</div>
                             </div>`;
                } else {
                    html += `<div class="timeline-item pending">
                                <div class="timeline-item-title">4. Final Approved By</div>
                                <div class="timeline-item-meta">Pending Review...</div>
                             </div>`;
                }
                
                html += `</div></div>`;

                if (r.ApprovalComments) {
                    html += `
                        <div class="form-section" style="margin-top:1rem; margin-bottom: 0; padding: 1.5rem;">
                            <div class="view-row">
                                <div class="view-label">Admin Comments / Resolution</div>
                                <div class="view-value" style="background:#f0f9ff; padding:1rem; border-radius:0.75rem; border:1px solid var(--brand-blue-light); white-space: pre-wrap; font-size: 0.95rem;">${escapeHtml(r.ApprovalComments)}</div>
                            </div>
                        </div>
                    `;
                }

                document.getElementById('vp-viewContent').innerHTML = html;
                document.getElementById('vp-viewContent').style.display = 'block';

                if (userRole === 'Admin' || hasApprovalRights) {
                    let isMaintWaiting = (r.Status === 'Approved' && (r.RequestType === 'Repair' || r.RequestType === 'Maintenance' || r.RequestType === 'Repair / Check-up' || r.RequestType === 'Routine Maintenance'));
                    let canProcess = (r.Status !== 'Fulfilled' && r.Status !== 'Cancelled' && r.Status !== 'Rejected' && !isMaintWaiting);
                    
                    if(canProcess) {
                        const selectEl = document.getElementById('process_status');
                        selectEl.innerHTML = ''; 
                        
                        if (r.Status === 'Pending') {
                            if (userRole === 'Admin' || userPerms.canEvaluate) {
                                selectEl.innerHTML = `<option value="Evaluated">1. Evaluate Request</option><option value="Rejected">Reject Request</option>`;
                                if (userRole === 'Admin' || userPerms.canApprove) selectEl.innerHTML += `<option value="Approve All">⚡ Override: Approve All</option>`;
                            } else {
                                selectEl.innerHTML = `<option value="" disabled selected>Current Step: 1. Evaluate (You lack permission to Evaluate)</option>`;
                            }
                        } 
                        else if (r.Status === 'Evaluated') {
                            if (userRole === 'Admin' || userPerms.canNote) {
                                selectEl.innerHTML = `<option value="Noted">2. Note Request</option><option value="Rejected">Reject Request</option>`;
                                if (userRole === 'Admin' || userPerms.canApprove) selectEl.innerHTML += `<option value="Approve All">⚡ Override: Approve All</option>`;
                            } else {
                                selectEl.innerHTML = `<option value="" disabled selected>Current Step: 2. Note (You lack permission to Note)</option>`;
                            }
                        } 
                        else if (r.Status === 'Noted') {
                            if (userRole === 'Admin' || userPerms.canBudget) {
                                selectEl.innerHTML = `<option value="Budget Noted">3. Budget Notation</option><option value="Rejected">Reject Request</option>`;
                                if (userRole === 'Admin' || userPerms.canApprove) selectEl.innerHTML += `<option value="Approve All">⚡ Override: Approve All</option>`;
                            } else {
                                selectEl.innerHTML = `<option value="" disabled selected>Current Step: 3. Budget (You lack permission for Budget Notation)</option>`;
                            }
                        } 
                        else if (r.Status === 'Budget Noted') {
                            if (userRole === 'Admin' || userPerms.canApprove) {
                                selectEl.innerHTML = `<option value="Approved">4. Final Approve</option><option value="Rejected">Reject Request</option>`;
                            } else {
                                selectEl.innerHTML = `<option value="" disabled selected>Current Step: 4. Final Approve (You lack permission to Approve)</option>`;
                            }
                        } 
                        else if (r.Status === 'Approved') {
                            if (userRole === 'Admin' || userPerms.canApprove) {
                                selectEl.innerHTML = `<option value="Fulfilled">Mark as Fulfilled / Completed</option>`;
                            } else {
                                selectEl.innerHTML = `<option value="" disabled selected>Pending final fulfillment by Administrator...</option>`;
                            }
                        }

                        document.getElementById('process_request_id').value = r.RequestID;
                        document.getElementById('process_requester_id').value = r.RequesterID;
                        document.getElementById('process_comments').value = r.ApprovalComments || '';
                        
                        document.getElementById('processForm').style.display = 'block';
                        
                        if(selectEl.options.length > 0 && selectEl.options[0].disabled) {
                            document.getElementById('btn-save-process').style.display = 'none';
                        } else {
                            document.getElementById('btn-save-process').style.display = 'flex';
                        }
                    }
                }

                document.getElementById('vp-loader').style.display = 'none';
            }
        });
    }

    function printRequest() {
        if(!currentRequestDataForPrint) return;
        const r = currentRequestDataForPrint;
        
        let printWin = window.open('', '', 'width=850,height=900');
        
        let rTypeStr = (r.RequestType || '').trim();
        if(!rTypeStr) rTypeStr = 'Unspecified';
        let costDisplay = r.EstimatedCost > 0 ? `₱${parseFloat(r.EstimatedCost).toLocaleString('en-US',{minimumFractionDigits:2})}` : 'Not Specified';
        let requiredDate = r.RequiredDate ? new Date(r.RequiredDate).toLocaleDateString() : 'Not Specified';
        
        function formatSignature(name, dateStr) {
            if(!name) return `<div class="sig-name" style="color:#aaa; font-weight:normal;">[Pending]</div><div class="sig-date">&nbsp;</div>`;
            return `<div class="sig-name">${escapeHtml(name)}</div><div class="sig-date">${new Date(dateStr).toLocaleDateString()}</div>`;
        }

        printWin.document.write(`
            <html><head><title>Print Request #REQ-${r.RequestID}</title>
            <style>
                body { font-family: Arial, sans-serif; padding: 30px; margin: 0; color: #333; }
                .header { text-align: center; margin-bottom: 30px; padding-bottom: 20px; border-bottom: 2px solid #000; }
                .header h1 { margin: 0 0 5px 0; font-size: 24px; text-transform: uppercase; letter-spacing: 1px;}
                .header p { margin: 0; color: #666; font-size: 14px;}
                
                .section { margin-bottom: 25px; }
                .section-title { font-size: 14px; font-weight: bold; background: #eee; padding: 5px 10px; border: 1px solid #ccc; text-transform: uppercase;}
                
                table.details { width: 100%; border-collapse: collapse; border: 1px solid #ccc; }
                table.details th, table.details td { padding: 8px 10px; border: 1px solid #ccc; text-align: left; font-size: 13px; }
                table.details th { background: #f9f9f9; width: 25%; }
                
                .long-text { border: 1px solid #ccc; padding: 10px; font-size: 13px; min-height: 60px; white-space: pre-wrap;}
                
                .signatures { display: flex; justify-content: space-between; flex-wrap: wrap; margin-top: 50px; }
                .sig-box { width: 22%; margin-bottom: 30px; text-align: center; }
                .sig-line { border-top: 1px solid #000; margin-top: 40px; margin-bottom: 5px; width: 100%; }
                .sig-title { font-weight: bold; font-size: 12px; text-transform: uppercase; }
                .sig-name { font-size: 13px; font-weight: bold; margin-top:5px; text-transform: capitalize; }
                .sig-date { font-size: 11px; color: #666; }
                
                @media print { 
                    @page { margin: 1cm; }
                    body { -webkit-print-color-adjust: exact; }
                }
            </style>
            </head><body>
            
            <div class="header">
                <h1>AssetFlow</h1>
                <p>Official Asset Request Document</p>
                <h2>Request #REQ-${r.RequestID}</h2>
            </div>
            
            <div class="section">
                <div class="section-title">Request Information</div>
                <table class="details">
                    <tr><th>Date Submitted</th><td>${new Date(r.RequestDate).toLocaleString()}</td><th>Status</th><td style="font-weight:bold; text-transform:uppercase;">${r.Status}</td></tr>
                    <tr><th>Requester Name</th><td>${escapeHtml(r.RequesterName)}</td><th>Department/Location</th><td>${escapeHtml(r.RequesterLocation || 'Unassigned')}</td></tr>
                    <tr><th>Request Type</th><td>${escapeHtml(rTypeStr)}</td><th>Priority</th><td>${escapeHtml(r.Priority)}<\/td><table>
                    <tr><th>Target Category</th><td>${escapeHtml(r.CategoryName || 'N/A')}</td><th>Target Asset</th><td>${r.AssetName ? escapeHtml(r.AssetTag + ' - ' + r.AssetName) : 'N/A'}</td></tr>
                    <tr><th>Required By Date</th><td>${requiredDate}</td><th>Estimated Budget</th><td>${costDisplay}</td></tr>
                </table>
            </div>

            <div class="section">
                <div class="section-title">Purpose / Justification</div>
                <div class="long-text">${escapeHtml(r.Justification)}</div>
            </div>

            <div class="section">
                <div class="section-title">Detailed Specifications & Notes</div>
                <div class="long-text">${escapeHtml(r.Specifications) || 'None provided.'}</div>
            </div>

            <div class="section" style="margin-top: 50px;">
                <div class="section-title" style="margin-bottom:20px;">Approval Signatures</div>
                <div class="signatures">
                    <div class="sig-box">
                        <div class="sig-line"></div>
                        <div class="sig-title">1. Evaluated By</div>
                        ${formatSignature(r.EvaluatorName, r.EvaluatedDate)}
                    </div>
                    <div class="sig-box">
                        <div class="sig-line"></div>
                        <div class="sig-title">2. Noted By</div>
                        ${formatSignature(r.NoterName, r.NotedDate)}
                    </div>
                    <div class="sig-box">
                        <div class="sig-line"></div>
                        <div class="sig-title">3. Budget Notation</div>
                        ${formatSignature(r.BudgetNoterName, r.BudgetNotedDate)}
                    </div>
                    <div class="sig-box">
                        <div class="sig-line"></div>
                        <div class="sig-title">4. Approved By</div>
                        ${formatSignature(r.ApproverName, r.ApprovalDate)}
                    </div>
                </div>
            </div>

            </body></html>
        `);
        printWin.document.close();
        
        setTimeout(() => {
            printWin.print();
        }, 250);
    }

    function cancelRequest(id) {
        Swal.fire({
            title: 'Cancel Request?',
            text: `Are you sure you want to cancel request #REQ-${id}?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Yes, Cancel'
        }).then((result) => {
            if (result.isConfirmed) {
                const formData = new FormData();
                formData.append('action', 'cancel');
                formData.append('request_id', id);

                fetch('requests.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(response => {
                    if (response.success) { Swal.fire({title:'Cancelled!', text:response.message, icon:'success', confirmButtonColor:'#0ea5e9'}); loadRequests(currentPage); } 
                    else { Swal.fire('Error!', response.message, 'error'); }
                });
            }
        });
    }
    
    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    
    document.getElementById('requestForm').addEventListener('submit', function(e) {
        e.preventDefault();
        
        const type = document.getElementById('req_type_select').value;
        if ((type === 'New Asset' || type === 'Hardware Replacement' || type === 'Software / License') && !document.getElementById('cat_id_hidden').value) {
            Swal.fire('Error', 'Please select a Target Category from the list.', 'error');
            return;
        }
        if ((type === 'Repair / Check-up' || type === 'Routine Maintenance' || type === 'Transfer / Borrow') && !document.getElementById('asset_id_hidden').value) {
            Swal.fire('Error', 'Please select a Target Asset from the list.', 'error');
            return;
        }

        const btn = document.getElementById('submit-btn');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Submitting...';
        btn.disabled = true;

        fetch('requests.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Success!', text: response.message, icon: 'success', confirmButtonColor:'#0ea5e9'});
                closeModal('requestModal'); loadRequests(1);
            } else { Swal.fire('Error!', response.message, 'error'); }
        })
        .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
    });

    if(document.getElementById('processForm')) {
        document.getElementById('processForm').addEventListener('submit', function(e) {
            e.preventDefault();
            const btn = document.getElementById('btn-save-process');
            const origText = btn.innerHTML;
            btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
            btn.disabled = true;

            fetch('requests.php', { method: 'POST', body: new FormData(this) })
            .then(res => res.json())
            .then(response => {
                if (response.success) {
                    
                    if (response.is_maintenance) {
                        Swal.fire({
                            title: 'Forwarded to Maintenance',
                            text: response.message,
                            icon: 'info',
                            confirmButtonColor: '#0ea5e9'
                        });
                        closeModal('viewProcessModal');
                        loadRequests(currentPage);
                    } 
                    else {
                        const newStatus = response.final_status || document.getElementById('process_status').value;
                        
                        if (newStatus === 'Approved') {
                            const requesterId = document.getElementById('process_requester_id').value;
                            const reqId = document.getElementById('process_request_id').value;
                            
                            Swal.fire({
                                title: 'Request Fully Approved!',
                                text: "Do you want to assign an asset to this user right now?",
                                icon: 'success',
                                showCancelButton: true,
                                confirmButtonColor: '#0ea5e9',
                                cancelButtonColor: '#64748b',
                                confirmButtonText: 'Yes, Assign Now',
                                cancelButtonText: 'Maybe Later'
                            }).then((result) => {
                                if (result.isConfirmed) {
                                    window.location.href = `assignments.php?auto_assign=true&user_id=${requesterId}&req_id=${reqId}`;
                                } else {
                                    closeModal('viewProcessModal');
                                    loadRequests(currentPage);
                                }
                            });
                        } else {
                            Swal.fire({title: 'Updated!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                            closeModal('viewProcessModal');
                            loadRequests(currentPage);
                        }
                    }
                } else { 
                    Swal.fire('Error!', response.message, 'error'); 
                }
            })
            .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
        });
    }

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
    
    window.onclick = function(event) { if (event.target.classList.contains('modal')) event.target.style.display = 'none'; }
    document.addEventListener('DOMContentLoaded', () => loadRequests(1));
</script>
</body>
</html>