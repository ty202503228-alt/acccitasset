<?php
// suppliers.php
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
    
    // For suppliers, we don't have an AssetID, so we pass NULL to avoid Foreign Key errors
    $asset_id_val = (!empty($asset_id) && $asset_id > 0) ? (int)$asset_id : null;
    
    $log_stmt = $conn->prepare("INSERT INTO AssetAuditLog (AssetID, Action, ChangedBy, IPAddress, UserAgent, Notes) VALUES (?, ?, ?, ?, ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param("isisss", $asset_id_val, $action, $user_id_int, $ip, $user_agent, $notes);
        $log_stmt->execute();
        $log_stmt->close();
    }
}

// Handle AJAX requests
if (isset($_GET['ajax']) && $_GET['ajax'] == 'get_suppliers') {
    $result = $conn->query("
        SELECT s.*, 
               (SELECT COUNT(*) FROM Assets a WHERE a.SupplierID = s.SupplierID AND a.IsActive = 1) as AssetCount
        FROM AssetSuppliers s
        WHERE s.IsActive = 1
        ORDER BY s.SupplierName
    ");
    
    $suppliers = [];
    while ($row = $result->fetch_assoc()) {
        $suppliers[] = $row;
    }
    header('Content-Type: application/json');
    echo json_encode($suppliers);
    exit();
}

// Handle POST requests
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    // 1. ADD SUPPLIER
    if ($action == 'add') {
        $supplier_name = trim($_POST['supplier_name']);
        $contact_person = trim($_POST['contact_person'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $mobile = trim($_POST['mobile'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $tax_id = trim($_POST['tax_id'] ?? '');
        $website = trim($_POST['website'] ?? '');
        $payment_terms = trim($_POST['payment_terms'] ?? '');
        
        $check = $conn->prepare("SELECT SupplierID FROM AssetSuppliers WHERE SupplierName = ? AND IsActive = 1");
        $check->bind_param("s", $supplier_name);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Supplier name already exists!']);
            exit();
        }
        
        if (!empty($email)) {
            $check_email = $conn->prepare("SELECT SupplierID FROM AssetSuppliers WHERE Email = ? AND IsActive = 1");
            $check_email->bind_param("s", $email);
            $check_email->execute();
            if ($check_email->get_result()->num_rows > 0) {
                echo json_encode(['success' => false, 'message' => 'Email already exists!']);
                exit();
            }
        }
        
        $stmt = $conn->prepare("INSERT INTO AssetSuppliers (SupplierName, ContactPerson, Email, Phone, Mobile, Address, TaxID, Website, PaymentTerms, IsActive, CreatedAt) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())");
        $stmt->bind_param("sssssssss", $supplier_name, $contact_person, $email, $phone, $mobile, $address, $tax_id, $website, $payment_terms);
        
        if ($stmt->execute()) {
            $new_id = $conn->insert_id;
            
            // Detailed Audit Log
            $log_notes = "Created Supplier #{$new_id}: '{$supplier_name}'. Contact: '{$contact_person}', Email: '{$email}'.";
            recordAuditLog($conn, null, 'CREATE', $user_id, $log_notes);

            echo json_encode(['success' => true, 'message' => 'Supplier added successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // 2. EDIT SUPPLIER
    if ($action == 'edit') {
        $supplier_id = intval($_POST['supplier_id']);
        $supplier_name = trim($_POST['supplier_name']);
        $contact_person = trim($_POST['contact_person'] ?? '');
        $email = trim($_POST['email'] ?? '');
        $phone = trim($_POST['phone'] ?? '');
        $mobile = trim($_POST['mobile'] ?? '');
        $address = trim($_POST['address'] ?? '');
        $tax_id = trim($_POST['tax_id'] ?? '');
        $website = trim($_POST['website'] ?? '');
        $payment_terms = trim($_POST['payment_terms'] ?? '');
        
        // Fetch old data for detailed comparison logging
        $old_stmt = $conn->prepare("SELECT * FROM AssetSuppliers WHERE SupplierID = ?");
        $old_stmt->bind_param("i", $supplier_id);
        $old_stmt->execute();
        $old_data = $old_stmt->get_result()->fetch_assoc();

        $check = $conn->prepare("SELECT SupplierID FROM AssetSuppliers WHERE SupplierName = ? AND SupplierID != ? AND IsActive = 1");
        $check->bind_param("si", $supplier_name, $supplier_id);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Supplier name already exists!']);
            exit();
        }
        
        if (!empty($email)) {
            $check_email = $conn->prepare("SELECT SupplierID FROM AssetSuppliers WHERE Email = ? AND SupplierID != ? AND IsActive = 1");
            $check_email->bind_param("si", $email, $supplier_id);
            $check_email->execute();
            if ($check_email->get_result()->num_rows > 0) {
                echo json_encode(['success' => false, 'message' => 'Email already exists!']);
                exit();
            }
        }
        
        $stmt = $conn->prepare("UPDATE AssetSuppliers SET SupplierName = ?, ContactPerson = ?, Email = ?, Phone = ?, Mobile = ?, Address = ?, TaxID = ?, Website = ?, PaymentTerms = ?, UpdatedAt = NOW() WHERE SupplierID = ?");
        $stmt->bind_param("sssssssssi", $supplier_name, $contact_person, $email, $phone, $mobile, $address, $tax_id, $website, $payment_terms, $supplier_id);
        
        if ($stmt->execute()) {
            
            // Build Detailed Audit Log comparing Old vs New
            $changes = [];
            if ($old_data['SupplierName'] !== $supplier_name) $changes[] = "Name: '{$old_data['SupplierName']}' -> '{$supplier_name}'";
            if ($old_data['ContactPerson'] !== $contact_person) $changes[] = "Contact: '{$old_data['ContactPerson']}' -> '{$contact_person}'";
            if ($old_data['Email'] !== $email) $changes[] = "Email: '{$old_data['Email']}' -> '{$email}'";
            if ($old_data['Phone'] !== $phone) $changes[] = "Phone: '{$old_data['Phone']}' -> '{$phone}'";
            if ($old_data['Mobile'] !== $mobile) $changes[] = "Mobile: '{$old_data['Mobile']}' -> '{$mobile}'";
            
            if (!empty($changes)) {
                $log_notes = "Updated Supplier #{$supplier_id}. Changes: " . implode(" | ", $changes);
                recordAuditLog($conn, null, 'UPDATE', $user_id, $log_notes);
            }

            echo json_encode(['success' => true, 'message' => 'Supplier updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // 3. DELETE SUPPLIER
    if ($action == 'delete') {
        $supplier_id = intval($_POST['supplier_id']);
        
        $check_assets = $conn->prepare("SELECT COUNT(*) as count FROM Assets WHERE SupplierID = ? AND IsActive = 1");
        $check_assets->bind_param("i", $supplier_id);
        $check_assets->execute();
        $asset_result = $check_assets->get_result()->fetch_assoc();
        
        if ($asset_result['count'] > 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete supplier with ' . $asset_result['count'] . ' active asset(s). Reassign them first.']);
            exit();
        }
        
        // Fetch name for log
        $sup_query = $conn->query("SELECT SupplierName FROM AssetSuppliers WHERE SupplierID = $supplier_id");
        $sup_name = $sup_query->fetch_assoc()['SupplierName'] ?? 'Unknown';

        $stmt = $conn->prepare("UPDATE AssetSuppliers SET IsActive = 0, UpdatedAt = NOW() WHERE SupplierID = ?");
        $stmt->bind_param("i", $supplier_id);
        
        if ($stmt->execute()) {
            recordAuditLog($conn, null, 'DELETE', $user_id, "Deleted Supplier #{$supplier_id}: '{$sup_name}'.");
            echo json_encode(['success' => true, 'message' => 'Supplier deleted successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // 4. GET SINGLE SUPPLIER
    if ($action == 'get_supplier') {
        $supplier_id = intval($_POST['supplier_id']);
        $stmt = $conn->prepare("SELECT * FROM AssetSuppliers WHERE SupplierID = ?");
        $stmt->bind_param("i", $supplier_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $supplier = $result->fetch_assoc();
        
        // Log the view action
        if ($supplier) {
            recordAuditLog($conn, null, 'VIEW', $user_id, "Viewed profile details for Supplier '{$supplier['SupplierName']}'.");
        }

        echo json_encode(['success' => true, 'data' => $supplier]);
        exit();
    }

    // 5. GET ASSETS FOR A SPECIFIC SUPPLIER
    if ($action == 'get_supplier_assets') {
        $supplier_id = intval($_POST['supplier_id']);
        $supplier_name = $_POST['supplier_name'] ?? 'Unknown Supplier';

        $stmt = $conn->prepare("
            SELECT AssetID, AssetTag, AssetName, Status, `Condition` 
            FROM Assets 
            WHERE SupplierID = ? AND IsActive = 1
            ORDER BY AssetName ASC
        ");
        $stmt->bind_param("i", $supplier_id);
        $stmt->execute();
        $assets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        // Log the view action
        recordAuditLog($conn, null, 'VIEW', $user_id, "Viewed the list of assets procured from Supplier '{$supplier_name}'.");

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
    <title>Supplier Management - AssetFlow</title>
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
        tr.supplier-row:hover { background-color: #f8fafc; }
        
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
        .modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; position: relative;}
        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem; background: #f8fafc; flex-shrink: 0; }

        .form-row { display: grid; gap: 1.25rem; margin-bottom: 1.25rem; }
        .form-row.double { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); }
        
        .form-group { display: flex; flex-direction: column; margin-bottom: 1.25rem; }
        .form-group:last-child { margin-bottom: 0; }
        .form-row .form-group { margin-bottom: 0; }
        
        .form-group label { font-size: 0.85rem; font-weight: 600; margin-bottom: 0.5rem; color: var(--text-secondary); }
        .form-group input, .form-group textarea { 
            padding: 0.75rem 1rem; border: 1px solid var(--border-color); 
            border-radius: 0.5rem; font-size: 0.95rem; outline: none; transition: 0.2s;
            background: #fff; color: var(--text-primary);
        }
        .form-group input:focus, .form-group textarea:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); background: #f8fafc; }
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
                <h1><i class="fas fa-truck" style="color: var(--brand-blue);"></i> Suppliers</h1>
                <p>Manage procurement sources, contacts, and vendor details.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search by name, contact, email, or phone..." autocomplete="off">
            </div>
            <div class="action-buttons">
                <button class="btn-action btn-export" onclick="exportSuppliers()"><i class="fas fa-file-csv"></i> Export</button>
                <button class="btn-action btn-add" onclick="openAddModal()"><i class="fas fa-plus"></i> Add Supplier</button>
            </div>
        </div>

        <div class="table-card">
            <div id="table-container">
                <div class="loading-container"><div class="spinner"></div></div>
            </div>
        </div>
    </div>
</div>

<div id="supplierModal" class="modal">
    <div class="modal-content">
        <div id="form-loader" class="modal-loader-overlay" style="display: none;"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2 id="modalTitle">Add Supplier</h2>
            <button onclick="closeModal('supplierModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <form id="supplierForm" class="modal-form-wrapper">
            <input type="hidden" id="supplier_id" name="supplier_id">
            <input type="hidden" id="action" name="action">
            
            <div class="modal-body">
                <div class="form-group" style="margin-bottom: 1.25rem;">
                    <label>Supplier Name *</label>
                    <input type="text" id="supplier_name" name="supplier_name" required placeholder="e.g. Dell Technologies">
                </div>
                <div class="form-row double">
                    <div class="form-group"><label>Contact Person</label><input type="text" id="contact_person" name="contact_person"></div>
                    <div class="form-group"><label>Email Address</label><input type="email" id="email" name="email"></div>
                </div>
                <div class="form-row double">
                    <div class="form-group"><label>Phone Number</label><input type="text" id="phone" name="phone"></div>
                    <div class="form-group"><label>Mobile Number</label><input type="text" id="mobile" name="mobile"></div>
                </div>
                <div class="form-group" style="margin-bottom: 1.25rem;">
                    <label>Address</label><textarea id="address" name="address" rows="2"></textarea>
                </div>
                <div class="form-row double">
                    <div class="form-group"><label>Tax ID / VAT</label><input type="text" id="tax_id" name="tax_id"></div>
                    <div class="form-group"><label>Website</label><input type="url" id="website" name="website"></div>
                </div>
                <div class="form-group" style="margin-bottom: 0;">
                    <label>Payment Terms</label><input type="text" id="payment_terms" name="payment_terms">
                </div>
            </div>
            
            <div class="modal-actions">
                <button type="button" onclick="closeModal('supplierModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit" id="submit-btn">Save Supplier</button>
            </div>
        </form>
    </div>
</div>

<div id="viewModal" class="modal">
    <div class="modal-content">
        <div id="view-loader" class="modal-loader-overlay"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2><i class="fas fa-info-circle" style="color: var(--brand-blue); margin-right: 8px;"></i> Supplier Details</h2>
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
            <h2><i class="fas fa-boxes" style="color: var(--brand-blue); margin-right: 8px;"></i> Assets from <span id="assetsModalSupplierName" style="color:var(--text-secondary);"></span></h2>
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
    let suppliersData = [];
    
    function loadSuppliers() {
        fetch('suppliers.php?ajax=get_suppliers')
            .then(res => res.json())
            .then(data => { suppliersData = data; renderTable(data); document.getElementById('live-search').dispatchEvent(new Event('input')); });
    }
    
    function renderTable(suppliers) {
        const container = document.getElementById('table-container');
        if (!suppliers.length) {
            container.innerHTML = `<div style="text-align: center; padding: 4rem 2rem;"><i class="fas fa-truck" style="font-size: 3rem; color: var(--border-color); margin-bottom: 1rem;"></i><h3 style="color: var(--text-primary);">No suppliers found</h3></div>`;
            return;
        }
        
        let html = `<table><thead><tr><th style="width: 60px;">ID</th><th>Supplier / Website</th><th>Contact Person</th><th>Contact Info</th><th style="text-align: center;">Assets</th><th>Actions</th></tr></thead><tbody>`;
            
        suppliers.forEach(sup => {
            let assetCount = parseInt(sup.AssetCount) || 0;
            
            // New Interactive Badge
            let assetBadge = assetCount > 0 
                ? `<button onclick="viewSupplierAssets(${sup.SupplierID}, '${escapeHtml(sup.SupplierName)}')" class="badge badge-count" title="View Assigned Assets">${assetCount}</button>` 
                : `<span class="badge badge-zero">0</span>`;

            let websiteInfo = sup.Website ? `<div style="font-size: 0.8rem; color: var(--brand-blue);"><a href="${escapeHtml(sup.Website)}" target="_blank">${escapeHtml(sup.Website)}</a></div>` : '';
            let contactPerson = sup.ContactPerson ? `<div style="font-weight: 500; color: var(--text-primary);">${escapeHtml(sup.ContactPerson)}</div>` : `-`;
            let comms = (sup.Email ? `<div><i class="fas fa-envelope"></i> ${escapeHtml(sup.Email)}</div>` : '') + (sup.Phone ? `<div><i class="fas fa-phone"></i> ${escapeHtml(sup.Phone)}</div>` : '');
            
            html += `
                <tr class="supplier-row" data-search="${escapeHtml((sup.SupplierName + ' ' + sup.ContactPerson + ' ' + sup.Email).toLowerCase())}">
                    <td style="color: var(--text-secondary); font-size: 0.85rem;">#${sup.SupplierID}</td>
                    <td><div style="font-weight: 500;">${escapeHtml(sup.SupplierName)}</div>${websiteInfo}</td>
                    <td>${contactPerson}</td>
                    <td style="font-size: 0.8rem; color: var(--text-secondary);">${comms || '-'}</td>
                    <td style="text-align: center;">${assetBadge}</td>
                    <td class="action-icons">
                        <button onclick="viewSupplier(${sup.SupplierID})" class="btn-icon" title="View Details"><i class="fas fa-eye"></i></button>
                        <button onclick="editSupplier(${sup.SupplierID})" class="btn-icon" title="Edit Supplier"><i class="fas fa-edit"></i></button>
                        <button onclick="deleteSupplier(${sup.SupplierID}, '${escapeHtml(sup.SupplierName)}')" class="btn-icon delete-btn" title="Delete Supplier"><i class="fas fa-trash"></i></button>
                    </td>
                </tr>`;
        });
        html += `</tbody></table><div id="no-results-msg" style="display: none; text-align: center; padding: 3rem; color: var(--text-secondary);">No suppliers match your search.</div>`;
        container.innerHTML = html;
    }

    document.getElementById('live-search').addEventListener('input', function() {
        const searchInput = this.value.toLowerCase();
        const rows = document.querySelectorAll('.supplier-row');
        let visibleCount = 0;
        rows.forEach(row => {
            if (row.getAttribute('data-search').includes(searchInput)) { row.style.display = ''; visibleCount++; } 
            else { row.style.display = 'none'; }
        });
        const msg = document.getElementById('no-results-msg');
        if(msg) msg.style.display = (visibleCount === 0 && rows.length > 0) ? 'block' : 'none';
    });
    
    function openAddModal() {
        document.getElementById('modalTitle').innerText = 'Add New Supplier';
        document.getElementById('supplierForm').reset();
        document.getElementById('supplier_id').value = '';
        document.getElementById('action').value = 'add';
        document.getElementById('form-loader').style.display = 'none';
        document.getElementById('supplierModal').style.display = 'flex';
    }
    
    function editSupplier(id) {
        document.getElementById('modalTitle').innerText = 'Edit Supplier';
        document.getElementById('supplierForm').reset();
        document.getElementById('action').value = 'edit';
        document.getElementById('form-loader').style.display = 'flex';
        document.getElementById('supplierModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_supplier');
        formData.append('supplier_id', id);

        fetch('suppliers.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let s = response.data;
                document.getElementById('supplier_id').value = s.SupplierID;
                document.getElementById('supplier_name').value = s.SupplierName;
                document.getElementById('contact_person').value = s.ContactPerson || '';
                document.getElementById('email').value = s.Email || '';
                document.getElementById('phone').value = s.Phone || '';
                document.getElementById('mobile').value = s.Mobile || '';
                document.getElementById('address').value = s.Address || '';
                document.getElementById('tax_id').value = s.TaxID || '';
                document.getElementById('website').value = s.Website || '';
                document.getElementById('payment_terms').value = s.PaymentTerms || '';
                document.getElementById('form-loader').style.display = 'none';
            }
        });
    }

    function viewSupplier(id) {
        document.getElementById('viewContent').style.display = 'none';
        document.getElementById('view-loader').style.display = 'flex';
        document.getElementById('viewModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_supplier');
        formData.append('supplier_id', id);

        fetch('suppliers.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let s = response.data;
                let html = `
                    <div class="view-row" style="grid-column: 1 / -1; border-bottom: 1px solid var(--border-color); padding-bottom: 1rem; margin-bottom: 1rem;">
                        <div class="view-label">Supplier Name</div>
                        <div class="view-value" style="font-size: 1.2rem; color: var(--brand-blue);">${escapeHtml(s.SupplierName)}</div>
                    </div>
                    <div class="view-grid">
                        <div class="view-row"><div class="view-label">Contact Person</div><div class="view-value">${escapeHtml(s.ContactPerson) || '-'}</div></div>
                        <div class="view-row"><div class="view-label">Email Address</div><div class="view-value">${escapeHtml(s.Email) || '-'}</div></div>
                        <div class="view-row"><div class="view-label">Phone & Mobile</div><div class="view-value">${escapeHtml(s.Phone) || '-'} / ${escapeHtml(s.Mobile) || '-'}</div></div>
                        <div class="view-row"><div class="view-label">Tax ID</div><div class="view-value">${escapeHtml(s.TaxID) || '-'}</div></div>
                        <div class="view-row"><div class="view-label">Website</div><div class="view-value">${s.Website ? `<a href="${escapeHtml(s.Website)}" target="_blank" style="color: var(--brand-blue);">${escapeHtml(s.Website)}</a>` : '-'}</div></div>
                        <div class="view-row"><div class="view-label">Payment Terms</div><div class="view-value">${escapeHtml(s.PaymentTerms) || '-'}</div></div>
                        <div class="view-row" style="grid-column: 1 / -1;"><div class="view-label">Full Address</div><div class="view-value">${escapeHtml(s.Address) || '-'}</div></div>
                    </div>`;
                document.getElementById('viewContent').innerHTML = html;
                document.getElementById('view-loader').style.display = 'none';
                document.getElementById('viewContent').style.display = 'block';
            }
        });
    }

    function viewSupplierAssets(id, supplierName) {
        document.getElementById('assetsModalSupplierName').innerText = supplierName;
        document.getElementById('assetsContent').style.display = 'none';
        document.getElementById('assets-loader').style.display = 'flex';
        document.getElementById('assetsModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_supplier_assets');
        formData.append('supplier_id', id);
        formData.append('supplier_name', supplierName);

        fetch('suppliers.php', { method: 'POST', body: formData })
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
                    html += `<tr><td colspan="4" style="text-align: center; color: var(--text-secondary); padding: 2rem;">No active assets currently recorded from this supplier.</td></tr>`;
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
    
    function deleteSupplier(id, name) {
        Swal.fire({
            title: 'Delete Supplier?',
            html: `Are you sure you want to delete <strong>"${name}"</strong>?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Delete'
        }).then((result) => {
            if (result.isConfirmed) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('supplier_id', id);

                fetch('suppliers.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(response => {
                    if (response.success) { Swal.fire('Deleted!', response.message, 'success'); loadSuppliers(); } 
                    else { Swal.fire('Error!', response.message, 'error'); }
                });
            }
        });
    }
    
    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    
    document.getElementById('supplierForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('submit-btn');
        const origText = btn.innerText;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
        btn.disabled = true;

        fetch('suppliers.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Success!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                closeModal('supplierModal'); loadSuppliers();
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
    document.addEventListener('DOMContentLoaded', loadSuppliers);
</script>
</body>
</html>