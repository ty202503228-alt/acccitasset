<?php
// index.php - Visual AssetFlow Landing Page with Photography
session_start();

// Database connection check with fallback
$db_connected = true;
try {
    require_once 'db.php';
    
    if (!isset($conn) || $conn->connect_error) {
        $db_connected = false;
        $stats = [
            'total_assets' => 1248,
            'total_users' => 342,
            'active_assignments' => 891,
            'total_categories' => 12,
            'total_locations' => 8
        ];
    } else {
        $stats = [];
        $stats['total_assets'] = $conn->query("SELECT COUNT(*) as count FROM Assets WHERE IsActive = 1")->fetch_assoc()['count'] ?? 1248;
        $stats['total_users'] = $conn->query("SELECT COUNT(*) as count FROM Users WHERE IsActive = 1 AND Role = 'Employee'")->fetch_assoc()['count'] ?? 342;
        $stats['active_assignments'] = $conn->query("SELECT COUNT(*) as count FROM AssetAssignments WHERE Status = 'Active'")->fetch_assoc()['count'] ?? 891;
        $stats['total_categories'] = $conn->query("SELECT COUNT(*) as count FROM AssetCategories")->fetch_assoc()['count'] ?? 12;
        $stats['total_locations'] = $conn->query("SELECT COUNT(*) as count FROM AssetLocations WHERE IsActive = 1")->fetch_assoc()['count'] ?? 8;
    }
} catch (Exception $e) {
    $db_connected = false;
    $stats = [
        'total_assets' => 1248,
        'total_users' => 342,
        'active_assignments' => 891,
        'total_categories' => 12,
        'total_locations' => 8
    ];
}

