<?php
// Use staff-specific session namespace so Staff session is separate from Owner
session_name('STAFF_SESS');
session_start();
// Prevent PHP warnings/notices from breaking JSON responses
@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
// Start output buffering so we can clean any accidental output before sending JSON
if (!ob_get_level()) ob_start();
if (!isset($_SESSION['id'])) {
    header("Location: ../login.php");
    exit();
}
$staff_name = isset($_SESSION['username']) ? $_SESSION['username'] : '';

include '../db_connect.php';
$uploadsDir = dirname(__DIR__) . '/uploads/';
$uploadsWeb = '/cafe/uploads/';

/**
 * Check if an ingredient has sufficient stock
 * @param mysqli $conn Database connection
 * @param string $ingredientName Ingredient name to check
 * @param float $requiredQty Required quantity
 * @return bool True if sufficient stock available
 */
function hasIngredientsAvailable($conn, $ingredientName, $requiredQty = 1) {
    // More robust parsing: pull rows and parse numeric portion of `quantity_pieces`
    $total = 0.0;

    // 1) Sum available pieces from stocks_ordered (batches marked Received)
    $stmt = $conn->prepare("SELECT quantity_pieces FROM stocks_ordered WHERE ingredient_name = ? AND status = 'Received' AND quantity_pieces IS NOT NULL");
    if ($stmt) {
        $stmt->bind_param('s', $ingredientName);
        if ($stmt->execute()) {
            $result = $stmt->get_result();
            while ($r = $result->fetch_assoc()) {
                $qp = trim($r['quantity_pieces'] ?? '');
                $num = preg_replace('/[^0-9.\-]/', '', $qp);
                if ($num === '' || $num === '.' || $num === '-') continue;
                $total += floatval($num);
            }
        }
        $stmt->close();
    }

    // 2) Also include any available quantity from `stocks` table (legacy/alternate storage)
    if ($total < floatval($requiredQty)) {
        $s2 = $conn->prepare("SELECT quantity_pieces, quantity_purchased FROM stocks WHERE TRIM(LOWER(ingredient_name)) = TRIM(LOWER(?)) AND (is_out = 0 OR is_out IS NULL)");
        if ($s2) {
            $s2->bind_param('s', $ingredientName);
            if ($s2->execute()) {
                $res2 = $s2->get_result();
                while ($r2 = $res2->fetch_assoc()) {
                    $qp2 = trim($r2['quantity_pieces'] ?? '');
                    if ($qp2 !== '') {
                        $num2 = preg_replace('/[^0-9.\-]/', '', $qp2);
                        if (!($num2 === '' || $num2 === '.' || $num2 === '-')) $total += floatval($num2);
                    } else {
                        $qpurch = trim($r2['quantity_purchased'] ?? '');
                        if ($qpurch !== '') {
                            if (preg_match('/^\s*([0-9]+(?:\.[0-9]+)?)/', $qpurch, $m)) {
                                $total += floatval($m[1]);
                            }
                        }
                    }
                }
            }
            $s2->close();
        }
    }

    // If nothing found, return false (not available)
    return $total >= floatval($requiredQty);
}

/**
 * Check if a menu item with specific size has all ingredients available
 * @param mysqli $conn Database connection
 * @param int $itemId Menu item ID
 * @param string $size Size variant (R, L, etc.)
 * @param bool $checkBaseOnly If true, only check base ingredients (not flavor powders)
 * @return array Array of missing ingredients
 */
function checkItemAvailability($conn, $itemId, $size = 'R', $checkBaseOnly = false) {
    $missingIngredients = [];
    // List of flavor powder ingredients to skip when checking base availability
    // Include common label variants (with and without the word "Powder") so PLATTERS
    // flavor rows are treated as flavor-only and won't mark the whole item unavailable.
        $flavorPowders = ['Cheese Powder', 'Sour & Cream Powder', 'BBQ Powder', 'Butter Cheese Powder', 'Honey Butter Powder'];
        // Include common label variants (with and without the word "Powder") so PLATTERS
        // flavor rows are treated as flavor-only and won't mark the whole item unavailable.
        $flavorPowders = [
            'Cheese Powder', 'Cheese',
            'Sour & Cream Powder', 'Sour & Cream',
            'BBQ Powder', 'BBQ',
            'Butter Cheese Powder', 'Butter Cheese',
            'Honey Butter Powder', 'Honey Butter'
        ];

    // Fetch all ingredient rows for this item, then filter in PHP with normalized size matching.
    $stmt = $conn->prepare("SELECT ingredient_name, quantity_per_serving, unit, size FROM MenuItemIngredients WHERE item_id = ? ORDER BY id ASC");
    if (!$stmt) return $missingIngredients;
    $stmt->bind_param('i', $itemId);
    if (!$stmt->execute()) {
        $stmt->close();
        return $missingIngredients;
    }

    $result = $stmt->get_result();
    // If there are no ingredient rows for this item at all, treat as not available
    if ($result && $result->num_rows === 0) {
        $stmt->close();
        return ['__no_ingredients__'];
    }

    // Normalize requested size for comparison
    $req = trim((string)$size);
    $temp = isset($_GET['temp']) ? trim((string)$_GET['temp']) : '';
    $normalizedReq = null;
    if ($req === 'R') $normalizedReq = 'regular';
    elseif ($req === 'L') $normalizedReq = 'large';
    elseif (preg_match('/^[0-9]+$/', $req)) $normalizedReq = $req; // numeric pcs
    else $normalizedReq = strtolower($req);

    while ($ingredient = $result->fetch_assoc()) {
        $ingredientName = trim($ingredient['ingredient_name']);

        // Skip flavor powders if we're only checking base ingredients
        if ($checkBaseOnly && in_array($ingredientName, $flavorPowders)) {
            continue;
        }

        $rowSizeRaw = trim((string)($ingredient['size'] ?? ''));
        $includeRow = false;

        if ($rowSizeRaw === '' || strtolower($rowSizeRaw) === 'null') {
            // size not specified on ingredient row -> applies to all sizes
            $includeRow = true;
        } else {
            // Normalize both row size and requested size for comparison
            // Extract numeric part (e.g., '2pcs' -> '2')
            $rowNumeric = preg_replace('/[^0-9]/', '', $rowSizeRaw);
            if ($rowNumeric !== '') {
                if ($normalizedReq === $rowNumeric) $includeRow = true;
            } else {
                // Non-numeric sizes: compare known aliases (regular/large) or direct match
                $rowLower = strtolower($rowSizeRaw);
                if ($normalizedReq === 'regular' && (in_array($rowLower, ['r','reg','regular']))) $includeRow = true;
                elseif ($normalizedReq === 'large' && (in_array($rowLower, ['l','lg','large']))) $includeRow = true;
                elseif ($normalizedReq === $rowLower) $includeRow = true;
            }
        }

        if (!$includeRow) continue; // skip ingredient rows that don't apply to requested size

        $qtyNeeded = floatval($ingredient['quantity_per_serving']);

        if (!hasIngredientsAvailable($conn, $ingredientName, $qtyNeeded)) {
            $missingIngredients[] = $ingredientName;
        }
    }

    $stmt->close();
    return $missingIngredients;
}

/**
 * Deduct stock for confirmed order items
 * @param mysqli $conn Database connection
 * @param array $items Order items to process
 */
function consumeStockForIngredient($conn, $ingredientName, $totalDeduction) {
    $remainingDeduction = floatval($totalDeduction);
    $deducted = 0.0;

    // Only consider batches that are currently marked as Received (available for consumption).
    // Fetch quantity_pieces as-is and parse numerics in PHP because the column may contain text like "5 pcs".
    $stockStmt = $conn->prepare("SELECT id, quantity_pieces, status, batch_number FROM stocks_ordered WHERE ingredient_name = ? AND (status = 'Received') ORDER BY created_at ASC");
    if (!$stockStmt) {
        error_log("consumeStockForIngredient: failed to prepare stock query: " . $conn->error);
        return 0.0;
    }

    $stockStmt->bind_param('s', $ingredientName);
    if (!$stockStmt->execute()) {
        error_log("consumeStockForIngredient: failed to execute stock query: " . $stockStmt->error);
        $stockStmt->close();
        return 0.0;
    }

    $stockResult = $stockStmt->get_result();

    while (($stock = $stockResult->fetch_assoc()) && $remainingDeduction > 0) {
        $stockId = intval($stock['id']);
        $rawQty = isset($stock['quantity_pieces']) ? $stock['quantity_pieces'] : '';
        $qtyNumeric = preg_replace('/[^0-9\.\-]/', '', (string)$rawQty);
        $currentStock = ($qtyNumeric === '' ? 0.0 : floatval($qtyNumeric));

        if ($currentStock <= 0) {
            error_log("consumeStockForIngredient: skipping stock id {$stockId} with non-positive qty ('{$rawQty}')");
            continue;
        }

        if ($currentStock >= $remainingDeduction) {
            $newStock = $currentStock - $remainingDeduction;
            $updateStmt = $conn->prepare("UPDATE stocks_ordered SET quantity_pieces = ? WHERE id = ?");
            if ($updateStmt) {
                $newStockStr = strval($newStock);
                $updateStmt->bind_param('si', $newStockStr, $stockId);
                $updateStmt->execute();
                $updateStmt->close();
            }

            $deducted += ($remainingDeduction);
            $remainingDeduction = 0;

            if ($newStock <= 0) {
                $markConsumed = $conn->prepare("UPDATE stocks_ordered SET status = 'Consumed' WHERE id = ?");
                if ($markConsumed) { $markConsumed->bind_param('i', $stockId); $markConsumed->execute(); $markConsumed->close(); }

                $promote = $conn->prepare("SELECT id, batch_number FROM stocks_ordered WHERE ingredient_name = ? AND id != ? AND (status IS NULL OR status != 'Received') ORDER BY CAST(batch_number AS UNSIGNED) ASC, created_at ASC LIMIT 1");
                if ($promote) {
                    $promote->bind_param('si', $ingredientName, $stockId);
                    if ($promote->execute()) {
                        $pr = $promote->get_result();
                        if ($next = $pr->fetch_assoc()) {
                            $nextId = intval($next['id']);
                            $setRec = $conn->prepare("UPDATE stocks_ordered SET status = 'Received' WHERE id = ?");
                            if ($setRec) { $setRec->bind_param('i', $nextId); $setRec->execute(); $setRec->close(); }
                        }
                        $pr->close();
                    }
                    $promote->close();
                }
            } else {
                $ensureRec = $conn->prepare("UPDATE stocks_ordered SET status = 'Received' WHERE id = ? AND (status IS NULL OR status != 'Received')");
                if ($ensureRec) { $ensureRec->bind_param('i', $stockId); $ensureRec->execute(); $ensureRec->close(); }
            }

        } else {
            // use all of this batch
            $remainingDeduction -= $currentStock;
            $deducted += $currentStock;

            $updateStmt = $conn->prepare("UPDATE stocks_ordered SET quantity_pieces = '0' WHERE id = ?");
            if ($updateStmt) { $updateStmt->bind_param('i', $stockId); $updateStmt->execute(); $updateStmt->close(); }

            $markConsumed = $conn->prepare("UPDATE stocks_ordered SET status = 'Consumed' WHERE id = ?");
            if ($markConsumed) { $markConsumed->bind_param('i', $stockId); $markConsumed->execute(); $markConsumed->close(); }

            $promote = $conn->prepare("SELECT id, batch_number FROM stocks_ordered WHERE ingredient_name = ? AND id != ? AND (status IS NULL OR status != 'Received') ORDER BY CAST(batch_number AS UNSIGNED) ASC, created_at ASC LIMIT 1");
            if ($promote) {
                $promote->bind_param('si', $ingredientName, $stockId);
                if ($promote->execute()) {
                    $pr = $promote->get_result();
                    if ($next = $pr->fetch_assoc()) {
                        $nextId = intval($next['id']);
                        $setRec = $conn->prepare("UPDATE stocks_ordered SET status = 'Received' WHERE id = ?");
                        if ($setRec) { $setRec->bind_param('i', $nextId); $setRec->execute(); $setRec->close(); }
                    }
                    $pr->close();
                }
                $promote->close();
            }
        }
    }

    $stockStmt->close();
    return $deducted;
}

function deductStockForOrder($conn, $items) {
    error_log("=== STARTING STOCK DEDUCTION ===");
    
    foreach ($items as $item) {
        $itemId = isset($item['id']) ? intval($item['id']) : 0;
        $itemName = $conn->real_escape_string($item['name'] ?? '');
        $qty = intval($item['qty'] ?? 1);
        $size = $conn->real_escape_string($item['size'] ?? '');
        
        error_log("Processing item: ID={$itemId}, Name='{$itemName}', Qty={$qty}, Size='{$size}'");
        
        if ($itemId <= 0) {
            error_log("Skipping item with invalid ID: {$itemId}");
            continue; // Skip items without valid ID
        }
        
        // Get ingredients for this menu item based on size
        // Handle size matching: R = Regular, L = Large
        $sizeQuery = $size;
        if ($size === 'R') {
            $sizeQuery = 'regular'; // Try 'regular' first, then 'R'
        } elseif ($size === 'L') {
            $sizeQuery = 'large'; // Try 'large' first, then 'L'
        }
        
        // First try with exact size match, then fallback to lowercase, then any size for Regular
        $ingredientStmt = $conn->prepare("SELECT ingredient_name, quantity_per_serving, unit, size FROM MenuItemIngredients WHERE item_id = ? AND (size = ? OR size = ? OR (size IS NULL OR size = '') AND ? IN ('R', 'regular')) ORDER BY id ASC");
        if (!$ingredientStmt) {
            throw new Exception("Failed to prepare ingredient query: " . $conn->error);
        }
        
        $ingredientStmt->bind_param('isss', $itemId, $size, $sizeQuery, $size);
        if (!$ingredientStmt->execute()) {
            throw new Exception("Failed to execute ingredient query: " . $ingredientStmt->error);
        }
        
        $ingredientResult = $ingredientStmt->get_result();
        $ingredientCount = $ingredientResult->num_rows;
        error_log("Found {$ingredientCount} ingredients for item ID {$itemId}");
        
        // Aggregate deductions per ingredient for this item (recipe + addons)
        $toDeduct = [];
        // Aggregate deductions per ingredient for this item (recipe + addons)
        $toDeduct = [];
        while ($ingredient = $ingredientResult->fetch_assoc()) {
            $ingredientName = trim($ingredient['ingredient_name']);
            $quantityPerServing = floatval($ingredient['quantity_per_serving']);
            $unit = trim($ingredient['unit'] ?? '');
            $ingredientSize = trim($ingredient['size'] ?? '');

            error_log("Ingredient found: '{$ingredientName}', QtyPerServing: {$quantityPerServing}, Unit: '{$unit}', Size: '{$ingredientSize}'");

            if (empty($ingredientName) || $quantityPerServing <= 0) {
                error_log("Skipping invalid ingredient: name='{$ingredientName}', qty={$quantityPerServing}");
                continue; // Skip invalid ingredients
            }

            // If this item was ordered Hot (temperature), and this ingredient is a size-specific cup,
            // map it to the generic Coffee Cup so Hot orders consume Coffee Cup inventory.
            $itemTemp = isset($item['temp']) ? trim((string)$item['temp']) : '';
            if (strtoupper($itemTemp) === 'HOT') {
                $inameLower = strtolower($ingredientName);
                if (strpos($inameLower, 'cup') !== false && (strpos($inameLower, 'regular') !== false || strpos($inameLower, 'large') !== false)) {
                    $ingredientName = 'Coffee Cup';
                }
            }

            // Sum up needed amount for this item (per-serving * qty)
            $needed = $quantityPerServing * $qty;
            if (!isset($toDeduct[$ingredientName])) $toDeduct[$ingredientName] = 0.0;
            $toDeduct[$ingredientName] += $needed;
            error_log("Queued deduction: Item '{$itemName}' - Ingredient '{$ingredientName}': {$quantityPerServing} x {$qty} = {$needed} {$unit}");
        }

        $ingredientStmt->close();

        // Process addons for this item (if any) - map known addon IDs to ingredient names/qty
        if (!empty($item['addons']) && is_array($item['addons'])) {
            // mapping: addon_id => ['ingredient' => name, 'qty' => per-serving amount]
            $addonMap = [
                // Pearls, Nata, Strawberry popping bobba, Coffee jelly -> 5 g each
                'pearls' => ['ingredient' => 'Pearls', 'qty' => 5, 'unit' => 'g'],
                'nata' => ['ingredient' => 'Nata', 'qty' => 5, 'unit' => 'g'],
                'strawberry_pop' => ['ingredient' => 'Strawberry Popping Bobba', 'qty' => 5, 'unit' => 'g'],
                'coffee_jelly' => ['ingredient' => 'Coffee Jelly', 'qty' => 5, 'unit' => 'g'],
                // Crushed Oreo, Cream Cheese, Extra Matcha, Extra Coffee -> 3 ml each
                'crushed_oreo' => ['ingredient' => 'Crushed Oreo', 'qty' => 3, 'unit' => 'ml'],
                'cream_cheese' => ['ingredient' => 'Cream Cheese', 'qty' => 3, 'unit' => 'ml'],
                'extra_matcha' => ['ingredient' => 'Matcha Powder', 'qty' => 3, 'unit' => 'ml'],
                'extra_coffee' => ['ingredient' => 'Coffee Shot', 'qty' => 3, 'unit' => 'ml'],
                // keep garlic sauce and other legacy mappings
                'extra_garlic_sauce' => ['ingredient' => 'Garlic Sauce', 'qty' => 2, 'unit' => 'g'],
                'extra_garlic' => ['ingredient' => 'Garlic Sauce', 'qty' => 2, 'unit' => 'g'],
                'extra_garlic_sauce_id' => ['ingredient' => 'Garlic Sauce', 'qty' => 2, 'unit' => 'g'],
                // Also accept human-friendly label variants (spaces/case)
                'extra garlic sauce' => ['ingredient' => 'Garlic Sauce', 'qty' => 2, 'unit' => 'g'],
                'Extra Garlic Sauce' => ['ingredient' => 'Garlic Sauce', 'qty' => 2, 'unit' => 'g']
            ];

            foreach ($item['addons'] as $ad) {
                // addon may be an id string or an associative array
                $adId = is_array($ad) ? ($ad['id'] ?? $ad['key'] ?? '') : $ad;
                $adId = trim((string)$adId);
                if ($adId === '') continue;

                // Normalize: allow addon labels (e.g., 'Pearls') or ids ('pearls')
                $lookupKey = $adId;
                if (!isset($addonMap[$lookupKey])) {
                    // try lowercase key
                    $lk = strtolower($lookupKey);
                    if (isset($addonMap[$lk])) $lookupKey = $lk;
                    else {
                        // try to match by ingredient name (case-insensitive)
                        $found = false;
                        foreach ($addonMap as $k => $m) {
                            if (isset($m['ingredient']) && strcasecmp(trim($m['ingredient']), trim($adId)) === 0) {
                                $lookupKey = $k;
                                $found = true;
                                break;
                            }
                        }
                        if (!$found) {
                            // try match by label with words stripped
                            $cleanAd = strtolower(preg_replace('/[^a-z0-9]/', '', $adId));
                            foreach ($addonMap as $k => $m) {
                                $cleanK = strtolower(preg_replace('/[^a-z0-9]/', '', $k));
                                $cleanIng = strtolower(preg_replace('/[^a-z0-9]/', '', $m['ingredient'] ?? ''));
                                if ($cleanAd === $cleanK || $cleanAd === $cleanIng) { $lookupKey = $k; $found = true; break; }
                            }
                        }
                        if (!$found && !isset($addonMap[$lookupKey])) {
                            // unknown addon label/id - skip safely
                            continue;
                        }
                    }
                }

                $map = $addonMap[$lookupKey];
                $ingredientName = trim($map['ingredient']);
                $perServing = floatval($map['qty']);
                $needed = $perServing * $qty; // multiply by item qty

                if (!isset($toDeduct[$ingredientName])) $toDeduct[$ingredientName] = 0.0;
                $toDeduct[$ingredientName] += $needed;
                error_log("Queued addon deduction: Item '{$itemName}' - Addon '{$adId}' -> Ingredient '{$ingredientName}': {$perServing} x {$qty} = {$needed} {$map['unit']}");
            }
        }

        // Now consume each ingredient once (aggregated amount)
        foreach ($toDeduct as $ingName => $amountNeeded) {
            $deducted = consumeStockForIngredient($conn, $ingName, $amountNeeded);
            if ($deducted < $amountNeeded) {
                error_log("Insufficient stock for ingredient '{$ingName}': needed {$amountNeeded}, could only deduct {$deducted}");
            } else {
                error_log("Successfully deducted {$deducted} of '{$ingName}' for item '{$itemName}'");
            }
        }
    }
}

