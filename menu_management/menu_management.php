<?php  
include '../db_connect.php';
$uploadsDir = '../uploads/';
$uploadsWeb = '../uploads/';

// Ensure ingredients tables exist
$create_ing = "CREATE TABLE IF NOT EXISTS Ingredients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(191) NOT NULL UNIQUE,
    unit VARCHAR(50) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);";
$conn->query($create_ing);

$create_map = "CREATE TABLE IF NOT EXISTS MenuItemIngredients (
    id INT AUTO_INCREMENT PRIMARY KEY,
    item_id INT NOT NULL,
    ingredient_id INT NULL,
    ingredient_name VARCHAR(191) NULL,
    size VARCHAR(50) NULL,
    quantity_per_serving DECIMAL(12,4) NULL,
    unit VARCHAR(50) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);";
$conn->query($create_map);

// === PERMANENT FILTER PRESERVER (HINDI NA GAGALAW ANG FILTER!) ===
$currentType = $_GET['type'] ?? '';
// === END ===

// =============================
// DUPLICATE WARNING MODAL MESSAGE
// =============================
$duplicate_warning = '';

// =============================
// ADD CATEGORY
// =============================
$selectedCategory = null;
if (isset($_POST['add_category'])) {
    $name = trim($_POST['name']);
    $type = $_POST['type'];

    // Check for duplicate
    $check = $conn->prepare("SELECT * FROM Category WHERE Name=? AND Type=?");
    $check->bind_param("ss", $name, $type);
    $check->execute();
    $result = $check->get_result();
    if($result->num_rows > 0){
        $duplicate_warning = "Category '$name' of type '$type' already exists!";
    } else {
        $image = '';
        if (!empty($_FILES['image']['name'])) {
            $filename = basename($_FILES['image']['name']);
            $targetFile = $uploadsDir . $filename;
            if (move_uploaded_file($_FILES['image']['tmp_name'], $targetFile)) {
                $image = $filename;
            }
        }

        $stmt = $conn->prepare("INSERT INTO Category (Name, Image, Type) VALUES (?, ?, ?)");
        $stmt->bind_param("sss", $name, $image, $type);
        $stmt->execute();

        // STAY SA CURRENT FILTER
        $redirect = "menu_management.php";
        if ($currentType !== '') {
            $redirect .= "?type=" . urlencode($currentType);
        }
        header("Location: $redirect");
        exit();
    }
}

// =============================
// EDIT CATEGORY
// =============================
if (isset($_POST['edit_category'])) {
    $id = $_POST['id'];
    $name = trim($_POST['name']);
    $type = $_POST['type'];
    $image = $_POST['old_image'];

    // Check for duplicate in edit
    $check = $conn->prepare("SELECT * FROM Category WHERE Name=? AND Type=? AND CategoryID<>?");
    $check->bind_param("ssi", $name, $type, $id);
    $check->execute();
    $result = $check->get_result();
    if($result->num_rows > 0){
        $duplicate_warning = "Another category '$name' of type '$type' already exists!";
    } else {
        if (!empty($_FILES['image']['name'])) {
            $filename = basename($_FILES['image']['name']);
            $targetFile = $uploadsDir . $filename;
            if (move_uploaded_file($_FILES['image']['tmp_name'], $targetFile)) {
                $image = $filename;
            }
        }

        $stmt = $conn->prepare("UPDATE Category SET Name=?, Type=?, Image=? WHERE CategoryID=?");
        $stmt->bind_param("sssi", $name, $type, $image, $id);
        $stmt->execute();

        // STAY SA CURRENT FILTER
        $redirect = "menu_management.php";
        if ($currentType !== '') {
            $redirect .= "?type=" . urlencode($currentType);
        }
        header("Location: $redirect");
        exit();
    }
}

