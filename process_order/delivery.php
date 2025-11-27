<?php
session_name('STAFF_SESS');
session_start();
// ensure staff display name is available for navbar and templates
$staff_name = isset($_SESSION['username']) ? $_SESSION['username'] : '';
// Only staff can access
if (!isset($_SESSION['id']) || !isset($_SESSION['Role']) || $_SESSION['Role'] !== 'STAFF') {
    header('Location: ../login.php');
    exit();
}
include '../db_connect.php';
// Helper: format order timestamps consistently in Asia/Manila timezone
function format_order_timestamp($ts) {
    if (empty($ts)) return '';
    try {
        $dt = new DateTime($ts);
        $dt->setTimezone(new DateTimeZone('Asia/Manila'));
        return $dt->format('M j, Y g:i A');
    } catch (Exception $e) {
        return date('M j, Y g:i A', strtotime($ts));
    }
}
// --- Stock deduction helpers (used when accepting delivery orders) ---
function parse_numeric_qty($s) {
    if ($s === null) return 0.0;
    $n = preg_replace('/[^0-9\.]/', '', (string)$s);
    if ($n === '') return 0.0;
    return (float)$n;
}

function consumeStockForIngredient($conn, $ingredientName, $totalDeduction) {
    $remaining = (float)$totalDeduction;
    $logs = [];

    // Try deducting from stocks_ordered (Received batches) first
    $stmt = $conn->prepare("SELECT id, quantity_pieces FROM stocks_ordered WHERE ingredient_name = ? AND status = 'Received' ORDER BY id ASC");
    if ($stmt) {
        $stmt->bind_param('s', $ingredientName);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            if ($remaining <= 0) break;
            $rowQty = parse_numeric_qty($row['quantity_pieces']);
            if ($rowQty <= 0) continue;
            $use = min($rowQty, $remaining);
            $newQty = $rowQty - $use;
            // Update row
            $upd = $conn->prepare("UPDATE stocks_ordered SET quantity_pieces = ?, status = ? WHERE id = ?");
            if ($upd) {
                $newQtyStr = (string)$newQty;
                $newStatus = $newQty <= 0 ? 'Consumed' : 'Received';
                $upd->bind_param('ssi', $newQtyStr, $newStatus, $row['id']);
                $upd->execute();
                $upd->close();
            }
            $logs[] = "deducted {$use} from stocks_ordered id={$row['id']}";
            $remaining -= $use;
        }
        $stmt->close();
    }

    // If still remaining, attempt to deduct from fallback `stocks` table
    if ($remaining > 0) {
        $stmt2 = $conn->prepare("SELECT id, Quantity FROM stocks WHERE ingredient_name = ? ORDER BY id ASC");
        if ($stmt2) {
            $stmt2->bind_param('s', $ingredientName);
            $stmt2->execute();
            $res2 = $stmt2->get_result();
            while ($row2 = $res2->fetch_assoc()) {
                if ($remaining <= 0) break;
                $rowQty2 = parse_numeric_qty($row2['Quantity']);
                if ($rowQty2 <= 0) continue;
                $use2 = min($rowQty2, $remaining);
                $newQty2 = $rowQty2 - $use2;
                $upd2 = $conn->prepare("UPDATE stocks SET Quantity = ? WHERE id = ?");
                if ($upd2) {
                    $upd2->bind_param('di', $newQty2, $row2['id']);
                    $upd2->execute();
                    $upd2->close();
                }
                $logs[] = "deducted {$use2} from stocks id={$row2['id']}";
                $remaining -= $use2;
            }
            $stmt2->close();
        }
    }

    return ['remaining' => $remaining, 'logs' => $logs];
}

function deductStockForCart($conn, $cart) {
    $problemIngredients = [];
    if (!is_array($cart)) return ['ok' => true, 'problems' => []];

    foreach ($cart as $it) {
        // Detect item id, qty and size with flexible keys
        $itemId = $it['ItemID'] ?? $it['item_id'] ?? $it['id'] ?? null;
        $qty = $it['quantity'] ?? $it['qty'] ?? $it['Quantity'] ?? $it['q'] ?? 0;
        $size = $it['size'] ?? $it['Size'] ?? null;
        $flavor = $it['flavor'] ?? null;
        $qty = (float)$qty;
        error_log('[delivery] Processing cart item: ItemID=' . $itemId . ', qty=' . $qty . ', size=' . $size . ', flavor=' . $flavor);
        if (!$itemId || $qty <= 0) {
            error_log('[delivery] Skipping invalid cart item');
            continue;
        }
        
        // Normalize size for matching (R = regular, L = large)
        $normalizedSize = null;
        if ($size) {
            if (strtoupper($size) === 'R' || strtolower($size) === 'regular') {
                $normalizedSize = 'regular';
            } elseif (strtoupper($size) === 'L' || strtolower($size) === 'large') {
                $normalizedSize = 'large';
            }
        }

        // Query menuitemingredients for this item
        $stmt = $conn->prepare("SELECT ingredient_name, quantity_per_serving, size FROM menuitemingredients WHERE item_id = ?");
        if (!$stmt) {
            error_log('[delivery] Failed to prepare menuitemingredients query for item_id=' . $itemId);
            continue;
        }
        $stmt->bind_param('i', $itemId);
        $stmt->execute();
        $res = $stmt->get_result();
        $ingredientCount = 0;
        while ($row = $res->fetch_assoc()) {
            $ingredientCount++;
            $ingName = $row['ingredient_name'];
            $ingSize = $row['size'] ?? null;
            $perServing = parse_numeric_qty($row['quantity_per_serving']);
            
            error_log('[delivery] Found ingredient: ' . $ingName . ', qty_per_serving: ' . $perServing . ', size: ' . ($ingSize ?? 'null'));
            
            // Size matching logic
            if ($ingSize !== null && $normalizedSize !== null) {
                if (trim($ingSize) !== '' && trim($ingSize) !== $normalizedSize) {
                    error_log('[delivery] Skipping ingredient due to size mismatch: ingredient_size=' . $ingSize . ', item_size=' . $normalizedSize);
                    continue;
                }
            }
            
            // For flavored items, only consume base ingredients + the specific flavor
            $isPowder = strpos(strtolower($ingName), 'powder') !== false;
            if ($isPowder && $flavor) {
                // Only consume the powder that matches the flavor
                if (strpos(strtoupper($ingName), strtoupper($flavor)) === false) {
                    error_log('[delivery] Skipping powder ' . $ingName . ' (does not match flavor ' . $flavor . ')');
                    continue;
                }
            }
            
            $totalNeeded = $perServing * $qty;
            if ($totalNeeded <= 0) continue;

            error_log('[delivery] Consuming ' . $totalNeeded . ' of ingredient: ' . $ingName);
            $resConsume = consumeStockForIngredient($conn, $ingName, $totalNeeded);
            error_log('[delivery] Consume result for ' . $ingName . ': ' . json_encode($resConsume));
            if ($resConsume['remaining'] > 0) {
                $problemIngredients[$ingName] = $resConsume['remaining'];
            }
        }
        error_log('[delivery] Found ' . $ingredientCount . ' ingredients for item_id=' . $itemId);
        $stmt->close();
    }

    return ['ok' => empty($problemIngredients), 'problems' => $problemIngredients];
}
$uploadsDir = dirname(__DIR__) . '/uploads/';
$uploadsWeb = '/cafe/uploads/';

// Get delivery orders (JSON files that contain customer data).
// Include active orders and previously moved files in `deleted_json/` so delivered entries remain visible.
$deliveryOrders = [];
$ordersDir = $uploadsDir . 'orders/';
if (is_dir($ordersDir)) {
    // Helper: scan a directory for JSON delivery orders and append to $deliveryOrders
    $scanDirForOrders = function($dirPath, &$collector, $markFrom = null) {
        if (!is_dir($dirPath)) return;
        $files = scandir($dirPath);
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') continue;
            if (pathinfo($file, PATHINFO_EXTENSION) !== 'json') continue;
            $filePath = $dirPath . $file;
            $orderData = @json_decode(file_get_contents($filePath), true);
            if ($orderData && isset($orderData['customer']) && ($orderData['mode'] ?? '') === 'delivery') {
                if ($markFrom) $orderData['from_dir'] = $markFrom;
                $orderData['file'] = $file;
                $collector[] = $orderData;
            }
        }
    };

    // Scan active orders
    $scanDirForOrders($ordersDir, $deliveryOrders, 'active');

    // Also scan deleted_json so delivered orders that were moved are still visible
    $deletedJsonDir = $ordersDir . 'deleted_json/';
    if (is_dir($deletedJsonDir)) {
        $scanDirForOrders($deletedJsonDir, $deliveryOrders, 'deleted_json');
    }

    // Sort by timestamp (newest first)
    usort($deliveryOrders, function($a, $b) {
        return strtotime($b['timestamp']) - strtotime($a['timestamp']);
    });

    // Compute staff-specific delivered count (used for the Delivered tab badge)
    $staff_delivered_count = 0;
    $sess_staff_id = isset($_SESSION['id']) ? (int)$_SESSION['id'] : 0;
    $sess_staff_name = isset($staff_name) ? trim($staff_name) : '';
    foreach ($deliveryOrders as $od) {
        if (($od['status'] ?? '') !== 'delivered') continue;
        // match by staff_id or staff_name (case-insensitive)
        if ($sess_staff_id && isset($od['staff_id']) && $od['staff_id'] == $sess_staff_id) {
            $staff_delivered_count++;
            continue;
        }
        if (!empty($sess_staff_name) && (!empty($od['staff_name']) && strcasecmp(trim($od['staff_name']), $sess_staff_name) === 0)) {
            $staff_delivered_count++;
            continue;
        }
        if (!empty($sess_staff_name) && (!empty($od['staff']) && strcasecmp(trim($od['staff']), $sess_staff_name) === 0)) {
            $staff_delivered_count++;
            continue;
        }
    }
}