// Optional: accept order save requests directly on this script
// POST JSON to counter.php?save_order=1 to store order (same behavior as save_order.php)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['save_order'])) {
    header('Content-Type: application/json');
    try {
        $raw = file_get_contents('php://input');
        $data = json_decode($raw, true);
    if (!$data) {
            echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
            exit;
    }

    // Basic validation / extraction
    $items = $data['items'] ?? [];
    $total = isset($data['total']) ? floatval($data['total']) : 0;
    $payment = $conn->real_escape_string($data['payment_method'] ?? '');
    $kiosk = $conn->real_escape_string($data['kiosk_number'] ?? '');
    $source = $conn->real_escape_string($data['source'] ?? 'counter');
    $staff_id = $data['staff_id'] ?? $_SESSION['id'] ?? null;
    $staff_name = $conn->real_escape_string($data['staff_name'] ?? '');
    $timestamp = $conn->real_escape_string($data['timestamp'] ?? date('c'));

    // Generate staff-specific order number
    $today = date('Y-m-d');
    if ($kiosk) {
        $orderNumber = $kiosk;
    } elseif ($staff_id) {
        // Derive the daily counter from the `orders` table (count of today's orders for this staff + 1)
        $countStmt = $conn->prepare("SELECT COUNT(*) AS cnt FROM orders WHERE staff_id = ? AND DATE(created_at) = ?");
        if (!$countStmt) throw new Exception($conn->error);

        $countStmt->bind_param('is', $staff_id, $today);
        if (!$countStmt->execute()) throw new Exception($countStmt->error);

        $countResult = $countStmt->get_result();
        $countRow = $countResult->fetch_assoc();
        $counter = ($countRow && isset($countRow['cnt'])) ? intval($countRow['cnt']) + 1 : 1;
        $countStmt->close();

        // Format order number: DDMMYY-NNN (e.g., 181125-001)
        $dateFormatted = date('dmy'); // DDMMYY
        $orderNumber = $dateFormatted . '-' . str_pad($counter, 3, '0', STR_PAD_LEFT);
    } else {
        $orderNumber = date('Hi') . rand(100,999);
    }

    $conn->begin_transaction();
    try {
        $stmt = $conn->prepare("INSERT INTO orders (order_number, total_amount, payment_method, source, kiosk_number, staff_id, staff_name, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())");
        if (!$stmt) throw new Exception($conn->error);
        $stmt->bind_param('sdsssss', $orderNumber, $total, $payment, $source, $kiosk, $staff_id, $staff_name);
        if (!$stmt->execute()) throw new Exception($stmt->error);
        $orderId = $conn->insert_id;
        $stmt->close();

        $stmtItem = $conn->prepare("INSERT INTO order_items (order_id, item_id, name, qty, size, temp, flavor, addons, unit_price, total_price) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        if (!$stmtItem) throw new Exception($conn->error);

        foreach ($items as $it) {
            $iid = isset($it['id']) && $it['id'] !== null ? intval($it['id']) : 0;
            $name = $conn->real_escape_string($it['name'] ?? '');
            $qty = intval($it['qty'] ?? 1);
            $size = $conn->real_escape_string($it['size'] ?? '');
            $temp = $conn->real_escape_string($it['temp'] ?? '');
            $flavor = $conn->real_escape_string($it['flavor'] ?? '');
            $addons = json_encode($it['addons'] ?? []);
            $unit = floatval($it['unit_price'] ?? 0);
            $tprice = floatval($it['total_price'] ?? ($unit * $qty));
            $stmtItem->bind_param('iisissssdd', $orderId, $iid, $name, $qty, $size, $temp, $flavor, $addons, $unit, $tprice);
            if (!$stmtItem->execute()) throw new Exception($stmtItem->error);
        }
        $stmtItem->close();

        // Ensure a unique order_number by deriving it from the DB-generated insert id.
        // This avoids duplicate numbers when multiple requests run concurrently.
        $dateFormatted = date('dmy');
        $orderNumber = $dateFormatted . '-' . str_pad($orderId, 3, '0', STR_PAD_LEFT);

        // Determine the primary key column name for the `orders` table so we don't reference a non-existent column.
        $updated = false;
        $pkName = null;
        try {
            $pkRes = $conn->query("SHOW KEYS FROM orders WHERE Key_name = 'PRIMARY'");
            if ($pkRes && $pkRes->num_rows > 0) {
                $pkRow = $pkRes->fetch_assoc();
                if (!empty($pkRow['Column_name'])) $pkName = $pkRow['Column_name'];
            }
        } catch (Exception $e) {
            // ignore and fall back
            $pkName = null;
        }

        if ($pkName) {
            // Use the detected primary key name (quote it to be safe)
            $sql = "UPDATE orders SET order_number = ? WHERE `" . str_replace('`','``',$pkName) . "` = ?";
            $updStmt = $conn->prepare($sql);
            if ($updStmt) {
                $updStmt->bind_param('si', $orderNumber, $orderId);
                if ($updStmt->execute() && $updStmt->affected_rows > 0) $updated = true;
                $updStmt->close();
            }
        }

        // Fallbacks if detection failed or update didn't affect rows
        if (!$updated) {
            $tryList = ["id", "order_id"];
            foreach ($tryList as $col) {
                $s = $conn->prepare("UPDATE orders SET order_number = ? WHERE `" . $col . "` = ?");
                if ($s) {
                    $s->bind_param('si', $orderNumber, $orderId);
                    if ($s->execute() && $s->affected_rows > 0) { $updated = true; }
                    $s->close();
                    if ($updated) break;
                }
            }
        }

        // Final fallback: match by staff_id and created_at (narrow recent match)
        if (!$updated) {
            $fallbackStmt = $conn->prepare("UPDATE orders SET order_number = ? WHERE staff_id = ? AND DATE(created_at) = ? ORDER BY created_at DESC LIMIT 1");
            if ($fallbackStmt) {
                $fallbackStmt->bind_param('sis', $orderNumber, $staff_id, $today);
                $fallbackStmt->execute();
                $fallbackStmt->close();
            }
        }

        // Auto-deduct stock for confirmed order
        try {
            deductStockForOrder($conn, $items);
        } catch (Exception $stockErr) {
            // Log the error but don't fail the order - stock deduction is secondary
            error_log('Stock deduction error for order ' . $orderNumber . ': ' . $stockErr->getMessage());
        }

        $conn->commit();

        // Save JSON copy in uploads/orders
        $ordersDir = $uploadsDir . 'orders/';
        if (!is_dir($ordersDir)) @mkdir($ordersDir, 0755, true);
        $fileName = $orderNumber . '.json';
        file_put_contents($ordersDir . $fileName, json_encode($data, JSON_PRETTY_PRINT));

        // Remove the JSON backup after successful DB save so uploads/orders doesn't accumulate
        try {
            $fullPath = $ordersDir . $fileName;
            if (file_exists($fullPath)) {
                @unlink($fullPath);
            }
            // If this order originated from a kiosk JSON file, remove that original file
            // to prevent duplicate processing. The kiosk identifier was provided in $kiosk.
            if (!empty($kiosk)) {
                $origPath = $ordersDir . $kiosk . '.json';
                if (file_exists($origPath)) {
                    @unlink($origPath);
                }
            }
        } catch (Exception $e) {
            // non-fatal: log and continue
            error_log('Unable to remove JSON backup: ' . $e->getMessage());
        }

        echo json_encode(['success' => true, 'order_number' => $orderNumber, 'order_id' => $orderId]);
        exit;

    } catch (Exception $e) {
        $conn->rollback();
        error_log('counter save_order error: ' . $e->getMessage());
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
    } catch (Exception $e) {
        // Catch any exception that occurred before or outside the DB transaction
        error_log('counter save_order outer error: ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        exit;
    }
}

if (isset($_GET['get_order'])) {
    $num = preg_replace('/[^0-9]/', '', $_GET['get_order']);
    $file = $uploadsDir . 'orders/' . $num . '.json';
    if (file_exists($file)) {
        header('Content-Type: application/json');
        echo file_get_contents($file);
    } else {
        http_response_code(404);
        echo json_encode(null);
    }
    exit;
}

// Check base ingredient availability for specific quantity
if (isset($_GET['check_base_availability'])) {
    header('Content-Type: application/json');
    $itemId = intval($_GET['item_id'] ?? 0);
    $size = $_GET['size'] ?? 'R';
    $orderQty = intval($_GET['qty'] ?? 1);
    $temp = isset($_GET['temp']) ? trim((string)$_GET['temp']) : '';
    
    if (!$itemId || $orderQty <= 0) {
        echo json_encode(['available' => true]);
        exit;
    }
    
    // Get base ingredients (excluding flavor powders) for this item+size
    // Include common label variants (with and without the word "Powder") so PLATTERS flavor
    // rows are treated as flavor-only and won't mark the whole item unavailable.
    $flavorPowders = [
        'Cheese Powder', 'Cheese',
        'Sour & Cream Powder', 'Sour & Cream',
        'BBQ Powder', 'BBQ',
        'Butter Cheese Powder', 'Butter Cheese',
        'Honey Butter Powder', 'Honey Butter'
    ];
    
    $stmt = $conn->prepare("SELECT ingredient_name, quantity_per_serving, unit, size FROM MenuItemIngredients WHERE item_id = ? ORDER BY id ASC");
    if (!$stmt) {
        echo json_encode(['available' => false, 'error' => 'DB error']);
        exit;
    }
    
    $stmt->bind_param('i', $itemId);
    $stmt->execute();
    $result = $stmt->get_result();
    
    if ($result->num_rows === 0) {
        $stmt->close();
        echo json_encode(['available' => false, 'reason' => 'No ingredients defined']);
        exit;
    }
    
    // Normalize requested size
    $req = trim((string)$size);
    $normalizedReq = null;
    if ($req === 'R') $normalizedReq = 'regular';
    elseif ($req === 'L') $normalizedReq = 'large';
    elseif (preg_match('/^[0-9]+$/', $req)) $normalizedReq = $req;
    else $normalizedReq = strtolower($req);
    
    $insufficientIngredients = [];
    
    while ($ingredient = $result->fetch_assoc()) {
        $ingredientName = trim($ingredient['ingredient_name']);
        
        // Skip flavor powders (we only check base ingredients here)
        if (in_array($ingredientName, $flavorPowders)) {
            continue;
        }
        
        // Check if this ingredient row applies to requested size
        $rowSizeRaw = trim((string)($ingredient['size'] ?? ''));
        $includeRow = false;
        
        if ($rowSizeRaw === '' || strtolower($rowSizeRaw) === 'null') {
            $includeRow = true;
        } else {
            $rowNumeric = preg_replace('/[^0-9]/', '', $rowSizeRaw);
            if ($rowNumeric !== '') {
                if ($normalizedReq === $rowNumeric) $includeRow = true;
            } else {
                $rowLower = strtolower($rowSizeRaw);
                if ($normalizedReq === 'regular' && (in_array($rowLower, ['r','reg','regular']))) $includeRow = true;
                elseif ($normalizedReq === 'large' && (in_array($rowLower, ['l','lg','large']))) $includeRow = true;
                elseif ($normalizedReq === $rowLower) $includeRow = true;
            }
        }
        
        if (!$includeRow) continue;
        
        $qtyPerServing = floatval($ingredient['quantity_per_serving']);
        $totalNeeded = $qtyPerServing * $orderQty;
        // If this is a Hot temp for Coffee, map size-specific cup ingredient to generic 'Coffee Cup'
        if (strtoupper($temp) === 'HOT') {
            $inameLower = strtolower($ingredientName);
            if (strpos($inameLower, 'cup') !== false && (strpos($inameLower, 'regular') !== false || strpos($inameLower, 'large') !== false)) {
                $ingredientName = 'Coffee Cup';
            }
        }

        // Check if we have enough stock
        if (!hasIngredientsAvailable($conn, $ingredientName, $totalNeeded)) {
            $insufficientIngredients[] = [
                'name' => $ingredientName,
                'needed' => $totalNeeded,
                'per_serving' => $qtyPerServing
            ];
        }
    }
    $stmt->close();
    
    $available = empty($insufficientIngredients);
    echo json_encode([
        'available' => $available,
        'insufficient' => $insufficientIngredients,
        'order_qty' => $orderQty
    ]);
    exit;
}

// Check flavor availability endpoint
if (isset($_GET['check_flavor'])) {
    header('Content-Type: application/json');
    $flavorName = $_GET['flavor'] ?? '';
    $itemId = intval($_GET['item_id'] ?? 0);
    $size = $_GET['size'] ?? 'R';
    $orderQty = intval($_GET['qty'] ?? 1); // How many items being ordered
    
    if (!$flavorName || !$itemId) {
        echo json_encode(['available' => true]);
        exit;
    }
    
    // For Fries flavors, check if the flavor powder ingredient is available
    // Map flavor names to ingredient names
    $flavorMap = [
        'CHEESE' => 'Cheese Powder',
        'SOUR & CREAM' => 'Sour & Cream Powder',
        'BBQ' => 'BBQ Powder',
        'BUTTER CHEESE' => 'Butter Cheese Powder',
        'HONEY BUTTER' => 'Honey Butter Powder'
    ];
    
    $flavorUpper = strtoupper(trim($flavorName));
    
    if (isset($flavorMap[$flavorUpper])) {
        $ingredientName = $flavorMap[$flavorUpper];
        
        // Get quantity needed for this flavor from MenuItemIngredients
        $sizeQuery = $size === 'R' ? 'regular' : ($size === 'L' ? 'large' : $size);
        $stmt = $conn->prepare("SELECT quantity_per_serving FROM MenuItemIngredients WHERE item_id = ? AND ingredient_name = ? AND (size = ? OR size = ? OR (size IS NULL OR size = ''))");
        
        if ($stmt) {
            $stmt->bind_param('isss', $itemId, $ingredientName, $size, $sizeQuery);
            $stmt->execute();
            $result = $stmt->get_result();
            $qtyNeeded = 0;
            
            if ($row = $result->fetch_assoc()) {
                $qtyNeeded = floatval($row['quantity_per_serving']);
            }
            $stmt->close();
            
            // Multiply by order quantity (e.g., 2 x Fries means 2x the powder needed)
            $totalQtyNeeded = $qtyNeeded * $orderQty;
            
            $available = hasIngredientsAvailable($conn, $ingredientName, $totalQtyNeeded);
            echo json_encode(['available' => $available, 'ingredient' => $ingredientName, 'needed' => $qtyNeeded, 'total_needed' => $totalQtyNeeded, 'order_qty' => $orderQty]);
        } else {
            echo json_encode(['available' => true]);
        }
    } else {
        // Flavor not in map, assume available
        echo json_encode(['available' => true]);
    }
    exit;
}

// Check addon availability endpoint
if (isset($_GET['check_addon'])) {
    header('Content-Type: application/json');
    $addonId = trim((string)($_GET['addon_id'] ?? ''));
    $itemId = intval($_GET['item_id'] ?? 0);
    $size = $_GET['size'] ?? 'R';
    $orderQty = intval($_GET['qty'] ?? 1);

    if ($addonId === '') {
        echo json_encode(['available' => true]);
        exit;
    }

    // Map addon ids to ingredient names and per-serving quantity
    $addonMap = [
        // Per-serving quantities: pearls/nata/str_pop/coffee_jelly = 5g
        // crushed_oreo & cream_cheese & extra_matcha & extra_coffee = 3ml
        'pearls' => ['ingredient' => 'Pearls', 'qty' => 5],
        'nata' => ['ingredient' => 'Nata', 'qty' => 5],
        'coffee_jelly' => ['ingredient' => 'Coffee Jelly', 'qty' => 5],
        'strawberry_pop' => ['ingredient' => 'Strawberry Popping Bobba', 'qty' => 5],
        'crushed_oreo' => ['ingredient' => 'Crushed Oreo', 'qty' => 3],
        'cream_cheese' => ['ingredient' => 'Cream Cheese', 'qty' => 3],
        'extra_matcha' => ['ingredient' => 'Matcha Powder', 'qty' => 3],
        'extra_coffee' => ['ingredient' => 'Coffee Shot', 'qty' => 3],
        'oat milk' => ['ingredient' => 'Oat Milk', 'qty' => 1],
        'extra espresso shot' => ['ingredient' => 'Espresso Shot', 'qty' => 1],
        'extra_garlic_sauce' => ['ingredient' => 'Garlic Sauce', 'qty' => 2],
        // allow label variant when frontend sends the human label as addon id
        'extra garlic sauce' => ['ingredient' => 'Garlic Sauce', 'qty' => 2]
    ];

    $key = strtolower($addonId);
    if (!isset($addonMap[$key])) {
        // If we don't have a mapping, assume available to avoid blocking UI for unknown addons
        echo json_encode(['available' => true]);
        exit;
    }

    $map = $addonMap[$key];
    $ingredientName = $map['ingredient'];
    $perServing = floatval($map['qty']);

    $totalNeeded = $perServing * max(1, $orderQty);

    $available = hasIngredientsAvailable($conn, $ingredientName, $totalNeeded);
    echo json_encode(['available' => $available, 'ingredient' => $ingredientName, 'per_serving' => $perServing, 'total_needed' => $totalNeeded, 'order_qty' => $orderQty]);
    exit;
}

// Load categories into an array so we can default to the first one when none is selected
$catRes = $conn->query("SELECT * FROM Category ORDER BY Name");
$categoriesArray = [];
if ($catRes) {
    while ($r = $catRes->fetch_assoc()) {
        $categoriesArray[] = $r;
    }
}
$selected_category = isset($_GET['category_id']) ? intval($_GET['category_id']) : (isset($categoriesArray[0]) ? intval($categoriesArray[0]['CategoryID']) : 2);

$catName = "LEMONADE & FRUIT JUICES";
$catStmt = $conn->prepare("SELECT Name, Type FROM Category WHERE CategoryID = ?");
$catStmt->bind_param("i", $selected_category);
$catStmt->execute();
$catRes = $catStmt->get_result();
$catType = "Drinks";
if ($row = $catRes->fetch_assoc()) {
    $catName = strtoupper($row['Name']);
    $catType = $row['Type'];
}

$itemStmt = $conn->prepare("SELECT * FROM MenuItem WHERE CategoryID = ?");
$itemStmt->bind_param("i", $selected_category);
$itemStmt->execute();
$items = $itemStmt->get_result();

$allMenu = [];
$res = $conn->query("SELECT m.*, c.Name AS CategoryName, c.Type AS CategoryType FROM MenuItem m LEFT JOIN Category c ON m.CategoryID = c.CategoryID ORDER BY m.Name");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $nameKey = strtoupper(trim($r['Name']));
        $img = !empty($r['Image']) ? $uploadsWeb . $r['Image'] : '';
        
        // Check availability for sizes - only check BASE ingredients (not flavor powders)
        // Special-case Cheese Sticks and Hash Brown which use pcs sizes instead of R/L
        $itemId = (int)$r['ItemID'];
        $itemNameUpper = strtoupper(trim($r['Name']));
        if ($itemNameUpper === 'CHEESE STICKS') {
            $missingR = checkItemAvailability($conn, $itemId, '10', true); // 10 pcs
            $missingL = checkItemAvailability($conn, $itemId, '15', true); // 15 pcs
        } elseif ($itemNameUpper === 'HASH BROWN' || $itemNameUpper === 'HASHBROWN') {
            $missingR = checkItemAvailability($conn, $itemId, '2', true); // 2 pcs
            $missingL = checkItemAvailability($conn, $itemId, '3', true); // 3 pcs
        } else {
            $missingR = checkItemAvailability($conn, $itemId, 'R', true); // true = check base only
            $missingL = checkItemAvailability($conn, $itemId, 'L', true);
        }
        
        // Determine overall availability: for Food-type categories and COFFEE treat item as unavailable
        // if any required size is missing ingredients (match SNACKS logic). For other
        // category types, keep previous behaviour (available if at least one size available).
        $catTypeLocal = isset($r['CategoryType']) ? $r['CategoryType'] : '';
        $catNameUpper = isset($r['CategoryName']) ? strtoupper($r['CategoryName']) : '';
        // All categories are now strict: item is unavailable if any required size is missing ingredients
        $isStrictCategory = true;
        $isAvailableFlag = $isStrictCategory ? (empty($missingR) && empty($missingL)) : (empty($missingR) || empty($missingL));

        $allMenu[$nameKey] = [
            'id' => $itemId,
            'name' => $r['Name'],
            'img' => $img,
            'regular' => isset($r['RegularPrice']) ? (float)$r['RegularPrice'] : 0,
            'large' => isset($r['LargePrice']) ? (float)$r['LargePrice'] : 0,
            'price' => isset($r['Price']) ? (float)$r['Price'] : 0,
            'category_name' => isset($r['CategoryName']) ? strtoupper($r['CategoryName']) : '',
            'category_type' => isset($r['CategoryType']) ? $r['CategoryType'] : '',
            'available_r' => empty($missingR),
            'available_l' => empty($missingL),
            'missing_r' => $missingR,
            'missing_l' => $missingL,
            'is_available' => $isAvailableFlag
        ];
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Misty Green Cafe - Staff</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@400;600;800;900&display=swap" rel="stylesheet">
    <style>
        /* Hide scrollbars inside modal content but keep scrolling functional */
        .modal-scroll { overflow: auto; scrollbar-width: none; -ms-overflow-style: none; }
        .modal-scroll::-webkit-scrollbar { width: 0; height: 0; display: none; }
        * { margin:0; padding:0; box-sizing:border-box; }
        body { font-family: 'Poppins', sans-serif; background: linear-gradient(135deg, #d8f3dc, #b7e4c7, #95d5b2); background-attachment: fixed; height: 100vh; overflow: hidden; position: relative; }
        .glow { position: absolute; border-radius: 50%; filter: blur(80px); opacity: 0.6; z-index: -1; animation: pulseGlow 6s ease-in-out infinite alternate; }
        @keyframes pulseGlow { from { transform: scale(1); opacity: 0.5; } to { transform: scale(1.2); opacity: 0.8; } }
        .glow1 { width: 300px; height: 300px; background: #b7e4c7; top: 10%; left: 10%; }
        .glow2 { width: 400px; height: 400px; background: #95d5b2; bottom: 10%; right: 10%; }

        .header { background: rgba(255,255,255,0.97); padding: 12px 18px; display: flex; justify-content: space-between; align-items: center; box-shadow: 0 6px 18px rgba(0,0,0,0.06); border-bottom: 3px solid #e6f3ea; z-index: 100; gap:12px; }
        .counter-btn { background: linear-gradient(135deg,#2f7a4d,#145a32); color: white; padding: 10px 20px; border-radius: 20px; font-weight: 800; font-size: 16px; cursor:pointer; transition: transform .15s ease, box-shadow .15s ease; }
        .counter-btn:hover { transform: translateY(-3px); box-shadow: 0 10px 25px rgba(20,90,50,0.18); }
        .welcome { font-size: 18px; }
        #loadOrderBtn { transition: transform .12s ease; }
        #loadOrderBtn:active { transform: translateY(1px); }
        #logoutBtn { transition: background .12s ease, color .12s ease; }
        #logoutBtn:hover { background:#f9fdf9; }

        .main { display: flex; height: calc(100vh - 90px); padding: 20px; gap: 20px; }
        .sidebar { width: 280px; background: rgba(255,255,255,0.9); border-radius: 25px; padding: 25px; box-shadow: 0 8px 25px rgba(0,0,0,0.15); backdrop-filter: blur(10px); overflow-y: auto; }
        .sidebar h3 { color: #1b5e20; font-size: 16px; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 20px; font-weight: 700; }
        .cat-item { background: rgba(129,199,132,0.12); border: 2px solid transparent; border-radius: 20px; padding: 12px; margin-bottom: 12px; display: flex; align-items: center; gap: 14px; cursor: pointer; transition: 0.22s; min-height: 96px; }
        .cat-item:hover { background: rgba(102,187,106,0.18); transform: translateY(-3px); }
        .cat-item.active { background: linear-gradient(135deg, #81c784, #66bb6a); color: white; box-shadow: 0 6px 18px rgba(102,187,106,0.28); }
        .cat-item img { width: 84px; height: 84px; object-fit: cover; border-radius: 14px; flex: 0 0 84px; }
        .cat-name { font-size: 16px; font-weight: 800; color: #145a32; }

        .content-area { flex: 1; background: rgba(255,255,255,0.85); border-radius: 25px; padding: 30px; box-shadow: 0 8px 25px rgba(0,0,0,0.15); overflow-y: auto; margin-right: 400px; }
        .category-title { font-size: 42px; font-weight: 900; text-align: center; color: #145a32; margin-bottom: 30px; text-shadow: 0 2px 5px rgba(0,0,0,0.1); }

        .items-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(180px, 1fr)); gap: 22px; }
        .item-card-portrait { background: white; border-radius: 24px; overflow: hidden; box-shadow: 0 10px 30px rgba(0,0,0,0.2); cursor: pointer; transition: all 0.3s ease; position: relative; }
        .item-card-portrait:hover { transform: translateY(-12px); box-shadow: 0 25px 50px rgba(102,187,106,0.35); }
        .item-card-portrait.unavailable { opacity: 0.6; cursor: not-allowed; filter: grayscale(50%); }
        .item-card-portrait.unavailable:hover { transform: none; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
        .not-available-badge { 
            position: absolute; 
            top: 10px; 
            right: 10px; 
            background: rgba(220, 53, 69, 0.95); 
            color: white; 
            padding: 4px 10px; 
            border-radius: 12px; 
            font-size: 11px; 
            font-weight: 800; 
            text-transform: uppercase;
            z-index: 10;
            box-shadow: 0 2px 8px rgba(0,0,0,0.3);
        }
        .card-img { height: 160px; overflow: hidden; background: #f5f5f5; display: flex; align-items: center; justify-content: center; }
        .card-img img { width: 100%; height: 100%; object-fit: cover; transition: transform 0.4s ease; background: #e8e8e8; }
        .item-card-portrait:hover .card-img img { transform: scale(1.15); }
        .item-card-portrait.unavailable:hover .card-img img { transform: none; }
        .card-title { padding: 18px 12px; text-align: center; font-weight: 800; font-size: 16px; color: #1b5e20; }

        /* Size option buttons used in item modal (Regular / Large etc.) */
        .size-option {
            display: inline-block;
            padding: 8px 14px;
            border-radius: 10px;
            border: 1px solid #d8d8d8;
            background: #ffffff;
            color: #145a32;
            font-weight: 800;
            font-size: 13px;
            cursor: pointer;
            min-width: 120px;
            text-align: center;
            margin: 6px 6px 6px 0;
            transition: all 140ms ease-in-out;
            box-shadow: 0 4px 10px rgba(0,0,0,0.06);
        }

        .size-option:hover { transform: translateY(-3px); box-shadow: 0 8px 18px rgba(0,0,0,0.08); }
        
        .size-option.unavailable {
            background: #f5f5f5;
            color: #999;
            cursor: not-allowed;
            opacity: 0.6;
            position: relative;
        }
        
        .size-option.unavailable:hover {
            transform: none;
            box-shadow: 0 4px 10px rgba(0,0,0,0.06);
        }
        
        .size-option.unavailable::after {
            content: 'Not Available';
            position: absolute;
            bottom: -20px;
            left: 50%;
            transform: translateX(-50%);
            background: rgba(220, 53, 69, 0.95);
            color: white;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 9px;
            white-space: nowrap;
            opacity: 0;
            pointer-events: none;
            transition: opacity 0.2s;
        }
        
        .size-option.unavailable:hover::after {
            opacity: 1;
        }

        .size-option.selected {
            background: linear-gradient(135deg,#81c784,#66bb6a);
            color: #fff;
            border-color: rgba(102,187,106,0.9);
            box-shadow: 0 10px 30px rgba(102,187,106,0.25);
            transform: translateY(-4px);
        }



        .receipt { 
            position: fixed; 
            right: 20px; 
            top: 110px; 
            width: 380px; 
            height: calc(100vh - 130px); 
            background: linear-gradient(to bottom, #e8e6d9 0%, #d4d2c5 100%);
            border-radius: 25px; 
            padding: 25px; 
            box-shadow: 0 10px 35px rgba(0,0,0,0.3), inset 0 -2px 4px rgba(0,0,0,0.1); 
            backdrop-filter: blur(10px); 
            display: flex; 
            flex-direction: column;
            border: 4px solid #a8a695;
        }
        .receipt h3 { 
            color: #2c3e28; 
            font-size: 22px; 
            font-weight: 900; 
            text-align: center; 
            margin-bottom: 15px;
            text-shadow: 0 1px 2px rgba(255,255,255,0.5);
        }

        /* LCD Display Style */
        .receipt-display {
            background: #1a1a1a;
            border-radius: 12px;
            padding: 12px;
            margin-bottom: 15px;
            box-shadow: inset 0 2px 8px rgba(0,0,0,0.5);
            border: 3px solid #4a4a3f;
        }

        .receipt-display-text {
            font-family: 'Courier New', monospace;
            color: #00ff41;
            font-size: 14px;
            text-align: center;
            letter-spacing: 1px;
            text-shadow: 0 0 8px rgba(0,255,65,0.6);
        }

        .receipt-items { 
            flex: 1; 
            overflow-y: auto; 
            padding: 15px;
            background: rgba(255,255,255,0.9);
            border-radius: 12px;
            margin-bottom: 15px;
            box-shadow: inset 0 1px 3px rgba(0,0,0,0.1);
        }
        .total { 
            font-size: 24px; 
            font-weight: 900; 
            color: #2c3e28; 
            text-align: right; 
            margin: 15px 0;
            padding: 12px;
            background: rgba(255,255,255,0.7);
            border-radius: 8px;
            text-shadow: 0 1px 1px rgba(255,255,255,0.8);
        }

        /* Retro Printer Button Styles */
        .print-receipt { 
            background: linear-gradient(to bottom, #c8c6b8 0%, #a8a695 50%, #8a8875 100%);
            color: #2c3e28; 
            border: none; 
            padding: 0;
            border-radius: 16px; 
            font-size: 16px; 
            font-weight: 900; 
            cursor: pointer; 
            box-shadow: 0 6px 0 #6a6855, 0 8px 20px rgba(0,0,0,0.3);
            position: relative;
            transition: all 0.15s ease;
            overflow: hidden;
        }
        .print-receipt:hover {
            transform: translateY(-2px);
            box-shadow: 0 8px 0 #6a6855, 0 12px 25px rgba(0,0,0,0.35);
        }
        .print-receipt:active {
            transform: translateY(4px);
            box-shadow: 0 2px 0 #6a6855, 0 4px 15px rgba(0,0,0,0.3);
        }
        .print-button-inner {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            padding: 16px 20px;
            background: linear-gradient(to bottom, #d8d6c8 0%, #c8c6b8 100%);
            border-radius: 12px;
            border: 3px solid #a8a695;
            text-shadow: 0 1px 1px rgba(255,255,255,0.8);
        }
        .print-icon-box {
            background: white;
            padding: 10px;
            border-radius: 10px;
            box-shadow: inset 0 2px 4px rgba(0,0,0,0.15);
            border: 2px solid #a8a695;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .print-icon {
            width: 24px;
            height: 24px;
            color: #4a7c59;
        }

        /* Status lights */
        .printer-status-lights {
            position: absolute;
            top: 8px;
            right: 12px;
            display: flex;
            gap: 6px;
        }
        .status-light {
            width: 8px;
            height: 8px;
            border-radius: 50%;
            border: 2px solid rgba(0,0,0,0.3);
            box-shadow: inset 0 1px 2px rgba(0,0,0,0.2);
        }
        .status-light.green {
            background: #52c41a;
            box-shadow: 0 0 8px rgba(82,196,26,0.6), inset 0 1px 2px rgba(0,0,0,0.2);
        }
        .status-light.red {
            background: #8a8875;
        }

        /* Paper slot indicator */
        .paper-slot {
            height: 8px;
            background: linear-gradient(to bottom, #6a6855 0%, #5a5845 100%);
            border-radius: 0 0 12px 12px;
            margin-top: 8px;
            box-shadow: inset 0 2px 4px rgba(0,0,0,0.4);
        }

        /* Printing animation */
        @keyframes printing {
            0%, 100% { opacity: 1; }
            50% { opacity: 0.6; }
        }
        .receipt.printing .print-button-inner {
            animation: printing 0.8s ease-in-out infinite;
        }
        .receipt.printing .status-light.green {
            animation: blink 0.5s ease-in-out infinite;
        }
        @keyframes blink {
            0%, 49% { opacity: 1; }
            50%, 100% { opacity: 0.3; }
        }

        /* Add-ons Styling */
        .addon-chip {
            display: flex;
            align-items: center;
            justify-content: space-between;
            padding: 12px 14px;
            border-radius: 12px;
            border: 2px solid #e0e0e0;
            background: white;
            cursor: pointer;
            transition: all 0.25s ease;
            font-size: 14px;
            font-weight: 600;
            color: #333;
        }
        .addon-chip:hover {
            background: #f5f5f5;
            border-color: #81c784;
        }
        .addon-chip.selected {
            background: linear-gradient(135deg, #81c784, #66bb6a);
            border-color: #66bb6a;
            color: white;
            box-shadow: 0 4px 12px rgba(102, 187, 106, 0.3);
        }
        .addon-chip .chip-price {
            font-size: 13px;
            font-weight: 700;
            opacity: 0.8;
            margin-left: 8px;
        }
        .addon-chip.selected .chip-price {
            opacity: 1;
            color: white;
        }
        .addon-chip.unavailable {
            opacity: 0.6;
            cursor: not-allowed;
            border-color: #e0dede;
            background: #f5f5f5;
            color: #9a9a9a;
            pointer-events: none;
        }

        /* Modal Centering */
        .modal {
            position: fixed;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: rgba(0, 0, 0, 0.5);
            display: flex ;
            align-items: center ;
            justify-content: center;
            z-index: 5000;
        }

        .header { padding:12px 18px; }
        .header .header-left { min-width:80px; }
        .header .header-center { flex:1; }
        .header .header-center .welcome { font-size:20px; }
        .header .counter-btn { padding:8px 14px; font-size:15px; }

        @media (max-width:900px) {
            .header { padding:10px 12px; gap:8px; }
            .header .header-center .welcome { font-size:16px; }
            .header .counter-btn { padding:6px 10px; font-size:13px; }
            .header .header-right { gap:10px; }
            .header .header-right input[type="text"] { min-width:110px; }
        }

        @media (max-width:600px) {
            .header { flex-direction:column; align-items:stretch; padding:8px 10px; gap:6px; }
            .header .header-left, .header .header-center, .header .header-right { width:100%; display:flex; justify-content:space-between; align-items:center; }
            .header .header-center { order:2; flex-direction:column; }
            .header .header-right { order:3; flex-direction:row; justify-content:flex-end; gap:8px; }
            .header .header-right > div { display:flex; align-items:center; gap:6px; }
            .header .header-right input[type="text"] { min-width:100px; }
            .header .header-center .welcome { font-size:15px; }
            .header .header-center a { font-size:13px; }
        }
    </style>
</head>
<body>

<div class="glow glow1"></div>
<div class="glow glow2"></div>

<div class="header">
    <div class="header-left" style="display:flex;align-items:center;gap:12px;">
        <button id="backBtn" class="counter-btn" title="Back to staff" style="padding:8px 12px;font-size:14px;" onclick="location.href='../staff_dashboard.php?view=main'">Counter</button>
    </div>

    <div class="header-center" style="flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;">
        <div class="welcome" style="font-size:28px;line-height:1.05;font-weight:900;color:#145a32;text-align:center;">Welcome, <?php echo htmlspecialchars($staff_name); ?></div>
    </div>

    <div class="header-right" style="display:flex;align-items:center;gap:16px;">
        <div style="display:flex;align-items:center;gap:8px;">
            <input id="kioskOrderInput" type="text" placeholder="Kiosk order # (e.g. 090916)" style="padding:6px 8px;border-radius:8px;border:1px solid #ccc;min-width:140px;" />
            <label style="font-size:13px;color:#145a32;display:flex;align-items:center;gap:6px;">
                <input id="kioskReplace" type="checkbox" checked style="width:14px;height:14px;" />
                <span style="font-weight:700;">Replace</span>
            </label>
            <button onclick="loadKioskOrder()" id="loadOrderBtn" style="background:#145a32;color:white;border:none;padding:8px 12px;border-radius:10px;font-weight:800;cursor:pointer;margin-left:6px;">Load Order</button>
        </div>
    </div>
</div>

<div id="toastContainer" style="position:fixed;top:18px;right:18px;z-index:12000;display:flex;flex-direction:column;gap:8px;pointer-events:none;"></div>

<div id="paymentModal" class="modal" style="display:none;align-items:center;justify-content:center;">
    <div style="background:white;padding:18px;border-radius:12px;max-width:420px;width:92%;box-shadow:0 20px 50px rgba(0,0,0,0.35);text-align:left;">
        <h3 style="margin:0 0 8px;color:#0b3b2e;font-size:18px;font-weight:900;">Payment Details</h3>
        <div style="margin-bottom:10px;color:#556b59;font-size:14px;">Enter payment method and amount:</div>
        
        <div style="margin-bottom:12px;">
            <label style="display:block;margin-bottom:4px;color:#333;font-weight:600;font-size:13px;">Payment Method:</label>
            <input id="paymentInput" type="text" placeholder="Cash, GCash, Card..." style="width:100%;padding:10px;border-radius:8px;border:1px solid #ddd;font-size:14px;" value="Cash" />
        </div>
        
        <div style="margin-bottom:12px;">
            <label style="display:block;margin-bottom:4px;color:#333;font-weight:600;font-size:13px;">Amount Paid (₱):</label>
            <input id="paymentAmountInput" type="number" placeholder="0.00" step="0.01" style="width:100%;padding:10px;border-radius:8px;border:1px solid #ddd;font-size:14px;" />
        </div>
        
        <div style="display:flex;gap:10px;justify-content:flex-end;">
            <button onclick="closePaymentModal()" style="padding:8px 12px;border-radius:8px;border:2px solid #ccc;background:white;color:#666;font-weight:800;">Cancel</button>
            <button id="paymentOkBtn" style="padding:8px 12px;border-radius:8px;border:none;background:#0b3b2e;color:white;font-weight:900;">OK</button>
        </div>
    </div>
</div>

    <script>
    const MENU_ITEMS = <?php echo json_encode($allMenu, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT); ?>;
    </script>

<script>
const STAFF_NAME = <?php echo json_encode($staff_name, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT); ?>;
const STAFF_ID = <?php echo json_encode($_SESSION['id'] ?? null); ?>;

    function showToast(message, type='info', timeout=3500){
        try{
            const container = document.getElementById('toastContainer');
            if(!container) return;
            const t = document.createElement('div');
            t.className = 'toast';
            t.style.cssText = 'pointer-events:auto;background:rgba(15,80,40,0.95);color:#fff;padding:10px 14px;border-radius:10px;box-shadow:0 8px 24px rgba(0,0,0,0.12);font-weight:700;max-width:320px;';
            if(type === 'error') t.style.background = 'linear-gradient(135deg,#c43a3a,#a32a2a)';
            else if(type === 'warn') t.style.background = 'linear-gradient(135deg,#c48e2f,#a36f1f)';
            t.textContent = message;
            container.appendChild(t);
            setTimeout(()=>{ t.style.opacity = '0'; t.style.transition = 'opacity 300ms'; setTimeout(()=>t.remove(),350); }, timeout);
        }catch(e){ console.warn('showToast error',e); }
    }

    let __paymentResolve = null;
    function openPaymentModal(defaultVal, totalAmount){
        return new Promise((resolve)=>{
            const modal = document.getElementById('paymentModal');
            const input = document.getElementById('paymentInput');
            const amountInput = document.getElementById('paymentAmountInput');
            const okBtn = document.getElementById('paymentOkBtn');
            if(!modal || !input || !okBtn){ resolve(null); return; }
            input.value = defaultVal || '';
            amountInput.value = ''; // Leave empty so user enters actual amount paid
            amountInput.placeholder = totalAmount ? `Total: ₱${totalAmount.toFixed(2)}` : '0.00'; // Show total as placeholder hint
            modal.style.display = 'flex';
            amountInput.focus(); // Focus on amount input so user can enter payment amount
            __paymentResolve = resolve;
            function finish(val){ modal.style.display='none'; okBtn.removeEventListener('click', onOk); __paymentResolve = null; resolve(val); }
            function onOk(){ 
                const method = input.value.trim(); 
                const amount = parseFloat(amountInput.value) || 0;
                if(amount <= 0){ alert('Please enter a valid payment amount'); return; }
                // Enforce that payment is at least the totalAmount (if provided)
                if (typeof totalAmount === 'number' && !isNaN(totalAmount) && amount < totalAmount) {
                    alert('Payment must be at least the total amount');
                    return;
                }
                finish({ method: method || null, amount: amount }); 
            }
            function onCancel(){ finish(null); }
            okBtn.addEventListener('click', onOk);
            window.closePaymentModal = function(){ finish(null); };
        });
    }

function toggleReceipt(){
    const r = document.querySelector('.receipt');
    if(!r) return;
    if(r.style.display === 'none' || r.classList.contains('hidden')){
        r.style.display = 'flex';
        r.classList.remove('hidden');
    } else {
        r.style.display = 'none';
        r.classList.add('hidden');
    }
}

document.addEventListener('DOMContentLoaded', ()=>{
    const lb = document.getElementById('loadOrderBtn');
    if(lb) lb.addEventListener('click', ()=>{ lb.disabled=true; setTimeout(()=>lb.disabled=false,600); });

    try{
        const sidebar = document.querySelector('.sidebar');
        if(sidebar){
            const saved = sessionStorage.getItem('counter_sidebar_scroll');
            if(saved){
                sidebar.scrollTop = parseInt(saved,10) || 0;
            }

            document.querySelectorAll('.cat-item').forEach(el => {
                el.addEventListener('click', (ev) => {
                    try{ sessionStorage.setItem('counter_sidebar_scroll', String(sidebar.scrollTop)); }catch(e){}
                });
            });
        }
    }catch(e){ console.warn('sidebar scroll restore error', e); }
});
</script>

<div class="main">
    <div class="sidebar">
        <h3>MENU CATEGORIES</h3>
        <?php foreach ($categoriesArray as $c):
            $img = !empty($c['Image']) ? $uploadsWeb.$c['Image'] : 'https://via.placeholder.com/84?text='.substr($c['Name'],0,1);
            $active = ($c['CategoryID'] == $selected_category) ? 'active' : '';
        ?>
        <div class="cat-item <?= $active ?>" onclick="location.href='?category_id=<?= $c['CategoryID'] ?>'">
            <img src="<?= $img ?>" alt="">
            <div>
                <div class="cat-name"><?= htmlspecialchars($c['Name']) ?></div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>

    <div class="content-area">
        <h1 class="category-title"><?= $catName ?></h1>
            
        <div class="items-grid">
            <?php 
            if ($items->num_rows > 0) $items->data_seek(0);

            while ($item = $items->fetch_assoc()): 
                $defaultImg = !empty($item['Image']) ? $uploadsWeb.$item['Image'] : 'https://via.placeholder.com/200x160?text='.urlencode($item['Name']);
                
                $category_type = $catType;
                
                // Check availability for this item (check base ingredients only)
                // Special-case Cheese Sticks and Hash Brown which use pcs sizes
                $itemId = (int)$item['ItemID'];
                $itemNameUpper = strtoupper(trim($item['Name']));
                if ($itemNameUpper === 'CHEESE STICKS') {
                    $missingR = checkItemAvailability($conn, $itemId, '10', true);
                    $missingL = checkItemAvailability($conn, $itemId, '15', true);
                } elseif ($itemNameUpper === 'HASH BROWN' || $itemNameUpper === 'HASHBROWN') {
                    $missingR = checkItemAvailability($conn, $itemId, '2', true);
                    $missingL = checkItemAvailability($conn, $itemId, '3', true);
                } else {
                    $missingR = checkItemAvailability($conn, $itemId, 'R', true); // true = check base only
                    $missingL = checkItemAvailability($conn, $itemId, 'L', true);
                }
                // For Food-type categories and COFFEE treat item as unavailable if any required size is missing
                // All categories are strict: item is unavailable if any required size is missing ingredients
                $catNameUpperLocal = strtoupper($catName);
                $isStrictCategory = true;
                if ($isStrictCategory) {
                    $isAvailable = empty($missingR) && empty($missingL); // require both sizes available for Food and Coffee
                } else {
                    $isAvailable = empty($missingR) || empty($missingL); // Available if either size is available
                }

                $jsItem = json_encode([
                    'id' => $itemId,
                    'name' => $item['Name'],
                    'img' => $defaultImg,
                    'regular' => $item['RegularPrice'] ?? 0,
                    'large' => $item['LargePrice'] ?? 0,
                    'price' => $item['Price'] ?? 0,
                    'category_name' => $catName,
                    'category_type' => $category_type
                ], JSON_HEX_APOS|JSON_HEX_QUOT);
                
                $unavailableClass = !$isAvailable ? ' unavailable' : '';
                $onclickAttr = $isAvailable ? "onclick='openItemModal(" . htmlspecialchars($jsItem, ENT_QUOTES) . ")'" : '';
            ?>
                <div class="item-card-portrait<?= $unavailableClass ?>" <?= $onclickAttr ?>>
                    <?php if (!$isAvailable): ?>
                        <span class="not-available-badge">Not Available</span>
                    <?php endif; ?>
                    <div class="card-img">
                        <img src="<?= $defaultImg ?>" alt="<?= htmlspecialchars($item['Name']) ?>">
                    </div>
                    <div class="card-title"><?= htmlspecialchars($item['Name']) ?></div>
                </div>
            <?php endwhile; ?>
        </div>
    </div>

<!-- Receipt HTML -->
<div class="receipt">
    <h3>COUNTER ORDER</h3>
    <div class="receipt-display">
        <div class="receipt-display-text">
            <span id="receiptStaffName"><?php echo htmlspecialchars($staff_name); ?></span><br>
            <span id="receiptTimestamp">Today</span>
            <span id="receiptOrderNumberHidden" style="display:none">000001</span>
        </div>
    </div>
    <div class="receipt-items" id="receiptBody"></div>
    <div class="total">Total: ₱<span id="totalAmount">0.00</span></div>

    <!-- Payment Section -->
    <div class="payment-section" style="margin:10px 0; display:flex; gap:10px; flex-wrap:wrap;">
        <label style="flex:1; font-weight:700; font-size:14px;">
            Payment Received: ₱
            <input type="number" id="paymentReceived" min="0" step="0.01" style="width:100px; padding:4px;"/>
        </label>
        <div style="flex:1; font-weight:700; font-size:14px;">
            Change: ₱<span id="changeAmount">0.00</span>
        </div>
    </div>

    <button class="print-receipt" onclick="confirmOrder()">
        <div class="print-button-inner">
            <div class="print-icon-box">
                <svg xmlns="http://www.w3.org/2000/svg" class="print-icon" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width={2} d="M6 18L18 18M6 15L18 15M6 12L18 12M6 9L18 9M6 6L18 6M4 6H4.01M4 9H4.01M4 12H4.01M4 15H4.01M4 18H4.01" />
                </svg>
            </div>
            Confirm & Print
        </div>
    </button>
</div>

<script>
    // Helper to pad numbers with leading zeros
    function padNumber(num, size) {
        return ("000000" + num).slice(-size);
    }

    // Live clock function
    function updateClock() {
        const now = new Date();
        const timestamp = now.getFullYear() + '-' +
                          String(now.getMonth() + 1).padStart(2, '0') + '-' +
                          String(now.getDate()).padStart(2, '0') + ' ' +
                          String(now.getHours()).padStart(2, '0') + ':' +
                          String(now.getMinutes()).padStart(2, '0') + ':' +
                          String(now.getSeconds()).padStart(2, '0');
        document.getElementById('receiptTimestamp').textContent = timestamp;
    }
    setInterval(updateClock, 1000);
    updateClock();

    // Load current order number from database (staff-specific, resets daily)
    let customerCount = 0;
    let currentOrderNumber = '000001';
    
    // Load the current order counter from sessionStorage (no DB)
    function loadOrderCounter() {
        try {
            const saved = parseInt(sessionStorage.getItem('staff_local_counter') || '0', 10) || 0;
            customerCount = saved;
            currentOrderNumber = padNumber(customerCount + 1, 6);
            var _ordEl = document.getElementById('receiptOrderNumberHidden'); if(_ordEl) _ordEl.textContent = currentOrderNumber;
        } catch (error) {
            console.error('Error loading order counter (local):', error);
            var _ordEl = document.getElementById('receiptOrderNumberHidden'); if(_ordEl) _ordEl.textContent = '000001';
        }
    }
    
    // Load counter when page loads
    loadOrderCounter();

    // Live update for change while typing
    document.getElementById('paymentReceived').addEventListener('input', () => {
        const totalAmount = parseFloat(document.getElementById('totalAmount').textContent) || 0;
        const paymentReceived = parseFloat(document.getElementById('paymentReceived').value) || 0;
        const change = Number((paymentReceived - totalAmount).toFixed(2));
        document.getElementById('changeAmount').textContent = change >= 0 ? change.toFixed(2) : '0.00';
    });

    // Confirm order function
    async function confirmOrder() {
        const totalAmount = parseFloat(document.getElementById('totalAmount').textContent) || 0;
        const paymentReceived = parseFloat(document.getElementById('paymentReceived').value) || 0;
        const change = Number((paymentReceived - totalAmount).toFixed(2));

        if(totalAmount <= 0) {
            alert("Cart is empty!");
            return;
        }

        if(paymentReceived < totalAmount) {
            alert("Payment received is less than total amount!");
            return;
        }

        document.getElementById('changeAmount').textContent = change.toFixed(2);

        // Increment order number locally (sessionStorage) — no DB write
        try {
            customerCount = (parseInt(sessionStorage.getItem('staff_local_counter') || '0', 10) || 0) + 1;
            sessionStorage.setItem('staff_local_counter', String(customerCount));
            // Format order number as DDMMYY-NNN (use 3-digit suffix) or fall back to 6-digit padded counter
            const d = new Date();
            const dateFormatted = String(d.getDate()).padStart(2,'0') + String(d.getMonth()+1).padStart(2,'0') + String(d.getFullYear()).slice(-2);
            const orderSuffix = String(customerCount).padStart(3, '0');
            currentOrderNumber = dateFormatted + '-' + orderSuffix;
            var _ordEl = document.getElementById('receiptOrderNumberHidden'); if(_ordEl) _ordEl.textContent = currentOrderNumber;
        } catch (error) {
            console.error('Error incrementing local counter:', error);
            alert('Error processing order counter');
            return;
        }

        // Print receipt
        printOnlyReceipt(totalAmount, paymentReceived, change, 'Cash');

        // Clear order items after printing
        document.getElementById('receiptBody').innerHTML = '';
        document.getElementById('totalAmount').textContent = '0.00';
        document.getElementById('paymentReceived').value = '';
        document.getElementById('changeAmount').textContent = '0.00';
        
        // Reload counter for next order
        loadOrderCounter();
    }

    function printOnlyReceipt(totalAmount, paymentReceived, change, paymentMethod = 'Cash') {
        // Clone receipt
        const receiptClone = document.querySelector('.receipt').cloneNode(true);

        // Remove payment input section if it exists
        const paymentSection = receiptClone.querySelector('.payment-section');
        if(paymentSection) paymentSection.remove();

        // Add payment info inside cloned receipt
        const totalDiv = receiptClone.querySelector('.total');
        const paymentHTML = document.createElement('div');
        paymentHTML.className = 'payment-info';
        paymentHTML.style.marginTop = '10px';
        paymentHTML.style.fontWeight = '700';
        paymentHTML.style.fontSize = '14px';
        paymentHTML.innerHTML = `
            <div style="display:flex; justify-content:space-between; margin:5px 0;">
                <span>Payment Method:</span>
                <span>${paymentMethod}</span>
            </div>
            <div style="display:flex; justify-content:space-between; margin:5px 0;">
                <span>Amount Received:</span>
                <span>₱${paymentReceived.toFixed(2)}</span>
            </div>
            <div style="display:flex; justify-content:space-between; margin:5px 0;">
                <span>Change:</span>
                <span>₱${change.toFixed(2)}</span>
            </div>
        `;
        totalDiv.insertAdjacentElement('afterend', paymentHTML);

        // Open print window
        const printWindow = window.open('', '', 'width=600,height=800');
        printWindow.document.write('<html><head><title>Receipt</title>');
        printWindow.document.write('<style>');
        printWindow.document.write(`
            body { font-family: Arial, sans-serif; padding: 20px; }
            .receipt h3 { margin-bottom: 10px; }
            .receipt-display { margin-bottom: 10px; }
            .receipt-items { margin-bottom: 10px; }
            .total { font-weight: 900; margin-top: 5px; }
            .payment-info { font-weight: 700; margin-top:5px; }
        `);
        printWindow.document.write('</style></head><body>');
        printWindow.document.write(receiptClone.outerHTML);
        printWindow.document.write('</body></html>');
        printWindow.document.close();
        printWindow.focus();
        printWindow.print();
        printWindow.close();
    }
</script>





<div id="itemModal" class="modal" style="display:none;">
    <div class="modal-final" aria-modal="true" role="dialog" aria-labelledby="modalName" style="max-width:860px;width:94%;height:560px;background:white;border-radius:28px;overflow:hidden;box-shadow:0 30px 80px rgba(0,0,0,0.38);display:flex;position:relative;">
        
        <div style="width:45%;background:#fdfdfd;position:relative;display:flex;align-items:center;justify-content:center;overflow:hidden;">
            <img id="modalImg" src="" alt="" style="width:100%;height:100%;object-fit:cover;background:#f5f5f5;">
        </div>

        <div style="width:55%;padding:0;background:white;display:flex;flex-direction:column;height:100%;">
            <button onclick="closeItemModal()" style="position:absolute;top:12px;right:12px;width:36px;height:36px;background:rgba(0,0,0,0.06);border:none;border-radius:50%;font-size:16px;color:#333;cursor:pointer;">X</button>

            <div class="modal-scroll" style="padding:20px 25px;flex:1;">
                <h2 id="modalName" style="font-size:24px;font-weight:900;color:#0b3b2e;margin:0 0 14px;line-height:1.1;"></h2>
                <div id="modalNote" class="item-desc" style="display:none; color:red; font-style:normal; margin-bottom:10px; padding:0;">(Extra toppings are charged ₱10 per extra ingredient.)</div>

                <div id="modalSizes" style="display:grid;grid-template-columns:1fr 1fr;gap:8px;margin-bottom:12px;"></div>
                
                <div id="modalTempWrapper" style="display:none; margin-bottom:12px;">
                    <h3 style="font-size:15px;font-weight:800;color:#0b3b2e;margin:0 0 8px;">Temperature</h3>
                    <div id="modalTemperature" style="display:grid;grid-template-columns:1fr 1fr;gap:6px;"></div>
                </div>

                <div id="modalFlavorsWrapper" style="display:none;margin-bottom:12px;">
                    <h3 style="font-size:15px;font-weight:800;color:#0b3b2e;margin:0 0 8px;">Flavor</h3>
                    <div id="modalFlavors" style="display:grid;grid-template-columns:1fr 1fr;gap:6px;"></div>
                </div>

                <div id="modalAddonsWrapper" style="display:none;margin-bottom:10px;">
                    <h3 style="font-size:15px;font-weight:800;color:#0b3b2e;margin:0 0 12px;">Add-ons</h3>
                    <div id="modalAddons" style="display:grid;grid-template-columns:1fr 1fr;gap:10px;"></div>
                </div>
                
                <div style="display:flex;justify-content:space-between;align-items:center;padding:10px 0;border-top:2px solid #e8f5e9;border-bottom:2px solid #e8f5e9;margin-bottom:12px;">
                    <div style="text-align:center;">
                        <div style="font-size:11px;color:#557a66;font-weight:700;margin-bottom:4px;">Qty</div>
                        <div style="display:flex;align-items:center;gap:10px;">
                            <button onclick="changeModalQty(-1)" style="width:34px;height:34px;border-radius:50%;border:none;background:#f0f7f4;font-size:18px;font-weight:900;color:#0b3b2e;cursor:pointer;">−</button>
                            <span id="modalQty" style="font-size:24px;font-weight:900;color:#0b3b2e;min-width:35px;">1</span>
                            <button onclick="changeModalQty(1)" style="width:34px;height:34px;border-radius:50%;border:none;background:#0b3b2e;color:white;font-size:18px;font-weight:900;cursor:pointer;">+</button>
                        </div>
                    </div>
                    <div style="text-align:center;">
                        <div style="font-size:11px;color:#557a66;font-weight:700;margin-bottom:4px;">Price</div>
                        <div id="modalPrice" style="font-size:26px;font-weight:900;color:#0b3b2e;">₱0.00</div>
                    </div>
                </div>
            </div>

            <div style="flex-shrink:0;padding:12px 20px 20px 20px;display:flex;gap:10px;border-top:1px solid #eef6ef;background:linear-gradient(180deg, rgba(255,255,255,0.9), rgba(255,255,255,0.97));">
                <button onclick="closeItemModal()" style="flex:1;padding:10px;border:2px solid #ccc;border-radius:50px;background:white;font-size:14px;font-weight:800;color:#666;cursor:pointer;">Cancel</button>
                <button onclick="addModalItemToCart()" style="flex:1.8;padding:10px;background:#0b3b2e;color:white;border:none;border-radius:50px;font-size:16px;font-weight:900;cursor:pointer;">
                    Add to Cart
                </button>
            </div>
        </div>
    </div>
</div>

<div id="confirmDeleteModal" class="modal" style="display:none;align-items:center;justify-content:center;">
    <div style="background:white;padding:20px;border-radius:12px;max-width:420px;width:92%;box-shadow:0 20px 50px rgba(0,0,0,0.35);text-align:left;">
        <h3 style="margin:0 0 8px;color:#0b3b2e;font-size:18px;font-weight:900;">Are you sure you want to delete this item?</h3>
        <div id="confirmDeleteItem" style="font-weight:800;margin-bottom:18px;color:#1b5e20;"></div>
        <div style="display:flex;gap:10px;justify-content:flex-end;">
            <button onclick="cancelDelete()" style="padding:8px 12px;border-radius:8px;border:2px solid #ccc;background:white;color:#666;font-weight:800;">Cancel</button>
            <button onclick="confirmDelete()" style="padding:8px 12px;border-radius:8px;border:none;background:#c62828;color:white;font-weight:900;">Delete</button>
        </div>
    </div>
</div>

<script>
const ADDONS = [
    {id:'pearls',label:'Pearls',price:20},{id:'nata',label:'Nata',price:20},{id:'coffee_jelly',label:'Coffee jelly',price:25},
    {id:'crushed_oreo',label:'Crushed Oreo',price:20},{id:'cream_cheese',label:'Cream cheese',price:30},
    {id:'strawberry_pop',label:'Strawberry popping bobba',price:20},{id:'extra_matcha',label:'Extra matcha',price:40},
    {id:'extra_coffee',label:'Extra coffee shot',price:40}
];
const ADDON_CATEGORIES = ['COFFEE','MILK TEA','LEMONADE & FRUIT JUICES'];

const SPECIAL_ADDONS = [
    {id:'oat milk', label:'Oat Milk', price:40},
    {id:'extra espresso shot', label:'Extra Espresso Shot', price:60}
];
const SPECIAL_ADDON_CATEGORIES = ['PREMIUM MATCHA', 'SPECIALTY COFFEE'];

const FRIES_FLAVORS = {
    'PLAIN': null,
    'CHEESE': '<?php echo $uploadsWeb; ?>CFR.png',
    'SOUR & CREAM': '<?php echo $uploadsWeb; ?>SCFR.png',
    'BBQ': '<?php echo $uploadsWeb; ?>BBQFR.png',
    'BUTTER CHEESE': '<?php echo $uploadsWeb; ?>BCFR.png',
    'HONEY BUTTER': '<?php echo $uploadsWeb; ?>HBFR.png'
};

const PLATTERS_FLAVORS = {
    'PLATTER # 1': {
        'PLAIN': null,
        'CHEESE': '<?php echo $uploadsWeb; ?>PCFR1.png',
        'SOUR & CREAM': '<?php echo $uploadsWeb; ?>PSCFR1.png',
        'BBQ': '<?php echo $uploadsWeb; ?>PBBQFR1.png',
        'BUTTER CHEESE': '<?php echo $uploadsWeb; ?>PBCFR1.png'
    },
    'PLATTER # 2': {
        'PLAIN': null,
        'CHEESE': '<?php echo $uploadsWeb; ?>PCFR2.png',
        'SOUR & CREAM': '<?php echo $uploadsWeb; ?>PSCFR2.png',
        'BBQ': '<?php echo $uploadsWeb; ?>PBBQFR2.png',
        'BUTTER CHEESE': '<?php echo $uploadsWeb; ?>PBCFR2.png'
    },
    'PLATTER # 3': {
        'PLAIN': null,
        'CHEESE': '<?php echo $uploadsWeb; ?>PCFR3.png',
        'SOUR & CREAM': '<?php echo $uploadsWeb; ?>PSCFR3.png',
        'BBQ': '<?php echo $uploadsWeb; ?>PBBQFR3.png',
        'BUTTER CHEESE': '<?php echo $uploadsWeb; ?>PBCFR3.png'
    },
    'DEFAULT': {
        'PLAIN': null,
        'CHEESE': '<?php echo $uploadsWeb; ?>PCFR.png',
        'SOUR & CREAM': '<?php echo $uploadsWeb; ?>PSCFR.png',
        'BBQ': '<?php echo $uploadsWeb; ?>PBBQFR.png',
        'BUTTER CHEESE': '<?php echo $uploadsWeb; ?>PBCFR.png'
    }
};

const HOT_IMAGE = '<?php echo htmlspecialchars($uploadsWeb . "HOT_IMAGE.png"); ?>';

let cart = JSON.parse(sessionStorage.getItem('staff_cart') || '{}');
let cartOrder = JSON.parse(sessionStorage.getItem('staff_cart_order') || 'null') || [];
let modalItem=null, modalQtyVal=1, modalSelectedSize=null, modalSelectedAddons=new Set(), modalSelectedTemp=null, modalSelectedFlavor=null;
let editingKey = null;
let pendingDeleteKey = null;

function openItemModal(item){
    modalItem = item; 
    modalQtyVal = 1; 
    modalSelectedSize = null; 
    modalSelectedAddons.clear(); 
    modalSelectedTemp = null; 
    modalSelectedFlavor = null;

    try {
        const lookup = MENU_ITEMS[(item.name || '').toString().toUpperCase()];
        // If server-side menu data marks this as not available, prevent opening modal
        if (lookup && (lookup.is_available === false || lookup.is_available === '0' || lookup.is_available === 0)) {
            showToast('Item not available due to insufficient stock', 'warn');
            return;
        }
        if (lookup) {
            if (!modalItem.img || modalItem.img === '') modalItem.img = lookup.img || '';
            if (!modalItem.regular) modalItem.regular = lookup.regular || 0;
            if (!modalItem.large) modalItem.large = lookup.large || 0;
            if (!modalItem.price) modalItem.price = lookup.price || 0;
            if (!modalItem.category_name) modalItem.category_name = lookup.category_name || '';
            if (!modalItem.category_type) modalItem.category_type = lookup.category_type || '';
        }
    } catch(e) {}

    const catName = (item.category_name || '').toUpperCase();
    const itemName = (item.name || '').toUpperCase();

    document.getElementById('modalName').textContent = item.name || '';
    document.querySelectorAll('#modalName + .item-desc').forEach(el => el.remove());

    if (catName === 'SNACKS' && itemName === 'CHICKEN NUGGETS') {
        const desc = document.createElement('div');
        desc.textContent = '(5pcs)';
        desc.className = 'item-desc';
        document.getElementById('modalName').after(desc);
    }
    else if (catName === 'PLATTERS') {
        let text = '';
        if (itemName === 'PLATTER # 1') text = '(fries, 5pcs cheese sticks, 1pc hash brown)';
        else if (itemName === 'PLATTER # 2') text = '(fries, 10pcs cheese sticks, 2pc hash brown)';
        else if (itemName === 'PLATTER # 3') text = '(fries, 10pcs cheese sticks, 2pc hash brown, 3pcs chicken nuggets)';

        if (text) {
            const desc = document.createElement('div');
            desc.textContent = text;
            desc.className = 'item-desc';
            document.getElementById('modalName').after(desc);
        }
    }

    document.getElementById('modalImg').src = item.img || '';
    document.getElementById('modalQty').textContent = modalQtyVal;

    const sizesDiv = document.getElementById('modalSizes');
    sizesDiv.innerHTML = '';

    const noteEl = document.getElementById('modalNote');
    if (noteEl) {
        noteEl.style.display = (catName === 'QUESADILLAS') ? 'block' : 'none';
    }

    const showAddons = (
        ((item.category_type || '').toLowerCase() === 'drinks' && ADDON_CATEGORIES.includes(catName))
        || SPECIAL_ADDON_CATEGORIES.includes(catName)
    );
    
    const sizeOptions = [];

    if (itemName === 'CHEESE STICKS') {
        sizeOptions.push({ key: '10', label: '10 pcs', price: 60 });
        sizeOptions.push({ key: '15', label: '15 pcs', price: 80 });
        modalSelectedSize = '10';
    }
    else if (itemName === 'HASH BROWN') {
        sizeOptions.push({ key: '2', label: '2 pcs', price: 70 });
        sizeOptions.push({ key: '3', label: '3 pcs', price: 100 });
        modalSelectedSize = '2';
    }
    else if (itemName === 'FRIES') {
        if (item.regular) sizeOptions.push({ key: 'R', label: 'Regular', price: item.regular });
        if (item.large)   sizeOptions.push({ key: 'L', label: 'Large',   price: item.large });
        if (sizeOptions.length === 0 && item.price) sizeOptions.push({ key: 'S', label: 'Single', price: item.price });
        modalSelectedSize = sizeOptions.length > 0 ? sizeOptions[0].key : 'S';
    }
    else if (item.category_type?.toLowerCase() === 'food') {
        modalSelectedSize = 'R';
    }
    else {
        if (item.regular) sizeOptions.push({ key: 'R', label: 'Regular', price: item.regular });
        if (item.large) sizeOptions.push({ key: 'L', label: 'Large', price: item.large });
        if (sizeOptions.length === 0 && item.price) sizeOptions.push({ key: 'S', label: 'Single', price: item.price });
        modalSelectedSize = sizeOptions.length > 0 ? sizeOptions[0].key : 'S';
    }

    sizesDiv.innerHTML = '';
    sizeOptions.forEach((s, idx) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'size-option' + (s.key === (modalSelectedSize||'') ? ' selected' : '');
        btn.dataset.key = s.key;
        btn.dataset.price = s.price;
        btn.textContent = s.label;
        
        // Check availability for this size
        const lookup = MENU_ITEMS[(item.name || '').toString().toUpperCase()];
        if (lookup) {
            const availKey = s.key === 'R' ? 'available_r' : (s.key === 'L' ? 'available_l' : 'available_r');
            if (lookup[availKey] === false) {
                btn.classList.add('unavailable');
                btn.disabled = true;
                btn.title = 'Not Available - Insufficient stock';
            }
        }
        
        btn.onclick = function () {
            if (this.classList.contains('unavailable')) {
                showToast('This size is not available due to insufficient stock', 'warn');
                return;
            }
            
            sizesDiv.querySelectorAll('.size-option').forEach(b => b.classList.remove('selected'));
            this.classList.add('selected');
            modalSelectedSize = this.dataset.key;

            if (itemName === 'CHEESE STICKS') {
                if (modalSelectedSize === '15') {
                    document.getElementById('modalImg').src = '<?php echo $uploadsWeb; ?>CCS15.png';
                }
                else if (modalSelectedSize === '10') {
                    document.getElementById('modalImg').src = '<?php echo $uploadsWeb; ?>10pcs.png';
                }
            }
            else if (itemName === 'HASH BROWN') {
                if (modalSelectedSize === '3') {
                    document.getElementById('modalImg').src = '<?php echo $uploadsWeb; ?>HB3.png';
                } else if (modalSelectedSize === '2') {
                    document.getElementById('modalImg').src = '<?php echo $uploadsWeb; ?>75.png';
                }
            } else {
                if (modalSelectedTemp === 'Hot') {
                    document.getElementById('modalImg').src = HOT_IMAGE || (modalItem.img||'');
                } else {
                    if (itemName === 'FRIES' && modalSelectedFlavor) {
                        const mapped = FRIES_FLAVORS[modalSelectedFlavor];
                        document.getElementById('modalImg').src = mapped ? mapped : (modalItem.img || '');
                    } else {
                        document.getElementById('modalImg').src = modalItem.img || '';
                    }
                }
            }

            updateModalPrice();
            recheckBaseAvailability();
            recheckAddonAvailability();
        };
        if (idx === 0 && !btn.classList.contains('selected')) btn.classList.add('selected');
        sizesDiv.appendChild(btn);
    });

    const tempWrapper = document.getElementById('modalTempWrapper');
    const isBrewedCoffee = (catName === 'COFFEE' && itemName === 'BREWED COFFEE');
    const isSpecialHotIcedCategory = SPECIAL_ADDON_CATEGORIES.includes(catName);

    if (isBrewedCoffee || isSpecialHotIcedCategory){
        tempWrapper.style.display = 'block';
        renderTempOptions(item);
    } else {
        tempWrapper.style.display = 'none';
        modalSelectedTemp = null;
    }

    const flavorsWrapper = document.getElementById('modalFlavorsWrapper');
    if (catName === 'SNACKS' && itemName === 'FRIES') {
        flavorsWrapper.style.display = 'block';
        renderFlavors(item, FRIES_FLAVORS);
    } else if (catName === 'PLATTERS') {
        flavorsWrapper.style.display = 'block';
        const platterRaw = (item.name || '').toString().toUpperCase().trim();
        let mapping = PLATTERS_FLAVORS['DEFAULT'];
        const m = platterRaw.match(/PLATTER\s*#?\s*(\d+)/i);
        if (m && m[1]) {
            const key = 'PLATTER # ' + m[1];
            if (PLATTERS_FLAVORS[key]) mapping = PLATTERS_FLAVORS[key];
        } else if (PLATTERS_FLAVORS[platterRaw]) {
            mapping = PLATTERS_FLAVORS[platterRaw];
        }
        renderFlavors(item, mapping);
    } else {
        flavorsWrapper.style.display = 'none';
        modalSelectedFlavor = null;
    }

    const addonsWrapper=document.getElementById('modalAddonsWrapper');
    if(showAddons || (catName === 'QUESADILLAS')){
        addonsWrapper.style.display='block';
        renderAddonsForModal(item);
    } else {
        addonsWrapper.style.display='none';
    }

    updateModalPrice();
    document.getElementById('itemModal').style.display='flex';
    document.getElementById('itemModal').setAttribute('aria-hidden', 'false');
    editingKey = null;
    const addBtn = document.querySelector('#itemModal button[onclick="addModalItemToCart()"]');
    if(addBtn) addBtn.textContent = 'Add to Cart';
    
    // Check base ingredient availability for initial quantity
    recheckBaseAvailability();
}

function renderTempOptions(item){
    const tempContainer = document.getElementById('modalTemperature');
    tempContainer.innerHTML = '';

    const itemName = (item.name || '').toUpperCase();
    const isIcedOnly = itemName === 'MATCHA ICHIGO';

    const options = [
        {key: 'Iced', label: 'Iced', disabled: false},
        {key: 'Hot', label: 'Hot', disabled: isIcedOnly},
    ];
    // Reset temp selection first
    modalSelectedTemp = null;
    
    // We'll perform availability checks for each temp option (so Hot can be disabled if Coffee Cup missing)
    const buttons = [];
    let checksDone = 0;
    let hasInitialSelection = false;
    
    options.forEach((t, index) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'size-option';
        btn.dataset.key = t.key;
        btn.textContent = t.label;
        
        // Mark originally disabled buttons
        if (t.disabled) {
            btn.disabled = true;
            btn.style.opacity = 0.5;
            btn.style.cursor = 'not-allowed';
            btn.title = 'Available as Iced only';
            btn.dataset.originallyDisabled = 'true';
        }

        btn.onclick = function(){
            if (this.classList.contains('unavailable') || this.disabled) {
                showToast(this.title || 'Not available', 'warn');
                return;
            }
            document.querySelectorAll('#modalTemperature .size-option').forEach(b => b.classList.remove('selected'));
            this.classList.add('selected');
            modalSelectedTemp = this.dataset.key;

            if(modalSelectedTemp === 'Hot'){
                document.getElementById('modalImg').src = HOT_IMAGE || (modalItem.img||'');
            } else {
                document.getElementById('modalImg').src = modalItem.img || '';
            }

            updateModalPrice();
            // re-check availability when temp changes
            recheckBaseAvailability();
            recheckAddonAvailability();
        };

        tempContainer.appendChild(btn);
        buttons.push(btn);
    });

    // Perform availability checks for items with ID
    if (item.id) {
        options.forEach((t, index) => {
            const btn = buttons[index];
            (async function(b, tempKey){
                try {
                    const sizeToCheck = modalSelectedSize || 'R';
                    const qtyToCheck = modalQtyVal || 1;
                    const resp = await fetch(`?check_base_availability=1&item_id=${encodeURIComponent(item.id)}&size=${encodeURIComponent(sizeToCheck)}&qty=${encodeURIComponent(qtyToCheck)}&temp=${encodeURIComponent(tempKey)}`);
                    if (!resp.ok) throw new Error('Network');
                    const data = await resp.json();
                    
                    if (data && data.available === false) {
                        b.classList.add('unavailable');
                        b.disabled = true;
                        b.title = 'Not available for ' + tempKey + ' (insufficient base ingredients)';
                        b.style.opacity = 0.6;
                        b.style.cursor = 'not-allowed';
                    } else {
                        b.classList.remove('unavailable');
                        if (!b.dataset.originallyDisabled) {
                            b.disabled = false;
                            b.title = '';
                            b.style.opacity = '';
                            b.style.cursor = '';
                        }
                    }
                } catch (e) {
                    // on error, leave button enabled so UI doesn't block (unless originally disabled)
                    if (!b.dataset.originallyDisabled) {
                        b.disabled = false;
                        b.title = '';
                    }
                } finally {
                    checksDone++;
                    // After all checks finish, select first available option
                    if (checksDone === options.length && !hasInitialSelection) {
                        hasInitialSelection = true;
                        const firstEnabled = tempContainer.querySelector('.size-option:not(.unavailable):not([disabled])');
                        if (firstEnabled) {
                            firstEnabled.classList.add('selected');
                            modalSelectedTemp = firstEnabled.dataset.key;
                            if (modalSelectedTemp === 'Hot') {
                                document.getElementById('modalImg').src = HOT_IMAGE || (modalItem.img||'');
                            } else {
                                document.getElementById('modalImg').src = modalItem.img || '';
                            }
                            updateModalPrice();
                        }
                    }
                }
            })(btn, t.key);
        });
    } else {
        // If no item.id, just select first non-originally-disabled option
        const firstAvailable = buttons.find(b => !b.dataset.originallyDisabled);
        if (firstAvailable) {
            firstAvailable.classList.add('selected');
            modalSelectedTemp = firstAvailable.dataset.key;
            if (modalSelectedTemp === 'Hot') {
                document.getElementById('modalImg').src = HOT_IMAGE || (modalItem.img||'');
            } else {
                document.getElementById('modalImg').src = modalItem.img || '';
            }
        }
    }
}

function renderFlavors(item, mapping) {
    const map = mapping || FRIES_FLAVORS;
    const container = document.getElementById('modalFlavors');
    container.innerHTML = '';
    modalSelectedFlavor = Object.keys(map)[0] || null;

    Object.keys(map).forEach(async (label, idx) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'size-option' + (idx===0 ? ' selected' : '');
        btn.dataset.flavor = label;
        btn.textContent = label;
        
        // Check flavor availability (for Fries flavors) considering order quantity
        if (label !== 'PLAIN' && item.id) {
            try {
                const sizeToCheck = modalSelectedSize || 'R';
                const qtyToCheck = modalQtyVal || 1;
                const resp = await fetch(`?check_flavor=1&flavor=${encodeURIComponent(label)}&item_id=${item.id}&size=${sizeToCheck}&qty=${qtyToCheck}`);
                const data = await resp.json();
                
                if (data.available === false) {
                    btn.classList.add('unavailable');
                    btn.disabled = true;
                    btn.title = `Not Available - Need ${data.total_needed || data.needed}g but only have insufficient stock of ${data.ingredient || 'ingredient'}`;
                }
            } catch (e) {
                console.warn('Flavor availability check failed:', e);
            }
        }
        
        btn.onclick = function(){
            if (this.classList.contains('unavailable')) {
                showToast('This flavor is not available due to insufficient stock', 'warn');
                return;
            }
            
            document.querySelectorAll('#modalFlavors .size-option').forEach(b=>b.classList.remove('selected'));
            this.classList.add('selected');
            modalSelectedFlavor = this.dataset.flavor;
            const mapped = map[modalSelectedFlavor];
            document.getElementById('modalImg').src = mapped ? mapped : (modalItem.img || '');
            updateModalPrice();
        };
        container.appendChild(btn);
    });

    const initialFlavorKey = Object.keys(map)[0];
    const initialImg = map[initialFlavorKey] ? map[initialFlavorKey] : (modalItem.img || '');
    document.getElementById('modalImg').src = initialImg;
}

function renderAddonsForModal(item) {
    const addonsContainer = document.getElementById('modalAddons');
    addonsContainer.innerHTML = '';

    const categoryName = (item.category_name || '').toString().trim().toUpperCase();
    let applicableAddons = [];

    if (SPECIAL_ADDON_CATEGORIES.includes(categoryName)) {
        applicableAddons = SPECIAL_ADDONS.slice();
    } else if (ADDON_CATEGORIES.includes(categoryName)) {
        applicableAddons = ADDONS.slice();
    }
    if (categoryName === 'QUESADILLAS') {
        applicableAddons.push({id:'extra_garlic_sauce', label:'Extra Garlic Sauce', price:20});
    }

    if (applicableAddons.length === 0) {
        addonsContainer.innerHTML = `<div style="font-size:14px;color:#7f9a8f;grid-column: 1 / -1;text-align:center;">No add-ons available for this category.</div>`;
        return;
    }

    applicableAddons.forEach(a => {
        const div = document.createElement('div');
        div.className = 'addon-chip';
        div.dataset.id = a.id;
        div.dataset.price = a.price;
        div.innerHTML = `${a.label} <span class="chip-price">₱${a.price}</span>`;

        // Click handler respects unavailable state
        div.onclick = function() {
            if (this.classList.contains('unavailable')) {
                showToast('This add-on is not available due to insufficient stock', 'warn');
                return;
            }
            if (modalSelectedAddons.has(a.id)) {
                modalSelectedAddons.delete(a.id);
                this.classList.remove('selected');
            } else {
                modalSelectedAddons.add(a.id);
                this.classList.add('selected');
            }
            updateModalPrice();
        };

        addonsContainer.appendChild(div);

        // Asynchronously check availability for this addon given current qty/size
        (async function(chip, addon){
            try{
                const sizeToCheck = modalSelectedSize || 'R';
                const qtyToCheck = modalQtyVal || 1;
                const resp = await fetch(`?check_addon=1&addon_id=${encodeURIComponent(addon.id)}&item_id=${encodeURIComponent(item.id||'')}&size=${encodeURIComponent(sizeToCheck)}&qty=${encodeURIComponent(qtyToCheck)}`);
                if(!resp || !resp.ok) return;
                const data = await resp.json();
                if(data && data.available === false){
                    chip.classList.add('unavailable');
                    chip.setAttribute('aria-disabled', 'true');
                    chip.tabIndex = -1;
                    chip.style.pointerEvents = 'none';
                    chip.title = `Not Available - insufficient ${data.ingredient || 'ingredient'}`;
                    // if it was pre-selected for some reason, deselect it
                    if (chip.classList.contains('selected')) {
                        chip.classList.remove('selected');
                        modalSelectedAddons.delete(addon.id);
                        updateModalPrice();
                        showToast(`${addon.label} is not available at this quantity`, 'warn');
                    }
                } else {
                    chip.classList.remove('unavailable');
                    chip.removeAttribute('aria-disabled');
                    chip.tabIndex = 0;
                    chip.style.pointerEvents = '';
                    chip.title = '';
                }
            }catch(e){
                console.warn('Addon availability check failed for', addon.id, e);
            }
        })(div, a);
    });
}

// Re-check addon availability when quantity or size changes
async function recheckAddonAvailability() {
    if (!modalItem || !modalItem.id) return;
    const container = document.getElementById('modalAddons');
    if (!container) return;
    const chips = container.querySelectorAll('.addon-chip');
    if (!chips || !chips.length) return;

    const sizeToCheck = modalSelectedSize || 'R';
    const qtyToCheck = modalQtyVal || 1;

    for (const chip of chips) {
        const aid = chip.dataset.id;
        if (!aid) continue;
        try {
            const resp = await fetch(`?check_addon=1&addon_id=${encodeURIComponent(aid)}&item_id=${encodeURIComponent(modalItem.id||'')}&size=${encodeURIComponent(sizeToCheck)}&qty=${encodeURIComponent(qtyToCheck)}`);
            if(!resp || !resp.ok) continue;
            const data = await resp.json();
            if (data && data.available === false) {
                chip.classList.add('unavailable');
                chip.setAttribute('aria-disabled', 'true');
                chip.tabIndex = -1;
                chip.style.pointerEvents = 'none';
                chip.title = `Not Available - insufficient ${data.ingredient || 'ingredient'}`;
                if (chip.classList.contains('selected')) {
                    chip.classList.remove('selected');
                    modalSelectedAddons.delete(aid);
                    updateModalPrice();
                    showToast(`${chip.textContent.split('\n')[0].trim()} is no longer available at this quantity`, 'warn');
                }
            } else {
                chip.classList.remove('unavailable');
                chip.removeAttribute('aria-disabled');
                chip.tabIndex = 0;
                chip.style.pointerEvents = '';
                chip.title = '';
            }
        } catch (e) {
            console.warn('Addon recheck failed for', aid, e);
        }
    }
}

function findAddonById(aid){
    const id = (aid || '').toString();
    let addon = ADDONS.find(x => x.id === id) || SPECIAL_ADDONS.find(x => x.id === id);
    if(!addon){
        if(id === 'honey_butter'){
            addon = { id: 'honey_butter', label: 'Honey Butter', price: 5 };
        } else if (id === 'extra_garlic_sauce'){
            addon = { id: 'extra_garlic_sauce', label: 'Extra Garlic Sauce', price: 20 };
        }
    }
    return addon || null;
}

function mapAddonNameToId(name){
    if(!name) return null;
    const n = name.toString().trim().toLowerCase();
    const a1 = ADDONS.find(x => x.label.toString().toLowerCase() === n || x.id.toString().toLowerCase() === n);
    if(a1) return a1.id;
    const a2 = SPECIAL_ADDONS.find(x => x.label.toString().toLowerCase() === n || x.id.toString().toLowerCase() === n);
    if(a2) return a2.id;
    if(n === 'honey butter' || n === 'honey_butter') return 'honey_butter';
    if(n === 'extra garlic sauce' || n === 'extra_garlic_sauce') return 'extra_garlic_sauce';
    if(n === 'oat milk' || n === 'oat_milk') return 'oat milk';
    if(n === 'extra espresso shot' || n === 'extra_espresso_shot') return 'extra espresso shot';
    return null;
}

function normalizeSize(raw, category){
    if(!raw && !category) return null;
    let s = (raw || '').toString().trim().toLowerCase();
    if(!s) return null;
    s = s.replace(/[()\[\]\/,:]/g, ' ');
    s = s.replace(/size\s*[:\-]?/g, '');
    s = s.replace(/\s+/g, ' ').trim();

    if(/^[0-9]+$/.test(s)) return s;

    if(['r','reg','regular','small','s','regular size','rsize'].includes(s)) return 'R';
    if(['l','large','lg','large size','lsize'].includes(s)) return 'L';

    if(s.indexOf('reg') !== -1) return 'R';
    if(s.indexOf('lar') !== -1 || s.indexOf(' lg') !== -1 || s.indexOf('large') !== -1) return 'L';

    const first = s.charAt(0).toUpperCase();
    if(first === 'R' || first === 'L' || first === 'S') return first;

    return null;
}

function changeModalQty(val){ 
    modalQtyVal=Math.max(1,modalQtyVal+val); 
    document.getElementById('modalQty').textContent=modalQtyVal; 
    updateModalPrice(); 
    // Re-check flavor availability with new quantity
    recheckFlavorAvailability();
    // Re-check base ingredient availability with new quantity
    recheckBaseAvailability();
    // Re-check addon availability as well
    recheckAddonAvailability();
}

// Re-check flavor availability when quantity changes
async function recheckFlavorAvailability() {
    if (!modalItem || !modalItem.id) return;
    
    const container = document.getElementById('modalFlavors');
    if (!container) return;
    
    const flavorButtons = container.querySelectorAll('button[data-flavor]');
    if (!flavorButtons.length) return;
    
    const sizeToCheck = modalSelectedSize || 'R';
    const qtyToCheck = modalQtyVal || 1;
    
    for (const btn of flavorButtons) {
        const label = btn.dataset.flavor;
        if (label === 'PLAIN') continue;
        
        try {
            const resp = await fetch(`?check_flavor=1&flavor=${encodeURIComponent(label)}&item_id=${modalItem.id}&size=${sizeToCheck}&qty=${qtyToCheck}`);
            const data = await resp.json();
            
            if (data.available === false) {
                btn.classList.add('unavailable');
                btn.disabled = true;
                btn.title = `Not Available - Need ${data.total_needed || data.needed}g but insufficient stock of ${data.ingredient || 'ingredient'}`;
                
                // If this was the selected flavor, show warning and switch to PLAIN if available
                if (btn.classList.contains('selected')) {
                    showToast(`${label} is no longer available at this quantity`, 'warn');
                    const plainBtn = container.querySelector('button[data-flavor="PLAIN"]');
                    if (plainBtn) plainBtn.click();
                }
            } else {
                btn.classList.remove('unavailable');
                btn.disabled = false;
                btn.title = '';
            }
        } catch (e) {
            console.warn('Flavor recheck failed for', label, e);
        }
    }
}

// Re-check base ingredient availability when quantity or size changes
async function recheckBaseAvailability() {
    if (!modalItem || !modalItem.id) return;
    
    const sizeToCheck = modalSelectedSize || 'R';
    const qtyToCheck = modalQtyVal || 1;
    const addBtn = document.querySelector('#itemModal button[onclick="addModalItemToCart()"]');
    
    if (!addBtn) return;
    
    try {
        const resp = await fetch(`?check_base_availability=1&item_id=${modalItem.id}&size=${sizeToCheck}&qty=${qtyToCheck}&temp=${encodeURIComponent(modalSelectedTemp||'')}`);
        const data = await resp.json();
        
        if (data.available === false) {
            addBtn.disabled = true;
            addBtn.style.opacity = '0.5';
            addBtn.style.cursor = 'not-allowed';
            
            const reasons = data.insufficient.map(ing => 
                `${ing.name} (need ${ing.needed}, have insufficient)`
            ).join(', ');
            
            showToast(`Cannot add ${qtyToCheck}× - insufficient base ingredients: ${reasons}`, 'warn', 5000);
        } else {
            addBtn.disabled = false;
            addBtn.style.opacity = '1';
            addBtn.style.cursor = 'pointer';
        }
    } catch (e) {
        console.warn('Base availability recheck failed:', e);
        // On error, allow adding (fail open)
        addBtn.disabled = false;
        addBtn.style.opacity = '1';
        addBtn.style.cursor = 'pointer';
    }
}

function updateModalPrice(){
    let price = 0;

    const itemNameUpper = (modalItem && modalItem.name) ? modalItem.name.toString().toUpperCase() : '';
    const isGenericFoodNoSize = (modalItem.category_type?.toLowerCase() === 'food')
                                && itemNameUpper !== 'CHEESE STICKS'
                                && itemNameUpper !== 'HASH BROWN'
                                && itemNameUpper !== 'FRIES';

    if (isGenericFoodNoSize) {
        price = parseFloat(modalItem.regular || modalItem.large || modalItem.price || 0);
    }
    else {
        const sizeBtn = document.querySelector('#modalSizes .size-option.selected');
        if (sizeBtn) {
            price = parseFloat(sizeBtn.dataset.price || 0);
        } else {
            price = parseFloat(modalItem.regular || modalItem.large || modalItem.price || 0);
        }
    }

    if (modalSelectedFlavor) {
        const flavorUpper = modalSelectedFlavor.toString().toUpperCase().trim();
        if (flavorUpper === 'HONEY BUTTER') {
            price += 5;
        }
    }

    modalSelectedAddons.forEach(aid => {
        const addon = findAddonById(aid);
        if (addon) {
            const addonPrice = parseFloat(addon.price || 0);
            price += addonPrice;
        }
    });

    price = price * modalQtyVal;
    const finalPrice = parseFloat(price.toFixed(2));
    
    document.getElementById('modalPrice').textContent = '₱' + finalPrice.toFixed(2);
}

function closeItemModal(){ 
    document.getElementById('itemModal').style.display='none';
    document.getElementById('itemModal').setAttribute('aria-hidden', 'true');
    editingKey = null;
    const addBtn = document.querySelector('#itemModal button[onclick="addModalItemToCart()"]');
    if(addBtn) addBtn.textContent = 'Add to Cart';
}

function renderCart() {
    const body = document.getElementById('receiptBody');
    const totalEl = document.getElementById('totalAmount');
    body.innerHTML = '';
    let total = 0;

    const keys = Array.isArray(cartOrder) && cartOrder.length ? cartOrder : Object.keys(cart || {});
    keys.forEach((key) => {
        const item = cart[key];
        if (!item) return;
        const itemTotal = item.price;
        total += itemTotal;
        
        let desc = `${item.qty} × ${item.name}`;
        
        const itemNameUpper = (item.name || '').toUpperCase();
        const catType = (item.category_type || '').toString().toLowerCase();

        if (catType === 'drinks' && item.size) {
            if (item.size === 'R') desc += ` (R)`;
            else if (item.size === 'L') desc += ` (L)`;
        }
        else if (itemNameUpper === 'FRIES') {
            if (item.size === 'R') desc += ` (R)`;
            else if (item.size === 'L') desc += ` (L)`;
        }
        else if (itemNameUpper === 'CHEESE STICKS') {
            if (item.size === '10') desc += ` (10 pcs)`;
            else if (item.size === '15') desc += ` (15 pcs)`;
        }
        else if (itemNameUpper === 'HASH BROWN') {
            if (item.size === '2') desc += ` (2 pcs)`;
            else if (item.size === '3') desc += ` (3 pcs)`;
        }
        
        if (item.temp) desc += ` [${item.temp}]`;
        if (item.flavor) desc += ` [${item.flavor}]`;

        if (item.addon_names && item.addon_names.length > 0) {
            desc += ` + ${item.addon_names.join(', ')}`;
        }

        const div = document.createElement('div');
        div.className = 'r-item';
        div.style.display = 'flex';
        div.style.flexDirection = 'column';
        div.style.gap = '8px';
        
        const topRow = document.createElement('div');
        topRow.style.display = 'flex';
        topRow.style.justifyContent = 'space-between';
        topRow.style.alignItems = 'center';
        topRow.innerHTML = `<div style="flex:1;">${desc}</div><div style="font-weight:700;">₱${itemTotal.toFixed(2)}</div>`;
        
        const buttonsRow = document.createElement('div');
        buttonsRow.style.display = 'flex';
        buttonsRow.style.gap = '6px';
        buttonsRow.style.justifyContent = 'flex-end';
        
        const editBtn = document.createElement('button');
        editBtn.textContent = 'Edit';
        editBtn.style.cssText = 'padding:4px 8px; border-radius:6px; border:none; background:#f0f7f4; color:#0b3b2e; font-weight:700; font-size:12px; cursor:pointer;';
        editBtn.onclick = () => openEditModal(key);
        
        const deleteBtn = document.createElement('button');
        deleteBtn.textContent = 'Delete';
        deleteBtn.style.cssText = 'padding:4px 8px; border-radius:6px; border:none; background:#f8d7da; color:#8a1f1f; font-weight:700; font-size:12px; cursor:pointer;';
        deleteBtn.onclick = () => deleteCartItem(key);
        
        buttonsRow.appendChild(editBtn);
        buttonsRow.appendChild(deleteBtn);
        
        div.appendChild(topRow);
        div.appendChild(buttonsRow);
        body.appendChild(div);
    });
    
    totalEl.textContent = total.toFixed(2);
}

function deleteCartItem(key) {
    if (!key || !cart[key]) return;
    pendingDeleteKey = key;
    const item = cart[key];
    let desc = `${item.qty} × ${item.name}`;
    if (item.size) {
        if (item.size === 'R' || item.size === 'L') desc += ` (${item.size})`;
        else desc += ` (${item.size})`;
    }
    if (item.flavor) desc += ` [${item.flavor}]`;
    if (item.addon_names && item.addon_names.length) desc += ` + ${item.addon_names.join(', ')}`;

    const modal = document.getElementById('confirmDeleteModal');
    if (modal) {
        const textEl = document.getElementById('confirmDeleteItem');
        if (textEl) textEl.textContent = desc;
        modal.style.display = 'flex';
    } else {
        if (!confirm('Tinatanggal mo ang item na ito. Sigurado ka ba?')) return;
        performDelete(key);
    }
}

function confirmDelete(){
    if (!pendingDeleteKey) return;
    performDelete(pendingDeleteKey);
    pendingDeleteKey = null;
    const modal = document.getElementById('confirmDeleteModal');
    if (modal) modal.style.display = 'none';
}

function cancelDelete(){
    pendingDeleteKey = null;
    const modal = document.getElementById('confirmDeleteModal');
    if (modal) modal.style.display = 'none';
}

function performDelete(key){
    if (!key || !cart[key]) return;
    delete cart[key];
    const idx = cartOrder.indexOf(key);
    if (idx !== -1) cartOrder.splice(idx, 1);
    saveCart();
    renderCart(); function calculateChange() { const totalText = document.getElementById("totalAmount")?.textContent || "0"; const total = parseFloat(totalText) || 0; const amountInput = document.getElementById("amountPaidInput"); const changeEl = document.getElementById("changeAmount"); if (!amountInput || !changeEl) return; const amountPaid = parseFloat(amountInput.value) || 0; const change = amountPaid - total; if (change < 0) { changeEl.textContent = "0.00"; changeEl.style.color = "#d32f2f"; } else { changeEl.textContent = "" + change.toFixed(2); changeEl.style.color = "#0b3b2e"; } } document.addEventListener("DOMContentLoaded", function() { const amountInput = document.getElementById("amountPaidInput"); if (amountInput) { amountInput.addEventListener("input", calculateChange); } });
}

function openEditModal(key) {
    const cartItem = cart[key];
    if (!cartItem) return;

    const meta = cartItem.item_meta || {
        id: cartItem.id,
        name: cartItem.name,
        img: cartItem.img || '',
        regular: cartItem.unit_price || cartItem.price || 0,
        large: cartItem.unit_price || cartItem.price || 0,
        price: cartItem.unit_price || cartItem.price || 0,
        category_name: cartItem.category_name || '',
        category_type: cartItem.category_type || ''
    };

    openItemModal(meta);

    if (cartItem.size) {
        const sizeBtn = document.querySelector(`#modalSizes .size-option[data-key="${cartItem.size}"]`);
        if (sizeBtn) sizeBtn.click();
        else {
            modalSelectedSize = cartItem.size;
        }
    }

    if (cartItem.temp) {
        const tempBtn = document.querySelector(`#modalTemperature .size-option[data-key="${cartItem.temp}"]`);
        if (tempBtn) tempBtn.click();
        else modalSelectedTemp = cartItem.temp;
    }

    if (cartItem.flavor) {
        const flavorBtn = Array.from(document.querySelectorAll('#modalFlavors .size-option')).find(b => b.dataset.flavor === cartItem.flavor);
        if (flavorBtn) flavorBtn.click();
        else modalSelectedFlavor = cartItem.flavor;
    }

    if (Array.isArray(cartItem.addons) && cartItem.addons.length > 0) {
        cartItem.addons.forEach(rawAid => {
            let aid = rawAid;
            if (typeof rawAid === 'string') {
                const mapped = mapAddonNameToId(rawAid);
                if (mapped) aid = mapped;
            }

            let chip = document.querySelector(`#modalAddons .addon-chip[data-id="${aid}"]`);
            if (!chip && typeof rawAid === 'string') {
                const lower = rawAid.toString().trim().toLowerCase();
                const chips = Array.from(document.querySelectorAll('#modalAddons .addon-chip'));
                chip = chips.find(c => c.textContent.toString().trim().toLowerCase().startsWith(lower));
            }

            if (chip && !chip.classList.contains('selected')) chip.click();
        });
    }

    modalQtyVal = cartItem.qty || 1;
    document.getElementById('modalQty').textContent = modalQtyVal;

    updateModalPrice();

    editingKey = key;
    const addBtn = document.querySelector('#itemModal button[onclick="addModalItemToCart()"]');
    if(addBtn) addBtn.textContent = 'Save Changes';
}

function saveCart() {
    sessionStorage.setItem('staff_cart', JSON.stringify(cart));
    sessionStorage.setItem('staff_cart_order', JSON.stringify(cartOrder));
}

function addModalItemToCart(){
    if(!modalItem) return;

    const itemNameUpper = (modalItem.name || '').toString().toUpperCase();
    if (
        (itemNameUpper === 'CHEESE STICKS' || itemNameUpper === 'HASH BROWN') &&
        !modalSelectedSize
    ) {
        showToast('Pumili muna ng quantity (pcs) bago i-add sa cart!', 'warn');
        return;
    }

    const catName = (modalItem.category_name || '').toString().toUpperCase();
    if (itemNameUpper === 'FRIES' && !modalSelectedSize) {
        showToast('Pumili muna ng size (Regular/Large) para sa Fries.', 'warn');
        return;
    }

    const isTempRequired = SPECIAL_ADDON_CATEGORIES.includes(catName);
    if (isTempRequired && !modalSelectedTemp) {
        showToast('Pumili muna ng temperature (Iced or Hot).', 'warn');
        return;
    }
    
    const isFlavorRequired = (catName === 'SNACKS' && itemNameUpper === 'FRIES') || (catName === 'PLATTERS');
    if (isFlavorRequired && !modalSelectedFlavor) {
        showToast('Pumili muna ng flavor.', 'warn');
        return;
    }

    const subtotalText = document.getElementById('modalPrice').textContent.replace('₱','').trim();
    const subtotal = parseFloat(subtotalText) || 0;
    const qtyToAdd = modalQtyVal || 1;
    const unit_price = qtyToAdd > 0 ? (subtotal / qtyToAdd) : 0;

    const tempKey = modalSelectedTemp ? '_' + modalSelectedTemp : '';
    const addonsKey = [...modalSelectedAddons].sort().join('_');
    const flavorKey = modalSelectedFlavor ? '_' + modalSelectedFlavor.replace(/\s+/g,'') : '';
    const key = modalItem.id + '_' + (modalSelectedSize||'S') + tempKey + flavorKey + '_' + addonsKey;

    if (editingKey) {
        if (editingKey !== key) {
            const idx = cartOrder.indexOf(editingKey);
            if (idx !== -1) cartOrder[idx] = key;
            else cartOrder.push(key);
            if (cart[editingKey]) delete cart[editingKey];
        }

        cart[key] = {
            id: modalItem.id,
            name: modalItem.name,
            size: modalSelectedSize,
            temp: modalSelectedTemp,
            flavor: modalSelectedFlavor || null,
            qty: qtyToAdd,
            addons: [...modalSelectedAddons],
            addon_names: [...modalSelectedAddons].map(aid => {
                const a = findAddonById(aid);
                return a ? a.label : aid;
            }),
            unit_price: parseFloat(unit_price.toFixed(2)),
            price: parseFloat(subtotal.toFixed(2)),
            category_name: modalItem.category_name || null,
            category_type: modalItem.category_type || null,
            item_meta: modalItem
        };

        editingKey = null;
    }
    else {
        if (cart[key]) {
            cart[key].qty += qtyToAdd;
            cart[key].price = parseFloat((cart[key].unit_price * cart[key].qty).toFixed(2));
        } else {
            cart[key] = {
                id: modalItem.id,
                name: modalItem.name,
                size: modalSelectedSize,
                temp: modalSelectedTemp,
                flavor: modalSelectedFlavor || null,
                qty: qtyToAdd,
                addons: [...modalSelectedAddons],
                addon_names: [...modalSelectedAddons].map(aid => {
                    const a = findAddonById(aid);
                    return a ? a.label : aid;
                }),
                unit_price: parseFloat(unit_price.toFixed(2)),
                price: parseFloat(subtotal.toFixed(2)),
                category_name: modalItem.category_name || null,
                category_type: modalItem.category_type || null,
                item_meta: modalItem
            };
            cartOrder.push(key);
        }
    }

    saveCart();
    closeItemModal();
    renderCart(); function calculateChange() { const totalText = document.getElementById("totalAmount")?.textContent || "0"; const total = parseFloat(totalText) || 0; const amountInput = document.getElementById("amountPaidInput"); const changeEl = document.getElementById("changeAmount"); if (!amountInput || !changeEl) return; const amountPaid = parseFloat(amountInput.value) || 0; const change = amountPaid - total; if (change < 0) { changeEl.textContent = "0.00"; changeEl.style.color = "#d32f2f"; } else { changeEl.textContent = "" + change.toFixed(2); changeEl.style.color = "#0b3b2e"; } } document.addEventListener("DOMContentLoaded", function() { const amountInput = document.getElementById("amountPaidInput"); if (amountInput) { amountInput.addEventListener("input", calculateChange); } });
}

// ===== inadd na design of receipt button =====
async function printOnlyReceipt(){
    try{
        const cartRaw = sessionStorage.getItem('staff_cart') || '{}';
        const cartOrderRaw = sessionStorage.getItem('staff_cart_order') || '[]';
        const cartObj = JSON.parse(cartRaw || '{}');
        const cartOrderArr = JSON.parse(cartOrderRaw || '[]');

        const keys = Array.isArray(cartOrderArr) && cartOrderArr.length ? cartOrderArr : Object.keys(cartObj || {});
        if (!keys.length) { showToast('Receipt is empty. Add items before printing.', 'warn'); return; }

        const items = keys.map(k => {
            const it = cartObj[k];
            return {
                id: it.id || null,
                name: it.name || '',
                qty: it.qty || 1,
                size: it.size || null,
                temp: it.temp || null,
                flavor: it.flavor || null,
                // Send addon IDs to server (more reliable for mapping to ingredients)
                addons: it.addons || it.addon_names || [],
                unit_price: it.unit_price || 0,
                total_price: it.price || 0
            };
        });

        const total = items.reduce((s,i)=>s + (parseFloat(i.total_price)||0), 0);

        const kioskNumber = sessionStorage.getItem('staff_cart_kiosk_number') || null;
        const kioskPayment = sessionStorage.getItem('staff_cart_kiosk_payment') || null;

        let paymentMethod = kioskPayment || null;
        let amountReceived = total;
        
        // Always show payment modal to get actual amount received
        const paymentData = await openPaymentModal(paymentMethod || 'Cash', total);
        if (!paymentData) { showToast('Payment method required.', 'warn'); return; }
        paymentMethod = paymentData.method;
        amountReceived = parseFloat(paymentData.amount) || total;

        const payload = {
            items: items,
            total: parseFloat(total.toFixed(2)),
            payment_method: paymentMethod,
            payment_received: amountReceived,
            kiosk_number: kioskNumber,
            source: kioskNumber ? 'kiosk' : 'counter',
            staff_id: STAFF_ID || null,
            staff_name: STAFF_NAME || null,
            timestamp: new Date().toISOString()
        };

        const resp = await fetch(window.location.pathname + '?save_order=1', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        }).catch(err => {
            console.error('Network error when sending save_order:', err);
            showToast('Failed to save order (network). Check console.', 'error');
            return null;
        });
        if (!resp) return;
        if(!resp.ok){
            const text = await resp.text().catch(()=>null);
            console.error('Save order request failed', resp.status, text);
            const short = (text && text.length>0) ? (text.slice(0,200) + (text.length>200 ? '...' : '')) : ('HTTP ' + resp.status);
            showToast('Failed to save order: ' + short, 'error');
            return;
        }

        let res = null;
        try{
            res = await resp.json();
        }catch(parseErr){
            const txt = await resp.text().catch(()=>null);
            console.error('Failed to parse save response as JSON', parseErr, txt);
            showToast('Failed to save order (bad response). See console.', 'error');
            return;
        }

        if(!res || !res.success){
            console.error('Save returned error', res);
            showToast('Failed to save order: ' + (res && res.error ? res.error : 'unknown'), 'error');
            return;
        }

        const orderNumber = res.order_number || res.order_num || res.order || '';
        // Prefer kiosk number (if loaded) for display on receipt. The server-generated number
        // will still be available in `orderNumber` but we won't overwrite the receipt display
        // when a kiosk number is present.
        const displayOrderNumber = (kioskNumber && kioskNumber.length) ? kioskNumber : orderNumber;

        // Sync on-screen hidden order number and local counter with server value only when
        // not loading from kiosk (i.e. kioskNumber absent). If kioskNumber is present, keep
        // the value entered by the user visible on the receipt.
        try {
            const hiddenOrdEl = document.getElementById('receiptOrderNumberHidden');
            if (hiddenOrdEl && displayOrderNumber) hiddenOrdEl.textContent = displayOrderNumber;

            if (!kioskNumber && orderNumber && orderNumber.indexOf('-') !== -1) {
                const parts = orderNumber.split('-');
                const suffix = parseInt(parts[1], 10);
                if (!isNaN(suffix)) {
                    // Keep local counter in sync so subsequent local increments are correct
                    sessionStorage.setItem('staff_local_counter', String(suffix));
                    customerCount = suffix; // update in-memory counter as well
                }
            }
        } catch (e) { console.warn('Failed to sync order number to UI/storage', e); }

const logoUrl = '<?php echo $uploadsWeb; ?>logo.jpg';
const shopName = 'MI AMORE';
const location = 'TUY, BATANGAS, PHILIPPINES';
const now = new Date();
const dateStr = now.toLocaleDateString();
const timeStr = now.toLocaleTimeString();

// Make sure payload.total is a number
const totalAmount = parseFloat(payload.total) || 0;

// Make sure payment received is a number - this is what customer gave
const paymentReceived = parseFloat(payload.payment_received) || 0;

// Get payment method from payload
const paymentMethodDisplay = payload.payment_method || 'Cash';

// Calculate change safely - Amount Gave minus Total Due
const change = (paymentReceived >= totalAmount) ? (paymentReceived - totalAmount) : 0;

// Debug: log values to console - log the actual payload too
console.log('=== RECEIPT DEBUG ===');
console.log('Payload:', payload);
console.log('Total Amount:', totalAmount, 'Type:', typeof totalAmount);
console.log('Payment Received:', paymentReceived, 'Type:', typeof paymentReceived);
console.log('Payment Method:', paymentMethodDisplay);
console.log('Change:', change);
console.log('=== END DEBUG ===');

let itemsHtml = '';
items.forEach(it => {
    let desc = `${it.name}`;
    if(it.size) desc += ` (${it.size})`;
    if(it.temp) desc += ` [${it.temp}]`;
    if(it.flavor) desc += ` [${it.flavor}]`;
    if(it.addons && it.addons.length) desc += `<br>+ ${it.addons.join(', ')}`;
    
    itemsHtml += `
        <tr>
            <td class="item-desc">${desc}</td>
            <td class="item-qty">${it.qty}x</td>
            <td class="item-price">₱${parseFloat(it.total_price).toFixed(2)}</td>
        </tr>
    `;
});

            const printedOrder = (displayOrderNumber && displayOrderNumber.indexOf('-') !== -1) ? displayOrderNumber.split('-')[0] : displayOrderNumber;
            // Prefer the displayOrderNumber (kiosk input if present, otherwise server order number)
            const orderNumberDisplay = (displayOrderNumber && displayOrderNumber.length) ? displayOrderNumber : printedOrder;
            // Remove dash for printed display so it becomes a single changing number, e.g. 191125025
            const orderNumberDisplayNoDash = orderNumberDisplay ? orderNumberDisplay.replace(/-/g, '') : printedOrder;
        // Get staff name from DOM (rendered by PHP) for printed receipt only
        const printedStaffNameEl = document.getElementById('receiptStaffName');
        const printedStaffName = (printedStaffNameEl && printedStaffNameEl.textContent) ? printedStaffNameEl.textContent.trim() : '';

        const receiptHtml = `
            <html>
            <head>
                <title>Receipt ${orderNumberDisplayNoDash}</title>
                <style>
                    * { margin: 0; padding: 0; box-sizing: border-box; }
                    body {
                        font-family: 'Courier New', Courier, monospace;
                        padding: 0;
                        background: #f0f0f0;
                    }
                    
                    .wrapper {
                        --printer-color: #dcdac4;
                        --printer-color-2: #c0beaa;
                        --receipt-color: #f5f5f5;
                        font-size: 14px;
                        position: relative;
                        user-select: none;
                        display: flex;
                        justify-content: center;
                        align-items: center;
                        min-height: 100vh;
                        padding: 20px;
                    }
                    
                    .receipt-wrapper {
                        position: relative;
                        filter: drop-shadow(0 4px 12px rgba(0,0,0,0.15));
                    }
                    
                    .receipt {
                        display: flex;
                        flex-direction: column;
                        gap: 0.8em;
                        padding: 20px;
                        width: 300px;
                        font-size: 0.85em;
                        font-family: 'Courier New', Courier, monospace;
                        font-weight: 400;
                        color: #333;
                        background-color: #f9f9f9;
                        border: 2px solid #dcdac4;
                        box-shadow: 0 8px 24px rgba(0,0,0,0.12);
                    }
                    
                    .receipt::before, .receipt::after {
                        --angle: 45deg;
                        content: "";
                        display: block;
                        position: absolute;
                        left: -2px;
                        right: -2px;
                        width: calc(100% + 4px);
                        height: 8px;
                        background: linear-gradient(
                            calc(var(--angle) * -1),
                            #f9f9f9 4px,
                            transparent 0
                        ), linear-gradient(
                            var(--angle),
                            #f9f9f9 4px,
                            transparent 0
                        );
                        background-position: 4px 0;
                        background-repeat: repeat-x;
                        background-size: 8px 8px;
                        background-color: #f9f9f9;
                    }
                    
                    .receipt::before { top: -8px; }
                    .receipt::after { bottom: -8px; --angle: 225deg; }
                    
                    .receipt-header {
                        text-align: center;
                        border-bottom: 2px dashed #999;
                        padding-bottom: 10px;
                        font-weight: 600;
                        font-size: 1.2em;
                    }
                    
                    .shop-name {
                        font-weight: 700;
                        font-size: 1.3em;
                        margin-bottom: 4px;
                    }
                    
                    .shop-details {
                        font-size: 0.8em;
                        color: #666;
                        line-height: 1.3;
                    }
                    
                    .receipt-subheader {
                        text-align: center;
                        font-size: 0.85em;
                        color: #555;
                        padding: 8px 0;
                        border-bottom: 1px dashed #ccc;
                    }
                    
                    .order-info {
                        display: flex;
                        justify-content: space-between;
                        font-size: 0.75em;
                        font-weight: 500;
                    }
                    
                    .receipt-table {
                        width: 100%;
                        border-collapse: collapse;
                        margin: 8px 0;
                        font-size: 0.9em;
                        line-height: 1.4;
                    }
                    
                    .receipt-table tr {
                        border-bottom: 1px dotted #ddd;
                    }
                    
                    .receipt-table td {
                        padding: 6px 2px;
                        text-align: left;
                    }
                    
                    .receipt-table td:last-child {
                        text-align: right;
                        font-weight: 500;
                    }
                    
                    .item-desc {
                        max-width: 180px;
                        word-wrap: break-word;
                        font-size: 0.85em;
                    }
                    
                    .item-qty {
                        width: 35px;
                        text-align: center;
                    }
                    
                    .item-price {
                        width: 50px;
                    }
                    
                    .receipt-divider {
                        border: none;
                        border-top: 2px dashed #333;
                        margin: 8px 0;
                        height: 0;
                    }
                    
                    .receipt-totals {
                        margin-top: 8px;
                        padding: 8px 0;
                        border-top: 1px dashed #999;
                    }
                    
                    .total-row {
                        display: flex;
                        justify-content: space-between;
                        padding: 6px 0;
                        font-weight: 500;
                    }
                    
                    .total-row.final {
                        font-size: 1.2em;
                        font-weight: 700;
                        border-top: 2px solid #333;
                        border-bottom: 2px solid #333;
                        padding: 8px 0;
                        margin: 8px 0;
                    }
                    
                    .payment-row {
                        display: flex;
                        justify-content: space-between;
                        font-size: 0.90em;
                        padding: 8px 0;
                        color: #333;
                        font-weight: 500;
                        border-bottom: 1px solid #ddd;
                    }
                    
                    .receipt-message {
                        text-align: center;
                        padding: 12px 0;
                        font-weight: 600;
                        font-size: 0.9em;
                        border-top: 1px dashed #ccc;
                        color: #333;
                    }
                    
                    .receipt-footer {
                        text-align: center;
                        font-size: 0.75em;
                        color: #888;
                        padding-top: 8px;
                        border-top: 1px dashed #ccc;
                    }
                    
                    @media print {
                        body { background: white; padding: 0; margin: 0; }
                        .wrapper { padding: 0; min-height: auto; background: white; }
                        .receipt { box-shadow: none; border: none; }
                        .receipt::before, .receipt::after { background: white; }
                    }
                </style>
            </head>
            <body>
                <div class="wrapper">
                    <div class="receipt-wrapper">
                        <div class="receipt">
                            <div class="receipt-header">
                                <div class="shop-name">${shopName}</div>
                                <div class="shop-details">
                                    ${location}<br>
                                    Ph: (123) 456-7890
                                </div>
                            </div>
                            
                            <div class="receipt-subheader">
                                <div class="order-info">
                                    <span>Order: ${orderNumberDisplayNoDash}</span>
                                    <span>${dateStr}</span>
                                </div>
                                <div class="order-info" style="margin-top: 4px;">
                                    <span>Time: ${timeStr}</span>
                                </div>
                                ${printedStaffName ? `<div style="text-align:center;margin-top:6px;font-weight:600;">Served by: ${printedStaffName}</div>` : ''}
                                ${kioskNumber ? `<div style="text-align:center;margin-top:6px;font-weight:700;">Kiosk Order: ${kioskNumber}</div>` : ''}
                            </div>
                            
                            <table class="receipt-table">
                                <tbody>
                                    <tr style="font-weight: 600; border-bottom: 1px solid #333;">
                                        <td class="item-desc">Item</td>
                                        <td class="item-qty">Qty</td>
                                        <td class="item-price">Price</td>
                                    </tr>
                                    ${itemsHtml}
                                </tbody>
                            </table>
                            
                            <hr class="receipt-divider">
                            
                            <div class="receipt-totals">
                            <div class="total-row">
                                <span>Subtotal:</span>
                                <span>₱${totalAmount.toFixed(2)}</span>
                            </div>
                            <div class="total-row final">
                                <span>TOTAL AMOUNT</span>
                                <span>₱${totalAmount.toFixed(2)}</span>
                            </div>
                            <div class="payment-row">
                                <span>Payment Method:</span>
                                <span>${(paymentMethodDisplay || 'N/A')}</span>
                            </div>
                            <div class="payment-row">
                                <span>Amount Received (Binayad):</span>
                                <span>₱${(paymentReceived || 0).toFixed(2)}</span>
                            </div>
                            <div class="payment-row">
                                <span>Change (Sukli):</span>
                                <span style="font-weight: 600;">₱${(change || 0).toFixed(2)}</span>
                            </div>

                            </div>

                            
                            <div class="receipt-message">
                                ✓ Thank you for ordering!
                            </div>
                            
                            <div class="receipt-footer">
                                Mi Amore Cafe<br>
                                ${now.toLocaleString()}
                            </div>
                        </div>
                    </div>
                </div>
            </body>
            </html>
        `;

        const w = window.open('', '_blank', 'width=380,height=640');
        if (!w) { showToast('Pop-up blocked. Allow popups to print.', 'error'); return; }
        w.document.open();
        w.document.write(receiptHtml);
        w.document.close();
        
        w.onload = function(){
            w.focus();
            w.print();
            try{
                cart = {};
                cartOrder = [];
                sessionStorage.removeItem('staff_cart');
                sessionStorage.removeItem('staff_cart_order');
                sessionStorage.removeItem('staff_cart_kiosk_number');
                sessionStorage.removeItem('staff_cart_kiosk_payment');
                renderCart(); function calculateChange() { const totalText = document.getElementById("totalAmount")?.textContent || "0"; const total = parseFloat(totalText) || 0; const amountInput = document.getElementById("amountPaidInput"); const changeEl = document.getElementById("changeAmount"); if (!amountInput || !changeEl) return; const amountPaid = parseFloat(amountInput.value) || 0; const change = amountPaid - total; if (change < 0) { changeEl.textContent = "0.00"; changeEl.style.color = "#d32f2f"; } else { changeEl.textContent = "" + change.toFixed(2); changeEl.style.color = "#0b3b2e"; } } document.addEventListener("DOMContentLoaded", function() { const amountInput = document.getElementById("amountPaidInput"); if (amountInput) { amountInput.addEventListener("input", calculateChange); } });
                // Show the full server order number in the success toast
                showToast('Order saved and receipt printed. Order#: ' + orderNumber, 'info');
            }catch(e){
                console.warn('Error clearing cart after print', e);
            }
        };

    }catch(err){
        console.error(err);
        showToast('Error printing receipt. See console.', 'error');
    }
}

async function loadKioskOrder(){
    const raw = document.getElementById('kioskOrderInput').value.trim();
    if(!raw){ showToast('Enter kiosk order number first.', 'warn'); return; }
    const num = raw.replace(/[^0-9]/g,'');
    if(!num){ showToast('Invalid order number. Use digits only.', 'warn'); return; }

    const replace = document.getElementById('kioskReplace').checked;

    try{
        const resp = await fetch(window.location.pathname + '?get_order=' + encodeURIComponent(num));
        if(!resp.ok){
            showToast('Order not found (file may not exist).', 'warn');
            return;
        }
        const data = await resp.json();
        try {
            sessionStorage.setItem('staff_cart_kiosk_number', num);
            const pm = data.payment_method || data.payment || data.paymentMethod || null;
            if (pm) sessionStorage.setItem('staff_cart_kiosk_payment', pm);
            else sessionStorage.removeItem('staff_cart_kiosk_payment');
            // Display the searched kiosk order number on the receipt (so printed receipt shows it)
            try {
                const ordEl = document.getElementById('receiptOrderNumberHidden');
                if (ordEl) ordEl.textContent = raw || num;
            } catch(e) { /* ignore DOM errors */ }
        } catch(e) {}
        
        const items = parseKioskOrderData(data);
        if(!items || items.length === 0){ showToast('Order file contains no items.', 'warn'); return; }

        if(replace){
            cart = {};
            cartOrder = [];
        }

        items.forEach(it => {
            const id = it.id || it.ItemID || it.item_id || null;
            const name = it.name || it.Name || it.item_name || 'Item';
            const qty = parseInt(it.qty || it.quantity || it.Qty || 1) || 1;
            const rawSize = (it.size || it.Size || (it.size_type||'') );
            const size = normalizeSize(rawSize, it.category_type || it.Category || it.category_name) || (rawSize ? rawSize.toString() : null);
            // If normalizeSize returned null but rawSize exists, log for debugging
            const rawSizeStr = rawSize ? rawSize.toString().trim() : '';
            if (rawSizeStr && !size) {
                console.warn('Unmatched size value from kiosk order (no R/L found):', rawSizeStr, 'for item', name);
            }
            const temp = it.temp || it.temperature || it.Temp || null;
            const flavor = it.flavor || it.Flavor || null;
                const addon_names = Array.isArray(it.addon_names) ? it.addon_names : (Array.isArray(it.addons) ? it.addons : []);
                const unit_price = parseFloat(it.unit_price || it.price || it.UnitPrice || 0) || 0;
                const price = parseFloat(it.price_total || it.total || (unit_price * qty)) || (unit_price * qty);

                // Normalize addon labels -> try to map to internal addon IDs, keep labels for display
                const addonLabels = addon_names.map(a => a.toString().trim()).filter(a => a.length>0);
                const addonsIds = addonLabels.map(lbl => mapAddonNameToId(lbl) || lbl);
                const addonNamesMapped = addonsIds.map(id => {
                    const a = findAddonById(id);
                    return a ? a.label : id;
                });
                const addonsKey = addonsIds.join('_');
            const tempKey = temp ? '_' + temp : '';
            const flavorKey = flavor ? '_' + flavor.replace(/\s+/g,'') : '';
            const keyBase = id ? id : name.replace(/\s+/g,'');
            const key = keyBase + '_' + (size||'S') + tempKey + flavorKey + '_' + addonsKey;

            if(cart[key]){
                cart[key].qty = (cart[key].qty || 0) + qty;
                cart[key].price = parseFloat((cart[key].unit_price * cart[key].qty).toFixed(2));
            } else {
                cart[key] = {
                    id: id,
                    name: name,
                    size: size || null,
                    temp: temp || null,
                    flavor: flavor || null,
                    qty: qty,
                    addons: addonsIds,
                    addon_names: addonNamesMapped,
                    unit_price: parseFloat(unit_price.toFixed(2)),
                    price: parseFloat(price.toFixed(2)),
                    category_name: it.category_name || it.Category || null,
                    category_type: it.category_type || it.Type || null,
                    item_meta: it
                };
                cartOrder.push(key);
            }
        });

        saveCart();
        renderCart(); function calculateChange() { const totalText = document.getElementById("totalAmount")?.textContent || "0"; const total = parseFloat(totalText) || 0; const amountInput = document.getElementById("amountPaidInput"); const changeEl = document.getElementById("changeAmount"); if (!amountInput || !changeEl) return; const amountPaid = parseFloat(amountInput.value) || 0; const change = amountPaid - total; if (change < 0) { changeEl.textContent = "0.00"; changeEl.style.color = "#d32f2f"; } else { changeEl.textContent = "" + change.toFixed(2); changeEl.style.color = "#0b3b2e"; } } document.addEventListener("DOMContentLoaded", function() { const amountInput = document.getElementById("amountPaidInput"); if (amountInput) { amountInput.addEventListener("input", calculateChange); } });
        showToast('Order loaded into receipt. You can edit items if needed.', 'info');

    }catch(err){
        console.error(err);
        showToast('Error loading order. See console for details.', 'error');
    }
}

// Try to extract item list from various kiosk JSON shapes
function parseKioskOrderData(data){
    if(!data) return [];
    // If response itself is array -> treat as items
    if(Array.isArray(data)) return data;
    // common shapes: { items: [...] } or { order: { items: [...] } }
    if(data.items && Array.isArray(data.items)) return data.items;
    if(data.order && data.order.items && Array.isArray(data.order.items)) return data.order.items;
    if(data.cart && Array.isArray(data.cart)) return data.cart;
    // Some kiosks may save under key 'order_items' or 'products'
    if(data.order_items && Array.isArray(data.order_items)) return data.order_items;
    if(data.products && Array.isArray(data.products)) return data.products;
    // fallback: if object keys look like numeric entries
    const values = Object.values(data).filter(v => Array.isArray(v) && v.length>0);
    if(values.length>0) return values[0];
    // No recognizable list
    return [];
}

// Initialization
// We need to initialize the cart from storage and then render it.
try {
    const savedCartRaw = sessionStorage.getItem('staff_cart');
    const savedOrderRaw = sessionStorage.getItem('staff_cart_order');
    const savedCart = savedCartRaw ? JSON.parse(savedCartRaw) : null;
    const savedOrder = savedOrderRaw ? JSON.parse(savedOrderRaw) : null;

    // If older format (array) was used, convert to map and preserve order
    if (Array.isArray(savedCart)) {
        cart = {};
        cartOrder = [];
        savedCart.forEach(item => {
             const key = item.id + '_' + (item.size||'S') + (item.temp ? '_'+item.temp : '') + (item.flavor ? '_'+item.flavor.replace(/\s+/g,'') : '') + '_' + (item.addons || []).sort().join('_');
             cart[key] = item;
             cartOrder.push(key);
        });
        saveCart(); // persist new structure
    } else if (savedCart && typeof savedCart === 'object') {
        cart = savedCart;
        // restore order if present, otherwise derive from keys
        cartOrder = Array.isArray(savedOrder) && savedOrder.length ? savedOrder : Object.keys(cart);
        // Normalize any addon labels stored from older formats: map labels -> ids where possible
        Object.keys(cart).forEach(k => {
            try {
                const entry = cart[k];
                if (entry && Array.isArray(entry.addons) && entry.addons.length>0) {
                    const mapped = entry.addons.map(a => mapAddonNameToId(a) || a);
                    entry.addons = mapped;
                    entry.addon_names = mapped.map(id => { const a = findAddonById(id); return a ? a.label : id; });
                }
                // Normalize saved sizes too so display uses (R)/(L)
                if (entry && entry.size) {
                    const norm = normalizeSize(entry.size, entry.category_type || entry.category_name);
                    if (norm) entry.size = norm;
                }
            } catch(e) { /* ignore per-entry errors */ }
        });
    } else {
        cart = {};
        cartOrder = [];
    }
} catch (e) {
    console.error("Error loading cart from session storage:", e);
    cart = {}; // Reset cart if loading fails
}

renderCart(); function calculateChange() { const totalText = document.getElementById("totalAmount")?.textContent || "0"; const total = parseFloat(totalText) || 0; const amountInput = document.getElementById("amountPaidInput"); const changeEl = document.getElementById("changeAmount"); if (!amountInput || !changeEl) return; const amountPaid = parseFloat(amountInput.value) || 0; const change = amountPaid - total; if (change < 0) { changeEl.textContent = "0.00"; changeEl.style.color = "#d32f2f"; } else { changeEl.textContent = "" + change.toFixed(2); changeEl.style.color = "#0b3b2e"; } } document.addEventListener("DOMContentLoaded", function() { const amountInput = document.getElementById("amountPaidInput"); if (amountInput) { amountInput.addEventListener("input", calculateChange); } });
</script>
</body>
</html>