// =============================
// DELETE CATEGORY - FIXED FOREVER
// =============================
if (isset($_GET['delete_category'])) {
    $id = (int)$_GET['delete_category'];
    
    $stmt = $conn->prepare("DELETE FROM Category WHERE CategoryID = ?");
    $stmt->bind_param("i", $id);
    $stmt->execute();
    $stmt->close();

    // STAY SA CURRENT FILTER
    $redirect = "menu_management.php";
    if ($currentType !== '') {
        $redirect .= "?type=" . urlencode($currentType);
    }
    header("Location: $redirect");
    exit();
}
// =============================
// ADD MENU ITEM
// =============================
if (isset($_POST['add_item'])) {
    $category_id = $_POST['category_id'];
    $category_type = $_POST['category_type'] ?? '';
    $name = trim($_POST['name']);

    $check = $conn->prepare("SELECT * FROM MenuItem WHERE Name=? AND CategoryID=?");
    $check->bind_param("si", $name, $category_id);
    $check->execute();
    $result = $check->get_result();
    if($result->num_rows > 0){
        $duplicate_warning = "Menu item '$name' already exists in this category!";
    } else {
        $image = '';
        $size_type = $_POST['size_type'] ?? 'single'; // 'sizes', 'regular_only', 'single', 'none'

        if (!empty($_FILES['image']['name'])) {
            $filename = basename($_FILES['image']['name']);
            $targetFile = $uploadsDir . $filename;
            if (move_uploaded_file($_FILES['image']['tmp_name'], $targetFile)) {
                $image = $filename;
            }
        }

        if ($size_type === 'sizes') {
            $medium_price = is_numeric($_POST['medium_price']) ? floatval($_POST['medium_price']) : null;
            $large_price = is_numeric($_POST['large_price']) ? floatval($_POST['large_price']) : null;
            $stmt = $conn->prepare("INSERT INTO MenuItem (CategoryID, Name, Image, RegularPrice, LargePrice, Price) VALUES (?, ?, ?, ?, ?, NULL)");
            $stmt->bind_param("issdd", $category_id, $name, $image, $medium_price, $large_price);
        } elseif ($size_type === 'regular_only') {
            $medium_price = is_numeric($_POST['medium_price']) ? floatval($_POST['medium_price']) : null;
            $stmt = $conn->prepare("INSERT INTO MenuItem (CategoryID, Name, Image, RegularPrice, LargePrice, Price) VALUES (?, ?, ?, ?, NULL, NULL)");
            $stmt->bind_param("issd", $category_id, $name, $image, $medium_price);
        } elseif ($size_type === 'single') {
            $price = is_numeric($_POST['price']) ? floatval($_POST['price']) : null;
            $stmt = $conn->prepare("INSERT INTO MenuItem (CategoryID, Name, Image, RegularPrice, LargePrice, Price) VALUES (?, ?, ?, NULL, NULL, ?)");
            $stmt->bind_param("issd", $category_id, $name, $image, $price);
        } else {
            $stmt = $conn->prepare("INSERT INTO MenuItem (CategoryID, Name, Image, RegularPrice, LargePrice, Price) VALUES (?, ?, ?, NULL, NULL, NULL)");
            $stmt->bind_param("iss", $category_id, $name, $image);
        }
        $stmt->execute();
        $newItemId = $stmt->insert_id;
        $stmt->close();

        // Save ingredients if provided (arrays from the form)
        if (!empty($_POST['ingredients']['name']) && is_array($_POST['ingredients']['name'])) {
            $names = $_POST['ingredients']['name'];
            $qtys = $_POST['ingredients']['qty'];
            $units = $_POST['ingredients']['unit'];
            $sizes = $_POST['ingredients']['size'];
            for ($i = 0; $i < count($names); $i++) {
                $iname = trim($names[$i]);
                if ($iname === '') continue;
                $iqty = is_numeric($qtys[$i]) ? floatval($qtys[$i]) : null;
                $iunit = trim($units[$i]) ?: null;
                $isize = trim($sizes[$i]) ?: null;

                // Ensure ingredient exists in Ingredients table; if not, insert and get id
                $ingId = null;
                $checkIng = $conn->prepare('SELECT id FROM Ingredients WHERE name = ? LIMIT 1');
                if ($checkIng) {
                    $checkIng->bind_param('s', $iname);
                    $checkIng->execute();
                    $resIng = $checkIng->get_result();
                    if ($rowIng = $resIng->fetch_assoc()) $ingId = $rowIng['id'];
                    $checkIng->close();
                }
                if ($ingId === null) {
                    $insIng = $conn->prepare('INSERT INTO Ingredients (name, unit) VALUES (?, ?)');
                    if ($insIng) { $insIng->bind_param('ss', $iname, $iunit); $insIng->execute(); $ingId = $insIng->insert_id; $insIng->close(); }
                }

                $insMap = $conn->prepare('INSERT INTO MenuItemIngredients (item_id, ingredient_id, ingredient_name, size, quantity_per_serving, unit) VALUES (?, ?, ?, ?, ?, ?)');
                if ($insMap) {
                    $insMap->bind_param('iissds', $newItemId, $ingId, $iname, $isize, $iqty, $iunit);
                    $insMap->execute();
                    $insMap->close();
                }
            }
        }

        $timestamp = time();
        $typeParam = $currentType !== '' ? "&type=" . urlencode($currentType) : "";
        header("Location: menu_management.php?category_id=$category_id$typeParam&t=$timestamp");
        exit();

    }
}

// =============================
// EDIT MENU ITEM
// =============================
if (isset($_POST['edit_item'])) {
    $item_id = $_POST['item_id'];
    $category_id = $_POST['category_id'];
    $category_type = $_POST['category_type'] ?? '';
    $name = trim($_POST['name']);
    $image = $_POST['old_image'] ?? '';
    $size_type = $_POST['size_type'] ?? 'single';

    // Check duplicate on edit
    $check = $conn->prepare("SELECT * FROM MenuItem WHERE Name=? AND CategoryID=? AND ItemID<>?");
    $check->bind_param("sii", $name, $category_id, $item_id);
    $check->execute();
    $result = $check->get_result();
    if($result->num_rows > 0){
        $duplicate_warning = "Another menu item '$name' already exists in this category!";
    } else {

        if (!empty($_FILES['image']['name'])) {
            $filename = basename($_FILES['image']['name']);
            $targetFile = $uploadsDir . $filename;
            if (move_uploaded_file($_FILES['image']['tmp_name'], $targetFile)) {
                if (!empty($image) && file_exists($uploadsDir . $image)) {
                    @unlink($uploadsDir . $image);
                }
                $image = $filename;
            }
        }

        if ($size_type === 'sizes') {
            $medium_price = is_numeric($_POST['medium_price']) ? floatval($_POST['medium_price']) : null;
            $large_price = is_numeric($_POST['large_price']) ? floatval($_POST['large_price']) : null;
            $stmt = $conn->prepare("UPDATE MenuItem SET Name=?, Image=?, RegularPrice=?, LargePrice=?, Price=NULL WHERE ItemID=?");
            $stmt->bind_param("ssddi", $name, $image, $medium_price, $large_price, $item_id);
        } elseif ($size_type === 'regular_only') {
            $medium_price = is_numeric($_POST['medium_price']) ? floatval($_POST['medium_price']) : null;
            $stmt = $conn->prepare("UPDATE MenuItem SET Name=?, Image=?, RegularPrice=?, LargePrice=NULL, Price=NULL WHERE ItemID=?");
            $stmt->bind_param("ssdi", $name, $image, $medium_price, $item_id);
        } elseif ($size_type === 'single') {
            $price = is_numeric($_POST['price']) ? floatval($_POST['price']) : null;
            $stmt = $conn->prepare("UPDATE MenuItem SET Name=?, Image=?, Price=?, RegularPrice=NULL, LargePrice=NULL WHERE ItemID=?");
            $stmt->bind_param("ssdi", $name, $image, $price, $item_id);
        } else {
            $stmt = $conn->prepare("UPDATE MenuItem SET Name=?, Image=?, Price=NULL, RegularPrice=NULL, LargePrice=NULL WHERE ItemID=?");
            $stmt->bind_param("ssi", $name, $image, $item_id);
        }
        $stmt->execute();
        $stmt->close();

        // Update ingredients mapping: delete existing and re-insert from POST
        $del = $conn->prepare('DELETE FROM MenuItemIngredients WHERE item_id = ?');
        if ($del) { $del->bind_param('i', $item_id); $del->execute(); $del->close(); }

        if (!empty($_POST['ingredients']['name']) && is_array($_POST['ingredients']['name'])) {
            $names = $_POST['ingredients']['name'];
            $qtys = $_POST['ingredients']['qty'];
            $units = $_POST['ingredients']['unit'];
            $sizes = $_POST['ingredients']['size'];
            for ($i = 0; $i < count($names); $i++) {
                $iname = trim($names[$i]);
                if ($iname === '') continue;
                $iqty = is_numeric($qtys[$i]) ? floatval($qtys[$i]) : null;
                $iunit = trim($units[$i]) ?: null;
                $isize = trim($sizes[$i]) ?: null;

                // Ensure ingredient exists in Ingredients table; if not, insert and get id
                $ingId = null;
                $checkIng = $conn->prepare('SELECT id FROM Ingredients WHERE name = ? LIMIT 1');
                if ($checkIng) {
                    $checkIng->bind_param('s', $iname);
                    $checkIng->execute();
                    $resIng = $checkIng->get_result();
                    if ($rowIng = $resIng->fetch_assoc()) $ingId = $rowIng['id'];
                    $checkIng->close();
                }
                if ($ingId === null) {
                    $insIng = $conn->prepare('INSERT INTO Ingredients (name, unit) VALUES (?, ?)');
                    if ($insIng) { $insIng->bind_param('ss', $iname, $iunit); $insIng->execute(); $ingId = $insIng->insert_id; $insIng->close(); }
                }

                $insMap = $conn->prepare('INSERT INTO MenuItemIngredients (item_id, ingredient_id, ingredient_name, size, quantity_per_serving, unit) VALUES (?, ?, ?, ?, ?, ?)');
                if ($insMap) {
                    $insMap->bind_param('iissds', $item_id, $ingId, $iname, $isize, $iqty, $iunit);
                    $insMap->execute();
                    $insMap->close();
                }
            }
        }

        // GAMITIN ANG GLOBAL $currentType + MAGDAGDAG NG ?t=TIMESTAMP PARA WALANG CACHE!
        $timestamp = time();
        $typeParam = $currentType !== '' ? "&type=" . urlencode($currentType) : "";
        header("Location: menu_management.php?category_id=" . intval($category_id) . $typeParam . "&t=$timestamp");
        exit();

    }
}

