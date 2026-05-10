<?php
// maintenance.php
session_start();
require_once 'db.php';

// Check if user is logged in (Admin / IT only)
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Admin') {
    header('Location: index.php');
    exit();
}

$user_id = $_SESSION['user_id'];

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

// --- Handle AJAX GET requests ---
if (isset($_GET['ajax'])) {
    
    // READ: Fetch all maintenance records
    if ($_GET['ajax'] == 'get_maintenances') {
        $page = max(1, intval($_GET['page'] ?? 1));
        $limit = max(1, intval($_GET['limit'] ?? 10));
        $offset = ($page - 1) * $limit;

        $search = $_GET['search'] ?? '';
        $type = $_GET['type'] ?? '';
        $status = $_GET['status'] ?? '';

        $where = ["1=1"];
        $params = [];
        $types = "";

        if (!empty($search)) {
            $where[] = "(a.AssetTag LIKE ? OR a.AssetName LIKE ? OR m.PerformedBy LIKE ? OR m.Description LIKE ? OR u.FullName LIKE ? OR u.Username LIKE ?)";
            $searchTerm = "%$search%";
            array_push($params, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm, $searchTerm);
            $types .= "ssssss";
        }
        if (!empty($type)) {
            $where[] = "m.MaintenanceType = ?";
            $params[] = $type;
            $types .= "s";
        }
        if (!empty($status)) {
            $where[] = "m.Status = ?";
            $params[] = $status;
            $types .= "s";
        }

        $whereClause = implode(" AND ", $where);

        // 1. Get Total Count
        $countSql = "
            SELECT COUNT(*) as total
            FROM AssetMaintenance m
            JOIN Assets a ON m.AssetID = a.AssetID
            LEFT JOIN Users u ON a.AssignedTo = u.UserID
            LEFT JOIN AssetLocations ul ON u.LocationID = ul.LocationID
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

        // 2. Get Paginated Data
        $sql = "
            SELECT m.*, 
                   a.AssetTag, a.AssetName, a.AssetPhoto, a.ImagePath,
                   COALESCE(u.FullName, u.Username) as OwnerName,
                   ul.LocationName as OwnerLocation
            FROM AssetMaintenance m
            JOIN Assets a ON m.AssetID = a.AssetID
            LEFT JOIN Users u ON a.AssignedTo = u.UserID
            LEFT JOIN AssetLocations ul ON u.LocationID = ul.LocationID
            WHERE $whereClause
            ORDER BY 
                CASE m.Status 
                    WHEN 'In Progress' THEN 1 
                    WHEN 'Scheduled' THEN 2 
                    WHEN 'Completed' THEN 3 
                    WHEN 'Cancelled' THEN 4
                    WHEN 'Retired' THEN 5
                    ELSE 6 
                END, 
                m.MaintenanceDate DESC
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
        
        $maintenances = [];
        while ($row = $result->fetch_assoc()) {
            $maintenances[] = $row;
        }
        
        header('Content-Type: application/json');
        echo json_encode([
            'success' => true,
            'data' => $maintenances,
            'pagination' => [
                'current_page' => $page,
                'total_pages' => $totalPages,
                'total_records' => $totalRecords,
                'limit' => $limit
            ]
        ]);
        exit();
    }

    // Fetch Dropdowns (Active Assets) - Now includes Status for frontend filtering
    if ($_GET['ajax'] == 'get_dropdowns') {
        $assets = $conn->query("
            SELECT a.AssetID, a.AssetTag, a.AssetName, a.AssetPhoto, a.ImagePath, a.Status,
                   COALESCE(u.FullName, u.Username) as OwnerName,
                   ul.LocationName as OwnerLocation
            FROM Assets a
            LEFT JOIN Users u ON a.AssignedTo = u.UserID
            LEFT JOIN AssetLocations ul ON u.LocationID = ul.LocationID
            WHERE a.IsActive = 1 
            ORDER BY a.AssetName
        ")->fetch_all(MYSQLI_ASSOC);
        
        header('Content-Type: application/json');
        echo json_encode(['assets' => $assets]);
        exit();
    }
}

// Log View Action
if (isset($_POST['action']) && $_POST['action'] == 'log_view') {
    $asset_id = intval($_POST['asset_id']);
    $maint_id = intval($_POST['maintenance_id']);
    recordAuditLog($conn, $asset_id, 'VIEW', $user_id, "Admin viewed details for Maintenance Record #MNT-{$maint_id}.");
    echo json_encode(['success' => true]);
    exit();
}

// --- Handle AJAX POST requests ---
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    // CREATE / UPDATE
    if ($action == 'save') {
        $maint_id = !empty($_POST['maintenance_id']) ? intval($_POST['maintenance_id']) : null;
        
        $asset_id = intval($_POST['asset_id']);
        $type = $_POST['maintenance_type'];
        $status = $_POST['status'];
        $date = $_POST['maintenance_date'];
        $next_date = !empty($_POST['next_maintenance_date']) ? $_POST['next_maintenance_date'] : NULL;
        $performed_by = trim($_POST['performed_by'] ?? '');
        $description = trim($_POST['description'] ?? '');
        $cost = !empty($_POST['cost']) ? floatval($_POST['cost']) : 0.00;
        $notes = trim($_POST['notes'] ?? '');
        
        // --- STRICT BACKEND VALIDATION ---
        $check_asset = $conn->prepare("SELECT Status FROM Assets WHERE AssetID = ?");
        $check_asset->bind_param("i", $asset_id);
        $check_asset->execute();
        $curr_asset_status = $check_asset->get_result()->fetch_assoc()['Status'] ?? '';

        if (!$maint_id) { 
            // Validations ONLY apply when creating a brand new record
            if ($curr_asset_status === 'Retired') {
                echo json_encode(['success' => false, 'message' => 'Validation Failed: Cannot log maintenance for an asset that has already been Retired.']);
                exit();
            }
            if ($curr_asset_status === 'Under Maintenance') {
                echo json_encode(['success' => false, 'message' => 'Validation Failed: This asset is already Under Maintenance. Please update its existing open ticket instead.']);
                exit();
            }
        }
        
        $conn->begin_transaction();
        
        try {
            if ($maint_id) {
                // Fetch old record for comparison
                $old_stmt = $conn->prepare("SELECT Status, Cost, MaintenanceType FROM AssetMaintenance WHERE MaintenanceID = ?");
                $old_stmt->bind_param("i", $maint_id);
                $old_stmt->execute();
                $old = $old_stmt->get_result()->fetch_assoc();

                // UPDATE Existing Record
                $stmt = $conn->prepare("UPDATE AssetMaintenance SET AssetID=?, MaintenanceType=?, MaintenanceDate=?, PerformedBy=?, Description=?, Cost=?, NextMaintenanceDate=?, Notes=?, Status=? WHERE MaintenanceID=?");
                $stmt->bind_param("issssdsssi", $asset_id, $type, $date, $performed_by, $description, $cost, $next_date, $notes, $status, $maint_id);
                $stmt->execute();
                $msg = 'Maintenance ticket updated successfully.';

                // Log Update
                $changes = "Updated Record #MNT-{$maint_id}.";
                if ($old['Status'] !== $status) $changes .= " Status: '{$old['Status']}' -> '{$status}'.";
                if ((float)$old['Cost'] !== $cost) $changes .= " Cost updated to ₱{$cost}.";
                recordAuditLog($conn, $asset_id, 'MAINTENANCE', $user_id, $changes);

            } else {
                // CREATE New Record
                $stmt = $conn->prepare("INSERT INTO AssetMaintenance (AssetID, MaintenanceType, MaintenanceDate, PerformedBy, Description, Cost, NextMaintenanceDate, Notes, Status, CreatedBy) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->bind_param("issssdsssi", $asset_id, $type, $date, $performed_by, $description, $cost, $next_date, $notes, $status, $user_id);
                $stmt->execute();
                $maint_id = $conn->insert_id; 
                $msg = 'Maintenance ticket created successfully.';

                // Log Creation
                recordAuditLog($conn, $asset_id, 'MAINTENANCE', $user_id, "Created Maintenance Record #MNT-{$maint_id} ({$type}). Status: {$status}.");
            }

            // Fetch Linked Request ID
            $req_lookup = $conn->prepare("SELECT RequestID FROM AssetMaintenance WHERE MaintenanceID = ?");
            $req_lookup->bind_param("i", $maint_id);
            $req_lookup->execute();
            $req_res = $req_lookup->get_result()->fetch_assoc();
            $linked_req_id = $req_res['RequestID'] ?? null;

            // --- RESOLUTION LOGIC ---
            if ($status == 'Completed') {
                $update_asset = $conn->prepare("UPDATE Assets SET Status = IF(AssignedTo IS NOT NULL, 'Assigned', 'Available') WHERE AssetID = ? AND Status = 'Under Maintenance'");
                $update_asset->bind_param("i", $asset_id);
                $update_asset->execute();
                
                if ($linked_req_id) {
                    $close_req = $conn->prepare("UPDATE AssetRequests SET Status = 'Fulfilled', FulfilledDate = NOW(), FulfilledBy = ?, ApprovalComments = CONCAT(IFNULL(ApprovalComments, ''), '\n\n[Resolution Notes]: ', ?) WHERE RequestID = ?");
                    $close_req->bind_param("isi", $user_id, $notes, $linked_req_id);
                    $close_req->execute();
                } else {
                    $close_req = $conn->prepare("UPDATE AssetRequests SET Status = 'Fulfilled', FulfilledDate = NOW(), FulfilledBy = ?, ApprovalComments = CONCAT(IFNULL(ApprovalComments, ''), '\n\n[Resolution Notes]: ', ?) WHERE AssetID = ? AND Status = 'Approved' AND RequestType IN ('Repair', 'Maintenance')");
                    $close_req->bind_param("isi", $user_id, $notes, $asset_id);
                    $close_req->execute();
                }
            } elseif ($status == 'Retired') {
                $close_assign = $conn->prepare("UPDATE AssetAssignments SET Status = 'Returned', ActualReturnDate = NOW(), ReturnCondition = 'Retired' WHERE AssetID = ? AND Status = 'Active'");
                $close_assign->bind_param("i", $asset_id);
                $close_assign->execute();

                $update_asset = $conn->prepare("UPDATE Assets SET Status = 'Retired', AssignedTo = NULL, AssignedDate = NULL, `Condition` = 'Damaged' WHERE AssetID = ?");
                $update_asset->bind_param("i", $asset_id);
                $update_asset->execute();
                
                recordAuditLog($conn, $asset_id, 'UPDATE', $user_id, "Asset officially Retired via Maintenance Record #MNT-{$maint_id}.");

                $cancel_reason = "Maintenance Locked & Asset Retired. " . $notes;
                if ($linked_req_id) {
                    $close_req = $conn->prepare("UPDATE AssetRequests SET Status = 'Rejected', ApprovalComments = CONCAT(IFNULL(ApprovalComments, ''), '\n\n[Asset Retired]: ', ?) WHERE RequestID = ?");
                    $close_req->bind_param("si", $cancel_reason, $linked_req_id);
                    $close_req->execute();
                } else {
                    $close_req = $conn->prepare("UPDATE AssetRequests SET Status = 'Rejected', ApprovalComments = CONCAT(IFNULL(ApprovalComments, ''), '\n\n[Asset Retired]: ', ?) WHERE AssetID = ? AND Status = 'Approved' AND RequestType IN ('Repair', 'Maintenance')");
                    $close_req->bind_param("si", $cancel_reason, $asset_id);
                    $close_req->execute();
                }
            } elseif ($status == 'Cancelled') {
                $update_asset = $conn->prepare("UPDATE Assets SET Status = IF(AssignedTo IS NOT NULL, 'Assigned', 'Available') WHERE AssetID = ? AND Status = 'Under Maintenance'");
                $update_asset->bind_param("i", $asset_id);
                $update_asset->execute();

                if ($linked_req_id) {
                    $close_req = $conn->prepare("UPDATE AssetRequests SET Status = 'Rejected', ApprovalComments = CONCAT(IFNULL(ApprovalComments, ''), '\n\n[Cancellation Reason]: ', ?) WHERE RequestID = ?");
                    $close_req->bind_param("si", $notes, $linked_req_id);
                    $close_req->execute();
                }
            } else {
                // Scheduled or In Progress automatically locks the physical asset
                $update_asset = $conn->prepare("UPDATE Assets SET Status = 'Under Maintenance' WHERE AssetID = ?");
                $update_asset->bind_param("i", $asset_id);
                $update_asset->execute();
            }

            $conn->commit();
            echo json_encode(['success' => true, 'message' => $msg]);
            
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }
    
    // DELETE
    if ($action == 'delete') {
        $maint_id = intval($_POST['maintenance_id']);
        
        $check = $conn->prepare("SELECT RequestID, Status, AssetID FROM AssetMaintenance WHERE MaintenanceID = ?");
        $check->bind_param("i", $maint_id);
        $check->execute();
        $maint_data = $check->get_result()->fetch_assoc();
        
        if (!empty($maint_data['RequestID'])) {
            echo json_encode(['success' => false, 'message' => 'LOCKED: This record is strictly linked to Official Request #REQ-' . $maint_data['RequestID'] . '. It cannot be deleted.']);
            exit();
        }
        if ($maint_data['Status'] === 'Completed' || $maint_data['Status'] === 'Retired') {
            echo json_encode(['success' => false, 'message' => 'LOCKED: ' . $maint_data['Status'] . ' maintenance records are permanently archived and cannot be deleted.']);
            exit();
        }

        $stmt = $conn->prepare("DELETE FROM AssetMaintenance WHERE MaintenanceID = ?");
        $stmt->bind_param("i", $maint_id);
        
        if ($stmt->execute()) {
            recordAuditLog($conn, $maint_data['AssetID'], 'DELETE', $user_id, "Deleted Maintenance Record #MNT-{$maint_id}.");
            echo json_encode(['success' => true, 'message' => 'Maintenance record deleted.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error.']);
        }
        exit();
    }
    
    // GET SINGLE RECORD AND HISTORY
    if ($action == 'get_maintenance') {
        $maint_id = intval($_POST['maintenance_id']);
        
        // 1. Get Primary Record
        $stmt = $conn->prepare("
            SELECT m.*, a.AssetName, a.AssetTag, a.AssetPhoto, a.ImagePath,
                   COALESCE(u.FullName, u.Username) as OwnerName,
                   ul.LocationName as OwnerLocation
            FROM AssetMaintenance m
            JOIN Assets a ON m.AssetID = a.AssetID
            LEFT JOIN Users u ON a.AssignedTo = u.UserID
            LEFT JOIN AssetLocations ul ON u.LocationID = ul.LocationID
            WHERE m.MaintenanceID = ?
        ");
        $stmt->bind_param("i", $maint_id);
        $stmt->execute();
        $record = $stmt->get_result()->fetch_assoc();
        
        if ($record) {
            // 2. Fetch History for the same Asset
            $history_stmt = $conn->prepare("
                SELECT MaintenanceID, MaintenanceType, MaintenanceDate, Status, Description 
                FROM AssetMaintenance 
                WHERE AssetID = ? 
                ORDER BY MaintenanceDate DESC
            ");
            $history_stmt->bind_param("i", $record['AssetID']);
            $history_stmt->execute();
            $history_result = $history_stmt->get_result();
            
            $history = [];
            while ($h_row = $history_result->fetch_assoc()) {
                $history[] = $h_row;
            }

            echo json_encode(['success' => true, 'data' => $record, 'history' => $history]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Record not found.']);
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
    <title>Asset Maintenance - AssetFlow</title>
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
        .dashboard-container { width: 100%; min-height: 100vh; }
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
        .btn-add { background: var(--brand-blue); color: white; }
        .btn-add:hover { background: var(--brand-blue-hover); box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.05em; }
        tr.maint-row { transition: background-color 0.2s; }
        tr.maint-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.3rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 600; display: inline-block; background: #f8fafc; border: 1px solid var(--border-color); }
        .status-scheduled { color: #d97706; border-color: #fde68a; background: #fffbeb; }
        .status-in-progress { color: #0284c7; border-color: #bae6fd; background: #f0f9ff; }
        .status-completed { color: #059669; border-color: #a7f3d0; background: #ecfdf5; }
        .status-cancelled { color: #64748b; }
        .status-retired { color: #dc2626; border-color: #fca5a5; background: #fef2f2; }

        .btn-icon { background: #f1f5f9; border: none; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-size: 0.9rem; width: 36px; height: 36px; border-radius: 0.5rem; display: inline-flex; align-items: center; justify-content: center; margin-right:4px;}
        .btn-icon:hover:not(:disabled) { background: #e2e8f0; color: var(--brand-blue); }
        .btn-icon.edit-btn:hover:not(:disabled) { color: var(--brand-blue); background: var(--brand-blue-light); box-shadow: 0 2px 4px rgba(14, 165, 233, 0.2); }
        .btn-icon.delete-btn:hover:not(:disabled) { color: var(--danger); background: #fee2e2; box-shadow: 0 2px 4px rgba(220, 38, 38, 0.2); }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .pagination { display: flex; justify-content: center; gap: 0.5rem; margin-top: 2rem; }
        .pagination button { padding: 0.5rem 1rem; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 0.5rem; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-weight: 500; }
        .pagination button:hover:not(:disabled) { background: #f8fafc; color: var(--brand-blue); }
        .pagination button.active { background: var(--brand-blue-light); color: var(--brand-blue); border-color: var(--brand-blue-light); }

        /* Premium Modals */
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: var(--modal-overlay); backdrop-filter: blur(5px); align-items: center; justify-content: center; padding: 1rem; }
        .modal-content { background: var(--card-bg); border-radius: 1.25rem; width: 100%; max-width: 850px; max-height: 90vh; display: flex; flex-direction: column; position: relative; border: 1px solid rgba(255,255,255,0.5); box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); animation: modalPopIn 0.3s cubic-bezier(0.16, 1, 0.3, 1); overflow: hidden; }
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

        .btn-submit, .btn-cancel { border: none; padding: 0.8rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; font-size: 0.95rem; transition: 0.2s; display: flex; align-items: center; gap: 6px;}
        .btn-submit { background: var(--brand-blue); color: white; box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); transform: translateY(-1px); }
        .btn-cancel { background: #f1f5f9; color: var(--text-secondary); }
        .btn-cancel:hover { background: #e2e8f0; color: var(--text-primary); }

        /* Profile Style Modal Split Layout */
        .modal-body-top { display: flex; gap: 1.5rem; align-items: stretch; margin-bottom: 1rem; }
        .asset-photo-sidebar { width: 180px; flex-shrink: 0; display: flex; flex-direction: column; }
        .asset-photo-preview { width: 100%; aspect-ratio: 1/1; border-radius: 0.75rem; border: 1px solid var(--border-color); background: #f1f5f9; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; position: relative; }
        .asset-photo-preview img { width: 100%; height: 100%; object-fit: cover; display: none; position: absolute; top:0; left:0;}
        .asset-photo-preview i { font-size: 2.5rem; color: #cbd5e1; }
        .asset-fields-main { flex: 1; display: flex; flex-direction: column; }

        .view-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.75rem; text-transform: uppercase; margin-bottom: 0.35rem; letter-spacing: 0.05em; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; word-break: break-word;}
        
        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; align-items: center; justify-content: center; backdrop-filter: blur(2px);}

        /* Custom Searchable Dropdown CSS */
        .custom-dropdown { position: relative; }
        .dropdown-search { 
            width: 100%; padding: 0.75rem 1rem; border: 1px solid var(--border-color); 
            border-radius: 0.5rem; outline: none; transition: 0.2s; 
            background: #f8fafc url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24' fill='none' stroke='%2364748b' stroke-width='2' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'%3E%3C/polyline%3E%3C/svg%3E") no-repeat right 0.75rem center / 1em; 
            cursor: text; font-weight: 500;
        }
        .dropdown-search:focus { border-color: var(--brand-blue); background: #fff; box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .dropdown-list { 
            display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; 
            max-height: 250px; overflow-y: auto; background: var(--card-bg); 
            border: 1px solid var(--brand-blue); border-radius: 0.5rem; 
            box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.1); z-index: 100; 
        }
        .dropdown-list.show { display: block; }
        .custom-option { padding: 0.8rem 1rem; cursor: pointer; border-bottom: 1px solid var(--border-color); font-size: 0.95rem; font-weight: 500; color: var(--text-primary); }
        .custom-option:last-child { border-bottom: none; }
        .custom-option:hover { background: var(--brand-blue-light); color: var(--brand-blue); }
        .custom-option.hidden { display: none; }
        .no-results-option { padding: 0.8rem 1rem; font-size: 0.95rem; color: var(--text-secondary); font-style: italic; text-align: center; }

        /* Scrollbar for history */
        .history-scroll::-webkit-scrollbar { width: 6px; }
        .history-scroll::-webkit-scrollbar-track { background: #f1f5f9; border-radius: 4px; }
        .history-scroll::-webkit-scrollbar-thumb { background: #cbd5e1; border-radius: 4px; }
        .history-scroll::-webkit-scrollbar-thumb:hover { background: #94a3b8; }

        [data-tooltip] { position: relative; cursor: pointer; }
        [data-tooltip]::before { content: attr(data-tooltip); position: absolute; bottom: 130%; left: 50%; transform: translateX(-50%) translateY(5px); background-color: #1e293b; color: #fff; padding: 0.4rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 500; white-space: nowrap; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]::after { content: ''; position: absolute; bottom: 110%; left: 50%; transform: translateX(-50%); border-width: 5px; border-style: solid; border-color: #1e293b transparent transparent transparent; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]:hover::before { opacity: 1; visibility: visible; transform: translateX(-50%) translateY(0); }
        [data-tooltip]:hover::after { opacity: 1; visibility: visible; }

        @media (max-width: 768px) { 
            .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } 
            .view-grid { grid-template-columns: 1fr; } 
            .modal-body-top { flex-direction: column; }
            .asset-photo-sidebar { width: 100%; }
            .asset-photo-preview { aspect-ratio: auto; min-height: 180px;}
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-tools" style="color: var(--brand-blue);"></i> Maintenance Records</h1>
                <p>Track repairs, preventive maintenance, and financial service costs.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-filters-group">
                <div class="search-box">
                    <i class="fas fa-search"></i>
                    <input type="text" id="live-search" placeholder="Search by asset, owner, technician, summary..." autocomplete="off">
                </div>

                <div class="filter-box">
                    <select id="type-filter">
                        <option value="">All Types</option>
                        <option value="Routine">Routine</option>
                        <option value="Corrective">Corrective</option>
                        <option value="Upgrade">Upgrade</option>
                        <option value="Calibration">Calibration</option>
                        <option value="Inspection">Inspection</option>
                    </select>
                </div>

                <div class="filter-box">
                    <select id="status-filter">
                        <option value="">All Statuses</option>
                        <option value="Scheduled" selected>Scheduled</option>
                        <option value="In Progress">In Progress</option>
                        <option value="Completed">Completed</option>
                        <option value="Cancelled">Cancelled</option>
                        <option value="Retired">Retired</option>
                    </select>
                </div>
            </div>

            <div class="action-buttons">
                <button class="btn-action btn-add" onclick="openAddModal()"><i class="fas fa-plus"></i> Log Service</button>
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

<div id="maintModal" class="modal">
    <div class="modal-content" style="max-width: 800px;">
        <div id="form-loader" class="modal-loader-overlay" style="display: none;"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2><i class="fas fa-tools" style="color: var(--brand-blue);"></i> <span id="modal-title">Log Maintenance</span></h2>
            <button type="button" onclick="closeModal('maintModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <form id="maintForm" class="modal-form-wrapper">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="maintenance_id" id="maintenance_id">
            
            <div class="modal-body">
                
                <div class="form-section modal-body-top" style="padding: 1.5rem;">
                    
                    <div class="asset-photo-sidebar">
                        <label style="font-size: 0.8rem; font-weight: 600; color: var(--text-secondary); margin-bottom: 0.4rem; text-transform: uppercase; letter-spacing: 0.05em;">Target Asset <span style="color:var(--danger)">*</span></label>
                        <div class="asset-photo-preview">
                            <i class="fas fa-image" id="asset_preview_icon"></i>
                            <img id="asset_preview_img" src="">
                        </div>
                    </div>

                    <div class="asset-fields-main">
                        <div class="form-group custom-dropdown" id="dropdown-asset" style="margin-bottom: 1rem;">
                            <input type="hidden" name="asset_id" id="asset_id_hidden" required>
                            <input type="text" class="dropdown-search" id="asset_search_input" placeholder="Search active asset to link..." autocomplete="off">
                            <div class="dropdown-list" id="asset_list_container"></div>
                            
                            <div id="asset_owner_info" style="display:none; font-size: 0.85rem; margin-top: 0.75rem; background: #fff; padding: 1rem; border-radius: 0.5rem; border: 1px solid var(--border-color);">
                                <div style="margin-bottom: 6px; color: var(--text-primary);"><strong><i class="fas fa-user" style="color:var(--brand-blue); width:16px;"></i> Current Owner:</strong> <span id="asset_owner_name" style="font-weight:600;"></span></div>
                                <div style="color: var(--text-primary);"><strong><i class="fas fa-map-marker-alt" style="color:var(--brand-blue); width:16px;"></i> Department:</strong> <span id="asset_owner_dept"></span></div>
                            </div>
                        </div>

                        <div class="form-row double" style="margin-bottom: 0;">
                            <div class="form-group">
                                <label>Maintenance Type <span style="color:var(--danger)">*</span></label>
                                <select name="maintenance_type" id="maint_type" required>
                                    <option value="Routine">Routine (Preventative)</option>
                                    <option value="Corrective" selected>Corrective (Repair)</option>
                                    <option value="Upgrade">Upgrade</option>
                                    <option value="Calibration">Calibration</option>
                                    <option value="Inspection">Inspection</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label>Ticket Status <span style="color:var(--danger)">*</span></label>
                                <select name="status" id="maint_status" required>
                                    <option value="Scheduled">Scheduled</option>
                                    <option value="In Progress">In Progress</option>
                                    <option value="Completed">Completed</option>
                                    <option value="Cancelled">Cancelled</option>
                                    <option value="Retired">Retired</option>
                                </select>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-section">
                    <div class="form-section-title"><i class="fas fa-clipboard-list" style="margin-right: 4px;"></i> Service Logistics & Financials</div>
                    
                    <div class="form-row double">
                        <div class="form-group">
                            <label>Service Date <span style="color:var(--danger)">*</span></label>
                            <input type="date" name="maintenance_date" id="maint_date" required>
                        </div>
                        <div class="form-group">
                            <label>Next Scheduled Maintenance</label>
                            <input type="date" name="next_maintenance_date" id="next_date">
                        </div>
                    </div>

                    <div class="form-row double" style="margin-bottom: 1.25rem;">
                        <div class="form-group">
                            <label>Performed By / Technician</label>
                            <input type="text" name="performed_by" id="maint_tech" placeholder="Internal tech or external vendor">
                        </div>
                        <div class="form-group">
                            <label>Total Cost (₱)</label>
                            <input type="number" step="0.01" name="cost" id="maint_cost" placeholder="0.00">
                        </div>
                    </div>

                    <div class="form-group" style="margin-bottom:0;">
                        <label>Issue Summary</label>
                        <input type="text" name="description" id="maint_desc" placeholder="Brief summary of the issue or routine">
                    </div>
                </div>

                <div class="form-section" style="margin-bottom: 0;">
                    <div class="form-section-title"><i class="fas fa-clipboard-check" style="margin-right: 4px;"></i> Resolution Notes</div>
                    <div class="form-group" style="margin-bottom:0;">
                        <textarea name="notes" id="maint_notes" placeholder="What was fixed, replaced, or upgraded? Add any post-service notes here."></textarea>
                    </div>
                </div>
                
            </div>
            
            <div class="modal-actions">
                <button type="button" onclick="closeModal('maintModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit" id="submit-btn">Save Record</button>
            </div>
        </form>
    </div>
</div>

<div id="viewModal" class="modal">
    <div class="modal-content" style="max-width: 850px;">
        <div class="modal-header">
            <h2><i class="fas fa-tools" style="color: var(--brand-blue);"></i> Record Details & History</h2>
            <button type="button" onclick="closeModal('viewModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        <div class="modal-form-wrapper">
            <div class="modal-body" id="viewContent"></div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('viewModal')" class="btn-cancel">Close Profile</button>
            </div>
        </div>
    </div>
</div>

<script>
    // --- Custom Searchable Dropdown Logic ---
    function setupDropdown(dropdownId) {
        const container = document.getElementById(dropdownId);
        if(!container) return;
        
        const searchInput = container.querySelector('.dropdown-search');
        const hiddenInput = container.querySelector('input[type="hidden"]');
        const list = container.querySelector('.dropdown-list');

        searchInput.addEventListener('focus', () => {
            list.classList.add('show');
            searchInput.value = ''; 
            Array.from(list.children).forEach(opt => opt.classList.remove('hidden'));
        });

        searchInput.addEventListener('input', (e) => {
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
                noRes.textContent = 'No matching assets found';
                list.appendChild(noRes);
            }
        });

        document.addEventListener('click', (e) => {
            if (!container.contains(e.target)) {
                list.classList.remove('show');
                let matched = false;
                Array.from(list.children).forEach(opt => {
                    if(opt.getAttribute('data-value') === hiddenInput.value && hiddenInput.value !== "") {
                        searchInput.value = opt.textContent;
                        matched = true;
                    }
                });
                if(!matched) { searchInput.value = ''; hiddenInput.value = ''; }
            }
        });
    }

    function attachOptionEvents(listId, hiddenInputId, searchInputId) {
        const list = document.getElementById(listId);
        const hiddenInput = document.getElementById(hiddenInputId);
        const searchInput = document.getElementById(searchInputId);
        
        Array.from(list.children).forEach(opt => {
            opt.addEventListener('click', () => {
                hiddenInput.value = opt.getAttribute('data-value');
                searchInput.value = opt.textContent;
                list.classList.remove('show');
                
                updateAssetPreview();
            });
        });
    }

    setupDropdown('dropdown-asset');

    let currentMaintenancesOnPage = [];
    let loadedAssets = []; 
    let currentPage = 1;
    const itemsPerPage = 10;
    let searchTimeout;

    function loadMaintenances(page = 1) {
        currentPage = page;
        const container = document.getElementById('table-container');
        container.innerHTML = '<div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Loading maintenance records...</p></div>';

        const search = encodeURIComponent(document.getElementById('live-search').value);
        const type = encodeURIComponent(document.getElementById('type-filter').value);
        const status = encodeURIComponent(document.getElementById('status-filter').value);

        const url = `maintenance.php?ajax=get_maintenances&page=${page}&limit=${itemsPerPage}&search=${search}&type=${type}&status=${status}&_t=` + new Date().getTime();

        fetch(url)
            .then(res => res.json())
            .then(data => { 
                if (data.success) {
                    currentMaintenancesOnPage = data.data;
                    renderTable(currentMaintenancesOnPage); 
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

    function applyFilters() { loadMaintenances(1); }
    function renderPage(page) { loadMaintenances(page); }

    document.getElementById('live-search').addEventListener('input', () => {
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(applyFilters, 400);
    });
    document.getElementById('type-filter').addEventListener('change', applyFilters);
    document.getElementById('status-filter').addEventListener('change', applyFilters);
    
    // Updated loadDropdowns to accept isEdit flag
    function loadDropdowns(isEdit = false, callback = null) {
        fetch('maintenance.php?ajax=get_dropdowns')
            .then(res => res.json())
            .then(data => {
                let html = '';
                loadedAssets = data.assets; 
                data.assets.forEach(a => { 
                    // Dynamic Validation: If creating a NEW record, hide assets that cannot be maintained
                    if (!isEdit && (a.Status === 'Retired' || a.Status === 'Under Maintenance')) {
                        return; 
                    }
                    html += `<div class='custom-option' data-value='${a.AssetID}'>${escapeHtml(a.AssetTag)} - ${escapeHtml(a.AssetName)} (${escapeHtml(a.Status)})</div>`;
                });
                document.getElementById('asset_list_container').innerHTML = html;
                attachOptionEvents('asset_list_container', 'asset_id_hidden', 'asset_search_input');
                
                if (callback) callback();
            });
    }

    function updateAssetPreview() {
        const assetId = document.getElementById('asset_id_hidden').value;
        const ownerInfo = document.getElementById('asset_owner_info');
        const ownerName = document.getElementById('asset_owner_name');
        const ownerDept = document.getElementById('asset_owner_dept');
        const imgEl = document.getElementById('asset_preview_img');
        const iconEl = document.getElementById('asset_preview_icon');
        
        if(!assetId) {
            ownerInfo.style.display = 'none';
            imgEl.style.display = 'none';
            iconEl.style.display = 'block';
            return;
        }

        const asset = loadedAssets.find(a => a.AssetID == assetId);
        if(asset) {
            ownerName.innerHTML = asset.OwnerName ? escapeHtml(asset.OwnerName) : '<span style="font-weight:400;font-style:italic;">Unassigned</span>';
            ownerDept.textContent = asset.OwnerLocation || 'N/A';
            ownerInfo.style.display = 'block';

            let photo = asset.AssetPhoto || asset.ImagePath;
            if(photo && photo.trim() !== '') {
                imgEl.src = photo;
                imgEl.style.display = 'block';
                iconEl.style.display = 'none';
            } else {
                imgEl.style.display = 'none';
                iconEl.style.display = 'block';
            }
        }
    }

    function renderTable(maintenances) {
        const container = document.getElementById('table-container');
        if (!maintenances || !maintenances.length) {
            container.innerHTML = `<div style="text-align: center; padding: 5rem 2rem;"><i class="fas fa-clipboard-check" style="font-size: 3.5rem; color: #cbd5e1; margin-bottom: 1.5rem;"></i><h3 style="color: var(--text-primary); font-size: 1.25rem;">No records found</h3></div>`;
            return;
        }
        
        let html = `<table><thead><tr><th>Record ID & Date</th><th>Asset & Owner</th><th>Issue Summary & Financials</th><th>Type & Tech</th><th>Status</th><th>Actions</th></tr></thead><tbody>`;
            
        maintenances.forEach(m => {
            let statusClass = `status-${m.Status.toLowerCase().replace(' ', '-')}`;
            let descDisplay = m.Description ? (m.Description.length > 35 ? escapeHtml(m.Description.substring(0, 35)) + '...' : escapeHtml(m.Description)) : '<span style="color:#cbd5e1;font-style:italic;">No summary provided</span>';
            let dateFormatted = new Date(m.MaintenanceDate).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
            
            let reqLink = m.RequestID ? `<div style="font-size:0.75rem; color: var(--brand-blue); margin-top: 4px; font-weight:600;"><i class="fas fa-link"></i> Linked: #REQ-${m.RequestID}</div>` : '';
            let costDisplay = parseFloat(m.Cost) > 0 ? `<div style="font-size:0.8rem; color: var(--text-primary); margin-top: 4px; font-weight: 600;">Cost: ₱${parseFloat(m.Cost).toLocaleString('en-US',{minimumFractionDigits:2})}</div>` : '';

            let editBtn = '';
            let deleteBtn = '';

            if (m.Status === 'Completed' || m.Status === 'Retired') {
                editBtn = `<button type="button" class="btn-icon" style="opacity:0.4; cursor:not-allowed;" data-tooltip="${m.Status} records cannot be edited"><i class="fas fa-pen"></i></button>`;
                deleteBtn = `<button type="button" class="btn-icon" style="opacity:0.4; cursor:not-allowed;" data-tooltip="${m.Status} records are permanently archived"><i class="fas fa-lock"></i></button>`;
            } else {
                editBtn = `<button type="button" onclick="openEditModal(${m.MaintenanceID})" class="btn-icon edit-btn" data-tooltip="Update Record"><i class="fas fa-pen"></i></button>`;
                if (m.RequestID) {
                    deleteBtn = `<button type="button" onclick="Swal.fire('Locked', 'This maintenance record is officially linked to Request #REQ-${m.RequestID} and cannot be deleted.', 'error')" class="btn-icon" style="opacity:0.4; cursor:not-allowed;" data-tooltip="Locked by Linked Request"><i class="fas fa-lock"></i></button>`;
                } else {
                    deleteBtn = `<button type="button" onclick="deleteMaintenance(${m.MaintenanceID})" class="btn-icon delete-btn" data-tooltip="Delete Log"><i class="fas fa-trash"></i></button>`;
                }
            }

            html += `
                <tr class="maint-row">
                    <td>
                        <div style="font-weight: 700; color: var(--brand-blue);">#MNT-${m.MaintenanceID}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 2px;">${dateFormatted}</div>
                    </td>
                    <td>
                        <div style="font-weight: 600; font-family: monospace; color: var(--brand-blue);">${escapeHtml(m.AssetTag)}</div>
                        <div style="font-size: 0.85rem; font-weight: 500; color: var(--text-primary); margin-top: 2px;">${escapeHtml(m.AssetName)}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 2px;"><i class="fas fa-user" style="font-size: 0.75rem;"></i> ${escapeHtml(m.OwnerName || 'Unassigned')}</div>
                    </td>
                    <td>
                        <div style="font-size: 0.9rem; font-weight:500; color: var(--text-primary);" title="${escapeHtml(m.Description || '')}">${descDisplay}</div>
                        ${costDisplay}
                        ${reqLink}
                    </td>
                    <td>
                        <div style="font-weight: 600; color: var(--text-primary);">${escapeHtml(m.MaintenanceType)}</div>
                        <div style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 2px;"><i class="fas fa-user-cog" style="font-size: 0.75rem;"></i> ${escapeHtml(m.PerformedBy) || 'Internal Tech'}</div>
                    </td>
                    <td><span class="badge ${statusClass}">${escapeHtml(m.Status)}</span></td>
                    <td class="action-icons" style="white-space:nowrap;">
                        <button type="button" onclick="viewMaintenance(${m.MaintenanceID})" class="btn-icon" data-tooltip="View Details"><i class="fas fa-eye"></i></button>
                        ${editBtn}
                        ${deleteBtn}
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
    
    // Updated openAddModal to pass isEdit = false
    function openAddModal(prefillAssetId = null) {
        document.getElementById('maintForm').reset();
        document.getElementById('maintenance_id').value = '';
        
        document.getElementById('asset_id_hidden').value = '';
        document.getElementById('asset_search_input').value = '';
        document.getElementById('asset_owner_info').style.display = 'none';
        document.getElementById('asset_preview_img').style.display = 'none';
        document.getElementById('asset_preview_icon').style.display = 'block';
        
        document.getElementById('maint_date').value = new Date().toISOString().split("T")[0];
        document.getElementById('modal-title').innerText = 'Log Maintenance';
        document.getElementById('submit-btn').innerHTML = '<i class="fas fa-plus"></i> Create Record';
        
        document.getElementById('form-loader').style.display = 'flex';
        document.getElementById('maintModal').style.display = 'flex';
        
        loadDropdowns(false, () => {
            document.getElementById('form-loader').style.display = 'none';
            if (prefillAssetId) {
                const hiddenInput = document.getElementById('asset_id_hidden');
                const searchInput = document.getElementById('asset_search_input');
                hiddenInput.value = prefillAssetId;
                
                const options = document.querySelectorAll('#asset_list_container .custom-option');
                options.forEach(opt => {
                    if (opt.getAttribute('data-value') == prefillAssetId) {
                        searchInput.value = opt.textContent;
                    }
                });
                updateAssetPreview();
            }
        });
    }

    // Updated openEditModal to pass isEdit = true (so 'Under Maintenance' assets stay visible)
    function openEditModal(id) {
        document.getElementById('maintForm').reset();
        document.getElementById('modal-title').innerText = 'Update Record';
        document.getElementById('submit-btn').innerHTML = '<i class="fas fa-check"></i> Update & Resolve';
        document.getElementById('form-loader').style.display = 'flex';
        document.getElementById('maintModal').style.display = 'flex';

        loadDropdowns(true, () => {
            const formData = new FormData();
            formData.append('action', 'get_maintenance');
            formData.append('maintenance_id', id);

            fetch('maintenance.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(response => {
                if (response.success) {
                    const r = response.data;
                    document.getElementById('maintenance_id').value = r.MaintenanceID;
                    
                    document.getElementById('asset_id_hidden').value = r.AssetID;
                    document.getElementById('asset_search_input').value = r.AssetTag + ' - ' + r.AssetName;

                    document.getElementById('maint_status').value = r.Status;
                    document.getElementById('maint_type').value = r.MaintenanceType;
                    document.getElementById('maint_date').value = r.MaintenanceDate;
                    document.getElementById('next_date').value = r.NextMaintenanceDate || '';
                    document.getElementById('maint_tech').value = r.PerformedBy;
                    document.getElementById('maint_cost').value = r.Cost > 0 ? parseFloat(r.Cost).toFixed(2) : '';
                    document.getElementById('maint_desc').value = r.Description;
                    document.getElementById('maint_notes').value = r.Notes;

                    updateAssetPreview(); 
                    document.getElementById('form-loader').style.display = 'none';
                } else {
                    closeModal('maintModal');
                    Swal.fire('Error!', response.message, 'error');
                }
            });
        });
    }
    
    function viewMaintenance(id) {
        document.getElementById('viewModal').style.display = 'flex';
        document.getElementById('viewContent').innerHTML = '<div class="loading-container"><div class="spinner"></div></div>';

        const formDataView = new FormData();
        const mainRecord = currentMaintenancesOnPage.find(m => m.MaintenanceID == id);
        if (mainRecord) {
            formDataView.append('action', 'log_view');
            formDataView.append('maintenance_id', id);
            formDataView.append('asset_id', mainRecord.AssetID);
            fetch('maintenance.php', { method: 'POST', body: formDataView });
        }

        const formData = new FormData();
        formData.append('action', 'get_maintenance');
        formData.append('maintenance_id', id);

        fetch('maintenance.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let r = response.data;
                let history = response.history;

                let statusClass = `status-${r.Status.toLowerCase().replace(' ', '-')}`;
                
                let imageHtml = `<div class="asset-image-placeholder"><i class="fas fa-tools"></i></div>`;
                let photoPath = r.AssetPhoto || r.ImagePath; 
                
                if (photoPath && photoPath.trim() !== '') {
                    imageHtml = `<img src="${escapeHtml(photoPath)}" onerror="this.onerror=null; this.parentNode.innerHTML='<div class=\\'asset-image-placeholder\\'><i class=\\'fas fa-tools\\'></i></div>';">`;
                }

                let reqHtml = r.RequestID ? `<div class="view-row" style="margin-top:0.5rem;"><div class="view-label">Linked Request</div><div class="view-value" style="color:var(--brand-blue); font-weight:600;"><i class="fas fa-link"></i> #REQ-${r.RequestID}</div></div>` : '';
                let nextMaintHtml = r.NextMaintenanceDate ? `<div class="view-row"><div class="view-label">Next Scheduled Date</div><div class="view-value" style="color:var(--brand-blue); font-weight:600;">${new Date(r.NextMaintenanceDate).toLocaleDateString()}</div></div>` : '';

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
                                    <div style="font-weight: 700; color: var(--brand-blue); font-size: 1.2rem;">#MNT-${r.MaintenanceID}</div>
                                    <div style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">Service Date: ${new Date(r.MaintenanceDate).toLocaleDateString()}</div>
                                </div>
                                <span class="badge" style="font-size:0.8rem; background: var(--bg-color); color: var(--text-primary); border: 1px solid var(--border-color);">${escapeHtml(r.MaintenanceType)}</span>
                            </div>

                            <div class="view-grid" style="grid-template-columns: 1fr 1fr; gap: 1rem;">
                                <div class="view-row" style="grid-column: 1 / -1;"><div class="view-label">Target Asset</div><div class="view-value" style="font-weight:700; font-family: monospace; color:var(--brand-blue); font-size: 1.1rem;">${escapeHtml(r.AssetTag)} - <span style="font-family: 'Inter', sans-serif; font-weight: 500; color: var(--text-primary);">${escapeHtml(r.AssetName)}</span></div></div>
                                
                                <div class="view-row"><div class="view-label">Current Owner</div><div class="view-value"><i class="fas fa-user" style="color:var(--brand-blue); margin-right:4px;"></i>${escapeHtml(r.OwnerName || 'Unassigned')}</div></div>
                                <div class="view-row"><div class="view-label">Technician / Vendor</div><div class="view-value"><i class="fas fa-user-cog" style="color:var(--text-secondary); margin-right:4px;"></i>${escapeHtml(r.PerformedBy || 'Internal')}</div></div>
                                
                                <div class="view-row"><div class="view-label">Total Service Cost</div><div class="view-value" style="font-weight:600; color:var(--text-primary);">₱${parseFloat(r.Cost||0).toLocaleString('en-US',{minimumFractionDigits:2})}</div></div>
                                ${nextMaintHtml}
                                
                                ${reqHtml}
                            </div>
                        </div>
                    </div>
                    
                    <div class="form-section" style="padding: 1.5rem; margin-bottom: 0;">
                        <div class="form-section-title" style="color:var(--danger);"><i class="fas fa-clipboard-list" style="margin-right:4px;"></i> Initial Issue / Summary</div>
                        <div class="view-value" style="font-weight:500; margin-bottom: 1.5rem; font-size: 0.95rem; color: var(--text-primary);">${escapeHtml(r.Description) || '-'}</div>
                        
                        <div class="form-section-title" style="color:var(--brand-blue);"><i class="fas fa-check-circle" style="margin-right:4px;"></i> Resolution & Actions Taken</div>
                        <div class="view-value" style="background:#f8fafc; padding:1.25rem; border-radius:0.75rem; border:1px solid var(--border-color); white-space: pre-wrap; font-size: 0.95rem; color: var(--text-secondary); line-height: 1.5;">${escapeHtml(r.Notes) || 'No resolution notes provided.'}</div>
                    </div>
                `;
                
                if (history && history.length > 0) {
                    html += `
                    <div class="form-section" style="margin-top: 1rem; padding: 1.5rem; margin-bottom: 0;">
                        <div class="form-section-title" style="color:var(--purple);"><i class="fas fa-history" style="margin-right:4px;"></i> Asset Maintenance History</div>
                        <div class="history-scroll" style="max-height: 250px; overflow-y: auto; padding-right: 0.5rem;">`;
                    
                    history.forEach(h => {
                        let hStatusClass = `status-${h.Status.toLowerCase().replace(' ', '-')}`;
                        let isCurrent = h.MaintenanceID == id ? '<span class="badge" style="background:var(--brand-blue-light); color:var(--brand-blue); border:none; margin-left:8px; font-size:0.65rem; padding: 0.2rem 0.5rem;">CURRENT RECORD</span>' : '';
                        html += `
                            <div style="background: #ffffff; border: 1px solid var(--border-color); border-radius: 0.75rem; padding: 1rem; margin-bottom: 0.75rem; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 1px 2px rgba(0,0,0,0.02);">
                                <div>
                                    <div style="font-weight: 700; color: var(--text-primary); font-size: 0.95rem;">#MNT-${h.MaintenanceID} - ${escapeHtml(h.MaintenanceType)} ${isCurrent}</div>
                                    <div style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">${new Date(h.MaintenanceDate).toLocaleDateString()} &bull; ${escapeHtml(h.Description || 'No description')}</div>
                                </div>
                                <div style="text-align: right;">
                                    <span class="badge ${hStatusClass}">${escapeHtml(h.Status)}</span>
                                </div>
                            </div>
                        `;
                    });
                    html += `</div></div>`;
                }

                document.getElementById('viewContent').innerHTML = html;
            } else {
                closeModal('viewModal');
                Swal.fire('Error!', response.message, 'error');
            }
        });
    }

    function deleteMaintenance(id) {
        Swal.fire({
            title: 'Delete Record?',
            text: `Are you sure you want to permanently delete this maintenance log?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Yes, Delete'
        }).then((result) => {
            if (result.isConfirmed) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('maintenance_id', id);

                fetch('maintenance.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(response => {
                    if (response.success) { Swal.fire({title:'Deleted!', text:response.message, icon:'success', confirmButtonColor:'#0ea5e9'}); loadMaintenances(currentPage); } 
                    else { Swal.fire('Error!', response.message, 'error'); }
                });
            }
        });
    }
    
    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    
    document.getElementById('maintForm').addEventListener('submit', function(e) {
        e.preventDefault();
        
        if (!document.getElementById('asset_id_hidden').value) {
            Swal.fire('Error', 'Please select a valid Asset from the dropdown list.', 'error');
            return;
        }

        const status = document.getElementById('maint_status').value;
        const formData = new FormData(this);

        if (status === 'Retired') {
            Swal.fire({
                title: "Retire Asset & Lock Record?",
                text: "Setting this status to 'Retired' will permanently archive this record. The asset will be marked as Retired, and its current owner will be unassigned. This action cannot be undone.",
                icon: "warning",
                showCancelButton: true,
                confirmButtonText: "Yes, Retire Asset",
                cancelButtonText: "Cancel",
                confirmButtonColor: "#dc2626",
                cancelButtonColor: "#64748b",
            }).then((result) => {
                if (result.isConfirmed) {
                    submitMaintForm(formData);
                }
            });
        } else {
            submitMaintForm(formData);
        }
    });

    function submitMaintForm(formData) {
        const btn = document.getElementById('submit-btn');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
        btn.disabled = true;

        fetch('maintenance.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Success!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                closeModal('maintModal'); 
                loadMaintenances(currentPage);
                window.history.replaceState({}, document.title, window.location.pathname);
            } else { 
                Swal.fire('Warning!', response.message, 'warning'); 
            }
        })
        .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
    }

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
        
        loadMaintenances(1);

        if (urlParams.get('auto_maint') === 'true') {
            const assetId = urlParams.get('asset_id');
            if (assetId) { openAddModal(assetId); } else { openAddModal(); }
        }
    });
</script>
</body>
</html>