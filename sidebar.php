<?php
// sidebar.php - Shared sidebar component for all dashboards
// Ensure session is started if not already
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Safely retrieve the Full Name. Fallback to username, then 'User' if neither exists.
$current_name = !empty($_SESSION['full_name']) ? $_SESSION['full_name'] : (isset($_SESSION['username']) ? $_SESSION['username'] : 'User');
$current_role = isset($_SESSION['role']) ? $_SESSION['role'] : 'Employee';

// Check DB directly for live approval rights so we don't have to force users to re-login
$has_approval_rights = false;
$has_incident_approval_rights = false;
global $conn;
if (isset($conn) && isset($_SESSION['user_id'])) {
    $uid = (int)$_SESSION['user_id'];
    $q = $conn->query("SELECT CanEvaluate, CanNote, CanBudgetNote, CanApprove, CanEvaluateIncident, CanNoteIncident, CanBudgetNoteIncident, CanApproveIncident FROM Users WHERE UserID = $uid");
    if ($q && $row = $q->fetch_assoc()) {
        // Asset Request Rights
        $has_approval_rights = (!empty($row['CanEvaluate']) || !empty($row['CanNote']) || !empty($row['CanBudgetNote']) || !empty($row['CanApprove']));
        // Incident Report Rights
        $has_incident_approval_rights = (!empty($row['CanEvaluateIncident']) || !empty($row['CanNoteIncident']) || !empty($row['CanBudgetNoteIncident']) || !empty($row['CanApproveIncident']));
    }
}
?>

