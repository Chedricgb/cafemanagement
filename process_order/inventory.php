<?php
require_once __DIR__ . '/../db_connect.php';

// Ensure stocks table exists
$create_sql = "CREATE TABLE IF NOT EXISTS stocks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ingredient_name VARCHAR(191) NULL,
    category VARCHAR(191) NULL,
    batch_number VARCHAR(191) NULL,
    quantity_purchased VARCHAR(100) NULL,
    quantity_pieces VARCHAR(100) NULL,
    unit VARCHAR(50) NULL,
    price_per_unit DECIMAL(12,2) NULL,
    total_cost DECIMAL(12,2) NULL,
    date_received DATE NULL,
    expiry_date DATE NULL,
    status VARCHAR(50) NULL,
    is_out TINYINT(1) DEFAULT 0,
    out_date DATETIME NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);";
$conn->query($create_sql);

// Create a table to record ordered stocks (separate from current `stocks` rows)
$create_sql2 = "CREATE TABLE IF NOT EXISTS stocks_ordered (
    id INT AUTO_INCREMENT PRIMARY KEY,
    ingredient_name VARCHAR(191) NULL,
    batch_number VARCHAR(191) NULL,
    quantity_pieces VARCHAR(100) NULL,
    unit VARCHAR(50) NULL,
    total_cost DECIMAL(12,2) NULL,
    expiry_date DATE NULL,
    status VARCHAR(50) NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
);";
$conn->query($create_sql2);

// Load categories for dropdown
$categories_arr = [];
$resCats = $conn->query("SELECT Name FROM Category ORDER BY Name ASC");
if ($resCats) {
    while ($c = $resCats->fetch_assoc()) $categories_arr[] = $c['Name'];
}