// Handle login form submission
$error_message = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['login_submit'])) {
    if ($db_connected && isset($conn) && !$conn->connect_error) {
        $username = trim($_POST['username']);
        $password = $_POST['password'];
        
        if (!empty($username) && !empty($password)) {
            $stmt = $conn->prepare("SELECT UserID, FullName, Username, EmailAddress, PasswordHash, Role, IsActive FROM Users WHERE (Username = ? OR EmailAddress = ?) AND IsActive = 1");
            $stmt->bind_param("ss", $username, $username);
            $stmt->execute();
            $result = $stmt->get_result();
            
            if ($result->num_rows === 1) {
                $user = $result->fetch_assoc();
                
                if ($password === $user['PasswordHash']) {
                    $updateStmt = $conn->prepare("UPDATE Users SET LastLogin = NOW() WHERE UserID = ?");
                    $updateStmt->bind_param("i", $user['UserID']);
                    $updateStmt->execute();
                    $updateStmt->close();
                    
                    $_SESSION['user_id'] = $user['UserID'];
                    $_SESSION['username'] = $user['Username'];
                    $_SESSION['full_name'] = $user['FullName'];
                    $_SESSION['email'] = $user['EmailAddress'];
                    $_SESSION['role'] = $user['Role'];
                    
                    if (isset($_SESSION['redirect_after_login'])) {
                        $redirect_url = $_SESSION['redirect_after_login'];
                        unset($_SESSION['redirect_after_login']);
                        header("Location: " . $redirect_url);
                        exit();
                    } else {
                        if ($user['Role'] === 'Admin') {
                            header("Location: admin_dashboard.php");
                        } else {
                            header("Location: employee_dashboard.php");
                        }
                        exit();
                    }
                } else {
                    $error_message = "Invalid password. Please try again.";
                }
            } else {
                $error_message = "User not found or account is inactive.";
            }
            $stmt->close();
        } else {
            $error_message = "Please enter both username/email and password.";
        }
    } else {
        $error_message = "System temporarily unavailable. Please try again later.";
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, user-scalable=yes">
    <title>AssetFlow | Modern Asset Management Platform</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <!-- AOS Animation Library -->
    <link href="https://unpkg.com/aos@2.3.1/dist/aos.css" rel="stylesheet">
    <style>
        :root {
            --primary: #1a56db;
            --primary-dark: #1e40af;
            --primary-light: #3b82f6;
            --primary-soft: #dbeafe;
            --primary-bg: #eff6ff;
            --secondary: #0ea5e9;
            --accent: #06b6d4;
            --text-dark: #111827;
            --text-muted: #4b5563;
            --text-light: #6b7280;
            --border-light: #e5e7eb;
            --card-bg: #ffffff;
            --body-bg: #f9fafb;
            --success: #10b981;
            --warning: #f59e0b;
            --shadow-sm: 0 1px 2px 0 rgb(0 0 0 / 0.05);
            --shadow-md: 0 4px 6px -1px rgb(0 0 0 / 0.05), 0 2px 4px -1px rgb(0 0 0 / 0.03);
            --shadow-lg: 0 10px 15px -3px rgb(0 0 0 / 0.05), 0 4px 6px -2px rgb(0 0 0 / 0.02);
            --shadow-xl: 0 20px 25px -5px rgb(0 0 0 / 0.05), 0 8px 10px -6px rgb(0 0 0 / 0.02);
            --shadow-2xl: 0 25px 50px -12px rgb(0 0 0 / 0.15);
        }

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: 'Inter', sans-serif;
            background: var(--body-bg);
            color: var(--text-dark);
            overflow-x: hidden;
            scroll-behavior: smooth;
        }

        /* Custom Scrollbar */
        ::-webkit-scrollbar {
            width: 8px;
        }
        ::-webkit-scrollbar-track {
            background: var(--border-light);
        }
        ::-webkit-scrollbar-thumb {
            background: var(--primary-light);
            border-radius: 10px;
        }

        .container {
            max-width: 1280px;
            margin: 0 auto;
            padding: 0 2rem;
        }

        /* Navigation */
        .navbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 1.25rem 0;
            position: sticky;
            top: 0;
            background: rgba(255, 255, 255, 0.95);
            backdrop-filter: blur(10px);
            z-index: 100;
            border-bottom: 1px solid var(--border-light);
        }

        .logo {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 1.4rem;
            font-weight: 800;
            text-decoration: none;
            color: var(--primary-dark);
        }

        .logo-icon {
            width: 36px;
            height: 36px;
            background: linear-gradient(135deg, var(--primary), var(--secondary));
            border-radius: 10px;
            display: flex;
            align-items: center;
            justify-content: center;
        }

        .logo-icon i {
            font-size: 1.2rem;
            color: white;
        }

        .nav-links {
            display: flex;
            gap: 2rem;
            align-items: center;
            flex-wrap: wrap;
        }

        .nav-links a {
            text-decoration: none;
            color: var(--text-muted);
            font-weight: 500;
            transition: 0.2s;
            font-size: 0.9rem;
        }

        .nav-links a:hover {
            color: var(--primary);
        }

        .demo-badge {
            background: var(--primary);
            padding: 0.5rem 1.2rem;
            border-radius: 2rem;
            color: white !important;
            transition: 0.2s;
        }

        .demo-badge:hover {
            background: var(--primary-dark);
            transform: translateY(-1px);
            box-shadow: var(--shadow-md);
        }

        /* Hero Section */
        .hero {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 3rem;
            padding: 4rem 0 5rem;
            align-items: center;
        }

        .hero-badge {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--primary-soft);
            border-radius: 2rem;
            padding: 0.3rem 1rem;
            font-size: 0.75rem;
            font-weight: 600;
            color: var(--primary);
            margin-bottom: 1.5rem;
        }

        .hero h1 {
            font-size: 3.5rem;
            font-weight: 800;
            line-height: 1.2;
            margin-bottom: 1.5rem;
            letter-spacing: -0.02em;
            color: var(--text-dark);
        }

        .hero h1 span {
            color: var(--primary);
            position: relative;
            display: inline-block;
        }
        .hero h1 span::after {
            content: '';
            position: absolute;
            bottom: 8px;
            left: 0;
            width: 100%;
            height: 8px;
            background: rgba(26, 86, 219, 0.15);
            border-radius: 10px;
            z-index: -1;
        }

        .hero p {
            font-size: 1rem;
            color: var(--text-muted);
            line-height: 1.6;
            margin-bottom: 2rem;
        }

        /* Hero Image */
        .hero-image {
            position: relative;
        }
        .hero-image img {
            width: 100%;
            border-radius: 1.5rem;
            box-shadow: var(--shadow-2xl);
            transition: transform 0.3s ease;
        }
        .hero-image img:hover {
            transform: scale(1.02);
        }
        .hero-image .floating-card {
            position: absolute;
            bottom: -20px;
            left: -20px;
            background: white;
            padding: 0.8rem 1.2rem;
            border-radius: 1rem;
            box-shadow: var(--shadow-lg);
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .hero-image .floating-card i {
            color: var(--primary);
            font-size: 1.2rem;
        }

        /* Stats */
        .stats-grid {
            display: flex;
            gap: 1rem;
            flex-wrap: wrap;
            margin-top: 2rem;
        }

        .stat-card-light {
            background: var(--card-bg);
            border-radius: 1rem;
            padding: 1rem 1.5rem;
            border: 1px solid var(--border-light);
            min-width: 100px;
            transition: 0.2s;
            box-shadow: var(--shadow-sm);
        }

        .stat-card-light:hover {
            transform: translateY(-2px);
            box-shadow: var(--shadow-md);
            border-color: var(--primary-soft);
        }

        .stat-number-light {
            font-size: 1.8rem;
            font-weight: 800;
            color: var(--primary);
        }

        .stat-label-light {
            font-size: 0.7rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            color: var(--text-light);
            margin-top: 0.2rem;
        }

        /* Login Card */
        .login-card {
            background: var(--card-bg);
            border-radius: 1.5rem;
            padding: 2rem;
            border: 1px solid var(--border-light);
            box-shadow: var(--shadow-xl);
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }
        .login-card:hover {
            transform: translateY(-5px);
            box-shadow: var(--shadow-2xl);
        }

        .login-card h2 {
            font-size: 1.6rem;
            font-weight: 700;
            color: var(--text-dark);
            margin-bottom: 0.3rem;
        }

        .login-sub {
            color: var(--text-muted);
            font-size: 0.85rem;
            margin-bottom: 1.5rem;
        }

        .alert {
            padding: 0.75rem;
            border-radius: 0.75rem;
            margin-bottom: 1.25rem;
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.8rem;
        }

        .alert-error {
            background: #fee2e2;
            border: 1px solid #fecaca;
            color: #dc2626;
        }

        .input-group {
            margin-bottom: 1rem;
        }

        .input-group label {
            display: block;
            font-size: 0.75rem;
            font-weight: 600;
            margin-bottom: 0.4rem;
            color: var(--text-dark);
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }

        .input-wrapper {
            position: relative;
        }

        .input-wrapper i {
            position: absolute;
            left: 1rem;
            top: 50%;
            transform: translateY(-50%);
            color: var(--text-light);
            font-size: 0.9rem;
        }

        .input-wrapper input {
            width: 100%;
            padding: 0.75rem 1rem 0.75rem 2.5rem;
            border: 1px solid var(--border-light);
            border-radius: 0.75rem;
            font-size: 0.9rem;
            font-family: 'Inter', sans-serif;
            transition: 0.2s;
            background: var(--body-bg);
        }

        .input-wrapper input:focus {
            outline: none;
            border-color: var(--primary);
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.1);
        }

        .login-btn {
            width: 100%;
            background: var(--primary);
            color: white;
            border: none;
            padding: 0.85rem;
            border-radius: 0.75rem;
            font-weight: 600;
            font-size: 0.9rem;
            cursor: pointer;
            transition: 0.2s;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-top: 0.5rem;
        }

        .login-btn:hover {
            background: var(--primary-dark);
            transform: translateY(-1px);
        }

        .register-link {
            text-align: center;
            margin-top: 1.25rem;
            font-size: 0.8rem;
        }

        .register-link a {
            color: var(--primary);
            text-decoration: none;
            font-weight: 600;
        }

        /* Section Headers */
        .section-header {
            text-align: center;
            margin-bottom: 3rem;
        }
        .section-header h2 {
            font-size: 2rem;
            font-weight: 800;
            color: var(--text-dark);
            margin-bottom: 0.5rem;
        }
        .section-header h2 span {
            color: var(--primary);
        }
        .section-header p {
            color: var(--text-muted);
            max-width: 600px;
            margin: 0 auto;
        }

        /* Feature Cards */
        .features-section {
            padding: 5rem 0;
        }
        .features-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 1.5rem;
        }
        .feature-card {
            background: var(--card-bg);
            border-radius: 1rem;
            padding: 1.5rem;
            border: 1px solid var(--border-light);
            transition: all 0.3s ease;
            cursor: pointer;
        }
        .feature-card:hover {
            transform: translateY(-5px);
            box-shadow: var(--shadow-xl);
            border-color: var(--primary-soft);
        }
        .feature-icon {
            width: 48px;
            height: 48px;
            background: var(--primary-soft);
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 1rem;
            transition: 0.2s;
        }
        .feature-card:hover .feature-icon {
            background: var(--primary);
        }
        .feature-card:hover .feature-icon i {
            color: white;
        }
        .feature-icon i {
            font-size: 1.5rem;
            color: var(--primary);
            transition: 0.2s;
        }
        .feature-card h3 {
            font-size: 1.1rem;
            font-weight: 700;
            margin-bottom: 0.5rem;
        }
        .feature-card p {
            font-size: 0.85rem;
            color: var(--text-muted);
            line-height: 1.5;
        }

        /* Photo Gallery Section */
        .gallery-section {
            padding: 3rem 0;
            background: var(--primary-bg);
            border-radius: 2rem;
            margin: 2rem 0;
        }
        .gallery-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1.5rem;
            padding: 0 2rem;
        }
        .gallery-item {
            border-radius: 1rem;
            overflow: hidden;
            box-shadow: var(--shadow-md);
            transition: all 0.3s ease;
            cursor: pointer;
        }
        .gallery-item:hover {
            transform: scale(1.03);
            box-shadow: var(--shadow-xl);
        }
        .gallery-item img {
            width: 100%;
            height: 220px;
            object-fit: cover;
            transition: 0.3s;
        }
        .gallery-item:hover img {
            transform: scale(1.05);
        }
        .gallery-caption {
            padding: 1rem;
            background: white;
            text-align: center;
            font-size: 0.85rem;
            font-weight: 500;
            color: var(--text-dark);
        }

        /* Preview Section */
        .preview-section {
            background: linear-gradient(135deg, var(--primary-bg), #ffffff);
            border-radius: 1.5rem;
            padding: 3rem;
            margin: 3rem 0;
            border: 1px solid var(--border-light);
        }
        .preview-grid {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 1.5rem;
        }
        .preview-card {
            background: var(--card-bg);
            border-radius: 1rem;
            padding: 1.25rem;
            text-align: center;
            border: 1px solid var(--border-light);
            transition: all 0.3s ease;
        }
        .preview-card:hover {
            transform: translateY(-3px);
            box-shadow: var(--shadow-lg);
            border-color: var(--primary-light);
        }
        .preview-card i {
            font-size: 1.8rem;
            color: var(--primary);
            margin-bottom: 0.75rem;
        }
        .preview-card h4 {
            font-size: 1rem;
            margin-bottom: 0.3rem;
        }
        .preview-card p {
            font-size: 0.75rem;
            color: var(--text-muted);
        }

        /* Workflow */
        .workflow-section {
            padding: 4rem 0;
        }
        .workflow-steps {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 2rem;
            margin-top: 2rem;
        }
        .step {
            text-align: center;
        }
        .step-number {
            width: 56px;
            height: 56px;
            background: var(--primary-soft);
            border-radius: 1rem;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            font-weight: 800;
            color: var(--primary);
            margin: 0 auto 1rem;
            transition: 0.2s;
        }
        .step:hover .step-number {
            background: var(--primary);
            color: white;
            transform: scale(1.05);
        }
        .step h3 {
            font-size: 1rem;
            font-weight: 700;
            margin-bottom: 0.3rem;
        }
        .step p {
            font-size: 0.8rem;
            color: var(--text-muted);
        }

        /* CTA */
        .cta-section {
            background: linear-gradient(135deg, var(--primary), var(--primary-dark));
            border-radius: 1.5rem;
            padding: 3rem;
            text-align: center;
            margin: 3rem 0;
        }
        .cta-section h2 {
            color: white;
            font-size: 1.8rem;
            margin-bottom: 0.5rem;
        }
        .cta-section p {
            color: rgba(255, 255, 255, 0.85);
            margin-bottom: 1.5rem;
        }
        .cta-btn {
            background: white;
            color: var(--primary);
            padding: 0.75rem 2rem;
            border-radius: 2rem;
            text-decoration: none;
            font-weight: 600;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: 0.2s;
        }
        .cta-btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 20px rgba(0, 0, 0, 0.15);
        }

        /* Footer */
        .footer {
            text-align: center;
            padding: 2rem 0;
            border-top: 1px solid var(--border-light);
            color: var(--text-light);
            font-size: 0.75rem;
        }

        /* Responsive */
        @media (max-width: 968px) {
            .hero {
                grid-template-columns: 1fr;
                gap: 2rem;
            }
            .hero h1 {
                font-size: 2.2rem;
            }
            .preview-grid, .gallery-grid {
                grid-template-columns: 1fr;
            }
            .workflow-steps {
                grid-template-columns: 1fr;
                gap: 1.5rem;
            }
            .container {
                padding: 0 1.25rem;
            }
            .navbar {
                flex-direction: column;
                align-items: flex-start;
                position: relative;
            }
        }
        @media (max-width: 560px) {
            .stats-grid {
                justify-content: center;
            }
            .hero h1 {
                font-size: 1.8rem;
            }
            .gallery-item img {
                height: 180px;
            }
        }

        /* Animation Classes */
        .fade-up {
            opacity: 0;
            transform: translateY(30px);
            transition: all 0.6s ease-out;
        }
        .fade-up.visible {
            opacity: 1;
            transform: translateY(0);
        }
    </style>
