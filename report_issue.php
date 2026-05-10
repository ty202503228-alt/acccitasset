<?php
// report_issue.php
session_start();
require_once 'db.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$user_role = $_SESSION['role'] ?? 'Employee';

// --- Handle AJAX GET requests ---
if (isset($_GET['ajax'])) {
    
    // READ: Fetch user's reported issues (Tickets)
    if ($_GET['ajax'] == 'get_issues') {
        $stmt = $conn->prepare("
            SELECT r.*, 
                   a.AssetName, a.AssetTag,
                   u.Username as ApproverName
            FROM AssetRequests r
            LEFT JOIN Assets a ON r.AssetID = a.AssetID
            LEFT JOIN Users u ON r.ApprovedBy = u.UserID
            WHERE r.RequestedBy = ? AND r.RequestType IN ('Repair', 'Maintenance')
            ORDER BY r.RequestDate DESC
        ");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $result = $stmt->get_result();
        
        $issues = [];
        while ($row = $result->fetch_assoc()) {
            $issues[] = $row;
        }
        
        header('Content-Type: application/json');
        echo json_encode($issues);
        exit();
    }

    // Fetch Dropdowns (User's Assigned Assets)
    if ($_GET['ajax'] == 'get_dropdowns') {
        $stmt = $conn->prepare("SELECT AssetID, AssetName, AssetTag FROM Assets WHERE AssignedTo = ? AND IsActive = 1 ORDER BY AssetName");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $my_assets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        
        header('Content-Type: application/json');
        echo json_encode(['my_assets' => $my_assets]);
        exit();
    }
}

// --- Handle AJAX POST requests ---
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    // CREATE / UPDATE
    if ($action == 'save') {
        $request_id = !empty($_POST['request_id']) ? intval($_POST['request_id']) : null;
        
        $request_type = $_POST['request_type'];
        $priority = $_POST['priority'];
        $asset_id = !empty($_POST['asset_id']) ? intval($_POST['asset_id']) : NULL;
        $justification = trim($_POST['justification']); // Used as Issue Summary
        $specifications = trim($_POST['specifications']); // Used as Detailed Description
        
        if ($request_id) {
            // UPDATE (Only if Pending)
            $check = $conn->prepare("SELECT Status FROM AssetRequests WHERE RequestID = ? AND RequestedBy = ?");
            $check->bind_param("ii", $request_id, $user_id);
            $check->execute();
            $status = $check->get_result()->fetch_assoc()['Status'] ?? '';

            if ($status !== 'Pending') {
                echo json_encode(['success' => false, 'message' => 'You can only edit Pending issues.']);
                exit();
            }

            $stmt = $conn->prepare("UPDATE AssetRequests SET RequestType=?, Priority=?, AssetID=?, Justification=?, Specifications=? WHERE RequestID=? AND RequestedBy=?");
            $stmt->bind_param("ssissii", $request_type, $priority, $asset_id, $justification, $specifications, $request_id, $user_id);
            $msg = 'Issue ticket updated successfully.';
        } else {
            // CREATE
            $stmt = $conn->prepare("INSERT INTO AssetRequests (RequestedBy, RequestType, Priority, AssetID, Justification, Specifications, Status, RequestDate) VALUES (?, ?, ?, ?, ?, ?, 'Pending', NOW())");
            $stmt->bind_param("ississ", $user_id, $request_type, $priority, $asset_id, $justification, $specifications);
            $msg = 'Issue reported successfully.';
        }

        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => $msg]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // DELETE
    if ($action == 'delete') {
        $request_id = intval($_POST['request_id']);
        
        // Ensure user owns request and it is pending
        $check = $conn->prepare("SELECT Status FROM AssetRequests WHERE RequestID = ? AND RequestedBy = ?");
        $check->bind_param("ii", $request_id, $user_id);
        $check->execute();
        $res = $check->get_result()->fetch_assoc();

        if (!$res || $res['Status'] !== 'Pending') {
            echo json_encode(['success' => false, 'message' => 'Only pending issue tickets can be withdrawn.']);
            exit();
        }

        $stmt = $conn->prepare("DELETE FROM AssetRequests WHERE RequestID = ? AND RequestedBy = ?");
        $stmt->bind_param("ii", $request_id, $user_id);
        
        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => 'Issue ticket withdrawn successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error.']);
        }
        exit();
    }
    
    // GET SINGLE ISSUE (For Edit/View)
    if ($action == 'get_issue') {
        $request_id = intval($_POST['request_id']);
        $stmt = $conn->prepare("
            SELECT r.*, a.AssetName, a.AssetTag, a.AssetPhoto, u.Username as ApproverName 
            FROM AssetRequests r
            LEFT JOIN Assets a ON r.AssetID = a.AssetID
            LEFT JOIN Users u ON r.ApprovedBy = u.UserID
            WHERE r.RequestID = ? AND r.RequestedBy = ? AND r.RequestType IN ('Repair', 'Maintenance')
        ");
        $stmt->bind_param("ii", $request_id, $user_id);
        $stmt->execute();
        $request = $stmt->get_result()->fetch_assoc();
        
        if ($request) {
            echo json_encode(['success' => true, 'data' => $request]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Issue not found or unauthorized.']);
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
    <title>Report Issue - AssetFlow</title>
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
        .btn-add { background: var(--danger); color: white; }
        .btn-add:hover { background: #dc2626; box-shadow: 0 4px 6px -1px rgba(220, 38, 38, 0.2); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.85rem; text-transform: uppercase; background: #f8fafc; }
        tr.issue-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.35rem 0.75rem; border-radius: 2rem; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .status-pending { background: #fef3c7; color: #d97706; }
        .status-approved, .status-in-progress { background: #e0f2fe; color: #0284c7; }
        .status-rejected { background: #fee2e2; color: #dc2626; }
        .status-fulfilled, .status-resolved { background: #d1fae5; color: #059669; }
        
        .priority-low { color: #64748b; background: #f1f5f9;}
        .priority-medium { color: #d97706; background: #fef3c7;}
        .priority-high { color: #dc2626; background: #fee2e2;}
        .priority-urgent { color: white; background: #dc2626; box-shadow: 0 2px 4px rgba(220, 38, 38, 0.3);}

        .btn-icon { background: none; border: none; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-size: 1rem; width: 32px; height: 32px; border-radius: 0.375rem; display: inline-flex; align-items: center; justify-content: center; }
        .btn-icon:hover { background: #f1f5f9; color: var(--brand-blue); }
        .btn-icon.edit-btn:hover { background: #e0f2fe; color: var(--brand-blue); }
        .btn-icon.delete-btn:hover { background: #fee2e2; color: var(--danger); }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        /* --- MODALS --- */
        .modal { display: none; position: fixed; z-index: 1000; left: 0; top: 0; width: 100%; height: 100%; background-color: var(--modal-overlay); backdrop-filter: blur(4px); align-items: center; justify-content: center; padding: 1rem; }
        .modal-content { background: var(--card-bg); border-radius: 1rem; width: 100%; max-width: 650px; max-height: 90vh; display: flex; flex-direction: column; position: relative; border: 1px solid var(--border-color); box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); animation: modalPopIn 0.2s ease-out; overflow: hidden; }
        @keyframes modalPopIn { 0% { transform: scale(0.95); opacity: 0; } 100% { transform: scale(1); opacity: 1; } }
        
        .modal-header { padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: var(--card-bg); flex-shrink: 0; }
        .modal-header h2 { font-size: 1.25rem; font-weight: 600; color: var(--text-primary); }
        .close-modal { background: #f1f5f9; border: none; color: var(--text-secondary); font-size: 1.2rem; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s;}
        .close-modal:hover { background: #e2e8f0; color: var(--text-primary); }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; }
        .modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; }
        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem; background: #f8fafc; flex-shrink: 0; }

        .form-row { display: grid; gap: 1.25rem; margin-bottom: 1.25rem; }
        .form-row.double { grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); }
        
        .form-group { display: flex; flex-direction: column; margin-bottom: 1.25rem; }
        .form-group label { font-size: 0.85rem; font-weight: 600; margin-bottom: 0.5rem; color: var(--text-secondary); }
        .form-group input, .form-group select, .form-group textarea { padding: 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.95rem; font-family: 'Inter', sans-serif; outline: none; transition: 0.2s; background: #fff; color: var(--text-primary); }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .form-group textarea { resize: vertical; min-height: 80px; }

        .btn-submit, .btn-cancel { border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; font-size: 0.95rem; transition: 0.2s;}
        .btn-submit { background: var(--brand-blue); color: white; }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); }
        .btn-cancel { background: #e2e8f0; color: var(--text-secondary); }
        .btn-cancel:hover { background: #cbd5e1; color: var(--text-primary); }

        /* Profile Style Detail Layout */
        .asset-detail-layout { display: flex; flex-direction: column; gap: 1.5rem; }
        @media (min-width: 640px) { .asset-detail-layout { flex-direction: row; align-items: flex-start; } }
        
        .asset-image-wrapper { width: 100%; max-width: 200px; border-radius: 0.75rem; overflow: hidden; border: 1px solid var(--border-color); background: #f1f5f9; display: flex; align-items: center; justify-content: center; flex-shrink: 0; }
        .asset-image-wrapper img { width: 100%; height: auto; object-fit: cover; display: block; }
        .asset-image-placeholder { padding: 3rem 0; color: #cbd5e1; font-size: 3rem; display: flex; align-items: center; justify-content: center; width: 100%; background: #f8fafc; }

        .asset-info-content { flex: 1; width: 100%; }
        
        .view-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; margin-bottom: 0.5rem; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.8rem; text-transform: uppercase; margin-bottom: 0.25rem; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; word-break: break-word; }
        
        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; align-items: center; justify-content: center; }

        /* Custom Tooltips */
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

        @media (max-width: 768px) { .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-exclamation-triangle" style="color: var(--danger);"></i> Report Issue</h1>
                <p>Manage, track, and report hardware or software problems.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search tickets by ID, asset, or summary..." autocomplete="off">
            </div>
            <div class="action-buttons">
                <button class="btn-action btn-add" onclick="openAddModal()"><i class="fas fa-bullhorn"></i> Report New Issue</button>
            </div>
        </div>

        <div class="table-card">
            <div id="table-container">
                <div class="loading-container"><div class="spinner"></div></div>
            </div>
        </div>
    </div>
</div>

<div id="issueModal" class="modal">
    <div class="modal-content">
        <div id="form-loader" class="modal-loader-overlay" style="display: none;"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2 id="modal-title">Report New Issue</h2>
            <button onclick="closeModal('issueModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <form id="issueForm" class="modal-form-wrapper">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="request_id" id="request_id">
            
            <div class="modal-body">
                <div class="form-row double">
                    <div class="form-group">
                        <label>Issue Type *</label>
                        <select name="request_type" id="req_type" required>
                            <option value="Repair" selected>Hardware / Software Problem (Repair)</option>
                            <option value="Maintenance">Routine Maintenance</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label>Priority *</label>
                        <select name="priority" id="req_priority" required>
                            <option value="Low">Low (No rush)</option>
                            <option value="Medium" selected>Medium (Standard)</option>
                            <option value="High">High (Impacting work)</option>
                            <option value="Urgent">Urgent (Work stopped)</option>
                        </select>
                    </div>
                </div>

                <div class="form-group">
                    <label>Affected Asset</label>
                    <select name="asset_id" id="asset_dropdown">
                        <option value="">-- Loading Assets --</option>
                    </select>
                    <small style="color:var(--text-secondary); font-size:0.75rem; margin-top:4px;">Leave as "General / No Specific Asset" if this is a general issue (e.g. Wi-Fi down).</small>
                </div>

                <div class="form-group">
                    <label>Issue Summary *</label>
                    <input type="text" name="justification" id="req_summary" required placeholder="Brief summary (e.g., 'Laptop screen flickering')">
                </div>
                
                <div class="form-group" style="margin-bottom:0;">
                    <label>Detailed Description</label>
                    <textarea name="specifications" id="req_desc" placeholder="Please provide any relevant details, error codes, or steps to reproduce..."></textarea>
                </div>
            </div>
            
            <div class="modal-actions">
                <button type="button" onclick="closeModal('issueModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit" id="submit-btn" style="background: var(--danger);">Submit Ticket</button>
            </div>
        </form>
    </div>
</div>

<div id="viewModal" class="modal">
    <div class="modal-content" style="max-width: 750px;">
        <div class="modal-header">
            <h2><i class="fas fa-ticket-alt" style="color: var(--brand-blue); margin-right: 8px;"></i> Ticket Details</h2>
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
    function loadIssues() {
        fetch('report_issue.php?ajax=get_issues&_t=' + new Date().getTime())
            .then(res => res.json())
            .then(data => { renderTable(data); document.getElementById('live-search').dispatchEvent(new Event('input')); });
    }
    
    function loadDropdowns(callback = null) {
        fetch('report_issue.php?ajax=get_dropdowns')
            .then(res => res.json())
            .then(data => {
                let astHtml = '<option value="">-- General / No Specific Asset --</option>';
                data.my_assets.forEach(a => { astHtml += `<option value="${a.AssetID}">${escapeHtml(a.AssetTag)} - ${escapeHtml(a.AssetName)}</option>`; });
                document.getElementById('asset_dropdown').innerHTML = astHtml;
                
                if (callback) callback();
            });
    }

    function renderTable(issues) {
        const container = document.getElementById('table-container');
        if (!issues.length) {
            container.innerHTML = `<div style="text-align: center; padding: 4rem 2rem;"><i class="fas fa-check-circle" style="font-size: 3rem; color: var(--success); margin-bottom: 1rem;"></i><h3 style="color: var(--text-primary);">No active issues</h3><p style="color: var(--text-secondary); margin-top:0.5rem;">Everything seems to be running smoothly.</p></div>`;
            return;
        }
        
        let html = `<table><thead><tr><th>Ticket ID</th><th>Asset / Summary</th><th>Priority</th><th>Status</th><th>Actions</th></tr></thead><tbody>`;
            
        issues.forEach(iss => {
            let statusClass = `status-${iss.Status.toLowerCase().replace(' ', '-')}`;
            let prioClass = `priority-${iss.Priority.toLowerCase()}`;
            let assetContext = iss.AssetName ? escapeHtml(iss.AssetTag + ' - ' + iss.AssetName) : 'General IT Issue';
            
            html += `
                <tr class="issue-row" data-search="${escapeHtml((iss.RequestType + ' ' + assetContext + ' ' + iss.Justification + ' ' + iss.Status).toLowerCase())}">
                    <td>
                        <div style="font-weight: 600; color: var(--brand-blue);">#TKT-${iss.RequestID}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary);">${new Date(iss.RequestDate).toLocaleDateString()}</div>
                    </td>
                    <td>
                        <div style="font-weight: 500;">${escapeHtml(iss.Justification)}</div>
                        <div style="font-size: 0.85rem; color: var(--text-secondary);"><i class="fas ${iss.AssetName ? 'fa-laptop' : 'fa-network-wired'}"></i> ${assetContext}</div>
                    </td>
                    <td><span class="badge ${prioClass}">${escapeHtml(iss.Priority)}</span></td>
                    <td><span class="badge ${statusClass}">${escapeHtml(iss.Status)}</span></td>
                    <td class="action-icons">
                        <button onclick="viewIssue(${iss.RequestID})" class="btn-icon" data-tooltip="View Details"><i class="fas fa-eye"></i></button>
                        ${iss.Status === 'Pending' ? `
                        <button onclick="openEditModal(${iss.RequestID})" class="btn-icon edit-btn" data-tooltip="Edit Details"><i class="fas fa-pen"></i></button>
                        <button onclick="deleteIssue(${iss.RequestID})" class="btn-icon delete-btn" data-tooltip="Withdraw Ticket"><i class="fas fa-trash"></i></button>
                        ` : ''}
                    </td>
                </tr>`;
        });
        html += `</tbody></table><div id="no-results-msg" style="display: none; text-align: center; padding: 3rem; color: var(--text-secondary);">No tickets match your search.</div>`;
        container.innerHTML = html;
    }

    document.getElementById('live-search').addEventListener('input', function() {
        const searchInput = this.value.toLowerCase();
        const rows = document.querySelectorAll('.issue-row');
        let visibleCount = 0;
        rows.forEach(row => {
            if (row.getAttribute('data-search').includes(searchInput) || row.innerText.toLowerCase().includes(searchInput)) { row.style.display = ''; visibleCount++; } 
            else { row.style.display = 'none'; }
        });
        const msg = document.getElementById('no-results-msg');
        if(msg) msg.style.display = (visibleCount === 0 && rows.length > 0) ? 'block' : 'none';
    });
    
    function openAddModal() {
        document.getElementById('issueForm').reset();
        document.getElementById('request_id').value = '';
        document.getElementById('modal-title').innerText = 'Report New Issue';
        document.getElementById('submit-btn').innerText = 'Submit Ticket';
        
        document.getElementById('form-loader').style.display = 'flex';
        document.getElementById('issueModal').style.display = 'flex';
        
        loadDropdowns(() => {
            document.getElementById('form-loader').style.display = 'none';
        });
    }

    function openEditModal(id) {
        document.getElementById('issueForm').reset();
        document.getElementById('modal-title').innerText = 'Edit Issue Ticket';
        document.getElementById('submit-btn').innerText = 'Update Ticket';
        document.getElementById('form-loader').style.display = 'flex';
        document.getElementById('issueModal').style.display = 'flex';

        loadDropdowns(() => {
            const formData = new FormData();
            formData.append('action', 'get_issue');
            formData.append('request_id', id);

            fetch('report_issue.php', { method: 'POST', body: formData })
            .then(res => res.json())
            .then(response => {
                if (response.success) {
                    const r = response.data;
                    document.getElementById('request_id').value = r.RequestID;
                    document.getElementById('req_type').value = r.RequestType;
                    document.getElementById('req_priority').value = r.Priority;
                    document.getElementById('asset_dropdown').value = r.AssetID || '';
                    document.getElementById('req_summary').value = r.Justification;
                    document.getElementById('req_desc').value = r.Specifications;

                    document.getElementById('form-loader').style.display = 'none';
                } else {
                    closeModal('issueModal');
                    Swal.fire('Error!', response.message, 'error');
                }
            });
        });
    }
    
    function viewIssue(id) {
        document.getElementById('viewModal').style.display = 'flex';
        document.getElementById('viewContent').innerHTML = '<div class="loading-container"><div class="spinner"></div></div>';

        const formData = new FormData();
        formData.append('action', 'get_issue');
        formData.append('request_id', id);

        fetch('report_issue.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let r = response.data;
                let statusClass = `status-${r.Status.toLowerCase().replace(' ', '-')}`;
                
                // Construct the Profile Side-by-Side Image
                let imageHtml = `<div class="asset-image-placeholder"><i class="fas fa-tools"></i></div>`;
                if(r.AssetPhoto && r.AssetPhoto.trim() !== '') {
                    imageHtml = `<img src="${escapeHtml(r.AssetPhoto)}" alt="Asset Photo" onerror="this.parentNode.innerHTML='<div class=\\'asset-image-placeholder\\'><i class=\\'fas fa-tools\\'></i></div>';">`;
                }

                let html = `
                    <div class="view-row" style="grid-column: 1 / -1; border-bottom: 1px solid var(--border-color); padding-bottom: 1rem; margin-bottom: 1.5rem; display:flex; justify-content:space-between; align-items:center;">
                        <div>
                            <div class="view-label">Ticket ID</div>
                            <div class="view-value" style="font-size: 1.4rem; font-weight:700; color: var(--brand-blue);">#TKT-${r.RequestID}</div>
                        </div>
                        <span class="badge ${statusClass}" style="font-size:0.9rem; padding: 0.4rem 1rem;">${escapeHtml(r.Status)}</span>
                    </div>
                    
                    <div class="asset-detail-layout">
                        <div class="asset-image-wrapper">
                            ${imageHtml}
                        </div>
                        
                        <div class="asset-info-content">
                            <div class="view-grid">
                                <div class="view-row"><div class="view-label">Date Reported</div><div class="view-value">${new Date(r.RequestDate).toLocaleString()}</div></div>
                                <div class="view-row"><div class="view-label">Type</div><div class="view-value">${escapeHtml(r.RequestType)}</div></div>
                                <div class="view-row"><div class="view-label">Priority</div><div class="view-value">${escapeHtml(r.Priority)}</div></div>
                                <div class="view-row"><div class="view-label">Affected Asset</div><div class="view-value" style="font-weight:600;">${r.AssetName ? escapeHtml(r.AssetTag + ' - ' + r.AssetName) : 'General Issue'}</div></div>
                                
                                <div class="view-row" style="grid-column: 1 / -1;"><div class="view-label">Issue Summary</div><div class="view-value" style="font-weight:600; color:var(--danger);">${escapeHtml(r.Justification) || '-'}</div></div>
                                <div class="view-row" style="grid-column: 1 / -1;"><div class="view-label">Detailed Description</div><div class="view-value" style="background:#f8fafc; padding:0.75rem; border-radius:0.5rem; border:1px solid var(--border-color); white-space: pre-wrap;">${escapeHtml(r.Specifications) || '-'}</div></div>
                            </div>
                        </div>
                    </div>
                    `;
                
                if (r.Status !== 'Pending') {
                    html += `
                        <div class="view-row" style="margin-top:1.5rem; padding-top:1.5rem; border-top:1px dashed var(--border-color);">
                            <div class="view-label" style="color:var(--brand-blue);"><i class="fas fa-user-shield" style="margin-right:4px;"></i> Admin Updates</div>
                        </div>
                        <div class="view-grid">
                            <div class="view-row"><div class="view-label">Processed Date</div><div class="view-value">${r.ApprovalDate ? new Date(r.ApprovalDate).toLocaleString() : '-'}</div></div>
                            <div class="view-row"><div class="view-label">Processed By</div><div class="view-value">${escapeHtml(r.ApproverName) || '-'}</div></div>
                            <div class="view-row" style="grid-column: 1 / -1;"><div class="view-label">Resolution / Comments</div><div class="view-value" style="background:#f8fafc; padding:1rem; border-radius:0.5rem; border:1px solid var(--border-color); white-space: pre-wrap;">${escapeHtml(r.AdminComments ?? r.ApprovalComments) || 'No comments provided.'}</div></div>
                        </div>
                    `;
                }

                document.getElementById('viewContent').innerHTML = html;
            } else {
                closeModal('viewModal');
                Swal.fire('Error!', response.message, 'error');
            }
        });
    }

    function deleteIssue(id) {
        Swal.fire({
            title: 'Withdraw Ticket?',
            text: `Are you sure you want to withdraw and delete ticket #TKT-${id}?`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            confirmButtonText: 'Yes, Withdraw'
        }).then((result) => {
            if (result.isConfirmed) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('request_id', id);

                fetch('report_issue.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(response => {
                    if (response.success) { Swal.fire('Withdrawn!', response.message, 'success'); loadIssues(); } 
                    else { Swal.fire('Error!', response.message, 'error'); }
                });
            }
        });
    }
    
    function closeModal(modalId) { document.getElementById(modalId).style.display = 'none'; }
    
    // Form Submit (Create & Update)
    document.getElementById('issueForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('submit-btn');
        const origText = btn.innerText;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
        btn.disabled = true;

        fetch('report_issue.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Success!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                closeModal('issueModal'); loadIssues();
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
    document.addEventListener('DOMContentLoaded', loadIssues);
</script>
</body>
</html>