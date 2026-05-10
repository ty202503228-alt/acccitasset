<?php
// my_assets.php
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

// Handle AJAX request for fetching assigned assets
if (isset($_GET['ajax']) && $_GET['ajax'] == 'get_assets') {
    $stmt = $conn->prepare("
        SELECT a.AssetID, a.AssetTag, a.AssetName, a.Status, a.SerialNumber, a.Model, a.Condition, a.AssetPhoto, a.ImagePath,
               c.CategoryName,
               l.LocationName,
               aa.AssignmentID, aa.AssignedDate, aa.AcknowledgmentStatus
        FROM Assets a
        LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID
        LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
        LEFT JOIN AssetAssignments aa ON a.AssetID = aa.AssetID AND aa.AssignedTo = a.AssignedTo AND aa.ActualReturnDate IS NULL
        WHERE a.AssignedTo = ? AND a.IsActive = 1
        ORDER BY aa.AcknowledgmentStatus DESC, a.AssetName ASC
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    
    $assets = [];
    while ($row = $result->fetch_assoc()) {
        $assets[] = $row;
    }
    
    header('Content-Type: application/json');
    echo json_encode($assets);
    exit();
}

// Handle POST request for specific asset details and actions
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    if ($action == 'get_asset_details') {
        $asset_id = intval($_POST['asset_id']);
        
        $stmt = $conn->prepare("
            SELECT a.*, 
                   c.CategoryName,
                   l.LocationName,
                   aa.AssignedDate, aa.ExpectedReturnDate, aa.ReturnCondition, aa.AcknowledgmentStatus
            FROM Assets a
            LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID
            LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
            LEFT JOIN AssetAssignments aa ON a.AssetID = aa.AssetID AND aa.ActualReturnDate IS NULL
            WHERE a.AssetID = ? AND a.AssignedTo = ?
        ");
        $stmt->bind_param("ii", $asset_id, $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        $asset = $result->fetch_assoc();
        
        if ($asset) {
            recordAuditLog($conn, $asset_id, 'VIEW', $user_id, "Employee viewed details for their assigned asset #{$asset_id} ({$asset['AssetTag']}).");
            echo json_encode(['success' => true, 'data' => $asset]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Asset not found or access denied.']);
        }
        exit();
    }

    if ($action == 'acknowledge') {
        $assign_id = intval($_POST['assignment_id']);
        $asset_id = intval($_POST['asset_id']);
        
        $stmt = $conn->prepare("UPDATE AssetAssignments SET AcknowledgmentStatus = 'Acknowledged', AcknowledgmentDate = NOW() WHERE AssignmentID = ? AND AssignedTo = ? AND AcknowledgmentStatus = 'Pending'");
        $stmt->bind_param("ii", $assign_id, $user_id);
        $stmt->execute();
        
        if ($stmt->affected_rows > 0) {
            recordAuditLog($conn, $asset_id, 'UPDATE', $user_id, "User acknowledged receipt of assigned asset via Assignment #ASG-{$assign_id}.");
            echo json_encode(['success' => true, 'message' => 'Asset acknowledged successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to acknowledge or already acknowledged.']);
        }
        exit();
    }
    
    if ($action == 'reject') {
        $assign_id = intval($_POST['assignment_id']);
        $asset_id = intval($_POST['asset_id']);
        $reason = trim($_POST['reason']);
        
        $conn->begin_transaction();
        try {
            $notes_append = "\n[Rejected by User]: " . $reason;
            $stmt = $conn->prepare("UPDATE AssetAssignments SET Status = 'Returned', ActualReturnDate = NOW(), ReturnCondition = 'Rejected', AcknowledgmentStatus = 'Rejected', RejectionReason = ?, Notes = CONCAT(COALESCE(Notes,''), ?) WHERE AssignmentID = ? AND AssignedTo = ? AND AcknowledgmentStatus = 'Pending'");
            $stmt->bind_param("ssii", $reason, $notes_append, $assign_id, $user_id);
            $stmt->execute();
            
            if ($stmt->affected_rows > 0) {
                // Revert asset to available since it was rejected
                $ast_stmt = $conn->prepare("UPDATE Assets SET Status = 'Available', AssignedTo = NULL, AssignedDate = NULL WHERE AssetID = ?");
                $ast_stmt->bind_param("i", $asset_id);
                $ast_stmt->execute();
                
                recordAuditLog($conn, $asset_id, 'UPDATE', $user_id, "User rejected assignment #ASG-{$assign_id}. Reason: {$reason}. Asset reverted to Available.");
                $conn->commit();
                echo json_encode(['success' => true, 'message' => 'Assignment rejected and returned to IT.']);
            } else {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Failed to reject assignment.']);
            }
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Database error.']);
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
    <title>My Assets - AssetFlow</title>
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
        .search-box { flex: 1; min-width: 250px; position: relative; }
        .search-box i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); }
        .search-box input { width: 100%; padding: 0.75rem 1rem 0.75rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); outline: none; }
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.05em; }
        tr.asset-row { transition: background-color 0.2s; }
        tr.asset-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.35rem 0.75rem; border-radius: 2rem; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .status-assigned { background: #e0f2fe; color: #0284c7; }
        .status-maintenance { background: #fffbeb; color: #d97706; border: 1px solid #fde68a;}
        .status-pending { background: #fef3c7; color: #b45309; border: 1px solid #fde68a; }
        .condition-badge { background: #f1f5f9; color: var(--text-secondary); font-size: 0.7rem; border: 1px solid var(--border-color); }
        
        .btn-icon { background: var(--brand-blue-light); border: none; color: var(--brand-blue); cursor: pointer; transition: 0.2s; font-size: 0.9rem; width: 36px; height: 36px; border-radius: 0.5rem; display: inline-flex; align-items: center; justify-content: center; margin-right:4px;}
        .btn-icon:hover { background: var(--brand-blue); color: white; box-shadow: 0 2px 4px rgba(14, 165, 233, 0.2); }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: var(--modal-overlay); backdrop-filter: blur(5px); align-items: center; justify-content: center; padding: 1rem; }
        .modal-content { background: var(--card-bg); border-radius: 1.25rem; width: 100%; max-width: 750px; max-height: 90vh; display: flex; flex-direction: column; position: relative; border: 1px solid rgba(255,255,255,0.5); box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); animation: modalPopIn 0.3s cubic-bezier(0.16, 1, 0.3, 1); overflow: hidden; }
        @keyframes modalPopIn { 0% { transform: scale(0.95) translateY(10px); opacity: 0; } 100% { transform: scale(1) translateY(0); opacity: 1; } }
        
        .modal-header { padding: 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: #ffffff; flex-shrink: 0; }
        .modal-header h2 { font-size: 1.25rem; font-weight: 700; color: var(--text-primary); margin: 0; display: flex; align-items: center;}
        .close-modal { background: #f1f5f9; border: none; color: var(--text-secondary); font-size: 1.1rem; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; transition: 0.2s; display: flex; align-items: center; justify-content: center;}
        .close-modal:hover { background: #fee2e2; color: var(--danger); transform: rotate(90deg); }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; background: #f8fafc; }
        .modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; }
        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem; background: #ffffff; flex-shrink: 0; }

        .form-section { background: #ffffff; padding: 1.5rem; border-radius: 1rem; border: 1px solid var(--border-color); margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(0,0,0,0.02);}
        
        .btn-cancel { border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; font-size: 0.95rem; transition: 0.2s; background: #f1f5f9; color: var(--text-secondary); }
        .btn-cancel:hover { background: #e2e8f0; color: var(--text-primary); }
        
        .modal-body-top { display: flex; gap: 1.5rem; align-items: stretch; margin-bottom: 1rem; }
        .asset-photo-sidebar { width: 180px; flex-shrink: 0; display: flex; flex-direction: column; }
        .asset-photo-preview { width: 100%; aspect-ratio: 1/1; border-radius: 0.75rem; border: 1px solid var(--border-color); background: #f1f5f9; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; position: relative; }
        .asset-photo-preview img { width: 100%; height: 100%; object-fit: cover; display: block; position: absolute; top:0; left:0;}
        .asset-photo-preview i { font-size: 2.5rem; color: #cbd5e1; }
        
        .asset-fields-main { flex: 1; display: flex; flex-direction: column; }
        
        .view-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; margin-bottom: 0.25rem; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.75rem; text-transform: uppercase; margin-bottom: 0.35rem; letter-spacing: 0.05em; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; word-break: break-word; }

        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; align-items: center; justify-content: center; backdrop-filter: blur(2px);}

        [data-tooltip] { position: relative; cursor: pointer; }
        [data-tooltip]::before { content: attr(data-tooltip); position: absolute; bottom: 130%; left: 50%; transform: translateX(-50%) translateY(5px); background-color: #1e293b; color: #fff; padding: 0.4rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 500; white-space: nowrap; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]::after { content: ''; position: absolute; bottom: 110%; left: 50%; transform: translateX(-50%); border-width: 5px; border-style: solid; border-color: #1e293b transparent transparent transparent; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]:hover::before { opacity: 1; visibility: visible; transform: translateX(-50%) translateY(0); }
        [data-tooltip]:hover::after { opacity: 1; visibility: visible; }

        @media (max-width: 768px) { 
            .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } 
            .modal-body-top { flex-direction: column; }
            .asset-photo-sidebar { width: 100%; }
            .asset-photo-preview { aspect-ratio: auto; min-height: 180px; }
            .view-grid { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-laptop-house" style="color: var(--brand-blue); margin-right: 8px;"></i> My Assets</h1>
                <p>View all hardware and equipment currently assigned to you.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search by tag, name, serial, or location..." autocomplete="off">
            </div>
        </div>

        <div class="table-card">
            <div id="table-container">
                <div class="loading-container"><div class="spinner"></div></div>
            </div>
        </div>
    </div>
</div>

<div id="viewModal" class="modal">
    <div class="modal-content">
        <div id="view-loader" class="modal-loader-overlay"><div class="spinner"></div></div>
        <div class="modal-header">
            <h2><i class="fas fa-info-circle" style="color: var(--brand-blue); margin-right: 8px;"></i> Asset Profile</h2>
            <button onclick="closeModal('viewModal')" class="close-modal"><i class="fas fa-times"></i></button>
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
    function loadAssets() {
        fetch('my_assets.php?ajax=get_assets')
            .then(res => res.json())
            .then(data => { 
                renderTable(data); 
                document.getElementById('live-search').dispatchEvent(new Event('input')); 
            });
    }
    
    function renderTable(assets) {
        const container = document.getElementById('table-container');
        if (!assets.length) {
            container.innerHTML = `<div style="text-align: center; padding: 5rem 2rem;"><i class="fas fa-box-open" style="font-size: 3.5rem; color: #cbd5e1; margin-bottom: 1.5rem;"></i><h3 style="color: var(--text-primary); font-size: 1.25rem;">No assets assigned</h3><p style="color: var(--text-secondary); margin-top:0.5rem;">You currently have no equipment assigned to you.</p></div>`;
            return;
        }
        
        let html = `<table><thead><tr>
            <th style="width: 60px; text-align: center;">Img</th>
            <th>Asset Tag & Details</th>
            <th>Serial & Category</th>
            <th>Location</th>
            <th>Assigned Date</th>
            <th>Status</th>
            <th style="text-align:center;">Action</th>
        </tr></thead><tbody>`;
            
        assets.forEach(asset => {
            let isPending = asset.AcknowledgmentStatus === 'Pending';
            let statusClass = isPending ? 'status-pending' : (asset.Status.toLowerCase().includes('maintenance') ? 'status-maintenance' : 'status-assigned');
            let statusText = isPending ? 'Pending Receipt' : escapeHtml(asset.Status || 'Assigned');

            let dateFormatted = asset.AssignedDate ? new Date(asset.AssignedDate).toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' }) : 'N/A';
            let searchStr = `${asset.AssetTag} ${asset.AssetName} ${asset.Model || ''} ${asset.CategoryName || ''} ${asset.SerialNumber || ''} ${asset.LocationName || ''}`.toLowerCase();
            
            let photoPath = asset.AssetPhoto || asset.ImagePath;
            let imageHtml = `<div style="width: 40px; height: 40px; background: #f1f5f9; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; color: var(--text-secondary); flex-shrink: 0;"><i class="fas fa-image"></i></div>`;
            if (photoPath && photoPath.trim() !== '') {
                imageHtml = `<img src="${escapeHtml(photoPath)}" style="width: 40px; height: 40px; object-fit: cover; border-radius: 0.375rem; border: 1px solid var(--border-color); flex-shrink: 0;" onerror="this.onerror=null; this.parentNode.innerHTML='<div style=\\'width: 40px; height: 40px; background: #f1f5f9; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; color: var(--text-secondary); flex-shrink: 0;\\'><i class=\\'fas fa-image\\'></i></div>';">`;
            }

            let actionBtns = `<button onclick="viewAsset(${asset.AssetID})" class="btn-icon" data-tooltip="View Profile"><i class="fas fa-eye"></i></button>`;
            
            if (isPending) {
                actionBtns += `<button onclick="acknowledgeAsset(${asset.AssignmentID}, ${asset.AssetID})" class="btn-icon" style="color: #10b981; background: #d1fae5;" data-tooltip="Acknowledge Receipt"><i class="fas fa-check"></i></button>`;
                actionBtns += `<button onclick="rejectAsset(${asset.AssignmentID}, ${asset.AssetID})" class="btn-icon" style="color: #ef4444; background: #fee2e2;" data-tooltip="Reject Asset"><i class="fas fa-times"></i></button>`;
            }

            html += `
                <tr class="asset-row" data-search="${escapeHtml(searchStr)}">
                    <td style="text-align: center;">${imageHtml}</td>
                    <td>
                        <div style="font-weight: 700; font-family: monospace; color: var(--brand-blue); letter-spacing: 0.5px;">${escapeHtml(asset.AssetTag)}</div>
                        <div style="font-weight: 600; color: var(--text-primary); margin-top: 2px;">${escapeHtml(asset.AssetName)}</div>
                    </td>
                    <td>
                        <div style="font-size: 0.85rem; font-family: monospace; color: var(--text-primary); font-weight:500;">${escapeHtml(asset.SerialNumber || 'N/A')}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 2px;">${escapeHtml(asset.CategoryName || 'Uncategorized')}</div>
                    </td>
                    <td>
                        <div style="font-weight: 500; font-size: 0.9rem;">${escapeHtml(asset.LocationName || 'Unassigned')}</div>
                        <span class="badge condition-badge" style="margin-top: 4px;">${escapeHtml(asset.Condition || 'Good')}</span>
                    </td>
                    <td style="font-size: 0.9rem;">${dateFormatted}</td>
                    <td><span class="badge ${statusClass}">${statusText}</span></td>
                    <td style="text-align:center; white-space:nowrap;">${actionBtns}</td>
                </tr>`;
        });
        html += `</tbody></table><div id="no-results-msg" style="display: none; text-align: center; padding: 4rem; color: var(--text-secondary); font-size: 1.1rem;">No assets match your search criteria.</div>`;
        container.innerHTML = html;
    }

    document.getElementById('live-search').addEventListener('input', function() {
        const searchInput = this.value.toLowerCase();
        const rows = document.querySelectorAll('.asset-row');
        let visibleCount = 0;
        rows.forEach(row => {
            if (row.getAttribute('data-search').includes(searchInput)) { 
                row.style.display = ''; visibleCount++; 
            } else { 
                row.style.display = 'none'; 
            }
        });
        const msg = document.getElementById('no-results-msg');
        if(msg) msg.style.display = (visibleCount === 0 && rows.length > 0) ? 'block' : 'none';
    });
    
    function acknowledgeAsset(assignmentId, assetId) {
        Swal.fire({
            title: 'Acknowledge Receipt?',
            text: "You confirm that you have received this asset.",
            icon: 'question',
            showCancelButton: true,
            confirmButtonText: 'Yes, I received it',
            confirmButtonColor: '#10b981'
        }).then(res => {
            if(res.isConfirmed) {
                let fd = new FormData();
                fd.append('action', 'acknowledge');
                fd.append('assignment_id', assignmentId);
                fd.append('asset_id', assetId);
                fetch('my_assets.php', {method:'POST', body:fd})
                .then(r=>r.json()).then(d=>{
                    if(d.success){ Swal.fire('Success', d.message, 'success'); loadAssets(); }
                    else Swal.fire('Error', d.message, 'error');
                });
            }
        });
    }

    function rejectAsset(assignmentId, assetId) {
        Swal.fire({
            title: 'Reject Assignment?',
            text: "Please provide a reason for rejecting this asset:",
            input: 'text',
            inputAttributes: { required: true },
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Reject',
            confirmButtonColor: '#ef4444'
        }).then(res => {
            if(res.isConfirmed && res.value) {
                let fd = new FormData();
                fd.append('action', 'reject');
                fd.append('assignment_id', assignmentId);
                fd.append('asset_id', assetId);
                fd.append('reason', res.value);
                fetch('my_assets.php', {method:'POST', body:fd})
                .then(r=>r.json()).then(d=>{
                    if(d.success){ Swal.fire('Rejected', d.message, 'success'); loadAssets(); }
                    else Swal.fire('Error', d.message, 'error');
                });
            }
        });
    }

    function viewAsset(id) {
        document.getElementById('viewContent').style.display = 'none';
        document.getElementById('view-loader').style.display = 'flex';
        document.getElementById('viewModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_asset_details');
        formData.append('asset_id', id);

        fetch('my_assets.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let a = response.data;
                let isPending = a.AcknowledgmentStatus === 'Pending';
                let statusClass = isPending ? 'status-pending' : (a.Status.toLowerCase().includes('maintenance') ? 'status-maintenance' : 'status-assigned');
                let statusText = isPending ? 'Pending Receipt' : escapeHtml(a.Status || 'Assigned');
                
                let imageHtml = `<i class="fas fa-image"></i>`;
                let photoPath = a.AssetPhoto || a.ImagePath; 
                
                if (photoPath && photoPath.trim() !== '') {
                    imageHtml = `<img src="${escapeHtml(photoPath)}" onerror="this.onerror=null; this.style.display='none'; this.parentNode.innerHTML='<i class=\\'fas fa-image\\'></i>';">`;
                }
                
                let html = `
                    <div class="form-section modal-body-top" style="padding: 1.5rem;">
                        <div class="asset-photo-sidebar">
                            <div class="asset-photo-preview" style="cursor: default; border: 1px solid var(--border-color);">
                                ${imageHtml}
                            </div>
                            <div style="text-align: center; margin-top: 1rem;">
                                <span class="badge ${statusClass}" style="font-size:0.85rem; padding: 0.4rem 1rem;">${statusText}</span>
                            </div>
                        </div>

                        <div class="asset-fields-main">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom: 1rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color);">
                                <div>
                                    <div style="font-weight: 700; color: var(--brand-blue); font-size: 1.2rem; font-family: monospace;">${escapeHtml(a.AssetTag)}</div>
                                    <div style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">Serial: ${escapeHtml(a.SerialNumber || 'N/A')}</div>
                                </div>
                            </div>
                            
                            <div class="view-grid">
                                <div class="view-row"><div class="view-label">Asset Name</div><div class="view-value" style="font-weight:600;">${escapeHtml(a.AssetName)}</div></div>
                                <div class="view-row"><div class="view-label">Category</div><div class="view-value">${escapeHtml(a.CategoryName) || '-'}</div></div>
                                <div class="view-row"><div class="view-label">Brand / Make</div><div class="view-value">${escapeHtml(a.Brand) || '-'}</div></div>
                                <div class="view-row"><div class="view-label">Model</div><div class="view-value">${escapeHtml(a.Model) || '-'}</div></div>
                                <div class="view-row"><div class="view-label">Current Condition</div><div class="view-value">${escapeHtml(a.Condition) || '-'}</div></div>
                                <div class="view-row"><div class="view-label">Location Base</div><div class="view-value">${escapeHtml(a.LocationName) || '-'}</div></div>
                            </div>
                        </div>
                    </div>

                    <div class="form-section" style="margin-bottom: 0; padding: 1.5rem;">
                        <div class="form-section-title" style="color:var(--brand-blue); font-size: 0.95rem; margin-bottom: 1rem;"><i class="fas fa-calendar-check" style="margin-right: 4px;"></i> Assignment Timeline</div>
                        <div class="view-grid">
                            <div class="view-row"><div class="view-label">Date Assigned</div><div class="view-value" style="font-weight:600;">${a.AssignedDate ? new Date(a.AssignedDate).toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' }) : '-'}</div></div>
                            <div class="view-row"><div class="view-label">Expected Return</div><div class="view-value" style="font-weight:600; color:var(--warning);">${a.ExpectedReturnDate ? new Date(a.ExpectedReturnDate).toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' }) : 'Indefinite'}</div></div>
                        </div>
                    </div>
                `;
                
                document.getElementById('viewContent').innerHTML = html;
                document.getElementById('view-loader').style.display = 'none';
                document.getElementById('viewContent').style.display = 'block';
            } else {
                closeModal('viewModal');
                Swal.fire('Error!', response.message, 'error');
            }
        })
        .catch(() => {
            closeModal('viewModal');
            Swal.fire('Error!', 'Failed to fetch asset details.', 'error');
        });
    }

    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    
    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
    
    window.onclick = function(event) { if (event.target.classList.contains('modal')) event.target.style.display = 'none'; }
    document.addEventListener('DOMContentLoaded', loadAssets);
</script>
</body>
</html>