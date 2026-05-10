<?php
// inventory_audit.php
session_start();
require_once 'db.php';

// Check if user is logged in (Admin only for audits)
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Admin') {
    if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower($_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') {
        echo json_encode(['success' => false, 'message' => 'Unauthorized']);
        exit;
    }
    header('Location: index.php');
    exit();
}

$user_id = $_SESSION['user_id'];
$action = $_GET['action'] ?? $_POST['action'] ?? '';

// Handle AJAX: Fetch assets for the audit checklist
if ($action === 'get_audit_list') {
    $location_id = $_GET['location_id'] ?? '';
    $location_type = $_GET['location_type'] ?? '';
    $category_id = $_GET['category_id'] ?? '';
    
    // We only audit assets that are supposed to be physically present (Available, Assigned, or Under Maintenance)
    $where = ["a.IsActive = 1", "a.Status IN ('Available', 'Assigned', 'Under Maintenance')"];
    $params = [];
    $types = "";
    
    // Smart Location Filtering
    if (!empty($location_id)) {
        $where[] = "(a.LocationID = ? OR u.LocationID = ?)"; // Check asset location or assigned user's location
        array_push($params, $location_id, $location_id);
        $types .= "ii";
    } elseif (!empty($location_type)) {
        $where[] = "(a.LocationID IN (SELECT LocationID FROM AssetLocations WHERE LocationType = ?) OR u.LocationID IN (SELECT LocationID FROM AssetLocations WHERE LocationType = ?))";
        array_push($params, $location_type, $location_type);
        $types .= "ss";
    }

    if (!empty($category_id)) {
        $where[] = "a.CategoryID = ?";
        $params[] = $category_id;
        $types .= "i";
    }
    
    $whereClause = implode(" AND ", $where);
    
    $sql = "SELECT a.AssetID, a.AssetTag, a.AssetName, a.Status, a.Condition, a.LastAuditedDate, 
                   COALESCE(u.FullName, u.Username) as AssignedTo, l.LocationName
            FROM Assets a
            LEFT JOIN Users u ON a.AssignedTo = u.UserID
            LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID
            WHERE $whereClause
            ORDER BY a.AssetTag ASC";
            
    $stmt = $conn->prepare($sql);
    if (!empty($params)) {
        $stmt->bind_param($types, ...$params);
    }
    
    $stmt->execute();
    $result = $stmt->get_result();
    
    $data = [];
    while ($row = $result->fetch_assoc()) {
        $data[] = $row;
    }
    
    header('Content-Type: application/json');
    echo json_encode(['success' => true, 'data' => $data]);
    exit();
}

// Handle AJAX: Submit the Audit Results
if ($action === 'submit_audit') {
    $raw_data = file_get_contents('php://input');
    $audit_data = json_decode($raw_data, true);
    
    if (!$audit_data || !is_array($audit_data)) {
        echo json_encode(['success' => false, 'message' => 'Invalid audit data received.']);
        exit();
    }
    
    $conn->begin_transaction();
    try {
        $current_date = date('Y-m-d H:i:s');
        
        $stmt_verify = $conn->prepare("UPDATE Assets SET LastAuditedDate = ? WHERE AssetID = ?");
        $stmt_missing = $conn->prepare("UPDATE Assets SET Status = 'Lost', LastAuditedDate = ? WHERE AssetID = ?");
        $stmt_damaged = $conn->prepare("UPDATE Assets SET `Condition` = 'Damaged', LastAuditedDate = ? WHERE AssetID = ?");
        $stmt_incident = $conn->prepare("INSERT INTO AssetIncidents (AssetID, ReportedBy, IncidentType, Description, Status, ReportDate) VALUES (?, ?, ?, ?, 'Pending', ?)");
        
        $verified_count = 0;
        $incident_count = 0;

        foreach ($audit_data as $item) {
            $id = intval($item['asset_id']);
            $status = $item['audit_status']; // 'Verified', 'Missing', or 'Damaged'
            $notes = trim($item['notes']);
            
            if ($status === 'Verified') {
                $stmt_verify->bind_param("si", $current_date, $id);
                $stmt_verify->execute();
                $verified_count++;
            } 
            elseif ($status === 'Missing') {
                $stmt_missing->bind_param("si", $current_date, $id);
                $stmt_missing->execute();
                
                $inc_type = 'Lost';
                $desc = "Asset flagged as MISSING during inventory audit. " . ($notes ? "Notes: $notes" : "");
                $stmt_incident->bind_param("iisss", $id, $user_id, $inc_type, $desc, $current_date);
                $stmt_incident->execute();
                $incident_count++;
            } 
            elseif ($status === 'Damaged') {
                $stmt_damaged->bind_param("si", $current_date, $id);
                $stmt_damaged->execute();
                
                $inc_type = 'Damaged';
                $desc = "Asset flagged as DAMAGED during inventory audit. " . ($notes ? "Notes: $notes" : "");
                $stmt_incident->bind_param("iisss", $id, $user_id, $inc_type, $desc, $current_date);
                $stmt_incident->execute();
                $incident_count++;
            }
        }
        
        $conn->commit();
        echo json_encode([
            'success' => true, 
            'message' => "Audit complete! $verified_count assets verified. $incident_count incidents automatically reported."
        ]);
    } catch (Exception $e) {
        $conn->rollback();
        echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
    }
    exit();
}