<style>
    /* Premium Colorful Sidebar Styles */
    :root {
        --sidebar-bg: #ffffff;
        --sidebar-border: #e2e8f0;
        --text-primary: #0f172a;
        --text-secondary: #64748b;
        --text-muted: #94a3b8;
        --brand-color: #0ea5e9;
        --brand-light: #f0f9ff;
        --hover-bg: #f8fafc;
        --active-bg: #f0f9ff;
        --active-border: #0ea5e9;
        --danger-color: #ef4444;
        --danger-hover: #fee2e2;
    }

    .sidebar {
        width: 280px;
        background: var(--sidebar-bg);
        border-right: 1px solid var(--sidebar-border);
        padding: 1.5rem 1.25rem;
        position: fixed;
        height: 100vh;
        transition: transform 0.3s cubic-bezier(0.4, 0, 0.2, 1);
        z-index: 100;
        box-shadow: 4px 0 24px rgba(15, 23, 42, 0.02);
        display: flex;
        flex-direction: column;
    }

    .logo {
        display: flex;
        align-items: center;
        gap: 12px;
        font-size: 1.5rem;
        font-weight: 800;
        color: var(--text-primary);
        margin-bottom: 1.5rem;
        padding: 0.5rem 0.5rem 1.5rem 0.5rem;
        border-bottom: 1px solid var(--sidebar-border);
        flex-shrink: 0;
        letter-spacing: -0.5px;
    }

    .logo i {
        color: transparent;
        background: linear-gradient(135deg, #0ea5e9, #3b82f6);
        -webkit-background-clip: text;
        background-clip: text;
        font-size: 1.8rem;
        padding: 0.2rem;
    }

    .nav-menu {
        list-style: none;
        padding: 0;
        margin: 0;
        flex: 1;
        overflow-y: auto;
        padding-right: 0.25rem;
    }

    .nav-menu::-webkit-scrollbar { width: 5px; }
    .nav-menu::-webkit-scrollbar-track { background: transparent; }
    .nav-menu::-webkit-scrollbar-thumb { background-color: transparent; border-radius: 10px; transition: 0.3s;}
    .nav-menu:hover::-webkit-scrollbar-thumb { background-color: #cbd5e1; }

    .nav-section-title {
        font-size: 0.7rem;
        text-transform: uppercase;
        letter-spacing: 0.1em;
        color: var(--text-muted);
        font-weight: 700;
        margin: 1.5rem 0 0.5rem 0.75rem;
    }

    .nav-item {
        margin-bottom: 0.15rem;
    }

    .nav-link {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 0.65rem 0.75rem;
        color: var(--text-secondary);
        text-decoration: none;
        border-radius: 0.5rem;
        font-weight: 600;
        font-size: 0.95rem;
        transition: all 0.2s ease;
        border: 1px solid transparent;
    }

    .nav-link:hover {
        background: var(--hover-bg);
        color: var(--text-primary);
        transform: translateX(4px);
    }

    .nav-link.active {
        background: var(--active-bg);
        color: var(--brand-color);
        border-color: #bae6fd;
        box-shadow: 0 2px 4px rgba(14, 165, 233, 0.05);
    }

    .nav-link.active:hover {
        transform: translateX(0); 
    }

    /* Colorful Icon System */
    .nav-link i {
        width: 22px;
        font-size: 1.15rem;
        text-align: center;
        opacity: 0.75;
        transition: 0.2s cubic-bezier(0.175, 0.885, 0.32, 1.275);
    }

    .nav-link:hover i, .nav-link.active i { 
        opacity: 1; 
        transform: scale(1.15);
    }

    /* Individual Icon Colors */
    .icon-dashboard { color: #0ea5e9; } /* Blue */
    .icon-assets { color: #6366f1; }    /* Indigo */
    .icon-qr { color: #0d9488; }        /* Dark Teal */
    .icon-assignments { color: #10b981; } /* Emerald */
    .icon-requests { color: #f59e0b; }    /* Amber */
    .icon-incidents { color: #ef4444; }   /* Red */
    .icon-maintenance { color: #f97316; } /* Orange */
    .icon-categories { color: #8b5cf6; }  /* Purple */
    .icon-locations { color: #14b8a6; }   /* Teal */
    .icon-suppliers { color: #06b6d4; }   /* Cyan */
    .icon-users { color: #ec4899; }       /* Pink */
    .icon-audit { color: #84cc16; }       /* Lime */
    .icon-reports { color: #3b82f6; }     /* Royal Blue */
    .icon-log { color: #64748b; }         /* Slate */
    .icon-profile { color: #f43f5e; }     /* Rose */

    /* --- Sleek Profile Footer --- */
    .sidebar-footer {
        margin-top: 1rem;
        padding-top: 1.25rem;
        border-top: 1px solid var(--sidebar-border);
        flex-shrink: 0;
    }

    .user-card {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 0.75rem;
        background: #f8fafc;
        border-radius: 0.75rem;
        border: 1px solid var(--sidebar-border);
        transition: 0.2s;
    }
    
    .user-card:hover {
        background: #f1f5f9;
        border-color: #cbd5e1;
    }

    .user-avatar {
        width: 38px;
        height: 38px;
        border-radius: 0.5rem;
        background: linear-gradient(135deg, #0ea5e9, #3b82f6);
        color: #ffffff;
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1.1rem;
        font-weight: 700;
        flex-shrink: 0;
        box-shadow: 0 2px 6px rgba(14, 165, 233, 0.4);
    }

    .user-details {
        display: flex;
        flex-direction: column;
        overflow: hidden;
        flex: 1;
    }

    .user-name {
        font-weight: 700;
        color: var(--text-primary);
        font-size: 0.85rem;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .user-role {
        font-size: 0.75rem;
        color: var(--text-secondary);
        font-weight: 600;
        text-transform: uppercase;
        letter-spacing: 0.5px;
        margin-top: 2px;
    }

    .logout-btn {
        display: flex;
        align-items: center;
        justify-content: center;
        width: 32px;
        height: 32px;
        color: var(--text-secondary);
        background: transparent;
        border-radius: 0.375rem;
        text-decoration: none;
        transition: 0.2s;
    }

    .logout-btn:hover {
        background: var(--danger-hover);
        color: var(--danger-color);
    }

    /* Mobile sidebar styles */
    .sidebar-toggle {
        display: none;
        position: fixed;
        top: 1rem;
        left: 1rem;
        z-index: 101;
        background: var(--card-bg);
        border: 1px solid var(--sidebar-border);
        color: var(--brand-color);
        padding: 0.6rem 0.8rem;
        border-radius: 0.5rem;
        cursor: pointer;
        font-size: 1.2rem;
        box-shadow: 0 4px 6px -1px rgba(0,0,0,0.05);
        transition: 0.2s;
    }

    .sidebar-toggle:hover { color: #0284c7; background: #f0f9ff; }

    .sidebar-overlay {
        display: none;
        position: fixed;
        top: 0; left: 0; width: 100%; height: 100%;
        background: rgba(15, 23, 42, 0.5);
        backdrop-filter: blur(3px);
        z-index: 99;
    }

    @media (max-width: 768px) {
        .sidebar { transform: translateX(-100%); width: 280px; }
        .sidebar.active { transform: translateX(0); }
        .sidebar-toggle { display: block; }
        .sidebar-overlay.active { display: block; }
    }
</style>

<script>
    function toggleSidebar() {
        const sidebar = document.querySelector('.sidebar');
        const overlay = document.querySelector('.sidebar-overlay');
        sidebar.classList.toggle('active');
        if (overlay) overlay.classList.toggle('active');
    }
</script>

<div class="sidebar">
    <div class="logo">
        <i class="fas fa-cubes"></i>
        <span>AssetFlow</span>
    </div>

    <ul class="nav-menu">
        <?php if ($current_role == 'Admin'): ?>
            <li class="nav-item">
                <a href="admin_dashboard.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'admin_dashboard.php' ? 'active' : ''; ?>">
                    <i class="fas fa-chart-line icon-dashboard"></i>
                    <span>Dashboard</span>
                </a>
            </li>

            <div class="nav-section-title">Asset Management</div>
            <li class="nav-item">
                <a href="assets.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'assets.php' ? 'active' : ''; ?>">
                    <i class="fas fa-laptop icon-assets"></i>
                    <span>Asset Register</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="qr_scanner.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'qr_scanner.php' ? 'active' : ''; ?>">
                    <i class="fas fa-qrcode icon-qr"></i>
                    <span>QR Scanner</span>
                </a>
            </li>

            <div class="nav-section-title">Operations</div>
            <li class="nav-item">
                <a href="assignments.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'assignments.php' ? 'active' : ''; ?>">
                    <i class="fas fa-people-carry icon-assignments"></i>
                    <span>Assign Assets</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="requests.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'requests.php' ? 'active' : ''; ?>">
                    <i class="fas fa-clipboard-list icon-requests"></i>
                    <span>Manage Asset Requests</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="incident_reports.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'incident_reports.php' ? 'active' : ''; ?>">
                    <i class="fas fa-exclamation-triangle icon-incidents"></i>
                    <span>Manage Incident Reports</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="maintenance.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'maintenance.php' ? 'active' : ''; ?>">
                    <i class="fas fa-tools icon-maintenance"></i>
                    <span>Manage Maintenance Reports</span>
                </a>
            </li>

            <div class="nav-section-title">Administration</div>
            <li class="nav-item">
                <a href="asset_categories.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'asset_categories.php' ? 'active' : ''; ?>">
                    <i class="fas fa-tags icon-categories"></i>
                    <span>Categories</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="locations.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'locations.php' ? 'active' : ''; ?>">
                    <i class="fas fa-building icon-locations"></i>
                    <span>Locations</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="suppliers.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'suppliers.php' ? 'active' : ''; ?>">
                    <i class="fas fa-truck icon-suppliers"></i>
                    <span>Suppliers</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="users.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'users.php' ? 'active' : ''; ?>">
                    <i class="fas fa-users icon-users"></i>
                    <span>Users</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="inventory_audit.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'inventory_audit.php' ? 'active' : ''; ?>">
                    <i class="fas fa-clipboard-check icon-audit"></i>
                    <span>Inventory Audit</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="reports.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'reports.php' ? 'active' : ''; ?>">
                    <i class="fas fa-chart-pie icon-reports"></i>
                    <span>Reports</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="audit_log.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'audit_log.php' ? 'active' : ''; ?>">
                    <i class="fas fa-history icon-log"></i>
                    <span>System Audit Log</span>
                </a>
            </li>
            
            <div class="nav-section-title">Account</div>
            <li class="nav-item">
                <a href="profile.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'profile.php' ? 'active' : ''; ?>">
                    <i class="fas fa-user-circle icon-profile"></i>
                    <span>My Profile</span>
                </a>
            </li>

        <?php else: ?>
            <li class="nav-item">
                <a href="employee_dashboard.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'employee_dashboard.php' ? 'active' : ''; ?>">
                    <i class="fas fa-chart-line icon-dashboard"></i>
                    <span>Dashboard</span>
                </a>
            </li>

            <div class="nav-section-title">My Workspace</div>
            <li class="nav-item">
                <a href="my_assets.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'my_assets.php' ? 'active' : ''; ?>">
                    <i class="fas fa-laptop-house icon-assets"></i>
                    <span>My Assets</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="qr_scanner.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'qr_scanner.php' ? 'active' : ''; ?>">
                    <i class="fas fa-qrcode icon-qr"></i>
                    <span>QR Scanner</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="my_requests.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'my_requests.php' ? 'active' : ''; ?>">
                    <i class="fas fa-clipboard-list icon-requests"></i>
                    <span>My Requests</span>
                </a>
            </li>
            <li class="nav-item">
                <a href="my_incidents.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'my_incidents.php' ? 'active' : ''; ?>">
                    <i class="fas fa-exclamation-triangle icon-incidents"></i>
                    <span>My Incidents</span>
                </a>
            </li>
            
            <?php if ($has_approval_rights || $has_incident_approval_rights): ?>
            <div class="nav-section-title">Team & Approvals</div>
            
            <?php if ($has_approval_rights): ?>
            <li class="nav-item">
                <a href="requests.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'requests.php' ? 'active' : ''; ?>">
                    <i class="fas fa-tasks icon-requests"></i>
                    <span>Manage Asset Requests</span>
                </a>
            </li>
            <?php endif; ?>
            
            <?php if ($has_incident_approval_rights): ?>
            <li class="nav-item">
                <a href="incident_reports.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'incident_reports.php' ? 'active' : ''; ?>">
                    <i class="fas fa-exclamation-triangle icon-incidents"></i>
                    <span>Manage Incident Reports</span>
                </a>
            </li>
            <?php endif; ?>

            <?php endif; ?>
            
            <div class="nav-section-title">Account</div>
            <li class="nav-item">
                <a href="profile.php" class="nav-link <?php echo basename($_SERVER['PHP_SELF']) == 'profile.php' ? 'active' : ''; ?>">
                    <i class="fas fa-user-circle icon-profile"></i>
                    <span>My Profile</span>
                </a>
            </li>
        <?php endif; ?>
    </ul>

    <div class="sidebar-footer">
        <div class="user-card">
            <div class="user-avatar" title="<?php echo htmlspecialchars($current_name); ?>">
                <?php echo strtoupper(substr($current_name, 0, 1)); ?>
            </div>
            <div class="user-details">
                <span class="user-name" title="<?php echo htmlspecialchars($current_name); ?>"><?php echo htmlspecialchars($current_name); ?></span>
                <span class="user-role"><?php echo htmlspecialchars($current_role); ?></span>
            </div>
            <a href="logout.php" class="logout-btn" title="Logout securely">
                <i class="fas fa-sign-out-alt"></i>
            </a>
        </div>
    </div>
</div>

<button class="sidebar-toggle" onclick="toggleSidebar()">
    <i class="fas fa-bars"></i>
</button>
<div class="sidebar-overlay" onclick="toggleSidebar()"></div>