// Handle AJAX request to get order details
if (isset($_GET['get_order'])) {
    $orderNum = $_GET['get_order']; // Use full order_number directly
    $file = $ordersDir . $orderNum . '.json';
    $found = false;
    if (file_exists($file)) {
        $found = true;
        $content = file_get_contents($file);
    } else {
        // Fallback: check deleted_json folder
        $deletedJsonDir = $ordersDir . 'deleted_json/';
        $deletedFile = $deletedJsonDir . $orderNum . '.json';
        if (file_exists($deletedFile)) {
            $found = true;
            $content = file_get_contents($deletedFile);
        }
    }

    if ($found) {
        header('Content-Type: application/json');
        echo $content;
    } else {
        // Final fallback: try reading from DB (if implemented earlier)
        if (isset($conn) && $conn instanceof mysqli) {
            $stmt = $conn->prepare("SELECT o.*, c.FullName, c.Address, c.ContactNumber, c.Email FROM orders o LEFT JOIN customerregistration c ON o.CustomerRegistrationID = c.CustomerRegistrationID WHERE o.order_number = ? LIMIT 1");
            if ($stmt) {
                $stmt->bind_param('s', $orderNum);
                $stmt->execute();
                $res = $stmt->get_result();
                if ($row = $res->fetch_assoc()) {
                    // Build a JSON-like structure similar to the files
                    $orderData = [];
                    $orderData['order_number'] = $row['order_number'];
                    $orderData['timestamp'] = $row['created_at'];
                    $orderData['status'] = strtolower($row['delivery_status'] ?? 'delivered');
                    $orderData['payment'] = $row['payment_method'];
                    $orderData['total'] = $row['total_amount'];
                    $orderData['customer'] = [
                        'fullname' => $row['FullName'] ?? '',
                        'address' => $row['Address'] ?? '',
                        'contact' => $row['ContactNumber'] ?? '',
                        'email' => $row['Email'] ?? ''
                    ];
                    // Load items
                    $stmtItems = $conn->prepare("SELECT * FROM order_items WHERE order_id = ?");
                    if ($stmtItems) {
                        $stmtItems->bind_param('i', $row['id']);
                        $stmtItems->execute();
                        $resItems = $stmtItems->get_result();
                        $cart = [];
                        while ($it = $resItems->fetch_assoc()) {
                            $cart[] = [
                                'id' => $it['item_id'],
                                'name' => $it['name'],
                                'qty' => $it['qty'],
                                'size' => $it['size'],
                                'temp' => $it['temp'],
                                'flavor' => $it['flavor'],
                                'addons' => json_decode($it['addons'] ?? '[]', true),
                                'price' => $it['unit_price']
                            ];
                        }
                        $orderData['cart'] = $cart;
                        $stmtItems->close();
                    } else {
                        $orderData['cart'] = [];
                    }

                    header('Content-Type: application/json');
                    echo json_encode($orderData);
                    $stmt->close();
                    exit;
                }
                $stmt->close();
            }
        }

        http_response_code(404);
        echo json_encode(null);
    }
    exit;
}

// Handle check for new orders
if (isset($_GET['check_new'])) {
    $currentOrders = [];
    if (is_dir($ordersDir)) {
        $files = scandir($ordersDir);
        foreach ($files as $file) {
            if ($file !== '.' && $file !== '..' && pathinfo($file, PATHINFO_EXTENSION) === 'json') {
                $filePath = $ordersDir . $file;
                $orderData = json_decode(file_get_contents($filePath), true);
                if ($orderData && isset($orderData['customer']) && $orderData['mode'] === 'delivery') {
                    $currentOrders[] = $orderData;
                }
            }
        }
    }
    header('Content-Type: application/json');
    echo json_encode(['newOrders' => count($currentOrders)]);
    exit;
}

// Handle status updates (only specific order actions)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];

    // Only handle specific order status actions here; allow other POST actions (e.g., get_reviews) to be processed later
    if (in_array($action, ['accept_order', 'out_for_delivery', 'mark_delivered'], true)) {
        header('Content-Type: application/json');

        $order_number = $_POST['order_number'] ?? '';
        $file = $ordersDir . $order_number . '.json';
        if (file_exists($file)) {
            $orderData = json_decode(file_get_contents($file), true);
            
            if ($action === 'accept_order') {
                $orderData['status'] = 'processing';
                // Add estimated delivery time
                $estimatedTime = $_POST['estimated_delivery_time'] ?? '';
                if ($estimatedTime) {
                    $orderData['estimated_delivery_time'] = $estimatedTime;
                }
                // When an order is accepted, deduct required ingredients from stock
                if (isset($conn) && $conn instanceof mysqli) {
                    $cart = $orderData['cart'] ?? [];
                    error_log('[delivery] accept_order: Processing cart with ' . count($cart) . ' items');
                    $deductRes = deductStockForCart($conn, $cart);
                    error_log('[delivery] Stock deduction result: ' . json_encode($deductRes));
                    // record deduction outcome for auditing inside the JSON
                    $orderData['stock_deduction'] = [
                        'ok' => $deductRes['ok'] ?? false,
                        'problems' => $deductRes['problems'] ?? [],
                        'timestamp' => date('Y-m-d H:i:s')
                    ];
                } else {
                    error_log('[delivery] accept_order: No DB connection available for stock deduction');
                    $orderData['stock_deduction'] = ['ok' => false, 'problems' => ['no_db_connection'], 'timestamp' => date('Y-m-d H:i:s')];
                }
            } elseif ($action === 'out_for_delivery') {
                $orderData['status'] = 'out_for_delivery';
                // Add rider information
                $riderName = $_POST['rider_name'] ?? '';
                $riderContact = $_POST['rider_contact'] ?? '';
                if ($riderName && $riderContact) {
                    $orderData['rider'] = [
                        'name' => $riderName,
                        'contact' => $riderContact
                    ];
                    // Send immediate notification email to customer that order is out for delivery
                    try {
                        $custEmail = '';
                        if (!empty($orderData['customer']) && is_array($orderData['customer'])) {
                            $custEmail = trim($orderData['customer']['email'] ?? '');
                        }

                        if (!empty($custEmail) && filter_var($custEmail, FILTER_VALIDATE_EMAIL)) {
                            $phpmailerPath = __DIR__ . '/../menu_management/PHPMailer-master/src/';
                            if (file_exists($phpmailerPath . 'PHPMailer.php')) {
                                require_once $phpmailerPath . 'PHPMailer.php';
                                require_once $phpmailerPath . 'SMTP.php';
                                require_once $phpmailerPath . 'Exception.php';

                                $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
                                try {
                                    $mail->isSMTP();
                                    $mail->Host = 'smtp.gmail.com';
                                    $mail->SMTPAuth = true;
                                    $mail->Username = 'chedricbascoguin27@gmail.com';
                                    $mail->Password = 'gxxj mfsj dhkt wggo';
                                    $mail->SMTPSecure = \PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
                                    $mail->Port = 587;
                                    $mail->SMTPOptions = [
                                        'ssl' => [
                                            'verify_peer' => false,
                                            'verify_peer_name' => false,
                                            'allow_self_signed' => true
                                        ]
                                    ];

                                    $mail->setFrom('chedricbascoguin27@gmail.com', 'Mi Amore Cafe');
                                    $mail->addAddress($custEmail);
                                    $orderNumForEmail = $orderData['order_number'] ?? ($orderData['order'] ?? '');
                                    $mail->Subject = "Order {$orderNumForEmail} - Out for Delivery";
                                    $bodyHtml = "<p>Hi " . htmlspecialchars($orderData['customer']['fullname'] ?? '') . ",</p>" .
                                        "<p>Your order <strong>" . htmlspecialchars($orderNumForEmail) . "</strong> is now <strong>Out for Delivery</strong>.</p>" .
                                        "<p>Rider: <strong>" . htmlspecialchars($riderName) . "</strong><br/>Contact: " . htmlspecialchars($riderContact) . "</p>" .
                                        "<p>Thank you for ordering from Mi Amore Cafe. We'll update you once the order is delivered.</p>" .
                                        "<p>Regards,<br/>Mi Amore Cafe</p>";
                                    $bodyText = "Hi " . ($orderData['customer']['fullname'] ?? '') . ",\n\n" .
                                        "Your order " . ($orderNumForEmail) . " is now Out for Delivery.\n" .
                                        "Rider: " . $riderName . " (" . $riderContact . ")\n\n" .
                                        "Thank you for ordering from Mi Amore Cafe. Please wait for the delivery.\n\nRegards,\nMi Amore Cafe";

                                    $mail->isHTML(true);
                                    $mail->Body = $bodyHtml;
                                    $mail->AltBody = $bodyText;

                                    $mail->send();
                                    error_log('[delivery] Sent out_for_delivery email via SMTP to: ' . $custEmail . ' for order: ' . $orderNumForEmail);
                                } catch (Exception $me) {
                                    error_log('[delivery] PHPMailer SMTP send failed (out_for_delivery): ' . $me->getMessage());
                                }
                            } else {
                                // fallback to mail()
                                $subject = "Mi Amore Cafe - Order " . ($orderData['order_number'] ?? '') . " Out for Delivery";
                                $message = "Hi " . ($orderData['customer']['fullname'] ?? '') . "\n\n" .
                                    "Your order " . ($orderData['order_number'] ?? '') . " is now Out for Delivery.\n" .
                                    "Rider: " . $riderName . " (" . $riderContact . ")\n\n" .
                                    "Thank you for ordering from Mi Amore Cafe.\n\nRegards,\nMi Amore Cafe";
                                $headers = 'From: Mi Amore Cafe <no-reply@miamore.local>' . "\r\n" . 'X-Mailer: PHP/' . phpversion();
                                @mail($custEmail, $subject, $message, $headers);
                                error_log('[delivery] Sent out_for_delivery email via mail() to: ' . $custEmail);
                            }
                        }
                    } catch (Exception $e) {
                        error_log('[delivery] Exception while attempting to send out_for_delivery email: ' . $e->getMessage());
                    }
                }
            } elseif ($action === 'mark_delivered') {
                $orderData['status'] = 'delivered';
                // record which staff handled this delivery so the JSON retained in deleted_json
                $orderData['staff_id'] = isset($_SESSION['id']) ? $_SESSION['id'] : ($orderData['staff_id'] ?? null);
                $orderData['staff_name'] = isset($_SESSION['username']) ? $_SESSION['username'] : ($orderData['staff_name'] ?? ($orderData['staff'] ?? ''));
                // When marked delivered, persist order into relational DB tables `orders` and `order_items`.
                // Make sure DB connection is available via ../db_connect.php
                $dbSaved = false;
                if (isset($conn) && $conn instanceof mysqli) {
                    try {
                        // Lookup customer registration ID by fullname (if available)
                        $customer_fullname = $orderData['customer']['fullname'] ?? '';
                        $customer_id = null;
                        if ($customer_fullname !== '') {
                            $stmtCust = $conn->prepare("SELECT CustomerRegistrationID FROM customerregistration WHERE FullName = ? LIMIT 1");
                            if ($stmtCust) {
                                $stmtCust->bind_param('s', $customer_fullname);
                                $stmtCust->execute();
                                $resCust = $stmtCust->get_result();
                                if ($rowCust = $resCust->fetch_assoc()) {
                                    $customer_id = (int)$rowCust['CustomerRegistrationID'];
                                }
                                $stmtCust->close();
                            }
                        }

                        // Prepare order insert
                        $order_number = $orderData['order_number'] ?? '';
                        $total_amount = isset($orderData['total']) ? (float)$orderData['total'] : (float)($orderData['subtotal'] ?? 0);
                        $payment_method = $orderData['payment'] ?? ($orderData['payment_method'] ?? '');
                        $source = $orderData['mode'] ?? 'delivery';
                        $kiosk_number = null; // delivery orders have null kiosk
                        $staff_id = isset($_SESSION['id']) ? $_SESSION['id'] : null;
                        $staff_name = isset($_SESSION['username']) ? $_SESSION['username'] : ($staff_name ?? '');
                        $created_at = date('Y-m-d H:i:s');
                        $delivery_status = 'Delivered';
                        $delivery_fee = isset($orderData['delivery_fee']) ? (float)$orderData['delivery_fee'] : 0.0;
                        $notes = $orderData['notes'] ?? '';

                        $stmtOrder = $conn->prepare("INSERT INTO orders (CustomerRegistrationID, order_number, total_amount, payment_method, source, kiosk_number, staff_id, staff_name, created_at, delivery_status, delivery_fee, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                        if ($stmtOrder) {
                            // bind parameters (s for string, d for double, i for int)
                            $custBind = $customer_id !== null ? $customer_id : null;
                            // Correct type string: 12 parameters ->
                            // i (CustomerRegistrationID), s (order_number), d (total_amount), s (payment_method), s (source), s (kiosk_number),
                            // i (staff_id), s (staff_name), s (created_at), s (delivery_status), d (delivery_fee), s (notes)
                            $stmtOrder->bind_param('isdsssisssds', $custBind, $order_number, $total_amount, $payment_method, $source, $kiosk_number, $staff_id, $staff_name, $created_at, $delivery_status, $delivery_fee, $notes);
                            if ($stmtOrder->execute()) {
                                $insertedOrderId = $stmtOrder->insert_id;
                                // Mark that DB save succeeded so we can safely remove the JSON file later
                                $dbSaved = true;

                                // Insert order items
                                if (!empty($orderData['cart']) && is_array($orderData['cart'])) {
                                    $stmtItem = $conn->prepare("INSERT INTO order_items (order_id, item_id, name, qty, size, temp, flavor, addons, unit_price, total_price) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                                    if ($stmtItem) {
                                        foreach ($orderData['cart'] as $it) {
                                            $item_id = isset($it['id']) ? (int)$it['id'] : null;
                                            $name = $it['name'] ?? '';
                                            $qty = isset($it['qty']) ? (int)$it['qty'] : (int)($it['quantity'] ?? 1);
                                            $size = $it['size'] ?? null;
                                            $temp = $it['temp'] ?? null;
                                            $flavor = $it['flavor'] ?? null;
                                            $addons = isset($it['addons']) ? json_encode($it['addons']) : null;
                                            $unit_price = isset($it['unit_price']) ? (float)$it['unit_price'] : (float)($it['price'] ?? 0);
                                            $total_price = $unit_price * max(1, $qty);

                                            $stmtItem->bind_param('iisiisssdd', $insertedOrderId, $item_id, $name, $qty, $size, $temp, $flavor, $addons, $unit_price, $total_price);
                                            $stmtItem->execute();
                                        }
                                        $stmtItem->close();
                                    } else {
                                        error_log('[delivery] failed to prepare order_items statement: ' . ($conn->error ?? ''));
                                    }
                                }

                                // mark JSON that it was filed
                                $orderData['nafile'] = true;
                            } else {
                                error_log('[delivery] failed to insert order: ' . ($stmtOrder->error ?? ''));
                            }
                            $stmtOrder->close();
                        } else {
                            error_log('[delivery] failed to prepare orders statement: ' . ($conn->error ?? ''));
                        }
                    } catch (Exception $e) {
                        error_log('[delivery] exception while saving to DB: ' . $e->getMessage());
                    }
                } else {
                    error_log('[delivery] no DB connection available to save delivered order');
                }
            }
            
            // Safety: back up original file before writing and ensure order_number isn't lost
            $originalContent = file_get_contents($file);
            // If order_number key is missing in $orderData, attempt to restore from filename or POST
            if (!isset($orderData['order_number']) || $orderData['order_number'] === '') {
                // prefer value found in $order_number variable (from POST or order content)
                if (!empty($order_number)) {
                    $orderData['order_number'] = $order_number;
                } else {
                    // fallback: derive from filename
                    $derived = pathinfo($file, PATHINFO_FILENAME);
                    if ($derived) {
                        $orderData['order_number'] = $derived;
                    }
                }
            }

            // No backup `.bak` creation here — we prefer moving the file to `deleted_json/` after DB save.

            // Write to a temp file then rename for atomicity
            $tmpFile = $file . '.tmp';
            file_put_contents($tmpFile, json_encode($orderData, JSON_PRETTY_PRINT));
            rename($tmpFile, $file);

            // If the order was successfully saved into the relational DB, move the active JSON
            // to `uploads/orders/deleted_json/` so it is removed from active orders but retained.
            if (!empty($dbSaved) && $dbSaved === true) {
                $deletedDir = $ordersDir . 'deleted_json/';
                if (!is_dir($deletedDir)) {
                    @mkdir($deletedDir, 0755, true);
                }

                $base = basename($file);
                $deletedFile = $deletedDir . $base;
                if (file_exists($deletedFile)) {
                    $ts = date('YmdHis');
                    $deletedFile = $deletedDir . pathinfo($base, PATHINFO_FILENAME) . '-' . $ts . '.json';
                }

                // Prefer rename (move). If that fails, fallback to copy+unlink.
                if (@rename($file, $deletedFile)) {
                    error_log('[delivery] Moved order JSON to deleted_json: ' . $deletedFile);
                } else {
                    if (@copy($file, $deletedFile)) {
                        if (@unlink($file)) {
                            error_log('[delivery] Copied to deleted_json then removed original: ' . $deletedFile);
                        } else {
                            error_log('[delivery] Copied to deleted_json but failed to remove original: ' . $file);
                        }
                    } else {
                        error_log('[delivery] Failed to move or copy order JSON to deleted_json: ' . $file);
                    }
                }
            }

            // Email notifications are sent only from the explicit action handlers (e.g. when
            // the Out for Delivery button is clicked). The generic notification here was
            // removed to avoid duplicate or unintended sends for other actions.

            echo json_encode(['success' => true]);
        } else {
            echo json_encode(['success' => false, 'error' => 'Order not found']);
        }
        exit;
    }
    // If action is not one of the above, fall through so other POST handlers (e.g., get_reviews) can run
}