// Pre-fetch Dropdowns
$locTypesQuery = $conn->query("SELECT DISTINCT LocationType FROM AssetLocations WHERE LocationType IS NOT NULL AND LocationType != '' AND IsActive = 1 ORDER BY LocationType");
$locationTypesHtml = "<option value=''>-- All Types --</option>";
while($row = $locTypesQuery->fetch_assoc()) {
    $type = htmlspecialchars($row['LocationType']);
    $locationTypesHtml .= "<option value='{$type}'>{$type}</option>";
}

$locQuery = $conn->query("SELECT LocationID, LocationName, LocationType FROM AssetLocations WHERE IsActive = 1 ORDER BY LocationName");
$locationNamesHtml = "<option value=''>-- All Locations --</option>";
while($row = $locQuery->fetch_assoc()) {
    $locId = $row['LocationID'];
    $locName = htmlspecialchars($row['LocationName']);
    $locType = htmlspecialchars($row['LocationType']);
    $locationNamesHtml .= "<option value='{$locId}' data-type='{$locType}'>{$locName}</option>";
}

$categories = $conn->query("SELECT CategoryID, CategoryName FROM AssetCategories ORDER BY CategoryName");
$catOptions = "<option value=''>-- All Categories --</option>";
while($cat = $categories->fetch_assoc()) { $catOptions .= "<option value='{$cat['CategoryID']}'>".htmlspecialchars($cat['CategoryName'])."</option>"; }
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inventory Audit - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7;
            --success: #10b981; --warning: #f59e0b; --danger: #ef4444;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; transition: all 0.3s ease; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; gap: 1rem; align-items: flex-end; flex-wrap: wrap; }
        
        .form-group { display: flex; flex-direction: column; flex: 1; min-width: 200px; }
        .form-group label { font-size: 0.85rem; font-weight: 600; margin-bottom: 0.4rem; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.05em; }
        .form-group select { padding: 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); outline: none; cursor: pointer; }
        .form-group select:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .btn { border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; font-size: 0.95rem; color: white;}
        .btn-primary { background: var(--brand-blue); }
        .btn-primary:hover:not(:disabled) { background: var(--brand-blue-hover); }
        .btn-success { background: var(--success); }
        .btn-success:hover:not(:disabled) { background: #059669; }
        .btn-secondary { background: #64748b; color: white; }
        .btn-secondary:hover:not(:disabled) { background: #475569; }
        .btn:disabled { opacity: 0.6; cursor: not-allowed; }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow: hidden; margin-bottom: 2rem; display: none; }
        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 1rem 1.25rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; }
        
        .audit-radio-group { display: flex; gap: 0.5rem; }
        .audit-radio-label {
            padding: 0.4rem 0.75rem; border-radius: 0.375rem; border: 1px solid var(--border-color);
            font-size: 0.85rem; font-weight: 600; cursor: pointer; transition: 0.2s; color: var(--text-secondary);
            background: #f8fafc; display: flex; align-items: center; gap: 4px;
        }
        .audit-radio-label input { display: none; }
        
        /* Radio button active states */
        .audit-radio-label:has(input[value="Verified"]:checked) { background: #ecfdf5; border-color: #10b981; color: #059669; }
        .audit-radio-label:has(input[value="Missing"]:checked) { background: #fef2f2; border-color: #ef4444; color: #dc2626; }
        .audit-radio-label:has(input[value="Damaged"]:checked) { background: #fffbeb; border-color: #f59e0b; color: #d97706; }

        .audit-notes { width: 100%; padding: 0.5rem; border: 1px solid var(--border-color); border-radius: 0.375rem; font-family: 'Inter', sans-serif; font-size: 0.85rem; outline: none; }
        .audit-notes:focus { border-color: var(--brand-blue); }

        .audit-footer { padding: 1.5rem; background: #f8fafc; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem;}

        .loading-container { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 4rem; color: var(--text-secondary); display: none;}
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .empty-state { text-align: center; padding: 4rem 2rem; color: var(--text-secondary); }
        .empty-state i { font-size: 3.5rem; color: #cbd5e1; margin-bottom: 1rem; }

        .print-header { display: none; margin-bottom: 1.5rem; text-align: center; }
        .print-header h2 { font-size: 1.8rem; font-weight: 700; color: #000; margin-bottom: 0.5rem; }
        .print-header p { font-size: 1rem; color: #333; }

        @media (max-width: 768px) { .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } }

        /* --- PRINT CSS --- */
        @media print {
            @page { margin: 1cm; size: landscape; }
            body { background: white; color: black; font-size: 10pt; }
            
            /* Hide UI Elements */
            .sidebar, .header, .controls-card, .audit-footer, .sidebar-toggle, .sidebar-overlay { display: none !important; }
            
            /* Reset Layout */
            .main-content { margin: 0 !important; width: 100% !important; padding: 0 !important; }
            .dashboard-container { min-height: auto; }
            .table-card { box-shadow: none !important; border: none !important; margin: 0 !important; overflow: visible !important; display: block !important;}
            
            /* Show Print Header */
            .print-header { display: block !important; }
            
            /* Table Formatting */
            table { border-collapse: collapse; width: 100%; border: 1.5px solid #000; page-break-inside: auto; }
            tr { page-break-inside: avoid; page-break-after: auto; }
            th, td { border: 1px solid #000 !important; padding: 0.5rem !important; vertical-align: top; }
            th { background-color: #e2e8f0 !important; color: #000 !important; font-weight: bold; -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            
            /* Transform interactive inputs to writing blanks */
            .audit-notes { border: none !important; border-bottom: 1px dashed #000 !important; border-radius: 0 !important; background: transparent !important; height: 1.5rem; display: inline-block; box-shadow: none !important;}
            .audit-notes::placeholder { color: transparent; }
            
            /* Transform Radio Buttons to empty checkboxes for physical ticking */
            .audit-radio-group { display: flex; flex-direction: column; gap: 0.2rem; }
            .audit-radio-label { border: none !important; background: transparent !important; padding: 0 !important; color: #000 !important; gap: 8px;}
            .audit-radio-label i { display: none !important; } /* Hide FontAwesome icons */
            .audit-radio-label input[type="radio"] { display: inline-block !important; appearance: auto !important; -webkit-appearance: checkbox !important; width: 14px; height: 14px; border: 1px solid #000; }
            
            /* Clean up colors */
            * { -webkit-print-color-adjust: exact !important; print-color-adjust: exact !important; }
            td div { color: #000 !important; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-clipboard-check" style="color: var(--brand-blue);"></i> Inventory Audit</h1>
                <p>Generate checklists and physically verify the presence and condition of assets.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="form-group">
                <label>Location Type</label>
                <select id="audit_location_type">
                    <?= $locationTypesHtml ?>
                </select>
            </div>
            <div class="form-group">
                <label>Location Name</label>
                <select id="audit_location">
                    <?= $locationNamesHtml ?>
                </select>
            </div>
            <div class="form-group">
                <label>Asset Category (Optional)</label>
                <select id="audit_category">
                    <?= $catOptions ?>
                </select>
            </div>
            <button class="btn btn-primary" onclick="generateChecklist()" id="btn-generate" style="height: 42px;">
                <i class="fas fa-list"></i> Generate Checklist
            </button>
        </div>

        <div class="loading-container" id="loader">
            <div class="spinner"></div>
            <p style="margin-top: 1rem;">Building checklist...</p>
        </div>

        <div class="table-card" id="audit-card">
            
            <div class="print-header" id="print-header-container">
                <h2>Physical Inventory Audit Checklist</h2>
                <p id="print-header-details">Date: <?php echo date('Y-m-d'); ?> | Location: [Location] | Category: [Category]</p>
            </div>

            <form id="audit-form">
                <div style="overflow-x: auto;">
                    <table>
                        <thead>
                            <tr>
                                <th style="width: 25%;">Asset Information</th>
                                <th style="width: 20%;">Current Assignment</th>
                                <th style="width: 15%;">Last Audited</th>
                                <th style="width: 15%;">Audit Status</th>
                                <th style="width: 25%;">Discrepancy Notes</th>
                            </tr>
                        </thead>
                        <tbody id="audit-table-body">
                            </tbody>
                    </table>
                </div>
                <div class="audit-footer">
                    <button type="button" class="btn btn-secondary" onclick="window.print()" style="margin-right: auto;">
                        <i class="fas fa-print"></i> Print Form
                    </button>
                    <button type="submit" class="btn btn-success" id="btn-submit">
                        <i class="fas fa-check-double"></i> Submit Audit Results
                    </button>
                </div>
            </form>
        </div>

        <div class="table-card" id="empty-card" style="display: block; box-shadow: none; border: 1px dashed var(--border-color); background: transparent;">
            <div class="empty-state">
                <i class="fas fa-search-location"></i>
                <h3 style="color: var(--text-primary); margin-bottom: 0.5rem;">Ready to Audit</h3>
                <p>Select a location scope or category above to generate your verification checklist.</p>
            </div>
        </div>
    </div>
</div>

<script>
    let currentChecklist = [];

    // Setup dependent Location Type dropdowns
    function setupLocationDropdowns() {
        const locTypeFilter = document.getElementById('audit_location_type');
        const locNameFilter = document.getElementById('audit_location');
        
        if (!locTypeFilter || !locNameFilter) return;

        const allOptions = Array.from(locNameFilter.querySelectorAll('option'));

        locTypeFilter.addEventListener('change', function() {
            const selectedType = this.value;
            locNameFilter.innerHTML = '';
            
            allOptions.forEach(opt => {
                if (opt.value === '' || selectedType === '' || opt.getAttribute('data-type') === selectedType) {
                    locNameFilter.appendChild(opt);
                }
            });
            locNameFilter.value = ''; 
        });
    }

    document.addEventListener('DOMContentLoaded', setupLocationDropdowns);

    function generateChecklist() {
        const locationTypeSelect = document.getElementById('audit_location_type');
        const locationSelect = document.getElementById('audit_location');
        const categorySelect = document.getElementById('audit_category');
        
        const locationType = locationTypeSelect.value;
        const locationId = locationSelect.value;
        const categoryId = categorySelect.value;

        if (!locationId && !locationType && !categoryId) {
            Swal.fire('Required', 'Please select a location scope or category to audit.', 'info');
            return;
        }

        // Set Print Header Text dynamically
        let locName = 'All Locations';
        if (locationId) {
            locName = locationSelect.options[locationSelect.selectedIndex].text;
        } else if (locationType) {
            locName = 'All ' + locationTypeSelect.options[locationTypeSelect.selectedIndex].text;
        }
        
        const catName = categoryId ? categorySelect.options[categorySelect.selectedIndex].text : 'All Categories';
        const dateStr = new Date().toLocaleDateString('en-US', { year: 'numeric', month: 'long', day: 'numeric' });
        
        document.getElementById('print-header-details').innerText = `Date: ${dateStr} | Scope: ${locName} | Category: ${catName}`;
        document.title = `Audit_${locName.replace(/\s+/g, '_')}_${catName.replace(/\s+/g, '_')}`;

        document.getElementById('empty-card').style.display = 'none';
        document.getElementById('audit-card').style.display = 'none';
        document.getElementById('loader').style.display = 'flex';
        
        const btn = document.getElementById('btn-generate');
        btn.disabled = true;

        fetch(`inventory_audit.php?action=get_audit_list&location_type=${encodeURIComponent(locationType)}&location_id=${locationId}&category_id=${categoryId}`)
            .then(res => res.json())
            .then(response => {
                if (response.success) {
                    currentChecklist = response.data;
                    renderChecklist();
                } else {
                    Swal.fire('Error', 'Failed to fetch assets.', 'error');
                }
            })
            .finally(() => {
                document.getElementById('loader').style.display = 'none';
                btn.disabled = false;
            });
    }

    function renderChecklist() {
        const tbody = document.getElementById('audit-table-body');
        
        if (currentChecklist.length === 0) {
            document.getElementById('empty-card').innerHTML = `
                <div class="empty-state">
                    <i class="fas fa-box-open"></i>
                    <h3 style="color: var(--text-primary); margin-bottom: 0.5rem;">No Assets Found</h3>
                    <p>There are no active assets assigned to this scope.</p>
                </div>`;
            document.getElementById('empty-card').style.display = 'block';
            return;
        }

        let html = '';
        currentChecklist.forEach(asset => {
            const lastAudit = asset.LastAuditedDate ? new Date(asset.LastAuditedDate).toLocaleDateString() : '<span style="color: var(--warning);"><i class="fas fa-exclamation-triangle"></i> Never</span>';
            
            html += `
                <tr data-asset-id="${asset.AssetID}">
                    <td>
                        <div style="font-weight: 700; color: var(--brand-blue);">${escapeHtml(asset.AssetTag)}</div>
                        <div style="font-weight: 600; color: var(--text-primary); margin-top: 2px;">${escapeHtml(asset.AssetName)}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 2px;">Sys Status: ${escapeHtml(asset.Status)}</div>
                    </td>
                    <td>
                        <div style="font-weight: 500;"><i class="fas fa-user" style="color:var(--text-secondary); margin-right:4px;"></i>${escapeHtml(asset.AssignedTo || 'Unassigned')}</div>
                        <div style="font-size: 0.8rem; color: var(--text-secondary); margin-top: 2px;">Loc: ${escapeHtml(asset.LocationName || 'N/A')}</div>
                    </td>
                    <td style="font-size: 0.9rem; font-weight: 500;">
                        ${lastAudit}
                    </td>
                    <td>
                        <div class="audit-radio-group">
                            <label class="audit-radio-label">
                                <input type="radio" name="status_${asset.AssetID}" value="Verified" checked>
                                <i class="fas fa-check"></i> Verified
                            </label>
                            <label class="audit-radio-label">
                                <input type="radio" name="status_${asset.AssetID}" value="Missing">
                                <i class="fas fa-times"></i> Missing
                            </label>
                            <label class="audit-radio-label">
                                <input type="radio" name="status_${asset.AssetID}" value="Damaged">
                                <i class="fas fa-unlink"></i> Damaged
                            </label>
                        </div>
                    </td>
                    <td>
                        <input type="text" class="audit-notes" name="notes_${asset.AssetID}" placeholder="Optional details...">
                    </td>
                </tr>
            `;
        });

        tbody.innerHTML = html;
        document.getElementById('audit-card').style.display = 'block';
    }

    document.getElementById('audit-form').addEventListener('submit', function(e) {
        e.preventDefault();
        
        Swal.fire({
            title: 'Submit Audit Results?',
            text: "Missing or Damaged items will automatically create Incident Reports and alter the asset's system status. This cannot be undone automatically.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#10b981',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Yes, Submit Audit'
        }).then((result) => {
            if (result.isConfirmed) {
                processAuditSubmission();
            }
        });
    });

    function processAuditSubmission() {
        const btn = document.getElementById('btn-submit');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
        btn.disabled = true;

        const payload = [];
        currentChecklist.forEach(asset => {
            const statusNode = document.querySelector(`input[name="status_${asset.AssetID}"]:checked`);
            const notesNode = document.querySelector(`input[name="notes_${asset.AssetID}"]`);
            
            if (statusNode) {
                payload.push({
                    asset_id: asset.AssetID,
                    audit_status: statusNode.value,
                    notes: notesNode ? notesNode.value : ''
                });
            }
        });

        fetch('inventory_audit.php?action=submit_audit', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire('Audit Complete!', response.message, 'success');
                document.getElementById('audit-card').style.display = 'none';
                document.getElementById('empty-card').style.display = 'block';
                currentChecklist = []; 
                document.title = 'Inventory Audit - AssetFlow'; 
                document.getElementById('audit_location').value = '';
                document.getElementById('audit_location_type').value = '';
                document.getElementById('audit_category').value = '';
            } else {
                Swal.fire('Error', response.message, 'error');
            }
        })
        .catch(err => {
            Swal.fire('Network Error', 'Failed to submit audit.', 'error');
        })
        .finally(() => {
            btn.innerHTML = origText;
            btn.disabled = false;
        });
    }

    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
</script>
</body>
</html>