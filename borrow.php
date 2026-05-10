<?php
// borrow.php - Scan to Request Borrowing Feature / Quick Actions
session_start();
require_once 'db.php';

// Determine user state
$is_logged_in = isset($_SESSION['user_id']);
$user_id = $is_logged_in ? $_SESSION['user_id'] : null;
$user_role = $is_logged_in ? ($_SESSION['role'] ?? 'Employee') : 'Guest';

// --- BULLETPROOF AUDIT LOG HELPER ---
function recordAuditLog($conn, $asset_id, $action, $user_id, $notes = '') {
    if (empty($asset_id) || $asset_id == 0) return false; 
    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr($_SERVER['REMOTE_ADDR'], 0, 45) : 'UNKNOWN';
    $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : 'UNKNOWN';
    
    $log_stmt = $conn->prepare("INSERT INTO AssetAuditLog (AssetID, Action, ChangedBy, IPAddress, UserAgent, Notes) VALUES (?, ?, ?, ?, ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param("isisss", $asset_id, $action, $user_id, $ip, $user_agent, $notes);
        $log_stmt->execute();
        $log_stmt->close();
    }
}

$fatal_error = '';
$asset = null;
$json_response = null; // For AJAX submission handling

// Get the tag from the URL
$asset_tag = $_GET['tag'] ?? '';