// get_customer_reviews (returns reviews for a specific customer email)
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_customer_reviews') {
    header('Content-Type: application/json');

    $email = trim($_POST['email'] ?? '');
    if (empty($email) || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['success' => false, 'error' => 'Invalid email']);
        exit;
    }

    $reviews = [];

    // Lookup customer id
    $stmt = $conn->prepare("SELECT CustomerRegistrationID FROM customerregistration WHERE Email = ? LIMIT 1");
    if ($stmt) {
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $res = $stmt->get_result();
        if ($row = $res->fetch_assoc()) {
            $customer_id = (int)$row['CustomerRegistrationID'];

            // Preferred analytics table
                // Restrict reviews to those handled by current staff only
                $staff_id = isset($_SESSION['id']) ? (int)$_SESSION['id'] : 0;
                $staff_name_s = $staff_name;
                $stmt2 = $conn->prepare("SELECT order_id, rider_name, star_rating, review_text, date_delivered, staff_id, staff_name FROM delivery_order_reviews WHERE customer_id = ? AND (staff_id = ? OR staff_name = ?) ORDER BY date_delivered DESC");
                if ($stmt2) {
                    $stmt2->bind_param('iis', $customer_id, $staff_id, $staff_name_s);
                    $stmt2->execute();
                    $res2 = $stmt2->get_result();
                    while ($r = $res2->fetch_assoc()) {
                        $reviews[] = $r;
                    }
                    $stmt2->close();
                }

            // Fallback to orders table if none found (restrict by staff where possible)
            if (empty($reviews)) {
                if ($staff_id) {
                    $stmt3 = $conn->prepare("SELECT order_number AS order_id, customer_rating AS star_rating, customer_review AS review_text, rating_timestamp AS date_delivered FROM orders WHERE CustomerRegistrationID = ? AND staff_id = ? AND customer_review IS NOT NULL ORDER BY rating_timestamp DESC");
                    if ($stmt3) {
                        $stmt3->bind_param('ii', $customer_id, $staff_id);
                        $stmt3->execute();
                        $res3 = $stmt3->get_result();
                        while ($r = $res3->fetch_assoc()) {
                            $reviews[] = $r;
                        }
                        $stmt3->close();
                    }
                } else {
                    $stmt3 = $conn->prepare("SELECT order_number AS order_id, customer_rating AS star_rating, customer_review AS review_text, rating_timestamp AS date_delivered FROM orders WHERE CustomerRegistrationID = ? AND customer_review IS NOT NULL ORDER BY rating_timestamp DESC");
                    if ($stmt3) {
                        $stmt3->bind_param('i', $customer_id);
                        $stmt3->execute();
                        $res3 = $stmt3->get_result();
                        while ($r = $res3->fetch_assoc()) {
                            // Only include if staff_name or staff_id matches current staff (if possible)
                            if ($staff_id && isset($r['staff_id']) && (int)$r['staff_id'] === $staff_id) {
                                $reviews[] = $r;
                            } elseif (!empty($staff_name_s) && isset($r['staff_name']) && $r['staff_name'] === $staff_name_s) {
                                $reviews[] = $r;
                            }
                        }
                        $stmt3->close();
                    }
                }
            }
        }
        $stmt->close();
    }

    echo json_encode(['success' => true, 'reviews' => $reviews]);
    exit;
}

