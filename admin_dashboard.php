<?php
// admin_dashboard.php - Admin dashboard with analytics
session_start();
require_once 'db.php';

// Check if user is logged in and is admin
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Admin') {
    header("Location: index.php");
    exit();
}

// Get admin information
$user_id = $_SESSION['user_id'];
$stmt = $conn->prepare("SELECT * FROM Users WHERE UserID = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$admin = $stmt->get_result()->fetch_assoc();

// --- 1. CORE KPIs ---
$total_assets = $conn->query("SELECT COUNT(*) as count FROM Assets WHERE IsActive = 1")->fetch_assoc()['count'];
$total_value_query = $conn->query("SELECT SUM(CurrentValue) as total FROM Assets WHERE IsActive = 1")->fetch_assoc();
$total_value = $total_value_query['total'] ? $total_value_query['total'] : 0;

$assigned_assets = $conn->query("SELECT COUNT(*) as count FROM Assets WHERE Status = 'Assigned' AND IsActive = 1")->fetch_assoc()['count'];
$utilization_rate = $total_assets > 0 ? round(($assigned_assets / $total_assets) * 100) : 0;

$active_incidents = 0;
try {
    $active_incidents = $conn->query("SELECT COUNT(*) as count FROM AssetIncidents WHERE Status IN ('Pending', 'In Progress')")->fetch_assoc()['count'];
} catch (Exception $e) {} // Fallback if table doesn't exist yet

$pending_requests = 0;
try {
    $pending_requests = $conn->query("SELECT COUNT(*) as count FROM AssetRequests WHERE Status = 'Pending'")->fetch_assoc()['count'];
} catch (Exception $e) {} // Fallback if table doesn't exist yet

// --- 2. CHART DATA: Value by Category ---
$category_labels = [];
$category_values = [];
$cat_query = $conn->query("
    SELECT c.CategoryName, SUM(a.CurrentValue) as total_val 
    FROM AssetCategories c 
    LEFT JOIN Assets a ON c.CategoryID = a.CategoryID AND a.IsActive = 1
    GROUP BY c.CategoryID 
    ORDER BY total_val DESC LIMIT 5
");
while ($row = $cat_query->fetch_assoc()) {
    $category_labels[] = $row['CategoryName'];
    $category_values[] = $row['total_val'] ? $row['total_val'] : 0;
}

// --- 3. CHART DATA: Assets by Location ---
$location_labels = [];
$location_counts = [];
$loc_query = $conn->query("
    SELECT l.LocationName, COUNT(a.AssetID) as count 
    FROM AssetLocations l 
    LEFT JOIN Assets a ON l.LocationID = a.LocationID AND a.IsActive = 1
    GROUP BY l.LocationID 
    ORDER BY count DESC LIMIT 5
");
while ($row = $loc_query->fetch_assoc()) {
    $location_labels[] = $row['LocationName'];
    $location_counts[] = $row['count'];
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Analytics Dashboard - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root {
            --bg-color: #f8fafc; --card-bg: #ffffff; --text-primary: #1e293b; --text-secondary: #64748b;
            --border-color: #e2e8f0; --brand-blue: #0ea5e9; --brand-blue-light: #e0f2fe;
            --success: #10b981; --warning: #f59e0b; --danger: #ef4444; --purple: #8b5cf6;
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        .dashboard-container { width: 100%; min-height: 100vh; display: flex; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; transition: all 0.3s ease; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); }
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        /* KPI Stat Cards */
        .stats-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1.5rem; margin-bottom: 2rem; }
        .stat-card { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); display: flex; align-items: center; justify-content: space-between; transition: transform 0.2s; }
        .stat-card:hover { transform: translateY(-3px); box-shadow: 0 4px 12px rgba(0,0,0,0.08); }
        
        .stat-info h3 { font-size: 0.8rem; text-transform: uppercase; color: var(--text-secondary); margin-bottom: 0.25rem; font-weight: 600; letter-spacing: 0.05em; }
        .stat-number { font-size: 1.6rem; font-weight: 700; color: var(--text-primary); }
        
        .stat-icon { width: 50px; height: 50px; border-radius: 12px; display: flex; align-items: center; justify-content: center; font-size: 1.4rem; flex-shrink: 0; }
        .icon-blue { background: #e0f2fe; color: #0284c7; }
        .icon-green { background: #dcfce7; color: #16a34a; }
        .icon-purple { background: #f3e8ff; color: #7c3aed; }
        .icon-red { background: #fee2e2; color: #dc2626; }
        .icon-yellow { background: #fef3c7; color: #d97706; }

        /* Charts Section */
        .charts-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 1.5rem; margin-bottom: 2rem; }
        .chart-container { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); min-width: 0; display: flex; flex-direction: column; }
        .section-title { font-size: 1.05rem; font-weight: 600; margin-bottom: 1.5rem; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem; border-bottom: 1px dashed var(--border-color); padding-bottom: 0.75rem; }
        .canvas-wrapper { position: relative; height: 250px; width: 100%; flex: 1; display: flex; justify-content: center; align-items: center; }

        /* Tables Section */
        .tables-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(400px, 1fr)); gap: 1.5rem; }
        .table-card { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-width: 0; }
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 0.75rem; text-align: left; border-bottom: 1px solid var(--border-color); font-size: 0.9rem; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.8rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.05em; }
        tr:hover td { background: #f8fafc; }

        /* Minimal Badges */
        .badge { padding: 0.3rem 0.75rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 600; display: inline-block; background: #f8fafc; border: 1px solid var(--border-color); }
        .badge-pending { color: #d97706; border-color: #fde68a; background: #fffbeb; }
        .badge-approved { color: #0284c7; border-color: #bae6fd; background: #f0f9ff; }
        .badge-high { color: #dc2626; border-color: #fca5a5; background: #fef2f2; }
        .badge-medium { color: #d97706; border-color: #fde68a; background: #fffbeb; }
        .badge-completed { color: #059669; border-color: #a7f3d0; background: #ecfdf5; }
        .badge-inprogress { color: #8b5cf6; border-color: #ddd6fe; background: #f3e8ff; }

        .btn-link { color: var(--brand-blue); text-decoration: none; font-weight: 600; font-size: 0.85rem; padding: 0.4rem 0.8rem; border-radius: 0.375rem; background: var(--brand-blue-light); transition: 0.2s; }
        .btn-link:hover { background: var(--brand-blue); color: white; }

        @media (max-width: 768px) { .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; } .charts-grid { grid-template-columns: 1fr; } .tables-grid { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1>Analytics Dashboard</h1>
                <p>Welcome back, <?php echo htmlspecialchars($admin['Username']); ?>. Here is your operational overview.</p>
            </div>
        </div>

        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-info">
                    <h3>Total Assets</h3>
                    <div class="stat-number"><?php echo number_format($total_assets); ?></div>
                </div>
                <div class="stat-icon icon-blue"><i class="fas fa-boxes"></i></div>
            </div>
            <div class="stat-card">
                <div class="stat-info">
                    <h3>Portfolio Value</h3>
                    <div class="stat-number">₱<?php echo number_format($total_value, 2); ?></div>
                </div>
                <div class="stat-icon icon-green"><i class="fas fa-money-bill-wave"></i></div>
            </div>
            <div class="stat-card">
                <div class="stat-info">
                    <h3>Asset Utilization</h3>
                    <div class="stat-number"><?php echo $utilization_rate; ?>%</div>
                </div>
                <div class="stat-icon icon-purple"><i class="fas fa-people-carry"></i></div>
            </div>
            <div class="stat-card">
                <div class="stat-info">
                    <h3>Active Incidents</h3>
                    <div class="stat-number"><?php echo number_format($active_incidents); ?></div>
                </div>
                <div class="stat-icon icon-red"><i class="fas fa-exclamation-triangle"></i></div>
            </div>
            <div class="stat-card">
                <div class="stat-info">
                    <h3>Pending Requests</h3>
                    <div class="stat-number"><?php echo number_format($pending_requests); ?></div>
                </div>
                <div class="stat-icon icon-yellow"><i class="fas fa-clipboard-list"></i></div>
            </div>
        </div>

        <div class="charts-grid">
            <div class="chart-container">
                <div class="section-title"><i class="fas fa-chart-bar" style="color: var(--brand-blue);"></i> Value by Category (₱)</div>
                <div class="canvas-wrapper">
                    <?php if (count($category_labels) > 0): ?>
                        <canvas id="categoryChart"></canvas>
                    <?php else: ?>
                        <div style="color: var(--text-secondary); text-align: center;"><i class="fas fa-box-open" style="font-size: 2rem; margin-bottom: 0.5rem; color: var(--border-color);"></i><br>No financial data available</div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="chart-container">
                <div class="section-title"><i class="fas fa-map-marker-alt" style="color: var(--brand-blue);"></i> Assets by Location</div>
                <div class="canvas-wrapper">
                    <?php if (count($location_labels) > 0): ?>
                        <canvas id="locationChart"></canvas>
                    <?php else: ?>
                        <div style="color: var(--text-secondary); text-align: center;"><i class="fas fa-box-open" style="font-size: 2rem; margin-bottom: 0.5rem; color: var(--border-color);"></i><br>No location data available</div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="tables-grid">
            <div class="table-card" style="grid-column: 1 / -1;">
                <div class="section-title" style="border: none; margin-bottom: 0.5rem;">
                    <div><i class="fas fa-tools" style="color: var(--text-secondary);"></i> Recent Maintenance Activity</div>
                </div>
                <table>
                    <thead>
                        <tr><th>Asset Tag</th><th>Type</th><th>Technician</th><th>Cost</th><th>Status</th></tr>
                    </thead>
                    <tbody>
                        <?php
                        $maint_query = $conn->query("
                            SELECT m.MaintenanceID, a.AssetTag, m.MaintenanceType, m.PerformedBy, m.Cost, m.Status 
                            FROM AssetMaintenance m 
                            JOIN Assets a ON m.AssetID = a.AssetID 
                            ORDER BY m.MaintenanceDate DESC LIMIT 4
                        ");
                        if ($maint_query->num_rows > 0) {
                            while ($mnt = $maint_query->fetch_assoc()):
                                $status_class = 'badge-' . strtolower(str_replace(' ', '', $mnt['Status']));
                        ?>
                        <tr>
                            <td><strong style="color: var(--text-primary);"><?php echo htmlspecialchars($mnt['AssetTag']); ?></strong></td>
                            <td><?php echo htmlspecialchars($mnt['MaintenanceType']); ?></td>
                            <td><?php echo htmlspecialchars($mnt['PerformedBy']) ?: '-'; ?></td>
                            <td style="font-weight: 600;">₱<?php echo number_format($mnt['Cost'], 2); ?></td>
                            <td><span class="badge <?php echo $status_class; ?>"><?php echo $mnt['Status']; ?></span></td>
                        </tr>
                        <?php 
                            endwhile;
                        } else {
                            echo "<tr><td colspan='5' style='text-align:center; padding: 2rem; color: var(--text-secondary);'>No recent maintenance records.</td></tr>";
                        }
                        ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
    Chart.defaults.font.family = "'Inter', sans-serif";
    Chart.defaults.color = '#64748b';
    
    // Brand Color Palette
    const colorPalette = ['#0ea5e9', '#10b981', '#f59e0b', '#8b5cf6', '#ef4444', '#64748b'];
    const chartOptions = { responsive: true, maintainAspectRatio: false };

    // 1. Bar Chart: Value by Category
    <?php if (count($category_labels) > 0): ?>
    const ctxCategory = document.getElementById('categoryChart').getContext('2d');
    new Chart(ctxCategory, {
        type: 'bar',
        data: {
            labels: <?php echo json_encode($category_labels); ?>,
            datasets: [{
                label: 'Portfolio Value (₱)',
                data: <?php echo json_encode($category_values); ?>,
                backgroundColor: '#0ea5e9',
                borderRadius: 4
            }]
        },
        options: {
            ...chartOptions,
            plugins: { 
                legend: { display: false },
                tooltip: { callbacks: { label: function(context) { return '₱' + context.raw.toLocaleString(); } } }
            },
            scales: { 
                y: { beginAtZero: true, grid: { color: '#e2e8f0', drawBorder: false }, ticks: { callback: function(value) { return '₱' + value; } } },
                x: { grid: { display: false, drawBorder: false } }
            }
        }
    });
    <?php endif; ?>

    // 2. Polar Area / Doughnut Chart: Location
    <?php if (count($location_labels) > 0): ?>
    const ctxLocation = document.getElementById('locationChart').getContext('2d');
    new Chart(ctxLocation, {
        type: 'doughnut',
        data: {
            labels: <?php echo json_encode($location_labels); ?>,
            datasets: [{
                data: <?php echo json_encode($location_counts); ?>,
                backgroundColor: colorPalette,
                borderWidth: 0,
                cutout: '70%'
            }]
        },
        options: {
            ...chartOptions,
            plugins: { legend: { position: 'right', labels: { boxWidth: 12, padding: 15 } } }
        }
    });
    <?php endif; ?>
</script>
</body>
</html>