if (empty($asset_tag)) {
    $fatal_error = "Invalid Link. No asset tag was provided in the URL.";
} else {
    // If not logged in, save this page as their redirect destination
    if (!$is_logged_in) {
        $_SESSION['redirect_after_login'] = 'borrow.php?tag=' . urlencode($asset_tag);
    }

    // Fetch Asset Information
    $stmt = $conn->prepare("
        SELECT a.*, c.CategoryName, l.LocationName 
        FROM Assets a 
        LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID 
        LEFT JOIN AssetLocations l ON a.LocationID = l.LocationID 
        WHERE a.AssetTag = ? AND a.IsActive = 1
    ");
    
    if ($stmt) {
        $stmt->bind_param("s", $asset_tag);
        $stmt->execute();
        $asset = $stmt->get_result()->fetch_assoc();

        if (!$asset) {
            $fatal_error = "Asset not found. This QR code may be invalid or the asset was removed from the system.";
        } elseif ($is_logged_in && $_SERVER['REQUEST_METHOD'] === 'GET') {
            // Log that the user scanned/viewed this specific asset
            recordAuditLog($conn, $asset['AssetID'], 'VIEW', $user_id, "User scanned QR code and viewed asset profile.");
        }
    } else {
        $fatal_error = "Database connection error.";
    }
}

// Handle Form Submission via AJAX (Creating a Pending Request)
if (!$fatal_error && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'request_borrow') {
    header('Content-Type: application/json');
    
    if (!$is_logged_in) {
        echo json_encode(['success' => false, 'message' => 'You must be logged in to request an asset.']);
        exit;
    } 
    
    if ($asset['Status'] !== 'Available') {
        echo json_encode(['success' => false, 'message' => "This asset cannot be requested because it is currently " . htmlspecialchars($asset['Status']) . "."]);
        exit;
    }
        
    $purpose = trim($_POST['purpose'] ?? '');
    $priority = $_POST['priority'] ?? 'Medium';
    $required_date = !empty($_POST['required_date']) ? $_POST['required_date'] : NULL;
    
    if (empty($purpose)) {
        echo json_encode(['success' => false, 'message' => 'Please provide a justification or purpose for borrowing.']);
        exit;
    } 

    $req_stmt = $conn->prepare("
        INSERT INTO AssetRequests 
        (RequestedBy, AssetID, CategoryID, RequestType, Priority, RequiredDate, Justification, Status, RequestDate) 
        VALUES (?, ?, ?, 'New Asset', ?, ?, ?, 'Pending', NOW())
    ");
    
    if ($req_stmt) {
        $req_stmt->bind_param("iiisss", 
            $user_id, 
            $asset['AssetID'], 
            $asset['CategoryID'], 
            $priority, 
            $required_date, 
            $purpose
        );
        
        if ($req_stmt->execute()) {
            $req_id = $conn->insert_id;
            recordAuditLog($conn, $asset['AssetID'], 'REQUEST', $user_id, "Submitted borrow request (#REQ-$req_id) via QR Scan. Priority: $priority.");
            echo json_encode(['success' => true, 'message' => 'Your request to borrow this asset has been submitted to the administrators.']);
        } else {
            echo json_encode(['success' => false, 'message' => "Failed to submit request: " . $conn->error]);
        }
    } else {
        echo json_encode(['success' => false, 'message' => "Database query failed."]);
    }
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Asset Info <?= $asset ? '- ' . htmlspecialchars($asset['AssetTag']) : '' ?></title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #0f172a; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7;
            --success: #10b981; --danger: #ef4444; --warning: #f59e0b;
        }
        
        * { margin: 0; padding: 0; box-sizing: border-box; font-family: 'Inter', sans-serif; -webkit-tap-highlight-color: transparent; }
        
        body { 
            background-color: var(--bg-color); 
            color: var(--text-primary); 
            display: flex; 
            flex-direction: column; 
            align-items: center; 
            justify-content: center;
            min-height: 100vh;
            background-image: 
                radial-gradient(at 0% 0%, rgba(14, 165, 233, 0.08) 0px, transparent 50%),
                radial-gradient(at 100% 0%, rgba(139, 92, 246, 0.05) 0px, transparent 50%),
                linear-gradient(rgba(14, 165, 233, 0.03) 1px, transparent 1px),
                linear-gradient(90deg, rgba(14, 165, 233, 0.03) 1px, transparent 1px);
            background-size: 100% 100%, 100% 100%, 40px 40px, 40px 40px;
            padding: 1rem;
        }

        .fade-in { animation: fadeIn 0.6s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(20px); } to { opacity: 1; transform: translateY(0); } }

        .app-container { 
            background: var(--card-bg); 
            width: 100%; 
            max-width: 480px; 
            border-radius: 1.5rem; 
            box-shadow: 0 25px 50px -12px rgba(14, 165, 233, 0.15); 
            position: relative;
            border: 1px solid rgba(255,255,255,0.8);
            margin: 2rem 0;
            display: flex;
            flex-direction: column;
            overflow: hidden;
        }

        .btn-back-float {
            position: absolute;
            top: 1.25rem;
            left: 1.25rem;
            width: 44px;
            height: 44px;
            background: rgba(255, 255, 255, 0.9);
            backdrop-filter: blur(8px);
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--text-primary);
            text-decoration: none;
            z-index: 10;
            box-shadow: 0 4px 6px rgba(0,0,0,0.1);
            transition: 0.2s;
            font-size: 1.1rem;
        }
        .btn-back-float:hover { transform: scale(1.05); background: white; color: var(--brand-blue);}

        .hero-section { 
            width: 100%; 
            height: 320px; 
            position: relative; 
            background: linear-gradient(135deg, #e0f2fe, #f1f5f9);
            display: flex; 
            align-items: center; 
            justify-content: center; 
            overflow: hidden;
        }
        .hero-section img { width: 100%; height: 100%; object-fit: cover; }
        .hero-section::after {
            content: ''; position: absolute; bottom: 0; left: 0; width: 100%; height: 60%;
            background: linear-gradient(to top, rgba(15, 23, 42, 0.8), transparent);
        }
        .hero-icon { font-size: 7rem; color: #cbd5e1; z-index: 1; }

        .body-section { 
            padding: 2.5rem 2rem; 
            position: relative;
            background: #ffffff;
            border-radius: 2rem 2rem 0 0;
            margin-top: -2rem; 
            z-index: 2;
            flex: 1;
            display: flex;
            flex-direction: column;
        }

        .status-badge { 
            position: absolute;
            top: -20px;
            right: 2rem;
            display: inline-flex; 
            align-items: center; 
            gap: 6px; 
            padding: 0.6rem 1.25rem; 
            border-radius: 2rem; 
            font-size: 0.85rem; 
            font-weight: 700; 
            box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .status-available { background: #10b981; color: #ffffff; border: 3px solid #ffffff; }
        .status-unavailable { background: #ef4444; color: #ffffff; border: 3px solid #ffffff; }
        .status-maintenance { background: #f59e0b; color: #ffffff; border: 3px solid #ffffff; }
        .status-assigned { background: #3b82f6; color: #ffffff; border: 3px solid #ffffff; }

        .tag-pill { 
            display: inline-block; background: #e0f2fe; color: var(--brand-blue); 
            padding: 0.4rem 1rem; border-radius: 0.5rem; font-size: 0.85rem; 
            font-weight: 700; font-family: monospace; margin-bottom: 1rem; border: 1px solid #bae6fd;
            letter-spacing: 0.5px;
        }
        
        .asset-title { font-size: 1.8rem; font-weight: 800; margin-bottom: 1.5rem; line-height: 1.2; letter-spacing: -0.5px; color: var(--text-primary); }
        
        .info-grid { display: grid; grid-template-columns: repeat(2, 1fr); gap: 1rem; margin-bottom: 2rem; }
        .info-card { background: #f8fafc; padding: 1.25rem; border-radius: 1rem; border: 1px solid var(--border-color); display: flex; flex-direction: column; gap: 6px; }
        .info-card i { color: var(--brand-blue); font-size: 1.2rem; margin-bottom: 4px;}
        .info-label { color: var(--text-secondary); font-size: 0.75rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.05em;}
        .info-value { font-weight: 700; color: var(--text-primary); font-size: 1rem; word-break: break-word;}
        
        .action-section { margin-top: auto; padding-top: 2rem; border-top: 1px dashed var(--border-color); }
        .action-section h3 { font-size: 1.1rem; font-weight: 700; margin-bottom: 1.25rem; display: flex; align-items: center; gap: 8px; color: var(--text-primary);}
        
        /* Forms */
        .form-group { margin-bottom: 1.25rem; }
        .form-group label { display: block; font-size: 0.85rem; font-weight: 600; color: var(--text-secondary); margin-bottom: 0.5rem; }
        .form-group input, .form-group select, .form-group textarea { 
            width: 100%; padding: 0.9rem 1.25rem; border: 1px solid var(--border-color); border-radius: 0.75rem; font-size: 0.95rem; 
            outline: none; transition: 0.2s; background: #f8fafc; color: var(--text-primary); font-weight: 500; font-family: 'Inter', sans-serif;
        }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: var(--brand-blue); background: #ffffff; box-shadow: 0 0 0 3px #e0f2fe; }
        .form-group textarea { resize: vertical; min-height: 100px; }
        
        /* Buttons */
        .btn { display: flex; justify-content: center; align-items: center; gap: 8px; width: 100%; padding: 1.1rem; border-radius: 0.75rem; font-weight: 700; font-size: 1rem; border: none; cursor: pointer; transition: 0.3s; text-decoration: none; }
        .btn-primary { background: var(--brand-blue); color: white; box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); margin-bottom: 1rem;}
        .btn-primary:hover { background: var(--brand-blue-hover); transform: translateY(-2px); box-shadow: 0 10px 15px -3px rgba(14, 165, 233, 0.3); }
        
        .btn-secondary { background: #f1f5f9; color: var(--text-secondary); border: 1px solid var(--border-color); margin-bottom: 1rem;}
        .btn-secondary:hover { background: #e2e8f0; color: var(--text-primary); }

        .btn-outline { background: transparent; color: var(--brand-blue); border: 2px solid #e0f2fe; }
        .btn-outline:hover { background: #e0f2fe; color: var(--brand-blue-hover); }

        /* Admin Quick Actions Grid */
        .admin-actions { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
        .admin-actions .btn { font-size: 0.9rem; padding: 0.9rem; flex-direction: column; gap: 6px; }
        .admin-actions .btn i { font-size: 1.25rem; }

        .alert-box { background: #f8fafc; border: 1px solid var(--border-color); padding: 1.5rem; border-radius: 1rem; text-align: center; }
        .alert-box i { font-size: 2.5rem; margin-bottom: 1rem; }
        .alert-box h4 { font-size: 1.1rem; color: var(--text-primary); margin-bottom: 0.5rem; font-weight: 700; }
        .alert-box p { font-size: 0.9rem; color: var(--text-secondary); line-height: 1.5; }

        @media (max-width: 380px) {
            .info-grid { grid-template-columns: 1fr; }
            .hero-section { height: 240px; }
            .body-section { padding: 2rem 1.5rem; }
            .asset-title { font-size: 1.5rem; }
            .admin-actions { grid-template-columns: 1fr; }
        }

        @media (min-width: 850px) {
            .app-container { max-width: 1000px; flex-direction: row; align-items: stretch; border-radius: 1.5rem;}
            .hero-section { width: 45%; height: auto; min-height: 100%; border-radius: 1.5rem 0 0 1.5rem; }
            .hero-section::after { background: linear-gradient(to right, rgba(15,23,42,0.1), rgba(15,23,42,0.8)); width: 100%; height: 100%; }
            .body-section { width: 55%; margin-top: 0; border-radius: 0 1.5rem 1.5rem 0; padding: 3rem 4rem; display: flex; flex-direction: column; justify-content: center; }
            .status-badge { top: 2.5rem; right: 3rem; }
        }
    </style>
</head>
<body>

    <?php if ($fatal_error): ?>
        <div class="app-container fade-in" style="max-width: 500px;">
            <div class="body-section" style="margin-top: 0; border-radius: 1.5rem; text-align: center; padding: 4rem 2rem;">
                <i class="fas fa-qrcode" style="font-size: 4rem; color: #cbd5e1; margin-bottom: 1.5rem;"></i>
                <h1 style="font-size: 1.5rem; margin-bottom: 1rem; color: var(--text-primary);">Invalid Asset</h1>
                <p style="color: var(--text-secondary); margin-bottom: 2.5rem; line-height: 1.6;"><?= htmlspecialchars($fatal_error) ?></p>
                <a href="index.php" class="btn btn-primary">Go to Homepage</a>
            </div>
        </div>
        
    <?php else: ?>
        <div class="app-container fade-in">
            
            <a href="<?= $is_logged_in ? 'qr_scanner.php' : 'index.php' ?>" class="btn-back-float" title="Go Back">
                <i class="fas fa-arrow-left"></i>
            </a>

            <div class="hero-section">
                <?php 
                    $photoPath = !empty($asset['AssetPhoto']) ? $asset['AssetPhoto'] : (!empty($asset['ImagePath']) ? $asset['ImagePath'] : '');
                ?>
                <?php if ($photoPath): ?>
                    <img src="<?= htmlspecialchars($photoPath) ?>" alt="Asset Image" onerror="this.style.display='none'; this.nextElementSibling.style.display='block';">
                    <i class="fas fa-cube hero-icon" style="display:none;"></i>
                <?php else: ?>
                    <i class="fas fa-cube hero-icon"></i>
                <?php endif; ?>
            </div>
            
            <div class="body-section">
                <?php 
                    $badgeClass = 'status-unavailable';
                    $badgeIcon = 'fa-ban';
                    $badgeText = 'Unavailable';

                    if ($asset['Status'] === 'Available') {
                        $badgeClass = 'status-available';
                        $badgeIcon = 'fa-check';
                        $badgeText = 'Available';
                    } elseif ($asset['Status'] === 'Under Maintenance') {
                        $badgeClass = 'status-maintenance';
                        $badgeIcon = 'fa-tools';
                        $badgeText = 'Maintenance';
                    } elseif ($asset['Status'] === 'Assigned') {
                        $badgeClass = 'status-assigned';
                        $badgeIcon = 'fa-user-check';
                        $badgeText = 'Assigned';
                    }
                ?>
                <div class="status-badge <?= $badgeClass ?>">
                    <i class="fas <?= $badgeIcon ?>"></i> <?= $badgeText ?>
                </div>

                <div class="tag-pill"><?= htmlspecialchars($asset['AssetTag']) ?></div>
                <h1 class="asset-title"><?= htmlspecialchars($asset['AssetName']) ?></h1>
                
                <div class="info-grid">
                    <div class="info-card">
                        <i class="fas fa-tags"></i>
                        <span class="info-label">Category</span>
                        <span class="info-value"><?= htmlspecialchars($asset['CategoryName'] ?? 'N/A') ?></span>
                    </div>
                    <div class="info-card">
                        <i class="fas fa-barcode"></i>
                        <span class="info-label">Serial No.</span>
                        <span class="info-value" style="font-family: monospace; font-size: 0.9rem;"><?= htmlspecialchars($asset['SerialNumber'] ?? 'N/A') ?></span>
                    </div>
                    <div class="info-card">
                        <i class="fas fa-heartbeat"></i>
                        <span class="info-label">Condition</span>
                        <span class="info-value"><?= htmlspecialchars($asset['Condition']) ?></span>
                    </div>
                    <div class="info-card">
                        <i class="fas fa-map-marker-alt"></i>
                        <span class="info-label">Location Base</span>
                        <span class="info-value"><?= htmlspecialchars($asset['LocationName'] ?? 'N/A') ?></span>
                    </div>
                </div>

                <div class="action-section">
                    <?php if ($user_role === 'Admin'): ?>
                        <h3><i class="fas fa-user-shield" style="color: var(--brand-blue);"></i> Admin Quick Actions</h3>
                        <div class="admin-actions">
                            <?php if ($asset['Status'] === 'Available'): ?>
                                <a href="assignments.php?auto_assign=true&asset_id=<?= $asset['AssetID'] ?>" class="btn btn-primary" style="grid-column: 1 / -1;">
                                    <i class="fas fa-hand-holding-box"></i> Assign Asset Now
                                </a>
                            <?php else: ?>
                                <a href="assignments.php?search=<?= urlencode($asset['AssetTag']) ?>" class="btn btn-secondary" style="grid-column: 1 / -1;">
                                    <i class="fas fa-people-carry"></i> View Assignment Log
                                </a>
                            <?php endif; ?>
                            
                            <a href="assets.php?search=<?= urlencode($asset['AssetTag']) ?>" class="btn btn-outline" style="margin-top:0;">
                                <i class="fas fa-box"></i> Manage in Inventory
                            </a>
                            <a href="maintenance.php?auto_maint=true&asset_id=<?= $asset['AssetID'] ?>" class="btn btn-outline" style="margin-top:0;">
                                <i class="fas fa-tools"></i> Log Maintenance
                            </a>
                        </div>

                    <?php elseif ($is_logged_in): ?>
                        <?php if ($asset['Status'] === 'Available'): ?>
                            <h3><i class="fas fa-clipboard-check" style="color: var(--brand-blue);"></i> Request to Borrow</h3>
                            <form id="requestForm">
                                <input type="hidden" name="action" value="request_borrow">
                                
                                <div class="form-group">
                                    <label>Required By Date (Optional)</label>
                                    <input type="date" name="required_date">
                                </div>

                                <div class="form-group">
                                    <label>Priority Level</label>
                                    <select name="priority" required>
                                        <option value="Low">Low</option>
                                        <option value="Medium" selected>Medium</option>
                                        <option value="High">High</option>
                                        <option value="Urgent">Urgent</option>
                                    </select>
                                </div>
                                
                                <div class="form-group">
                                    <label>Purpose / Justification <span style="color:var(--danger)">*</span></label>
                                    <textarea name="purpose" required placeholder="Why do you need this equipment? Project name, remote work, etc."></textarea>
                                </div>
                                
                                <button type="submit" class="btn btn-primary" id="btn-submit">
                                    Submit Request <i class="fas fa-paper-plane"></i>
                                </button>
                            </form>
                        <?php else: ?>
                            <div class="alert-box">
                                <i class="fas fa-lock" style="color: #cbd5e1;"></i>
                                <h4>Asset Locked</h4>
                                <p>This item is currently marked as <strong><?= htmlspecialchars($asset['Status']) ?></strong> and cannot be requested at this time.</p>
                            </div>
                            <a href="my_requests.php" class="btn btn-outline" style="margin-top: 1.5rem;">View My Requests</a>
                        <?php endif; ?>

                    <?php else: ?>
                        <div class="alert-box">
                            <i class="fas fa-user-lock" style="color: var(--brand-blue);"></i>
                            <h4>Login Required</h4>
                            <p>This asset is active in the system. Please log in to your employee account to submit a borrow request.</p>
                        </div>
                        <a href="index.php" class="btn btn-primary" style="margin-top: 1.5rem;">Log In to Request <i class="fas fa-sign-in-alt"></i></a>
                    <?php endif; ?>
                </div>

            </div>
        </div>
    <?php endif; ?>

    <script>
        // Handle AJAX form submission for Employees
        const reqForm = document.getElementById('requestForm');
        if (reqForm) {
            reqForm.addEventListener('submit', function(e) {
                e.preventDefault();
                
                Swal.fire({
                    title: 'Submit Request?',
                    text: "This will send a borrow request to the IT/Admin team for approval.",
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: '#0ea5e9',
                    cancelButtonColor: '#64748b',
                    confirmButtonText: 'Yes, Submit'
                }).then((result) => {
                    if (result.isConfirmed) {
                        const btn = document.getElementById('btn-submit');
                        const origText = btn.innerHTML;
                        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Processing...';
                        btn.disabled = true;

                        fetch('borrow.php?tag=<?= urlencode($asset_tag) ?>', {
                            method: 'POST',
                            body: new FormData(this)
                        })
                        .then(res => res.json())
                        .then(data => {
                            if(data.success) {
                                Swal.fire({
                                    title: 'Requested!',
                                    text: data.message,
                                    icon: 'success',
                                    confirmButtonColor: '#0ea5e9'
                                }).then(() => {
                                    window.location.href = 'my_requests.php'; // Redirect to their requests dashboard
                                });
                            } else {
                                Swal.fire('Error', data.message, 'error');
                                btn.innerHTML = origText;
                                btn.disabled = false;
                            }
                        })
                        .catch(err => {
                            console.error(err);
                            Swal.fire('Error', 'Network error. Please try again.', 'error');
                            btn.innerHTML = origText;
                            btn.disabled = false;
                        });
                    }
                });
            });
        }
    </script>
</body>
</html>