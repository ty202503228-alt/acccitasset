<?php
// employee_dashboard.php
session_start();
require_once 'db.php';

// Check if user is logged in and is an Employee
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Employee') {
    header("Location: index.php");
    exit();
}

$user_id = $_SESSION['user_id'];

// --- FETCH METRICS ---
// 1. Get count of assets assigned to this user
$stmt = $conn->prepare("SELECT COUNT(*) as count FROM Assets WHERE AssignedTo = ? AND IsActive = 1 AND Status != 'Lost'");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$my_assets_count = $stmt->get_result()->fetch_assoc()['count'];

// 2. Get count of pending requests
$stmt = $conn->prepare("SELECT COUNT(*) as count FROM AssetRequests WHERE RequestedBy = ? AND Status = 'Pending'");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$pending_requests = $stmt->get_result()->fetch_assoc()['count'];

// 3. Total requests made by user
$stmt = $conn->prepare("SELECT COUNT(*) as count FROM AssetRequests WHERE RequestedBy = ?");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$total_requests = $stmt->get_result()->fetch_assoc()['count'];

// 4. Active incidents (Pending or In Progress)
$stmt = $conn->prepare("SELECT COUNT(*) as count FROM AssetIncidents WHERE ReportedBy = ? AND Status IN ('Pending', 'In Progress')");
$stmt->bind_param("i", $user_id);
$stmt->execute();
// Use fallback of 0 if table doesn't exist yet to prevent errors
$active_incidents = 0;
try {
    $incident_res = $stmt->get_result();
    if($incident_res) $active_incidents = $incident_res->fetch_assoc()['count'];
} catch(Exception $e) {}

