 <?php
// my_incidents.php
session_start();
require_once 'db.php';

if (!isset($_SESSION['user_id'])) {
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

// --- BACKEND: HANDLE CRUD AJAX REQUESTS ---
if ($_SERVER['REQUEST_METHOD'] == 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // Helper: Handle File Upload
    $photo_path = NULL;
    if (isset($_FILES['incident_photo']) && $_FILES['incident_photo']['error'] === UPLOAD_ERR_OK) {
        $upload_dir = 'uploads/incidents/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
        
        $file_ext = strtolower(pathinfo($_FILES['incident_photo']['name'], PATHINFO_EXTENSION));
        $allowed_exts = ['jpg', 'jpeg', 'png', 'webp'];
        
        if (in_array($file_ext, $allowed_exts)) {
            $filename = 'inc_' . time() . '_' . uniqid() . '.' . $file_ext;
            $dest_path = $upload_dir . $filename;
            if (move_uploaded_file($_FILES['incident_photo']['tmp_name'], $dest_path)) {
                $photo_path = $dest_path;
            }
        }
    }

    if ($action == 'create') {
        $asset_id = intval($_POST['asset_id']);
        $incident_type = $_POST['incident_type']; 
        $incident_date = !empty($_POST['incident_date']) ? $_POST['incident_date'] : NULL;
        $incident_time = !empty($_POST['incident_time']) ? $_POST['incident_time'] : NULL;
        $description = trim($_POST['description']);

        $conn->begin_transaction();
        try {
            // Insert incident with Date, Time, and Photo
            $stmt = $conn->prepare("INSERT INTO AssetIncidents (AssetID, ReportedBy, IncidentType, IncidentDate, IncidentTime, Description, IncidentPhoto, Status) VALUES (?, ?, ?, ?, ?, ?, ?, 'Pending')");
            $stmt->bind_param("iisssss", $asset_id, $user_id, $incident_type, $incident_date, $incident_time, $description, $photo_path);
            $stmt->execute();
            $incident_id = $conn->insert_id;

            // Update Asset Status
            $new_status = ($incident_type === 'Lost') ? 'Lost' : 'Damaged';
            $update_stmt = $conn->prepare("UPDATE Assets SET Status = ? WHERE AssetID = ?");
            $update_stmt->bind_param("si", $new_status, $asset_id);
            $update_stmt->execute();
            
            // Audit Log
            $photo_note = $photo_path ? " (Photo Attached)" : "";
            recordAuditLog($conn, $asset_id, 'UPDATE', $user_id, "Filed Incident Report #INC-{$incident_id} ({$incident_type}) occurring on {$incident_date} at {$incident_time}{$photo_note}. Asset marked as {$new_status}.");

            $conn->commit();
            echo json_encode(['success' => true, 'message' => 'Incident reported successfully.']);
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $e->getMessage()]);
        }
        exit();
    }

    if ($action == 'update') {
        $incident_id = intval($_POST['incident_id']);
        $incident_type = $_POST['incident_type'];
        $incident_date = !empty($_POST['incident_date']) ? $_POST['incident_date'] : NULL;
        $incident_time = !empty($_POST['incident_time']) ? $_POST['incident_time'] : NULL;
        $description = trim($_POST['description']);

        $check = $conn->prepare("SELECT AssetID FROM AssetIncidents WHERE IncidentID = ? AND ReportedBy = ?");
        $check->bind_param("ii", $incident_id, $user_id);
        $check->execute();
        $res = $check->get_result()->fetch_assoc();

        if ($res) {
            if ($photo_path) {
                $stmt = $conn->prepare("UPDATE AssetIncidents SET IncidentType = ?, IncidentDate = ?, IncidentTime = ?, Description = ?, IncidentPhoto = ? WHERE IncidentID = ? AND ReportedBy = ? AND Status = 'Pending'");
                $stmt->bind_param("sssssii", $incident_type, $incident_date, $incident_time, $description, $photo_path, $incident_id, $user_id);
            } else {
                $stmt = $conn->prepare("UPDATE AssetIncidents SET IncidentType = ?, IncidentDate = ?, IncidentTime = ?, Description = ? WHERE IncidentID = ? AND ReportedBy = ? AND Status = 'Pending'");
                $stmt->bind_param("ssssii", $incident_type, $incident_date, $incident_time, $description, $incident_id, $user_id);
            }
            
            if ($stmt->execute() && $stmt->affected_rows > 0) {
                $new_status = ($incident_type === 'Lost') ? 'Lost' : 'Damaged';
                $update_asset = $conn->prepare("UPDATE Assets SET Status = ? WHERE AssetID = ?");
                $update_asset->bind_param("si", $new_status, $res['AssetID']);
                $update_asset->execute();

                $photo_note = $photo_path ? " (New Photo Attached)" : "";
                recordAuditLog($conn, $res['AssetID'], 'UPDATE', $user_id, "Updated details for Incident Report #INC-{$incident_id}{$photo_note}.");
                echo json_encode(['success' => true, 'message' => 'Report updated successfully.']);
            } else {
                echo json_encode(['success' => false, 'message' => 'Could not update. It may have already progressed in the approval process.']);
            }
        } else {
            echo json_encode(['success' => false, 'message' => 'Incident not found.']);
        }
        exit();
    }

    if ($action == 'delete') {
        $incident_id = intval($_POST['incident_id']);
        $asset_id = intval($_POST['asset_id']);

        $conn->begin_transaction();
        try {
            // Update to cancelled instead of hard delete to keep the audit trail intact
            $stmt = $conn->prepare("UPDATE AssetIncidents SET Status = 'Cancelled' WHERE IncidentID = ? AND ReportedBy = ? AND Status IN ('Pending', 'Evaluated', 'Noted', 'Budget Noted')");
            $stmt->bind_param("ii", $incident_id, $user_id);
            $stmt->execute();

            if ($stmt->affected_rows > 0) {
                // Revert asset status back to Assigned
                $revert_stmt = $conn->prepare("UPDATE Assets SET Status = 'Assigned' WHERE AssetID = ?");
                $revert_stmt->bind_param("i", $asset_id);
                $revert_stmt->execute();
                
                recordAuditLog($conn, $asset_id, 'UPDATE', $user_id, "Cancelled Incident Report #INC-{$incident_id}. Asset reverted to 'Assigned' status.");

                $conn->commit();
                echo json_encode(['success' => true, 'message' => 'Report cancelled. Asset status reverted to Assigned.']);
            } else {
                $conn->rollback();
                echo json_encode(['success' => false, 'message' => 'Cannot cancel. Report has already been finally approved or resolved.']);
            }
        } catch (Exception $e) {
            $conn->rollback();
            echo json_encode(['success' => false, 'message' => 'Database error.']);
        }
        exit();
    }
    
    // FETCH SINGLE INCIDENT FOR VIEW MODAL
    if ($action == 'get_incident') {
        $incident_id = intval($_POST['incident_id']);
        
        $stmt = $conn->prepare("
            SELECT i.*, 
                   a.AssetName, a.AssetTag, a.AssetPhoto, a.ImagePath,
                   c.CategoryName,
                   COALESCE(uE.FullName, uE.Username) as EvaluatorName,
                   COALESCE(uN.FullName, uN.Username) as NoterName,
                   COALESCE(uB.FullName, uB.Username) as BudgetNoterName,
                   COALESCE(uA.FullName, uA.Username) as ApproverName
            FROM AssetIncidents i
            JOIN Assets a ON i.AssetID = a.AssetID
            LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID
            LEFT JOIN Users uE ON i.EvaluatedBy = uE.UserID
            LEFT JOIN Users uN ON i.NotedBy = uN.UserID
            LEFT JOIN Users uB ON i.BudgetNotedBy = uB.UserID
            LEFT JOIN Users uA ON i.ApprovedBy = uA.UserID
            WHERE i.IncidentID = ? AND i.ReportedBy = ?
        ");
        $stmt->bind_param("ii", $incident_id, $user_id);
        $stmt->execute();
        $incident = $stmt->get_result()->fetch_assoc();
        
        if ($incident) {
            recordAuditLog($conn, $incident['AssetID'], 'VIEW', $user_id, "Employee viewed details for Incident #INC-$incident_id.");
            
            // Check for associated maintenance (created after the report)
            $maint_stmt = $conn->prepare("
                SELECT MaintenanceID, Status as MaintStatus, MaintenanceType, MaintenanceDate, PerformedBy, Cost as MaintCost, Notes as MaintNotes 
                FROM AssetMaintenance 
                WHERE AssetID = ? AND CreatedAt >= ? 
                ORDER BY MaintenanceID DESC LIMIT 1
            ");
            $maint_stmt->bind_param("is", $incident['AssetID'], $incident['ReportDate']);
            $maint_stmt->execute();
            $maint = $maint_stmt->get_result()->fetch_assoc();
            
            if ($maint) {
                $incident['Maintenance'] = $maint;
            }
            
            echo json_encode(['success' => true, 'data' => $incident]);
        } else {
            echo json_encode(['success' => false, 'message' => 'Incident not found or access denied.']);
        }
        exit();
    }
}

// READ ALL INCIDENTS FOR TABLE
if (isset($_GET['ajax']) && $_GET['ajax'] == 'get_reports') {
    $stmt = $conn->prepare("
        SELECT i.*, a.AssetTag, a.AssetName 
        FROM AssetIncidents i 
        JOIN Assets a ON i.AssetID = a.AssetID 
        WHERE i.ReportedBy = ? 
        ORDER BY i.ReportDate DESC
    ");
    $stmt->bind_param("i", $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    $reports = [];
    while ($row = $result->fetch_assoc()) { $reports[] = $row; }
    header('Content-Type: application/json');
    echo json_encode($reports);
    exit();
}

$stmt = $conn->prepare("SELECT AssetID, AssetTag, AssetName FROM Assets WHERE AssignedTo = ? AND IsActive = 1 AND Status NOT IN ('Lost')");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$user_assets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>My Incidents - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7; --brand-blue-light: #e0f2fe;
            --danger: #ef4444; --warning: #f59e0b; --success: #10b981; --modal-overlay: rgba(15, 23, 42, 0.5);
        }
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', sans-serif; }
        body { background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; display: flex; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; }
        
        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }
        
        .btn-primary { background: var(--danger); color: white; border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; transition: 0.2s; display: inline-flex; align-items: center; gap: 0.5rem; box-shadow: 0 4px 6px -1px rgba(239, 68, 68, 0.2); }
        .btn-primary:hover { background: #dc2626; transform: translateY(-1px); box-shadow: 0 6px 8px -1px rgba(239, 68, 68, 0.3); }

        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.25rem 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; gap: 1rem; align-items: center; }
        .search-box { flex: 1; position: relative; }
        .search-box i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); }
        .search-box input { width: 100%; padding: 0.75rem 1rem 0.75rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.95rem; outline: none; transition: 0.2s; background: #fff;}
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-height: 300px; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.85rem; text-transform: uppercase; background: #f8fafc; }
        tr.incident-row { transition: 0.2s; }
        tr.incident-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.35rem 0.75rem; border-radius: 2rem; font-size: 0.75rem; font-weight: 600; display: inline-block; border: 1px solid transparent; }
        .badge-pending { background: #f8fafc; color: #64748b; border-color: #e2e8f0; }
        .badge-evaluated { background: #fffbeb; color: #d97706; border-color: #fde68a; }
        .badge-noted { background: #f0f9ff; color: #0284c7; border-color: #bae6fd; }
        .badge-budget-noted { background: #faf5ff; color: #4f46e5; border-color: #c7d2fe; }
        .badge-approved { background: #ecfdf5; color: #10b981; border-color: #6ee7b7; }
        .badge-rejected { background: #fef2f2; color: #dc2626; border-color: #fecaca; }
        .badge-progress { background: #f3e8ff; color: #8b5cf6; border-color: #ddd6fe; }
        .badge-resolved { background: #ecfdf5; color: #10b981; border-color: #6ee7b7; }
        .badge-cancelled { background: #f1f5f9; color: #475569; border-color: #cbd5e1; text-decoration: line-through; }
        
        .type-pill { display: inline-flex; align-items: center; gap: 6px; padding: 0.25rem 0.75rem; border-radius: 0.375rem; font-size: 0.8rem; font-weight: 600; }
        .type-damaged { background: #fef2f2; color: #dc2626; border: 1px solid #fecaca; }
        .type-lost { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }

        /* Maintenance Specific Badges inside modal */
        .status-scheduled { color: #d97706; border-color: #fde68a; background: #fffbeb; }
        .status-in-progress { color: #0284c7; border-color: #bae6fd; background: #f0f9ff; }
        .status-completed { color: #059669; border-color: #a7f3d0; background: #ecfdf5; }
        .status-retired { color: #dc2626; border-color: #fca5a5; background: #fef2f2; }

        .btn-icon { background: #f1f5f9; border: none; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-size: 0.95rem; width: 36px; height: 36px; border-radius: 0.5rem; display: inline-flex; align-items: center; justify-content: center; margin-right: 4px; }
        .btn-icon:hover { background: #e2e8f0; color: var(--text-primary); }
        .btn-icon.view:hover { background: var(--brand-blue-light); color: var(--brand-blue); box-shadow: 0 2px 4px rgba(14, 165, 233, 0.2);}
        .btn-icon.edit:hover { background: #fef3c7; color: #d97706; }
        .btn-icon.delete:hover { background: #fee2e2; color: var(--danger); box-shadow: 0 2px 4px rgba(220, 38, 38, 0.2);}

        .loading-container { display: flex; flex-direction: column; align-items: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        /* Custom Tooltips */
        [data-tooltip] { position: relative; cursor: pointer; }
        [data-tooltip]::before { content: attr(data-tooltip); position: absolute; bottom: 130%; left: 50%; transform: translateX(-50%) translateY(5px); background-color: #1e293b; color: #fff; padding: 0.4rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 500; white-space: nowrap; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]::after { content: ''; position: absolute; bottom: 110%; left: 50%; transform: translateX(-50%); border-width: 5px; border-style: solid; border-color: #1e293b transparent transparent transparent; opacity: 0; visibility: hidden; transition: 0.2s ease-out; z-index: 10; pointer-events: none; }
        [data-tooltip]:hover::before { opacity: 1; visibility: visible; transform: translateX(-50%) translateY(0); }
        [data-tooltip]:hover::after { opacity: 1; visibility: visible; }

        /* Premium Modal Styles */
        .modal { display: none; position: fixed; top: 0; left: 0; width: 100%; height: 100%; background: var(--modal-overlay); backdrop-filter: blur(5px); align-items: center; justify-content: center; z-index: 1000; padding: 1rem; }
        .modal-content { background: var(--card-bg); border-radius: 1.25rem; width: 100%; max-width: 850px; position: relative; border: 1px solid rgba(255,255,255,0.5); box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); animation: modalPopIn 0.3s cubic-bezier(0.16, 1, 0.3, 1); overflow: hidden; display: flex; flex-direction: column; max-height: 90vh;}
        @keyframes modalPopIn { 0% { transform: scale(0.95) translateY(10px); opacity: 0; } 100% { transform: scale(1) translateY(0); opacity: 1; } }
        
        .modal-header { padding: 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: #ffffff; flex-shrink: 0;}
        .modal-header h2 { font-size: 1.25rem; font-weight: 700; color: var(--text-primary); margin:0; display: flex; align-items: center;}
        .close-modal { background: #f1f5f9; border: none; font-size: 1.1rem; color: var(--text-secondary); width: 36px; height: 36px; border-radius: 50%; cursor: pointer; transition: 0.2s; display: flex; align-items: center; justify-content: center;}
        .close-modal:hover { background: #fee2e2; color: var(--danger); transform: rotate(90deg); }

        .modal-body { padding: 1.5rem; background: #f8fafc; overflow-y: auto; flex: 1;}
        .form-section { background: #ffffff; padding: 1.5rem; border-radius: 1rem; border: 1px solid var(--border-color); margin-bottom: 1rem; box-shadow: 0 1px 2px rgba(0,0,0,0.02);}
        
        /* Layout for Profile-Style Modal */
        .modal-body-top { display: flex; gap: 1.5rem; align-items: stretch; margin-bottom: 1rem; }
        .incident-photo-sidebar { width: 180px; flex-shrink: 0; display: flex; flex-direction: column; }
        .incident-photo-preview { width: 100%; flex: 1; min-height: 200px; border-radius: 0.75rem; border: 2px dashed var(--border-color); background: #f1f5f9; display: flex; flex-direction: column; align-items: center; justify-content: center; overflow: hidden; position: relative; cursor: pointer; transition: 0.2s; }
        .incident-photo-preview.locked { border: 1px solid var(--border-color); cursor: default; }
        .incident-photo-preview.locked:hover { background: #f1f5f9; border-color: var(--border-color); }
        .incident-photo-preview:hover:not(.locked) { border-color: var(--brand-blue); background: #e0f2fe; }
        .incident-photo-preview img { width: 100%; height: 100%; object-fit: cover; display: none; position: absolute; top:0; left:0;}
        .incident-photo-preview i { font-size: 2.5rem; color: #cbd5e1; margin-bottom: 0.5rem; transition: 0.2s;}
        .incident-photo-preview:hover:not(.locked) i { color: var(--brand-blue); }
        .incident-photo-preview span { font-size: 0.75rem; font-weight: 600; color: var(--text-secondary); }
        
        .incident-fields-main { flex: 1; display: flex; flex-direction: column; gap: 1rem; }
        
        .view-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1.25rem; }
        .view-row { display: flex; flex-direction: column; }
        .view-label { font-weight: 600; color: var(--text-secondary); font-size: 0.75rem; text-transform: uppercase; margin-bottom: 0.35rem; letter-spacing: 0.05em; }
        .view-value { color: var(--text-primary); font-size: 0.95rem; font-weight: 500; word-break: break-word;}

        .form-row { display: flex; gap: 1rem; }
        .form-row .form-group { flex: 1; }

        .form-group { margin-bottom: 0; }
        .form-group label { display: block; margin-bottom: 0.4rem; font-weight: 600; font-size: 0.8rem; color: var(--text-primary); text-transform: uppercase; letter-spacing: 0.05em; }
        .form-group input, .form-group select, .form-group textarea { width: 100%; padding: 0.75rem 1rem; border: 1px solid var(--border-color); border-radius: 0.5rem; outline: none; font-family: 'Inter', sans-serif; font-size: 0.95rem; transition: 0.2s; background: #f8fafc; color: var(--text-primary); font-weight: 500;}
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: var(--brand-blue); background: #ffffff; box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .form-group textarea { resize: vertical; min-height: 100px; }
        
        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem; background: #ffffff; flex-shrink: 0;}
        .btn-cancel { background: #f1f5f9; color: var(--text-secondary); border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; cursor: pointer; font-weight: 600; font-size: 0.95rem; transition: 0.2s; }
        .btn-cancel:hover { background: #e2e8f0; color: var(--text-primary); }
        
        .modal-loader-overlay { display: none; position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; align-items: center; justify-content: center; flex-direction: column; gap: 1rem; backdrop-filter: blur(2px);}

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

        @media (max-width: 640px) { 
            .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; }
            .modal-body-top { flex-direction: column; }
            .incident-photo-sidebar { width: 100%; }
            .incident-photo-preview { min-height: 180px; }
            .form-row { flex-direction: column; }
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
                <h1><i class="fas fa-exclamation-circle" style="color: var(--danger); margin-right: 8px;"></i> My Incidents</h1>
                <p>Report and track damaged, broken, lost, or stolen equipment.</p>
            </div>
            <button class="btn-primary" onclick="openModal('create')"><i class="fas fa-plus"></i> Report Issue</button>
        </div>

        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search incidents by ID, tag, or description..." autocomplete="off">
            </div>
        </div>

        <div class="table-card">
            <div id="table-container">
                <div class="loading-container"><div class="spinner"></div></div>
            </div>
        </div>
    </div>
</div>

<div id="crudModal" class="modal">
    <div class="modal-content">
        <div id="modal-loader" class="modal-loader-overlay">
            <div class="spinner"></div>
            <span style="font-weight: 600; color: var(--text-secondary);">Processing...</span>
        </div>
        
        <div class="modal-header">
            <h2 id="modalTitle"><i class="fas fa-exclamation-triangle" style="color:var(--danger); margin-right:8px;"></i> Report Issue</h2>
            <button type="button" onclick="closeModal('crudModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <form id="crudForm" style="display: flex; flex-direction: column; flex: 1; min-height: 0;" enctype="multipart/form-data">
            <div class="modal-body">
                <input type="hidden" id="action" name="action" value="create">
                <input type="hidden" id="incident_id" name="incident_id">
                
                <div class="form-section modal-body-top" style="padding: 1.5rem;">
                    
                    <div class="incident-photo-sidebar">
                        <label style="font-size: 0.8rem; font-weight: 600; color: var(--text-secondary); margin-bottom: 0.4rem; text-transform: uppercase; letter-spacing: 0.05em;">Evidence Photo</label>
                        <label for="incident_photo" class="incident-photo-preview" id="photo_dropzone">
                            <i class="fas fa-camera-retro" id="photo_icon"></i>
                            <span id="photo_text">Click to Upload</span>
                            <img id="photo_preview" src="">
                        </label>
                        <input type="file" name="incident_photo" id="incident_photo" accept="image/*" onchange="previewImage(this)" style="display:none;">
                    </div>

                    <div class="incident-fields-main">
                        <div class="form-group" id="assetSelectGroup">
                            <label>Select Your Asset <span style="color: var(--danger);">*</span></label>
                            <select name="asset_id" id="asset_id" required>
                                <option value="">-- Choose an asset to report --</option>
                                <?php foreach($user_assets as $a): ?>
                                    <option value="<?= $a['AssetID'] ?>"><?= htmlspecialchars($a['AssetTag'] . ' - ' . $a['AssetName']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>

                        <div class="form-group">
                            <label>What happened? <span style="color: var(--danger);">*</span></label>
                            <select name="incident_type" id="incident_type" required>
                                <option value="Damaged">Damaged / Broken</option>
                                <option value="Lost">Lost / Stolen</option>
                            </select>
                        </div>
                        
                        <div class="form-row">
                            <div class="form-group">
                                <label>Date Occurred <span style="color: var(--danger);">*</span></label>
                                <input type="date" name="incident_date" id="incident_date" required>
                            </div>
                            <div class="form-group">
                                <label>Time Occurred <span style="color: var(--danger);">*</span></label>
                                <input type="time" name="incident_time" id="incident_time" required>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="form-section" style="margin-bottom: 0; padding: 1.5rem;">
                    <div class="form-group" style="margin-bottom: 0;">
                        <label>Comprehensive Report Details <span style="color: var(--danger);">*</span></label>
                        <textarea name="description" id="description" required placeholder="Please provide full details. Where were you? Describe the exact damage or circumstances surrounding the loss..."></textarea>
                    </div>
                </div>
            </div>
            
            <div class="modal-actions">
                <button type="button" class="btn-cancel" onclick="closeModal('crudModal')">Cancel</button>
                <button type="submit" class="btn-primary" id="saveBtn" style="margin: 0;"><i class="fas fa-paper-plane"></i> Submit Report</button>
            </div>
        </form>
    </div>
</div>

<div id="viewModal" class="modal">
    <div class="modal-content">
        <div id="view-loader" class="modal-loader-overlay"><div class="spinner"></div></div>
        <div class="modal-header">
            <h2><i class="fas fa-exclamation-circle" style="color: var(--danger); margin-right: 8px;"></i> Incident Details</h2>
            <button onclick="closeModal('viewModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        <div style="display: flex; flex-direction: column; min-height: 0; flex: 1;">
            <div class="modal-body" id="viewContent"></div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('viewModal')" class="btn-cancel">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
    // Helper to format time
    function formatTime(timeString) {
        if (!timeString) return '';
        let parts = timeString.split(':');
        if (parts.length < 2) return timeString;
        let d = new Date();
        d.setHours(parts[0], parts[1], 0);
        return d.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit' });
    }

    // READ: Fetch Table Data
    function loadReports() {
        document.getElementById('table-container').innerHTML = `<div class="loading-container"><div class="spinner"></div></div>`;
        
        fetch('my_incidents.php?ajax=get_reports')
            .then(res => res.json())
            .then(data => {
                let html = '<table><thead><tr><th>Date Filed</th><th>Asset Details</th><th>Issue Type</th><th>Status</th><th style="text-align:center;">Actions</th></tr></thead><tbody>';
                if(data.length === 0) {
                    html = `<div class="empty-state" style="padding: 4rem 2rem; text-align: center;">
                                <i class="fas fa-shield-alt" style="font-size: 3.5rem; color: var(--border-color); margin-bottom: 1.5rem;"></i>
                                <h3 style="color: var(--text-primary); font-size: 1.25rem;">All clear!</h3>
                                <p style="color: var(--text-secondary); margin-top:0.5rem;">You currently have no active or past incident reports.</p>
                            </div>`;
                    document.getElementById('table-container').innerHTML = html;
                    return;
                }
                
                data.forEach(row => {
                    let badgeClass = 'badge-cancelled';
                    if (row.Status === 'Pending') badgeClass = 'badge-pending';
                    else if (row.Status === 'Evaluated') badgeClass = 'badge-evaluated';
                    else if (row.Status === 'Noted') badgeClass = 'badge-noted';
                    else if (row.Status === 'Budget Noted') badgeClass = 'badge-budget-noted';
                    else if (row.Status === 'Approved') badgeClass = 'badge-approved';
                    else if (row.Status === 'Rejected') badgeClass = 'badge-rejected';
                    else if (row.Status === 'In Progress') badgeClass = 'badge-progress';
                    else if (row.Status === 'Resolved') badgeClass = 'badge-resolved';

                    let typeClass = row.IncidentType === 'Lost' ? 'type-lost' : 'type-damaged';
                    let typeIcon = row.IncidentType === 'Lost' ? 'fa-search' : 'fa-crack';
                    
                    let date = new Date(row.ReportDate).toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
                    let searchStr = `${row.AssetTag} ${row.AssetName} ${row.IncidentType} ${row.Description} ${row.Status}`.toLowerCase();

                    html += `<tr class="incident-row" data-search="${escapeHtml(searchStr)}">
                        <td>
                            <div style="font-weight: 700; color: var(--brand-blue);">#INC-${row.IncidentID}</div>
                            <div style="font-weight: 600; color: var(--text-secondary); margin-top:2px;">${date}</div>
                        </td>
                        <td>
                            <div style="font-weight: 700; font-family: monospace; color: var(--text-primary);">${escapeHtml(row.AssetTag)}</div>
                            <div style="font-size: 0.85rem; font-weight: 500; color: var(--text-secondary); margin-top:2px;">${escapeHtml(row.AssetName)}</div>
                        </td>
                        <td><span class="type-pill ${typeClass}"><i class="fas ${typeIcon}"></i> ${escapeHtml(row.IncidentType)}</span></td>
                        <td><span class="badge ${badgeClass}">${escapeHtml(row.Status)}</span></td>
                        <td style="white-space: nowrap; text-align:center;">
                            <button class="btn-icon view" onclick="viewIncident(${row.IncidentID})" data-tooltip="View Details"><i class="fas fa-eye"></i></button>`;
                    
                    // Allow edit only when Pending
                    if(row.Status === 'Pending') {
                        html += `<button class="btn-icon edit" onclick="openModal('update', ${row.IncidentID}, '${row.IncidentType}', '${escapeHtml(row.Description).replace(/'/g, "\\'")}', '${row.IncidentPhoto || ''}', '${row.IncidentDate || ''}', '${row.IncidentTime || ''}')" data-tooltip="Edit Report"><i class="fas fa-edit"></i></button>`;
                    }
                    // Allow cancel while in approval pipeline
                    if(['Pending', 'Evaluated', 'Noted', 'Budget Noted'].includes(row.Status)) {
                        html += `<button class="btn-icon delete" onclick="deleteReport(${row.IncidentID}, ${row.AssetID})" data-tooltip="Cancel Report"><i class="fas fa-ban"></i></button>`;
                    }
                    
                    html += `</td></tr>`;
                });
                
                html += `</tbody></table><div id="no-results-msg" style="display: none; text-align: center; padding: 4rem; color: var(--text-secondary); font-size:1.1rem;">No reports match your search criteria.</div>`;
                document.getElementById('table-container').innerHTML = html;
                
                document.getElementById('live-search').dispatchEvent(new Event('input'));
            });
    }

    // Live Search
    document.getElementById('live-search').addEventListener('input', function() {
        const searchInput = this.value.toLowerCase();
        const rows = document.querySelectorAll('.incident-row');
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

    // Image Preview Logic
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

    // View Incident Modal
    function viewIncident(id) {
        document.getElementById('viewContent').style.display = 'none';
        document.getElementById('view-loader').style.display = 'flex';
        document.getElementById('viewModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_incident');
        formData.append('incident_id', id);

        fetch('my_incidents.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let r = response.data;
                
                let badgeClass = 'badge-cancelled';
                if (r.Status === 'Pending') badgeClass = 'badge-pending';
                else if (r.Status === 'Evaluated') badgeClass = 'badge-evaluated';
                else if (r.Status === 'Noted') badgeClass = 'badge-noted';
                else if (r.Status === 'Budget Noted') badgeClass = 'badge-budget-noted';
                else if (r.Status === 'Approved') badgeClass = 'badge-approved';
                else if (r.Status === 'Rejected') badgeClass = 'badge-rejected';
                else if (r.Status === 'In Progress') badgeClass = 'badge-progress';
                else if (r.Status === 'Resolved') badgeClass = 'badge-resolved';

                let typeClass = r.IncidentType === 'Lost' ? 'type-lost' : 'type-damaged';
                let typeIcon = r.IncidentType === 'Lost' ? 'fa-search' : 'fa-crack';

                let photoPath = r.IncidentPhoto || r.AssetPhoto || r.ImagePath; 
                let imageHtml = `<div class="incident-photo-preview locked" style="border: 1px solid var(--border-color); cursor:default;"><i class="fas fa-image"></i></div>`;
                if (photoPath && photoPath.trim() !== '') {
                    imageHtml = `<div class="incident-photo-preview locked" style="border: 1px solid var(--border-color); cursor:default;"><img src="${escapeHtml(photoPath)}" style="display:block;" onerror="this.onerror=null; this.parentNode.innerHTML='<i class=\\'fas fa-image\\'></i>';"></div>`;
                }

                let exactDate = r.IncidentDate ? new Date(r.IncidentDate).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '-';
                let exactTime = r.IncidentTime ? formatTime(r.IncidentTime) : '-';
                
                // Construct Timeline HTML
                let timelineHtml = `<div class="form-section" style="margin-top:1rem; margin-bottom: 0; padding: 1.5rem;">
                                    <div class="form-section-title" style="color:var(--brand-blue); font-size: 0.95rem; font-weight:700; margin-bottom:1rem;"><i class="fas fa-clipboard-check" style="margin-right:4px;"></i> Investigation Approval Progress</div>
                                    <div class="approval-timeline">`;
                        
                if (r.EvaluatedBy) {
                    timelineHtml += `<div class="timeline-item completed">
                                <div class="timeline-item-title">1. Evaluated By</div>
                                <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(r.EvaluatorName)} &bull; ${new Date(r.EvaluatedDate).toLocaleString()}</div>
                             </div>`;
                } else {
                    timelineHtml += `<div class="timeline-item pending">
                                <div class="timeline-item-title">1. Evaluated By</div>
                                <div class="timeline-item-meta">Pending Review...</div>
                             </div>`;
                }

                if (r.NotedBy) {
                    timelineHtml += `<div class="timeline-item completed">
                                <div class="timeline-item-title">2. Noted By</div>
                                <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(r.NoterName)} &bull; ${new Date(r.NotedDate).toLocaleString()}</div>
                             </div>`;
                } else {
                    timelineHtml += `<div class="timeline-item pending">
                                <div class="timeline-item-title">2. Noted By</div>
                                <div class="timeline-item-meta">Pending Review...</div>
                             </div>`;
                }

                if (r.BudgetNotedBy) {
                    timelineHtml += `<div class="timeline-item completed">
                                <div class="timeline-item-title">3. Budget Notation By</div>
                                <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(r.BudgetNoterName)} &bull; ${new Date(r.BudgetNotedDate).toLocaleString()}</div>
                             </div>`;
                } else {
                    timelineHtml += `<div class="timeline-item pending">
                                <div class="timeline-item-title">3. Budget Notation By</div>
                                <div class="timeline-item-meta">Pending Review...</div>
                             </div>`;
                }

                if (r.ApprovedBy) {
                    let appColor = r.Status === 'Rejected' ? 'rejected' : 'approved';
                    let actionWord = r.Status === 'Rejected' ? '4. Rejected By' : '4. Final Approved / Resolved By';
                    timelineHtml += `<div class="timeline-item ${appColor}">
                                <div class="timeline-item-title">${actionWord}</div>
                                <div class="timeline-item-meta"><i class="fas fa-user"></i> ${escapeHtml(r.ApproverName)} &bull; ${new Date(r.ApprovalDate).toLocaleString()}</div>
                             </div>`;
                } else {
                    timelineHtml += `<div class="timeline-item pending">
                                <div class="timeline-item-title">4. Final Approved / Resolved By</div>
                                <div class="timeline-item-meta">Pending Review...</div>
                             </div>`;
                }
                timelineHtml += `</div></div>`;

                let html = `
                    <div class="form-section modal-body-top" style="padding: 1.5rem;">
                        <div class="incident-photo-sidebar">
                            ${imageHtml}
                            <div style="text-align: center; margin-top: 1rem;">
                                <span class="badge ${badgeClass}" style="font-size:0.85rem; padding: 0.4rem 1rem;">${escapeHtml(r.Status)}</span>
                            </div>
                        </div>
                        
                        <div class="incident-fields-main">
                            <div style="display:flex; justify-content:space-between; align-items:flex-start; margin-bottom: 1rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color);">
                                <div>
                                    <div style="font-weight: 700; color: var(--brand-blue); font-size: 1.2rem;">#INC-${r.IncidentID}</div>
                                    <div style="font-size: 0.85rem; color: var(--text-secondary); margin-top: 4px;">Filed on ${new Date(r.ReportDate).toLocaleString()}</div>
                                </div>
                                <span class="type-pill ${typeClass}"><i class="fas ${typeIcon}"></i> ${escapeHtml(r.IncidentType)}</span>
                            </div>

                            <div class="view-grid">
                                <div class="view-row" style="grid-column: 1 / -1;"><div class="view-label">Involved Asset</div><div class="view-value" style="font-family: monospace; font-weight: 700; color: var(--brand-blue); font-size: 1.05rem;">${escapeHtml(r.AssetTag)} - <span style="font-family: 'Inter', sans-serif; font-weight: 500; color: var(--text-primary);">${escapeHtml(r.AssetName)}</span></div></div>
                                
                                <div class="view-row"><div class="view-label">Date Occurred</div><div class="view-value" style="font-weight:600; color:var(--danger);">${exactDate}</div></div>
                                <div class="view-row"><div class="view-label">Time Occurred</div><div class="view-value" style="font-weight:600; color:var(--danger);">${exactTime}</div></div>
                            </div>
                        </div>
                    </div>

                    <div class="form-section" style="margin-bottom: 0; padding: 1.5rem;">
                        <div class="form-section-title" style="color:var(--text-primary); font-size: 0.95rem; font-weight:700; margin-bottom:1rem;"><i class="fas fa-align-left" style="margin-right:4px; color:var(--brand-blue);"></i> Incident Description</div>
                        <div class="view-value" style="font-weight:500; font-size: 0.95rem; color: var(--text-primary); white-space: pre-wrap; line-height: 1.6;">${escapeHtml(r.Description)}</div>
                    </div>
                    
                    ${timelineHtml}
                `;
                
                // Smart Admin JSON Parser
                if (['Approved', 'Resolved', 'Rejected', 'Cancelled', 'In Progress'].includes(r.Status) && r.AdminComments) {
                    let parsedNotes = '';
                    try {
                        let p = JSON.parse(r.AdminComments);
                        let grid = [];
                        if(p.cause && p.cause !== 'N/A' && p.cause !== 'Unknown') grid.push(`<div class="view-row"><div class="view-label">Root Cause</div><div class="view-value">${escapeHtml(p.cause)}</div></div>`);
                        if(p.responsibility && p.responsibility !== 'N/A' && p.responsibility !== 'Unknown') grid.push(`<div class="view-row"><div class="view-label">Responsibility</div><div class="view-value">${escapeHtml(p.responsibility)}</div></div>`);
                        if(p.repair_cost && parseFloat(p.repair_cost) > 0) grid.push(`<div class="view-row"><div class="view-label">Est. Repair Cost</div><div class="view-value" style="font-weight:600; color:var(--danger);">₱${escapeHtml(p.repair_cost)}</div></div>`);
                        if(p.replacement_cost && parseFloat(p.replacement_cost) > 0) grid.push(`<div class="view-row"><div class="view-label">Replacement Cost</div><div class="view-value" style="font-weight:600; color:var(--danger);">₱${escapeHtml(p.replacement_cost)}</div></div>`);
                        
                        let gridHtml = grid.length > 0 ? `<div class="view-grid" style="margin-bottom: 1rem;">${grid.join('')}</div>` : '';
                        let textNotes = p.admin_notes ? `<div class="view-row"><div class="view-label">Additional Notes</div><div class="view-value" style="background:#f0f9ff; padding:1rem; border-radius:0.75rem; border:1px solid var(--brand-blue-light); white-space: pre-wrap; font-size: 0.95rem;">${escapeHtml(p.admin_notes)}</div></div>` : '';
                        
                        parsedNotes = gridHtml + textNotes;
                    } catch(e) {
                        parsedNotes = `<div class="view-value" style="background:#f0f9ff; padding:1rem; border-radius:0.75rem; border:1px solid var(--brand-blue-light); white-space: pre-wrap; font-size: 0.95rem;">${escapeHtml(r.AdminComments)}</div>`;
                    }
                    
                    if (parsedNotes.trim() !== '') {
                        html += `
                            <div class="form-section" style="margin-top:1rem; margin-bottom: 0; padding: 1.5rem;">
                                <div class="form-section-title" style="color:var(--brand-blue); font-size: 0.95rem; font-weight:700; margin-bottom:1rem;"><i class="fas fa-user-shield" style="margin-right:4px;"></i> Official Admin Review</div>
                                ${parsedNotes}
                            </div>
                        `;
                    }
                }

                // Maintenance Progress (If Linked)
                if (r.Maintenance) {
                    let m = r.Maintenance;
                    let maintStatusClass = `status-${m.MaintStatus.toLowerCase().replace(' ', '-')}`;
                    let maintCost = m.MaintCost && parseFloat(m.MaintCost) > 0 ? `₱${parseFloat(m.MaintCost).toLocaleString('en-US',{minimumFractionDigits:2})}` : 'Not specified';
                    
                    html += `
                        <div class="form-section" style="margin-top:1rem; margin-bottom: 0; padding: 1.5rem; background: #fdffec; border-color: #d9f99d;">
                            <div class="form-section-title" style="color: #047857; border-bottom: 1px dashed #a7f3d0; margin-bottom:1rem; padding-bottom:0.75rem; font-size: 0.95rem; font-weight:700;">
                                <i class="fas fa-tools" style="margin-right:4px;"></i> Maintenance & Repair Progress
                            </div>
                            
                            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1.25rem;">
                                <div style="font-weight:700; color:#047857;">Ticket #MNT-${m.MaintenanceID}</div>
                                <span class="badge ${maintStatusClass}">${escapeHtml(m.MaintStatus)}</span>
                            </div>
                            
                            <div class="view-grid" style="grid-template-columns: 1fr 1fr; gap: 1rem;">
                                <div class="view-row"><div class="view-label">Maintenance Type</div><div class="view-value">${escapeHtml(m.MaintenanceType)}</div></div>
                                <div class="view-row"><div class="view-label">Service Date</div><div class="view-value">${m.MaintenanceDate ? new Date(m.MaintenanceDate).toLocaleDateString() : '-'}</div></div>
                                <div class="view-row"><div class="view-label">Technician</div><div class="view-value">${escapeHtml(m.PerformedBy) || 'Internal Tech'}</div></div>
                                <div class="view-row"><div class="view-label">Service Cost</div><div class="view-value" style="font-weight:600;">${maintCost}</div></div>
                            </div>
                            
                            <div class="view-row" style="margin-top:1rem;">
                                <div class="view-label">Resolution / Service Notes</div>
                                <div class="view-value" style="background:#ffffff; padding:1rem; border-radius:0.75rem; border:1px solid #d9f99d; white-space: pre-wrap; font-size: 0.95rem;">${escapeHtml(m.MaintNotes) || 'No resolution notes yet.'}</div>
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

    // Modal Controls for Create/Edit
    function openModal(actionType, id = '', type = 'Damaged', desc = '', existingPhoto = '', incDate = '', incTime = '') {
        document.getElementById('crudModal').style.display = 'flex';
        document.getElementById('action').value = actionType;
        
        const preview = document.getElementById('photo_preview');
        const icon = document.getElementById('photo_icon');
        const text = document.getElementById('photo_text');
        document.getElementById('incident_photo').value = ''; 

        if(actionType === 'update') {
            document.getElementById('modalTitle').innerHTML = '<i class="fas fa-edit" style="color:var(--brand-blue); margin-right:8px;"></i> Edit Report';
            document.getElementById('incident_id').value = id;
            document.getElementById('incident_type').value = type;
            document.getElementById('incident_date').value = incDate;
            document.getElementById('incident_time').value = incTime;
            document.getElementById('description').value = desc;
            document.getElementById('assetSelectGroup').style.display = 'none';
            document.getElementById('asset_id').removeAttribute('required');
            document.getElementById('saveBtn').innerHTML = '<i class="fas fa-save"></i> Update Report';
            document.getElementById('saveBtn').style.background = 'var(--brand-blue)';

            if(existingPhoto && existingPhoto !== '') {
                preview.src = existingPhoto;
                preview.style.display = 'block';
                icon.style.display = 'none';
                text.style.display = 'none';
            } else {
                preview.src = '';
                preview.style.display = 'none';
                icon.style.display = 'block';
                text.style.display = 'block';
            }
            
        } else {
            document.getElementById('modalTitle').innerHTML = '<i class="fas fa-exclamation-triangle" style="color:var(--danger); margin-right:8px;"></i> Report Issue';
            document.getElementById('crudForm').reset();
            
            const now = new Date();
            document.getElementById('incident_date').value = now.toISOString().split('T')[0];
            document.getElementById('incident_time').value = now.toTimeString().split(' ')[0].substring(0,5);

            document.getElementById('assetSelectGroup').style.display = 'block';
            document.getElementById('asset_id').setAttribute('required', 'required');
            document.getElementById('saveBtn').innerHTML = '<i class="fas fa-paper-plane"></i> Submit Report';
            document.getElementById('saveBtn').style.background = 'var(--danger)';
            
            preview.src = '';
            preview.style.display = 'none';
            icon.style.display = 'block';
            text.style.display = 'block';
        }
    }

    function closeModal(modalId) {
        if(modalId) {
            document.getElementById(modalId).style.display = 'none';
        } else {
            document.getElementById('crudModal').style.display = 'none';
            document.getElementById('viewModal').style.display = 'none';
        }
        document.getElementById('modal-loader').style.display = 'none';
    }

    // Form Submission (CREATE & UPDATE)
    document.getElementById('crudForm').addEventListener('submit', function(e) {
        e.preventDefault();
        document.getElementById('modal-loader').style.display = 'flex';
        let formData = new FormData(this);

        fetch('my_incidents.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(data => {
            document.getElementById('modal-loader').style.display = 'none';
            if(data.success) {
                closeModal('crudModal');
                Swal.fire({ title: 'Success!', text: data.message, icon: 'success', confirmButtonColor: '#0ea5e9' });
                loadReports();
            } else {
                Swal.fire('Error', data.message, 'error');
            }
        })
        .catch(() => {
            document.getElementById('modal-loader').style.display = 'none';
            Swal.fire('Error', 'An unexpected error occurred.', 'error');
        });
    });

    // DELETE / CANCEL Action
    function deleteReport(incidentId, assetId) {
        Swal.fire({
            title: 'Cancel Report?',
            text: "This will cancel the incident report and mark your asset as 'Assigned' to you again.",
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Yes, Cancel Report'
        }).then((result) => {
            if (result.isConfirmed) {
                let formData = new FormData();
                formData.append('action', 'delete');
                formData.append('incident_id', incidentId);
                formData.append('asset_id', assetId);

                fetch('my_incidents.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(data => {
                    if(data.success) {
                        Swal.fire({ title: 'Cancelled!', text: data.message, icon: 'success', confirmButtonColor: '#0ea5e9' });
                        loadReports();
                    } else {
                        Swal.fire('Error', data.message, 'error');
                    }
                });
            }
        });
    }
    
    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // Initialize
    window.onclick = function(event) { if (event.target.classList.contains('modal')) event.target.style.display = 'none'; }
    document.addEventListener('DOMContentLoaded', loadReports);
</script>
</body>
</html>