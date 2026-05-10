<?php
// asset_categories.php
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
    $user_id_int = (int)$user_id;
    
    // For categories, we don't have an AssetID, so we pass NULL to avoid Foreign Key errors
    $asset_id_val = (!empty($asset_id) && $asset_id > 0) ? (int)$asset_id : null;
    
    $log_stmt = $conn->prepare("INSERT INTO AssetAuditLog (AssetID, Action, ChangedBy, IPAddress, UserAgent, Notes) VALUES (?, ?, ?, ?, ?, ?)");
    if ($log_stmt) {
        $log_stmt->bind_param("isisss", $asset_id_val, $action, $user_id_int, $ip, $user_agent, $notes);
        $log_stmt->execute();
        $log_stmt->close();
    }
}

// Handle AJAX requests for data
if (isset($_GET['ajax']) && $_GET['ajax'] == 'get_categories') {
    $result = $conn->query("
        SELECT c.*, 
               pc.CategoryName as ParentCategoryName,
               (SELECT COUNT(*) FROM Assets a WHERE a.CategoryID = c.CategoryID AND a.IsActive = 1) as AssetCount
        FROM AssetCategories c
        LEFT JOIN AssetCategories pc ON c.ParentCategoryID = pc.CategoryID
        ORDER BY c.CategoryID
    ");
    
    $categories = [];
    while ($row = $result->fetch_assoc()) {
        $categories[] = $row;
    }
    header('Content-Type: application/json');
    echo json_encode($categories);
    exit();
}

// Handle POST requests (Add, Edit, Delete, View Assets)
if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    $action = $_POST['action'] ?? '';
    
    // Add new category
    if ($action == 'add') {
        $category_name = trim($_POST['category_name']);
        $description = trim($_POST['description'] ?? '');
        $parent_id = !empty($_POST['parent_id']) ? intval($_POST['parent_id']) : null;
        
        // Check for duplicate category name
        $check = $conn->prepare("SELECT CategoryID FROM AssetCategories WHERE CategoryName = ?");
        $check->bind_param("s", $category_name);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Category name already exists!']);
            exit();
        }
        
        $stmt = $conn->prepare("INSERT INTO AssetCategories (CategoryName, CategoryDescription, ParentCategoryID) VALUES (?, ?, ?)");
        $stmt->bind_param("ssi", $category_name, $description, $parent_id);
        
        if ($stmt->execute()) {
            $new_id = $conn->insert_id;
            
            // Detailed Audit Log
            $parent_text = $parent_id ? "Parent ID: {$parent_id}" : "Top Level";
            $log_notes = "Created Category #{$new_id}: '{$category_name}'. {$parent_text}.";
            recordAuditLog($conn, null, 'CREATE', $user_id, $log_notes);

            echo json_encode(['success' => true, 'message' => 'Category added successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // Edit existing category
    if ($action == 'edit') {
        $category_id = intval($_POST['category_id']);
        $category_name = trim($_POST['category_name']);
        $description = trim($_POST['description'] ?? '');
        $parent_id = !empty($_POST['parent_id']) ? intval($_POST['parent_id']) : null;
        
        // Fetch old data for detailed comparison logging
        $old_stmt = $conn->prepare("SELECT * FROM AssetCategories WHERE CategoryID = ?");
        $old_stmt->bind_param("i", $category_id);
        $old_stmt->execute();
        $old_data = $old_stmt->get_result()->fetch_assoc();

        // Prevent circular parent reference
        if ($parent_id == $category_id) {
            echo json_encode(['success' => false, 'message' => 'Cannot set category as its own parent!']);
            exit();
        }
        
        // Check for duplicate name excluding current category
        $check = $conn->prepare("SELECT CategoryID FROM AssetCategories WHERE CategoryName = ? AND CategoryID != ?");
        $check->bind_param("si", $category_name, $category_id);
        $check->execute();
        if ($check->get_result()->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'Category name already exists!']);
            exit();
        }
        
        $stmt = $conn->prepare("UPDATE AssetCategories SET CategoryName = ?, CategoryDescription = ?, ParentCategoryID = ? WHERE CategoryID = ?");
        $stmt->bind_param("ssii", $category_name, $description, $parent_id, $category_id);
        
        if ($stmt->execute()) {
            // Build Detailed Audit Log comparing Old vs New
            $changes = [];
            if ($old_data['CategoryName'] !== $category_name) $changes[] = "Name: '{$old_data['CategoryName']}' -> '{$category_name}'";
            if ($old_data['CategoryDescription'] !== $description) $changes[] = "Description updated";
            if ($old_data['ParentCategoryID'] != $parent_id) $changes[] = "Parent ID: '{$old_data['ParentCategoryID']}' -> '{$parent_id}'";
            
            if (!empty($changes)) {
                $log_notes = "Updated Category #{$category_id}. Changes: " . implode(" | ", $changes);
                recordAuditLog($conn, null, 'UPDATE', $user_id, $log_notes);
            }

            echo json_encode(['success' => true, 'message' => 'Category updated successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // Delete category
    if ($action == 'delete') {
        $category_id = intval($_POST['category_id']);
        
        // Check if category has child categories
        $check_child = $conn->prepare("SELECT COUNT(*) as count FROM AssetCategories WHERE ParentCategoryID = ?");
        $check_child->bind_param("i", $category_id);
        $check_child->execute();
        $child_result = $check_child->get_result()->fetch_assoc();
        
        if ($child_result['count'] > 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete category with sub-categories. Delete child categories first.']);
            exit();
        }
        
        // Check if category is used by any active asset
        $check_assets = $conn->prepare("SELECT COUNT(*) as count FROM Assets WHERE CategoryID = ? AND IsActive = 1");
        $check_assets->bind_param("i", $category_id);
        $check_assets->execute();
        $asset_result = $check_assets->get_result()->fetch_assoc();
        
        if ($asset_result['count'] > 0) {
            echo json_encode(['success' => false, 'message' => 'Cannot delete category used by ' . $asset_result['count'] . ' active asset(s). Reassign or delete those assets first.']);
            exit();
        }
        
        // Fetch name for log
        $cat_query = $conn->query("SELECT CategoryName FROM AssetCategories WHERE CategoryID = $category_id");
        $cat_name = $cat_query->fetch_assoc()['CategoryName'] ?? 'Unknown';

        $stmt = $conn->prepare("DELETE FROM AssetCategories WHERE CategoryID = ?");
        $stmt->bind_param("i", $category_id);
        
        if ($stmt->execute()) {
            recordAuditLog($conn, null, 'DELETE', $user_id, "Deleted Category #{$category_id}: '{$cat_name}'.");
            echo json_encode(['success' => true, 'message' => 'Category deleted successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Database error: ' . $conn->error]);
        }
        exit();
    }
    
    // Get category tree for select dropdown
    if ($action == 'get_tree') {
        $categories = getAllCategoriesTree($conn);
        echo json_encode(['success' => true, 'data' => $categories]);
        exit();
    }

    // Get assets assigned to a specific category
    if ($action == 'get_category_assets') {
        $category_id = intval($_POST['category_id']);
        $category_name = $_POST['category_name'] ?? 'Unknown Category';

        $stmt = $conn->prepare("
            SELECT AssetID, AssetTag, AssetName, Status, `Condition` 
            FROM Assets 
            WHERE CategoryID = ? AND IsActive = 1
            ORDER BY AssetName ASC
        ");
        $stmt->bind_param("i", $category_id);
        $stmt->execute();
        $assets = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

        // Log the view action
        recordAuditLog($conn, null, 'VIEW', $user_id, "Viewed the list of assets categorized under '{$category_name}'.");

        echo json_encode(['success' => true, 'data' => $assets]);
        exit();
    }
}

// Helper function to build category tree
function getAllCategoriesTree($conn, $parent_id = null, $level = 0) {
    $query = "SELECT CategoryID, CategoryName FROM AssetCategories";
    if ($parent_id === null) {
        $query .= " WHERE ParentCategoryID IS NULL";
        $stmt = $conn->prepare($query);
    } else {
        $query .= " WHERE ParentCategoryID = ?";
        $stmt = $conn->prepare($query);
        $stmt->bind_param("i", $parent_id);
    }
    $stmt->execute();
    $result = $stmt->get_result();
    
    $categories = [];
    while ($row = $result->fetch_assoc()) {
        $row['level'] = $level;
        $row['display_name'] = str_repeat('— ', $level) . $row['CategoryName'];
        $categories[] = $row;
        // Get children recursively
        $children = getAllCategoriesTree($conn, $row['CategoryID'], $level + 1);
        $categories = array_merge($categories, $children);
    }
    return $categories;
}

// Get all categories for dropdowns
$all_categories = getAllCategoriesTree($conn);
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Asset Categories - AssetFlow</title>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <style>
        :root {
            --bg-color: #f8fafc;
            --card-bg: #ffffff;
            --text-primary: #1e293b;
            --text-secondary: #64748b;
            --border-color: #e2e8f0;
            --brand-blue: #0ea5e9;
            --brand-blue-hover: #0284c7;
            --brand-blue-light: #e0f2fe;
            --success: #10b981;
            --warning: #f59e0b;
            --danger: #ef4444;
            --modal-overlay: rgba(15, 23, 42, 0.5);
        }

        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; background: var(--bg-color); color: var(--text-primary); overflow-x: hidden; }
        
        .dashboard-container { width: 100%; min-height: 100vh; }
        .main-content { margin-left: 280px; width: calc(100% - 280px); padding: 2rem; min-height: 100vh; transition: all 0.3s ease; }

        .header { display: flex; justify-content: space-between; align-items: center; margin-bottom: 2rem; padding-bottom: 1rem; border-bottom: 1px solid var(--border-color); flex-wrap: wrap; gap: 1rem; }
        .page-title h1 { font-size: 1.8rem; font-weight: 700; color: var(--text-primary); display: flex; align-items: center; gap: 0.5rem;}
        .page-title p { color: var(--text-secondary); margin-top: 0.25rem; font-size: 0.95rem; }

        /* Search and Add Controls */
        .controls-card { background: var(--card-bg); border-radius: 1rem; padding: 1.5rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); margin-bottom: 2rem; display: flex; gap: 1rem; align-items: center; flex-wrap: wrap; }
        .search-box { flex: 1; min-width: 250px; position: relative; }
        .search-box i { position: absolute; left: 1rem; top: 50%; transform: translateY(-50%); color: var(--text-secondary); }
        .search-box input { width: 100%; padding: 0.75rem 1rem 0.75rem 2.5rem; border: 1px solid var(--border-color); border-radius: 0.5rem; font-family: 'Inter', sans-serif; font-size: 0.95rem; color: var(--text-primary); transition: all 0.2s; outline: none; }
        .search-box input:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); }

        .btn-add { background: var(--brand-blue); color: white; border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.5rem; transition: 0.2s; white-space: nowrap; font-size: 0.95rem; }
        .btn-add:hover { background: var(--brand-blue-hover); transform: translateY(-1px); box-shadow: 0 4px 6px -1px rgba(14, 165, 233, 0.2); }

        .table-card { background: var(--card-bg); border-radius: 1rem; border: 1px solid var(--border-color); box-shadow: 0 1px 3px rgba(0,0,0,0.05); overflow-x: auto; min-width: 0; }
        
        table { width: 100%; border-collapse: collapse; white-space: nowrap; }
        th, td { padding: 1rem 1.5rem; text-align: left; border-bottom: 1px solid var(--border-color); vertical-align: middle; }
        th { color: var(--text-secondary); font-weight: 600; font-size: 0.85rem; text-transform: uppercase; letter-spacing: 0.05em; background: #f8fafc; }
        td { font-size: 0.95rem; }
        
        tr.category-row:hover { background-color: #f8fafc; }
        
        .badge { padding: 0.35rem 0.75rem; border-radius: 2rem; font-size: 0.75rem; font-weight: 600; display: inline-block; }
        .badge-count { background: var(--brand-blue-light); color: var(--brand-blue); border: 1px solid #bae6fd; cursor: pointer; transition: 0.2s; }
        .badge-count:hover { background: var(--brand-blue); color: #fff; box-shadow: 0 2px 4px rgba(14, 165, 233, 0.3); transform: translateY(-1px);}
        .badge-zero { background: #f1f5f9; color: var(--text-secondary); border: 1px solid var(--border-color); }
        
        .status-pill { padding: 0.2rem 0.6rem; border-radius: 0.375rem; font-size: 0.7rem; font-weight: 600; text-transform: uppercase; }

        .action-icons { display: flex; gap: 0.5rem; }
        .btn-icon { background: none; border: none; color: var(--text-secondary); cursor: pointer; transition: 0.2s; font-size: 1rem; width: 32px; height: 32px; border-radius: 0.375rem; display: flex; align-items: center; justify-content: center; }
        .btn-icon:hover { background: #f1f5f9; color: var(--brand-blue); }
        .btn-icon.delete-btn:hover { background: #fee2e2; color: var(--danger); }
        
        .loading-container { display: flex; flex-direction: column; align-items: center; justify-content: center; padding: 4rem; color: var(--text-secondary); }
        .spinner { border: 3px solid var(--border-color); border-top: 3px solid var(--brand-blue); border-radius: 50%; width: 40px; height: 40px; animation: spin 0.8s linear infinite; }
        @keyframes spin { 0% { transform: rotate(0deg); } 100% { transform: rotate(360deg); } }

        /* --- FIXED MODAL LAYOUT --- */
        .modal { 
            display: none; position: fixed; z-index: 1000; left: 0; top: 0; 
            width: 100%; height: 100%; background-color: var(--modal-overlay); 
            backdrop-filter: blur(4px); 
            align-items: center; 
            justify-content: center; 
            padding: 1rem; 
        }
        
        .modal-content { 
            background: var(--card-bg); 
            border-radius: 1rem; 
            width: 100%; max-width: 500px; 
            max-height: 90vh; 
            display: flex; flex-direction: column; 
            position: relative; 
            border: 1px solid var(--border-color); 
            box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.25); 
            animation: modalPopIn 0.2s ease-out; 
            overflow: hidden; 
        }
        @keyframes modalPopIn { 0% { transform: scale(0.95); opacity: 0; } 100% { transform: scale(1); opacity: 1; } }
        
        .modal-header { 
            padding: 1.25rem 1.5rem; 
            border-bottom: 1px solid var(--border-color); 
            display: flex; justify-content: space-between; align-items: center; 
            background: var(--card-bg); 
            flex-shrink: 0; 
        }
        .modal-header h2 { font-size: 1.25rem; font-weight: 600; color: var(--text-primary); }
        .close-modal { background: #f1f5f9; border: none; color: var(--text-secondary); font-size: 1.2rem; width: 36px; height: 36px; border-radius: 50%; cursor: pointer; display: flex; align-items: center; justify-content: center; transition: 0.2s;}
        .close-modal:hover { background: #e2e8f0; color: var(--text-primary); }

        .modal-form-wrapper { display: flex; flex-direction: column; min-height: 0; flex: 1; }
        .modal-body { padding: 1.5rem; overflow-y: auto; flex: 1; }
        .modal-actions { padding: 1.25rem 1.5rem; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end; gap: 1rem; background: #f8fafc; flex-shrink: 0; }
        
        .form-group { display: flex; flex-direction: column; margin-bottom: 1.25rem; }
        .form-group:last-child { margin-bottom: 0; }
        .form-group label { font-size: 0.85rem; font-weight: 600; margin-bottom: 0.5rem; color: var(--text-secondary); }
        .form-group input, .form-group select, .form-group textarea { padding: 0.75rem 1rem; background: #fff; border: 1px solid var(--border-color); border-radius: 0.5rem; font-size: 0.95rem; color: var(--text-primary); font-family: 'Inter', sans-serif; transition: all 0.2s ease; outline: none; }
        .form-group input:focus, .form-group select:focus, .form-group textarea:focus { border-color: var(--brand-blue); box-shadow: 0 0 0 3px var(--brand-blue-light); background: #f8fafc;}
        .form-group textarea { resize: vertical; min-height: 80px; }
        .form-group p { font-size: 0.75rem; color: var(--text-secondary); margin-top: 0.5rem; }

        .btn-submit, .btn-cancel { border: none; padding: 0.75rem 1.5rem; border-radius: 0.5rem; font-weight: 600; cursor: pointer; transition: all 0.2s; font-size: 0.95rem; }
        .btn-submit { background: var(--brand-blue); color: white; }
        .btn-submit:hover:not(:disabled) { background: var(--brand-blue-hover); }
        .btn-cancel { background: #e2e8f0; color: var(--text-secondary); }
        .btn-cancel:hover { background: #cbd5e1; color: var(--text-primary); }
        
        .modal-loader-overlay { position: absolute; top: 0; left: 0; width: 100%; height: 100%; background: rgba(255, 255, 255, 0.8); z-index: 50; display: flex; align-items: center; justify-content: center; }

        @media (max-width: 768px) {
            .main-content { margin-left: 0; width: 100%; padding: 1.5rem; padding-top: 4rem; }
            .controls-card { flex-direction: column; align-items: stretch; }
            .search-box, .btn-add { width: 100%; }
            .btn-add { justify-content: center; }
        }
    </style>
</head>
<body>
<div class="dashboard-container">
    <?php include 'sidebar.php'; ?>
    
    <div class="main-content">
        <div class="header">
            <div class="page-title">
                <h1><i class="fas fa-tags" style="color: var(--brand-blue);"></i> Asset Categories</h1>
                <p>Manage categories and sub-categories for your inventory.</p>
            </div>
        </div>

        <div class="controls-card">
            <div class="search-box">
                <i class="fas fa-search"></i>
                <input type="text" id="live-search" placeholder="Search categories by name or description..." autocomplete="off">
            </div>
            <button class="btn-add" onclick="openAddModal()">
                <i class="fas fa-plus"></i> Add Category
            </button>
        </div>

        <div class="table-card">
            <div id="table-container">
                <div class="loading-container">
                    <div class="spinner"></div>
                    <p style="margin-top: 1rem;">Loading categories...</p>
                </div>
            </div>
        </div>
    </div>
</div>

<div id="categoryModal" class="modal">
    <div class="modal-content">
        <div class="modal-header">
            <h2 id="modalTitle">Add Category</h2>
            <button onclick="closeModal('categoryModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        <form id="categoryForm" class="modal-form-wrapper">
            <div class="modal-body">
                <input type="hidden" id="category_id" name="category_id">
                <input type="hidden" id="action_type" name="action">
                
                <div class="form-group">
                    <label>Category Name *</label>
                    <input type="text" id="category_name" name="category_name" required placeholder="e.g. Laptops">
                </div>
                
                <div class="form-group">
                    <label>Parent Category</label>
                    <select id="parent_id" name="parent_id">
                        <option value="">-- None (Top Level) --</option>
                        <?php foreach ($all_categories as $cat): ?>
                            <option value="<?php echo $cat['CategoryID']; ?>">
                                <?php echo htmlspecialchars($cat['display_name']); ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                    <p>Leave empty if this is a main, top-level category.</p>
                </div>
                
                <div class="form-group" style="margin-bottom:0;">
                    <label>Description</label>
                    <textarea id="description" name="description" placeholder="Brief explanation of this category..."></textarea>
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('categoryModal')" class="btn-cancel">Cancel</button>
                <button type="submit" class="btn-submit" id="submit-btn">Save Category</button>
            </div>
        </form>
    </div>
</div>

<div id="assetsModal" class="modal">
    <div class="modal-content" style="max-width: 800px;">
        <div id="assets-loader" class="modal-loader-overlay"><div class="spinner"></div></div>
        
        <div class="modal-header">
            <h2><i class="fas fa-boxes" style="color: var(--brand-blue); margin-right: 8px;"></i> Assets in <span id="assetsModalCategoryName" style="color:var(--text-secondary);"></span></h2>
            <button onclick="closeModal('assetsModal')" class="close-modal"><i class="fas fa-times"></i></button>
        </div>
        
        <div class="modal-form-wrapper">
            <div class="modal-body" style="padding: 0;">
                <div id="assetsContent" style="display: none; overflow-x: auto;">
                    </div>
            </div>
            <div class="modal-actions">
                <button type="button" onclick="closeModal('assetsModal')" class="btn-cancel">Close</button>
            </div>
        </div>
    </div>
</div>

<script>
    let categoriesData = [];
    
    // Vanilla JS Fetch Data
    function loadCategories() {
        fetch('asset_categories.php?ajax=get_categories')
            .then(response => response.json())
            .then(data => {
                categoriesData = data;
                renderTable(data);
                
                // Re-trigger live search filter in case a search query is already typed
                triggerLiveSearch();
            })
            .catch(error => {
                console.error('Error fetching categories:', error);
                document.getElementById('table-container').innerHTML = `<div class="loading-container"><i class="fas fa-exclamation-triangle" style="font-size: 2rem; color: var(--danger); margin-bottom: 1rem;"></i><p>Failed to load categories.</p></div>`;
            });
    }
    
    // Render Table
    function renderTable(categories) {
        const container = document.getElementById('table-container');
        
        if (!categories.length) {
            container.innerHTML = `
                <div style="text-align: center; padding: 4rem 2rem;">
                    <i class="fas fa-folder-open" style="font-size: 3rem; color: var(--border-color); margin-bottom: 1rem;"></i>
                    <h3 style="color: var(--text-primary); margin-bottom: 0.5rem;">No categories found</h3>
                    <p style="color: var(--text-secondary);">Click "Add Category" to create your first one.</p>
                </div>
            `;
            return;
        }
        
        let categoryMap = {};
        categories.forEach(cat => { categoryMap[cat.CategoryID] = cat; });
        
        function getCategoryLevel(cat, visited = new Set()) {
            if (visited.has(cat.CategoryID)) return 0;
            visited.add(cat.CategoryID);
            if (!cat.ParentCategoryID || !categoryMap[cat.ParentCategoryID]) return 0;
            return 1 + getCategoryLevel(categoryMap[cat.ParentCategoryID], visited);
        }
        
        let html = `<table>
            <thead>
                <tr>
                    <th style="width: 80px;">ID</th>
                    <th>Category Name</th>
                    <th>Description</th>
                    <th>Parent Category</th>
                    <th style="text-align: center;">Assets</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody id="categories-tbody">`;
            
        categories.forEach(cat => {
            let level = getCategoryLevel(cat);
            let indent = level > 0 ? '&mdash; '.repeat(level) + ' ' : '';
            let parentName = cat.ParentCategoryName || '<span style="color: var(--text-secondary);">-</span>';
            let assetCount = parseInt(cat.AssetCount) || 0;
            
            // New Interactive Badge
            let assetBadge = assetCount > 0 
                ? `<button onclick="viewCategoryAssets(${cat.CategoryID}, '${escapeHtml(cat.CategoryName)}')" class="badge badge-count" title="View Assigned Assets">${assetCount}</button>` 
                : `<span class="badge badge-zero">0</span>`;

            let folderIcon = level === 0 ? `<i class="fas fa-folder-open" style="color: var(--brand-blue); margin-right: 8px;"></i>` : `<i class="fas fa-folder" style="color: var(--text-secondary); margin-right: 8px;"></i>`;
            
            html += `
                <tr class="category-row">
                    <td style="color: var(--text-secondary); font-size: 0.85rem;">#${cat.CategoryID}</td>
                    <td style="font-weight: 500; color: var(--text-primary);" class="search-target-name">
                        ${indent}${folderIcon}${escapeHtml(cat.CategoryName)}
                    </td>
                    <td class="search-target-desc" style="color: var(--text-secondary); max-width: 250px; overflow: hidden; text-overflow: ellipsis;">${escapeHtml(cat.CategoryDescription || '-')}</td>
                    <td>${parentName}</td>
                    <td style="text-align: center;">${assetBadge}</td>
                    <td class="action-icons">
                        <button onclick="editCategory(${cat.CategoryID})" class="btn-icon" title="Edit"><i class="fas fa-edit"></i></button>
                        <button onclick="deleteCategory(${cat.CategoryID}, '${escapeHtml(cat.CategoryName)}')" class="btn-icon delete-btn" title="Delete"><i class="fas fa-trash"></i></button>
                    </td>
                </tr>
            `;
        });
        
        html += `</tbody></table>
                 <div id="no-results-msg" style="display: none; text-align: center; padding: 3rem; color: var(--text-secondary);">
                    No categories match your search.
                 </div>`;
        container.innerHTML = html;
    }

    // --- LIVE SEARCH FUNCTIONALITY ---
    document.getElementById('live-search').addEventListener('input', triggerLiveSearch);

    function triggerLiveSearch() {
        const searchInput = document.getElementById('live-search').value.toLowerCase();
        const rows = document.querySelectorAll('.category-row');
        const noResultsMsg = document.getElementById('no-results-msg');
        let visibleCount = 0;

        if (!rows) return;

        rows.forEach(row => {
            // Check both Name and Description columns for matches
            const nameCell = row.querySelector('.search-target-name');
            const descCell = row.querySelector('.search-target-desc');
            const rowText = (nameCell.textContent + ' ' + descCell.textContent).toLowerCase();
            
            if (rowText.includes(searchInput)) {
                row.style.display = ''; // Show row
                visibleCount++;
            } else {
                row.style.display = 'none'; // Hide row
            }
        });

        // Toggle "No results" message if entire table is hidden
        if (noResultsMsg) {
            noResultsMsg.style.display = (visibleCount === 0 && rows.length > 0) ? 'block' : 'none';
        }
    }
    
    function openAddModal() {
        document.getElementById('modalTitle').innerText = 'Add New Category';
        document.getElementById('category_id').value = '';
        document.getElementById('category_name').value = '';
        document.getElementById('description').value = '';
        document.getElementById('parent_id').value = '';
        document.getElementById('action_type').value = 'add';
        document.getElementById('categoryModal').style.display = 'flex';
    }
    
    function editCategory(id) {
        let category = categoriesData.find(c => c.CategoryID == id);
        if (!category) return;
        
        document.getElementById('modalTitle').innerText = 'Edit Category';
        document.getElementById('category_id').value = category.CategoryID;
        document.getElementById('category_name').value = category.CategoryName;
        document.getElementById('description').value = category.CategoryDescription || '';
        document.getElementById('parent_id').value = category.ParentCategoryID || '';
        document.getElementById('action_type').value = 'edit';
        document.getElementById('categoryModal').style.display = 'flex';
    }

    function viewCategoryAssets(id, categoryName) {
        document.getElementById('assetsModalCategoryName').innerText = categoryName;
        document.getElementById('assetsContent').style.display = 'none';
        document.getElementById('assets-loader').style.display = 'flex';
        document.getElementById('assetsModal').style.display = 'flex';

        const formData = new FormData();
        formData.append('action', 'get_category_assets');
        formData.append('category_id', id);
        formData.append('category_name', categoryName);

        fetch('asset_categories.php', { method: 'POST', body: formData })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                let assets = response.data;
                let html = `<table style="width: 100%; border-collapse: collapse; margin: 0;">
                                <thead>
                                    <tr>
                                        <th style="background:#f8fafc; border-top: none;">Asset Tag</th>
                                        <th style="background:#f8fafc; border-top: none;">Name</th>
                                        <th style="background:#f8fafc; border-top: none;">Status</th>
                                        <th style="background:#f8fafc; border-top: none;">Condition</th>
                                    </tr>
                                </thead>
                                <tbody>`;
                
                if (assets.length === 0) {
                    html += `<tr><td colspan="4" style="text-align: center; color: var(--text-secondary); padding: 2rem;">No active assets currently in this category.</td></tr>`;
                } else {
                    assets.forEach(a => {
                        let statusColor = a.Status === 'Available' ? '#10b981' : (a.Status === 'Assigned' ? '#0ea5e9' : '#f59e0b');
                        html += `
                            <tr>
                                <td><div style="font-family: monospace; font-weight: 700; color: var(--brand-blue);">${escapeHtml(a.AssetTag)}</div></td>
                                <td><div style="font-weight: 500;">${escapeHtml(a.AssetName)}</div></td>
                                <td><span class="status-pill" style="border: 1px solid ${statusColor}; color: ${statusColor}; background: ${statusColor}15;">${escapeHtml(a.Status)}</span></td>
                                <td><div style="font-size: 0.85rem; color: var(--text-secondary);">${escapeHtml(a.Condition)}</div></td>
                            </tr>
                        `;
                    });
                }
                html += `</tbody></table>`;
                
                document.getElementById('assetsContent').innerHTML = html;
                document.getElementById('assets-loader').style.display = 'none';
                document.getElementById('assetsContent').style.display = 'block';
            } else {
                closeModal('assetsModal');
                Swal.fire('Error', 'Failed to load assets.', 'error');
            }
        });
    }
    
    function deleteCategory(id, name) {
        Swal.fire({
            title: 'Delete Category?',
            html: `Are you sure you want to delete <strong>"${name}"</strong>?<br><span style="font-size: 0.9rem; color: var(--text-secondary);">This action cannot be undone.</span>`,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonColor: '#ef4444',
            cancelButtonColor: '#64748b',
            confirmButtonText: 'Delete'
        }).then((result) => {
            if (result.isConfirmed) {
                const formData = new FormData();
                formData.append('action', 'delete');
                formData.append('category_id', id);

                fetch('asset_categories.php', { method: 'POST', body: formData })
                .then(res => res.json())
                .then(response => {
                    if (response.success) {
                        Swal.fire('Deleted!', response.message, 'success');
                        loadCategories();
                    } else {
                        Swal.fire('Error!', response.message, 'error');
                    }
                });
            }
        });
    }
    
    function closeModal(modalId) {
        document.getElementById(modalId).style.display = 'none';
    }
    
    document.getElementById('categoryForm').addEventListener('submit', function(e) {
        e.preventDefault();
        
        const btn = document.getElementById('submit-btn');
        const origText = btn.innerText;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i> Saving...';
        btn.disabled = true;
        
        fetch('asset_categories.php', { method: 'POST', body: new FormData(this) })
        .then(res => res.json())
        .then(response => {
            if (response.success) {
                Swal.fire({title: 'Success!', text: response.message, icon: 'success', timer: 1500, showConfirmButton: false});
                closeModal('categoryModal');
                loadCategories();
                
                // Keep the reload to ensure the parent dropdowns update with new hierarchy
                setTimeout(() => location.reload(), 1500); 
            } else {
                Swal.fire('Error!', response.message, 'error');
            }
        })
        .finally(() => { btn.innerText = origText; btn.disabled = false; });
    });
    
    function escapeHtml(str) {
        if (!str) return '';
        const div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
    
    window.onclick = function(event) { if (event.target.classList.contains('modal')) event.target.style.display = 'none'; }
    window.addEventListener('keydown', function(event) { if (event.key === 'Escape') { closeModal('categoryModal'); closeModal('assetsModal'); } });
    
    document.addEventListener('DOMContentLoaded', loadCategories);
</script>
</body>
</html>