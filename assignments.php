<?php
// assignments.php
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

$action = $_GET['action'] ?? $_POST['action'] ?? '';

// Handle CSV Export
if ($action === 'export') {
    $search = $_GET['search'] ?? '';
    $category = $_GET['category'] ?? '';
    $location_type = $_GET['location_type'] ?? ''; 
    $location = $_GET['location'] ?? ''; 

    $where = ["1=1"]; 
    $params = [];
    $types = "";
    
    if (!empty($search)) {
        $where[] = "(a.AssetName LIKE ? OR a.AssetTag LIKE ? OR u1.FullName LIKE ? OR u1.Username LIKE ? OR aa.Purpose LIKE ? OR ul.LocationName LIKE ?)";
        $searchTerm = "%$search%";
        $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        $types .= "ssssss";
    }
    if (!empty($category)) {
        $where[] = "a.CategoryID IN (SELECT CategoryID FROM AssetCategories WHERE CategoryID = ? OR ParentCategoryID = ?)";
        $params[] = $category;
        $params[] = $category;
        $types .= "ii";
    }
    
    // UPDATED: Filter by Asset Location OR Assigned User's Location
    if (!empty($location)) {
        $where[] = "(a.LocationID = ? OR u1.LocationID = ?)";
        $params[] = $location;
        $params[] = $location;
        $types .= "ii";
    } elseif (!empty($location_type)) {
        $where[] = "(a.LocationID IN (SELECT LocationID FROM AssetLocations WHERE LocationType = ?) OR u1.LocationID IN (SELECT LocationID FROM AssetLocations WHERE LocationType = ?))";
        $params[] = $location_type;
        $params[] = $location_type;
        $types .= "ss";
    }
    
    $whereClause = implode(" AND ", $where);

    $sql = "
        SELECT aa.AssignmentID, aa.RequestID, a.AssetTag, a.AssetName, c.CategoryName, l.LocationName as AssetLocation,
               COALESCE(u1.FullName, u1.Username) as AssignedToName, ul.LocationName as AssignedToLocation,
               COALESCE(u2.FullName, u2.Username) as AssignedByName,
               aa.AssignedDate, aa.ExpectedReturnDate, aa.ActualReturnDate,
               CASE 
                   WHEN aa.Status = 'Active' AND aa.ExpectedReturnDate IS NOT NULL AND aa.ExpectedReturnDate < CURDATE() THEN 'Overdue'
                   ELSE aa.Status 
               END as CurrentStatus,
               aa.ReturnCondition, aa.Purpose, aa.Notes, aa.AcknowledgmentStatus
        FROM AssetAssignments aa
        JOIN Assets a ON aa.AssetID = a.AssetID
        LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID
        LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
        JOIN Users u1 ON aa.AssignedTo = u1.UserID
        LEFT JOIN AssetLocations ul ON u1.LocationID = ul.LocationID
        JOIN Users u2 ON aa.AssignedBy = u2.UserID
        WHERE $whereClause
        ORDER BY aa.AssignedDate DESC
    ";
    
    $stmt = $conn->prepare($sql);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    
    recordAuditLog($conn, null, 'VIEW', $user_id, "Exported Assignment History to CSV.");

    while (ob_get_level()) ob_end_clean();
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Assignment_History_Report_' . date('Y-m-d') . '.csv');
    header('Pragma: no-cache');
    header('Expires: 0');
    
    $output = fopen('php://output', 'w');
    fputcsv($output, ['Assignment ID', 'Linked Request ID', 'Asset Tag', 'Asset Name', 'Category', 'Asset Location', 'Assigned To', 'User Department', 'Assigned By (Admin)', 'Checkout Date', 'Expected Return', 'Actual Return', 'Status', 'Acknowledgment', 'Return Condition', 'Purpose', 'Notes']);
    
    while ($row = $result->fetch_assoc()) {
        fputcsv($output, [
            '#ASG-' . $row['AssignmentID'],
            $row['RequestID'] ? '#REQ-' . $row['RequestID'] : 'N/A',
            $row['AssetTag'],
            $row['AssetName'],
            $row['CategoryName'],
            $row['AssetLocation'],
            $row['AssignedToName'],
            $row['AssignedToLocation'] ? $row['AssignedToLocation'] : 'Unassigned',
            $row['AssignedByName'],
            $row['AssignedDate'],
            $row['ExpectedReturnDate'] ? $row['ExpectedReturnDate'] : 'Indefinite',
            $row['ActualReturnDate'] ? $row['ActualReturnDate'] : 'Not Returned',
            $row['CurrentStatus'],
            $row['AcknowledgmentStatus'],
            $row['ReturnCondition'] ? $row['ReturnCondition'] : 'N/A',
            $row['Purpose'],
            $row['Notes']
        ]);
    }
    fclose($output);
    exit();
}

// Handle AJAX requests for Server-Side Pagination
if (isset($_GET['ajax']) && $_GET['ajax'] == 'get_assignments') {
    $page = max(1, intval($_GET['page'] ?? 1));
    $limit = max(1, intval($_GET['limit'] ?? 10));
    $offset = ($page - 1) * $limit;

    $search = $_GET['search'] ?? '';
    $category = $_GET['category'] ?? '';
    $location_type = $_GET['location_type'] ?? '';
    $location = $_GET['location'] ?? '';

    $where = ["1=1"];
    $params = [];
    $types = "";

    if (!empty($search)) {
        $where[] = "(a.AssetName LIKE ? OR a.AssetTag LIKE ? OR u1.FullName LIKE ? OR u1.Username LIKE ? OR aa.Purpose LIKE ? OR ul.LocationName LIKE ?)";
        $searchTerm = "%$search%";
        $params = array_merge($params, [$searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm]);
        $types .= "ssssss";
    }
    
    if (!empty($category)) {
        $where[] = "a.CategoryID IN (SELECT CategoryID FROM AssetCategories WHERE CategoryID = ? OR ParentCategoryID = ?)";
        $params[] = $category;
        $params[] = $category;
        $types .= "ii";
    }
    
    // UPDATED: Filter by Asset Location OR Assigned User's Location
    if (!empty($location)) {
        $where[] = "(a.LocationID = ? OR u1.LocationID = ?)";
        $params[] = $location;
        $params[] = $location;
        $types .= "ii";
    } elseif (!empty($location_type)) {
        $where[] = "(a.LocationID IN (SELECT LocationID FROM AssetLocations WHERE LocationType = ?) OR u1.LocationID IN (SELECT LocationID FROM AssetLocations WHERE LocationType = ?))";
        $params[] = $location_type;
        $params[] = $location_type;
        $types .= "ss";
    }

    $whereClause = implode(" AND ", $where);

    $countSql = "SELECT COUNT(*) as total 
                 FROM AssetAssignments aa
                 JOIN Assets a ON aa.AssetID = a.AssetID
                 LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID
                 LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
                 JOIN Users u1 ON aa.AssignedTo = u1.UserID
                 LEFT JOIN AssetLocations ul ON u1.LocationID = ul.LocationID
                 JOIN Users u2 ON aa.AssignedBy = u2.UserID
                 WHERE $whereClause";

    $countStmt = $conn->prepare($countSql);
    if (!empty($params)) {
        $countStmt->bind_param($types, ...$params);
    }
    $countStmt->execute();
    $totalResult = $countStmt->get_result()->fetch_assoc();
    $totalRecords = $totalResult['total'];
    $totalPages = ceil($totalRecords / $limit);

    $sql = "
        SELECT aa.*, 
               a.AssetTag, a.AssetName, a.AssetPhoto, a.ImagePath, a.CategoryID, a.LocationID,
               c.CategoryName, l.LocationName as AssetLocation, l.LocationType,
               COALESCE(u1.FullName, u1.Username) as AssignedToName, u1.Position as AssignedToPosition,
               ul.LocationName as AssignedToLocation,
               COALESCE(u2.FullName, u2.Username) as AssignedByName,
               CASE 
                   WHEN aa.Status = 'Active' AND aa.ExpectedReturnDate IS NOT NULL AND aa.ExpectedReturnDate < CURDATE() THEN 'Overdue'
                   ELSE aa.Status 
               END as DynamicStatus,
               aa.AcknowledgmentStatus, aa.AcknowledgmentDate, aa.RejectionReason
        FROM AssetAssignments aa
        JOIN Assets a ON aa.AssetID = a.AssetID
        LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID
        LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
        JOIN Users u1 ON aa.AssignedTo = u1.UserID
        LEFT JOIN AssetLocations ul ON u1.LocationID = ul.LocationID
        JOIN Users u2 ON aa.AssignedBy = u2.UserID
        WHERE $whereClause
        ORDER BY aa.AssignedDate DESC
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
    
    $assignments = [];
    while ($row = $result->fetch_assoc()) {
        $assignments[] = $row;
    }
    
    header('Content-Type: application/json');
    echo json_encode([
        'success' => true,
        'data' => $assignments,
        'pagination' => [
            'current_page' => $page,
            'total_pages' => $totalPages,
            'total_records' => $totalRecords,
            'limit' => $limit
        ]
    ]);
    exit();
}

