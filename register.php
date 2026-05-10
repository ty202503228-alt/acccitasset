<?php
// register.php - User registration page
session_start();
require_once 'db.php';

$error_message = '';
$success_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['register_submit'])) {
    $full_name = trim($_POST['full_name']);
    $username = trim($_POST['username']);
    $email = trim($_POST['email']);
    $position = trim($_POST['position']);
    $location_id = !empty($_POST['location_id']) ? $_POST['location_id'] : null;
    $password = $_POST['password'];
    $confirm_password = $_POST['confirm_password'];
    
    $role = 'Employee';
    
    $errors = [];
    
    if (empty($full_name)) $errors[] = "Full name is required.";
    if (empty($username)) $errors[] = "Username is required.";
    if (strlen($username) < 3) $errors[] = "Username must be at least 3 characters.";
    if (empty($email)) $errors[] = "Email is required.";
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = "Invalid email format.";
    if (empty($position)) $errors[] = "Position/Job Title is required.";
    if (empty($password)) $errors[] = "Password is required.";
    if (strlen($password) < 4) $errors[] = "Password must be at least 4 characters.";
    if ($password !== $confirm_password) $errors[] = "Passwords do not match.";
    
    if (empty($errors)) {
        $checkStmt = $conn->prepare("SELECT UserID FROM Users WHERE Username = ? OR EmailAddress = ?");
        $checkStmt->bind_param("ss", $username, $email);
        $checkStmt->execute();
        $checkResult = $checkStmt->get_result();
        
        if ($checkResult->num_rows > 0) {
            $errors[] = "Username or email already exists.";
        }
        $checkStmt->close();
    }
    
    if (empty($errors)) {
        $stmt = $conn->prepare("INSERT INTO Users (FullName, Username, EmailAddress, Position, LocationID, PasswordHash, Role, IsActive) VALUES (?, ?, ?, ?, ?, ?, ?, 1)");
        $stmt->bind_param("ssssiss", $full_name, $username, $email, $position, $location_id, $password, $role);
        
        if ($stmt->execute()) {
            $success_message = "Registration successful! You can now sign in.";
            $_POST = array(); // Clear form data on success
        } else {
            $error_message = "Registration failed: " . $conn->error;
        }
        $stmt->close();
    } else {
        $error_message = implode("<br>", $errors);
    }
}

// --- Dynamic Location Data ---
$locTypesQuery = $conn->query("SELECT DISTINCT LocationType FROM AssetLocations WHERE LocationType IS NOT NULL AND LocationType != '' AND IsActive = 1 ORDER BY LocationType");
$locationTypesHtml = "<option value=''>All Types</option>";
while($row = $locTypesQuery->fetch_assoc()) {
    $type = htmlspecialchars($row['LocationType']);
    $locationTypesHtml .= "<option value='{$type}'>{$type}</option>";
}