// =============================
// DELETE MENU ITEM
// =============================
if (isset($_GET['delete_item'])) {
    $id = $_GET['delete_item'];
    $category_id = $_GET['category_id'];
    $conn->query("DELETE FROM MenuItem WHERE ItemID=$id");
    $timestamp = time();
    $typeParam = $currentType !== '' ? "&type=" . urlencode($currentType) : "";
    header("Location: menu_management.php?category_id=$category_id$typeParam&t=$timestamp");
    exit();

}
// =============================
// FETCH DATA (with toggle filter) + selected category + items
// - load categories into `$categoriesArray` so we can auto-select the first
// - if no `category_id` in GET, auto-select the first category
// =============================
$typeFilter = isset($_GET['type']) ? $_GET['type'] : '';

if ($typeFilter === 'Food' || $typeFilter === 'Drinks') {
    $stmt = $conn->prepare("SELECT * FROM Category WHERE Type = ? ORDER BY CategoryID ASC");
    $stmt->bind_param("s", $typeFilter);
    $stmt->execute();
    $res = $stmt->get_result();
    $categoriesArray = $res->fetch_all(MYSQLI_ASSOC);
} else {
    // Default: show all categories
    $res = $conn->query("SELECT * FROM Category ORDER BY CategoryID ASC");
    $categoriesArray = $res ? $res->fetch_all(MYSQLI_ASSOC) : [];
}

// Helper endpoint: return JSON of ingredients for a given item (used by edit modal)
if (isset($_GET['fetch_item_ingredients'])) {
    $iid = intval($_GET['fetch_item_ingredients']);
    $out = [];
    $stmt = $conn->prepare('SELECT ingredient_name, size, quantity_per_serving, unit FROM MenuItemIngredients WHERE item_id = ? ORDER BY id ASC');
    if ($stmt) {
        $stmt->bind_param('i', $iid);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($r = $res->fetch_assoc()) $out[] = $r;
        $stmt->close();
    }
    header('Content-Type: application/json');
    echo json_encode($out);
    exit();
}

// Auto-select first category if none specified
if (!isset($_GET['category_id']) && count($categoriesArray) > 0) {
    $category_id = intval($categoriesArray[0]['CategoryID']);
} elseif (isset($_GET['category_id'])) {
    $category_id = intval($_GET['category_id']);
} else {
    $category_id = null;
}

$selectedCategory = null;
$items = null;
if ($category_id !== null) {
    // Fetch selected category
    $stmt = $conn->prepare("SELECT * FROM Category WHERE CategoryID = ?");
    $stmt->bind_param("i", $category_id);
    $stmt->execute();
    $selectedCategory = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // Fetch menu items under that category
    if ($selectedCategory) {
        $stmt = $conn->prepare("SELECT * FROM MenuItem WHERE CategoryID = ? ORDER BY ItemID ASC");
        $stmt->bind_param("i", $category_id);
        $stmt->execute();
        $items = $stmt->get_result();
        $stmt->close();
    }
}


// =============================
// FETCH DATA (with toggle filter)
// =============================
$typeFilter = isset($_GET['type']) ? $_GET['type'] : '';