// --- FETCH CHART DATA ---
// 1. Assets by Category
$stmt = $conn->prepare("
    SELECT COALESCE(c.CategoryName, 'Uncategorized') as label, COUNT(a.AssetID) as value 
    FROM Assets a 
    LEFT JOIN AssetCategories c ON a.CategoryID = c.CategoryID 
    WHERE a.AssignedTo = ? AND a.IsActive = 1 AND a.Status != 'Lost'
    GROUP BY COALESCE(c.CategoryName, 'Uncategorized')
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$cat_result = $stmt->get_result();
$cat_labels = [];
$cat_data = [];
while ($row = $cat_result->fetch_assoc()) {
    $cat_labels[] = $row['label'];
    $cat_data[] = $row['value'];
}

// 2. Requests by Status
$stmt = $conn->prepare("
    SELECT Status as label, COUNT(*) as value 
    FROM AssetRequests 
    WHERE RequestedBy = ? 
    GROUP BY Status
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$req_result = $stmt->get_result();
$req_labels = [];
$req_data = [];
while ($row = $req_result->fetch_assoc()) {
    $req_labels[] = $row['label'];
    $req_data[] = $row['value'];
}

// --- FETCH LISTS ---
// 1. Recent Assigned Assets
$stmt = $conn->prepare("SELECT AssetTag, AssetName, Status FROM Assets WHERE AssignedTo = ? AND IsActive = 1 ORDER BY AssignedDate DESC LIMIT 5");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$my_assets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

// 2. Recent Requests
$stmt = $conn->prepare("SELECT RequestID, RequestType, Status, RequestDate FROM AssetRequests WHERE RequestedBy = ? ORDER BY RequestDate DESC LIMIT 5");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$my_requests = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Employee Analytics - AssetFlow</title>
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
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; }

        .header { margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); }
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; }

        /* Stats Cards */
        .stat-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 1.5rem; margin-bottom: 2rem; }
        .stat-card { background: var(--card-bg); padding: 1.5rem; border-radius: 1rem; border: 1px solid var(--border-color); display: flex; align-items: center; gap: 1.25rem; box-shadow: 0 1px 3px rgba(0,0,0,0.05); transition: transform 0.2s; }
        .stat-card:hover { transform: translateY(-3px); box-shadow: 0 4px 12px rgba(0,0,0,0.08); }
        .stat-icon { width: 50px; height: 50px; border-radius: 50%; display: flex; align-items: center; justify-content: center; font-size: 1.2rem; flex-shrink: 0; }
        .icon-blue { background: #e0f2fe; color: #0284c7; }
        .icon-orange { background: #fef3c7; color: #d97706; }
        .icon-green { background: #d1fae5; color: #059669; }
        .icon-red { background: #fee2e2; color: #dc2626; }
        .stat-info h3 { font-size: 0.8rem; color: var(--text-secondary); text-transform: uppercase; letter-spacing: 0.5px; margin-bottom: 0.25rem; }
        .stat-info .value { font-size: 1.6rem; font-weight: 700; color: var(--text-primary); }

        /* Grids */
        .grid-2 { display: grid; grid-template-columns: 1fr 1fr; gap: 1.5rem; margin-bottom: 2rem; }
        .data-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow: hidden; display: flex; flex-direction: column; }
        .data-header { padding: 1.25rem 1.5rem; border-bottom: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center; background: #f8fafc; }
        .data-header h3 { font-size: 1.05rem; font-weight: 600; }
        .data-header a { font-size: 0.85rem; color: var(--brand-blue); text-decoration: none; font-weight: 500; }
        .data-header a:hover { text-decoration: underline; }
        
        .chart-container { padding: 1.5rem; position: relative; height: 300px; display: flex; justify-content: center; align-items: center; width: 100%; }

        table { width: 100%; border-collapse: collapse; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); font-size: 0.9rem; }
        th { color: var(--text-secondary); font-weight: 600; text-transform: uppercase; font-size: 0.8rem; }
        tr:last-child td { border-bottom: none; }
        tr:hover td { background-color: #f8fafc; }
        
        .badge { padding: 0.35rem 0.75rem; border-radius: 2rem; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .status-pending { background: #fef3c7; color: #d97706; }
        .status-approved, .status-assigned, .status-available { background: #e0f2fe; color: #0284c7; }
        .status-rejected, .status-cancelled { background: #fee2e2; color: #dc2626; }
        .status-fulfilled, .status-resolved { background: #d1fae5; color: #059669; }

        .empty-state { padding: 3rem; text-align: center; color: var(--text-secondary); flex: 1; display: flex; flex-direction: column; justify-content: center; align-items: center; }
        .empty-state i { font-size: 2.5rem; color: #cbd5e1; margin-bottom: 1rem; }

        @media (max-width: 1024px) { .grid-2 { grid-template-columns: 1fr; } }
        @media (max-width: 768px) { .main-content { margin-left: 0; width: 100%; } }
    </style>
</head>
<body>
    <div class="dashboard-container">
        <?php include 'sidebar.php'; ?>
        
        <div class="main-content">
            <div class="header">
                <div class="page-title">
                    <h1>My Analytics Dashboard</h1>
                    <p>Welcome back, <?php echo htmlspecialchars($_SESSION['username']); ?>. Here is your operational overview.</p>
                </div>
            </div>

            <div class="stat-cards">
                <div class="stat-card">
                    <div class="stat-icon icon-blue"><i class="fas fa-laptop"></i></div>
                    <div class="stat-info">
                        <h3>Active Assets</h3>
                        <div class="value"><?php echo $my_assets_count; ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon icon-green"><i class="fas fa-clipboard-list"></i></div>
                    <div class="stat-info">
                        <h3>Total Requests</h3>
                        <div class="value"><?php echo $total_requests; ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon icon-orange"><i class="fas fa-hourglass-half"></i></div>
                    <div class="stat-info">
                        <h3>Pending Requests</h3>
                        <div class="value"><?php echo $pending_requests; ?></div>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon icon-red"><i class="fas fa-exclamation-triangle"></i></div>
                    <div class="stat-info">
                        <h3>Active Incidents</h3>
                        <div class="value"><?php echo $active_incidents; ?></div>
                    </div>
                </div>
            </div>

            <div class="grid-2">
                <div class="data-card">
                    <div class="data-header">
                        <h3><i class="fas fa-chart-pie" style="color:var(--brand-blue); margin-right:8px;"></i> Assets by Category</h3>
                    </div>
                    <?php if ($my_assets_count > 0): ?>
                        <div class="chart-container">
                            <canvas id="categoryChart"></canvas>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-box-open"></i>
                            <p>No asset data to visualize.</p>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="data-card">
                    <div class="data-header">
                        <h3><i class="fas fa-chart-bar" style="color:var(--brand-blue); margin-right:8px;"></i> Request Status Breakdown</h3>
                    </div>
                    <?php if ($total_requests > 0): ?>
                        <div class="chart-container">
                            <canvas id="requestChart"></canvas>
                        </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-clipboard"></i>
                            <p>No request data to visualize.</p>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="grid-2">
                <div class="data-card">
                    <div class="data-header">
                        <h3><i class="fas fa-desktop" style="color:var(--brand-blue); margin-right:8px;"></i> Recently Assigned</h3>
                        <a href="my_assets.php">View All &rarr;</a>
                    </div>
                    <?php if (count($my_assets) > 0): ?>
                    <div style="overflow-x: auto;">
                        <table>
                            <thead>
                                <tr>
                                    <th>Tag</th>
                                    <th>Asset Name</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($my_assets as $asset): ?>
                                <tr>
                                    <td style="font-weight: 600; color: var(--brand-blue);"><?php echo htmlspecialchars($asset['AssetTag']); ?></td>
                                    <td><?php echo htmlspecialchars($asset['AssetName']); ?></td>
                                    <td><span class="badge status-assigned"><?php echo htmlspecialchars($asset['Status']); ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-laptop-house"></i>
                            <p>You have no equipment currently assigned.</p>
                        </div>
                    <?php endif; ?>
                </div>

                <div class="data-card">
                    <div class="data-header">
                        <h3><i class="fas fa-paper-plane" style="color:var(--brand-blue); margin-right:8px;"></i> Recent Requests</h3>
                        <a href="my_requests.php">View All &rarr;</a>
                    </div>
                    <?php if (count($my_requests) > 0): ?>
                    <div style="overflow-x: auto;">
                        <table>
                            <thead>
                                <tr>
                                    <th>ID</th>
                                    <th>Type</th>
                                    <th>Date</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($my_requests as $req): ?>
                                <tr>
                                    <td style="font-weight: 500; color: var(--text-secondary);">#<?php echo $req['RequestID']; ?></td>
                                    <td><?php echo htmlspecialchars($req['RequestType']); ?></td>
                                    <td><?php echo date('M d', strtotime($req['RequestDate'])); ?></td>
                                    <td><span class="badge status-<?php echo strtolower($req['Status']); ?>"><?php echo htmlspecialchars($req['Status']); ?></span></td>
                                </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php else: ?>
                        <div class="empty-state">
                            <i class="fas fa-file-alt"></i>
                            <p>You haven't submitted any requests.</p>
                            <a href="requests.php" style="color: var(--brand-blue); font-weight: 500; margin-top: 10px; display: inline-block;">New Request</a>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <script>
        // Common Chart.js Settings
        Chart.defaults.font.family = "'Inter', sans-serif";
        Chart.defaults.color = '#64748b';
        
        // Brand Colors
        const colors = [
            '#0ea5e9', // brand blue
            '#8b5cf6', // purple
            '#10b981', // success green
            '#f59e0b', // warning orange
            '#ef4444', // danger red
            '#64748b'  // secondary gray
        ];

        // 1. Assets by Category Chart (Doughnut)
        <?php if ($my_assets_count > 0): ?>
        const catCtx = document.getElementById('categoryChart').getContext('2d');
        new Chart(catCtx, {
            type: 'doughnut',
            data: {
                labels: <?php echo json_encode($cat_labels); ?>,
                datasets: [{
                    data: <?php echo json_encode($cat_data); ?>,
                    backgroundColor: colors,
                    borderWidth: 0,
                    hoverOffset: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'right', labels: { boxWidth: 12, padding: 15 } }
                },
                cutout: '65%'
            }
        });
        <?php endif; ?>

        // 2. Requests by Status Chart (Bar)
        <?php if ($total_requests > 0): ?>
        const reqCtx = document.getElementById('requestChart').getContext('2d');
        
        // Map colors based on status for the bar chart
        const statusColors = <?php echo json_encode($req_labels); ?>.map(status => {
            switch(status.toLowerCase()) {
                case 'pending': return '#f59e0b';
                case 'approved': 
                case 'fulfilled': return '#10b981';
                case 'rejected': 
                case 'cancelled': return '#ef4444';
                default: return '#0ea5e9';
            }
        });

        new Chart(reqCtx, {
            type: 'bar',
            data: {
                labels: <?php echo json_encode($req_labels); ?>,
                datasets: [{
                    label: 'Number of Requests',
                    data: <?php echo json_encode($req_data); ?>,
                    backgroundColor: statusColors,
                    borderRadius: 4
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false }
                },
                scales: {
                    y: { 
                        beginAtZero: true, 
                        ticks: { stepSize: 1 },
                        grid: { color: '#e2e8f0', drawBorder: false }
                    },
                    x: {
                        grid: { display: false, drawBorder: false }
                    }
                }
            }
        });
        <?php endif; ?>
    </script>
</body>
</html>