// Log View Action via AJAX
if (isset($_POST['action']) && $_POST['action'] == 'log_view') {
    $asset_id = intval($_POST['asset_id']);
    $assignment_id = intval($_POST['assignment_id']);
    recordAuditLog($conn, $asset_id, 'VIEW', $user_id, "Admin viewed details for Assignment Record #ASG-{$assignment_id}.");
    echo json_encode(['success' => true]);
    exit();
}

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if ($action == 'add') {
        $asset_id = intval($_POST['asset_id']);
        $assigned_to = intval($_POST['assigned_to']);
        $linked_request_id = !empty($_POST['request_id']) ? intval($_POST['request_id']) : NULL;
        $assigned_date = $_POST['assigned_date'] ?? date('Y-m-d H:i:s');
        $expected_return = !empty($_POST['expected_return']) ? $_POST['expected_return'] : null;
        $purpose = trim($_POST['purpose'] ?? '');
        $notes = trim($_POST['notes'] ?? '');
        
        $check = $conn->prepare("SELECT Status FROM Assets WHERE AssetID = ?");
        $check->bind_param("i", $asset_id);
        $check->execute();
        $asset_status = $check->get_result()->fetch_assoc()['Status'] ?? '';
        
        if ($asset_status !== 'Available') {
            echo json_encode(['success' => false, 'message' => 'This asset is currently not available for assignment.']);
            exit();
        }
        
        $conn->begin_transaction();
        try {
            $stmt = $conn->prepare("INSERT INTO AssetAssignments (AssetID, AssignedTo, AssignedBy, RequestID, AssignedDate, ExpectedReturnDate, Purpose, Notes, Status, AcknowledgmentStatus) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Active', 'Pending')");
            $stmt->bind_param("iiiissss", $asset_id, $assigned_to, $user_id, $linked_request_id, $assigned_date, $expected_return, $purpose, $notes);
            $stmt->execute();
            $assignment_id = $conn->insert_id;
            
            $update_asset = $conn->prepare("UPDATE Assets SET Status = 'Assigned', AssignedTo = ?, AssignedDate = ? WHERE AssetID = ?");
            $assigned_date_only = date('Y-m-d', strtotime($assigned_date)); 
            $update_asset->bind_param("isi", $assigned_to, $assigned_date_only, $asset_id);
            $update_asset->execute();

            if ($linked_request_id) {
                $req_stmt = $conn->prepare("UPDATE AssetRequests SET Status = 'Fulfilled', FulfilledBy = ?, FulfilledDate = NOW() WHERE RequestID = ?");
                $req_stmt->bind_param("ii", $user_id, $linked_request_id);
                $req_stmt->execute();
            }

            // Audit Log
            $linked_note = $linked_request_id ? " (Linked to Request #REQ-$linked_request_id)" : "";
            recordAuditLog($conn, $asset_id, 'ASSIGN', $user_id, "Checked out asset to User ID: $assigned_to via Assignment #ASG-{$assignment_id}{$linked_note}. Purpose: $purpose.");
            
            $conn->commit();
            echo json_encode(['success' => true, 'message' => 'Asset assigned successfully! Acknowledgment is pending from the user.']);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }
    
    if ($action == 'transfer') {
        $assignment_id = intval($_POST['assignment_id']);
        $new_user_id = intval($_POST['transfer_to']);
        $transfer_date = $_POST['transfer_date'] ?? date('Y-m-d H:i:s');
        $transfer_notes = trim($_POST['transfer_notes'] ?? '');

        $stmt = $conn->prepare("SELECT AssetID, AssignedTo, Notes FROM AssetAssignments WHERE AssignmentID = ? AND Status = 'Active'");
        $stmt->bind_param("i", $assignment_id);
        $stmt->execute();
        $curr = $stmt->get_result()->fetch_assoc();

        if (!$curr) {
            echo json_encode(['success' => false, 'message' => 'Active assignment not found.']);
            exit();
        }

        if ($curr['AssignedTo'] == $new_user_id) {
            echo json_encode(['success' => false, 'message' => 'Asset is already assigned to this user.']);
            exit();
        }

        $asset_id = $curr['AssetID'];

        $conn->begin_transaction();
        try {
            $old_notes = $curr['Notes'];
            if (!empty($transfer_notes)) {
                $old_notes .= "\n[Transferred on " . date('Y-m-d') . "] " . $transfer_notes;
            } else {
                $old_notes .= "\n[Transferred on " . date('Y-m-d') . "]";
            }
            
            $close_stmt = $conn->prepare("UPDATE AssetAssignments SET Status = 'Returned', ActualReturnDate = ?, ReturnCondition = 'Transferred', Notes = ? WHERE AssignmentID = ?");
            $close_stmt->bind_param("ssi", $transfer_date, $old_notes, $assignment_id);
            $close_stmt->execute();

            $purpose = "Asset Transferred";
            $new_stmt = $conn->prepare("INSERT INTO AssetAssignments (AssetID, AssignedTo, AssignedBy, AssignedDate, Purpose, Notes, Status, AcknowledgmentStatus) VALUES (?, ?, ?, ?, ?, ?, 'Active', 'Pending')");
            $new_stmt->bind_param("iiisss", $asset_id, $new_user_id, $user_id, $transfer_date, $purpose, $transfer_notes);
            $new_stmt->execute();
            $new_assign_id = $conn->insert_id;

            $date_only = date('Y-m-d', strtotime($transfer_date));
            $update_asset = $conn->prepare("UPDATE Assets SET AssignedTo = ?, AssignedDate = ? WHERE AssetID = ?");
            $update_asset->bind_param("isi", $new_user_id, $date_only, $asset_id);
            $update_asset->execute();

            recordAuditLog($conn, $asset_id, 'TRANSFER', $user_id, "Transferred asset from User ID: {$curr['AssignedTo']} to User ID: {$new_user_id} via Assignment #ASG-{$new_assign_id}.");

            $conn->commit();
            echo json_encode(['success' => true, 'message' => 'Asset transferred successfully! Pending acknowledgment.']);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }

    if ($action == 'return') {
        $assignment_id = intval($_POST['assignment_id']);
        $return_condition = trim($_POST['return_condition']);
        $return_notes = trim($_POST['return_notes'] ?? '');
        $actual_return_date = date('Y-m-d H:i:s');
        
        $stmt = $conn->prepare("SELECT AssetID, Notes FROM AssetAssignments WHERE AssignmentID = ? AND Status != 'Returned'");
        $stmt->bind_param("i", $assignment_id);
        $stmt->execute();
        $assignment = $stmt->get_result()->fetch_assoc();
        
        if (!$assignment) {
            echo json_encode(['success' => false, 'message' => 'Assignment not found or already returned.']);
            exit();
        }
        
        $asset_id = $assignment['AssetID'];
        $new_notes = $assignment['Notes'];
        if (!empty($return_notes)) {
            $new_notes .= "\n[Returned: " . date('Y-m-d') . "] " . $return_notes;
        }

        $conn->begin_transaction();
        try {
            $update_assign = $conn->prepare("UPDATE AssetAssignments SET Status = 'Returned', ActualReturnDate = ?, ReturnCondition = ?, Notes = ? WHERE AssignmentID = ?");
            $update_assign->bind_param("sssi", $actual_return_date, $return_condition, $new_notes, $assignment_id);
            $update_assign->execute();
            
            $update_asset = $conn->prepare("UPDATE Assets SET Status = 'Available', `Condition` = ?, AssignedTo = NULL, AssignedDate = NULL WHERE AssetID = ?");
            $update_asset->bind_param("si", $return_condition, $asset_id);
            $update_asset->execute();
            
            recordAuditLog($conn, $asset_id, 'RETURN', $user_id, "Checked in asset from Assignment #ASG-{$assignment_id}. Logged Condition: {$return_condition}.");

            $conn->commit();
            echo json_encode(['success' => true, 'message' => 'Asset returned successfully!']);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }
    
    if ($action == 'delete') {
        $assignment_id = intval($_POST['assignment_id']);
        
        $stmt = $conn->prepare("SELECT AssetID, Status FROM AssetAssignments WHERE AssignmentID = ?");
        $stmt->bind_param("i", $assignment_id);
        $stmt->execute();
        $assign_data = $stmt->get_result()->fetch_assoc();
        
        $conn->begin_transaction();
        try {
            if ($assign_data && $assign_data['Status'] !== 'Returned') {
                $revert_asset = $conn->prepare("UPDATE Assets SET Status = 'Available', AssignedTo = NULL, AssignedDate = NULL WHERE AssetID = ?");
                $revert_asset->bind_param("i", $assign_data['AssetID']);
                $revert_asset->execute();
            }
            
            $del_stmt = $conn->prepare("DELETE FROM AssetAssignments WHERE AssignmentID = ?");
            $del_stmt->bind_param("i", $assignment_id);
            $del_stmt->execute();
            
            recordAuditLog($conn, $assign_data['AssetID'], 'DELETE', $user_id, "Deleted Assignment Record #ASG-{$assignment_id}. Asset status reverted to Available if it was active.");

            $conn->commit();
            echo json_encode(['success' => true, 'message' => 'Assignment deleted successfully.']);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }
}

// Get Category Hierarchy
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

// Pre-fetch Data for UI Elements
$available_assets = $conn->query("SELECT AssetID, AssetTag, AssetName FROM Assets WHERE Status = 'Available' AND IsActive = 1 ORDER BY AssetName");
$users = $conn->query("SELECT UserID, FullName, Username, Position, Role FROM Users WHERE IsActive = 1 ORDER BY FullName, Username");
$parentCategories = getParentCategories($conn);

// Fetch dependent Location Types and Names
$locTypesQuery = $conn->query("SELECT DISTINCT LocationType FROM AssetLocations WHERE LocationType IS NOT NULL AND LocationType != '' ORDER BY LocationType");
$locationTypesHtml = "<option value=''>All Location Types</option>";
while($row = $locTypesQuery->fetch_assoc()) {
    $type = htmlspecialchars($row['LocationType']);
    $locationTypesHtml .= "<option value='{$type}'>{$type}</option>";
}

$locQuery = $conn->query("SELECT LocationID, LocationName, LocationType FROM AssetLocations WHERE IsActive = 1 ORDER BY LocationName");
$locationNamesHtml = "<option value=''>All Locations</option>";
while($row = $locQuery->fetch_assoc()) {
    $locId = $row['LocationID'];
    $locName = htmlspecialchars($row['LocationName']);
    $locType = htmlspecialchars($row['LocationType']);
    $locationNamesHtml .= "<option value='{$locId}' data-type='{$locType}'>{$locName}</option>";
}

// Generate Dropdown UI Options
$assetOptionsHtml = "";
while($ast = $available_assets->fetch_assoc()) {
    $name = htmlspecialchars($ast['AssetTag'] . ' - ' . $ast['AssetName']);
    $assetOptionsHtml .= "<div class='custom-option' data-value='{$ast['AssetID']}'>{$name}</div>";
}

$userOptionsHtml = "";
while($u = $users->fetch_assoc()) {
    $displayName = !empty($u['FullName']) ? htmlspecialchars($u['FullName']) : htmlspecialchars($u['Username']);
    $position = !empty($u['Position']) ? " - " . htmlspecialchars($u['Position']) : "";
    $userOptionsHtml .= "<div class='custom-option' data-value='{$u['UserID']}'>{$displayName}{$position}</div>";
}

$catFilterOptions = "<option value=''>All Categories</option>";
foreach($parentCategories as $parent) {
    $catFilterOptions .= "<option value='{$parent['CategoryID']}' class='parent-category'>{$parent['CategoryName']}</option>";
    $children = getChildCategories($conn, $parent['CategoryID']);
    foreach($children as $child) {
        // UPDATED: Removed display:none logic to render options safely across all browsers
        $catFilterOptions .= "<option value='{$child['CategoryID']}' class='child-category child-of-{$parent['CategoryID']}'>&nbsp;&nbsp;&nbsp;↳ {$child['CategoryName']}</option>";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Asset Assignments - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7;
            --brand-blue-light: #e0f2fe; --success: #10b981; --warning: #f59e0b; --danger: #ef4444;
            --purple: #8b5cf6; --purple-light: #f3e8ff;
            --modal-overlay: rgba(15, 23, 42, 0.5);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; transition: all 0.3s ease; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.25rem 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; gap: 1rem; align-items: flex-end; justify-content: space-between; flex-wrap: wrap; }
        
        .search-filters-group { display: flex; gap: 1rem; flex: 1; flex-wrap: wrap; align-items: flex-end; }
        
        .search-box { flex: 2; min-width: 200px; position: relative; display: flex; flex-direction: column; }
        .search-box .input-wrapper { position: relative; width: 100%; }
        .search-box .input-wrapper i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); }
        .search-box input { width: 100%; padding: 0.65rem 1rem 0.65rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); outline: none; transition: 0.2s;}
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .filter-box { flex: 1; min-width: 140px; display: flex; flex-direction: column; }
        .filter-box label { font-size: 0.7rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-secondary); margin-bottom: 0.35rem; }
        .filter-box select { 
            padding: 0.65rem 2rem 0.65rem 1rem; 
            border: 1px solid var(--border-color); 
            border-radius: 0.5rem; 
            font-family: 'Inter', sans-serif; 
            font-size: 0.95rem; 
            color: var(--text-primary); 
            cursor: pointer; 
            outline: none; 
            appearance: none; 
            background: #fff url("data:image/svg+xml;charset=UTF-8,%3csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3e%3cpolyline points='6 9 12 15 18 9'%3e%3c/polyline%3e%3c/svg%3e") no-repeat right 0.75rem center / 1em; 
            width: 100%;
        }
        .filter-box select:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .filter-box select:disabled { background-color: #f1f5f9; cursor: not-allowed; }

        .action-buttons { display: flex; gap: 0.75rem; flex-wrap: wrap; margin-left: auto; }
        .btn-action { border: none; padding: 0.65rem 1.25rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; white-space: nowrap; font-size: 0.95rem; }
        .btn-add { background: var(--brand-blue); color: white; }
        .btn-add:hover { background: var(--brand-blue-hover); box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }
        .btn-export { background: #10b981; color: white; }
        .btn-export:hover { background: #059669; box-shadow: 0 4px 6px -1px rgba(16, 185, 129, 0.2); }
        .btn-print { background: #64748b; color: white; }
        .btn-print:hover { background: #475569; box-shadow: 0 4px 6px -1px rgba(100, 116, 139, 0.2); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.05em; }
        tr.assignment-row { transition: background-color 0.2s; }
        tr.assignment-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.3rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 600; display: inline-block; background: #f8fafc; border: 1px solid var(--border-color); }
        .badge-active { color: #0284c7; border-color: #bae6fd; background: #f0f9ff; }
        .badge-returned { color: #059669; border-color: #a7f3d0; background: #ecfdf5; }
        .badge-overdue { color: #dc2626; border-color: #fca5a5; background: #fef2f2; }

        .btn-icon { background: #f1f5f9; border: none; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-size: 0.9rem; width: 36px; height: 36px; border-radius: 0.5rem; display: inline-flex; align-items: center; justify-content: center; margin-right:4px;}
        .btn-icon:hover { background: #e2e8f0; color: var(--brand-blue); }
        .btn-icon.return-btn { color: #16a34a; background: #dcfce7; }
        .btn-icon.return-btn:hover { background: #16a34a; color: white; box-shadow: 0 2px 4px rgba(22, 163, 74, 0.2); }
        .btn-icon.transfer-btn { color: var(--purple); background: var(--purple-light); }
        .btn-icon.transfer-btn:hover { background: var(--purple); color: white; box-shadow: 0 2px 4px rgba(139, 92, 246, 0.2); }
        .btn-icon.delete-btn { color: var(--danger); background: #fee2e2; }
        .btn-icon.delete-btn:hover { background: var(--danger); color: white; box-shadow: 0 2px 4px rgba(220, 38, 38, 0.2); }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .pagination { display: flex; justify-content: center; gap: 0.5rem; margin-top: 2rem; }
        .pagination button { padding: 0.5rem 1rem; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 0.5rem; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-weight: 500; }
        .pagination button:hover:not(:disabled) { background: #f8fafc; color: var(--brand-blue); }
        .pagination button.active { background: var(--brand-blue-light); color: var(--brand-blue); border-color: var(--brand-blue-light); }

        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: var(--modal-overlay); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 1rem; }
        .modal-content { background: var(--card-bg); border-radius: 1rem; width: 100%; max-width: 800px; max-height: 90vh; display: flex; flex-direction: column; position: relative; border: 1px solid var(--border-color); box-shadow: 0 20px 40px -10px rgba(0, 0, 0, 0.15); animation: modalPopIn 0.2s ease-out; overflow: hidden; }
        @keyframes modalPopIn { 0% { transform: scale(0.95); opacity: 0; } 100% { transform: scale(1); opacity: 1; } }
        
        .modal-header { padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: var(--card-bg); flex-shrink: 0; }
        .modal-header h2 { font-size: 1.25rem; font-weight: 600; color: var(--text-primary); margin:0; }
        .close-modal { background: #f1f5f9; border: none; color: var(--text-secondary); font-size: 1.2rem; width: 32px; height: 32px; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s;}
        .close-modal:hover { background: #fee2e2; color: var(--danger); }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; background: #f8fafc; }
        .modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; overflow-x: visible; }

        .form-section { background: #ffffff; padding: 1.5rem; border-radius: 1rem; border: 1px solid #e2e8f0; margin-bottom: 1rem; box-shadow: 0 1px 3px rgba(0,0,0,0.02);}
        .form-section-title { font-size: 0.95rem; font-weight: 700; color: var(--brand-blue); margin-bottom: 1.25rem; display: flex; align-items: center; gap: 8px; border-bottom: 1px dashed var(--border-color); padding-bottom: 0.75rem;}

        .form-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.25rem; margin-bottom: 1.25rem; }
        .form-group { display: flex; flex-direction: column; margin-bottom: 1.25rem; }
        .form-group:last-child { margin-bottom: 0; }
        .form-row .form-group { margin-bottom: 0; }
        .form-group label { font-size: 0.85rem; font-weight: 600; margin-bottom: 0.4rem; color: var(--text-primary); }
        .form-group input, .form-group textarea, .form-group select { padding: 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.95rem; outline: none; transition: 0.2s; background: #f8fafc; color: var(--text-primary); font-family: 'Inter', sans-serif;}
        .form-group input:focus, .form-group textarea:focus, .form-group select:focus { border-color: var(--brand-blue); background: #ffffff; box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .form-group textarea { resize: vertical; min-height: 80px; }

        .custom-dropdown { position: relative; }
        .dropdown-search { 
            width: 100%; padding: 0.75rem 1rem; border: 1px solid var(--border-color); 
            border-radius: 0.5rem; outline: none; transition: 0.2s; 
            background: #f8fafc url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E") no-repeat right 0.75rem center / 1em; 
            cursor: text; 
        }
        .dropdown-search:focus { border-color: var(--brand-blue); background: #ffffff; box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .dropdown-list { 
            display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; 
            max-height: 250px; overflow-y: auto; background: var(--card-bg); 
            border: 1px solid var(--brand-blue); border-radius: 0.5rem; 
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1); z-index: 100; 
        }
        .dropdown-list.show { display: block; }
        .custom-option { padding: 0.8rem 1rem; cursor: pointer; border-bottom: 1px solid var(--border-color); font-size: 0.95rem; font-weight: 500; color: var(--text-primary); }
        .custom-option:last-child { border-bottom: none; }
        .custom-option:hover { background: var(--brand-blue-light); color: var(--brand-blue); }
        .custom-option.hidden { display: none; }
        .no-results-option { padding: 0.8rem 1rem; font-size: 0.95rem; color: var(--text-secondary); font-style: italic; text-align: center; }

        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 0.75rem; background: var(--card-bg); flex-shrink: 0; }
        .btn-submit, .btn-cancel { border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; font-size: 0.95rem; transition: 0.2s;}
        .btn-submit { background: var(--brand-blue); color: white; }
        .btn-submit.btn-success { background: #10b981; }
        .btn-submit.btn-transfer { background: var(--purple); }
        .btn-submit:hover:not(:disabled) { box-shadow: 0 4px 6px -1px rgba(0,0,0, 0.15); opacity: 0.95; }
        .btn-cancel { background: #f1f5f9; color: var(--text-secondary); }
        .btn-cancel:hover { background: #e2e8f0; color: var(--text-primary); }

        .modal-body-top { display: flex; gap: 1.5rem; align-items: stretch; margin-bottom: 1rem; }
        .asset-photo-sidebar { width: 180px; flex-shrink: 0; display: flex; flex-direction: column; }
        .asset-photo-preview { width: 100%; flex: 1; min-height: 200px; border-radius: 0.75rem; border: 1px solid var(--border-color); background: #f1f5f9; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; position: relative; }
        .asset-photo-preview img { width: 100%; height: 100%; object-fit: cover; display: block; position: absolute; top:0; left:0;}
        .asset-photo-preview i { font-size: 2.5rem; color: #cbd5e1; }
        .asset-fields-main { flex: 1; display: flex; flex-direction: column; }

        .view-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; margin-bottom: 0.25rem; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.75rem; text-transform: uppercase; margin-bottom: 0.35rem; letter-spacing: 0.05em; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; word-break: break-word; }
        
        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; align-items: center; justify-content: center; }

        [data-tooltip] { position: relative; cursor: pointer; }
        [data-tooltip]::before {
            content: attr(data-tooltip); position: absolute; bottom: 130%; left: 50%;
            transform: translateX(-50%) translateY(5px); background-color: #1e293b; color: #fff;
            padding: 0.4rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 500;
            white-space: nowrap; opacity: 0; visibility: hidden; transition: 0.2s ease-out;
            z-index: 10; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.1); pointer-events: none;
        }
        [data-tooltip]::after {
            content: ''; position: absolute; bottom: 110%; left: 50%; transform: translateX(-50%);
            border-width: 5px; border-style: solid; border-color: #1e293b transparent transparent transparent;
            opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none;
        }
        [data-tooltip]:hover::before { opacity: 1; visibility: visible; transform: translateX(-50%) translateY(0); }
        [data-tooltip]:hover::after { opacity: 1; visibility: visible; }

        @media (max-width: 768px) { 
            .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } 
            .view-grid { grid-template-columns: 1fr; }
            .modal-body-top { flex-direction: column; }
            .asset-photo-sidebar { width: 100%; }
            .asset-photo-preview { min-height: 180px; }
            .search-box { flex: 100%; }
        }

        @media print {
            @page { margin: 1cm; size: landscape; }
            body { background: white; color: black; font-size: 10pt; }
            .sidebar, .controls-card, .filter-box, .btn-icon, .modal, .pagination, .action-column { display: none !important; }
            .main-content { margin: 0 !important; width: 100% !important; padding: 0 !important; }
            .header { border-bottom: 2px solid #000; padding-bottom: 0.5rem; margin-bottom: 1rem; }
            .page-title p { display: none; }
            .table-card { box-shadow: none !important; border: none !important; overflow: visible !important; }
            table { border: 1px solid #000; width: 100%; page-break-inside: auto; }
            tr { page-break-inside: avoid; page-break-after: auto; }
            th, td { border: 1px solid #ddd !important; white-space: normal !important; padding: 0.5rem !important; }
            th { background-color: #f1f5f9 !important; color: #000 !important; font-weight: bold; }
            .badge { border: 1px solid #000; color: #000 !important; background: transparent !important; }
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            td.action-icons, th.action-column { display: none !important; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-people-carry" style="color: var(--brand-blue); margin-right: 8px;"></i> Asset Assignments</h1>
                <p>Check out assets, perform transfers, and track return conditions.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-filters-group">
                <div class="filter-box search-box">
                    <label>Search Keyword</label>
                    <div class="input-wrapper">
                        <i class="fas fa-search"></i>
                        <input type="text" id="live-search" placeholder="Asset tag, name, user..." autocomplete="off">
                    </div>
                </div>
                
                <div class="filter-box">
                    <label>Category Filter</label>
                    <select id="category-filter">
                        <?= $catFilterOptions ?>
                    </select>
                </div>

                <div class="filter-box">
                    <label>Location Type</label>
                    <select id="location-type-filter">
                        <?= $locationTypesHtml ?>
                    </select>
                </div>

                <div class="filter-box">
                    <label>Location Name</label>
                    <select id="location-filter">
                        <?= $locationNamesHtml ?>
                    </select>
                </div>
            </div>

            <div class="action-buttons">
                <button class="btn-action btn-print" onclick="window.print()">
                    <i class="fas fa-print"></i> Print 
                </button>
                <button class="btn-action btn-export" onclick="exportReport()">
                    <i class="fas fa-file-csv"></i> Export 
                </button>
                <button class="btn-action btn-add" onclick="openAssignModal()">
                    <i class="fas fa-plus"></i> Assign Asset
                </button>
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

<div id="assignModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas fa-hand-holding-box" style="color: var(--brand-blue); margin-right: 8px;"></i> Assign Asset</h2>
            <button type="button" onclick="closeModal('assignModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        <form id="assignForm" class="modal-form-wrapper">
            <input type="hidden" name="action" value="add">
            <input type="hidden" name="request_id" id="linked_request_id">
            
            <div class="modal-body">
                
                <div id="linked_req_display"></div>

                <div class="form-section">
                    <div class="form-section-title">Asset & User Details</div>
                    <div class="form-grid">
                        <div class="form-group custom-dropdown" id="dropdown-asset">
                            <label>Select Asset <span style="color:var(--danger)">*</span></label>
                            <input type="hidden" name="asset_id" id="asset_id_hidden">
                            <input type="text" class="dropdown-search" id="asset_search_input" placeholder="Type to search assets..." autocomplete="off">
                            <div class="dropdown-list">
                                <?= $assetOptionsHtml ?>
                            </div>
                        </div>
                        
                        <div class="form-group custom-dropdown" id="dropdown-user">
                            <label>Assign To User <span style="color:var(--danger)">*</span></label>
                            <input type="hidden" name="assigned_to" id="assigned_to_hidden">
                            <input type="text" class="dropdown-search" id="user_search_input" placeholder="Type to search users..." autocomplete="off">
                            <div class="dropdown-list">
                                <?= $userOptionsHtml ?>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-section" style="margin-bottom: 0;">
                    <div class="form-section-title">Assignment Logistics</div>
                    <div class="form-grid">
                        <div class="form-group">
                            <label>Assignment Date</label>
                            <input type="datetime-local" name="assigned_date" value="<?= date('Y-m-d\TH:i') ?>">
                        </div>
                        <div class="form-group">
                            <label>Expected Return Date</label>
                            <input type="date" name="expected_return">
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:1.25rem;">
                        <label>Purpose of Assignment</label>
                        <input type="text" name="purpose" placeholder="e.g. Remote work, field project">
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label>Additional Notes</label>
                        <textarea name="notes" rows="2" placeholder="Any existing damage, accessories included, etc."></textarea>
                    </div>
                </div>

            </div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('assignModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit" id="btn-submit-assign"><i class="fas fa-check" style="margin-right:6px;"></i> Checkout Asset</button>
            </div>
        </form>
    </div>
</div>

<div id="transferModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2><i class="fas fa-exchange-alt" style="color: var(--purple); margin-right: 8px;"></i> Transfer Asset</h2>
            <button type="button" onclick="closeModal('transferModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        <form id="transferForm" class="modal-form-wrapper">
            <input type="hidden" name="action" value="transfer">
            <input type="hidden" id="transfer_assignment_id" name="assignment_id">
            
            <div class="modal-body">
                <div class="form-section" style="background: #f8fafc; padding: 1.5rem; border: 1px solid var(--border-color); display: flex; align-items: center; gap: 1.25rem;">
                    <div style="font-size: 2.5rem; color: var(--purple);"><i class="fas fa-random"></i></div>
                    <div>
                        <strong id="transfer_asset_name" style="color: var(--brand-blue); display:block; margin-bottom:0.25rem; font-size: 1.2rem; font-family: monospace;"></strong>
                        <span id="transfer_current_user" style="font-size:0.9rem; font-weight: 500; color: var(--text-primary);"></span>
                    </div>
                </div>

                <div class="form-section" style="margin-bottom: 0;">
                    <div class="form-section-title">New Assignment Details</div>
                    
                    <div class="form-group custom-dropdown" id="dropdown-transfer-user">
                        <label>Transfer To User <span style="color:var(--danger)">*</span></label>
                        <input type="hidden" name="transfer_to" id="transfer_to_hidden">
                        <input type="text" class="dropdown-search" id="transfer_user_search_input" placeholder="Type to search users..." autocomplete="off">
                        <div class="dropdown-list">
                            <?= $userOptionsHtml ?>
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:1.25rem;">
                        <label>Transfer Date</label>
                        <input type="datetime-local" name="transfer_date" value="<?= date('Y-m-d\TH:i') ?>">
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label>Transfer Notes (Optional)</label>
                        <textarea name="transfer_notes" rows="2" placeholder="Reason for transfer, current condition notes, etc."></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('transferModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit btn-transfer" id="btn-submit-transfer"><i class="fas fa-random" style="margin-right:6px;"></i> Complete Transfer</button>
            </div>
        </form>
    </div>
</div>

<div id="returnModal" class="modal">
    <div class="modal-content">
        <div id="return-loader" class="modal-loader-overlay" style="display: none;"><div class="spinner"></div></div>
        <div class="modal-header">
            <h2><i class="fas fa-undo-alt" style="color: var(--success); margin-right: 8px;"></i> Return Asset</h2>
            <button type="button" onclick="closeModal('returnModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        <form id="returnForm" class="modal-form-wrapper">
            <input type="hidden" name="action" value="return">
            <input type="hidden" id="return_assignment_id" name="assignment_id">
            
            <div class="modal-body">
                <div class="form-section" style="background: #f8fafc; padding: 1.5rem; border: 1px solid var(--border-color); display: flex; align-items: center; gap: 1.25rem;">
                    <div style="font-size: 2.5rem; color: var(--success);"><i class="fas fa-laptop-house"></i></div>
                    <div>
                        <strong id="return_asset_name" style="color: var(--brand-blue); display:block; margin-bottom:0.25rem; font-size: 1.2rem; font-family: monospace;"></strong>
                        <span id="return_user_name" style="font-size:0.9rem; font-weight: 500; color: var(--text-primary);"></span>
                    </div>
                </div>

                <div class="form-section" style="margin-bottom: 0;">
                    <div class="form-section-title">Check-in Details</div>
                    <div class="form-group" style="margin-bottom:1.25rem;">
                        <label>Return Condition <span style="color:var(--danger)">*</span></label>
                        <select name="return_condition" required style="border-color: var(--success); background: #ecfdf5;">
                            <option value="New">New</option>
                            <option value="Excellent">Excellent</option>
                            <option value="Good" selected>Good</option>
                            <option value="Fair">Fair</option>
                            <option value="Poor">Poor</option>
                            <option value="Damaged">Damaged</option>
                        </select>
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label>Return Notes</label>
                        <textarea name="return_notes" rows="3" placeholder="Describe any new damage, missing accessories, or general comments."></textarea>
                    </div>
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('returnModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit btn-success" id="btn-submit-return"><i class="fas fa-check-circle" style="margin-right:6px;"></i> Complete Return</button>
            </div>
        </form>
    </div>
</div>

<div id="viewModal" class="modal">
    <div class="modal-content" style="max-width: 850px;">
        <div class="modal-header">
            <h2><i class="fas fa-info-circle" style="color: var(--brand-blue); margin-right: 8px;"></i> Assignment Details</h2>
            <button type="button" onclick="closeModal('viewModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-form-wrapper" style="background: var(--card-bg);">
            <div class="modal-body" id="viewContent"></div>
            <div class="modal-actions"><button type="button" onclick="closeModal('viewModal')" class="btn-cancel">Close Profile</button></div>
        </div>
    </div>
</div>

<script>
    let currentAssignmentsOnPage = [];
    let currentPage = 1;
    const itemsPerPage = 10;
    let searchTimeout;
    
    function setupCategoryDropdown() {
        // We no longer rely on display: none to hide items because it fails in many browsers.
        // Instead, the items are just statically displayed with an indent.
        const categorySelect = document.getElementById('category-filter');
        if(!categorySelect) return;
        
        categorySelect.addEventListener('change', function() {
            applyFilters();
        });
    }

    function setupLocationDropdowns() {
        const locTypeFilter = document.getElementById('location-type-filter');
        const locNameFilter = document.getElementById('location-filter');
        
        if (!locTypeFilter || !locNameFilter) return;

        // Clone all options for safe DOM manipulation (bypasses the display:none browser bug)
        const allOptions = Array.from(locNameFilter.querySelectorAll('option'));

        locTypeFilter.addEventListener('change', function() {
            const selectedType = this.value;
            
            // Clear current options physically
            locNameFilter.innerHTML = '';
            
            // Add back relevant options
            allOptions.forEach(opt => {
                if (opt.value === '' || selectedType === '' || opt.getAttribute('data-type') === selectedType) {
                    locNameFilter.appendChild(opt);
                }
            });
            
            locNameFilter.value = ''; // Reset child dropdown
            applyFilters(); // Trigger fetch
        });
    }
    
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
            options.forEach(opt => opt.classList.remove('hidden'));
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

    setupDropdown('dropdown-asset');
    setupDropdown('dropdown-user');
    setupDropdown('dropdown-transfer-user');
    setupCategoryDropdown();
    setupLocationDropdowns();

    function loadAssignments(page = 1) {
        currentPage = page;
        const container = document.getElementById('table-container');
        container.innerHTML = '<div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Loading assignments...</p></div>';

        const search = encodeURIComponent(document.getElementById('live-search').value);
        const category = encodeURIComponent(document.getElementById('category-filter').value);
        const locationType = encodeURIComponent(document.getElementById('location-type-filter').value);
        const location = encodeURIComponent(document.getElementById('location-filter').value);
        
        const url = `assignments.php?ajax=get_assignments&page=${page}&limit=${itemsPerPage}&search=${search}&category=${category}&location_type=${locationType}&location=${location}`;

        fetch(url)
            .then(res => res.json())
            .then(data => { 
                if (data.success) {
                    currentAssignmentsOnPage = data.data; 
                    renderTable(currentAssignmentsOnPage); 
                    renderPagination(data.pagination.total_pages, data.pagination.current_page);
                } else {
                    container.innerHTML = '<div class="loading-container"><p style="color: red;">Error: ' + (data.message || 'Unknown error') + '</p></div>';
                }
            })
            .catch(err => {
                console.error(err);
                container.innerHTML = '<div class="loading-container"><p style="color: red;">Failed to load assignments. Please refresh the page.</p></div>';
            });
    }

    function applyFilters() { loadAssignments(1); }
    function renderPage(page) { loadAssignments(page); }

    document.getElementById('live-search').addEventListener('input', () => {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(applyFilters, 400);
    });
    
    document.getElementById('location-filter').addEventListener('change', applyFilters);
    
    function renderTable(assignments) {
        const container = document.getElementById('table-container');
        if (!assignments || !assignments.length) {
            container.innerHTML = `<div style="text-align: center; padding: 4rem 2rem;"><i class="fas fa-clipboard-check" style="font-size: 3.5rem; color: var(--border-color); margin-bottom: 1rem;"></i><h3 style="color: var(--text-primary); font-size: 1.25rem;">No assignments found</h3></div>`;
            return;
        }
        
        let html = `<table><thead><tr>
            <th>Asset Details</th>
            <th>Assigned To</th>
            <th>Purpose & Notes</th>
            <th>Dates</th>
            <th>Status / Cond.</th>
            <th class="action-column">Actions</th>
        </tr></thead><tbody>`;
            
        assignments.forEach(asg => {
            let statusClass = asg.DynamicStatus.toLowerCase();
            let statusCond = `<span class="badge badge-${statusClass}">${escapeHtml(asg.DynamicStatus)}</span>`;
            
            if (asg.AcknowledgmentStatus === 'Pending') {
                statusCond += `<div style="font-size: 0.75rem; color: #d97706; margin-top: 4px; font-weight: 600;"><i class="fas fa-hourglass-half"></i> Pending Ack.</div>`;
            } else if (asg.AcknowledgmentStatus === 'Acknowledged') {
                statusCond += `<div style="font-size: 0.75rem; color: #059669; margin-top: 4px; font-weight: 600;"><i class="fas fa-check-double"></i> Acknowledged</div>`;
            } else if (asg.AcknowledgmentStatus === 'Rejected') {
                statusCond += `<div style="font-size: 0.75rem; color: #dc2626; margin-top: 4px; font-weight: 600;"><i class="fas fa-times-circle"></i> Rejected</div>`;
            }

            if (asg.Status === 'Returned' && asg.ReturnCondition) {
                statusCond += `<div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 4px;">Cond: <strong>${escapeHtml(asg.ReturnCondition)}</strong></div>`;
            }
            
            let datesHtml = `<div style="font-size:0.85rem;"><strong>Out:</strong> ${new Date(asg.AssignedDate).toLocaleDateString()}</div>`;
            if (asg.ExpectedReturnDate) {
                datesHtml += `<div style="font-size:0.85rem; color: var(--text-secondary);"><strong>Due:</strong> ${new Date(asg.ExpectedReturnDate).toLocaleDateString()}</div>`;
            }
            if (asg.ActualReturnDate) {
                datesHtml += `<div style="font-size:0.85rem; color: var(--success);"><strong>In:</strong> ${new Date(asg.ActualReturnDate).toLocaleDateString()}</div>`;
            }

            let reqLink = asg.RequestID ? `<div style="font-size:0.75rem; color: var(--brand-blue); margin-top: 4px; font-weight:600;"><i class="fas fa-link"></i> Linked: #REQ-${asg.RequestID}</div>` : '';
            let purposeNotes = `<div style="font-weight: 600;">${escapeHtml(asg.Purpose || 'General Assignment')}</div>`;
            let shortNotes = asg.Notes ? (asg.Notes.length > 35 ? escapeHtml(asg.Notes.substring(0,35))+'...' : escapeHtml(asg.Notes)) : 'No specific notes.';
            purposeNotes += `<div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 2px;" title="${escapeHtml(asg.Notes || '')}">${shortNotes}</div>`;
            purposeNotes += reqLink;

            let photoPath = asg.AssetPhoto || asg.ImagePath;
            let imageHtml = `<div style="width: 44px; height: 44px; background: #f1f5f9; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; color: var(--text-secondary); flex-shrink: 0;"><i class="fas fa-image"></i></div>`;
            if (photoPath && photoPath.trim() !== '') {
                imageHtml = `<img src="${escapeHtml(photoPath)}" style="width: 44px; height: 44px; object-fit: cover; border-radius: 0.375rem; border: 1px solid var(--border-color); flex-shrink: 0;" onerror="this.onerror=null; this.parentNode.innerHTML='<div style=\\'width: 44px; height: 44px; background: #f1f5f9; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; color: var(--text-secondary); flex-shrink: 0;\\'><i class=\\'fas fa-image\\'></i></div>';">`;
            }

            let actionBtns = `<button type="button" onclick="viewAssignment(${asg.AssignmentID})" class="btn-icon" data-tooltip="View Details"><i class="fas fa-eye"></i></button>`;
            
            if (asg.Status === 'Active') {
                actionBtns += `<button type="button" onclick="openTransferModal(${asg.AssignmentID})" class="btn-icon transfer-btn" data-tooltip="Transfer Asset"><i class="fas fa-exchange-alt"></i></button>`;
                actionBtns += `<button type="button" onclick="openReturnModal(${asg.AssignmentID})" class="btn-icon return-btn" data-tooltip="Return Asset"><i class="fas fa-undo-alt"></i></button>`;
            }
            
            actionBtns += `<button type="button" onclick="deleteAssignment(${asg.AssignmentID})" class="btn-icon delete-btn" data-tooltip="Delete Log"><i class="fas fa-trash"></i></button>`;

            html += `
                <tr class="assignment-row">
                    <td>
                        <div style="display: flex; align-items: center; gap: 1rem;">
                            ${imageHtml}
                            <div>
                                <div style="font-weight: 700; font-family: monospace; color: var(--brand-blue);">${escapeHtml(asg.AssetTag)}</div>
                                <div style="font-size: 0.85rem; color: var(--text-primary); font-weight: 600; margin-top: 2px;">${escapeHtml(asg.AssetName)}</div>
                                <div style="font-size: 0.75rem; color: var(--text-secondary); margin-top: 2px;"><i class="fas fa-tags" style="margin-right:2px;"></i> ${escapeHtml(asg.CategoryName || 'Uncategorized')}</div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <div style="font-weight: 600; color: var(--text-primary);"><i class="fas fa-user" style="color:var(--text-secondary); margin-right:4px;"></i> ${escapeHtml(asg.AssignedToName)}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 2px;">Dept: ${escapeHtml(asg.AssignedToLocation || 'Unassigned')}</div>
                    </td>
                    <td>${purposeNotes}</td>
                    <td>${datesHtml}</td>
                    <td>${statusCond}</td>
                    <td class="action-icons action-column" style="white-space:nowrap;">${actionBtns}</td>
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
        if (currentAssignmentsOnPage.length === 0) {
            Swal.fire('Info', 'No assignment data to export.', 'info');
            return;
        }
        const search = encodeURIComponent(document.getElementById('live-search').value);
        const category = encodeURIComponent(document.getElementById('category-filter').value);
        const locationType = encodeURIComponent(document.getElementById('location-type-filter').value);
        const location = encodeURIComponent(document.getElementById('location-filter').value);
        window.location.href = `assignments.php?action=export&search=${search}&category=${category}&location_type=${locationType}&location=${location}`;
    }

    function openAssignModal() {
        document.getElementById('assignForm').reset();
        
        document.getElementById('asset_id_hidden').value = '';
        document.getElementById('asset_search_input').value = '';
        document.getElementById('assigned_to_hidden').value = '';
        document.getElementById('user_search_input').value = '';
        document.getElementById('linked_request_id').value = '';
        document.getElementById('linked_req_display').innerHTML = '';
        
        document.getElementById('assignModal').style.display = 'flex';
    }

    function openTransferModal(id) {
        const asg = currentAssignmentsOnPage.find(a => a.AssignmentID == id);
        if(!asg) return;

        document.getElementById('transferForm').reset();
        
        document.getElementById('transfer_to_hidden').value = '';
        document.getElementById('transfer_user_search_input').value = '';

        document.getElementById('transfer_assignment_id').value = id;
        document.getElementById('transfer_asset_name').innerText = asg.AssetTag + ' - ' + asg.AssetName;
        document.getElementById('transfer_current_user').innerText = 'Currently assigned to: ' + asg.AssignedToName;
        
        document.getElementById('transferModal').style.display = 'flex';
    }

    function openReturnModal(id) {
        const asg = currentAssignmentsOnPage.find(a => a.AssignmentID == id);
        if(!asg) return;

        document.getElementById('returnForm').reset();
        document.getElementById('return_assignment_id').value = id;
        document.getElementById('return_asset_name').innerText = asg.AssetTag + ' - ' + asg.AssetName;
        document.getElementById('return_user_name').innerText = 'Currently assigned to: ' + asg.AssignedToName;
        document.getElementById('returnModal').style.display = 'flex';
    }

    function viewAssignment(id) {
        const asg = currentAssignmentsOnPage.find(a => a.AssignmentID == id);
        if(!asg) return;

        const formDataView = new FormData();
        formDataView.append('action', 'log_view');
        formDataView.append('assignment_id', id);
        formDataView.append('asset_id', asg.AssetID);
        fetch('assignments.php', { method: 'POST', body: formDataView });

        let statusClass = asg.DynamicStatus.toLowerCase();
        
        let imageHtml = `<div class="asset-image-placeholder"><i class="fas fa-image"></i></div>`;
        let photoPath = asg.AssetPhoto || asg.ImagePath; 
        
        if (photoPath && photoPath.trim() !== '') {
            imageHtml = `<img src="${escapeHtml(photoPath)}" onerror="this.onerror=null; this.parentNode.innerHTML='<div class=\\'asset-image-placeholder\\'><i class=\\'fas fa-image\\'></i></div>';">`;
        }

        let reqHtml = asg.RequestID ? `<div class="view-row"><div class="view-label">Linked Request</div><div class="view-value" style="color:var(--brand-blue); font-weight:600;"><i class="fas fa-link"></i> #REQ-${asg.RequestID}</div></div>` : '';
        
        let ackHtml = '';
        if (asg.AcknowledgmentStatus) {
            let color = asg.AcknowledgmentStatus === 'Acknowledged' ? 'var(--success)' : (asg.AcknowledgmentStatus === 'Rejected' ? 'var(--danger)' : 'var(--warning)');
            let reasonStr = asg.RejectionReason ? `<br><span style="font-size:0.8rem; font-weight:normal;">Reason: ${escapeHtml(asg.RejectionReason)}</span>` : '';
            let dateStr = asg.AcknowledgmentDate ? ` on ${new Date(asg.AcknowledgmentDate).toLocaleDateString()}` : '';
            
            ackHtml = `<div class="view-row"><div class="view-label">Acknowledgment</div><div class="view-value" style="font-weight:600; color:${color};">${asg.AcknowledgmentStatus}${dateStr}${reasonStr}</div></div>`;
        }

        let html = `
            <div class="view-row" style="grid-column: 1 / -1; border-bottom: 1px solid var(--border-color); padding-bottom: 1rem; margin-bottom: 1.5rem; display:flex; justify-content:space-between; align-items:center;">
                <div>
                    <div class="view-label">Assignment ID</div>
                    <div class="view-value" style="font-size: 1.4rem; font-weight:700; color: var(--brand-blue);">#ASG-${asg.AssignmentID}</div>
                </div>
                <span class="badge badge-${statusClass}" style="font-size:0.9rem; padding: 0.4rem 1rem; text-transform: uppercase;">${escapeHtml(asg.DynamicStatus)}</span>
            </div>

            <div class="asset-detail-layout">
                <div class="asset-image-wrapper">
                    ${imageHtml}
                </div>
                
                <div class="asset-info-content">
                    <div class="view-grid">
                        <div class="view-row" style="grid-column: 1 / -1;"><div class="view-label">Target Asset</div><div class="view-value" style="font-family: monospace; font-weight: 700; color: var(--brand-blue); font-size: 1.1rem;">${escapeHtml(asg.AssetTag)} - <span style="font-family: 'Inter', sans-serif; font-weight: 500; color: var(--text-primary);">${escapeHtml(asg.AssetName)}</span></div></div>
                        
                        <div class="view-row">
                            <div class="view-label">Assigned To</div>
                            <div class="view-value" style="font-weight:600;"><i class="fas fa-user" style="color:var(--text-secondary); margin-right:4px;"></i>${escapeHtml(asg.AssignedToName)}</div>
                            <div class="view-value" style="font-size:0.8rem; color:var(--text-secondary); margin-top:2px;">Dept: ${escapeHtml(asg.AssignedToLocation || 'Unassigned')}</div>
                        </div>
                        <div class="view-row">
                            <div class="view-label">Assigned By</div>
                            <div class="view-value" style="font-weight:600;"><i class="fas fa-user-shield" style="color:var(--brand-blue); margin-right:4px;"></i>${escapeHtml(asg.AssignedByName)}</div>
                        </div>
                        
                        <div class="view-row"><div class="view-label">Checkout Date</div><div class="view-value">${new Date(asg.AssignedDate).toLocaleString()}</div></div>
                        <div class="view-row"><div class="view-label">Expected Return</div><div class="view-value">${asg.ExpectedReturnDate ? new Date(asg.ExpectedReturnDate).toLocaleDateString() : 'Indefinite'}</div></div>
                        
                        ${reqHtml}
                        ${ackHtml}
                    </div>

                    <div class="view-row" style="grid-column: 1 / -1; margin-top: 1.5rem;">
                        <div class="view-label">Purpose</div>
                        <div class="view-value" style="font-weight:600; font-size: 1.05rem;">${escapeHtml(asg.Purpose) || '-'}</div>
                    </div>
                    <div class="view-row" style="grid-column: 1 / -1; margin-top: 0.5rem;">
                        <div class="view-label">Initial Checkout Notes</div>
                        <div class="view-value" style="background:#f8fafc; padding:1rem; border-radius:0.75rem; border:1px solid var(--border-color); white-space: pre-wrap;">${escapeHtml(asg.Notes) || 'No notes provided.'}</div>
                    </div>
                </div>
            </div>
        `;

        if (asg.Status === 'Returned') {
            html += `
            <div class="view-row" style="margin-top:1.5rem; padding-top:1.5rem; border-top:1px dashed var(--border-color);">
                <div class="view-label" style="color:var(--success); font-size: 0.85rem;"><i class="fas fa-check-circle" style="margin-right:4px;"></i> Check-in Details</div>
            </div>
            <div class="view-grid">
                <div class="view-row"><div class="view-label">Actual Return Date</div><div class="view-value" style="color: var(--success); font-weight:600;">${new Date(asg.ActualReturnDate).toLocaleString()}</div></div>
                <div class="view-row"><div class="view-label">Return Condition</div><div class="view-value"><span class="badge" style="background: #fff; border: 1px solid var(--border-color); font-size: 0.85rem; padding: 0.3rem 0.8rem;">${escapeHtml(asg.ReturnCondition)}</span></div></div>
            </div>`;
        }

        document.getElementById('viewContent').innerHTML = html;
        document.getElementById('viewModal').style.display = 'flex';
    }
    
    function deleteAssignment(id) {
        Swal.fire({
            title: 'Delete Assignment Log?',
            text: "This removes the history log. If the asset is currently active, it will be marked as Available.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Delete'
        }).then((result) => {
            if (result.isConfirmed) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('assignment_id', id);

                fetch('assignments.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(response => {
                    if (response.success) { Swal.fire('Deleted!', response.message, 'success'); loadAssignments(currentPage); } 
                    else { Swal.fire('Error!', response.message, 'error'); }
                });
            }
        });
    }
    
    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    
    document.getElementById('assignForm').addEventListener('submit', function(e) {
        e.preventDefault();
        
        if (!document.getElementById('asset_id_hidden').value) {
            Swal.fire('Error', 'Please select an Asset from the list.', 'error');
            return;
        }
        if (!document.getElementById('assigned_to_hidden').value) {
            Swal.fire('Error', 'Please select a User from the list.', 'error');
            return;
        }
        
        const btn = document.getElementById('btn-submit-assign');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
        btn.disabled = true;

        fetch('assignments.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Success!', text: response.message, icon: 'success', timer: 2000, showConfirmButton: false});
                closeModal('assignModal'); 
                loadAssignments();
                window.history.replaceState({}, document.title, window.location.pathname);
            } else { Swal.fire('Error!', response.message, 'error'); }
        })
        .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
    });

    document.getElementById('transferForm').addEventListener('submit', function(e) {
        e.preventDefault();
        if (!document.getElementById('transfer_to_hidden').value) {
            Swal.fire('Error', 'Please select a User to transfer the asset to.', 'error');
            return;
        }
        const btn = document.getElementById('btn-submit-transfer');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Transferring...';
        btn.disabled = true;

        fetch('assignments.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Transferred!', text: response.message, icon: 'success', timer: 2000, showConfirmButton: false});
                closeModal('transferModal'); 
                loadAssignments(currentPage);
            } else { Swal.fire('Error!', response.message, 'error'); }
        })
        .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
    });

    document.getElementById('returnForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('btn-submit-return');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
        btn.disabled = true;

        fetch('assignments.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Returned!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                closeModal('returnModal'); 
                loadAssignments(currentPage);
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
        const urlParams = new URLSearchParams(window.location.search);
        
        if (urlParams.has('search')) {
            document.getElementById('live-search').value = urlParams.get('search');
        }

        loadAssignments(1);

        if (urlParams.get('auto_assign') === 'true') {
            const userId = urlParams.get('user_id');
            const reqId = urlParams.get('req_id');
            const assetId = urlParams.get('asset_id');
            
            openAssignModal();
            
            if (userId) {
                const hiddenInput = document.getElementById('assigned_to_hidden');
                const searchInput = document.getElementById('user_search_input');
                const options = document.querySelectorAll('#dropdown-user .custom-option');
                hiddenInput.value = userId;
                options.forEach(opt => {
                    if (opt.getAttribute('data-value') === userId) {
                        searchInput.value = opt.textContent;
                    }
                });
            }

            if (assetId) {
                const hiddenInput = document.getElementById('asset_id_hidden');
                const searchInput = document.getElementById('asset_search_input');
                const options = document.querySelectorAll('#dropdown-asset .custom-option');
                hiddenInput.value = assetId;
                options.forEach(opt => {
                    if (opt.getAttribute('data-value') === assetId) {
                        searchInput.value = opt.textContent;
                    }
                });
            }

            if (reqId) {
                document.getElementById('linked_request_id').value = reqId;
                document.getElementById('linked_req_display').innerHTML = `
                    <div style="background: #f0f9ff; border: 1px solid #bae6fd; padding: 1rem; border-radius: 0.5rem; margin-bottom: 1.5rem; color: #0284c7; font-weight: 600; display: flex; align-items: center; gap: 0.5rem;">
                        <i class="fas fa-link"></i> Fulfilling Approved Request #REQ-${reqId}
                    </div>
                `;
            }
        }
    });
</script>
</body>
</html>