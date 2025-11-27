<?php
include 'db_connect.php';

// Include the functions from counter.php
function hasIngredientsAvailable($conn, $ingredientName, $requiredQty = 1) {
    // More robust parsing: pull rows and parse numeric portion of `quantity_pieces`
    $stmt = $conn->prepare("SELECT quantity_pieces, unit FROM stocks_ordered WHERE ingredient_name = ? AND status = 'Received' AND quantity_pieces IS NOT NULL");
    if (!$stmt) return false;

    $stmt->bind_param('s', $ingredientName);
    if (!$stmt->execute()) {
        $stmt->close();
        return false;
    }

    $result = $stmt->get_result();
    $total = 0.0;
    while ($r = $result->fetch_assoc()) {
        $qp = trim($r['quantity_pieces'] ?? '');
        // Extract numeric part (allow decimal point)
        $num = preg_replace('/[^0-9.\-]/', '', $qp);
        if ($num === '' || $num === '.' || $num === '-' ) continue;
        $val = floatval($num);
        $total += $val;
    }
    $stmt->close();

    return $total >= floatval($requiredQty);
}

function checkItemAvailability($conn, $itemId, $size = 'R', $checkBaseOnly = false) {
    $missingIngredients = [];
    // List of flavor powder ingredients to skip when checking base availability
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
    $normalizedReq = null;
    if ($req === 'R') $normalizedReq = 'regular';
    elseif ($req === 'L') $normalizedReq = 'large';
    elseif (preg_match('/^[0-9]+$/', $req)) $normalizedReq = $req; // numeric pcs
    else $normalizedReq = strtolower($req);

    echo "<h3>Checking availability for Item ID $itemId, Size: $size (normalized: $normalizedReq)</h3>\n";

    while ($ingredient = $result->fetch_assoc()) {
        $ingredientName = trim($ingredient['ingredient_name']);

        // Skip flavor powders if we're only checking base ingredients
        if ($checkBaseOnly && in_array($ingredientName, $flavorPowders)) {
            echo "- Skipping flavor powder: $ingredientName<br>\n";
            continue;
        }

        $rowSizeRaw = trim((string)($ingredient['size'] ?? ''));
        $includeRow = false;

        if ($rowSizeRaw === '' || strtolower($rowSizeRaw) === 'null') {
            // size not specified on ingredient row -> applies to all sizes
            $includeRow = true;
            echo "- Ingredient: $ingredientName (applies to all sizes)<br>\n";
        } else {
            // Normalize both row size and requested size for comparison
            // Extract numeric part (e.g., '2pcs' -> '2')
            $rowNumeric = preg_replace('/[^0-9]/', '', $rowSizeRaw);
            if ($rowNumeric !== '') {
                if ($normalizedReq === $rowNumeric) {
                    $includeRow = true;
                    echo "- Ingredient: $ingredientName (size match: $rowSizeRaw -> $rowNumeric)<br>\n";
                }
            } else {
                // Non-numeric sizes: compare known aliases (regular/large) or direct match
                $rowLower = strtolower($rowSizeRaw);
                if ($normalizedReq === 'regular' && (in_array($rowLower, ['r','reg','regular']))) {
                    $includeRow = true;
                    echo "- Ingredient: $ingredientName (regular size match: $rowSizeRaw)<br>\n";
                } elseif ($normalizedReq === 'large' && (in_array($rowLower, ['l','lg','large']))) {
                    $includeRow = true;
                    echo "- Ingredient: $ingredientName (large size match: $rowSizeRaw)<br>\n";
                } elseif ($normalizedReq === $rowLower) {
                    $includeRow = true;
                    echo "- Ingredient: $ingredientName (exact size match: $rowSizeRaw)<br>\n";
                } else {
                    echo "- Skipping ingredient: $ingredientName (size mismatch: need $normalizedReq, got $rowLower)<br>\n";
                }
            }
        }

        if (!$includeRow) continue; // skip ingredient rows that don't apply to requested size

        $qtyNeeded = floatval($ingredient['quantity_per_serving']);
        
        echo "&nbsp;&nbsp;Checking stock for $ingredientName (need: $qtyNeeded {$ingredient['unit']}): ";
        
        if (!hasIngredientsAvailable($conn, $ingredientName, $qtyNeeded)) {
            $missingIngredients[] = $ingredientName;
            echo "<span style='color:red'>INSUFFICIENT</span><br>\n";
        } else {
            echo "<span style='color:green'>OK</span><br>\n";
        }
    }

    $stmt->close();
    return $missingIngredients;
}

// Test Classic Iced Coffee (ItemID 1)
echo "<h2>Testing Classic Iced Coffee (ItemID 1)</h2>\n";

echo "<h3>Regular Size (R):</h3>\n";
$missingR = checkItemAvailability($conn, 1, 'R', true);
echo "Missing ingredients for Regular: ";
if (empty($missingR)) {
    echo "<span style='color:green'>NONE - AVAILABLE</span><br>\n";
} else {
    echo "<span style='color:red'>" . implode(', ', $missingR) . "</span><br>\n";
}

echo "<h3>Large Size (L):</h3>\n";
$missingL = checkItemAvailability($conn, 1, 'L', true);
echo "Missing ingredients for Large: ";
if (empty($missingL)) {
    echo "<span style='color:green'>NONE - AVAILABLE</span><br>\n";
} else {
    echo "<span style='color:red'>" . implode(', ', $missingL) . "</span><br>\n";
}

// Check individual ingredient availability
echo "<h2>Individual Ingredient Stock Check:</h2>\n";
$ingredients = ['Coffee', 'Creamer', 'Fructose', 'Regular Cup', 'Large Cup'];
foreach ($ingredients as $ing) {
    $available = hasIngredientsAvailable($conn, $ing, 1);
    $color = $available ? 'green' : 'red';
    $status = $available ? 'AVAILABLE' : 'NOT AVAILABLE';
    echo "$ing: <span style='color:$color'>$status</span><br>\n";
}

?>