$locQuery = $conn->query("SELECT LocationID, LocationName, LocationType FROM AssetLocations WHERE IsActive = 1 ORDER BY LocationName");
$locationNamesHtml = "<option value=''>Select Location (Optional)</option>";
while($row = $locQuery->fetch_assoc()) {
    $locId = $row['LocationID'];
    $locName = htmlspecialchars($row['LocationName']);
    $locType = htmlspecialchars($row['LocationType']);
    $selected = (isset($_POST['location_id']) && $_POST['location_id'] == $locId) ? 'selected' : '';
    $locationNamesHtml .= "<option value='{$locId}' data-type='{$locType}' {$selected}>{$locName}</option>";
}
// -----------------------------
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes">
    <title>Create Account | AssetFlow Enterprise</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700;800;900&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <style>
        :root {
            --primary: #0ea5e9;
            --primary-dark: #0284c7;
            --primary-light: #e0f2fe;
            --secondary: #8b5cf6;
            --secondary-light: #ede9fe;
            --success: #10b981;
            --warning: #f59e0b;
            --danger: #ef4444;
            --dark: #0f172a;
            --dark-surface: #1e293b;
            --gray: #64748b;
            --light: #f8fafc;
            --border: #e2e8f0;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }

        body {
            font-family: 'Inter', sans-serif;
            background: #ffffff;
            color: var(--dark);
            overflow-x: hidden;
            height: 100vh;
        }

        /* Split Screen Layout */
        .auth-layout {
            display: flex;
            min-height: 100vh;
            width: 100%;
        }

        /* --- Left Side: Visual Graphic Panel --- */
        .auth-visual {
            flex: 1;
            background: linear-gradient(135deg, var(--dark), var(--dark-surface));
            position: relative;
            overflow: hidden;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            padding: 4rem;
            color: white;
        }

        /* Animated Blobs inside Visual Panel */
        .visual-blob {
            position: absolute;
            border-radius: 50%;
            filter: blur(80px);
            opacity: 0.5;
            z-index: 1;
            animation: float 20s infinite ease-in-out;
        }
        .blob-1 { width: 400px; height: 400px; background: var(--primary); top: -10%; left: -10%; }
        .blob-2 { width: 500px; height: 500px; background: var(--secondary); bottom: -20%; right: -10%; animation-delay: -5s; }

        @keyframes float {
            0%, 100% { transform: translate(0, 0); }
            50% { transform: translate(50px, 50px); }
        }

        .visual-content {
            position: relative;
            z-index: 10;
            width: 100%;
            max-width: 480px;
        }

        .visual-header h1 {
            font-size: 3rem;
            font-weight: 800;
            line-height: 1.1;
            margin-bottom: 1.5rem;
            letter-spacing: -1px;
        }

        .visual-header h1 span {
            background: linear-gradient(135deg, #38bdf8, #a78bfa);
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }

        .visual-header p {
            font-size: 1.1rem;
            color: #cbd5e1;
            line-height: 1.6;
            margin-bottom: 3rem;
        }

        /* Abstract Mockup UI Graphic */
        .mockup-window {
            background: rgba(255, 255, 255, 0.05);
            backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 1.25rem;
            padding: 1.5rem;
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.3);
            transform: perspective(1000px) rotateY(5deg) rotateX(2deg);
            transition: transform 0.5s ease;
        }

        .mockup-window:hover {
            transform: perspective(1000px) rotateY(0deg) rotateX(0deg) translateY(-5px);
        }

        .mockup-header {
            display: flex;
            gap: 8px;
            margin-bottom: 1.5rem;
        }
        .mockup-dot { width: 12px; height: 12px; border-radius: 50%; background: #475569; }
        .mockup-dot.red { background: #ef4444; }
        .mockup-dot.yellow { background: #f59e0b; }
        .mockup-dot.green { background: #10b981; }

        .mockup-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
        }
        
        .mockup-card {
            background: rgba(255, 255, 255, 0.05);
            padding: 1.25rem;
            border-radius: 0.75rem;
            border: 1px solid rgba(255, 255, 255, 0.05);
        }

        .mockup-icon {
            width: 32px; height: 32px;
            border-radius: 0.5rem;
            background: rgba(14, 165, 233, 0.2);
            color: #38bdf8;
            display: flex; align-items: center; justify-content: center;
            margin-bottom: 0.75rem;
        }

        .mockup-card.purple .mockup-icon { background: rgba(139, 92, 246, 0.2); color: #a78bfa; }
        
        .mockup-value { font-size: 1.1rem; font-weight: 700; margin-bottom: 0.25rem; color: white; }
        .mockup-label { font-size: 0.75rem; color: #94a3b8; text-transform: uppercase; letter-spacing: 0.5px;}

        /* --- Right Side: Form Panel --- */
        .auth-form-panel {
            flex: 1.2;
            display: flex;
            flex-direction: column;
            justify-content: center;
            align-items: center;
            padding: 3rem 2rem;
            background: var(--light);
            overflow-y: auto;
        }

        .auth-form-wrapper {
            width: 100%;
            max-width: 550px; 
            margin: auto 0;
        }

        .logo-mobile {
            display: none;
            align-items: center;
            gap: 10px;
            font-size: 1.5rem;
            font-weight: 800;
            margin-bottom: 2rem;
            background: linear-gradient(135deg, var(--primary), var(--secondary));
            -webkit-background-clip: text;
            background-clip: text;
            color: transparent;
        }

        .auth-header {
            margin-bottom: 2rem;
        }

        .auth-header h2 {
            font-size: 2rem;
            font-weight: 800;
            color: var(--dark);
            margin-bottom: 0.5rem;
        }

        .auth-header p {
            color: var(--gray);
            font-size: 1rem;
        }

        .alert {
            padding: 1rem;
            border-radius: 0.75rem;
            margin-bottom: 1.5rem;
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 0.9rem;
            font-weight: 500;
        }

        .alert-error {
            background: #fee2e2;
            border: 1px solid #fecaca;
            color: var(--danger);
        }

        .alert-success {
            background: #dcfce7;
            border: 1px solid #bbf7d0;
            color: var(--success);
        }

        .form-row {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 1rem;
        }

        .input-group {
            margin-bottom: 1.25rem;
        }

        .input-group label {
            display: block;
            font-size: 0.85rem;
            font-weight: 600;
            margin-bottom: 0.5rem;
            color: var(--dark);
        }
        
        .required { color: var(--danger); margin-left: 2px; }

        .input-wrapper {
            position: relative;
        }

        .input-wrapper i {
            position: absolute;
            left: 1rem;
            top: 50%;
            transform: translateY(-50%);
            color: var(--gray);
            transition: 0.3s;
            pointer-events: none;
        }

        .input-wrapper input,
        .input-wrapper select {
            width: 100%;
            padding: 0.85rem 1rem 0.85rem 2.8rem;
            border: 1px solid var(--border);
            border-radius: 0.75rem;
            font-size: 0.95rem;
            transition: 0.3s;
            font-family: 'Inter', sans-serif;
            background: white;
            color: var(--dark);
        }

        .input-wrapper select {
            appearance: none;
            cursor: pointer;
            padding-right: 2.5rem;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' fill='none' viewBox='0 0 24 24' stroke='%2364748b'%3E%3Cpath stroke-linecap='round' stroke-linejoin='round' stroke-width='2' d='M19 9l-7 7-7-7'%3E%3C/path%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 1rem center;
            background-size: 1.2rem;
        }

        .input-wrapper input:focus,
        .input-wrapper select:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 4px var(--primary-light);
        }

        .input-wrapper input:focus + i,
        .input-wrapper select:focus + i {
            color: var(--primary);
        }

        /* Password strength indicator */
        .password-strength {
            margin-top: 0.5rem;
            font-size: 0.7rem;
        }

        .strength-bar {
            height: 4px;
            background: #e2e8f0;
            border-radius: 4px;
            margin-top: 0.5rem;
            overflow: hidden;
        }

        .strength-fill {
            height: 100%;
            width: 0%;
            transition: width 0.3s;
            border-radius: 4px;
        }

        .info-note {
            background: var(--primary-light);
            border-radius: 0.75rem;
            padding: 0.75rem 1rem;
            margin: 1rem 0;
            font-size: 0.8rem;
            font-weight: 500;
            color: var(--primary-dark);
            display: flex;
            align-items: flex-start;
            gap: 10px;
        }

        .info-note i {
            color: var(--primary);
            margin-top: 2px;
        }

        .register-btn {
            width: 100%;
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            color: white;
            border: none;
            padding: 1.1rem;
            border-radius: 0.75rem;
            font-weight: 700;
            font-size: 1rem;
            cursor: pointer;
            transition: all 0.3s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            margin-top: 0.5rem;
            box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2);
        }

        .register-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px -5px rgba(14, 165, 233, 0.4);
        }

        .register-btn:active {
            transform: translateY(0);
        }

        .login-link {
            text-align: center;
            margin-top: 2rem;
            font-size: 0.95rem;
            color: var(--gray);
        }

        .login-link a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 700;
            transition: 0.3s;
        }

        .login-link a:hover {
            color: var(--primary-dark);
            text-decoration: underline;
        }

        /* Responsive Breakpoints */
        @media (max-width: 968px) {
            .auth-visual {
                display: none; 
            }
            
            .logo-mobile {
                display: flex;
            }
            
            .auth-form-panel {
                background: #ffffff;
                padding: 2rem 1.5rem;
            }

            .form-row { 
                grid-template-columns: 1fr; 
                gap: 0; 
            }
        }
    </style>
</head>
<body>

<div class="auth-layout">
    
    <div class="auth-visual">
        <div class="visual-blob blob-1"></div>
        <div class="visual-blob blob-2"></div>
        
        <div class="visual-content">
            <div class="visual-header">
                <h1>Join the <span>ecosystem.</span></h1>
                <p>Create your employee profile to seamlessly request hardware, report issues, and track your assigned assets.</p>
            </div>

            <div class="mockup-window">
                <div class="mockup-header">
                    <div class="mockup-dot red"></div>
                    <div class="mockup-dot yellow"></div>
                    <div class="mockup-dot green"></div>
                </div>
                <div class="mockup-grid">
                    <div class="mockup-card">
                        <div class="mockup-icon"><i class="fas fa-laptop"></i></div>
                        <div class="mockup-value">Check Out</div>
                        <div class="mockup-label">Access Equipment</div>
                    </div>
                    <div class="mockup-card purple">
                        <div class="mockup-icon"><i class="fas fa-clipboard-list"></i></div>
                        <div class="mockup-value">Requests</div>
                        <div class="mockup-label">Track Status</div>
                    </div>
                    <div style="grid-column: 1 / -1; margin-top: 1rem;">
                        <div style="height: 12px; width: 100%; background: rgba(255,255,255,0.1); border-radius: 6px; margin-bottom: 8px;"></div>
                        <div style="height: 12px; width: 70%; background: rgba(255,255,255,0.1); border-radius: 6px; margin-bottom: 8px;"></div>
                        <div style="height: 12px; width: 85%; background: rgba(255,255,255,0.1); border-radius: 6px;"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="auth-form-panel">
        <div class="auth-form-wrapper">
            
            <div class="logo-mobile">
                <i class="fas fa-cubes"></i>
                <span>AssetFlow</span>
            </div>

            <div class="auth-header">
                <h2>Create Account</h2>
                <p>Set up your employee profile to get started.</p>
            </div>
            
            <?php if ($error_message): ?>
                <div class="alert alert-error">
                    <i class="fas fa-exclamation-circle"></i>
                    <div><?php echo $error_message; ?></div>
                </div>
            <?php endif; ?>
            
            <?php if ($success_message): ?>
                <div class="alert alert-success">
                    <i class="fas fa-check-circle"></i>
                    <div><?php echo $success_message; ?></div>
                </div>
            <?php endif; ?>
            
            <form action="" method="POST" id="registerForm">
                
                <div class="input-group">
                    <label>Full Name <span class="required">*</span></label>
                    <div class="input-wrapper">
                        <i class="fas fa-id-card"></i>
                        <input type="text" name="full_name" placeholder="e.g., John Michael Doe" value="<?php echo isset($_POST['full_name']) ? htmlspecialchars($_POST['full_name']) : ''; ?>" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="input-group">
                        <label>Username <span class="required">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-user"></i>
                            <input type="text" name="username" placeholder="Choose a username" value="<?php echo isset($_POST['username']) ? htmlspecialchars($_POST['username']) : ''; ?>" required>
                        </div>
                    </div>
                    
                    <div class="input-group">
                        <label>Email Address <span class="required">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-envelope"></i>
                            <input type="email" name="email" placeholder="you@company.com" value="<?php echo isset($_POST['email']) ? htmlspecialchars($_POST['email']) : ''; ?>" required>
                        </div>
                    </div>
                </div>

                <div class="input-group">
                    <label>Position / Job Title <span class="required">*</span></label>
                    <div class="input-wrapper">
                        <i class="fas fa-briefcase"></i>
                        <input type="text" name="position" placeholder="e.g., Software Engineer" value="<?php echo isset($_POST['position']) ? htmlspecialchars($_POST['position']) : ''; ?>" required>
                    </div>
                </div>

                <div class="form-row">
                    <div class="input-group">
                        <label>Location Type</label>
                        <div class="input-wrapper">
                            <i class="fas fa-layer-group"></i>
                            <select id="location-type-filter" name="location_type">
                                <?php echo $locationTypesHtml; ?>
                            </select>
                        </div>
                    </div>
                    
                    <div class="input-group">
                        <label>Department / Location</label>
                        <div class="input-wrapper">
                            <i class="fas fa-building"></i>
                            <select id="location-filter" name="location_id">
                                <?php echo $locationNamesHtml; ?>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="form-row">
                    <div class="input-group">
                        <label>Password <span class="required">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-key"></i>
                            <input type="password" name="password" id="password" placeholder="Min. 4 characters" required>
                        </div>
                        <div class="password-strength">
                            <div class="strength-bar">
                                <div class="strength-fill" id="strengthFill"></div>
                            </div>
                        </div>
                    </div>
                    
                    <div class="input-group">
                        <label>Confirm Password <span class="required">*</span></label>
                        <div class="input-wrapper">
                            <i class="fas fa-check-circle"></i>
                            <input type="password" name="confirm_password" id="confirmPassword" placeholder="Re-enter password" required>
                        </div>
                    </div>
                </div>
                
                <div class="info-note">
                    <i class="fas fa-info-circle"></i>
                    <span>Your account will be created with "Employee" privileges. You can view your assigned assets and submit requests immediately.</span>
                </div>
                
                <button type="submit" name="register_submit" class="register-btn">
                    Create Account <i class="fas fa-user-plus"></i>
                </button>

            </form>
            
            <div class="login-link">
                Already have an account? <a href="index.php">Sign in here</a>
            </div>

        </div>
    </div>

</div>

<script>
    // --- Dynamic Location Filtering ---
    const locTypeFilter = document.getElementById('location-type-filter');
    const locNameFilter = document.getElementById('location-filter');

    if (locTypeFilter && locNameFilter) {
        // Clone all options for safe manipulation (bypasses display:none bugs on mobile browsers)
        const allOptions = Array.from(locNameFilter.querySelectorAll('option'));

        locTypeFilter.addEventListener('change', function() {
            const selectedType = this.value;
            
            // Clear current options
            locNameFilter.innerHTML = '';
            
            // Add back relevant options
            allOptions.forEach(opt => {
                if (opt.value === '' || selectedType === '' || opt.getAttribute('data-type') === selectedType) {
                    locNameFilter.appendChild(opt);
                }
            });
            
            locNameFilter.value = ''; // Reset selection
        });
    }

    // --- Password strength indicator ---
    const passwordInput = document.getElementById('password');
    const confirmInput = document.getElementById('confirmPassword');
    const strengthFill = document.getElementById('strengthFill');

    function checkPasswordStrength() {
        const password = passwordInput.value;
        let strength = 0;
        
        if (password.length >= 4) strength = 25;
        if (password.length >= 6) strength = 50;
        if (password.length >= 8 && /[A-Z]/.test(password)) strength = 75;
        if (password.length >= 10 && /[A-Z]/.test(password) && /[0-9]/.test(password)) strength = 100;
        
        strengthFill.style.width = strength + '%';
        
        if (strength <= 25) {
            strengthFill.style.backgroundColor = '#ef4444';
        } else if (strength <= 50) {
            strengthFill.style.backgroundColor = '#f59e0b';
        } else if (strength <= 75) {
            strengthFill.style.backgroundColor = '#eab308';
        } else {
            strengthFill.style.backgroundColor = '#10b981';
        }
    }

    passwordInput.addEventListener('input', checkPasswordStrength);
    
    // Real-time password match validation
    confirmInput.addEventListener('input', function() {
        if (passwordInput.value !== confirmInput.value) {
            confirmInput.style.borderColor = '#ef4444';
            confirmInput.nextElementSibling.style.color = '#ef4444';
        } else {
            confirmInput.style.borderColor = '#10b981';
            confirmInput.nextElementSibling.style.color = '#10b981';
        }
    });
    
    passwordInput.addEventListener('input', function() {
        if (confirmInput.value && passwordInput.value !== confirmInput.value) {
            confirmInput.style.borderColor = '#ef4444';
            confirmInput.nextElementSibling.style.color = '#ef4444';
        } else if (confirmInput.value) {
            confirmInput.style.borderColor = '#10b981';
            confirmInput.nextElementSibling.style.color = '#10b981';
        }
    });
</script>
</body>
</html>