<?php
// my_requests.php
session_start();
require_once 'db.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'Employee';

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

// Get hierarchical categories with parent-child relationships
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
        $html .= "<div class='custom-option parent-option' data-value='{$parent['CategoryID']}'><span>{$parent['CategoryName']}</span></div>";
        $children = getChildCategories($conn, $parent['CategoryID']);
        foreach($children as $child) {
            $html .= "<div class='custom-option child-option child-of-{$parent['CategoryID']}' data-value='{$child['CategoryID']}' style='display: none;'>{$child['CategoryName']}</div>";
        }
    }
    return $html;
}

// Handle AJAX requests for fetching list
if (isset($_GET['ajax']) && $_GET['ajax'] == 'get_requests') {
    $stmt = $conn->prepare("
        SELECT r.*, 
               a.AssetName, a.AssetTag, a.AssetPhoto, a.ImagePath,
               c.CategoryName,
               u2.Username as ApproverName
        FROM AssetRequests r
        LEFT JOIN Assets a ON r.AssetID = a.AssetID
        LEFT JOIN AssetCategories c ON r.CategoryID = c.CategoryID
        LEFT JOIN Users u2 ON r.ApprovedBy = u2.UserID
        WHERE r.RequestedBy = ?
        ORDER BY r.RequestDate DESC
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    $requests = [];
    while ($row = $result->fetch_assoc()) {
        $requests[] = $row;
    }
    
    header('Content-Type: application/json');
    echo json_encode($requests);
    exit();
}

// Handle AJAX request for dropdown data
if (isset($_GET['ajax']) && $_GET['ajax'] == 'get_dropdowns') {
    // Only Assets assigned to THIS user (for Repair/Replacement requests)
    $stmt = $conn->prepare("SELECT AssetID, AssetName, AssetTag, AssetPhoto, ImagePath FROM Assets WHERE AssignedTo = ? AND IsActive = 1 ORDER BY AssetName");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $my_assets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    
    header('Content-Type: application/json');
    echo json_encode(['my_assets' => $my_assets]);
    exit();
}

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    // --- ADD REQUEST ---
    if ($action == 'add') {
        $request_type = $_POST['request_type'];
        $priority = $_POST['priority'];
        $category_id = !empty($_POST['category_id']) ? intval($_POST['category_id']) : NULL;
        $asset_id = !empty($_POST['asset_id']) ? intval($_POST['asset_id']) : NULL;
        $required_date = !empty($_POST['required_date']) ? $_POST['required_date'] : NULL;
        $estimated_cost = !empty($_POST['estimated_cost']) ? floatval($_POST['estimated_cost']) : NULL;
        $justification = trim($_POST['justification']);
        
        // Compile specifications and product link
        $product_link = trim($_POST['product_link'] ?? '');
        $specs_raw = trim($_POST['specifications'] ?? '');
        $specifications = $specs_raw;
        if (!empty($product_link)) {
            $specifications .= "\n\n[Reference Link]: " . $product_link;
        }
        
        // Handle Image Upload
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
            recordAuditLog($conn, $asset_id, 'REQUEST', $user_id, "Employee submitted a $request_type Request (#REQ-$req_id). Priority: $priority.");
            echo json_encode(['success' => true, 'message' => 'Your request has been submitted successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // --- EDIT REQUEST ---
    if ($action == 'edit') {
        $request_id = intval($_POST['request_id']);
        
        // Verify ownership and ensure the request is still pending
        $check = $conn->prepare("SELECT RequestedBy, Status, RequestPhoto FROM AssetRequests WHERE RequestID = ?");
        $check->bind_param("i", $request_id);
        $check->execute();
        $req = $check->get_result()->fetch_assoc();

        if (!$req || $req['RequestedBy'] != $user_id) {
            echo json_encode(['success' => false, 'message' => 'Unauthorized action.']);
            exit();
        }
        if ($req['Status'] !== 'Pending') {
            echo json_encode(['success' => false, 'message' => 'Only pending requests can be edited.']);
            exit();
        }

        $request_type = $_POST['request_type'];
        $priority = $_POST['priority'];
        $category_id = !empty($_POST['category_id']) ? intval($_POST['category_id']) : NULL;
        $asset_id = !empty($_POST['asset_id']) ? intval($_POST['asset_id']) : NULL;
        $required_date = !empty($_POST['required_date']) ? $_POST['required_date'] : NULL;
        $estimated_cost = !empty($_POST['estimated_cost']) ? floatval($_POST['estimated_cost']) : NULL;
        $justification = trim($_POST['justification']);
        
        // Compile specifications and product link
        $product_link = trim($_POST['product_link'] ?? '');
        $specs_raw = trim($_POST['specifications'] ?? '');
        $specifications = $specs_raw;
        if (!empty($product_link)) {
            $specifications .= "\n\n[Reference Link]: " . $product_link;
        }

        // Handle Image Upload (retains old photo if no new one is uploaded)
        $photo_path = $req['RequestPhoto']; 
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
                    if (!empty($req['RequestPhoto']) && file_exists($req['RequestPhoto'])) {
                        unlink($req['RequestPhoto']);
                    }
                }
            }
        }

        $stmt = $conn->prepare("UPDATE AssetRequests SET AssetID=?, CategoryID=?, RequestType=?, Priority=?, EstimatedCost=?, RequiredDate=?, Justification=?, Specifications=?, RequestPhoto=? WHERE RequestID=?");
        $stmt->bind_param("iisssdsssi", $asset_id, $category_id, $request_type, $priority, $estimated_cost, $required_date, $justification, $specifications, $photo_path, $request_id);
        
        if ($stmt->execute()) {
            recordAuditLog($conn, $asset_id, 'UPDATE', $user_id, "Employee edited Request #REQ-$request_id.");
            echo json_encode(['success' => true, 'message' => 'Your request has been updated successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }

    // --- CANCEL REQUEST ---
    if ($action == 'cancel') {
        $request_id = intval($_POST['request_id']);
        
        $check = $conn->prepare("SELECT RequestedBy, Status, AssetID FROM AssetRequests WHERE RequestID = ?");
        $check->bind_param("i", $request_id);
        $check->execute();
        $req = $check->get_result()->fetch_assoc();

        if (!$req || $req['RequestedBy'] != $user_id) {
            echo json_encode(['success' => false, 'message' => 'Unauthorized action.']);
            exit();
        }

        if ($req['Status'] !== 'Pending') {
            echo json_encode(['success' => false, 'message' => 'Only pending requests can be cancelled.']);
            exit();
        }

        $stmt = $conn->prepare("UPDATE AssetRequests SET Status = 'Cancelled' WHERE RequestID = ?");
        $stmt->bind_param("i", $request_id);
        if ($stmt->execute()) {
            recordAuditLog($conn, $req['AssetID'], 'UPDATE', $user_id, "Employee cancelled Request #REQ-$request_id.");
            echo json_encode(['success' => true, 'message' => 'Request cancelled successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error.']);
        }
        exit();
    }
    
    // --- GET SINGLE REQUEST DATA ---
    if ($action == 'get_request') {
        $request_id = intval($_POST['request_id']);
        $stmt = $conn->prepare("
            SELECT r.*, 
                   a.AssetName, a.AssetTag, a.AssetPhoto, a.ImagePath,
                   c.CategoryName,
                   u2.Username as ApproverName,
                   u3.Username as FulfillerName,
                   m.MaintenanceID, m.Status as MaintStatus, m.MaintenanceType, 
                   m.MaintenanceDate, m.PerformedBy, m.Cost as MaintCost, 
                   m.Notes as MaintNotes
            FROM AssetRequests r
            LEFT JOIN Assets a ON r.AssetID = a.AssetID
            LEFT JOIN AssetCategories c ON r.CategoryID = c.CategoryID
            LEFT JOIN Users u2 ON r.ApprovedBy = u2.UserID
            LEFT JOIN Users u3 ON r.FulfilledBy = u3.UserID
            LEFT JOIN AssetMaintenance m ON m.RequestID = r.RequestID
            WHERE r.RequestID = ? AND r.RequestedBy = ?
        ");
        $stmt->bind_param("ii", $request_id, $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $request = $result->fetch_assoc();
        
        if ($request) {
            recordAuditLog($conn, $request['AssetID'], 'VIEW', $user_id, "Employee viewed details for Request #REQ-$request_id.");
            echo json_encode(['success' => true, 'data' => $request]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Request not found or access denied.']);
        }
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=yes">
    <title>My Requests - AssetFlow</title>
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

        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; gap: 1rem; align-items: center; justify-content: space-between; flex-wrap: wrap; }
        .search-box { flex: 1; min-width: 250px; position: relative; }
        .search-box i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); }
        .search-box input { width: 100%; padding: 0.75rem 1rem 0.75rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); outline: none; transition: 0.2s;}
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .action-buttons { display: flex; gap: 0.75rem; flex-wrap: wrap; }
        .btn-action { border: none; padding: 0.75rem 1.25rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; font-size: 0.95rem; }
        .btn-add { background: var(--brand-blue); color: white; }
        .btn-add:hover { background: var(--brand-blue-hover); box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px; flex: 1; display: flex; flex-direction: column;}
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.05em; }
        tr.request-row { transition: background-color 0.2s; }
        tr.request-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.3rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 600; display: inline-block; background: #f8fafc; border: 1px solid var(--border-color); }
        .status-pending { color: #d97706; border-color: #fde68a; background: #fffbeb;}
        .status-approved { color: #0284c7; border-color: #bae6fd; background: #f0f9ff;}
        .status-rejected { color: #dc2626; border-color: #fecaca; background: #fef2f2;}
        .status-fulfilled { color: #059669; border-color: #a7f3d0; background: #ecfdf5;}
        .status-cancelled { color: #64748b; }
        
        /* Maintenance Specific Badges */
        .status-scheduled { color: #d97706; border-color: #fde68a; background: #fffbeb; }
        .status-in-progress { color: #0284c7; border-color: #bae6fd; background: #f0f9ff; }
        .status-completed { color: #059669; border-color: #a7f3d0; background: #ecfdf5; }
        .status-retired { color: #dc2626; border-color: #fca5a5; background: #fef2f2; }
        
        .priority-low { color: #64748b; }
        .priority-medium { color: #d97706; }
        .priority-high { color: #dc2626; }
        .priority-urgent { color: #dc2626; font-weight: 700; border-color: #fca5a5; background: #fef2f2;}

        /* Request Type Badge System */
        .type-badge { display: inline-flex; align-items: center; gap: 4px; padding: 0.25rem 0.6rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 700; border: 1px solid currentColor;}

        .btn-icon { background: var(--brand-blue-light); border: none; color: var(--brand-blue); cursor: pointer; transition: 0.2s; font-size: 0.9rem; width: 36px; height: 36px; border-radius: 0.5rem; display: inline-flex; align-items: center; justify-content: center; margin-right:4px;}
        .btn-icon:hover { background: var(--brand-blue); color: white; box-shadow: 0 2px 4px rgba(14, 165, 233, 0.2); }
        .btn-icon.edit-btn { background: #fef3c7; color: #d97706; }
        .btn-icon.edit-btn:hover { background: #d97706; color: white; box-shadow: 0 2px 4px rgba(217, 119, 6, 0.2); }
        .btn-icon.cancel-btn { background: #fee2e2; color: var(--danger); }
        .btn-icon.cancel-btn:hover { background: var(--danger); color: white; box-shadow: 0 2px 4px rgba(220, 38, 38, 0.2); }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; justify-content: center; flex: 1; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        /* Custom Searchable Dropdown CSS - Enhanced for Readonly / Accordion */
        .custom-dropdown { position: relative; }
        .dropdown-search { 
            width: 100%; padding: 0.75rem 1rem; border: 1px solid var(--border-color); 
            border-radius: 0.5rem; outline: none; transition: 0.2s; 
            background: #ffffff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E") no-repeat right 0.75rem center / 1em; 
            cursor: pointer; font-weight: 500; color: var(--text-primary);
            -webkit-appearance: none;
            appearance: none;
        }
        /* Keep editable search for assets slightly different if needed, but styling applies to both */
        .dropdown-search:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .dropdown-list { 
            display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; 
            max-height: 280px; overflow-y: auto; background: var(--card-bg); 
            border: 1px solid var(--brand-blue); border-radius: 0.5rem; 
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1); z-index: 100; 
        }
        .dropdown-list.show { display: block; }
        .custom-option { 
            padding: 0.8rem 1rem; cursor: pointer; border-bottom: 1px solid var(--border-color); 
            font-size: 0.95rem; font-weight: 500; color: var(--text-primary);
            transition: all 0.2s ease;
        }
        
        /* Category specific accordion styling */
        .parent-option { 
            font-weight: 700 !important; background: #f8fafc; 
            display: flex; justify-content: space-between; align-items: center; 
            border-left: 3px solid transparent; 
        }
        .parent-option:hover { border-left-color: var(--brand-blue); background: #f1f5f9; }
        .parent-option::after { 
            content: '\f107'; font-family: 'Font Awesome 5 Free'; font-weight: 900; 
            font-size: 0.8rem; color: var(--text-secondary); transition: transform 0.2s;
        }
        .parent-option.expanded::after { transform: rotate(180deg); color: var(--brand-blue); }
        .child-option { 
            font-size: 0.9rem !important; padding-left: 2rem !important; 
            background: #ffffff; border-left: 3px solid var(--brand-blue-light); 
        }
        .child-option:hover { background: var(--brand-blue-light); border-left-color: var(--brand-blue); }

        .custom-option:last-child { border-bottom: none; }
        .custom-option.hidden { display: none; }
        .custom-option:active { background: var(--brand-blue-light); transform: scale(0.99); }
        .no-results-option { padding: 0.8rem 1rem; font-size: 0.95rem; color: var(--text-secondary); font-style: italic; text-align: center; }

        /* --- PREMIUM MODAL STYLES - Enhanced for Mobile Responsiveness --- */
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: var(--modal-overlay); backdrop-filter: blur(5px); align-items: center; justify-content: center; padding: 0.5rem; }
        .modal-content { 
            background: var(--card-bg); border-radius: 1.25rem; width: 100%; max-width: 800px; max-height: 90vh; 
            display: flex; flex-direction: column; position: relative; border: 1px solid rgba(255,255,255,0.5); 
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); animation: modalPopIn 0.3s cubic-bezier(0.16, 1, 0.3, 1); 
            overflow: hidden; 
        }
        @keyframes modalPopIn { 0% { transform: scale(0.95) translateY(10px); opacity: 0; } 100% { transform: scale(1) translateY(0); opacity: 1; } }
        
        .modal-header { 
            padding: 1rem 1.25rem; border-bottom: 1px solid var(--border-color); 
            display: flex; justify-content: space-between; align-items: center; 
            background: #ffffff; flex-shrink: 0; 
        }
        .modal-header h2 { font-size: 1.1rem; font-weight: 700; color: var(--text-primary); margin:0; display: flex; align-items: center; gap: 0.5rem;}
        .close-modal { 
            background: #f1f5f9; border: none; color: var(--text-secondary); 
            font-size: 1rem; width: 32px; height: 32px; border-radius: 50%; 
            cursor: pointer; display: flex; align-items: center; justify-content: center; 
            transition: 0.2s; 
        }
        .close-modal:hover { background: #fee2e2; color: var(--danger); transform: rotate(90deg); }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; background: #f8fafc; }
        .modal-body { padding: 1rem; overflow-y: auto; flex: 1; }
        
        /* Responsive form sections */
        .form-section { background: #ffffff; padding: 1rem; border-radius: 1rem; border: 1px solid var(--border-color); margin-bottom: 1rem; box-shadow: 0 1px 3px rgba(0,0,0,0.02); }
        .form-section-title { font-size: 0.85rem; font-weight: 700; color: var(--brand-blue); margin-bottom: 1rem; display: flex; align-items: center; gap: 8px; border-bottom: 1px dashed var(--border-color); padding-bottom: 0.5rem;}

        .form-row { display: grid; gap: 0.75rem; margin-bottom: 0.75rem; }
        .form-row.double { grid-template-columns: 1fr; gap: 0.75rem; }
        
        .form-group { display: flex; flex-direction: column; }
        .form-group label { font-size: 0.75rem; font-weight: 600; margin-bottom: 0.3rem; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.05em;}
        .form-group input, .form-group select, .form-group textarea { 
            padding: 0.7rem 0.9rem; border: 1px solid var(--border-color); border-radius: 0.5rem; 
            font-size: 0.9rem; font-family: 'Inter', sans-serif; outline: none; transition: 0.2s; 
            background: #f8fafc; color: var(--text-primary); font-weight: 500;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: var(--brand-blue); background: #ffffff; box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .form-group textarea { resize: vertical; min-height: 80px; }

        .btn-submit, .btn-cancel { 
            border: none; padding: 0.7rem 1.2rem; border-radius: 0.5rem; 
            font-weight: 600; cursor: pointer; font-size: 0.9rem; transition: 0.2s; 
            display: flex; align-items: center; gap: 6px;
        }
        .btn-submit { background: var(--brand-blue); color: white; box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); transform: translateY(-1px); }
        .btn-cancel { background: #f1f5f9; color: var(--text-secondary); }
        .btn-cancel:hover { background: #e2e8f0; color: var(--text-primary); }

        /* --- Profile Style Modal Split Layout - Responsive --- */
        .modal-body-top { display: flex; flex-direction: column; gap: 1rem; margin-bottom: 1rem; }
        .asset-photo-sidebar { width: 100%; flex-shrink: 0; display: flex; flex-direction: column; }
        .asset-photo-preview { width: 100%; aspect-ratio: 1/1; max-height: 180px; border-radius: 0.75rem; border: 1px solid var(--border-color); background: #f1f5f9; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; position: relative; }
        .asset-photo-preview.uploadable { border: 2px dashed var(--brand-blue); cursor: pointer; transition: 0.2s; }
        .asset-photo-preview.uploadable:hover { background: var(--brand-blue-light); }
        .asset-photo-preview img { width: 100%; height: 100%; object-fit: cover; display: block; position: absolute; top:0; left:0;}
        .asset-photo-preview i { font-size: 2rem; color: #cbd5e1; margin-bottom: 0.3rem;}
        .asset-photo-preview span { font-size: 0.7rem; font-weight: 600; color: var(--text-secondary); }
        .asset-fields-main { flex: 1; display: flex; flex-direction: column; }

        .view-grid { display: grid; grid-template-columns: 1fr; gap: 1rem; }
        .view-row { display: flex; flex-direction: column; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.7rem; text-transform: uppercase; margin-bottom: 0.25rem; letter-spacing: 0.05em; }
        .view-value { color: var(--text-primary); font-size: 0.85rem; font-weight: 500; word-break: break-word; }
        
        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; align-items: center; justify-content: center; backdrop-filter: blur(2px); border-radius: 1.25rem;}

        .modal-actions { 
            padding: 1rem; border-top: 1px solid var(--border-color); 
            display: flex; justify-content: flex-end; gap: 0.75rem; 
            background: #ffffff; flex-shrink: 0; 
            flex-wrap: wrap;
        }

        [data-tooltip] { position: relative; cursor: pointer; }
        [data-tooltip]::before { content: attr(data-tooltip); position: absolute; bottom: 130%; left: 50%; transform: translateX(-50%) translateY(5px); background-color: #1e293b; color: #fff; padding: 0.4rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 500; white-space: nowrap; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]::after { content: ''; position: absolute; bottom: 110%; left: 50%; transform: translateX(-50%); border-width: 5px; border-style: solid; border-color: #1e293b transparent transparent transparent; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]:hover::before { opacity: 1; visibility: visible; transform: translateX(-50%) translateY(0); }
        [data-tooltip]:hover::after { opacity: 1; visibility: visible; }

        /* Tablet and Desktop Responsive */
        @media (min-width: 640px) {
            .modal-body-top { flex-direction: row; gap: 1.5rem; }
            .asset-photo-sidebar { width: 180px; }
            .view-grid { grid-template-columns: repeat(2, 1fr); }
            .form-row.double { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1rem; }
            .form-group label { font-size: 0.8rem; }
            .form-group input, .form-group select, .form-group textarea { padding: 0.8rem 1rem; font-size: 0.95rem; }
            .modal-header h2 { font-size: 1.25rem; }
            .modal-header { padding: 1.25rem 1.5rem; }
            .modal-body { padding: 1.5rem; }
            .modal-actions { padding: 1.25rem 1.5rem; }
        }

        @media (max-width: 768px) { 
            .main-content { margin-left: 0; width: 100%; padding: 1rem; padding-top: 4rem; } 
            .modal-content { max-width: 95%; }
            .custom-option { padding: 0.7rem 0.9rem; font-size: 0.9rem; }
            .dropdown-list { max-height: 200px; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-paper-plane" style="color: var(--brand-blue); margin-right: 8px;"></i> My Requests</h1>
                <p>Submit and track your requests for new assets, repairs, or replacements.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search by ID, type, item, or status..." autocomplete="off">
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
    </div>
</div>

<div id="requestModal" class="modal">
    <div class="modal-content">
        <div id="form-loader" class="modal-loader-overlay" style="display: none;"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2 id="modal_title_text"><i class="fas fa-plus-circle" style="color: var(--brand-blue); margin-right: 8px;"></i> Submit Request</h2>
            <button type="button" onclick="closeModal('requestModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <form id="requestForm" class="modal-form-wrapper" enctype="multipart/form-data">
            <input type="hidden" name="action" id="form_action" value="add">
            <input type="hidden" name="request_id" id="edit_request_id" value="">
            
            <div class="modal-body">
                <div class="form-section modal-body-top" style="padding: 1rem;">
                    <div class="asset-photo-sidebar">
                        <label style="font-size: 0.7rem; font-weight: 600; color: var(--text-secondary); margin-bottom: 0.3rem; text-transform: uppercase; letter-spacing: 0.05em;">Visual Reference</label>
                        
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
                        <div class="form-row double" style="margin-bottom: 0.75rem;">
                            <div class="form-group">
                                <label>Request Type <span style="color:var(--danger)">*</span></label>
                                <select name="request_type" id="req_type_select" required onchange="toggleAssetFields()">
                                    <option value="New Asset" selected>New Asset</option>
                                    <option value="Hardware Replacement">Hardware Replacement</option>
                                    <option value="Software / License">Software / License</option>
                                    <option value="Repair / Check-up">Repair / Check-up</option>
                                    <option value="Routine Maintenance">Routine Maintenance</option>
                                    <option value="Transfer / Borrow">Transfer / Borrow</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Priority <span style="color:var(--danger)">*</span></label>
                                <select name="priority" id="priority_select" required>
                                    <option value="Low">Low</option>
                                    <option value="Medium" selected>Medium</option>
                                    <option value="High">High</option>
                                    <option value="Urgent">Urgent</option>
                                </select>
                            </div>
                        </div>

                        <div class="form-group custom-dropdown" id="category_group" style="margin-bottom: 0.75rem;">
                            <label>Target Category <span style="color:var(--danger)">*</span></label>
                            <input type="hidden" name="category_id" id="cat_id_hidden">
                            <input type="text" class="dropdown-search" id="cat_search_input" placeholder="Select Target Category..." autocomplete="off" readonly style="cursor: pointer;">
                            <div class="dropdown-list" id="cat_list_container">
                                <?php echo buildHierarchicalCategoryOptions($conn); ?>
                            </div>
                        </div>
                        
                        <div class="form-group custom-dropdown" id="asset_group" style="display: none; margin-bottom: 0.75rem;">
                            <label>Select Target Asset <span style="color:var(--danger)">*</span></label>
                            <input type="hidden" name="asset_id" id="asset_id_hidden">
                            <input type="text" class="dropdown-search" id="asset_search_input" placeholder="Search specific asset to request..." autocomplete="off">
                            <div class="dropdown-list" id="asset_list_container"></div>
                        </div>
                        
                        <div class="form-row double" style="margin-bottom: 0;">
                            <div class="form-group">
                                <label>Required By Date</label>
                                <input type="date" name="required_date" id="required_date_input">
                            </div>
                            <div class="form-group" id="budget_group">
                                <label>Est. Cost / Budget (₱)</label>
                                <input type="number" step="0.01" name="estimated_cost" id="estimated_cost_input" placeholder="0.00">
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-section" style="margin-bottom: 0; padding: 1rem;">
                    <div class="form-section-title"><i class="fas fa-align-left" style="margin-right:4px;"></i> Details & Justification</div>
                    
                    <div class="form-group" style="margin-bottom:0.75rem;">
                        <label id="label_justification">Business Purpose / Reason <span style="color:var(--danger)">*</span></label>
                        <input type="text" name="justification" id="justification_input" required placeholder="Why do you need this requested item?">
                    </div>

                    <div class="form-group" id="link_group" style="margin-bottom:0.75rem;">
                        <label>Product Link / Reference</label>
                        <input type="url" name="product_link" id="product_link_input" placeholder="e.g. https://store.com/item">
                    </div>
                    
                    <div class="form-group" style="margin-bottom:0;">
                        <label id="label_specifications">Model & Required Specifications</label>
                        <textarea name="specifications" id="specifications_input" placeholder="Specify exact model, RAM, storage size, OS, or specific features needed..."></textarea>
                    </div>
                </div>
            </div>
            
            <div class="modal-actions">
                <button type="button" onclick="closeModal('requestModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit" id="submit-btn"><i class="fas fa-paper-plane"></i> <span id="submit-btn-text">Submit Request</span></button>
            </div>
        </form>
    </div>
</div>

<div id="viewModal" class="modal">
    <div class="modal-content" style="max-width: 850px;">
        <div id="view-loader" class="modal-loader-overlay"><div class="spinner"></div></div>
        <div class="modal-header">
            <h2><i class="fas fa-clipboard-list" style="color: var(--brand-blue); margin-right: 8px;"></i> Request Details</h2>
            <button type="button" onclick="closeModal('viewModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-form-wrapper">
            <div class="modal-body" id="viewContent"></div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('viewModal')" class="btn-cancel">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
    let loadedAssets = [];

    // --- ENHANCED CUSTOM DROPDOWN LOGIC ---
    function setupDropdown(dropdownId) {
        const container = document.getElementById(dropdownId);
        if(!container) return;
        
        const searchInput = container.querySelector('.dropdown-search');
        const hiddenInput = container.querySelector('input[type="hidden"]');
        const list = container.querySelector('.dropdown-list');
        const isReadonly = searchInput.hasAttribute('readonly');

        // Open dropdown on focus
        const openDropdown = () => {
            list.classList.add('show');
            
            if (!isReadonly) {
                searchInput.value = ''; 
                Array.from(list.children).forEach(opt => {
                    if(opt.classList.contains('no-results-option')) return;
                    opt.classList.remove('hidden');
                });
            } else {
                // If it's readonly (Category), ensure parent options are visible, 
                // but hide all children initially to act as accordion
                Array.from(list.children).forEach(opt => {
                    if(opt.classList.contains('no-results-option')) return;
                    opt.classList.remove('hidden');
                    if (opt.classList.contains('child-option')) {
                        opt.style.display = 'none';
                    }
                });
            }
        };

        searchInput.addEventListener('focus', openDropdown);
        searchInput.addEventListener('click', openDropdown);

        // Search filtering (only for non-readonly fields like Asset Selection)
        searchInput.addEventListener('input', (e) => {
            if (isReadonly) return;
            
            const val = e.target.value.toLowerCase();
            list.classList.add('show');
            let visibleCount = 0;
            
            const existingNoRes = list.querySelector('.no-results-option');
            if (existingNoRes) existingNoRes.remove();

            Array.from(list.children).forEach(opt => {
                if(opt.classList.contains('no-results-option')) return;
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

        // Use mousedown event delegation for reliable option selection
        list.addEventListener('mousedown', (e) => {
            const opt = e.target.closest('.custom-option');
            if (opt && !opt.classList.contains('no-results-option')) {
                e.preventDefault(); // Prevents input blur which would instantly close the dropdown
                
                // Specific Logic for Category Accordion
                if (dropdownId === 'category_group' && opt.classList.contains('parent-option')) {
                    const val = opt.getAttribute('data-value');
                    const children = list.querySelectorAll(`.child-of-${val}`);
                    
                    if (children.length > 0) {
                        const isHidden = children[0].style.display === 'none';
                        
                        // Accordion: Collapse all parents and hide all children first
                        list.querySelectorAll('.parent-option').forEach(p => p.classList.remove('expanded'));
                        list.querySelectorAll('.child-option').forEach(c => c.style.display = 'none');
                        
                        if (isHidden) {
                            children.forEach(c => c.style.display = 'block');
                            opt.classList.add('expanded');
                        }
                        return; // Stop here! Do NOT close dropdown or select the parent value.
                    }
                }

                // Normal selection (Child option, parent with no children, or normal asset selection)
                const val = opt.getAttribute('data-value');
                const text = opt.textContent.replace('↳', '').trim();
                
                hiddenInput.value = val;
                hiddenInput.setAttribute('value', val); // Triggers DOM changes
                searchInput.value = text;
                list.classList.remove('show');
                
                if (dropdownId === 'asset_group') {
                    updateAssetPreview();
                }
            }
        });

        // Close dropdown when clicking outside
        document.addEventListener('mousedown', (e) => {
            if (!container.contains(e.target)) {
                list.classList.remove('show');
                // For editable inputs, restore previous value if they typed something invalid
                if (!isReadonly) {
                    let matched = false;
                    Array.from(list.children).forEach(opt => {
                        if(opt.getAttribute('data-value') === hiddenInput.value && hiddenInput.value !== "") {
                            searchInput.value = opt.textContent.replace('↳', '').trim();
                            matched = true;
                        }
                    });
                    if(!matched) { searchInput.value = ''; hiddenInput.value = ''; }
                }
            }
        });
        
        // Touch-specific: close dropdown on tap outside
        document.addEventListener('touchstart', (e) => {
            if (!container.contains(e.target)) {
                setTimeout(() => list.classList.remove('show'), 100);
            }
        });
    }

    // Initialize Dropdowns
    setupDropdown('category_group');
    setupDropdown('asset_group');

    function loadRequests() {
        fetch('my_requests.php?ajax=get_requests')
            .then(res => res.json())
            .then(data => { renderTable(data); document.getElementById('live-search').dispatchEvent(new Event('input')); });
    }
    
    function loadDropdowns() {
        return fetch('my_requests.php?ajax=get_dropdowns')
            .then(res => res.json())
            .then(data => {
                loadedAssets = data.my_assets; 
                let astHtml = '';
                if(data.my_assets.length === 0) {
                    astHtml = '<div class="no-results-option">No assets currently assigned to you.</div>';
                } else {
                    data.my_assets.forEach(a => { 
                        astHtml += `<div class="custom-option" data-value="${a.AssetID}">${escapeHtml(a.AssetTag)} - ${escapeHtml(a.AssetName)}</div>`; 
                    });
                }
                document.getElementById('asset_list_container').innerHTML = astHtml;
            });
    }

    // Handle Form Dynamics
    function toggleAssetFields(clearValues = true) {
        const type = document.getElementById('req_type_select').value;
        const catGroup = document.getElementById('category_group');
        const astGroup = document.getElementById('asset_group');
        const budgetGroup = document.getElementById('budget_group');
        const linkGroup = document.getElementById('link_group');
        
        const uploadWrapper = document.getElementById('upload_wrapper');
        const previewWrapper = document.getElementById('preview_wrapper');

        // Label and Input elements for dynamic swapping
        const lblJustification = document.getElementById('label_justification');
        const inpJustification = document.getElementById('justification_input');
        const lblSpecs = document.getElementById('label_specifications');
        const inpSpecs = document.getElementById('specifications_input');

        // Optional clear
        if(clearValues) {
            document.getElementById('cat_id_hidden').value = '';
            document.getElementById('cat_search_input').value = '';
            document.getElementById('asset_id_hidden').value = '';
            document.getElementById('asset_search_input').value = '';
        }

        if (type === 'New Asset' || type === 'Hardware Replacement' || type === 'Software / License') {
            lblJustification.innerHTML = 'Business Purpose / Reason <span style="color:var(--danger)">*</span>';
            inpJustification.placeholder = "Why do you need this requested item?";
            lblSpecs.textContent = 'Model & Required Specifications';
            inpSpecs.placeholder = "Specify exact model, RAM, storage size, OS, or specific features needed...";
        } else if (type === 'Repair / Check-up' || type === 'Routine Maintenance') {
            lblJustification.innerHTML = 'Issue Summary / Diagnosis <span style="color:var(--danger)">*</span>';
            inpJustification.placeholder = "e.g., 'Screen is cracked', 'Won't turn on', 'Overheating'";
            lblSpecs.textContent = 'Detailed Symptoms / Technician Notes';
            inpSpecs.placeholder = "Describe when the issue happens, error codes shown, or previous troubleshooting done...";
        } else if (type === 'Transfer / Borrow') {
            lblJustification.innerHTML = 'Purpose of Transfer/Borrow <span style="color:var(--danger)">*</span>';
            inpJustification.placeholder = "e.g., 'Temporary use for field work', 'Department relocation'";
            lblSpecs.textContent = 'Duration & Additional Conditions';
            inpSpecs.placeholder = "Specify how long you need it, and any other relevant details...";
        } else {
            lblJustification.innerHTML = 'Issue Summary / Justification <span style="color:var(--danger)">*</span>';
            inpJustification.placeholder = "Brief reason...";
            lblSpecs.textContent = 'Specifications / Detailed Notes';
            inpSpecs.placeholder = "Additional details...";
        }

        if (type === 'New Asset' || type === 'Hardware Replacement' || type === 'Software / License' || type === '') {
            catGroup.style.display = 'flex';
            astGroup.style.display = 'none';
            budgetGroup.style.display = 'flex';
            linkGroup.style.display = 'flex';
            
            uploadWrapper.style.display = 'block';
            previewWrapper.style.display = 'none';
            
            if(clearValues) {
                document.getElementById('request_photo').value = ''; 
                document.getElementById('photo_preview').style.display = 'none';
                document.getElementById('photo_icon').style.display = 'block';
                document.getElementById('photo_text').style.display = 'block';
            }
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
        if (!requests.length) {
            container.innerHTML = `<div style="text-align: center; padding: 5rem 2rem;"><i class="fas fa-clipboard" style="font-size: 3.5rem; color: #cbd5e1; margin-bottom: 1.5rem;"></i><h3 style="color: var(--text-primary); font-size: 1.25rem;">No requests found</h3><p style="color: var(--text-secondary); margin-top:0.5rem;">You haven't submitted any requests yet.</p></div>`;
            return;
        }
        
        let html = `<table><thead><tr><th>ID & Date</th><th>Type & Target</th><th>Purpose / Details</th><th>Priority</th><th>Status</th><th style="text-align:center;">Actions</th></tr></thead><tbody>`;
            
        requests.forEach(req => {
            let statusClass = `status-${req.Status.toLowerCase()}`;
            let prioClass = `priority-${req.Priority.toLowerCase()}`;
            
            let itemText = req.AssetName ? escapeHtml(req.AssetTag + ' - ' + req.AssetName) : (req.CategoryName ? escapeHtml('Category: ' + req.CategoryName) : '<span style="color:#94a3b8; font-style:italic;">General Request</span>');
            let dateFormatted = new Date(req.RequestDate).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year:'numeric' });
            let reqDateDisplay = req.RequiredDate ? `<span style="font-size:0.8rem; color:var(--brand-blue); display:block; margin-top:2px;">Need by: ${new Date(req.RequiredDate).toLocaleDateString()}</span>` : '';
            
            let summaryText = req.Justification ? (req.Justification.length > 40 ? escapeHtml(req.Justification.substring(0, 40)) + '...' : escapeHtml(req.Justification)) : '-';
            let costDisplay = req.EstimatedCost > 0 ? `<div style="font-size:0.8rem; font-weight:600; color:var(--success); margin-top:2px;">Est: ₱${parseFloat(req.EstimatedCost).toLocaleString('en-US',{minimumFractionDigits:2})}</div>` : '';

            // --- CUSTOM BADGE FOR REQUEST TYPE ---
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
            // -------------------------------------

            html += `
                <tr class="request-row" data-search="${escapeHtml((req.RequestID + ' ' + req.RequestType + ' ' + itemText + ' ' + req.Status).toLowerCase())}">
                    <td>
                        <div style="font-weight: 700; color: var(--brand-blue);">#REQ-${req.RequestID}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top:2px;">${dateFormatted}</div>
                    </td>
                    <td>
                        <div style="margin-bottom: 6px;">${typeBadge}</div>
                        <div style="font-size: 0.9rem; font-weight: 600; color: var(--text-primary);">${itemText}</div>
                    </td>
                    <td>
                        <div style="font-size: 0.85rem; color: var(--text-secondary);" title="${escapeHtml(req.Justification)}">${summaryText}</div>
                        ${costDisplay}
                    </td>
                    <td>
                        <span class="badge ${prioClass}">${escapeHtml(req.Priority)}</span>
                        ${reqDateDisplay}
                    </td>
                    <td><span class="badge ${statusClass}">${escapeHtml(req.Status)}</span></td>
                    <td class="action-icons" style="white-space:nowrap; text-align:center;">
                        <button onclick="viewRequest(${req.RequestID})" class="btn-icon" data-tooltip="View Details"><i class="fas fa-eye"></i></button>
                        ${req.Status === 'Pending' ? `
                            <button onclick="openEditModal(${req.RequestID})" class="btn-icon edit-btn" data-tooltip="Edit Request"><i class="fas fa-edit"></i></button>
                            <button onclick="cancelRequest(${req.RequestID})" class="btn-icon cancel-btn" data-tooltip="Cancel Request"><i class="fas fa-ban"></i></button>
                        ` : ''}
                    </td>
                </tr>`;
        });
        html += `</tbody></table><div id="no-results-msg" style="display: none; text-align: center; padding: 4rem; color: var(--text-secondary); font-size:1.1rem;">No requests match your search criteria.</div>`;
        container.innerHTML = html;
    }

    document.getElementById('live-search').addEventListener('input', function() {
        const searchInput = this.value.toLowerCase();
        const rows = document.querySelectorAll('.request-row');
        let visibleCount = 0;
        rows.forEach(row => {
            if (row.getAttribute('data-search').includes(searchInput) || row.innerText.toLowerCase().includes(searchInput)) { row.style.display = ''; visibleCount++; } 
            else { row.style.display = 'none'; }
        });
        const msg = document.getElementById('no-results-msg');
        if(msg) msg.style.display = (visibleCount === 0 && rows.length > 0) ? 'block' : 'none';
    });
    
    function openAddModal() {
        // Reset form completely for adding
        document.getElementById('requestForm').reset();
        document.getElementById('form_action').value = 'add';
        document.getElementById('edit_request_id').value = '';
        
        // Reset UI Texts
        document.getElementById('modal_title_text').innerHTML = '<i class="fas fa-plus-circle" style="color: var(--brand-blue); margin-right: 8px;"></i> Submit Request';
        document.getElementById('submit-btn-text').textContent = 'Submit Request';
        document.getElementById('submit-btn').style.background = 'var(--brand-blue)';
        
        // Reset the category dropdown to hide child options and reset inputs
        const catList = document.getElementById('cat_list_container');
        const childOptions = catList.querySelectorAll('.child-option');
        childOptions.forEach(opt => {
            opt.style.display = 'none';
        });
        document.getElementById('cat_id_hidden').value = '';
        document.getElementById('cat_search_input').value = '';
        
        // Clear dynamically displayed photos
        document.getElementById('photo_preview').style.display = 'none';
        document.getElementById('photo_preview').src = '';
        document.getElementById('photo_icon').style.display = 'block';
        document.getElementById('photo_text').style.display = 'block';

        document.getElementById('form-loader').style.display = 'none';
        document.getElementById('requestModal').style.display = 'flex';
        
        // Fetch fresh dropdowns and reset dynamic fields
        loadDropdowns().then(() => {
            document.getElementById('req_type_select').value = 'New Asset'; 
            toggleAssetFields(true);
        });
    }

    function openEditModal(id) {
        // Reset form base
        document.getElementById('requestForm').reset();
        document.getElementById('form_action').value = 'edit';
        document.getElementById('edit_request_id').value = id;

        // Alter UI for Edit
        document.getElementById('modal_title_text').innerHTML = `<i class="fas fa-edit" style="color: #d97706; margin-right: 8px;"></i> Edit Request #REQ-${id}`;
        document.getElementById('submit-btn-text').textContent = 'Save Changes';
        document.getElementById('submit-btn').style.background = '#d97706';

        document.getElementById('form-loader').style.display = 'flex';
        document.getElementById('requestModal').style.display = 'flex';

        // Ensure dropdowns exist, then fetch specific request data
        if(loadedAssets.length === 0) {
            loadDropdowns().then(() => fetchRequestDataForEdit(id));
        } else {
            fetchRequestDataForEdit(id);
        }
    }

    function fetchRequestDataForEdit(id) {
        const formData = new FormData();
        formData.append('action', 'get_request');
        formData.append('request_id', id);

        fetch('my_requests.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                const r = response.data;
                
                // Pre-fill standard fields
                document.getElementById('req_type_select').value = r.RequestType;
                document.getElementById('priority_select').value = r.Priority;
                
                if (r.RequiredDate) document.getElementById('required_date_input').value = r.RequiredDate;
                if (r.EstimatedCost) document.getElementById('estimated_cost_input').value = r.EstimatedCost;
                
                document.getElementById('justification_input').value = r.Justification;

                // Handle parsed Specifications vs Links
                let specsStr = r.Specifications || '';
                let linkMatch = specsStr.match(/\[Reference Link\]:\s*(.*)/);
                if (linkMatch && linkMatch[1]) {
                    document.getElementById('product_link_input').value = linkMatch[1].trim();
                    specsStr = specsStr.replace(/\n\n\[Reference Link\]:\s*(.*)/, '').trim();
                } else {
                    document.getElementById('product_link_input').value = '';
                }
                document.getElementById('specifications_input').value = specsStr;

                // Pre-fill Custom Dropdowns safely
                document.getElementById('cat_id_hidden').value = r.CategoryID || '';
                document.getElementById('cat_search_input').value = r.CategoryName || '';
                
                document.getElementById('asset_id_hidden').value = r.AssetID || '';
                if(r.AssetID) {
                    let ast = loadedAssets.find(a => a.AssetID == r.AssetID);
                    if(ast) document.getElementById('asset_search_input').value = ast.AssetTag + ' - ' + ast.AssetName;
                } else {
                    document.getElementById('asset_search_input').value = '';
                }

                // Show photo if available for non-asset types
                let photoPath = r.RequestPhoto;
                if (photoPath) {
                    document.getElementById('photo_preview').src = photoPath;
                    document.getElementById('photo_preview').style.display = 'block';
                    document.getElementById('photo_icon').style.display = 'none';
                    document.getElementById('photo_text').style.display = 'none';
                }

                // Trigger dynamic field toggle (passing false means don't clear values we just set)
                toggleAssetFields(false);
                document.getElementById('form-loader').style.display = 'none';
                
            } else {
                closeModal('requestModal');
                Swal.fire('Error', response.message, 'error');
            }
        }).catch(err => {
            closeModal('requestModal');
            Swal.fire('Error', 'Failed to fetch request data.', 'error');
        });
    }
    
    function viewRequest(id) {
        document.getElementById('viewContent').style.display = 'none';
        document.getElementById('view-loader').style.display = 'flex';
        document.getElementById('viewModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_request');
        formData.append('request_id', id);

        fetch('my_requests.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let r = response.data;
                let statusClass = `status-${r.Status.toLowerCase()}`;
                
                let rTypeStr = (r.RequestType || '').trim();
                if(!rTypeStr) rTypeStr = 'Unspecified';

                let imageHtml = `<div class="asset-image-placeholder"><i class="fas fa-image"></i></div>`;
                let photoPath = r.RequestPhoto || r.AssetPhoto || r.ImagePath; 
                
                if (photoPath && photoPath.trim() !== '') {
                    imageHtml = `<img src="${escapeHtml(photoPath)}" onerror="this.onerror=null; this.parentNode.innerHTML='<div class=\\'asset-image-placeholder\\'><i class=\\'fas fa-image\\'></i></div>';">`;
                }

                let costHtml = r.EstimatedCost ? `<div class="view-row"><div class="view-label">Estimated Budget</div><div class="view-value" style="font-weight:600; color:var(--success);">₱${parseFloat(r.EstimatedCost).toLocaleString('en-US', {minimumFractionDigits:2})}</div></div>` : '';

                let html = `
                    <div class="form-section modal-body-top" style="padding: 1rem;">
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
                                <div class="view-row"><div class="view-label">Required By</div><div class="view-value">${r.RequiredDate ? new Date(r.RequiredDate).toLocaleDateString() : 'Not Specified'}</div></div>
                                <div class="view-row"><div class="view-label">Priority Level</div><div class="view-value">${escapeHtml(r.Priority)}</div></div>
                                
                                <div class="view-row"><div class="view-label">Target Category</div><div class="view-value">${escapeHtml(r.CategoryName) || '-'}</div></div>
                                <div class="view-row"><div class="view-label">Target Asset</div><div class="view-value" style="font-family: monospace; font-weight: 600; color: var(--brand-blue);">${r.AssetName ? escapeHtml(r.AssetTag + ' - ' + r.AssetName) : '-'}</div></div>
                                
                                ${costHtml}
                            </div>
                        </div>
                    </div>

                    <div class="form-section" style="margin-bottom: 0; padding: 1rem;">
                        <div class="form-section-title"><i class="fas fa-align-left" style="margin-right:4px;"></i> Details & Justification</div>
                        <div class="view-value" style="font-weight:600; margin-bottom: 1rem; font-size: 0.95rem;">${escapeHtml(r.Justification) || '-'}</div>
                        
                        <div class="view-label" style="margin-top:1rem;">Detailed Specifications / Notes / Links</div>
                        <div class="view-value" style="background:#f8fafc; padding:1rem; border-radius:0.75rem; border:1px solid var(--border-color); white-space: pre-wrap; font-size: 0.95rem; color: var(--text-secondary);">${escapeHtml(r.Specifications) || 'No detailed specifications provided.'}</div>
                    </div>
                `;
                
                if (r.Status !== 'Pending') {
                    html += `
                        <div class="form-section" style="margin-top:1rem; margin-bottom: 0; padding: 1rem;">
                            <div class="form-section-title" style="color:var(--brand-blue);"><i class="fas fa-user-shield" style="margin-right:4px;"></i> Official Admin Response</div>
                            <div class="view-grid" style="grid-template-columns: 1fr 1fr; gap: 1rem; margin-bottom: 1rem;">
                                <div class="view-row"><div class="view-label">Processed By</div><div class="view-value" style="font-weight: 600;">${escapeHtml(r.ApproverName) || '-'}</div></div>
                                <div class="view-row"><div class="view-label">Processed Date</div><div class="view-value">${r.ApprovalDate ? new Date(r.ApprovalDate).toLocaleString() : '-'}</div></div>
                            </div>
                            <div class="view-row">
                                <div class="view-label">Admin Comments / Resolution</div>
                                <div class="view-value" style="background:#f0f9ff; padding:1rem; border-radius:0.75rem; border:1px solid var(--brand-blue-light); white-space: pre-wrap; font-size: 0.95rem;">${escapeHtml(r.ApprovalComments) || 'No comments provided.'}</div>
                            </div>
                        </div>
                    `;
                }

                // --- NEW MAINTENANCE PROGRESS SECTION ---
                if (r.MaintenanceID) {
                    let maintStatusClass = `status-${r.MaintStatus.toLowerCase().replace(' ', '-')}`;
                    let maintCost = r.MaintCost && parseFloat(r.MaintCost) > 0 ? `₱${parseFloat(r.MaintCost).toLocaleString('en-US',{minimumFractionDigits:2})}` : 'Not specified';
                    
                    html += `
                        <div class="form-section" style="margin-top:1rem; margin-bottom: 0; padding: 1rem; background: #fdffec; border-color: #d9f99d;">
                            <div class="form-section-title" style="color: #047857; border-bottom: 1px dashed #a7f3d0;">
                                <i class="fas fa-tools" style="margin-right:4px;"></i> Maintenance & Repair Progress
                            </div>
                            
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                                <div style="font-weight:700; color:#047857;">Ticket #MNT-${r.MaintenanceID}</div>
                                <span class="badge ${maintStatusClass}">${escapeHtml(r.MaintStatus)}</span>
                            </div>
                            
                            <div class="view-grid" style="grid-template-columns: 1fr 1fr; gap: 1rem;">
                                <div class="view-row"><div class="view-label">Maintenance Type</div><div class="view-value">${escapeHtml(r.MaintenanceType)}</div></div>
                                <div class="view-row"><div class="view-label">Service Date</div><div class="view-value">${r.MaintenanceDate ? new Date(r.MaintenanceDate).toLocaleDateString() : '-'}</div></div>
                                <div class="view-row"><div class="view-label">Technician</div><div class="view-value">${escapeHtml(r.PerformedBy) || 'Internal Tech'}</div></div>
                                <div class="view-row"><div class="view-label">Service Cost</div><div class="view-value" style="font-weight:600;">${maintCost}</div></div>
                            </div>
                            
                            <div class="view-row" style="margin-top:1rem;">
                                <div class="view-label">Resolution / Service Notes</div>
                                <div class="view-value" style="background:#ffffff; padding:1rem; border-radius:0.75rem; border:1px solid #d9f99d; white-space: pre-wrap; font-size: 0.95rem;">${escapeHtml(r.MaintNotes) || 'No resolution notes yet.'}</div>
                            </div>
                        </div>
                    `;
                }

                document.getElementById('viewContent').innerHTML = html;
                document.getElementById('view-loader').style.display = 'none';
                document.getElementById('viewContent').style.display = 'block';
            } else {
                closeModal('viewModal');
                Swal.fire('Error!', response.message, 'error');
            }
        });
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

                fetch('my_requests.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(response => {
                    if (response.success) { Swal.fire({title: 'Cancelled!', text: response.message, icon: 'success', confirmButtonColor: '#0ea5e9'}); loadRequests(); } 
                    else { Swal.fire('Error!', response.message, 'error'); }
                });
            }
        });
    }
    
    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    
    // Form Submit handling (Both Add and Edit dynamically)
    document.getElementById('requestForm').addEventListener('submit', function(e) {
        e.preventDefault();
        
        // Extra validation for custom dropdowns
        const type = document.getElementById('req_type_select').value;
        if ((type === 'New Asset' || type === 'Hardware Replacement' || type === 'Software / License') && !document.getElementById('cat_id_hidden').value) {
            Swal.fire('Required Field Missing', 'Please select a Target Category from the dropdown list.', 'error');
            return;
        }
        if ((type === 'Repair / Check-up' || type === 'Routine Maintenance' || type === 'Transfer / Borrow') && !document.getElementById('asset_id_hidden').value) {
            Swal.fire('Required Field Missing', 'Please select your Target Asset from the dropdown list.', 'error');
            return;
        }

        const btn = document.getElementById('submit-btn');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
        btn.disabled = true;

        fetch('my_requests.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Success!', text: response.message, icon: 'success', confirmButtonColor: '#0ea5e9'});
                closeModal('requestModal'); loadRequests();
            } else { Swal.fire('Error!', response.message, 'error'); }
        })
        .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
    });

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
    
    window.onclick = function(event) { if (event.target.classList.contains('modal')) event.target.style.display = 'none'; }
    document.addEventListener('DOMContentLoaded', () => {
        loadRequests();
        loadDropdowns(); 
    });
</script>
</body>
</html>