// No separate ingredients table needed — ingredient_id will be a slug derived from name

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'add_stock') {
        $ingredient_name = trim($_POST['ingredient_name'] ?? '') ?: NULL;
        $batch_number = trim($_POST['batch_number'] ?? '') ?: NULL;
        $quantity_purchased = $_POST['quantity_purchased'] ?: NULL; // e.g. "5 packs"
        $quantity_pieces = $_POST['quantity_pieces'] ?: NULL; // e.g. "50" (pieces per pack) or "500" (grams per pack)
        $unit = $_POST['unit'] ?: NULL; // e.g. g, pcs, pack
        $category = $_POST['category'] ?: NULL;
        $price_per_unit = is_numeric($_POST['price_per_unit']) ? $_POST['price_per_unit'] : NULL;
        $total_cost = is_numeric($_POST['total_cost']) ? $_POST['total_cost'] : NULL;
        $date_received = $_POST['date_received'] ?: NULL;
        $expiry_date = $_POST['expiry_date'] ?: NULL;
        $status = $_POST['status'] ?: NULL;

        // Auto-generate batch number if empty: choose the next integer batch for this ingredient_name
        // by finding the maximum numeric part of existing batch_number values and adding 1.
        if (empty($batch_number)) {
            if ($ingredient_name) {
                $cst = $conn->prepare('SELECT batch_number FROM stocks WHERE ingredient_name = ?');
                $cst->bind_param('s', $ingredient_name);
                $cst->execute();
                $resbn = $cst->get_result();
                $max = 0;
                while ($brow = $resbn->fetch_assoc()) {
                    $bn = isset($brow['batch_number']) ? trim((string)$brow['batch_number']) : '';
                    if ($bn === '') continue;
                    if (preg_match('/(\d+)/', $bn, $m)) {
                        $n = intval($m[1]);
                        if ($n > $max) $max = $n;
                    }
                }
                $cst->close();
                $batch_number = strval($max + 1);
            } else {
                // fallback to timestamp-based batch
                $batch_number = 'BATCH-' . time();
            }
        }

        // Do not merge incoming stock into an existing open batch. Always create a new
        // batch (auto-generated) for each Add Stock action unless the user explicitly
        // supplies a batch number. This preserves separate batches (2,3,4...) for extra
        // deliveries even if an earlier batch is still open.

        // If there is an existing open batch for the same ingredient, we will
        // still create a new batch (sequential number) but hide it from the
        // "In (Today)" view by setting its date_received to NULL. When the
        // open batch is later depleted, the next pending batch will be
        // promoted and its date_received set to that day's date.
        $hasOpen = false;
        if ($ingredient_name) {
            $chk = $conn->prepare('SELECT COUNT(*) as c FROM stocks WHERE ingredient_name = ? AND (is_out = 0 OR is_out IS NULL)');
            if ($chk) {
                $chk->bind_param('s', $ingredient_name);
                $chk->execute();
                $cres = $chk->get_result()->fetch_assoc();
                $hasOpen = intval($cres['c'] ?? 0) > 0;
                $chk->close();
            }
        }
        if ($hasOpen) {
            // hide from In (Today) until earlier batch is depleted
            $date_received = NULL;
        }

        // Compute canonical total pieces or total weight when user provided both a purchase count and a per-pack value.
        // We'll try to accept either:
        //  - `quantity_purchased` = "10 bundle (50 pcs)" (per-pack inside parentheses)
        //  - `quantity_purchased` = "10 bundle" and `quantity_pieces` = "50"
        // Result: store numeric total in `quantity_pieces` and normalized `unit` (e.g. 'pcs' or 'g').
        $computed_quantity_pieces = $quantity_pieces;
        $computed_unit = $unit;

        // If user included per-pack info inside parentheses in quantity_purchased, extract it
        if ($quantity_purchased !== null && strpos($quantity_purchased, '(') !== false) {
            if (preg_match('/\(([^)]+)\)/', $quantity_purchased, $pm)) {
                $inside = trim($pm[1]); // e.g. "50 pcs" or "500 g"
                // If quantity_pieces was empty, use this
                if (($quantity_pieces === null || trim($quantity_pieces) === '') && $inside !== '') {
                    $quantity_pieces = $inside;
                }
                // Also remove the parentheses portion from quantity_purchased so we only keep the count
                $quantity_purchased = trim(preg_replace('/\(.*?\)/', '', $quantity_purchased));
            }
        }

        // extract leading count from quantity_purchased (e.g. 10 from "10 bundle")
        $count = null;
        if ($quantity_purchased !== null) {
            if (preg_match('/^\s*([0-9]+(?:\.[0-9]+)?)/', $quantity_purchased, $m)) {
                $count = floatval($m[1]);
            }
        }

        // Determine per-pack numeric value and any unit included in quantity_pieces
        if ($count !== null && $quantity_pieces !== null && trim($quantity_pieces) !== '') {
            // Attempt to split number and optional unit from quantity_pieces
            if (preg_match('/^\s*([0-9]+(?:\.[0-9]+)?)\s*([A-Za-z%]*)\s*$/', $quantity_pieces, $pm2)) {
                $per = floatval($pm2[1]);
                $perUnit = strtolower(trim($pm2[2]));
            } else {
                // fallback: strip non-numeric
                $per = floatval(preg_replace('/[^0-9\.\-]/', '', $quantity_pieces));
                $perUnit = '';
            }

            if ($per > 0) {
                $unitNorm = strtolower(trim((string)$computed_unit));
                if ($perUnit !== '') {
                    // prefer unit from per-pack value if present
                    $unitNorm = $perUnit;
                }

                // normalize common unit synonyms
                $map = [
                    'pcs'=>'pcs','pc'=>'pcs','piece'=>'pcs','pieces'=>'pcs',
                    'g'=>'g','gram'=>'g','grams'=>'g',
                    'kg'=>'kg','kilogram'=>'kg','kilograms'=>'kg',
                    'ml'=>'ml','l'=>'l','ltr'=>'l','liter'=>'l','litre'=>'l'
                ];
                $unitNorm = $map[$unitNorm] ?? $unitNorm;

                $weightUnits = ['g','kg','ml','l'];

                if (in_array($unitNorm, $weightUnits, true)) {
                    // total weight (we won't convert between kg/g here)
                    $totalWeight = $count * $per;
                    $computed_quantity_pieces = (string)$totalWeight;
                    $computed_unit = $unitNorm;
                } else {
                    // treat as pieces count
                    $totalPieces = intval(round($count * $per));
                    $computed_quantity_pieces = (string)$totalPieces;
                    $computed_unit = 'pcs';
                }
            }
        }

        // Always insert a new stocks row for this Add Stock action (no merging)
        $stmt = $conn->prepare("INSERT INTO stocks (ingredient_name, category, batch_number, quantity_purchased, quantity_pieces, unit, price_per_unit, total_cost, date_received, expiry_date, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->bind_param('ssssssddsss', $ingredient_name, $category, $batch_number, $quantity_purchased, $computed_quantity_pieces, $computed_unit, $price_per_unit, $total_cost, $date_received, $expiry_date, $status);
        $ok = $stmt->execute();
        $stmt->close();

        // Also record this add action into stocks_ordered for tracking ordered deliveries
        if ($ok) {
            // If this batch has a date_received (i.e. it's available now), mark stocks_ordered as 'Received'
            $so_status = ($date_received ? 'Received' : $status);
            $stmt2 = $conn->prepare("INSERT INTO stocks_ordered (ingredient_name, batch_number, quantity_pieces, unit, total_cost, expiry_date, status) VALUES (?, ?, ?, ?, ?, ?, ?)");
            if ($stmt2) {
                $stmt2->bind_param('ssssdss', $ingredient_name, $batch_number, $computed_quantity_pieces, $computed_unit, $total_cost, $expiry_date, $so_status);
                $stmt2->execute();
                $stmt2->close();
            }
        }

        header('Location: inventory.php');
        exit;
    }

    if ($action === 'mark_out' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("UPDATE stocks SET is_out = 1, out_date = NOW() WHERE id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        // Fetch ingredient details for this id; we'll promote next pending batch and delete zero rows if needed
        $g = $conn->prepare('SELECT ingredient_name, quantity_pieces, quantity_purchased FROM stocks WHERE id = ?');
        if ($g) {
            $g->bind_param('i', $id);
            $g->execute();
            $gres = $g->get_result();
            if ($grow = $gres->fetch_assoc()) {
                $iname = $grow['ingredient_name'];
                $qp = isset($grow['quantity_pieces']) ? trim((string)$grow['quantity_pieces']) : '';
                $qpurchased = isset($grow['quantity_purchased']) ? trim((string)$grow['quantity_purchased']) : '';
                $shouldDelete = false;
                if ($qp !== '') {
                    $n = floatval(preg_replace('/[^0-9\.\-]/','', $qp));
                    if ($n <= 0) $shouldDelete = true;
                } elseif ($qpurchased !== '') {
                    if (preg_match('/^([0-9]+(?:\.[0-9]+)?)/', $qpurchased, $mm)) {
                        $n2 = floatval($mm[1]);
                        if ($n2 <= 0) $shouldDelete = true;
                    }
                }
                // Delete the row if it represents zero quantity
                if ($shouldDelete) {
                    $d = $conn->prepare('DELETE FROM stocks WHERE id = ?');
                    if ($d) { $d->bind_param('i', $id); $d->execute(); $d->close(); }
                }
                if ($iname) {
                    $prom = $conn->prepare('SELECT id FROM stocks WHERE ingredient_name = ? AND (date_received IS NULL OR date_received = "") ORDER BY created_at ASC LIMIT 1');
                    if ($prom) {
                        $prom->bind_param('s', $iname);
                        $prom->execute();
                        $pres = $prom->get_result();
                        if ($pRow = $pres->fetch_assoc()) {
                            $nextId = intval($pRow['id']);
                            $updNext = $conn->prepare('UPDATE stocks SET date_received = ? WHERE id = ?');
                            if ($updNext) {
                                $todayDate = date('Y-m-d');
                                $updNext->bind_param('si', $todayDate, $nextId);
                                $updNext->execute();
                                $updNext->close();
                            }
                        }
                        $prom->close();
                    }
                }
            }
            $g->close();
        }
        header('Location: inventory.php');
        exit;
    }

    if ($action === 'mark_in' && isset($_POST['id'])) {
        $id = intval($_POST['id']);
        $stmt = $conn->prepare("UPDATE stocks SET is_out = 0, out_date = NULL WHERE id = ?");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $stmt->close();
        header('Location: inventory.php');
        exit;
    }
}

// Helper to fetch rows
function fetch_rows($conn, $where = '', $params = []) {
    $sql = 'SELECT * FROM stocks ' . ($where ? 'WHERE ' . $where : '') . ' ORDER BY created_at DESC';
    $stmt = $conn->prepare($sql);
    if ($params) {
        // Not using dynamic binding here for simplicity because our usage below is simple
    }
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($r = $res->fetch_assoc()) $rows[] = $r;
    $stmt->close();
    return $rows;
}

$today = date('Y-m-d');
$all_stocks = fetch_rows($conn);

// Small helper: format quantity display (shows purchased and optional pieces)
function format_quantity_display($row, $only_pieces = false) {
    $qp = isset($row['quantity_purchased']) ? trim((string)$row['quantity_purchased']) : '';
    $pieces = isset($row['quantity_pieces']) ? trim((string)$row['quantity_pieces']) : '';
    $unit = isset($row['unit']) ? trim((string)$row['unit']) : '';

    // When caller requests pieces-only (used for In (Today) per user request)
    if ($only_pieces) {
        if ($pieces !== '') {
            return htmlspecialchars($pieces) . ($unit !== '' ? ' ' . htmlspecialchars($unit) : '');
        }
        if ($qp !== '') {
            return htmlspecialchars($qp);
        }
        return '';
    }

    // Default behavior for other tables: show purchased quantity, and append pieces/weight if available
    if ($qp !== '' && $pieces !== '') {
        return htmlspecialchars($qp . ' (' . $pieces . ($unit !== '' ? ' ' . $unit : '') . ')');
    }
    if ($qp !== '') {
        return htmlspecialchars($qp);
    }
    if ($pieces !== '') {
        return htmlspecialchars($pieces) . ($unit !== '' ? ' ' . htmlspecialchars($unit) : '');
    }
    return '';
}

$in_today_rows = [];
$out_today_rows = [];

// Maintenance: auto-mark batches that have zero quantity as out and promote next pending batch
    $zeroChk = $conn->prepare('SELECT id, ingredient_name, batch_number, quantity_pieces, quantity_purchased FROM stocks WHERE (is_out = 0 OR is_out IS NULL)');
if ($zeroChk) {
    $zeroChk->execute();
    $zres = $zeroChk->get_result();
    while ($zr = $zres->fetch_assoc()) {
        $sid = intval($zr['id']);
        $iname = $zr['ingredient_name'];
        $qp = isset($zr['quantity_pieces']) ? trim((string)$zr['quantity_pieces']) : '';
        $qPurchased = isset($zr['quantity_purchased']) ? trim((string)$zr['quantity_purchased']) : '';
        $isZero = false;
        if ($qp !== '') {
            // parse numeric
            $num = floatval(preg_replace('/[^0-9\.\-]/','', $qp));
            if ($num <= 0) $isZero = true;
        } else if ($qPurchased !== '') {
            if (preg_match('/^([0-9]+(?:\.[0-9]+)?)/', $qPurchased, $m)) {
                $num2 = floatval($m[1]);
                if ($num2 <= 0) $isZero = true;
            }
        }
        if ($isZero) {
            // Update stocks_ordered to mark this batch as consumed (if batch_number exists)
            $bn = isset($zr['batch_number']) ? $zr['batch_number'] : null;
            if ($bn) {
                $updSO = $conn->prepare('UPDATE stocks_ordered SET status = ? WHERE ingredient_name = ? AND batch_number = ?');
                if ($updSO) { $sStatus = 'Consumed'; $updSO->bind_param('sss', $sStatus, $iname, $bn); $updSO->execute(); $updSO->close(); }
            }
            $up = $conn->prepare('UPDATE stocks SET is_out = 1, out_date = NOW() WHERE id = ?');
            if ($up) { $up->bind_param('i', $sid); $up->execute(); $up->close(); }
            // promote next pending batch for this ingredient
            if ($iname) {
                $prom = $conn->prepare('SELECT id, batch_number FROM stocks WHERE ingredient_name = ? AND (date_received IS NULL OR date_received = "") ORDER BY created_at ASC LIMIT 1');
                if ($prom) {
                    $prom->bind_param('s', $iname);
                    $prom->execute();
                    $pres = $prom->get_result();
                    if ($pRow = $pres->fetch_assoc()) {
                        $nextId = intval($pRow['id']);
                        $nextBatch = isset($pRow['batch_number']) ? $pRow['batch_number'] : null;
                        $updNext = $conn->prepare('UPDATE stocks SET date_received = ? WHERE id = ?');
                        if ($updNext) {
                            $todayDate = date('Y-m-d');
                            $updNext->bind_param('si', $todayDate, $nextId);
                            $updNext->execute();
                            $updNext->close();
                        }
                        if ($nextBatch) {
                            $updSO2 = $conn->prepare('UPDATE stocks_ordered SET status = ? WHERE ingredient_name = ? AND batch_number = ?');
                            if ($updSO2) { $sStatus2 = 'Received'; $updSO2->bind_param('sss', $sStatus2, $iname, $nextBatch); $updSO2->execute(); $updSO2->close(); }
                        }
                    }
                    $prom->close();
                }
            }
        }
    }
    $zeroChk->close();
}

// Build In (Today) rows directly from `stocks_ordered` table for entries marked 'Received'.
// NOTE: show all received entries (no date filter) as requested.
$in_today_rows = [];
$so_sql = "SELECT * FROM stocks_ordered WHERE status = 'Received' ORDER BY ingredient_name ASC, CAST(batch_number AS UNSIGNED) ASC, created_at ASC";
$so_res = $conn->query($so_sql);
if ($so_res) {
    while ($row = $so_res->fetch_assoc()) {
        $in_today_rows[] = $row;
    }
    $so_res->close();
}

// Fetch out today: is_out=1 and DATE(out_date)=today
$stmt = $conn->prepare('SELECT * FROM stocks WHERE is_out = 1 AND DATE(out_date) = ? ORDER BY out_date DESC');
$stmt->bind_param('s', $today);
$stmt->execute();
$res = $stmt->get_result();
while ($r = $res->fetch_assoc()) $out_today_rows[] = $r;
$stmt->close();

?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Inventory</title>
    <link href="../bootstrap5/css/bootstrap.min.css" rel="stylesheet">
    <style>
        * { margin:0; padding:0; box-sizing:border-box; }
        body { font-family: 'Poppins', sans-serif; background: linear-gradient(135deg, #d8f3dc, #b7e4c7, #95d5b2); background-attachment: fixed; min-height: 100vh; overflow: auto; position: relative; }
        .glow { position: absolute; border-radius: 50%; filter: blur(80px); opacity: 0.6; z-index: -1; animation: pulseGlow 6s ease-in-out infinite alternate; }
        @keyframes pulseGlow { from { transform: scale(1); opacity: 0.5; } to { transform: scale(1.2); opacity: 0.8; } }
        .glow1 { width: 300px; height: 300px; background: #b7e4c7; top: 10%; left: 10%; }
        .glow2 { width: 400px; height: 400px; background: #95d5b2; bottom: 10%; right: 10%; }

        .header { background: rgba(255,255,255,0.97); padding: 12px 18px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 6px 18px rgba(0,0,0,0.06); border-bottom: 3px solid #e6f3ea; z-index: 100; gap:12px; border-radius:12px; }
        .counter-btn { background: linear-gradient(135deg,#2f7a4d,#145a32); color: white; padding: 10px 20px; border-radius: 20px; font-weight: 800; font-size: 16px; cursor:pointer; transition: transform .15s ease, box-shadow .15s ease; border: none; }
        .counter-btn:hover { transform: translateY(-3px); box-shadow: 0 10px 25px rgba(20,90,50,0.18); }

        .main { display: flex; padding: 20px; gap: 20px; }
        .sidebar { width: 280px; background: rgba(255,255,255,0.9); border-radius: 25px; padding: 25px; box-shadow: 0 8px 25px rgba(0,0,0,0.15); backdrop-filter: blur(10px); overflow-y: auto; }
        .content-area { flex: 1; background: rgba(255,255,255,0.85); border-radius: 25px; padding: 20px; box-shadow: 0 8px 25px rgba(0,0,0,0.15); overflow-y: auto; }

        /* small cell helper preserved */
        .small-cell { max-width:160px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    </style>
</head>
<body class="p-3">
<div class="glow glow1"></div>
<div class="glow glow2"></div>
<div class="container-fluid">
    <div class="header">
        <div class="header-left" style="display:flex;align-items:center;gap:12px;">
            <button id="backBtn" class="counter-btn" title="Back to staff" style="padding:8px 12px;font-size:14px;" onclick="location.href='../staff_dashboard.php?view=main'">Inventory</button>
            <div style="font-weight:800;font-size:18px;color:#145a32;">Inventory</div>
        </div>
        <div class="header-right">
            <button id="addStockBtn" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addStockModal">Add Stock</button>
        </div>
    </div>

    <ul class="nav nav-tabs" id="inventoryTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link active" id="stocks-tab" data-bs-toggle="tab" data-bs-target="#stocks" type="button" role="tab">Stocks</button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link" id="in-tab" data-bs-toggle="tab" data-bs-target="#in_today" type="button" role="tab">In (Today)</button>
        </li>
        <!-- Out (Today) tab removed per request -->
    </ul>
    <div class="tab-content pt-3">
        <div class="tab-pane fade show active" id="stocks" role="tabpanel">
            <div class="mb-3">
                <div class="row">
                    <div class="col-md-4">
                        <div class="input-group">
                            <span class="input-group-text"><i class="bi bi-search"></i>🔍</span>
                            <input type="text" id="ingredientSearch" class="form-control" placeholder="Search ingredient name...">
                        </div>
                    </div>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-bordered table-sm">
                    <thead class="table-light"><tr>
                        <th>ID</th>
                        <th>Ingredient Name</th>
                        <th>Category</th>
                        <th>Batch</th>
                        <th>Quantity</th>
                        <th>Total</th>
                        <th>Price/Unit</th>
                        <th>Total</th>
                        <th>Date Received</th>
                        <th>Expiry</th>
                        <th>Status</th>
                        <th>Out</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($all_stocks as $row): ?>
                        <tr>
                            <td><?php echo $row['id']; ?></td>
                            <td class="small-cell"><?php echo htmlspecialchars($row['ingredient_name'] ?? ''); ?></td>
                            <td><?php echo htmlspecialchars($row['category'] ?? ''); ?></td>
                            <td><?php echo htmlspecialchars($row['batch_number'] ?? ''); ?></td>
                            <td><?php echo htmlspecialchars($row['quantity_purchased'] ?? ''); ?></td>
                            <td>
                                <?php if (!empty($row['quantity_pieces'])): ?>
                                    <?php echo htmlspecialchars($row['quantity_pieces'] . ($row['unit'] ? ' ' . $row['unit'] : '')); ?>
                                <?php else: ?>
                                    <?php echo htmlspecialchars($row['unit'] ?? ''); ?>
                                <?php endif; ?>
                            </td>
                            <td><?php echo $row['price_per_unit'] !== null ? number_format($row['price_per_unit'],2) : ''; ?></td>
                            <td><?php echo $row['total_cost'] !== null ? number_format($row['total_cost'],2) : ''; ?></td>
                            <td><?php echo $row['date_received']; ?></td>
                            <td><?php echo $row['expiry_date']; ?></td>
                            <td><?php echo htmlspecialchars($row['status'] ?? ''); ?></td>
                            <td>
                                <?php if ($row['is_out']): ?>
                                    <form method="post" style="display:inline;">
                                        <input type="hidden" name="action" value="mark_in">
                                        <input type="hidden" name="id" value="<?php echo $row['id']; ?>">
                                        <button class="btn btn-sm btn-success">Mark In</button>
                                    </form>
                                <?php else: ?>
                                    <form method="post" style="display:inline;">
                                        <input type="hidden" name="action" value="mark_out">
                                        <input type="hidden" name="id" value="<?php echo $row['id']; ?>">
                                        <button class="btn btn-sm btn-danger">Mark Out</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="tab-pane fade" id="in_today" role="tabpanel">
            <h6 class="mb-3">Deliveries received today (<?php echo $today; ?>)</h6>
            <div class="mb-3">
                <div class="row">
                    <div class="col-md-4">
                        <div class="input-group">
                            <span class="input-group-text">🔍</span>
                            <input type="text" id="inTodaySearch" class="form-control" placeholder="Search ingredient name...">
                        </div>
                    </div>
                </div>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered" id="inTodayTable">
                    <thead class="table-light"><tr><th>ID</th><th>Ingredient Name</th><th>Batch</th><th>Quantity</th><th>Total Cost</th><th>Expiry</th></tr></thead>
                    <tbody>
                    <?php foreach ($in_today_rows as $r): ?>
                        <tr>
                            <td><?php echo $r['id']; ?></td>
                            <td><?php echo htmlspecialchars($r['ingredient_name'] ?? ''); ?></td>
                            <td><?php echo htmlspecialchars($r['batch_number'] ?? ''); ?></td>
                            <td><?php echo !empty($r['quantity_pieces']) ? htmlspecialchars($r['quantity_pieces'] . ($r['unit'] ? ' ' . $r['unit'] : '')) : htmlspecialchars($r['unit'] ?? ''); ?></td>
                            <td><?php echo $r['total_cost'] !== null ? number_format($r['total_cost'],2) : ''; ?></td>
                            <td><?php echo $r['expiry_date']; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Out (Today) content removed per request -->
    </div>
</div>

<!-- Add Stock Modal -->
<div class="modal fade" id="addStockModal" tabindex="-1">
  <div class="modal-dialog modal-lg">
    <div class="modal-content">
      <form method="post" id="addStockForm">
        <input type="hidden" name="action" value="add_stock">
        <div class="modal-header">
          <h5 class="modal-title">Add Stock</h5>
          <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
        </div>
        <div class="modal-body">
          <div class="row g-2">
                        <div class="col-md-6">
                            <label class="form-label">Ingredient Name</label>
                            <input name="ingredient_name" id="ingredient_name" class="form-control" placeholder="e.g. Brown Sugar">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label">Category</label>
                            <select name="category" id="category" class="form-select">
                                <option value="">-- Select Category --</option>
                                <?php foreach($categories_arr as $catName): ?>
                                    <option value="<?php echo htmlspecialchars($catName); ?>"><?php echo htmlspecialchars($catName); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="col-12">
                            <small class="text-muted">Batch number auto-generated.</small>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Quantity Purchased</label>
                            <input name="quantity_purchased" class="form-control" placeholder="e.g. 500g, 10 packs">
                        </div>
                        <div class="col-md-2">
                            <label class="form-label">Per-pack (optional)</label>
                            <input name="quantity_pieces" id="quantity_pieces" class="form-control" placeholder="e.g. 50 or 500g">
                        </div>
                        <div class="col-12">
                            <div class="d-flex align-items-center">
                                <div class="me-2">Preview total:</div>
                                <div id="preview_total" class="badge bg-light text-dark">—</div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label">Unit</label>
                            <div class="input-group">
                                <select id="unit_select" class="form-select">
                                    <option value="pcs">pcs</option>
                                    <option value="g">g</option>
                                    <option value="kg">kg</option>
                                    <option value="ml">ml</option>
                                    <option value="l">l</option>
                                    <option value="pack">pack</option>
                                    <option value="other">Other</option>
                                </select>
                                <input type="text" id="unit_other" class="form-control d-none" placeholder="enter unit">
                            </div>
                            <input type="hidden" name="unit" id="unit_hidden">
                        </div>
            <div class="col-md-4">
              <label class="form-label">Price Per Unit</label>
              <input name="price_per_unit" id="price_per_unit" class="form-control" type="number" step="0.01" min="0">
            </div>
            <div class="col-md-4">
              <label class="form-label">Total Cost</label>
              <input name="total_cost" id="total_cost" class="form-control" type="number" step="0.01" min="0">
            </div>
            <div class="col-md-6">
              <label class="form-label">Date Received</label>
              <input name="date_received" class="form-control" type="date" value="<?php echo $today; ?>">
            </div>
            <div class="col-md-6">
              <label class="form-label">Expiry Date</label>
              <input name="expiry_date" id="expiry_date" class="form-control" type="date">
            </div>
            <div class="col-md-6">
              <label class="form-label">Status</label>
              <select name="status" id="status" class="form-select">
                <option value="Good">Good</option>
                <option value="Near Expiry">Near Expiry</option>
                <option value="Expired">Expired</option>
              </select>
            </div>
          </div>
        </div>
        <div class="modal-footer">
          <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
          <button type="submit" class="btn btn-primary">Save</button>
        </div>
      </form>
    </div>
  </div>
</div>

<script src="../bootstrap5/js/bootstrap.bundle.min.js"></script>
<script>
// Compute total when price or quantity fields change. We cannot reliably parse textual quantities like "500g",
// so we only auto-fill total if price_per_unit and a numeric quantity are provided (simple heuristic).
const priceInput = document.getElementById('price_per_unit');
const totalInput = document.getElementById('total_cost');
const qtyInput = document.querySelector('input[name="quantity_purchased"]');
const ingredientNameInput = document.getElementById('ingredient_name');

function tryComputeTotal(){
    const price = parseFloat(priceInput.value);
    const qtyRaw = qtyInput.value.trim();
    // attempt to extract leading number from qty
    const m = qtyRaw.match(/([0-9]+(\.[0-9]+)?)/);
    if (!isNaN(price) && m){
        const qty = parseFloat(m[1]);
        totalInput.value = (price * qty).toFixed(2);
    }
}

priceInput?.addEventListener('input', tryComputeTotal);
qtyInput?.addEventListener('input', tryComputeTotal);

// ------ Interactive preview for per-pack totals ------
const perPackInput = document.getElementById('quantity_pieces');
const previewBadge = document.getElementById('preview_total');
const unitSelect = document.getElementById('unit_select');
const unitOther = document.getElementById('unit_other');
const unitHidden = document.getElementById('unit_hidden');

function normalizeUnit(u){
    if (!u) return '';
    u = u.toLowerCase().trim();
    const map = {pc:'pcs', pcs:'pcs', piece:'pcs', pieces:'pcs', g:'g', gram:'g', grams:'g', kg:'kg', ml:'ml', l:'l', litre:'l', liter:'l', pack:'pack'};
    return map[u] || u;
}

function computePreview(){
    const qtyRaw = (qtyInput?.value || '').trim();
    const perRaw = (perPackInput?.value || '').trim();
    let preview = '—';
    let unitVal = unitSelect?.value || '';
    if (unitVal === 'other') unitVal = (unitOther?.value || '').trim();
    unitVal = normalizeUnit(unitVal);

    // try extract count from quantity_purchased
    let count = null;
    if (qtyRaw){
        const m = qtyRaw.match(/^\s*([0-9]+(?:\.[0-9]+)?)/);
        if (m) count = parseFloat(m[1]);
    }

    if (count !== null && perRaw){
        // extract numeric and optional unit from perRaw
        const m2 = perRaw.match(/^\s*([0-9]+(?:\.[0-9]+)?)\s*([A-Za-z%]*)/);
        if (m2){
            const per = parseFloat(m2[1]);
            const perUnit = m2[2] ? normalizeUnit(m2[2]) : '';
            const finalUnit = perUnit || unitVal || '';
            if (!isNaN(per) && per > 0){
                // if finalUnit is weight-like, show weight total; else show piece count
                const weightUnits = ['g','kg','ml','l'];
                if (weightUnits.indexOf(finalUnit) !== -1){
                    preview = (count * per) + (finalUnit ? ' ' + finalUnit : '');
                } else {
                    preview = (Math.round(count * per)) + (finalUnit ? ' ' + finalUnit : '');
                }
                unitHidden.value = finalUnit;
            }
        }
    } else if (perRaw && !isNaN(parseFloat(perRaw))){
        // only per-pack given, show as-is
        const per = parseFloat(perRaw);
        preview = per + (unitVal ? ' ' + unitVal : '');
        unitHidden.value = unitVal;
    } else {
        unitHidden.value = unitVal || '';
    }

    if (previewBadge) previewBadge.textContent = preview;
}

// show/hide other unit input
unitSelect?.addEventListener('change', ()=>{
    if (!unitOther || !unitSelect) return;
    if (unitSelect.value === 'other'){
        unitOther.classList.remove('d-none');
        unitOther.focus();
    } else {
        unitOther.classList.add('d-none');
        unitOther.value = '';
    }
    computePreview();
});
perPackInput?.addEventListener('input', computePreview);
qtyInput?.addEventListener('input', computePreview);
unitOther?.addEventListener('input', computePreview);

// initialize preview on modal show
const addStockModal = document.getElementById('addStockModal');
if (addStockModal){
    addStockModal.addEventListener('shown.bs.modal', ()=>{
        computePreview();
    });
}

// Show Add Stock button only when Stocks tab is active
const addStockBtn = document.getElementById('addStockBtn');
function updateAddStockVisibility(targetId){
    if (!addStockBtn) return;
    // show only when Stocks tab (#stocks) is active
    if (targetId === '#stocks') addStockBtn.style.display = '';
    else addStockBtn.style.display = 'none';
}

// attach event listeners to tab buttons
document.querySelectorAll('#inventoryTabs button[data-bs-toggle="tab"]').forEach(btn=>{
    btn.addEventListener('shown.bs.tab', (e)=>{
        const t = e.target.getAttribute('data-bs-target');
        updateAddStockVisibility(t);
    });
});

// initial visibility based on currently active tab
(function(){
    const activeBtn = document.querySelector('#inventoryTabs button.nav-link.active');
    const t = activeBtn ? activeBtn.getAttribute('data-bs-target') : '#stocks';
    updateAddStockVisibility(t);
})();

// Clear form fields when modal is hidden (so after save + redirect fields are cleared)
const addStockForm = document.getElementById('addStockForm');
if (addStockForm && addStockModal) {
    // disable submit on submit to avoid double-submit
    addStockForm.addEventListener('submit', ()=>{
        const sub = addStockForm.querySelector('button[type="submit"]');
        if (sub) sub.setAttribute('disabled','disabled');
    });

    addStockModal.addEventListener('hidden.bs.modal', ()=>{
        try {
            addStockForm.reset();
            if (unitHidden) unitHidden.value = '';
            if (unitSelect) unitSelect.value = 'pcs';
            if (unitOther) { unitOther.classList.add('d-none'); unitOther.value = ''; }
            if (previewBadge) previewBadge.textContent = '—';
            const sub = addStockForm.querySelector('button[type="submit"]');
            if (sub) sub.removeAttribute('disabled');
        } catch (e) {
            // ignore
        }
    });
}

// Auto-preview ingredient_id slug as user types the ingredient name.
function makeSlug(text){
    return text.trim().replace(/[^A-Za-z0-9]+/g, '-').replace(/(^-|-$)/g,'').toUpperCase();
}
// Ingredient ID is generated on save from the Ingredient Name; no preview field shown.

// Auto compute status based on expiry date
const expiryInput = document.getElementById('expiry_date');
const statusInput = document.getElementById('status');
expiryInput?.addEventListener('change', ()=>{
    if (!expiryInput.value) return;
    const exp = new Date(expiryInput.value);
    const now = new Date();
    const diffDays = Math.ceil((exp - now) / (1000*60*60*24));
    if (diffDays < 0) statusInput.value = 'Expired';
    else if (diffDays <= 7) statusInput.value = 'Near Expiry';
    else statusInput.value = 'Good';
});

// Search functionality for ingredient name (Stocks tab)
const ingredientSearchInput = document.getElementById('ingredientSearch');
if (ingredientSearchInput) {
    ingredientSearchInput.addEventListener('input', function() {
        const searchTerm = this.value.toLowerCase().trim();
        const stocksTable = document.querySelector('#stocks .table-responsive table');
        
        if (stocksTable) {
            const rows = stocksTable.querySelectorAll('tbody tr');
            
            rows.forEach(row => {
                const ingredientCell = row.cells[1]; // Ingredient Name is in the 2nd column (index 1)
                if (ingredientCell) {
                    const ingredientName = ingredientCell.textContent.toLowerCase().trim();
                    
                    if (searchTerm === '' || ingredientName.includes(searchTerm)) {
                        row.style.display = '';
                    } else {
                        row.style.display = 'none';
                    }
                }
            });
        }
    });
}

// Search functionality for In (Today) tab
const inTodaySearchInput = document.getElementById('inTodaySearch');
if (inTodaySearchInput) {
    inTodaySearchInput.addEventListener('input', function() {
        const searchTerm = this.value.toLowerCase().trim();
        const inTable = document.getElementById('inTodayTable');
        if (!inTable) return;
        const rows = inTable.querySelectorAll('tbody tr');
        rows.forEach(row => {
            const ingredientCell = row.cells[1]; // Ingredient Name column
            if (ingredientCell) {
                const ingredientName = ingredientCell.textContent.toLowerCase().trim();
                if (searchTerm === '' || ingredientName.includes(searchTerm)) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            }
        });
    });
}
</script>
</body>
</html>