if ($typeFilter === 'Food' || $typeFilter === 'Drinks') {
    $stmt = $conn->prepare("SELECT * FROM Category WHERE Type = ? ORDER BY CategoryID ASC");
    $stmt->bind_param("s", $typeFilter);
    $stmt->execute();
    $categories = $stmt->get_result();
} else {
    // Default: show all categories
    $categories = $conn->query("SELECT * FROM Category ORDER BY CategoryID ASC");
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Menu Management</title>
<style>
.body-fix{/* helper class to avoid accidental global changes */}
body{margin:0;font-family:"Poppins",sans-serif;background:linear-gradient(135deg,#e8f8ec,#c7efcf);display:flex;height:100vh;color:#1b4332;overflow:hidden;}
.sidebar{width:320px;min-width:280px;background:#d8f3dc;padding:20px;border-right:3px solid #b7e4c7;box-shadow:3px 0 8px rgba(0,0,0,0.1);display:flex;flex-direction:column;height:100vh;box-sizing:border-box;position:sticky;top:0;flex:0 0 320px;}
.sidebar-header{flex-shrink:0;display:flex;justify-content:space-between;align-items:center;margin-bottom:15px;}
    .category-list{flex:1;overflow-y:auto;min-height:0;padding-right:6px;margin-bottom:15px;}
    /* Consistent scrollbar for category list and main items (WebKit + Firefox) */
    .category-list, .main {
        scrollbar-width: thin; /* Firefox */
        scrollbar-color: #95d5b2 transparent; /* Firefox */
    }
    .category-list::-webkit-scrollbar, .main::-webkit-scrollbar {
        width: 8px;
    }
    .category-list::-webkit-scrollbar-track, .main::-webkit-scrollbar-track {
        background: transparent;
    }
    .category-list::-webkit-scrollbar-thumb, .main::-webkit-scrollbar-thumb {
        background: #95d5b2;
        border-radius: 6px;
    }
.sidebar-footer{flex-shrink:0;}
.category-card{background:#fff;border-radius:18px;box-shadow:0 4px 12px rgba(0,0,0,0.08);padding:12px;display:flex;flex-direction:column;align-items:center;margin-bottom:16px;height:240px;box-sizing:border-box;border:2px solid transparent;outline:2px solid transparent;outline-offset:-2px;transition:all 0.2s ease;overflow:hidden;flex:0 0 auto;}
.category-card:hover{transform:translateY(-4px);box-shadow:0 10px 20px rgba(82,183,136,0.25);}
.category-card.selected{outline:2px solid #52b788 !important;outline-offset:-2px;background:#f0fdf4;}
.cat-img{width:100%;height:140px;border-radius:12px;overflow:hidden;background:#f2f2f2;margin-bottom:12px;flex-shrink:0;}
.cat-img img{width:100%;height:100%;object-fit:cover;display:block;}
.cat-info h4{font-size:15px;font-weight:600;color:#2d6a4f;margin:0 0 8px 0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;text-align:center;max-width:100%;}
.cat-buttons{display:flex;gap:8px;margin-top:auto;}
.small-btn{padding:5px 9px;border:none;border-radius:8px;color:#fff;font-size:12px;font-weight:500;cursor:pointer;min-width:42px;}
.edit{background:#52b788;}
.del{background:#d9534f;}
.dashed-box{border:2px dashed #52b788;border-radius:14px;padding:14px;text-align:center;font-weight:600;color:#2d6a4f;cursor:pointer;background:#f8fff9;transition:0.3s;}
.dashed-box:hover{background:#d9f7e3;transform:scale(1.03);}
.main{flex:1;min-width:0;padding:30px;height:100vh;overflow-y:auto;box-sizing:border-box;}
.main h2{color:#2d6a4f;font-weight:700;}
.menu-grid{display:grid;grid-template-columns:repeat(4,1fr);gap:24px;}
.menu-item{background:#ffffff;border-radius:18px;padding:14px;text-align:center;box-shadow:0 8px 16px rgba(0,0,0,0.1);transition:all 0.3s ease;border:1px solid #cce3de;}
.menu-item:hover{transform:translateY(-5px);box-shadow:0 14px 24px rgba(82,183,136,0.3);}
.menu-item img{width:100%;height:130px;border-radius:12px;object-fit:cover;margin-bottom:10px;}
.menu-item h4{color:#1b4332;font-size:15px;margin:6px 0;}
.modal{display:none;position:fixed;z-index:999;top:0;left:0;width:100%;height:100%;background:rgba(0,0,0,0.4);justify-content:center;align-items:center;}
.modal-content{background:linear-gradient(145deg,#ffffff,#eafaf1);border-radius:18px;width:380px;padding:30px;box-shadow:0 15px 30px rgba(0,0,0,0.25);animation:slideUp 0.5s ease;}
.modal-content h3{text-align:center;color:#1b4332;margin-bottom:20px;}
.modal-content input,.modal-content select{width:100%;padding:10px;border-radius:10px;border:1.8px solid #b7e4c7;margin-bottom:15px;background:#f6fff9;transition:all 0.3s;}
.modal-content input:focus,.modal-content select:focus{border-color:#52b788;box-shadow:0 0 6px #95d5b2;}
.modal-content button{padding:10px 20px;border-radius:10px;border:none;cursor:pointer;transition:0.3s;margin-right:8px;font-weight:600;}
.modal-content button[name="add_category"],.modal-content button[name="edit_category"],.modal-content button[name="add_item"]{background:#52b788;color:white;}
.modal-content button[name="edit_item"]{background:#52b788;color:white;}
.modal-content button[type="button"]{background:#d9534f;color:white;}
.modal-content button:hover{transform:translateY(-2px);}
@keyframes slideUp{from{transform:translateY(40px);opacity:0;}to{transform:translateY(0);opacity:1;}}
/* Ingredients scroll area: limit height and hide native scrollbar */
.ingredients-scroll{max-height:160px;overflow-y:auto;padding-right:8px;}
.ingredients-scroll::-webkit-scrollbar{width:0;height:0;}
.ingredients-scroll{-ms-overflow-style:none;scrollbar-width:none;}
</style>
</head>

<body>
<div class="sidebar">
    <div class="sidebar-header">
        <h2 style="margin:0;font-size:1.2rem;color:#1b4332;font-weight:600;">CATEGORIES</h2>
        <select id="categoryTypeSelect" onchange="window.location='?type='+this.value"
                style="padding:6px 10px;border-radius:8px;border:1.5px solid #52b788;background:#d8f3dc;color:#1b4332;font-weight:500;font-size:13px;cursor:pointer;">
            <option value="">All</option>
            <option value="Food" <?= $currentType=='Food' ? 'selected' : '' ?>>Food</option>
            <option value="Drinks" <?= $currentType=='Drinks' ? 'selected' : '' ?>>Drinks</option>
        </select>
    </div>

    <div class="category-list">
        <?php foreach($categoriesArray as $c): ?>
        <?php $currentTypeParam = $currentType ? "&type=" . urlencode($currentType) : ""; ?>
        <div id="cat-<?= $c['CategoryID'] ?>" 
             class="category-card <?= (isset($category_id) && $category_id==$c['CategoryID']) ? 'selected' : '' ?>"
             onclick="window.location='?category_id=<?= $c['CategoryID'] ?><?= $currentTypeParam ?>'">
            
            <div class="cat-img">
                <?php if($c['Image'] && file_exists($uploadsDir.$c['Image'])): ?>
                    <img src="<?= $uploadsWeb.$c['Image'] ?>" alt="">
                <?php else: ?>
                    <div style="width:100%;height:100%;display:flex;align-items:center;justify-content:center;color:#999;font-size:11px;">No Img</div>
                <?php endif; ?>
            </div>
            <div class="cat-info">
                <h4><?= htmlspecialchars($c['Name']) ?></h4>
            </div>
            <div class="cat-buttons">
                <button type="button" class="small-btn edit" onclick="event.stopPropagation(); openEditCategory(<?= $c['CategoryID']?>,'<?= htmlspecialchars($c['Name'], ENT_QUOTES)?>','<?= $c['Type']?>')">Edit</button>
                <button type="button" class="small-btn del" onclick="event.stopPropagation(); confirmDeleteCategory(<?= $c['CategoryID']?>)">Delete</button>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="sidebar-footer">
        <div class="dashed-box" onclick="openAddCategory()">+ Add Category</div>
    </div>
</div>

<div class="main">
<?php if($selectedCategory): ?>
<h2><?= htmlspecialchars($selectedCategory['Name']) ?> Menu</h2>
<div class="menu-grid">
<?php while($i=$items->fetch_assoc()): ?>
<div class="menu-item">
<?php if($i['Image'] && file_exists($uploadsDir.$i['Image'])): ?>
<img src="<?= $uploadsWeb.$i['Image'] ?>?t=<?= time() ?>" alt="<?= htmlspecialchars($i['Name']) ?>">
<?php else: ?>
<div style="height:130px;background:#f3f3f3;display:flex;align-items:center;justify-content:center;color:#999;border-radius:10px;">No Img</div>
<?php endif; ?>
<h4><?= htmlspecialchars($i['Name']) ?></h4>
<div class="item-actions" style="margin-top:18px;">
<?php
$item_json = htmlspecialchars(json_encode($i), ENT_QUOTES, 'UTF-8');
$cat_json = htmlspecialchars(json_encode($selectedCategory), ENT_QUOTES, 'UTF-8');
?>
<button type="button" class="small-btn edit"
    data-item="<?= $item_json ?>"
    data-category="<?= $cat_json ?>"
    onclick="event.stopPropagation(); openEditItemFromButton(this)">
Edit
</button>
<button type="button" class="small-btn del" onclick="event.stopPropagation(); confirmDeleteItem(<?= $i['ItemID']?>, <?= $selectedCategory['CategoryID']?>)">Delete</button>
</div>
</div>
<?php endwhile; ?>
<div class="dashed-box" onclick="openAddItem(<?= $selectedCategory['CategoryID']?>,'<?= $selectedCategory['Type']?>','<?= htmlspecialchars($selectedCategory['Name'], ENT_QUOTES) ?>')">+ Add Item</div>
</div>
<?php else: ?>
    <?php if (count($categoriesArray) === 0): ?>
        <h2>No categories yet</h2>
        <p>Please add your first category using the <strong>+ Add Category</strong> button on the left.</p>
    <?php else: ?>
        <h2>No category selected or no items</h2>
        <p>Click a category on the left to view and manage its items, or add a new item with <strong>+ Add Item</strong> once a category is selected.</p>
    <?php endif; ?>
<?php endif; ?>
</div>

<!-- CONFIRM MODAL -->
<div id="confirmModal" class="modal">
<div class="modal-content">
<h3 id="confirmMessage">Are you sure?</h3>
<div style="text-align:center; margin-top: 20px;">
<button id="confirmYes" style="background:#52b788; color:white;">Yes</button>
<button id="confirmNo" style="background:#d9534f; color:white;">No</button>
</div>
</div>
</div>

<!-- WARNING MODAL -->
<div id="warningModal" class="modal">
<div class="modal-content">
<h3 id="warningMessage">Warning!</h3>
<div style="text-align:center; margin-top: 20px;">
<button onclick="closeModal()" style="background:#52b788; color:white;">OK</button>
</div>
</div>
</div>



<!-- Add Category Modal -->
<div id="addCategoryModal" class="modal">
  <div class="modal-content">
    <h3>Add Category</h3>
    <form method="POST" enctype="multipart/form-data">
      <label>Name</label>
      <input type="text" name="name" required>
      <label>Type</label>
      <select name="type" required>
        <option value="Food">Food</option>
        <option value="Drinks">Drinks</option>
      </select>
      <label>Image</label>
      <input type="file" name="image" accept="image/*">
      <button name="add_category">Add</button>
      <button type="button" onclick="closeModal()">Cancel</button>
    </form>
  </div>
</div>

<!-- Edit Category Modal -->
<div id="editCategoryModal" class="modal">
  <div class="modal-content">
    <h3>Edit Category</h3>
    <form method="POST" enctype="multipart/form-data">
      <input type="hidden" name="id" id="editCatID">
      <input type="hidden" name="old_image" id="editOldImage">
      <label>Name</label>
      <input type="text" name="name" id="editCatName" required>
      <label>Type</label>
      <select name="type" id="editCatType" required>
        <option value="Food">Food</option>
        <option value="Drinks">Drinks</option>
      </select>
      <label>Image</label>
      <input type="file" name="image" accept="image/*">
      <button name="edit_category">Update</button>
      <button type="button" onclick="closeModal()">Cancel</button>
    </form>
  </div>
</div>

<!-- Add Item Modal: include category_type and category_name and size_type selection for Drinks -->
        <div id="addItemModal" class="modal">
    <div class="modal-content">
        <h3>Add Menu Item</h3>
        <form method="POST" enctype="multipart/form-data" id="addItemForm">
            <input type="hidden" name="category_id" id="itemCatID">
            <input type="hidden" name="category_type" id="itemCatType">
            <input type="hidden" name="category_name" id="itemCatName">
            <label>Name</label>
            <input type="text" name="name" id="addItemName" required>
            <label>Image</label>
            <input type="file" name="image" accept="image/*">
            <div id="priceFields"></div>

            <!-- Ingredients moved below price fields so Add button remains at bottom.
                     The rows container is scrollable with hidden scrollbar to keep UI clean. -->
            <div id="ingredientsContainer" style="margin-top:12px;">
                    <label>Ingredients (per serving)</label>
                    <div id="ingredientRows" class="ingredients-scroll"></div>
                    <div style="margin-top:8px;text-align:right;"><button type="button" onclick="addIngredientRow()" style="background:#52b788;color:white;padding:6px 10px;border-radius:8px;border:none;">+ Add Ingredient</button></div>
            </div>

            <button name="add_item">Add</button>
            <button type="button" onclick="closeModal()">Cancel</button>
        </form>
    </div>
</div>

<!-- Edit Item Modal: add size_type hidden input -->
<div id="editItemModal" class="modal">
    <div class="modal-content">
        <h3>Edit Menu Item</h3>
        <form method="POST" enctype="multipart/form-data" id="editItemForm">
            <input type="hidden" name="item_id" id="editItemID">
            <input type="hidden" name="category_id" id="editItemCatID">
            <input type="hidden" name="category_type" id="editItemCatType">
            <!-- renamed id to avoid collision with category modal -->
            <input type="hidden" name="old_image" id="editItemOldImage">
            <input type="hidden" name="size_type" id="editSizeType">
            <label>Name</label>
            <input type="text" name="name" id="editItemName" required>
            <label>Image</label>
            <input type="file" name="image" accept="image/*">
            <div id="editPriceFields"></div>

            <!-- Ingredients moved below price fields for Edit modal as well -->
            <div id="editIngredientsContainer" style="margin-top:12px;">
                    <label>Ingredients (per serving)</label>
                    <div id="editIngredientRows" class="ingredients-scroll"></div>
                    <div style="margin-top:8px;text-align:right;"><button type="button" onclick="addEditIngredientRow()" style="background:#52b788;color:white;padding:6px 10px;border-radius:8px;border:none;">+ Add Ingredient</button></div>
            </div>

            <button name="edit_item">Update</button>
            <button type="button" onclick="closeModal()">Cancel</button>
        </form>
    </div>
</div>

<script>
    function closeModal(){document.querySelectorAll('.modal').forEach(m=>m.style.display='none');}
    // Save scroll positions before submitting any form
document.querySelectorAll('form').forEach(form => {
    form.addEventListener('submit', () => {
        const sidebar = document.querySelector('.sidebar');
        const main = document.querySelector('.main');
        if(sidebar) localStorage.setItem('sidebarScroll', sidebar.scrollTop);
        if(main) localStorage.setItem('mainScroll', main.scrollTop);
    });
});


function showWarning(message){
    const modal = document.getElementById('warningModal');
    document.getElementById('warningMessage').textContent = message;
    modal.style.display = 'flex';
}

function showConfirm(message, callback){
    const modal = document.getElementById('confirmModal');
    document.getElementById('confirmMessage').textContent = message;
    modal.style.display='flex';
    const yesBtn = document.getElementById('confirmYes');
    const noBtn = document.getElementById('confirmNo');
    yesBtn.onclick = function(){
        closeModal();
        callback(true);
    };
    noBtn.onclick = function(){
        closeModal();
        callback(false);
    };
}
function confirmDeleteCategory(id){
    showConfirm('Delete this category and all its items?', function(confirmed){
        if(confirmed){
            const type = "<?= $currentType ?>";
            const typeParam = type ? '&type=' + type : '';
            window.location = '?delete_category=' + id + typeParam;
        }
    });
}

function confirmDeleteItem(id, category_id){
    showConfirm('Delete this menu item?', function(confirmed){
        if(confirmed){
            const type = "<?= $currentType ?>";
            const typeParam = type ? '&type=' + type : '';
            const timestamp = Date.now();
            window.location='?delete_item='+id+'&category_id='+category_id+typeParam+'&t='+timestamp;
        }
    });
}
function openAddCategory(){document.getElementById('addCategoryModal').style.display='flex';}
function openEditCategory(id,name,type){
    document.getElementById('editCategoryModal').style.display='flex';
    document.getElementById('editCatID').value=id;
    document.getElementById('editCatName').value=name;
    document.getElementById('editCatType').value=type;
}
function openAddItem(id,type,categoryName){
    document.getElementById('addItemModal').style.display='flex';
    document.getElementById('itemCatID').value = id;
    document.getElementById('itemCatType').value = type;
    document.getElementById('itemCatName').value = categoryName || '';
    // set up price fields based on current name (user may type "Fries" to enable sizes)
    updateAddPriceFieldsBasedOnName();
    // attach onchange handler to name input (overwrite previous to avoid duplicates)
    const nameInput = document.getElementById('addItemName');
    if(nameInput){
        nameInput.oninput = updateAddPriceFieldsBasedOnName;
    }
    // clear any existing ingredient rows
    document.getElementById('ingredientRows').innerHTML = '';
    // add one empty ingredient row by default
    addIngredientRow();
}

function addIngredientRow(name='', qty='', unit='', size=''){
    const container = document.getElementById('ingredientRows');
    const idx = container.children.length;
    const row = document.createElement('div');
    row.style.display='flex'; row.style.gap='8px'; row.style.marginBottom='6px';
    // determine size option set based on current add modal item name
    const addName = (document.getElementById('addItemName') && document.getElementById('addItemName').value) ? document.getElementById('addItemName').value.trim().toUpperCase() : '';
    let sizeOptions = `<option value="">All</option>`;
    if (addName === 'CHEESE STICKS') {
        sizeOptions += `<option value="10pcs" ${size==='10pcs'?'selected':''}>10pcs</option><option value="15pcs" ${size==='15pcs'?'selected':''}>15pcs</option>`;
    } else if (addName === 'HASH BROWN' || addName === 'HASHBROWN' ) {
        sizeOptions += `<option value="2pcs" ${size==='2pcs'?'selected':''}>2pcs</option><option value="3pcs" ${size==='3pcs'?'selected':''}>3pcs</option>`;
    } else {
        sizeOptions += `<option value="regular" ${size==='regular'?'selected':''}>Regular</option><option value="large" ${size==='large'?'selected':''}>Large</option>`;
    }

    row.innerHTML = `
        <input type="text" name="ingredients[name][]" placeholder="Ingredient" value="${name}" style="flex:2;padding:8px;border-radius:8px;border:1px solid #b7e4c7;background:#f6fff9;">
        <input type="number" step="0.0001" name="ingredients[qty][]" placeholder="Qty" value="${qty}" style="flex:1;padding:8px;border-radius:8px;border:1px solid #b7e4c7;background:#f6fff9;">
        <input type="text" name="ingredients[unit][]" placeholder="Unit" value="${unit}" style="flex:1;padding:8px;border-radius:8px;border:1px solid #b7e4c7;background:#f6fff9;">
        <select name="ingredients[size][]" style="flex:1;padding:8px;border-radius:8px;border:1px solid #b7e4c7;background:#f6fff9;">${sizeOptions}</select>
        <button type="button" onclick="this.parentNode.remove()" style="background:#d9534f;color:white;border:none;border-radius:8px;padding:6px 8px;">×</button>
    `;
    container.appendChild(row);
    // Auto-scroll to show the newly added row and focus its first input
    try{
        container.scrollTop = container.scrollHeight - container.clientHeight;
        const firstInput = row.querySelector('input[name="ingredients[name][]"]');
        if(firstInput) firstInput.focus();
    }catch(e){}
}

// Refresh size option lists inside a container (e.g., ingredientRows or editIngredientRows)
function refreshIngredientSizeOptions(containerId, itemName){
    const container = document.getElementById(containerId);
    if(!container) return;
    const nameUpper = (itemName||'').trim().toUpperCase();
    let optionHtml = `<option value="">All</option>`;
    if(nameUpper === 'CHEESE STICKS') optionHtml += `<option value="10pcs">10pcs</option><option value="15pcs">15pcs</option>`;
    else if(nameUpper === 'HASH BROWN' || nameUpper === 'HASHBROWN') optionHtml += `<option value="2pcs">2pcs</option><option value="3pcs">3pcs</option>`;
    else optionHtml += `<option value="regular">Regular</option><option value="large">Large</option>`;

    // update all selects named ingredients[size][] inside container
    container.querySelectorAll('select[name="ingredients[size][]"]').forEach(sel=>{
        const currentVal = sel.value;
        sel.innerHTML = optionHtml;
        // try to restore previous value if it still exists
        try{ sel.value = currentVal; }catch(e){}
    });
}

function addEditIngredientRow(name='', qty='', unit='', size=''){
    const container = document.getElementById('editIngredientRows');
    const row = document.createElement('div');
    row.style.display='flex'; row.style.gap='8px'; row.style.marginBottom='6px';
    // determine size option set based on current edit modal item name
    const editName = (document.getElementById('editItemName') && document.getElementById('editItemName').value) ? document.getElementById('editItemName').value.trim().toUpperCase() : '';
    let sizeOptions = `<option value="">All</option>`;
    if (editName === 'CHEESE STICKS') {
        sizeOptions += `<option value="10pcs" ${size==='10pcs'?'selected':''}>10pcs</option><option value="15pcs" ${size==='15pcs'?'selected':''}>15pcs</option>`;
    } else if (editName === 'HASH BROWN' || editName === 'HASHBROWN') {
        sizeOptions += `<option value="2pcs" ${size==='2pcs'?'selected':''}>2pcs</option><option value="3pcs" ${size==='3pcs'?'selected':''}>3pcs</option>`;
    } else {
        sizeOptions += `<option value="regular" ${size==='regular'?'selected':''}>Regular</option><option value="large" ${size==='large'?'selected':''}>Large</option>`;
    }

    row.innerHTML = `
        <input type="text" name="ingredients[name][]" placeholder="Ingredient" value="${name}" style="flex:2;padding:8px;border-radius:8px;border:1px solid #b7e4c7;background:#f6fff9;">
        <input type="number" step="0.0001" name="ingredients[qty][]" placeholder="Qty" value="${qty}" style="flex:1;padding:8px;border-radius:8px;border:1px solid #b7e4c7;background:#f6fff9;">
        <input type="text" name="ingredients[unit][]" placeholder="Unit" value="${unit}" style="flex:1;padding:8px;border-radius:8px;border:1px solid #b7e4c7;background:#f6fff9;">
        <select name="ingredients[size][]" style="flex:1;padding:8px;border-radius:8px;border:1px solid #b7e4c7;background:#f6fff9;">${sizeOptions}</select>
        <button type="button" onclick="this.parentNode.remove()" style="background:#d9534f;color:white;border:none;border-radius:8px;padding:6px 8px;">×</button>
    `;
    container.appendChild(row);
    // Auto-scroll to show the newly added row and focus its first input
    try{
        container.scrollTop = container.scrollHeight - container.clientHeight;
        const firstInput = row.querySelector('input[name="ingredients[name][]"]');
        if(firstInput) firstInput.focus();
    }catch(e){}
}

function updateAddPriceFieldsBasedOnName(){
    const div = document.getElementById('priceFields');
    const categoryType = (document.getElementById('itemCatType').value || '');
    const categoryName = (document.getElementById('itemCatName').value || '').trim();
    const itemName = (document.getElementById('addItemName').value || '').trim();
    // For Snacks -> Fries (only) show sizes Regular + Large. Drinks keep existing behavior.
    const upperName = itemName.toUpperCase();
    if(categoryName.toUpperCase() === 'SNACKS' && upperName === 'FRIES'){
        div.innerHTML =
            `<label>Size type</label>
             <select id="addSizeType" name="size_type" onchange="renderAddPriceFields(this.value)">
                <option value="sizes">Regular + Large</option>
                <option value="regular_only">Regular Only</option>
             </select>
             <div id="addPriceSub"></div>`;
        renderAddPriceFields('sizes');
        // refresh any existing ingredient row selects to match new size options
        refreshIngredientSizeOptions('ingredientRows', itemName);
    } else if(upperName === 'CHEESE STICKS' || upperName === 'HASH BROWN' || categoryType === 'Drinks'){
        div.innerHTML =
            `<label>Size type</label>
             <select id="addSizeType" name="size_type" onchange="renderAddPriceFields(this.value)">
                <option value="sizes">Regular + Large</option>
                <option value="regular_only">Regular Only</option>
             </select>
             <div id="addPriceSub"></div>`;
        renderAddPriceFields('sizes');
        // refresh existing edit/add ingredient selects when name changes
        refreshIngredientSizeOptions('ingredientRows', itemName);
    } else {
        div.innerHTML = `<label>Price</label><input type="number" step="0.01" name="price" required>`;
    }
}
 
function renderAddPriceFields(sizeType){
    const sub=document.getElementById('addPriceSub');
    // customize labels for certain items (pcs options)
    const addName = (document.getElementById('addItemName') && document.getElementById('addItemName').value) ? document.getElementById('addItemName').value.trim().toUpperCase() : '';
    let firstLabel = 'Regular Price';
    let secondLabel = 'Large Price';
    if (addName === 'CHEESE STICKS') { firstLabel = '10pcs Price'; secondLabel = '15pcs Price'; }
    if (addName === 'HASH BROWN' || addName === 'HASHBROWN') { firstLabel = '2pcs Price'; secondLabel = '3pcs Price'; }
    if(sizeType==='sizes'){
        sub.innerHTML = `<label>${firstLabel}</label><input type="number" step="0.01" name="medium_price" required>
                         <label>${secondLabel}</label><input type="number" step="0.01" name="large_price" required>`;
    } else if(sizeType==='regular_only'){
        sub.innerHTML = `<label>Regular Price</label><input type="number" step="0.01" name="medium_price" required>`;
    } else if(sizeType==='single'){
        sub.innerHTML = `<label>Price</label><input type="number" step="0.01" name="price" required>`;
    } else {
        sub.innerHTML = ''; // no price inputs
    }
}

/**
 * New helper: called when Edit button is clicked.
 * It reads data-item and data-category JSON from the button element,
 * parses them and calls openEditItem with proper arguments.
 */
function openEditItemFromButton(btn) {
    try {
        const itemJson = btn.getAttribute('data-item');
        const catJson = btn.getAttribute('data-category');
        const item = itemJson ? JSON.parse(itemJson) : {};
        const cat = catJson ? JSON.parse(catJson) : {};

        // Normalize values: ensure undefined/null handled
        const itemId = item.ItemID !== undefined ? item.ItemID : item.ItemId || null;
        const categoryId = cat.CategoryID !== undefined ? cat.CategoryID : cat.CategoryId || null;
        const categoryType = cat.Type || '';
        const categoryName = cat.Name || '';
        const name = item.Name || '';
        // Use null for empty numeric fields so openEditItem can branch correctly
        const regularPrice = (item.RegularPrice === null || item.RegularPrice === undefined) ? null : item.RegularPrice;
        const largePrice = (item.LargePrice === null || item.LargePrice === undefined) ? null : item.LargePrice;
        const price = (item.Price === null || item.Price === undefined) ? null : item.Price;
        const image = item.Image || '';

        openEditItem(itemId, categoryId, categoryType, categoryName, name, regularPrice, largePrice, price, image);
    } catch (err) {
        console.error('Failed to open edit item modal:', err);
        alert('Error opening edit dialog. See console for details.');
    }
}

function renderEditPriceFields(sizeType, regularPrice = '', largePrice = '', price = '') {
    const sub = document.getElementById('editPriceSub');
    sub.innerHTML = '';
    // customize labels for certain items (pcs options) in edit modal
    const editName = (document.getElementById('editItemName') && document.getElementById('editItemName').value) ? document.getElementById('editItemName').value.trim().toUpperCase() : '';
    let firstLabel = 'Regular Price';
    let secondLabel = 'Large Price';
    if (editName === 'CHEESE STICKS') { firstLabel = '10pcs Price'; secondLabel = '15pcs Price'; }
    if (editName === 'HASH BROWN' || editName === 'HASHBROWN') { firstLabel = '2pcs Price'; secondLabel = '3pcs Price'; }
    if (sizeType === 'sizes') {
        sub.innerHTML = `
            <label>${firstLabel}</label>
            <input type="number" step="0.01" name="medium_price" value="${regularPrice}" required>
            <label>${secondLabel}</label>
            <input type="number" step="0.01" name="large_price" value="${largePrice}" required>
        `;
    } else if (sizeType === 'regular_only') {
        sub.innerHTML = `
            <label>Regular Price</label>
            <input type="number" step="0.01" name="medium_price" value="${regularPrice}" required>
        `;
    }
}

function openEditItem(itemId, categoryId, categoryType, categoryName, name, regularPrice, largePrice, price, image) {
    document.getElementById('editItemModal').style.display = 'flex';
    document.getElementById('editItemID').value = itemId !== null ? itemId : '';
    document.getElementById('editItemCatID').value = categoryId !== null ? categoryId : '';
    document.getElementById('editItemCatType').value = categoryType || '';
    document.getElementById('editItemOldImage').value = image || '';
    document.getElementById('editItemName').value = name || '';

    // populate edit ingredient rows from DB
    const editContainer = document.getElementById('editIngredientRows');
    editContainer.innerHTML = '';
    // fetch existing ingredients via a small AJAX call to a helper endpoint (same file) using fetch
    // We'll call menu_management.php?fetch_item_ingredients=ITEMID which returns JSON if implemented server-side.
    fetch('?fetch_item_ingredients=' + encodeURIComponent(itemId))
        .then(r => r.json())
        .then(data => {
            if (Array.isArray(data)){
                data.forEach(row => {
                    addEditIngredientRow(row.ingredient_name || row.name || '', row.quantity_per_serving || row.qty || '', row.unit || '', (row.size||'') );
                });
                // ensure selects reflect the edit item name (pcs vs regular/large)
                refreshIngredientSizeOptions('editIngredientRows', name);
            }
        })
        .catch(err => {
            // ignore failures, user can add rows manually
            console.warn('Failed to load ingredients for edit:', err);
        });

    const div = document.getElementById('editPriceFields');

    // determine size_type from existing values robustly
    let sizeType = 'none';
    const isNumeric = v => (v !== null && v !== '' && v !== undefined && v !== 'null');
    if (isNumeric(regularPrice) && isNumeric(largePrice)) {
        sizeType = 'sizes'; // Regular + Large
    } else if (isNumeric(regularPrice) && !isNumeric(largePrice)) {
        sizeType = 'regular_only'; // Regular only
    } else if (isNumeric(price)) {
        sizeType = 'single';
    } else {
        sizeType = 'none';
    }
    document.getElementById('editSizeType').value = sizeType;

    // show size selector if Drinks OR (Snacks category AND item is "Fries")
    if (categoryType === 'Drinks' || (categoryName && categoryName.toUpperCase() === 'SNACKS' && (name||'').toUpperCase() === 'FRIES')) {
        // render selector and subfields
        div.innerHTML =
            `<label>Size type</label>
             <select id="editSizeTypeSelect" name="size_type" onchange="renderEditPriceFields(this.value)">
                <option value="sizes">Regular + Large</option>
                <option value="regular_only">Regular Only (no Large)</option>
                
             </select>
             <div id="editPriceSub"></div>`;
        // set select value after it's in DOM
        document.getElementById('editSizeTypeSelect').value = sizeType;
        renderEditPriceFields(sizeType, regularPrice, largePrice, price);
    } else {
        div.innerHTML = `<label>Price</label><input type="number" step="0.01" name="price" value="${price!==null?price:''}" required>`;
    }
}
</script>
<script>
window.addEventListener('DOMContentLoaded',()=>{const l=document.querySelector('.category-list');const s=localStorage.getItem('sidebarScroll');if(l&&s!==null){l.scrollTop=parseInt(s);}else{const sel=document.querySelector('.category-card.selected');if(sel&&l){const rect=sel.getBoundingClientRect();const listRect=l.getBoundingClientRect();const offset=rect.top-listRect.top-(listRect.height/2)+(rect.height/2);l.scrollTop+=offset;}}document.querySelectorAll('form').forEach(f=>{f.addEventListener('submit',()=>{if(l)localStorage.setItem('sidebarScroll',l.scrollTop);});});localStorage.removeItem('sidebarScroll');});
</script>
</body>
</html>