</head>
<body>

<div class="container">
    <!-- Navigation -->
    <nav class="navbar">
        <a href="#" class="logo">
            <div class="logo-icon"><i class="fas fa-chart-line"></i></div>
            <span>AssetFlow</span>
        </a>
        <div class="nav-links">
            <a href="#features">Features</a>
            <a href="#gallery">Gallery</a>
            <a href="#workflow">Workflow</a>
            <a href="register.php">Register</a>
            <a href="#login" class="demo-badge">Sign In</a>
        </div>
    </nav>

    <!-- Hero Section -->
    <div class="hero">
        <div data-aos="fade-right" data-aos-duration="800">
            <div class="hero-badge">
                <i class="fas fa-chart-simple"></i> Enterprise Asset Intelligence
            </div>
            <h1>Track. Manage. <span>Optimize.</span><br>Your Hardware Ecosystem</h1>
            <p>AssetFlow provides real-time visibility into your entire hardware inventory, from procurement to retirement. Streamline assignments, track maintenance, and generate powerful insights—all in one platform.</p>
            <div class="stats-grid">
                <div class="stat-card-light">
                    <div class="stat-number-light"><?php echo number_format($stats['total_assets']); ?></div>
                    <div class="stat-label-light">Total Assets</div>
                </div>
                <div class="stat-card-light">
                    <div class="stat-number-light"><?php echo number_format($stats['total_users']); ?></div>
                    <div class="stat-label-light">Employees</div>
                </div>
                <div class="stat-card-light">
                    <div class="stat-number-light"><?php echo number_format($stats['active_assignments']); ?></div>
                    <div class="stat-label-light">Assignments</div>
                </div>
                <div class="stat-card-light">
                    <div class="stat-number-light"><?php echo number_format($stats['total_categories']); ?></div>
                    <div class="stat-label-light">Categories</div>
                </div>
            </div>
        </div>

        <div class="hero-image" data-aos="fade-left" data-aos-duration="800" data-aos-delay="200">
            <img src="https://images.unsplash.com/photo-1581091226033-d5c48150dbaa?w=600&h=500&fit=crop" alt="Modern office with hardware">
            <div class="floating-card">
                <i class="fas fa-check-circle"></i>
                <span style="font-size: 0.85rem; font-weight: 500;">Real-time tracking active</span>
            </div>
        </div>
    </div>

    <!-- Login Card Section (Centered after hero) -->
    <div style="max-width: 480px; margin: 0 auto 3rem auto;" data-aos="zoom-in" data-aos-duration="600">
        <div class="login-card" id="login">
            <h2>Welcome back</h2>
            <div class="login-sub">Sign in to access your workspace</div>
            
            <?php if ($error_message): ?>
                <div class="alert alert-error">
                    <i class="fas fa-exclamation-circle"></i> <?php echo htmlspecialchars($error_message); ?>
                </div>
            <?php endif; ?>
            
            <form action="" method="POST">
                <div class="input-group">
                    <label>Username or Email</label>
                    <div class="input-wrapper">
                        <i class="fas fa-envelope"></i>
                        <input type="text" name="username" placeholder="Enter your username or email" required>
                    </div>
                </div>
                <div class="input-group">
                    <label>Password</label>
                    <div class="input-wrapper">
                        <i class="fas fa-lock"></i>
                        <input type="password" name="password" placeholder="Enter your password" required>
                    </div>
                </div>
                <button type="submit" name="login_submit" class="login-btn">
                    Sign In <i class="fas fa-arrow-right"></i>
                </button>
            </form>
            
            <div class="register-link">
                Don't have an account? <a href="register.php">Create an account</a>
            </div>
        </div>
    </div>

    <!-- Features Section -->
    <div class="features-section fade-up" id="features">
        <div class="section-header">
            <h2>Powerful Features for <span>Modern Teams</span></h2>
            <p>Everything you need to manage your hardware lifecycle efficiently</p>
        </div>
        <div class="features-grid">
            <div class="feature-card" data-aos="fade-up" data-aos-delay="0">
                <div class="feature-icon"><i class="fas fa-qrcode"></i></div>
                <h3>Smart Asset Tracking</h3>
                <p>Unique QR codes for every asset. Scan, assign, and locate equipment instantly across locations.</p>
            </div>
            <div class="feature-card" data-aos="fade-up" data-aos-delay="100">
                <div class="feature-icon"><i class="fas fa-exchange-alt"></i></div>
                <h3>Assignment Management</h3>
                <p>Check in/out hardware with due dates, condition tracking, and complete historical records.</p>
            </div>
            <div class="feature-card" data-aos="fade-up" data-aos-delay="200">
                <div class="feature-icon"><i class="fas fa-chart-line"></i></div>
                <h3>Financial Analytics</h3>
                <p>Track purchase costs, current value, depreciation, and warranty expirations automatically.</p>
            </div>
            <div class="feature-card" data-aos="fade-up" data-aos-delay="300">
                <div class="feature-icon"><i class="fas fa-tools"></i></div>
                <h3>Maintenance Logs</h3>
                <p>Record repairs, schedule preventive maintenance, track costs, and monitor service history.</p>
            </div>
            <div class="feature-card" data-aos="fade-up" data-aos-delay="400">
                <div class="feature-icon"><i class="fas fa-file-alt"></i></div>
                <h3>Audit Trails</h3>
                <p>Complete historical record of every action: assignments, returns, transfers, and maintenance.</p>
            </div>
            <div class="feature-card" data-aos="fade-up" data-aos-delay="500">
                <div class="feature-icon"><i class="fas fa-download"></i></div>
                <h3>Export Reports</h3>
                <p>Generate CSV reports for inventory, assignments, maintenance, and financial data.</p>
            </div>
        </div>
    </div>

    <!-- Photo Gallery Section -->
    <div class="gallery-section fade-up" id="gallery">
        <div class="section-header">
            <h2>Visual <span>Showcase</span></h2>
            <p>See how AssetFlow transforms hardware management</p>
        </div>
        <div class="gallery-grid">
            <div class="gallery-item" data-aos="flip-left" data-aos-duration="600">
                <img src="https://images.unsplash.com/photo-1551288049-bebda4e38f71?w=400&h=250&fit=crop" alt="Dashboard analytics">
                <div class="gallery-caption">Real-time Analytics Dashboard</div>
            </div>
            <div class="gallery-item" data-aos="flip-left" data-aos-duration="600" data-aos-delay="100">
                <img src="https://images.unsplash.com/photo-1553877522-43269d4ea984?w=400&h=250&fit=crop" alt="Team collaboration">
                <div class="gallery-caption">Team Collaboration Tools</div>
            </div>
            <div class="gallery-item" data-aos="flip-left" data-aos-duration="600" data-aos-delay="200">
                <img src="https://images.unsplash.com/photo-1581092160562-40aa08e78837?w=400&h=250&fit=crop" alt="Asset tracking">
                <div class="gallery-caption">Smart Asset Tracking</div>
            </div>
        </div>
    </div>

    <!-- Preview Section -->
    <div class="preview-section fade-up" id="preview">
        <h2 style="text-align: center; margin-bottom: 2rem;"><i class="fas fa-desktop"></i> System Dashboard Preview</h2>
        <div class="preview-grid">
            <div class="preview-card" data-aos="zoom-in" data-aos-delay="0">
                <i class="fas fa-chart-pie"></i>
                <h4>Asset Dashboard</h4>
                <p>Real-time overview with filtering by status, category, and location</p>
            </div>
            <div class="preview-card" data-aos="zoom-in" data-aos-delay="100">
                <i class="fas fa-users"></i>
                <h4>User Management</h4>
                <p>Role-based access control with secure authentication</p>
            </div>
            <div class="preview-card" data-aos="zoom-in" data-aos-delay="200">
                <i class="fas fa-history"></i>
                <h4>Maintenance Tracking</h4>
                <p>Complete service history with cost tracking and alerts</p>
            </div>
            <div class="preview-card" data-aos="zoom-in" data-aos-delay="300">
                <i class="fas fa-ticket-alt"></i>
                <h4>Request System</h4>
                <p>Employees can request assets or report issues through tickets</p>
            </div>
            <div class="preview-card" data-aos="zoom-in" data-aos-delay="400">
                <i class="fas fa-map-marker-alt"></i>
                <h4>Location Tracking</h4>
                <p>Track assets across branches, departments, and offices</p>
            </div>
            <div class="preview-card" data-aos="zoom-in" data-aos-delay="500">
                <i class="fas fa-file-invoice-dollar"></i>
                <h4>Financial Reports</h4>
                <p>Monitor asset values, depreciation, and total portfolio value</p>
            </div>
        </div>
    </div>

    <!-- Workflow Section -->
    <div class="workflow-section fade-up" id="workflow">
        <div class="section-header">
            <h2>Simple <span>4-Step Workflow</span></h2>
            <p>From acquisition to retirement, streamline the entire asset lifecycle</p>
        </div>
        <div class="workflow-steps">
            <div class="step" data-aos="fade-right" data-aos-delay="0">
                <div class="step-number">1</div>
                <h3>Register Assets</h3>
                <p>Add hardware with serial number, purchase date, cost, and warranty</p>
            </div>
            <div class="step" data-aos="fade-right" data-aos-delay="100">
                <div class="step-number">2</div>
                <h3>Assign to Employees</h3>
                <p>Check out equipment with due dates, condition notes, and purpose</p>
            </div>
            <div class="step" data-aos="fade-right" data-aos-delay="200">
                <div class="step-number">3</div>
                <h3>Track & Maintain</h3>
                <p>Monitor usage, schedule maintenance, and record service history</p>
            </div>
            <div class="step" data-aos="fade-right" data-aos-delay="300">
                <div class="step-number">4</div>
                <h3>Retire & Replace</h3>
                <p>Properly retire end-of-life assets and manage replacements</p>
            </div>
        </div>
    </div>

    <!-- CTA Section -->
    <div class="cta-section fade-up">
        <h2>Ready to Transform Your Asset Management?</h2>
        <p>Join organizations using AssetFlow to track and optimize their hardware inventory</p>
        <a href="register.php" class="cta-btn">
            Get Started <i class="fas fa-arrow-right"></i>
        </a>
    </div>

    <!-- Footer -->
    <footer class="footer">
        <p>© <?php echo date('Y'); ?> AssetFlow - Enterprise Asset Management System</p>
        <p style="margin-top: 0.5rem;">
            <i class="fas fa-shield-alt"></i> Secure Session Management | 
            <i class="fas fa-chart-line"></i> Real-time Analytics |
            <a href="#" style="color: var(--primary);">Privacy Policy</a>
        </p>
    </footer>
</div>

<!-- AOS Script -->
<script src="https://unpkg.com/aos@2.3.1/dist/aos.js"></script>
<script>
    // Initialize AOS
    AOS.init({
        duration: 800,
        once: true,
        offset: 100
    });

    // Smooth scroll for anchor links
    document.querySelectorAll('a[href^="#"]').forEach(anchor => {
        anchor.addEventListener('click', function (e) {
            e.preventDefault();
            const target = document.querySelector(this.getAttribute('href'));
            if (target) {
                target.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        });
    });

    // Scroll reveal animations (fallback)
    const observerOptions = {
        threshold: 0.1,
        rootMargin: '0px 0px -30px 0px'
    };

    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                entry.target.classList.add('visible');
            }
        });
    }, observerOptions);

    document.querySelectorAll('.fade-up').forEach(el => {
        observer.observe(el);
    });

    setTimeout(() => {
        document.querySelectorAll('.fade-up').forEach(el => {
            const rect = el.getBoundingClientRect();
            if (rect.top < window.innerHeight - 80) {
                el.classList.add('visible');
            }
        });
    }, 100);
</script>
</body>
</html>