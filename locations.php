<?php
// locations.php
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
    
    // For locations, we don't have an AssetID, so we pass NULL to avoid Foreign Key errors
    $asset_id_val = (!empty($asset_id) && $asset_id > 0) ? (int)$asset_id : null;
    
    $log_stmt = $conn->prepare("INSERT INTO AssetAuditLog (AssetID, Action, ChangedBy, IPAddress, UserAgent, Notes) VALUES (?, ?, ?, ?, ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param("isisss", $asset_id_val, $action, $user_id_int, $ip, $user_agent, $notes);
        $log_stmt->execute();
        $log_stmt->close();
    }
}

// Handle AJAX requests
if (isset($_GET['ajax'])) {
    
    if ($_GET['ajax'] == 'get_locations') {
        $result = $conn->query("
            SELECT l.*, 
                   (SELECT COUNT(*) FROM Assets a WHERE a.LocationID = l.LocationID AND a.IsActive = 1) as AssetCount
            FROM AssetLocations l
            WHERE l.IsActive = 1
            ORDER BY l.LocationName
        ");
        
        $locations = [];
        while ($row = $result->fetch_assoc()) {
            $locations[] = $row;
        }
        header('Content-Type: application/json');
        echo json_encode($locations);
        exit();
    }
    
}

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    // 1. ADD LOCATION
    if ($action == 'add') {
        $location_name = trim($_POST['location_name']);
        $location_type = $_POST['location_type'] ?? 'Branch';
        $building = trim($_POST['building'] ?? '');
        $floor = trim($_POST['floor'] ?? '');
        $room = trim($_POST['room'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $manager_name = trim($_POST['manager_name'] ?? '');
        $manager_email = trim($_POST['manager_email'] ?? '');
        $phone_number = trim($_POST['phone_number'] ?? '');
        
        $check = $conn->prepare("SELECT LocationID FROM AssetLocations WHERE LocationName = ? AND IsActive = 1");
        $check->bind_param("s", $location_name);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Location name already exists!']);
            exit();
        }
        
        $stmt = $conn->prepare("INSERT INTO AssetLocations (LocationName, LocationType, Building, Floor, Room, Address, ManagerName, ManagerEmail, PhoneNumber, IsActive, CreatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())");
        $stmt->bind_param("sssssssss", $location_name, $location_type, $building, $floor, $room, $address, $manager_name, $manager_email, $phone_number);
        
        if ($stmt->execute()) {
            $new_id = $conn->insert_id;
            
            // Detailed Audit Log
            $log_notes = "Created {$location_type} #{$new_id}: '{$location_name}'. Building: '{$building}', Room: '{$room}', Manager: '{$manager_name}'.";
            recordAuditLog($conn, null, 'CREATE', $user_id, $log_notes);

            echo json_encode(['success' => true, 'message' => 'Location added successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // 2. EDIT LOCATION
    if ($action == 'edit') {
        $location_id = intval($_POST['location_id']);
        $location_name = trim($_POST['location_name']);
        $location_type = $_POST['location_type'] ?? 'Branch';
        $building = trim($_POST['building'] ?? '');
        $floor = trim($_POST['floor'] ?? '');
        $room = trim($_POST['room'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $manager_name = trim($_POST['manager_name'] ?? '');
        $manager_email = trim($_POST['manager_email'] ?? '');
        $phone_number = trim($_POST['phone_number'] ?? '');
        
        // Fetch old data for detailed comparison logging
        $old_stmt = $conn->prepare("SELECT * FROM AssetLocations WHERE LocationID = ?");
        $old_stmt->bind_param("i", $location_id);
        $old_stmt->execute();
        $old_data = $old_stmt->get_result()->fetch_assoc();
        
        $check = $conn->prepare("SELECT LocationID FROM AssetLocations WHERE LocationName = ? AND LocationID != ? AND IsActive = 1");
        $check->bind_param("si", $location_name, $location_id);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Location name already exists!']);
            exit();
        }
        
        if (!empty($manager_email) && !filter_var($manager_email, FILTER_VALIDATE_EMAIL)) {
            echo json_encode(['success' => false, 'message' => 'Invalid email format!']);
            exit();
        }
        
        $stmt = $conn->prepare("UPDATE AssetLocations SET LocationName = ?, LocationType = ?, Building = ?, Floor = ?, Room = ?, Address = ?, ManagerName = ?, ManagerEmail = ?, PhoneNumber = ?, UpdatedAt = NOW() WHERE LocationID = ?");
        $stmt->bind_param("sssssssssi", $location_name, $location_type, $building, $floor, $room, $address, $manager_name, $manager_email, $phone_number, $location_id);
        
        if ($stmt->execute()) {
            
            // Build Detailed Audit Log comparing Old vs New
            $changes = [];
            if ($old_data['LocationName'] !== $location_name) $changes[] = "Name: '{$old_data['LocationName']}' -> '{$location_name}'";
            if (($old_data['LocationType'] ?? '') !== $location_type) $changes[] = "Type: '" . ($old_data['LocationType'] ?? '') . "' -> '{$location_type}'";
            if ($old_data['Building'] !== $building) $changes[] = "Bldg: '{$old_data['Building']}' -> '{$building}'";
            if ($old_data['Floor'] !== $floor) $changes[] = "Floor: '{$old_data['Floor']}' -> '{$floor}'";
            if ($old_data['Room'] !== $room) $changes[] = "Room: '{$old_data['Room']}' -> '{$room}'";
            if ($old_data['ManagerName'] !== $manager_name) $changes[] = "Manager: '{$old_data['ManagerName']}' -> '{$manager_name}'";
            if ($old_data['ManagerEmail'] !== $manager_email) $changes[] = "Email: '{$old_data['ManagerEmail']}' -> '{$manager_email}'";
            if ($old_data['PhoneNumber'] !== $phone_number) $changes[] = "Phone: '{$old_data['PhoneNumber']}' -> '{$phone_number}'";
            
            if (!empty($changes)) {
                $log_notes = "Updated Location #{$location_id}. Changes: " . implode(" | ", $changes);
                recordAuditLog($conn, null, 'UPDATE', $user_id, $log_notes);
            }

            echo json_encode(['success' => true, 'message' => 'Location updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // 3. DELETE LOCATION
    if ($action == 'delete') {
        $location_id = intval($_POST['location_id']);
        
        $check_assets = $conn->prepare("SELECT COUNT(*) as count FROM Assets WHERE LocationID = ? AND IsActive = 1");
        $check_assets->bind_param("i", $location_id);
        $check_assets->execute();
        $asset_result = $check_assets->get_result()->fetch_assoc();
        
        if ($asset_result['count'] > 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete location with ' . $asset_result['count'] . ' active asset(s). Reassign them first.']);
            exit();
        }
        
        // Fetch name for log
        $loc_query = $conn->query("SELECT LocationName FROM AssetLocations WHERE LocationID = $location_id");
        $loc_name = $loc_query->fetch_assoc()['LocationName'] ?? 'Unknown';

        $stmt = $conn->prepare("UPDATE AssetLocations SET IsActive = 0, UpdatedAt = NOW() WHERE LocationID = ?");
        $stmt->bind_param("i", $location_id);
        
        if ($stmt->execute()) {
            recordAuditLog($conn, null, 'DELETE', $user_id, "Deleted Location #{$location_id}: '{$loc_name}'.");
            echo json_encode(['success' => true, 'message' => 'Location deleted successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // 4. GET SINGLE LOCATION DETAILS
    if ($action == 'get_location') {
        $location_id = intval($_POST['location_id']);
        $stmt = $conn->prepare("SELECT * FROM AssetLocations WHERE LocationID = ?");
        $stmt->bind_param("i", $location_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $location = $result->fetch_assoc();
        
        // Log the view action
        if ($location) {
            recordAuditLog($conn, null, 'VIEW', $user_id, "Viewed profile details for Location '{$location['LocationName']}'.");
        }

        echo json_encode(['success' => true, 'data' => $location]);
        exit();
    }

    // 5. GET ASSETS FOR A SPECIFIC LOCATION
    if ($action == 'get_location_assets') {
        $location_id = intval($_POST['location_id']);
        $location_name = $_POST['location_name'] ?? 'Unknown Location';

        $stmt = $conn->prepare("
            SELECT AssetID, AssetTag, AssetName, Status, `Condition` 
            FROM Assets 
            WHERE LocationID = ? AND IsActive = 1
            ORDER BY AssetName ASC
        ");
        $stmt->bind_param("i", $location_id);
        $stmt->execute();
        $assets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        // Log the view action
        recordAuditLog($conn, null, 'VIEW', $user_id, "Viewed the list of assets assigned to Location '{$location_name}'.");

        echo json_encode(['success' => true, 'data' => $assets]);
        exit();
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Location Management - AssetFlow</title>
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

        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; gap: 1rem; align-items: center; justify-content: space-between; flex-wrap: wrap; }
        .search-box { flex: 1; min-width: 250px; position: relative; }
        .search-box i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); }
        .search-box input { width: 100%; padding: 0.75rem 1rem 0.75rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); outline: none; }
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .action-buttons { display: flex; gap: 0.75rem; flex-wrap: wrap; }
        .btn-action { border: none; padding: 0.75rem 1.25rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; font-size: 0.95rem; }
        .btn-add { background: var(--brand-blue); color: white; }
        .btn-add:hover { background: var(--brand-blue-hover); box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }
        .btn-export { background: #10b981; color: white; }
        .btn-export:hover { background: #059669; }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.85rem; text-transform: uppercase; background: #f8fafc; }
        tr.location-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.35rem 0.75rem; border-radius: 2rem; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .badge-count { background: var(--brand-blue-light); color: var(--brand-blue); border: 1px solid #bae6fd; cursor: pointer; transition: 0.2s; }
        .badge-count:hover { background: var(--brand-blue); color: #fff; box-shadow: 0 2px 4px rgba(14, 165, 233, 0.3); transform: translateY(-1px);}
        .badge-zero { background: #f1f5f9; color: var(--text-secondary); border: 1px solid var(--border-color); }
        
        .status-pill { padding: 0.2rem 0.6rem; border-radius: 0.375rem; font-size: 0.7rem; font-weight: 600; text-transform: uppercase; }

        .btn-icon { background: none; border: none; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-size: 1rem; width: 32px; height: 32px; border-radius: 0.375rem; display: inline-flex; align-items: center; justify-content: center; }
        .btn-icon:hover { background: #f1f5f9; color: var(--brand-blue); }
        .btn-icon.delete-btn:hover { background: #fee2e2; color: var(--danger); }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        /* --- FIXED MODAL LAYOUT --- */
        .modal { 
            display: none; position: fixed; z-index: 1000; left: 0; top: 0; 
            width: 100%; height: 100%; background-color: var(--modal-overlay); 
            backdrop-filter: blur(4px); 
            align-items: center; 
            justify-content: center; 
            padding: 1rem; 
        }
        
        .modal-content { 
            background: var(--card-bg); 
            border-radius: 1rem; 
            width: 100%; max-width: 650px; 
            max-height: 90vh; 
            display: flex; flex-direction: column; 
            position: relative; 
            border: 1px solid var(--border-color); 
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); 
            animation: modalPopIn 0.2s ease-out; 
            overflow: hidden; 
        }
        @keyframes modalPopIn { 0% { transform: scale(0.95); opacity: 0; } 100% { transform: scale(1); opacity: 1; } }
        
        .modal-header { 
            padding: 1.25rem 1.5rem; 
            border-bottom: 1px solid var(--border-color); 
            display: flex; justify-content: space-between; align-items: center; 
            background: var(--card-bg); 
            flex-shrink: 0; 
        }
        .modal-header h2 { font-size: 1.25rem; font-weight: 600; color: var(--text-primary); }
        .close-modal { background: #f1f5f9; border: none; color: var(--text-secondary); font-size: 1.2rem; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s;}
        .close-modal:hover { background: #e2e8f0; color: var(--text-primary); }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; }
        .modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; }
        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem; background: #f8fafc; flex-shrink: 0; }

        .form-row { display: grid; gap: 1.25rem; margin-bottom: 1.25rem; }
        .form-row.double { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); }
        .form-row.triple { grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); }
        
        .form-group { display: flex; flex-direction: column; margin-bottom: 1.25rem; }
        .form-group:last-child { margin-bottom: 0; }
        .form-row .form-group { margin-bottom: 0; }
        
        .form-group label { font-size: 0.85rem; font-weight: 600; margin-bottom: 0.5rem; color: var(--text-secondary); }
        .form-group input, .form-group select, .form-group textarea { 
            padding: 0.75rem 1rem; border: 1px solid var(--border-color); 
            border-radius: 0.5rem; font-size: 0.95rem; outline: none; transition: 0.2s;
            background: #fff; color: var(--text-primary); font-family: 'Inter', sans-serif;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); background: #f8fafc; }
        .form-group textarea { resize: vertical; min-height: 80px; }

        .btn-submit, .btn-cancel { border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; font-size: 0.95rem; transition: 0.2s;}
        .btn-submit { background: var(--brand-blue); color: white; }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); }
        .btn-cancel { background: #e2e8f0; color: var(--text-secondary); }
        .btn-cancel:hover { background: #cbd5e1; color: var(--text-primary); }

        .view-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; margin-bottom: 0.5rem; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.8rem; text-transform: uppercase; margin-bottom: 0.25rem; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; word-break: break-word; }
        
        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; align-items: center; justify-content: center; }

        @media (max-width: 768px) { .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-building" style="color: var(--brand-blue);"></i> Locations</h1>
                <p>Manage physical locations and facilities where assets are tracked.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search by name, type, building, floor, room, or manager..." autocomplete="off">
            </div>
            <div class="action-buttons">
                <button class="btn-action btn-export" onclick="exportLocations()"><i class="fas fa-file-csv"></i> Export</button>
                <button class="btn-action btn-add" onclick="openAddModal()"><i class="fas fa-plus"></i> Add Location</button>
            </div>
        </div>

        <div class="table-card">
            <div id="table-container">
                <div class="loading-container"><div class="spinner"></div></div>
            </div>
        </div>
    </div>
</div>

<div id="locationModal" class="modal">
    <div class="modal-content">
        <div id="form-loader" class="modal-loader-overlay" style="display: none;"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2 id="modalTitle">Add Location</h2>
            <button onclick="closeModal('locationModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <form id="locationForm" class="modal-form-wrapper">
            <input type="hidden" id="location_id" name="location_id">
            <input type="hidden" id="action" name="action">
            
            <div class="modal-body">
                <div class="form-row double">
                    <div class="form-group">
                        <label>Location Name *</label>
                        <input type="text" id="location_name" name="location_name" required placeholder="e.g. Main Office - IT Dept">
                    </div>
                    <div class="form-group">
                        <label>Location Type *</label>
                        <select id="location_type" name="location_type" required>
                            <option value="Head Office">Head Office</option>
                            <option value="Satellite Office">Satellite Office</option>
                            <option value="Branch">Branch</option>
                            <option value="Warehouse">Warehouse</option>
                            <option value="Other">Other</option>
                        </select>
                    </div>
                </div>

                <div class="form-row triple">
                    <div class="form-group"><label>Building</label><input type="text" id="building" name="building"></div>
                    <div class="form-group"><label>Floor</label><input type="text" id="floor" name="floor"></div>
                    <div class="form-group"><label>Room</label><input type="text" id="room" name="room"></div>
                </div>

                <div class="form-group">
                    <label>Address</label>
                    <textarea id="address" name="address" rows="2"></textarea>
                </div>

                <div class="form-row double">
                    <div class="form-group"><label>Manager Name</label><input type="text" id="manager_name" name="manager_name"></div>
                    <div class="form-group"><label>Manager Email</label><input type="email" id="manager_email" name="manager_email"></div>
                </div>

                <div class="form-group">
                    <label>Phone Number</label>
                    <input type="text" id="phone_number" name="phone_number">
                </div>
            </div>
            
            <div class="modal-actions">
                <button type="button" onclick="closeModal('locationModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit" id="submit-btn">Save Location</button>
            </div>
        </form>
    </div>
</div>

<div id="viewModal" class="modal">
    <div class="modal-content">
        <div id="view-loader" class="modal-loader-overlay"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2><i class="fas fa-info-circle" style="color: var(--brand-blue); margin-right: 8px;"></i> Location Details</h2>
            <button onclick="closeModal('viewModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <div class="modal-form-wrapper">
            <div class="modal-body">
                <div id="viewContent" style="display: none;"></div>
            </div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('viewModal')" class="btn-cancel">Close</button>
            </div>
        </div>
    </div>
</div>

<div id="assetsModal" class="modal">
    <div class="modal-content" style="max-width: 800px;">
        <div id="assets-loader" class="modal-loader-overlay"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2><i class="fas fa-boxes" style="color: var(--brand-blue); margin-right: 8px;"></i> Assets in <span id="assetsModalLocationName" style="color:var(--text-secondary);"></span></h2>
            <button onclick="closeModal('assetsModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <div class="modal-form-wrapper">
            <div class="modal-body" style="padding: 0;">
                <div id="assetsContent" style="display: none; overflow-x: auto;">
                    </div>
            </div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('assetsModal')" class="btn-cancel">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
    let locationsData = [];
    
    function loadLocations() {
        fetch('locations.php?ajax=get_locations')
            .then(res => res.json())
            .then(data => { locationsData = data; renderTable(data); document.getElementById('live-search').dispatchEvent(new Event('input')); });
    }
    
    function renderTable(locations) {
        const container = document.getElementById('table-container');
        if (!locations.length) {
            container.innerHTML = `<div style="text-align: center; padding: 4rem 2rem;"><i class="fas fa-map-marked-alt" style="font-size: 3rem; color: var(--border-color); margin-bottom: 1rem;"></i><h3 style="color: var(--text-primary);">No locations found</h3></div>`;
            return;
        }
        
        let html = `<table><thead><tr><th style="width: 60px;">ID</th><th>Location / Address</th><th>Building / Room</th><th>Manager Contact</th><th style="text-align: center;">Assets</th><th>Actions</th></tr></thead><tbody>`;
            
        locations.forEach(loc => {
            let assetCount = parseInt(loc.AssetCount) || 0;
            
            // New Interactive Badge
            let assetBadge = assetCount > 0 
                ? `<button onclick="viewLocationAssets(${loc.LocationID}, '${escapeHtml(loc.LocationName)}')" class="badge badge-count" title="View Assigned Assets">${assetCount}</button>` 
                : `<span class="badge badge-zero">0</span>`;
                
            let typeBadge = '';
            let locType = loc.LocationType || 'Branch';
            if(locType === 'Head Office') {
                typeBadge = `<span class="badge" style="background:#f3e8ff; color:#7e22ce; font-size:0.7rem; border:1px solid #d8b4fe;"><i class="fas fa-star" style="margin-right:3px;"></i> Head Office</span>`;
            } else if (locType === 'Satellite Office') {
                typeBadge = `<span class="badge" style="background:#e0f2fe; color:#0369a1; font-size:0.7rem; border:1px solid #bae6fd;"><i class="fas fa-satellite-dish" style="margin-right:3px;"></i> Satellite Office</span>`;
            } else {
                typeBadge = `<span class="badge" style="background:#f1f5f9; color:#475569; font-size:0.7rem; border:1px solid var(--border-color);"><i class="fas fa-building" style="margin-right:3px;"></i> ${escapeHtml(locType)}</span>`;
            }

            let buildingInfo = loc.Building ? `<div style="font-weight: 500; color: var(--text-primary);">${escapeHtml(loc.Building)}</div>` : `<div style="color: var(--text-secondary);">-</div>`;
            let roomInfo = (loc.Floor || loc.Room) ? `<div style="font-size: 0.8rem; color: var(--text-secondary);">${escapeHtml(loc.Floor || '')} ${loc.Floor && loc.Room ? '/' : ''} ${escapeHtml(loc.Room || '')}</div>` : '';
            let managerInfo = loc.ManagerName ? `<div style="font-weight: 500; color: var(--text-primary);">${escapeHtml(loc.ManagerName)}</div>` : `<div style="color: var(--text-secondary);">-</div>`;
            let contactInfo = loc.ManagerEmail ? `<div style="font-size: 0.8rem; color: var(--text-secondary);"><i class="fas fa-envelope"></i> ${escapeHtml(loc.ManagerEmail)}</div>` : '';
            
            html += `
                <tr class="location-row" data-search="${escapeHtml((loc.LocationName + ' ' + locType + ' ' + loc.Building + ' ' + loc.Floor + ' ' + loc.ManagerName).toLowerCase())}">
                    <td style="color: var(--text-secondary); font-size: 0.85rem;">#${loc.LocationID}</td>
                    <td>
                        <div style="font-weight: 600; margin-bottom:4px;">${escapeHtml(loc.LocationName)}</div>
                        <div style="margin-bottom:4px;">${typeBadge}</div>
                        ${loc.Address ? `<div style="font-size: 0.8rem; color: var(--text-secondary); max-width:250px; overflow:hidden; text-overflow:ellipsis;">${escapeHtml(loc.Address)}</div>` : ''}
                    </td>
                    <td>${buildingInfo}${roomInfo}</td>
                    <td>${managerInfo}${contactInfo}</td>
                    <td style="text-align: center;">${assetBadge}</td>
                    <td class="action-icons">
                        <button onclick="viewLocation(${loc.LocationID})" class="btn-icon" title="View Details"><i class="fas fa-eye"></i></button>
                        <button onclick="editLocation(${loc.LocationID})" class="btn-icon" title="Edit Location"><i class="fas fa-edit"></i></button>
                        <button onclick="deleteLocation(${loc.LocationID}, '${escapeHtml(loc.LocationName)}')" class="btn-icon delete-btn" title="Delete Location"><i class="fas fa-trash"></i></button>
                    </td>
                </tr>`;
        });
        html += `</tbody></table><div id="no-results-msg" style="display: none; text-align: center; padding: 3rem; color: var(--text-secondary);">No locations match your search.</div>`;
        container.innerHTML = html;
    }

    document.getElementById('live-search').addEventListener('input', function() {
        const searchInput = this.value.toLowerCase();
        const rows = document.querySelectorAll('.location-row');
        let visibleCount = 0;
        rows.forEach(row => {
            if (row.getAttribute('data-search').includes(searchInput)) { row.style.display = ''; visibleCount++; } 
            else { row.style.display = 'none'; }
        });
        const msg = document.getElementById('no-results-msg');
        if(msg) msg.style.display = (visibleCount === 0 && rows.length > 0) ? 'block' : 'none';
    });
    
    function openAddModal() {
        document.getElementById('modalTitle').innerText = 'Add New Location';
        document.getElementById('locationForm').reset();
        document.getElementById('location_id').value = '';
        document.getElementById('action').value = 'add';
        document.getElementById('location_type').value = 'Branch';
        document.getElementById('form-loader').style.display = 'none';
        document.getElementById('locationModal').style.display = 'flex';
    }
    
    function editLocation(id) {
        document.getElementById('modalTitle').innerText = 'Edit Location';
        document.getElementById('locationForm').reset();
        document.getElementById('action').value = 'edit';
        document.getElementById('form-loader').style.display = 'flex';
        document.getElementById('locationModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_location');
        formData.append('location_id', id);

        fetch('locations.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let l = response.data;
                document.getElementById('location_id').value = l.LocationID;
                document.getElementById('location_name').value = l.LocationName;
                document.getElementById('location_type').value = l.LocationType || 'Branch';
                document.getElementById('building').value = l.Building || '';
                document.getElementById('floor').value = l.Floor || '';
                document.getElementById('room').value = l.Room || '';
                document.getElementById('address').value = l.Address || '';
                document.getElementById('manager_name').value = l.ManagerName || '';
                document.getElementById('manager_email').value = l.ManagerEmail || '';
                document.getElementById('phone_number').value = l.PhoneNumber || '';
                document.getElementById('form-loader').style.display = 'none';
            }
        });
    }

    function viewLocation(id) {
        document.getElementById('viewContent').style.display = 'none';
        document.getElementById('view-loader').style.display = 'flex';
        document.getElementById('viewModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_location');
        formData.append('location_id', id);

        fetch('locations.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let l = response.data;
                let html = `
                    <div class="view-row" style="grid-column: 1 / -1; border-bottom: 1px dashed var(--border-color); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <div class="view-label">Location Name</div>
                        <div class="view-value" style="font-size: 1.2rem; color: var(--brand-blue);">${escapeHtml(l.LocationName)}</div>
                    </div>
                    <div class="view-grid">
                        <div class="view-row"><div class="view-label">Location Type</div><div class="view-value" style="font-weight:600;">${escapeHtml(l.LocationType || 'Branch')}</div></div>
                        <div class="view-row"><div class="view-label">Building</div><div class="view-value">${escapeHtml(l.Building) || '-'}</div></div>
                        <div class="view-row"><div class="view-label">Floor & Room</div><div class="view-value">${escapeHtml(l.Floor) || '-'} / ${escapeHtml(l.Room) || '-'}</div></div>
                        <div class="view-row"><div class="view-label">Manager Name</div><div class="view-value">${escapeHtml(l.ManagerName) || '-'}</div></div>
                        <div class="view-row"><div class="view-label">Manager Email</div><div class="view-value">${escapeHtml(l.ManagerEmail) || '-'}</div></div>
                        <div class="view-row"><div class="view-label">Phone Number</div><div class="view-value">${escapeHtml(l.PhoneNumber) || '-'}</div></div>
                        <div class="view-row" style="grid-column: 1 / -1;"><div class="view-label">Full Address</div><div class="view-value">${escapeHtml(l.Address) || '-'}</div></div>
                    </div>`;
                document.getElementById('viewContent').innerHTML = html;
                document.getElementById('view-loader').style.display = 'none';
                document.getElementById('viewContent').style.display = 'block';
            }
        });
    }

    function viewLocationAssets(id, locationName) {
        document.getElementById('assetsModalLocationName').innerText = locationName;
        document.getElementById('assetsContent').style.display = 'none';
        document.getElementById('assets-loader').style.display = 'flex';
        document.getElementById('assetsModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_location_assets');
        formData.append('location_id', id);
        formData.append('location_name', locationName);

        fetch('locations.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let assets = response.data;
                let html = `<table style="width: 100%; border-collapse: collapse; margin: 0;">
                                <thead>
                                    <tr>
                                        <th style="background:#f8fafc; border-top: none;">Asset Tag</th>
                                        <th style="background:#f8fafc; border-top: none;">Name</th>
                                        <th style="background:#f8fafc; border-top: none;">Status</th>
                                        <th style="background:#f8fafc; border-top: none;">Condition</th>
                                    </tr>
                                </thead>
                                <tbody>`;
                
                if (assets.length === 0) {
                    html += `<tr><td colspan="4" style="text-align: center; color: var(--text-secondary); padding: 2rem;">No active assets currently assigned here.</td></tr>`;
                } else {
                    assets.forEach(a => {
                        let statusColor = a.Status === 'Available' ? '#10b981' : (a.Status === 'Assigned' ? '#0ea5e9' : '#f59e0b');
                        html += `
                            <tr>
                                <td><div style="font-family: monospace; font-weight: 700; color: var(--brand-blue);">${escapeHtml(a.AssetTag)}</div></td>
                                <td><div style="font-weight: 500;">${escapeHtml(a.AssetName)}</div></td>
                                <td><span class="status-pill" style="border: 1px solid ${statusColor}; color: ${statusColor}; background: ${statusColor}15;">${escapeHtml(a.Status)}</span></td>
                                <td><div style="font-size: 0.85rem; color: var(--text-secondary);">${escapeHtml(a.Condition)}</div></td>
                            </tr>
                        `;
                    });
                }
                html += `</tbody></table>`;
                
                document.getElementById('assetsContent').innerHTML = html;
                document.getElementById('assets-loader').style.display = 'none';
                document.getElementById('assetsContent').style.display = 'block';
            } else {
                closeModal('assetsModal');
                Swal.fire('Error', 'Failed to load assets.', 'error');
            }
        });
    }
    
    function deleteLocation(id, name) {
        Swal.fire({
            title: 'Delete Location?',
            html: `Are you sure you want to delete <strong>"${name}"</strong>?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Delete'
        }).then((result) => {
            if (result.isConfirmed) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('location_id', id);

                fetch('locations.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(response => {
                    if (response.success) { Swal.fire('Deleted!', response.message, 'success'); loadLocations(); } 
                    else { Swal.fire('Error!', response.message, 'error'); }
                });
            }
        });
    }
    
    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    
    document.getElementById('locationForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('submit-btn');
        const origText = btn.innerText;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
        btn.disabled = true;

        fetch('locations.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Success!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                closeModal('locationModal'); loadLocations();
            } else { Swal.fire('Error!', response.message, 'error'); }
        })
        .finally(() => { btn.innerText = origText; btn.disabled = false; });
    });

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
    
    window.onclick = function(event) { if (event.target.classList.contains('modal')) event.target.style.display = 'none'; }
    document.addEventListener('DOMContentLoaded', loadLocations);
</script>
</body>
</html>