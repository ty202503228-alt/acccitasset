<?php
// audit_log.php
session_start();
require_once 'db.php';

// strict Admin-only check
if (!isset($_SESSION['user_id']) || $_SESSION['role'] !== 'Admin') {
    header("Location: index.php");
    exit();
}

// --- AJAX HANDLER ---
$action = $_GET['action'] ?? '';

if ($action === 'get_logs') {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json');

    // Get date filters from request, default to last 7 days up to today if missing
    $startDate = $_GET['start_date'] ?? date('Y-m-d', strtotime('-7 days'));
    $endDate = $_GET['end_date'] ?? date('Y-m-d');
    
    // Append times to capture the full day
    $startDateFull = $startDate . ' 00:00:00';
    $endDateFull = $endDate . ' 23:59:59';

    // Fetch logs with User and Asset details within the date range
    $sql = "SELECT l.*, u.Username, a.AssetTag, a.AssetName 
            FROM AssetAuditLog l
            LEFT JOIN Users u ON l.ChangedBy = u.UserID
            LEFT JOIN Assets a ON l.AssetID = a.AssetID
            WHERE l.ActionDate BETWEEN ? AND ?
            ORDER BY l.ActionDate DESC";
            
    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ss", $startDateFull, $endDateFull);
    $stmt->execute();
    $result = $stmt->get_result();
    
    $data = [];
    while ($row = $result->fetch_assoc()) {
        $data[] = $row;
    }
    echo json_encode(['success' => true, 'data' => $data]);
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>System Audit Log - AssetFlow</title>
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
        .dashboard-container { width: 100%; min-height: 100vh; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 1.5rem 2rem; min-height: 100vh; transition: all 0.3s ease; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 1.5rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); }
        .page-title h1 { font-size: 1.6rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.9rem; }

        .controls-card { background: var(--card-bg); border-radius: 0.75rem; padding: 1rem 1.25rem; border: 1px solid var(--border-color); box-shadow: 0 1px 2px rgba(0,0,0,0.05); margin-bottom: 1.5rem; display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; }
        
        .search-box { flex: 1; position: relative; min-width: 200px;}
        .search-box i { position: absolute; left: 0.75rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); font-size: 0.9rem; }
        .search-box input { width: 100%; padding: 0.6rem 1rem 0.6rem 2.25rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.9rem; outline: none; font-family: 'Inter', sans-serif;}
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .date-filter-box { display: flex; align-items: center; gap: 0.5rem; background: #ffffff; border: 1px solid var(--border-color); border-radius: 0.5rem; padding: 0.5rem 0.75rem; }
        .date-filter-box span { font-size: 0.8rem; color: var(--text-secondary); font-weight: 600; text-transform: uppercase; letter-spacing: 0.5px;}
        .date-filter-box input { border: none; background: transparent; outline: none; font-family: 'Inter', sans-serif; font-size: 0.85rem; color: var(--text-primary); cursor: pointer;}

        .btn-export { background: #10b981; color: white; border: none; padding: 0.6rem 1rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; font-size: 0.9rem; margin-left: auto;}
        .btn-export:hover { background: #059669; }

        .table-card { background: var(--card-bg); border-radius: 0.75rem; border: 1px solid var(--border-color); box-shadow: 0 1px 2px rgba(0,0,0,0.05); overflow-x: auto; }
        
        /* Compact Table Styling */
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 0.75rem 1rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.75rem; text-transform: uppercase; background: #f8fafc; letter-spacing: 0.5px; position: sticky; top: 0;}
        tr:hover { background-color: #f8fafc; }
        
        .action-badge { padding: 0.25rem 0.6rem; border-radius: 0.375rem; font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.5px;}
        .bg-create { background: #dcfce7; color: #16a34a; border: 1px solid #bbf7d0;}
        .bg-update { background: #e0f2fe; color: #0284c7; border: 1px solid #bae6fd;}
        .bg-delete { background: #fee2e2; color: #dc2626; border: 1px solid #fecaca;}
        .bg-assign { background: #fef3c7; color: #d97706; border: 1px solid #fde68a;}
        .bg-return { background: #dcfce7; color: #16a34a; border: 1px solid #bbf7d0;}
        .bg-maintenance { background: #f3e8ff; color: #7e22ce; border: 1px solid #e9d5ff;}
        .bg-transfer { background: #ffedd5; color: #b45309; border: 1px solid #fed7aa;}
        .bg-view { background: #f1f5f9; color: #64748b; border: 1px solid #e2e8f0;}
        .bg-default { background: #f1f5f9; color: #64748b; border: 1px solid #e2e8f0;}

        .notes-col { white-space: normal; min-width: 250px; max-width: 400px; font-size: 0.85rem; color: var(--text-secondary); line-height: 1.4;}

        .loading-container { display: flex; flex-direction: column; align-items: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 30px; height: 30px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        .pagination { display: flex; justify-content: center; gap: 0.5rem; margin-top: 1.5rem; }
        .pagination button { padding: 0.4rem 0.8rem; background: var(--card-bg); border: 1px solid var(--border-color); border-radius: 0.375rem; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-weight: 500; font-size: 0.85rem;}
        .pagination button.active { background: var(--brand-blue-light); color: var(--brand-blue); border-color: var(--brand-blue-light); }

        @media (max-width: 768px) { 
            .main-content { margin-left: 0; width: 100%; padding: 1rem; padding-top: 4rem; } 
            .date-filter-box { flex-wrap: wrap; }
            .btn-export { width: 100%; justify-content: center;}
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-history" style="color: var(--brand-blue);"></i> System Audit Log</h1>
                <p>Track all changes and actions performed across the asset system.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search logs..." autocomplete="off">
            </div>
            
            <div class="date-filter-box">
                <span>From</span>
                <input type="date" id="start_date">
                <span>To</span>
                <input type="date" id="end_date">
            </div>

            <button class="btn-export" onclick="exportLogs()"><i class="fas fa-file-csv"></i> Export</button>
        </div>

        <div class="table-card">
            <div id="table-container">
                <div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Loading logs...</p></div>
            </div>
        </div>
        <div id="pagination-container" class="pagination"></div>
    </div>
</div>

<script>
    let allLogs = [];
    let filteredLogs = [];
    let currentPage = 1;
    const itemsPerPage = 20; // Increased due to compact layout

    // Initialize default dates (Today and 7 days ago)
    document.addEventListener('DOMContentLoaded', () => {
        const today = new Date();
        const lastWeek = new Date();
        lastWeek.setDate(today.getDate() - 7);

        // Format dates as YYYY-MM-DD
        document.getElementById('end_date').value = today.toISOString().split('T')[0];
        document.getElementById('start_date').value = lastWeek.toISOString().split('T')[0];

        loadLogs();
    });

    function loadLogs() {
        const startDate = document.getElementById('start_date').value;
        const endDate = document.getElementById('end_date').value;
        
        const container = document.getElementById('table-container');
        container.innerHTML = '<div class="loading-container"><div class="spinner"></div><p style="margin-top: 1rem;">Loading logs...</p></div>';

        fetch(`audit_log.php?action=get_logs&start_date=${startDate}&end_date=${endDate}`)
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    allLogs = data.data;
                    applyFilters();
                }
            });
    }

    // Reload logs when date changes
    document.getElementById('start_date').addEventListener('change', loadLogs);
    document.getElementById('end_date').addEventListener('change', loadLogs);

    function applyFilters() {
        const term = document.getElementById('live-search').value.toLowerCase();
        filteredLogs = allLogs.filter(l => {
            return (
                (l.Username || '').toLowerCase().includes(term) ||
                (l.AssetTag || '').toLowerCase().includes(term) ||
                (l.AssetName || '').toLowerCase().includes(term) ||
                (l.Action || '').toLowerCase().includes(term) ||
                (l.IPAddress || '').toLowerCase().includes(term) ||
                (l.Notes || '').toLowerCase().includes(term)
            );
        });
        renderPage(1);
    }

    document.getElementById('live-search').addEventListener('input', applyFilters);

    function renderPage(page) {
        currentPage = page;
        const start = (page - 1) * itemsPerPage;
        const paginatedItems = filteredLogs.slice(start, start + itemsPerPage);
        renderTable(paginatedItems);
        renderPagination(Math.ceil(filteredLogs.length / itemsPerPage), page);
    }

    function renderTable(logs) {
        const container = document.getElementById('table-container');
        if (logs.length === 0) {
            container.innerHTML = `<div style="text-align: center; padding: 4rem 2rem;"><h3 style="color: var(--text-secondary); font-weight: 500;">No logs found for this period.</h3></div>`;
            return;
        }

        let html = `<table><thead><tr><th>Timestamp</th><th>User</th><th>Action</th><th>Target Asset</th><th>IP Address</th><th>Notes</th></tr></thead><tbody>`;
        
        logs.forEach(l => {
            // Determine badge color class based on the specific action word
            let actionLower = (l.Action || '').toLowerCase();
            let actionClass = 'bg-default';
            if (['create', 'update', 'delete', 'assign', 'return', 'maintenance', 'transfer', 'view'].includes(actionLower)) {
                actionClass = 'bg-' + actionLower;
            }

            const assetInfo = l.AssetTag ? `<div style="font-family:monospace; font-weight:700; color:var(--brand-blue);">${escapeHtml(l.AssetTag)}</div><div style="font-size:0.75rem; color:var(--text-secondary); margin-top:2px;">${escapeHtml(l.AssetName)}</div>` : `<span style="color:var(--text-secondary); font-style:italic;">System / Non-Asset</span>`;
            
            // Format Timestamp cleanly
            const dateObj = new Date(l.ActionDate);
            const dateStr = dateObj.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
            const timeStr = dateObj.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', second: '2-digit' });

            html += `
                <tr>
                    <td>
                        <div style="font-size: 0.85rem; font-weight: 600; color: var(--text-primary);">${dateStr}</div>
                        <div style="font-size: 0.75rem; color: var(--text-secondary); margin-top:2px;">${timeStr}</div>
                    </td>
                    <td><div style="font-weight:600; font-size: 0.9rem;">${escapeHtml(l.Username || 'Unknown')}</div></td>
                    <td><span class="action-badge ${actionClass}">${escapeHtml(l.Action)}</span></td>
                    <td>${assetInfo}</td>
                    <td><div style="font-size: 0.8rem; font-family: monospace; color: var(--text-secondary);">${escapeHtml(l.IPAddress || '-')}</div></td>
                    <td class="notes-col">${escapeHtml(l.Notes || '-')}</td>
                </tr>`;
        });
        html += `</tbody></table>`;
        container.innerHTML = html;
    }

    function renderPagination(totalPages, current) {
        const container = document.getElementById('pagination-container');
        if (totalPages <= 1) { container.innerHTML = ''; return; }
        let html = '';
        if (current > 1) html += `<button onclick="renderPage(${current - 1})"><i class="fas fa-chevron-left"></i></button>`;
        for (let i = 1; i <= totalPages; i++) {
            if (i === current) html += `<button class="active" disabled>${i}</button>`;
            else if (Math.abs(i - current) <= 2 || i === 1 || i === totalPages) html += `<button onclick="renderPage(${i})">${i}</button>`;
        }
        if (current < totalPages) html += `<button onclick="renderPage(${current + 1})"><i class="fas fa-chevron-right"></i></button>`;
        container.innerHTML = html;
    }

    function exportLogs() {
        if (!filteredLogs.length) return Swal.fire('Info', 'No logs to export', 'info');
        let csv = "Timestamp,User,Action,Asset Tag,Asset Name,IP Address,Notes\n";
        filteredLogs.forEach(l => {
            // Escape quotes inside notes for proper CSV formatting
            let safeNotes = (l.Notes || '').replace(/"/g, '""');
            csv += `"${l.ActionDate}","${l.Username}","${l.Action}","${l.AssetTag}","${l.AssetName}","${l.IPAddress}","${safeNotes}"\n`;
        });
        const blob = new Blob([csv], { type: 'text/csv' });
        const link = document.createElement('a');
        link.href = URL.createObjectURL(blob);
        link.download = `Audit_Log_${document.getElementById('start_date').value}_to_${document.getElementById('end_date').value}.csv`;
        link.click();
    }

    function escapeHtml(str) { if (!str) return ''; const div = document.createElement('div'); div.textContent = str; return div.innerHTML; }
</script>
</body>
</html>