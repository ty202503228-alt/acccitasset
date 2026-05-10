<?php
// profile.php - User Profile & Account Settings
session_start();
require_once 'db.php';

// Check if user is logged in
if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit();
}

$user_id = $_SESSION['user_id'];

// --- BULLETPROOF AUDIT LOG HELPER ---
function recordAuditLog($conn, $asset_id, $action, $user_id, $notes = '') {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? substr($_SERVER['REMOTE_ADDR'], 0, 45) : 'UNKNOWN';
    $user_agent = isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 255) : 'UNKNOWN';
    $asset_id_val = (!empty($asset_id) && $asset_id > 0) ? (int)$asset_id : null;
    
    $log_stmt = $conn->prepare("INSERT INTO AssetAuditLog (AssetID, Action, ChangedBy, IPAddress, UserAgent, Notes) VALUES (?, ?, ?, ?, ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param("isisss", $asset_id_val, $action, (int)$user_id, $ip, $user_agent, $notes);
        $log_stmt->execute();
        $log_stmt->close();
    }
}

// --- HANDLE AJAX POST REQUESTS ---
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    // UPDATE PROFILE DETAILS
    if ($action === 'update_profile') {
        $full_name = trim($_POST['full_name']);
        $email = trim($_POST['email']);
        $position = trim($_POST['position']);
        $location_id = !empty($_POST['location_id']) ? intval($_POST['location_id']) : null;
        
        // Validate Email Uniqueness (excluding current user)
        $check = $conn->prepare("SELECT UserID FROM Users WHERE EmailAddress = ? AND UserID != ? AND IsActive = 1");
        $check->bind_param("si", $email, $user_id);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Email address is already in use by another account.']);
            exit();
        }
        
        $stmt = $conn->prepare("UPDATE Users SET FullName = ?, EmailAddress = ?, Position = ?, LocationID = ? WHERE UserID = ?");
        $stmt->bind_param("sssii", $full_name, $email, $position, $location_id, $user_id);
        
        if ($stmt->execute()) {
            // Update Session Variables
            $_SESSION['full_name'] = $full_name;
            $_SESSION['email'] = $email;
            
            recordAuditLog($conn, null, 'UPDATE', $user_id, "User updated their personal profile details.");
            echo json_encode(['success' => true, 'message' => 'Profile details updated successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // CHANGE PASSWORD
    if ($action === 'change_password') {
        $current_password = $_POST['current_password'];
        $new_password = $_POST['new_password'];
        $confirm_password = $_POST['confirm_password'];
        
        if ($new_password !== $confirm_password) {
            echo json_encode(['success' => false, 'message' => 'New passwords do not match.']);
            exit();
        }
        
        if (strlen($new_password) < 4) {
            echo json_encode(['success' => false, 'message' => 'New password must be at least 4 characters long.']);
            exit();
        }
        
        // Verify current password
        $stmt = $conn->prepare("SELECT PasswordHash FROM Users WHERE UserID = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        
        if ($user['PasswordHash'] !== $current_password) {
            echo json_encode(['success' => false, 'message' => 'Incorrect current password.']);
            exit();
        }
        
        // Update Password
        $update = $conn->prepare("UPDATE Users SET PasswordHash = ? WHERE UserID = ?");
        $update->bind_param("si", $new_password, $user_id);
        
        if ($update->execute()) {
            recordAuditLog($conn, null, 'UPDATE', $user_id, "User successfully changed their account password.");
            echo json_encode(['success' => true, 'message' => 'Password updated successfully.']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
}

// Fetch current user details
$stmt = $conn->prepare("
    SELECT u.*, l.LocationName 
    FROM Users u 
    LEFT JOIN AssetLocations l ON u.LocationID = l.LocationID 
    WHERE u.UserID = ?
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$current_user_data = $stmt->get_result()->fetch_assoc();

// Fetch locations for dropdown
$locations = $conn->query("SELECT LocationID, LocationName FROM AssetLocations WHERE IsActive = 1 ORDER BY LocationName");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-hover: #0284c7;
            --brand-blue-light: #e0f2fe; --success: #10b981; --warning: #f59e0b; --danger: #ef4444;
        }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; display: flex; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        /* Profile Layout */
        .profile-layout { display: flex; gap: 2rem; align-items: flex-start; }
        
        /* Left Sidebar: Profile Overview */
        .profile-sidebar { width: 320px; background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); padding: 2rem 1.5rem; text-align: center; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); flex-shrink: 0; }
        
        .avatar-lg { width: 120px; height: 120px; border-radius: 50%; background: linear-gradient(135deg, var(--brand-blue), #8b5cf6); color: white; display: flex; align-items: center; justify-content: center; font-size: 3rem; font-weight: 700; margin: 0 auto 1.5rem auto; box-shadow: 0 10px 25px -5px rgba(14, 165, 233, 0.4); border: 4px solid #fff; }
        
        .profile-sidebar h2 { font-size: 1.25rem; font-weight: 700; color: var(--text-primary); margin-bottom: 0.25rem; }
        .profile-sidebar p { color: var(--text-secondary); font-size: 0.9rem; margin-bottom: 1.5rem; }
        
        .role-badge { display: inline-block; padding: 0.4rem 1rem; background: var(--brand-blue-light); color: var(--brand-blue); border-radius: 2rem; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; margin-bottom: 2rem; }
        .role-badge.admin { background: #f3e8ff; color: #8b5cf6; }

        .info-list { text-align: left; border-top: 1px dashed var(--border-color); padding-top: 1.5rem; }
        .info-item { margin-bottom: 1rem; display: flex; align-items: center; gap: 10px; font-size: 0.9rem; color: var(--text-primary); }
        .info-item i { width: 20px; text-align: center; color: var(--brand-blue); }
        
        /* Right Side: Forms */
        .profile-main { flex: 1; min-width: 0; }
        
        .tabs-container { margin-bottom: 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; gap: 1.5rem; overflow-x: auto; white-space: nowrap; }
        .tab-btn { background: transparent; border: none; padding: 0.75rem 0.5rem; cursor: pointer; font-weight: 600; color: var(--text-secondary); font-family: 'Inter', sans-serif; font-size: 0.95rem; border-bottom: 3px solid transparent; transition: 0.2s; display: flex; align-items: center; gap: 8px;}
        .tab-btn:hover { color: var(--brand-blue); }
        .tab-btn.active { color: var(--brand-blue); border-bottom-color: var(--brand-blue); }
        
        .tab-content { display: none; background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); padding: 2rem; box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05); animation: fadeIn 0.3s ease; }
        .tab-content.active { display: block; }
        @keyframes fadeIn { from { opacity: 0; transform: translateY(5px); } to { opacity: 1; transform: translateY(0); } }

        .form-section-title { font-size: 1.1rem; font-weight: 700; color: var(--text-primary); margin-bottom: 1.5rem; display: flex; align-items: center; gap: 8px; border-bottom: 1px solid var(--border-color); padding-bottom: 1rem;}

        .form-row { display: grid; grid-template-columns: repeat(auto-fit, minmax(250px, 1fr)); gap: 1.25rem; margin-bottom: 1.25rem; }
        .form-group { display: flex; flex-direction: column; margin-bottom: 1.25rem; }
        .form-group:last-child { margin-bottom: 0; }
        .form-group label { font-size: 0.85rem; font-weight: 600; margin-bottom: 0.5rem; color: var(--text-secondary); }
        .form-group input, .form-group select { padding: 0.8rem 1rem; background: #f8fafc; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.95rem; color: var(--text-primary); font-family: 'Inter', sans-serif; transition: all 0.2s ease; outline: none; font-weight: 500;}
        .form-group input:focus, .form-group select:focus { border-color: var(--brand-blue); background: #ffffff; box-shadow: 0 0 0 3px var(--brand-blue-light); }
        .form-group input[readonly] { background: #e2e8f0; color: var(--text-secondary); cursor: not-allowed; border-color: transparent;}
        
        .btn-submit { background: var(--brand-blue); color: white; border: none; padding: 0.85rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; transition: 0.2s; font-size: 0.95rem; display: inline-flex; align-items: center; gap: 8px; margin-top: 1rem; box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); transform: translateY(-1px); }

        @media (max-width: 968px) {
            .profile-layout { flex-direction: column; }
            .profile-sidebar { width: 100%; }
        }
        @media (max-width: 768px) {
            .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-user-circle" style="color: var(--brand-blue); margin-right: 8px;"></i> My Profile</h1>
                <p>Manage your account settings and personal details.</p>
            </div>
        </div>

        <div class="profile-layout">
            
            <div class="profile-sidebar">
                <div class="avatar-lg">
                    <?php echo strtoupper(substr($current_user_data['FullName'] ?? $current_user_data['Username'], 0, 1)); ?>
                </div>
                <h2><?php echo htmlspecialchars($current_user_data['FullName']); ?></h2>
                <p>@<?php echo htmlspecialchars($current_user_data['Username']); ?></p>
                
                <div class="role-badge <?php echo $current_user_data['Role'] === 'Admin' ? 'admin' : ''; ?>">
                    <?php echo htmlspecialchars($current_user_data['Role']); ?> Account
                </div>

                <div class="info-list">
                    <div class="info-item">
                        <i class="fas fa-briefcase"></i> 
                        <?php echo htmlspecialchars($current_user_data['Position'] ?? 'No Position Set'); ?>
                    </div>
                    <div class="info-item">
                        <i class="fas fa-building"></i> 
                        <?php echo htmlspecialchars($current_user_data['LocationName'] ?? 'No Location Assigned'); ?>
                    </div>
                    <div class="info-item">
                        <i class="fas fa-envelope"></i> 
                        <?php echo htmlspecialchars($current_user_data['EmailAddress']); ?>
                    </div>
                    <div class="info-item">
                        <i class="fas fa-clock"></i> 
                        Joined: <?php echo date('M Y', strtotime($current_user_data['CreatedAt'])); ?>
                    </div>
                </div>
            </div>

            <div class="profile-main">
                
                <div class="tabs-container">
                    <button class="tab-btn active" onclick="switchTab('details')" id="btn-tab-details"><i class="fas fa-id-card"></i> Personal Details</button>
                    <button class="tab-btn" onclick="switchTab('security')" id="btn-tab-security"><i class="fas fa-shield-alt"></i> Security & Password</button>
                </div>

                <div id="tab-details" class="tab-content active">
                    <div class="form-section-title">Update Information</div>
                    
                    <form id="profileForm">
                        <input type="hidden" name="action" value="update_profile">
                        
                        <div class="form-row">
                            <div class="form-group">
                                <label>Full Name</label>
                                <input type="text" name="full_name" value="<?php echo htmlspecialchars($current_user_data['FullName']); ?>" required>
                            </div>
                            <div class="form-group">
                                <label>Username <span style="color:var(--text-secondary); font-weight:400;">(Cannot be changed)</span></label>
                                <input type="text" value="<?php echo htmlspecialchars($current_user_data['Username']); ?>" readonly>
                            </div>
                        </div>

                        <div class="form-group">
                            <label>Email Address</label>
                            <input type="email" name="email" value="<?php echo htmlspecialchars($current_user_data['EmailAddress']); ?>" required>
                        </div>

                        <div class="form-row">
                            <div class="form-group">
                                <label>Job Title / Position</label>
                                <input type="text" name="position" value="<?php echo htmlspecialchars($current_user_data['Position']); ?>" required>
                            </div>
                            <div class="form-group">
                                <label>Primary Department / Location</label>
                                <select name="location_id">
                                    <option value="">-- Unassigned --</option>
                                    <?php while($loc = $locations->fetch_assoc()): ?>
                                        <option value="<?php echo $loc['LocationID']; ?>" <?php echo ($current_user_data['LocationID'] == $loc['LocationID']) ? 'selected' : ''; ?>>
                                            <?php echo htmlspecialchars($loc['LocationName']); ?>
                                        </option>
                                    <?php endwhile; ?>
                                </select>
                            </div>
                        </div>

                        <button type="submit" class="btn-submit" id="btn-profile"><i class="fas fa-save"></i> Save Changes</button>
                    </form>
                </div>

                <div id="tab-security" class="tab-content">
                    <div class="form-section-title" style="color: var(--danger);"><i class="fas fa-lock"></i> Change Password</div>
                    
                    <form id="passwordForm">
                        <input type="hidden" name="action" value="change_password">
                        
                        <div class="form-group">
                            <label>Current Password</label>
                            <input type="password" name="current_password" required placeholder="Enter your current password">
                        </div>

                        <div class="form-row" style="margin-top: 1.5rem; padding-top: 1.5rem; border-top: 1px dashed var(--border-color);">
                            <div class="form-group">
                                <label>New Password</label>
                                <input type="password" name="new_password" required placeholder="Minimum 4 characters">
                            </div>
                            <div class="form-group">
                                <label>Confirm New Password</label>
                                <input type="password" name="confirm_password" required placeholder="Re-type new password">
                            </div>
                        </div>

                        <button type="submit" class="btn-submit" id="btn-password" style="background: var(--danger); box-shadow: 0 4px 6px -1px rgba(239, 68, 68, 0.2);"><i class="fas fa-key"></i> Update Password</button>
                    </form>
                </div>

            </div>
        </div>
    </div>
</div>

<script>
    // Tab Switcher
    function switchTab(tabName) {
        document.querySelectorAll('.tab-content').forEach(el => el.classList.remove('active'));
        document.querySelectorAll('.tab-btn').forEach(el => el.classList.remove('active'));
        document.getElementById('tab-' + tabName).classList.add('active');
        document.getElementById('btn-tab-' + tabName).classList.add('active');
    }

    // Submit Profile Details
    document.getElementById('profileForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('btn-profile');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
        btn.disabled = true;

        fetch('profile.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Updated!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                setTimeout(() => location.reload(), 1500); // Reload to reflect changes
            } else {
                Swal.fire('Error!', response.message, 'error');
            }
        })
        .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
    });

    // Submit Password Change
    document.getElementById('passwordForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const btn = document.getElementById('btn-password');
        const origText = btn.innerHTML;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Updating...';
        btn.disabled = true;

        fetch('profile.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Secure!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                this.reset(); // Clear form
            } else {
                Swal.fire('Error!', response.message, 'error');
            }
        })
        .finally(() => { btn.innerHTML = origText; btn.disabled = false; });
    });
</script>
</body>
</html>