// get_reviews (return reviews for the Reviews tab restricted to current staff)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'get_reviews') {
    header('Content-Type: application/json');

    // Limit reviews to those handled by the logged-in staff only
    $staff_id = isset($_SESSION['id']) ? (int)$_SESSION['id'] : 0;
    $staff_name_s = isset($staff_name) ? trim($staff_name) : '';

    $reviews = [];
    // 1) Primary source: orders table where this staff is assigned and customer_review exists
    if (isset($conn) && $conn instanceof mysqli) {
        $stmtOrders = $conn->prepare("SELECT o.order_number AS order_id, o.customer_rating AS star_rating, o.customer_review AS review_text, o.rating_timestamp AS date_delivered, c.FullName AS customer_name, o.staff_id, o.staff_name FROM orders o LEFT JOIN customerregistration c ON o.CustomerRegistrationID = c.CustomerRegistrationID WHERE (o.staff_id = ? OR o.staff_name = ?) AND o.customer_review IS NOT NULL ORDER BY o.rating_timestamp DESC");
        if ($stmtOrders) {
            $stmtOrders->bind_param('is', $staff_id, $staff_name_s);
            $stmtOrders->execute();
            $resOrders = $stmtOrders->get_result();
            while ($r = $resOrders->fetch_assoc()) {
                $reviews[] = [
                    'order_id' => $r['order_id'] ?? '',
                    'customer_name' => $r['customer_name'] ?? '',
                    'rider_name' => '',
                    'star_rating' => isset($r['star_rating']) ? (int)$r['star_rating'] : 0,
                    'review_text' => $r['review_text'] ?? '',
                    'date_delivered' => $r['date_delivered'] ?? ''
                ];
            }
            $stmtOrders->close();
        }
    }

    // If we found rows in orders, return them immediately
    if (!empty($reviews)) {
        echo json_encode(['success' => true, 'reviews' => $reviews]);
        exit;
    }

    // 2) Preferred source: analytics table `delivery_order_reviews` (staff-scoped)
    if (isset($conn) && $conn instanceof mysqli) {
        $stmt = $conn->prepare("SELECT order_id, customer_name, rider_name, star_rating, review_text, date_delivered, staff_id, staff_name FROM delivery_order_reviews WHERE (staff_id = ? OR staff_name = ?) ORDER BY date_delivered DESC");
        if ($stmt) {
            $stmt->bind_param('is', $staff_id, $staff_name_s);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($r = $res->fetch_assoc()) {
                $reviews[] = [
                    'order_id' => $r['order_id'] ?? '',
                    'customer_name' => $r['customer_name'] ?? '',
                    'rider_name' => $r['rider_name'] ?? '',
                    'star_rating' => isset($r['star_rating']) ? (int)$r['star_rating'] : 0,
                    'review_text' => $r['review_text'] ?? '',
                    'date_delivered' => $r['date_delivered'] ?? ($r['created_at'] ?? '')
                ];
            }
            $stmt->close();
        }
    }

    // 2) Fallback: scan moved/active JSON orders for delivered items handled by this staff
    if (empty($reviews) && !empty($deliveryOrders) && is_array($deliveryOrders)) {
        foreach ($deliveryOrders as $o) {
            if (($o['status'] ?? '') !== 'delivered') continue;

            $matched = false;
            if ($staff_id && isset($o['staff_id']) && (int)$o['staff_id'] === $staff_id) $matched = true;
            if (!$matched && $staff_name_s !== '') {
                if (!empty($o['staff_name']) && strcasecmp(trim($o['staff_name']), $staff_name_s) === 0) $matched = true;
                if (!$matched && !empty($o['staff']) && strcasecmp(trim($o['staff']), $staff_name_s) === 0) $matched = true;
            }

            if ($matched) {
                $hasRating = isset($o['customer_rating']) && (int)$o['customer_rating'] > 0;
                $hasReview = isset($o['customer_review']) && trim($o['customer_review']) !== '';
                if ($hasRating || $hasReview) {
                    // safe customer name
                    $cust_name = '';
                    if (isset($o['customer'])) {
                        if (is_array($o['customer'])) {
                            $cust_name = $o['customer']['fullname'] ?? $o['customer']['FullName'] ?? '';
                        } elseif (is_string($o['customer'])) {
                            $cust_name = $o['customer'];
                        }
                    }

                    // safe rider name
                    $rider_name = '';
                    if (isset($o['rider'])) {
                        if (is_array($o['rider'])) {
                            $rider_name = $o['rider']['name'] ?? $o['rider']['rider_name'] ?? '';
                        } elseif (is_string($o['rider'])) {
                            $rider_name = $o['rider'];
                        }
                    }

                    $reviews[] = [
                        'order_id' => $o['order_number'] ?? ($o['file'] ?? ''),
                        'customer_name' => $cust_name,
                        'rider_name' => $rider_name,
                        'star_rating' => isset($o['customer_rating']) ? (int)$o['customer_rating'] : 0,
                        'review_text' => $o['customer_review'] ?? '',
                        'date_delivered' => $o['timestamp'] ?? ''
                    ];
                }
            }
        }
    }

    // 3) Final fallback: check `orders` table for customer_rating/customer_review saved with staff info
    if (empty($reviews) && isset($conn) && $conn instanceof mysqli) {
        $stmt2 = $conn->prepare("SELECT order_number AS order_id, customer_rating AS star_rating, customer_review AS review_text, rating_timestamp AS date_delivered, staff_id, staff_name FROM orders WHERE (staff_id = ? OR staff_name = ?) AND customer_review IS NOT NULL ORDER BY rating_timestamp DESC");
        if ($stmt2) {
            $stmt2->bind_param('is', $staff_id, $staff_name_s);
            $stmt2->execute();
            $res2 = $stmt2->get_result();
            while ($r = $res2->fetch_assoc()) {
                $reviews[] = [
                    'order_id' => $r['order_id'] ?? '',
                    'customer_name' => '',
                    'rider_name' => '',
                    'star_rating' => isset($r['star_rating']) ? (int)$r['star_rating'] : 0,
                    'review_text' => $r['review_text'] ?? '',
                    'date_delivered' => $r['date_delivered'] ?? ''
                ];
            }
            $stmt2->close();
        }
    }

    echo json_encode(['success' => true, 'reviews' => $reviews]);
    exit;
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Delivery Orders - Staff Panel</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <style>
        :root {
            --primary-color: #81c784;
            --secondary-color: #66bb6a;
            --accent-color: #4caf50;
            --warning-color: #ff9800;
            --success-color: #4caf50;
            --info-color: #2196f3;
            --light-bg: #ffffff;
            --dark-text: #2e7d32;
            --shadow: 0 4px 20px rgba(0,0,0,0.08);
            --shadow-hover: 0 8px 30px rgba(0,0,0,0.15);
        }

        body {
            background: linear-gradient(135deg, #e8f5e8 0%, #f1f8e9 100%);
            min-height: 100vh;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
        }

        .navbar {
            background: linear-gradient(135deg, var(--primary-color) 0%, var(--secondary-color) 100%) !important;
            box-shadow: var(--shadow);
            border-bottom: 3px solid var(--accent-color);
        }

        .navbar-brand {
            font-weight: 700;
            font-size: 1.5rem;
            color: white !important;
        }

        .navbar-brand i {
            margin-right: 10px;
        }

        .main-container {
            background: rgba(255, 255, 255, 0.98);
            border-radius: 20px;
            box-shadow: var(--shadow);
            margin: 20px;
            padding: 30px;
            backdrop-filter: blur(10px);
        }

        .page-title {
            color: var(--dark-text);
            font-weight: 700;
            font-size: 2.5rem;
            margin-bottom: 30px;
            text-align: center;
            background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
            background-clip: text;
        }

        .nav-tabs {
            border: none;
            background: rgba(255, 255, 255, 0.9);
            border-radius: 15px;
            padding: 10px;
            box-shadow: var(--shadow);
        }

        .nav-tabs .nav-link {
            border: none;
            color: var(--dark-text);
            font-weight: 600;
            padding: 12px 20px;
            margin: 0 5px;
            border-radius: 10px;
            transition: all 0.3s ease;
            position: relative;
            overflow: hidden;
        }

        .nav-tabs .nav-link:before {
            content: '';
            position: absolute;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100%;
            background: linear-gradient(90deg, transparent, rgba(255,255,255,0.3), transparent);
            transition: left 0.5s;
        }

        .nav-tabs .nav-link:hover:before {
            left: 100%;
        }

        .nav-tabs .nav-link.active {
            background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
            color: white;
            box-shadow: var(--shadow);
        }

        .nav-tabs .badge {
            font-size: 0.75rem;
            padding: 4px 8px;
            border-radius: 20px;
            margin-left: 8px;
        }

        .order-card {
            background: white;
            border: none;
            border-radius: 15px;
            box-shadow: var(--shadow);
            transition: all 0.3s ease;
            cursor: pointer;
            overflow: hidden;
            position: relative;
        }

        .order-card:hover {
            transform: translateY(-8px);
            box-shadow: var(--shadow-hover);
        }

        .order-card.new {
            border-left: 4px solid var(--success-color);
            animation: slideIn 0.5s ease-out;
        }

        .order-card.new::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 4px;
            height: 100%;
            background: linear-gradient(to bottom, var(--success-color), var(--accent-color));
        }

        .status-badge {
            position: absolute;
            top: 15px;
            right: 15px;
            z-index: 10;
        }

        .status-badge .badge {
            font-size: 0.75rem;
            padding: 6px 12px;
            border-radius: 20px;
            font-weight: 600;
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }

        .card-body {
            padding: 25px;
        }

        .card-title {
            color: var(--dark-text);
            font-weight: 700;
            font-size: 1.1rem;
            margin-bottom: 15px;
        }

        .card-text {
            color: #555;
            line-height: 1.6;
        }

        .card-text strong {
            color: var(--dark-text);
        }

        .empty-state {
            text-align: center;
            padding: 60px 20px;
            color: #666;
        }

        .empty-state i {
            font-size: 4rem;
            margin-bottom: 20px;
            opacity: 0.6;
            color: var(--primary-color);
        }

        .empty-state h4 {
            color: var(--dark-text);
            margin-bottom: 10px;
        }

        .notification {
            position: fixed;
            top: 20px;
            right: 20px;
            z-index: 9999;
            min-width: 350px;
        }

        .notification .alert {
            border: none;
            border-radius: 15px;
            box-shadow: var(--shadow-hover);
            background: linear-gradient(135deg, var(--success-color), var(--primary-color));
            color: white;
        }

        .pulse {
            animation: pulse 2s infinite;
        }

        @keyframes pulse {
            0% { transform: scale(1); }
            50% { transform: scale(1.05); }
            100% { transform: scale(1); }
        }

        @keyframes slideIn {
            from {
                transform: translateX(-20px);
                opacity: 0;
            }
            to {
                transform: translateX(0);
                opacity: 1;
            }
        }

        .modal-content {
            border: none;
            border-radius: 20px;
            box-shadow: var(--shadow-hover);
        }

        .modal-header {
            background: linear-gradient(135deg, var(--primary-color), var(--secondary-color));
            color: white;
            border: none;
            border-radius: 20px 20px 0 0;
            padding: 20px 30px;
        }

        .modal-title {
            font-weight: 700;
        }

        .modal-body {
            padding: 30px;
        }

        .btn {
            border-radius: 25px;
            padding: 10px 25px;
            font-weight: 600;
            transition: all 0.3s ease;
        }

        .btn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(0,0,0,0.2);
        }

        .btn-outline-light {
            border-color: rgba(255,255,255,0.8);
            color: white;
        }

        .rider-option {
            transition: all 0.3s ease;
            cursor: pointer;
        }

        .rider-option:hover {
            background-color: #f8f9fa;
            border-color: var(--primary-color) !important;
        }

        .rider-option input[type="radio"]:checked + label {
            color: var(--primary-color);
            font-weight: 600;
        }

        .rider-option input[type="radio"]:checked ~ * {
            border-color: var(--primary-color) !important;
        }

        .btn-outline-light:hover {
            background: rgba(255,255,255,0.2);
            border-color: white;
            color: white;
        }

        /* Responsive adjustments */
        @media (max-width: 768px) {
            .main-container {
                margin: 10px;
                padding: 20px;
            }

            .page-title {
                font-size: 2rem;
            }

            .nav-tabs {
                flex-direction: column;
            }

            .nav-tabs .nav-link {
                margin: 2px 0;
            }
        }

        /* Enhanced Order Details Styles */
        .order-header {
            box-shadow: 0 4px 15px rgba(129,199,132,0.3);
        }

        .status-badge-large {
            font-size: 0.9rem !important;
            padding: 8px 16px !important;
            border-radius: 25px !important;
            box-shadow: 0 2px 8px rgba(0,0,0,0.15);
        }

        .info-card {
            transition: all 0.3s ease;
            border: 1px solid rgba(129,199,132,0.2);
        }

        .info-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(129,199,132,0.2);
        }

        .info-item {
            display: flex;
            align-items: center;
            padding: 4px 0;
            line-height: 1.5;
        }

        .order-item-card {
            transition: all 0.3s ease;
            border: 1px solid rgba(129,199,132,0.2);
        }

        .order-item-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 15px rgba(129,199,132,0.25);
            border-color: rgba(129,199,132,0.4);
        }

        .item-number {
            min-width: 24px;
            height: 24px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 0.8rem;
            font-weight: bold;
        }

        .detail-badge {
            display: inline-block;
            background: rgba(129,199,132,0.1);
            color: #2e7d32;
            padding: 2px 8px;
            border-radius: 12px;
            font-size: 0.75rem;
            margin: 2px 4px 2px 0;
            border: 1px solid rgba(129,199,132,0.2);
        }

        .quantity-badge {
            background: rgba(102,187,106,0.1);
            color: #2e7d32;
            padding: 4px 8px;
            border-radius: 15px;
            font-size: 0.8rem;
            font-weight: 600;
            display: inline-block;
        }

        .price-tag {
            font-size: 1.1rem;
            text-shadow: 0 1px 2px rgba(0,0,0,0.1);
        }

        .order-summary {
            position: relative;
            overflow: hidden;
        }

        .order-summary::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            right: 0;
            height: 4px;
            background: linear-gradient(90deg, #81c784, #66bb6a, #4caf50);
        }

        .summary-item {
            padding: 8px 0;
            border-bottom: 1px dashed rgba(129,199,132,0.3);
        }

        .summary-item:last-child {
            border-bottom: none;
            font-size: 1.2rem;
            color: #2e7d32;
        }
    </style>
    <style>
  /* Receipt Styles */
  .receipt-container {
    font-family: 'Courier New', monospace;
    max-width: 600px;
    margin: 0 auto;
    background: white;
    padding: 20px;
    border: 2px solid #000;
    border-radius: 10px;
  }

  .receipt-logo {
    border-radius: 8px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
  }

  .receipt-header {
    border-bottom: 2px solid #000;
    padding-bottom: 15px;
    margin-bottom: 20px;
  }        .receipt-divider {
            border-top: 1px dashed #000;
            margin: 15px 0;
        }

        .customer-info {
            border: 1px solid #dee2e6;
            background: #f8f9fa;
        }

        .items-section .table {
            font-size: 14px;
        }

        .items-section .table th {
            background: #81c784 !important;
            color: white;
            font-weight: bold;
            border: 1px solid #000;
        }

        .items-section .table td {
            border: 1px solid #000;
            vertical-align: middle;
        }

        .summary-section {
            border: 2px solid #81c784;
            padding: 15px;
            border-radius: 8px;
            background: #f8fff9;
        }

        .thank-you-section {
            background: linear-gradient(135deg, #81c784, #66bb6a) !important;
            color: white !important;
            border: 2px solid #4caf50;
        }

        .receipt-footer {
            border-top: 1px solid #dee2e6;
            padding-top: 10px;
            margin-top: 20px;
        }
    </style>
</head>
<body>
    <nav class="navbar navbar-expand-lg navbar-dark">
        <div class="container">
            <a class="navbar-brand" href="#">
                <i class="fas fa-truck"></i>Delivery Management
            </a>
            <div class="navbar-nav ms-auto">
                <span class="navbar-text me-3">
                    <i class="fas fa-user-circle me-2"></i>Welcome, <?php echo htmlspecialchars($staff_name); ?>
                </span>
                <a class="btn btn-outline-light btn-sm" href="../staff_dashboard.php">
                    <i class="fas fa-arrow-left me-2"></i>Back to Dashboard
                </a>
            </div>
        </div>
    </nav>

    <div class="container-fluid">
        <div class="main-container">
            <div class="row">
                <div class="col-12">
                    <h2 class="page-title">
                        <i class="fas fa-clipboard-list me-3"></i>Delivery Orders
                    </h2>

                    <!-- Notification Bell -->
                    <div class="notification" id="notificationBell" style="display: none;">
                        <div class="alert alert-success alert-dismissible fade show pulse" role="alert">
                            <i class="fas fa-bell me-2"></i>
                            <strong>New Delivery Order!</strong> Click to view details.
                            <button type="button" class="btn-close" onclick="hideNotification()"></button>
                        </div>
                    </div>

                <!-- Bootstrap Tabs -->
                <ul class="nav nav-tabs" id="orderTabs" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link active" id="pending-tab" data-bs-toggle="tab" data-bs-target="#pending" type="button" role="tab" aria-controls="pending" aria-selected="true">
                            <i class="fas fa-clock me-2"></i>Pending
                            <span class="badge bg-warning" id="pending-count"><?php echo count(array_filter($deliveryOrders, fn($o) => ($o['status'] ?? 'pending') === 'pending')); ?></span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="processing-tab" data-bs-toggle="tab" data-bs-target="#processing" type="button" role="tab" aria-controls="processing" aria-selected="false">
                            <i class="fas fa-cog me-2"></i>Processing
                            <span class="badge bg-info" id="processing-count"><?php echo count(array_filter($deliveryOrders, fn($o) => ($o['status'] ?? 'pending') === 'processing')); ?></span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="out-for-delivery-tab" data-bs-toggle="tab" data-bs-target="#out-for-delivery" type="button" role="tab" aria-controls="out-for-delivery" aria-selected="false">
                            <i class="fas fa-shipping-fast me-2"></i>Out for Delivery
                            <span class="badge bg-primary" id="out-for-delivery-count"><?php echo count(array_filter($deliveryOrders, fn($o) => ($o['status'] ?? 'pending') === 'out_for_delivery')); ?></span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="delivered-tab" data-bs-toggle="tab" data-bs-target="#delivered" type="button" role="tab" aria-controls="delivered" aria-selected="false">
                            <i class="fas fa-check-circle me-2"></i>Delivered
                            <span class="badge bg-success" id="delivered-count"><?php echo isset($staff_delivered_count) ? intval($staff_delivered_count) : count(array_filter($deliveryOrders, fn($o) => ($o['status'] ?? 'pending') === 'delivered')); ?></span>
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link" id="reviews-tab" data-bs-toggle="tab" data-bs-target="#reviews" type="button" role="tab" aria-controls="reviews" aria-selected="false">
                            <i class="fas fa-star me-2"></i>Reviews
                        </button>
                    </li>
                </ul>

                <div class="tab-content mt-3" id="orderTabsContent">
                    <!-- Pending Orders Tab -->
                    <div class="tab-pane fade show active" id="pending" role="tabpanel" aria-labelledby="pending-tab">
                        <div class="row" id="pending-orders">
                            <?php
                            $pendingOrders = array_filter($deliveryOrders, fn($o) => ($o['status'] ?? 'pending') === 'pending');
                            if (empty($pendingOrders)): ?>
                                <div class="col-12">
                                    <div class="empty-state">
                                        <i class="fas fa-clock"></i>
                                        <h4>No pending delivery orders</h4>
                                        <p>Pending orders will appear here when customers place them.</p>
                                    </div>
                                </div>
                            <?php else: ?>
                                <?php foreach ($pendingOrders as $index => $order): ?>
                                    <div class="col-md-6 col-lg-4 mb-4">
                                        <div class="card order-card <?php echo $index === 0 ? 'new' : ''; ?>" onclick="showOrderDetails('<?php echo $order['order_number']; ?>')">
                                            <div class="card-body position-relative">
                                                <div class="status-badge">
                                                    <span class="badge bg-warning">Pending</span>
                                                </div>
                                                <h5 class="card-title"><?php echo htmlspecialchars($order['order_number']); ?></h5>
                                                <p class="card-text">
                                                    <strong>Customer:</strong> <?php echo htmlspecialchars($order['customer']['fullname'] ?? 'N/A'); ?><br>
                                                    <strong>Address:</strong> <?php echo htmlspecialchars($order['customer']['address'] ?? 'N/A'); ?><br>
                                                    <strong>Total:</strong> ₱<?php echo htmlspecialchars($order['total']); ?><br>
                                                    <small class="text-muted"><?php echo format_order_timestamp($order['timestamp']); ?></small>
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Processing Orders Tab -->
                    <div class="tab-pane fade" id="processing" role="tabpanel" aria-labelledby="processing-tab">
                        <div class="row" id="processing-orders">
                            <?php
                            $processingOrders = array_filter($deliveryOrders, fn($o) => ($o['status'] ?? 'pending') === 'processing');
                            if (empty($processingOrders)): ?>
                                <div class="col-12">
                                    <div class="empty-state">
                                        <i class="fas fa-cog"></i>
                                        <h4>No processing delivery orders</h4>
                                        <p>Orders being prepared will appear here.</p>
                                    </div>
                                </div>
                            <?php else: ?>
                                <?php foreach ($processingOrders as $order): ?>
                                    <div class="col-md-6 col-lg-4 mb-4">
                                        <div class="card order-card" onclick="showOrderDetails('<?php echo $order['order_number']; ?>')">
                                            <div class="card-body position-relative">
                                                <div class="status-badge">
                                                    <span class="badge bg-info">Processing</span>
                                                </div>
                                                <h5 class="card-title"><?php echo htmlspecialchars($order['order_number']); ?></h5>
                                                <p class="card-text">
                                                    <strong>Customer:</strong> <?php echo htmlspecialchars($order['customer']['fullname'] ?? 'N/A'); ?><br>
                                                    <strong>Address:</strong> <?php echo htmlspecialchars($order['customer']['address'] ?? 'N/A'); ?><br>
                                                    <strong>Total:</strong> ₱<?php echo htmlspecialchars($order['total']); ?><br>
                                                    <small class="text-muted"><?php echo format_order_timestamp($order['timestamp']); ?></small>
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Out for Delivery Orders Tab -->
                    <div class="tab-pane fade" id="out-for-delivery" role="tabpanel" aria-labelledby="out-for-delivery-tab">
                        <div class="row" id="out-for-delivery-orders">
                            <?php
                            $outForDeliveryOrders = array_filter($deliveryOrders, fn($o) => ($o['status'] ?? 'pending') === 'out_for_delivery');
                            if (empty($outForDeliveryOrders)): ?>
                                <div class="col-12">
                                    <div class="empty-state">
                                        <i class="fas fa-shipping-fast"></i>
                                        <h4>No orders out for delivery</h4>
                                        <p>Orders currently being delivered will appear here.</p>
                                    </div>
                                </div>
                            <?php else: ?>
                                <?php foreach ($outForDeliveryOrders as $order): ?>
                                    <div class="col-md-6 col-lg-4 mb-4">
                                        <div class="card order-card" onclick="showOrderDetails('<?php echo $order['order_number']; ?>')">
                                            <div class="card-body position-relative">
                                                <div class="status-badge">
                                                    <span class="badge bg-primary">Out for Delivery</span>
                                                </div>
                                                <h5 class="card-title"><?php echo htmlspecialchars($order['order_number']); ?></h5>
                                                <p class="card-text">
                                                    <strong>Customer:</strong> <?php echo htmlspecialchars($order['customer']['fullname'] ?? 'N/A'); ?><br>
                                                    <strong>Address:</strong> <?php echo htmlspecialchars($order['customer']['address'] ?? 'N/A'); ?><br>
                                                    <strong>Total:</strong> ₱<?php echo htmlspecialchars($order['total']); ?><br>
                                                    <small class="text-muted"><?php echo format_order_timestamp($order['timestamp']); ?></small>
                                                </p>
                                                <div class="d-flex gap-2 mt-2">
                                                    <button class="btn btn-outline-primary btn-sm" onclick="event.stopPropagation(); showReceipt('<?php echo $order['order_number']; ?>')">
                                                        <i class="fas fa-receipt me-1"></i>View Receipt
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Delivered Orders Tab -->
                    <div class="tab-pane fade" id="delivered" role="tabpanel" aria-labelledby="delivered-tab">
                        <div class="row" id="delivered-orders">
                            <?php
                            // Build delivered orders list limited to current staff. Merge JSON + DB-backed orders.
                            $deliveredOrders = [];
                            $sess_staff_id = isset($_SESSION['id']) ? (int)$_SESSION['id'] : 0;
                            $sess_staff_name = isset($staff_name) ? trim($staff_name) : '';

                            // 1) Prefer JSON files that include staff metadata
                            foreach ($deliveryOrders as $o) {
                                if (($o['status'] ?? '') !== 'delivered') continue;

                                $matched = false;
                                if ($sess_staff_id && isset($o['staff_id']) && $o['staff_id'] == $sess_staff_id) {
                                    $matched = true;
                                }
                                if (!$matched && !empty($sess_staff_name)) {
                                    if (!empty($o['staff_name']) && strcasecmp(trim($o['staff_name']), $sess_staff_name) === 0) $matched = true;
                                    if (!$matched && !empty($o['staff']) && strcasecmp(trim($o['staff']), $sess_staff_name) === 0) $matched = true;
                                }

                                if ($matched) $deliveredOrders[] = $o;
                            }

                            // 2) If DB is available, also include delivered orders recorded in DB for this staff
                            if (empty($deliveredOrders) && isset($conn) && $conn instanceof mysqli && $sess_staff_id) {
                                $stmt = $conn->prepare("SELECT order_number, created_at AS timestamp, total_amount AS total, delivery_status, staff_id, staff_name FROM orders WHERE staff_id = ? AND (delivery_status = 'Delivered' OR LOWER(delivery_status) = 'delivered') ORDER BY created_at DESC");
                                if ($stmt) {
                                    $stmt->bind_param('i', $sess_staff_id);
                                    $stmt->execute();
                                    $res = $stmt->get_result();
                                    while ($r = $res->fetch_assoc()) {
                                        // try to find matching JSON file first (in deleted_json)
                                        $orderNum = $r['order_number'];
                                        $jsonFile = $ordersDir . 'deleted_json/' . $orderNum . '.json';
                                        $jsonAlt = $ordersDir . $orderNum . '.json';
                                        if (file_exists($jsonFile)) {
                                            $odata = json_decode(file_get_contents($jsonFile), true);
                                            if ($odata) {
                                                $deliveredOrders[] = $odata;
                                                continue;
                                            }
                                        }
                                        if (file_exists($jsonAlt)) {
                                            $odata = json_decode(file_get_contents($jsonAlt), true);
                                            if ($odata) {
                                                $deliveredOrders[] = $odata;
                                                continue;
                                            }
                                        }

                                        // fallback: construct minimal order info from DB row
                                        $deliveredOrders[] = [
                                            'order_number' => $r['order_number'],
                                            'timestamp' => $r['timestamp'],
                                            'total' => $r['total'],
                                            'status' => 'delivered',
                                            'staff_id' => $r['staff_id'],
                                            'staff_name' => $r['staff_name'] ?? ''
                                        ];
                                    }
                                    $stmt->close();
                                }
                            }
                            if (empty($deliveredOrders)): ?>
                                <div class="col-12">
                                    <div class="empty-state">
                                        <i class="fas fa-check-circle"></i>
                                        <h4>No delivered orders yet</h4>
                                        <p>Completed deliveries will appear here.</p>
                                    </div>
                                </div>
                            <?php else: ?>
                                <?php foreach ($deliveredOrders as $order): ?>
                                    <div class="col-md-6 col-lg-4 mb-4">
                                        <div class="card order-card" onclick="showOrderDetails('<?php echo $order['order_number']; ?>')">
                                            <div class="card-body position-relative">
                                                <div class="status-badge">
                                                    <span class="badge bg-success">Delivered</span>
                                                </div>
                                                <h5 class="card-title"><?php echo htmlspecialchars($order['order_number']); ?></h5>
                                                <p class="card-text">
                                                    <strong>Customer:</strong> <?php echo htmlspecialchars($order['customer']['fullname'] ?? 'N/A'); ?><br>
                                                    <strong>Address:</strong> <?php echo htmlspecialchars($order['customer']['address'] ?? 'N/A'); ?><br>
                                                    <strong>Total:</strong> ₱<?php echo htmlspecialchars($order['total']); ?><br>
                                                    <small class="text-muted"><?php echo format_order_timestamp($order['timestamp']); ?></small>
                                                </p>
                                            </div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- Reviews Tab -->
                    <div class="tab-pane fade" id="reviews" role="tabpanel" aria-labelledby="reviews-tab">
                        <div class="row">
                            <div class="col-12">
                                <div class="card">
                                    <div class="card-header">
                                        <h5 class="mb-0"><i class="fas fa-star me-2"></i>Customer Reviews</h5>
                                    </div>
                                    <div class="card-body">
                                        <div id="reviews-container">
                                            <div class="text-center py-4">
                                                <div class="spinner-border text-primary" role="status">
                                                    <span class="visually-hidden">Loading reviews...</span>
                                                </div>
                                                <p class="mt-2">Loading reviews...</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    </div>

    <!-- Order Details Modal -->
    <div class="modal fade" id="orderDetailsModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-receipt me-2"></i>Order Details
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="orderDetailsContent">
                    <!-- Order details will be loaded here -->
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-times me-2"></i>Close
                    </button>
                    <button type="button" class="btn btn-warning" id="acceptBtn" onclick="showAcceptModal()" style="display: none;">
                        <i class="fas fa-check me-2"></i>Accept Order
                    </button>
                    <button type="button" class="btn btn-info" id="outBtn" onclick="showOutForDeliveryModal()" style="display: none;">
                        <i class="fas fa-truck me-2"></i>Out for Delivery
                    </button>
                    <button type="button" class="btn btn-success" id="deliverBtn" onclick="updateOrderStatus('mark_delivered')" style="display: none;">
                        <i class="fas fa-check-circle me-2"></i>Mark as Delivered
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Accept Order Modal -->
    <div class="modal fade" id="acceptOrderModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-clock me-2"></i>Accept Order
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Please enter the estimated delivery time:</p>
                    <div class="mb-3">
                        <label for="estimatedTimeInput" class="form-label">Estimated Delivery Time</label>
                        <input type="text" class="form-control" id="estimatedTimeInput" placeholder="e.g., 30 minutes, 1 hour, 2 hours" required>
                        <div class="form-text">This will be shown to the customer in their profile.</div>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-times me-2"></i>Cancel
                    </button>
                    <button type="button" class="btn btn-warning" onclick="confirmAcceptOrder()">
                        <i class="fas fa-check me-2"></i>Accept Order
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Out for Delivery Modal -->
    <div class="modal fade" id="outForDeliveryModal" tabindex="-1">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-truck me-2"></i>Out for Delivery
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <p>Please select the rider who will deliver this order:</p>
                    <div class="mb-3">
                        <div class="rider-option mb-3 p-3 border rounded">
                            <input type="radio" class="form-check-input" name="rider" id="rider1" value="Niezl Anchorez" required>
                            <label class="form-check-label ms-2 d-block" for="rider1">
                                <strong>Niezl Anchorez</strong><br>
                                <small class="text-muted">Contact: 09123456789</small>
                            </label>
                        </div>
                        <div class="rider-option mb-3 p-3 border rounded">
                            <input type="radio" class="form-check-input" name="rider" id="rider2" value="Shai Condicion">
                            <label class="form-check-label ms-2 d-block" for="rider2">
                                <strong>Shai Condicion</strong><br>
                                <small class="text-muted">Contact: 09987654321</small>
                            </label>
                        </div>
                    </div>
                    <div class="form-text">This information will be shown to the customer in their profile.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-times me-2"></i>Cancel
                    </button>
                    <button type="button" class="btn btn-info" onclick="confirmOutForDelivery()">
                        <i class="fas fa-truck me-2"></i>Confirm Out for Delivery
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Receipt Modal -->
    <div class="modal fade" id="receiptModal" tabindex="-1">
        <div class="modal-dialog modal-lg">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title">
                        <i class="fas fa-receipt me-2"></i>Order Receipt
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body" id="receiptContent">
                    <!-- Receipt content will be loaded here -->
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
                        <i class="fas fa-times me-2"></i>Close
                    </button>
                    <button type="button" class="btn btn-primary" onclick="printReceipt()">
                        <i class="fas fa-print me-2"></i>Print Receipt
                    </button>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        let lastOrderCount = <?php echo count($deliveryOrders); ?>;
        let currentOrderNumber = null;

        // Check for new orders every 10 seconds
        setInterval(checkForNewOrders, 10000);

        function checkForNewOrders() {
            fetch('?check_new=1&t=' + Date.now())
                .then(response => response.json())
                .then(data => {
                    if (data.newOrders > lastOrderCount) {
                        showNotification();
                        lastOrderCount = data.newOrders;
                        // Refresh the orders list
                        location.reload();
                    }
                })
                .catch(err => console.log('Check failed:', err));
        }

        function showNotification() {
            const bell = document.getElementById('notificationBell');
            bell.style.display = 'block';
            // Auto-hide after 10 seconds
            setTimeout(() => {
                bell.style.display = 'none';
            }, 10000);
        }

        function hideNotification() {
            document.getElementById('notificationBell').style.display = 'none';
        }

        function showOrderDetails(orderNumber) {
            currentOrderNumber = orderNumber;
            fetch('?get_order=' + orderNumber)
                .then(response => response.json())
                .then(orderData => {
                    if (orderData) {
                        displayOrderDetails(orderData);
                        const modal = new bootstrap.Modal(document.getElementById('orderDetailsModal'));
                        modal.show();
                    }
                })
                .catch(err => {
                    console.log('Failed to load order details');
                    console.error(err);
                });
        }

        function showReceipt(orderNumber) {
            fetch('?get_order=' + orderNumber)
                .then(response => response.json())
                .then(orderData => {
                    if (orderData) {
                        displayReceipt(orderData);
                        const modal = new bootstrap.Modal(document.getElementById('receiptModal'));
                        modal.show();
                    }
                })
                .catch(err => {
                    console.log('Failed to load receipt');
                    console.error(err);
                });
        }

        function displayOrderDetails(orderData) {
            const content = document.getElementById('orderDetailsContent');

            let itemsHtml = '';
            if (orderData.cart && orderData.cart.length > 0) {
                orderData.cart.forEach((item, index) => {
                    itemsHtml += `
                        <div class="order-item-card mb-3 p-3 rounded-3" style="background: linear-gradient(135deg, rgba(129,199,132,0.1), rgba(102,187,106,0.05)); border: 1px solid rgba(129,199,132,0.2);">
                            <div class="d-flex justify-content-between align-items-start">
                                <div class="flex-grow-1">
                                    <div class="d-flex align-items-center mb-2">
                                        <span class="item-number badge bg-success me-2">${index + 1}</span>
                                        <h6 class="mb-0 fw-bold text-dark">${item.name}</h6>
                                    </div>
                                    <div class="item-details">
                                        ${item.size ? `<span class="detail-badge"><i class="fas fa-weight-hanging me-1"></i>${item.size}</span>` : ''}
                                        ${item.temp ? `<span class="detail-badge"><i class="fas fa-thermometer-half me-1"></i>${item.temp}</span>` : ''}
                                        ${item.flavor ? `<span class="detail-badge"><i class="fas fa-palette me-1"></i>${item.flavor}</span>` : ''}
                                        ${item.addons && item.addons.length > 0 ? `<span class="detail-badge"><i class="fas fa-plus me-1"></i>${item.addons.join(', ')}</span>` : ''}
                                    </div>
                                </div>
                                <div class="text-end">
                                    <div class="quantity-badge mb-1">
                                        <i class="fas fa-shopping-cart me-1"></i>Qty: ${item.qty}
                                    </div>
                                    <div class="price-tag fw-bold text-success">
                                        ₱${item.price}
                                    </div>
                                </div>
                            </div>
                        </div>
                    `;
                });
            }

            content.innerHTML = `
                <!-- Order Header -->
                <div class="order-header mb-4 p-3 rounded-3" style="background: linear-gradient(135deg, #81c784, #66bb6a); color: white;">
                    <div class="row align-items-center">
                        <div class="col-md-8">
                            <h4 class="mb-1"><i class="fas fa-receipt me-2"></i>${orderData.order_number}</h4>
                            <p class="mb-0 opacity-75"><i class="fas fa-calendar me-1"></i>${new Date(orderData.timestamp).toLocaleString()}</p>
                        </div>
                        <div class="col-md-4 text-end">
                            <span class="status-badge-large badge fs-6 px-3 py-2 bg-${getStatusColor(orderData.status || 'pending')}">
                                <i class="fas fa-circle me-1"></i>${(orderData.status || 'pending').replace('_', ' ').toUpperCase()}
                            </span>
                        </div>
                    </div>
                </div>

                <div class="row">
                    <!-- Order Information -->
                    <div class="col-md-6 mb-4">
                        <div class="info-card p-3 rounded-3 h-100" style="background: #f8f9fa; border-left: 4px solid #81c784;">
                            <h6 class="text-success mb-3">
                                <i class="fas fa-info-circle me-2"></i>Order Information
                            </h6>
                            <div class="info-item mb-2">
                                <i class="fas fa-hashtag text-muted me-2"></i>
                                <strong>Order Number:</strong> ${orderData.order_number}
                            </div>
                            <div class="info-item mb-2">
                                <i class="fas fa-calendar text-muted me-2"></i>
                                <strong>Date:</strong> ${new Date(orderData.timestamp).toLocaleString()}
                            </div>
                            <div class="info-item mb-2">
                                <i class="fas fa-credit-card text-muted me-2"></i>
                                <strong>Payment:</strong> ${orderData.payment}
                            </div>
                            <div class="info-item mb-0">
                                <i class="fas fa-truck text-muted me-2"></i>
                                <strong>Mode:</strong> ${orderData.mode}
                            </div>
                        </div>
                    </div>

                    <!-- Customer Details -->
                    <div class="col-md-6 mb-4">
                        <div class="info-card p-3 rounded-3 h-100" style="background: #f8f9fa; border-left: 4px solid #66bb6a;">
                            <h6 class="text-success mb-3">
                                <i class="fas fa-user me-2"></i>Customer Details
                            </h6>
                            ${orderData.customer ? `
                                <div class="info-item mb-2">
                                    <i class="fas fa-user text-muted me-2"></i>
                                    <strong>Name:</strong> ${orderData.customer.fullname}
                                </div>
                                <div class="info-item mb-2">
                                    <i class="fas fa-envelope text-muted me-2"></i>
                                    <strong>Email:</strong> ${orderData.customer.email}
                                </div>
                                <div class="info-item mb-2">
                                    <i class="fas fa-phone text-muted me-2"></i>
                                    <strong>Phone:</strong> ${orderData.customer.contact}
                                </div>
                                <div class="info-item mb-0">
                                    <i class="fas fa-map-marker-alt text-muted me-2"></i>
                                    <strong>Address:</strong> ${orderData.customer.address}
                                </div>
                            ` : '<div class="text-muted"><i class="fas fa-exclamation-triangle me-2"></i>No customer information available</div>'}
                        </div>
                    </div>
                </div>

                <!-- Order Items -->
                <div class="order-items-section mb-4">
                    <h6 class="text-success mb-3">
                        <i class="fas fa-shopping-basket me-2"></i>Order Items
                    </h6>
                    <div class="items-container p-3 rounded-3" style="background: #f8f9fa;">
                        ${itemsHtml || '<div class="text-center text-muted py-4"><i class="fas fa-shopping-cart fa-2x mb-2"></i><br>No items found</div>'}
                    </div>
                </div>

                <!-- Order Summary -->
                <div class="order-summary p-4 rounded-3" style="background: linear-gradient(135deg, rgba(129,199,132,0.1), rgba(102,187,106,0.05)); border: 2px solid rgba(129,199,132,0.3);">
                    <h6 class="text-success mb-3">
                        <i class="fas fa-calculator me-2"></i>Order Summary
                    </h6>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="summary-item d-flex justify-content-between mb-2">
                                <span><i class="fas fa-coins text-muted me-2"></i>Subtotal:</span>
                                <span class="fw-bold">₱${orderData.subtotal}</span>
                            </div>
                            ${orderData.delivery_fee && parseFloat(orderData.delivery_fee) > 0 ? `
                                <div class="summary-item d-flex justify-content-between mb-2">
                                    <span><i class="fas fa-truck text-muted me-2"></i>Delivery Fee:</span>
                                    <span class="fw-bold">₱${orderData.delivery_fee}</span>
                                </div>
                            ` : ''}
                            <hr class="my-2">
                            <div class="summary-item d-flex justify-content-between">
                                <span class="fs-5 text-success"><i class="fas fa-money-bill-wave me-2"></i>Total:</span>
                                <span class="fs-5 fw-bold text-success">₱${orderData.total}</span>
                            </div>
                        </div>
                    </div>
                </div>
            `;
            
            // Update button visibility based on status
            const status = orderData.status || 'pending';
            document.getElementById('acceptBtn').style.display = status === 'pending' ? 'inline-block' : 'none';
            document.getElementById('outBtn').style.display = status === 'processing' ? 'inline-block' : 'none';
            document.getElementById('deliverBtn').style.display = status === 'out_for_delivery' ? 'inline-block' : 'none';
        }

        function displayReceipt(orderData) {
            const content = document.getElementById('receiptContent');

            let itemsHtml = '';
            if (orderData.cart && orderData.cart.length > 0) {
                orderData.cart.forEach((item, index) => {
                    itemsHtml += `
                        <tr>
                            <td class="text-center">${index + 1}</td>
                            <td>
                                <strong>${item.name}</strong>
                                ${item.size ? `<br><small class="text-muted">${item.size}</small>` : ''}
                                ${item.temp ? `<br><small class="text-muted">${item.temp}</small>` : ''}
                                ${item.flavor ? `<br><small class="text-muted">${item.flavor}</small>` : ''}
                                ${item.addons && item.addons.length > 0 ? `<br><small class="text-muted">Add-ons: ${item.addons.join(', ')}</small>` : ''}
                            </td>
                            <td class="text-center">${item.qty}</td>
                            <td class="text-end">₱${item.price}</td>
                            <td class="text-end">₱${(parseFloat(item.price) * parseInt(item.qty)).toFixed(2)}</td>
                        </tr>
                    `;
                });
            }

            content.innerHTML = `
                <div class="receipt-container">
                    <!-- Receipt Header -->
                    <div class="receipt-header text-center mb-4">
                        <div class="logo-section mb-3">
                            <img src="/cafe/uploads/logo.jpg" alt="Mi Amore Cafe Logo" class="receipt-logo mb-2" style="max-width: 80px; height: auto;">
                            <h2 class="fw-bold text-success mb-1">Mi Amore Cafe</h2>
                            <p class="text-muted small mb-0">MILKTEA • COFFEE • LEMONADE</p>
                            <p class="text-muted small">Tuy, Batangas</p>
                            <p class="text-muted small">Phone: 0917-892-4125 | Email: miamore.cml@gmail.com</p>
                        </div>
                        <hr class="receipt-divider">
                        <h4 class="fw-bold mb-3">OFFICIAL RECEIPT</h4>
                    </div>

                    <!-- Order Information -->
                    <div class="row mb-3">
                        <div class="col-6">
                            <strong>Order #:</strong> ${orderData.order_number}<br>
                            <strong>Date:</strong> ${new Date(orderData.timestamp).toLocaleDateString()}<br>
                            <strong>Time:</strong> ${new Date(orderData.timestamp).toLocaleTimeString()}
                        </div>
                        <div class="col-6 text-end">
                            <strong>Payment:</strong> ${orderData.payment}
                        </div>
                    </div>

                    <!-- Customer Information -->
                    ${orderData.customer ? `
                        <div class="customer-info mb-3 p-3 bg-light rounded">
                            <h6 class="fw-bold mb-2"><i class="fas fa-user me-2"></i>Customer Information</h6>
                            <div class="row">
                                <div class="col-6">
                                    <strong>Name:</strong> ${orderData.customer.fullname}<br>
                                    <strong>Phone:</strong> ${orderData.customer.contact}
                                </div>
                                <div class="col-6">
                                    <strong>Address:</strong> ${orderData.customer.address}
                                </div>
                            </div>
                        </div>
                    ` : ''}

                    <!-- Order Items Table -->
                    <div class="items-section mb-3">
                        <h6 class="fw-bold mb-2"><i class="fas fa-shopping-basket me-2"></i>Order Items</h6>
                        <table class="table table-bordered">
                            <thead class="table-success">
                                <tr>
                                    <th class="text-center">#</th>
                                    <th>Item</th>
                                    <th class="text-center">Qty</th>
                                    <th class="text-end">Price</th>
                                    <th class="text-end">Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                ${itemsHtml}
                            </tbody>
                        </table>
                    </div>

                    <!-- Order Summary -->
                    <div class="summary-section">
                        <div class="row">
                            <div class="col-8">
                                <div class="summary-item">
                                    <strong>Subtotal:</strong>
                                </div>
                                ${orderData.delivery_fee && parseFloat(orderData.delivery_fee) > 0 ? `
                                    <div class="summary-item">
                                        <strong>Delivery Fee:</strong>
                                    </div>
                                ` : ''}
                                <hr class="my-2">
                                <div class="summary-item fs-5">
                                    <strong>TOTAL AMOUNT:</strong>
                                </div>
                            </div>
                            <div class="col-4 text-end">
                                <div class="summary-item">
                                    ₱${orderData.subtotal}
                                </div>
                                ${orderData.delivery_fee && parseFloat(orderData.delivery_fee) > 0 ? `
                                    <div class="summary-item">
                                        ₱${orderData.delivery_fee}
                                    </div>
                                ` : ''}
                                <hr class="my-2">
                                <div class="summary-item fs-5 fw-bold text-success">
                                    ₱${orderData.total}
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Thank You Message -->
                    <div class="thank-you-section text-center mt-4 p-3 bg-success text-white rounded">
                        <h5 class="mb-2"><i class="fas fa-heart me-2"></i>Thank You!</h5>
                        <p class="mb-0">Thank you for choosing Mi Amore Cafe!</p>
                        <p class="mb-0 small">We hope you enjoyed your drink. Please visit us again!</p>
                    </div>

                    <!-- Footer -->
                    <div class="receipt-footer text-center mt-3 text-muted small">
                        <p class="mb-1">This is a computer-generated receipt.</p>
                        <p class="mb-0">For any inquiries, please contact us at 0917-892-4125</p>
                    </div>
                </div>
            `;
        }

        function showAcceptModal() {
            // Clear the input field
            document.getElementById('estimatedTimeInput').value = '';
            
            // Close the order details modal first
            const orderModal = bootstrap.Modal.getInstance(document.getElementById('orderDetailsModal'));
            orderModal.hide();
            
            // Show the accept order modal
            const acceptModal = new bootstrap.Modal(document.getElementById('acceptOrderModal'));
            acceptModal.show();
        }

        function confirmAcceptOrder() {
            const estimatedTime = document.getElementById('estimatedTimeInput').value.trim();
            if (!estimatedTime) {
                console.log('Please enter an estimated delivery time.');
                return;
            }
            
            // Close the accept modal
            const acceptModal = bootstrap.Modal.getInstance(document.getElementById('acceptOrderModal'));
            acceptModal.hide();
            
            // Update the order status
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=accept_order&order_number=${currentOrderNumber}&estimated_delivery_time=${encodeURIComponent(estimatedTime)}`
            })
            .then(response => response.json())
                .then(data => {
                if (data.success) {
                    console.log('Order accepted successfully!');
                    location.reload();
                } else {
                    console.log('Failed to accept order.');
                }
            })
            .catch(err => {
                console.log('Network error. Please try again.');
                console.error(err);
            });
        }

        function showOutForDeliveryModal() {
            // Clear radio button selection
            document.querySelectorAll('input[name="rider"]').forEach(radio => radio.checked = false);
            
            // Close the order details modal first
            const orderModal = bootstrap.Modal.getInstance(document.getElementById('orderDetailsModal'));
            orderModal.hide();
            
            // Show the out for delivery modal
            const outModal = new bootstrap.Modal(document.getElementById('outForDeliveryModal'));
            outModal.show();
        }

        function confirmOutForDelivery() {
            const selectedRider = document.querySelector('input[name="rider"]:checked');
            if (!selectedRider) {
                console.log('Please select a rider.');
                return;
            }
            
            const riderName = selectedRider.value;
            let riderContact = '';
            
            if (riderName === 'Niezl Anchorez') {
                riderContact = '09123456789';
            } else if (riderName === 'Shai Condicion') {
                riderContact = '09987654321';
            }
            
            // Close the out for delivery modal
            const outModal = bootstrap.Modal.getInstance(document.getElementById('outForDeliveryModal'));
            outModal.hide();
            
            // Update the order status
            fetch('', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `action=out_for_delivery&order_number=${currentOrderNumber}&rider_name=${encodeURIComponent(riderName)}&rider_contact=${encodeURIComponent(riderContact)}`
            })
            .then(response => response.json())
                .then(data => {
                if (data.success) {
                    console.log('Order marked as out for delivery!');
                    location.reload();
                } else {
                    console.log('Failed to update order status.');
                }
            })
            .catch(err => {
                console.log('Network error. Please try again.');
                console.error(err);
            });
        }

        function updateOrderStatus(action) {
            const confirmMessages = {
                'mark_delivered': 'Mark as delivered?'
            };
            
            // Auto-confirm actions without a blocking prompt
            {
                fetch('', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: `action=${action}&order_number=${currentOrderNumber}`
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        if (action === 'mark_delivered') {
                            console.log('🎉 Order delivered successfully! Thank you for your service.');
                        } else {
                            console.log('Order status updated successfully!');
                        }
                        location.reload();
                    } else {
                        console.log('Failed to update order status');
                    }
                })
                .catch(err => {
                    console.log('Network error. Please try again.');
                    console.error(err);
                });
            }
        }

        // Load reviews when reviews tab is shown
        document.getElementById('reviews-tab').addEventListener('shown.bs.tab', function() {
            loadReviews();
        });

        function loadReviews() {
            const container = document.getElementById('reviews-container');
            
            fetch('delivery.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'action=get_reviews'
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    if (data.reviews.length > 0) {
                        let reviewsHtml = '<div class="row">';
                        data.reviews.forEach(review => {
                            const stars = '★'.repeat(review.star_rating) + '☆'.repeat(5 - review.star_rating);
                            const orderId = review.order_id || '';
                            const customerName = review.customer_name || 'Customer';
                            const rider = review.rider_name || '';
                            const deliveredDate = review.date_delivered ? new Date(review.date_delivered).toLocaleDateString() : '';

                            reviewsHtml += `
                                <div class="col-md-6 col-lg-4 mb-4">
                                    <div class="card h-100" style="cursor:pointer" onclick="if('${orderId}') { showOrderDetails('${orderId}'); }">
                                        <div class="card-body">
                                            <div class="d-flex justify-content-between align-items-start mb-2">
                                                <h6 class="card-title mb-0">${customerName}</h6>
                                                <div class="star-display text-warning">${stars}</div>
                                            </div>
                                            <p class="card-text small text-muted mb-2">
                                                <strong>Order:</strong> ${orderId}<br>
                                                ${rider ? `<strong>Rider:</strong> ${rider}<br>` : ''}
                                                ${deliveredDate}
                                            </p>
                                            ${review.review_text ? `<p class="card-text">${review.review_text}</p>` : '<p class="card-text text-muted fst-italic">No review text provided</p>'}
                                            
                                        </div>
                                    </div>
                                </div>
                            `;
                        });
                        reviewsHtml += '</div>';
                        container.innerHTML = reviewsHtml;
                    } else {
                        container.innerHTML = `
                            <div class="text-center py-5">
                                <i class="fas fa-star-half-alt fa-3x text-muted mb-3"></i>
                                <h4>No reviews yet</h4>
                                <p class="text-muted">Customer reviews will appear here once orders are delivered and rated.</p>
                            </div>
                        `;
                    }
                } else {
                    container.innerHTML = `
                        <div class="alert alert-danger">
                            <i class="fas fa-exclamation-triangle me-2"></i>Failed to load reviews: ${data.error || 'Unknown error'}
                        </div>
                    `;
                }
            })
            .catch(err => {
                console.error('Failed to load reviews:', err);
                container.innerHTML = `
                    <div class="alert alert-danger">
                        <i class="fas fa-exclamation-triangle me-2"></i>Network error while loading reviews
                    </div>
                `;
            });
        }

        function getStatusColor(status) {
            const colors = {
                'pending': 'warning',
                'processing': 'info',
                'out_for_delivery': 'primary',
                'delivered': 'success'
            };
            return colors[status] || 'secondary';
        }

        function printReceipt() {
            const receiptContent = document.getElementById('receiptContent').innerHTML;
            const printWindow = window.open('', '_blank');
            printWindow.document.write(`
                <!DOCTYPE html>
                <html>
                <head>
                    <title>Order Receipt - ${currentOrderNumber}</title>
                    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
                    <style>
                        body {
                            font-family: 'Courier New', monospace;
                            margin: 20px;
                            background: white;
                        }
                        .receipt-container {
                            max-width: 400px;
                            margin: 0 auto;
                        }
                        .receipt-header {
                            text-align: center;
                            border-bottom: 2px solid #000;
                            padding-bottom: 10px;
                            margin-bottom: 20px;
                        }
                        .receipt-divider {
                            border-top: 1px dashed #000;
                            margin: 10px 0;
                        }
                        .summary-item {
                            margin: 5px 0;
                        }
                        .thank-you-section {
                            background: #f8f9fa !important;
                            color: #000 !important;
                            border: 1px solid #000;
                            padding: 15px;
                            margin: 20px 0;
                        }
                        .table {
                            font-size: 12px;
                        }
                        .table th, .table td {
                            padding: 5px;
                            border: 1px solid #000;
                        }
                        @media print {
                            body { margin: 0; }
                            .receipt-container { max-width: none; }
                        }
                    </style>
                </head>
                <body>
                    ${receiptContent}
                </body>
                </html>
            `);
            printWindow.document.close();
            printWindow.print();
        }

        // Function to update tab counts (can be used for AJAX updates in the future)
        function updateTabCounts() {
            // This function can be enhanced later to update counts without full page reload
            // For now, the page reload handles this
        }
    </script>
</body>
</html>
