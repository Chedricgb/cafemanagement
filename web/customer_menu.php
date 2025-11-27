<?php
// Correct include path to db_connect.php
include __DIR__ . '/../db_connect.php'; // Adjust according to your folder structure

// Determine uploads directory (supports `../uploads/` when this file is in `web/`)
$uploadsDirCandidateLocal = __DIR__ . '/uploads/';
$uploadsDirCandidateParent = __DIR__ . '/../uploads/';
if (is_dir($uploadsDirCandidateParent)) {
    $uploadsDir = realpath($uploadsDirCandidateParent) . '/';
    $uploadsWeb = '../uploads/';
} else {
    // fallback to local `web/uploads/`
    $uploadsDir = realpath($uploadsDirCandidateLocal) . '/';
    $uploadsWeb = 'uploads/';
}

// === UNIFIED JSON INPUT HANDLER ===
// Read raw JSON input once (if present) and decode it so subsequent handlers can reuse it.
// This avoids the early "Invalid data" response when the request is for delivery_login / delivery_register.
$rawJsonInput = null;
$parsedJsonInput = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' &&
    isset($_SERVER['CONTENT_TYPE']) &&
    strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false
) {
    $rawJsonInput = file_get_contents('php://input');
    $parsedJsonInput = $rawJsonInput ? json_decode($rawJsonInput, true) : null;

    // If decoded JSON is null, respond with an error immediately
    if ($rawJsonInput !== null && $parsedJsonInput === null) {
        header('Content-Type: application/json');
        http_response_code(400);
        echo json_encode(['error' => 'Malformed JSON']);
        exit;
    }

    // 1) SAVE ORDER (explicit payload with order_number + data)
    if ($parsedJsonInput && isset($parsedJsonInput['order_number']) && isset($parsedJsonInput['data'])) {
        // Server-side authoritative order number generation for delivery orders to avoid duplicates
        $clientOrderNum = $parsedJsonInput['order_number'];
        $orderData = $parsedJsonInput['data'];
        $mode = strtolower($orderData['mode'] ?? 'delivery');

        $dir = $uploadsDir . 'orders/';
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        // Default to client-supplied for non-delivery (keep existing behavior for walk-in)
        $finalOrderNum = $clientOrderNum;
        $fileOrderNum = $clientOrderNum;

        if ($mode === 'delivery') {
            // Generate unique DEL-DDMMYY-NN order number server-side
            $dateStr = date('d') . date('m') . substr(date('Y'), -2);
            $prefix = 'DEL-' . $dateStr . '-';

            $maxCounter = 0;

            // Scan active and deleted JSON files for existing counters
            $scanDirs = [$dir, $dir . 'deleted_json/'];
            foreach ($scanDirs as $scanDir) {
                if (!is_dir($scanDir)) continue;
                $files = scandir($scanDir);
                foreach ($files as $f) {
                    if ($f === '.' || $f === '..') continue;
                    if (pathinfo($f, PATHINFO_EXTENSION) !== 'json') continue;
                    $name = pathinfo($f, PATHINFO_FILENAME);
                    // Filename pattern may already be DEL-DDMMYY-NN
                    if (strpos($name, $prefix) === 0) {
                        $parts = explode('-', $name);
                        $last = end($parts);
                        if (is_numeric($last)) {
                            $maxCounter = max($maxCounter, (int)$last);
                            continue;
                        }
                    }

                    // try reading order_number inside JSON as fallback
                    $content = @json_decode(@file_get_contents($scanDir . $f), true);
                    if ($content && !empty($content['order_number']) && strpos($content['order_number'], $prefix) === 0) {
                        $parts = explode('-', $content['order_number']);
                        $last = end($parts);
                        if (is_numeric($last)) {
                            $maxCounter = max($maxCounter, (int)$last);
                        }
                    }
                }
            }

            // Also check DB orders to be extra-safe (if orders table stores order_number)
            if (isset($conn) && $conn instanceof mysqli) {
                $like = $prefix . '%';
                $stmtCheck = $conn->prepare("SELECT order_number FROM orders WHERE order_number LIKE ?");
                if ($stmtCheck) {
                    $stmtCheck->bind_param('s', $like);
                    $stmtCheck->execute();
                    $resCheck = $stmtCheck->get_result();
                    while ($r = $resCheck->fetch_assoc()) {
                        $on = $r['order_number'] ?? '';
                        if (strpos($on, $prefix) === 0) {
                            $parts = explode('-', $on);
                            $last = end($parts);
                            if (is_numeric($last)) $maxCounter = max($maxCounter, (int)$last);
                        }
                    }
                    $stmtCheck->close();
                }
            }

            $counter = $maxCounter + 1;
            $finalOrderNum = $prefix . str_pad($counter, 2, '0', STR_PAD_LEFT);
            $fileOrderNum = $finalOrderNum;

            // Ensure the order data contains the final order_number
            $orderData['order_number'] = $finalOrderNum;
        } else {
            // For walk-in keep previous logic (strip KIO- for filename)
            if (strpos($clientOrderNum, 'KIO-') === 0) {
                $fileOrderNum = substr($clientOrderNum, 4);
                $fileOrderNum = str_replace('-', '', $fileOrderNum);
            } else {
                $fileOrderNum = $clientOrderNum;
            }
        }

        $file = $dir . $fileOrderNum . '.json';

        // Race-safe check: if file already exists (or DB row exists), increment counter until unique
        if ($mode === 'delivery') {
            $attempts = 0;
            $stmtDup = null;
            if (isset($conn) && $conn instanceof mysqli) {
                $stmtDup = $conn->prepare("SELECT 1 FROM orders WHERE order_number = ? LIMIT 1");
            }
            while ($attempts < 20) {
                $exists = file_exists($file);
                if (!$exists && $stmtDup) {
                    $stmtDup->bind_param('s', $finalOrderNum);
                    $stmtDup->execute();
                    $resDup = $stmtDup->get_result();
                    if ($resDup && $resDup->fetch_assoc()) $exists = true;
                }
                if (!$exists) break;

                // already exists, try next counter
                $attempts++;
                $counter++;
                $finalOrderNum = $prefix . str_pad($counter, 2, '0', STR_PAD_LEFT);
                $fileOrderNum = $finalOrderNum;
                $file = $dir . $fileOrderNum . '.json';
            }
            if ($stmtDup) { $stmtDup->close(); }
        }

        // Persist JSON to disk
        file_put_contents($file, json_encode($orderData, JSON_PRETTY_PRINT));

        // Read the file back to ensure we return the exact saved value from disk
        $saved = @json_decode(@file_get_contents($file), true);
        $savedOrderNumber = $saved && !empty($saved['order_number']) ? $saved['order_number'] : $finalOrderNum;

        header('Content-Type: application/json');
        http_response_code(200);
        echo json_encode(['success' => true, 'order_number' => $savedOrderNumber, 'file' => basename($file)]);
        exit;
    }

    // 2) DELIVERY AUTH AJAX (handle before any HTML output)
    if ($parsedJsonInput && isset($parsedJsonInput['action'])) {
        header('Content-Type: application/json');
        $action = $parsedJsonInput['action'];

        // delivery_register
        if ($action === 'delivery_register') {
            $fullname = trim($parsedJsonInput['fullname'] ?? '');
            $email = trim($parsedJsonInput['email'] ?? '');
            $password = $parsedJsonInput['password'] ?? '';
            $address = trim($parsedJsonInput['address'] ?? '');
            $contact = trim($parsedJsonInput['contact'] ?? '');

            if (strlen($fullname) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($password) < 6) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid input']);
                exit;
            }

            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $stmt = $conn->prepare("INSERT INTO customerregistration (FullName, Email, Password, Address, ContactNumber) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("sssss", $fullname, $email, $hashed, $address, $contact);

            if ($stmt->execute()) {
                $id = $stmt->insert_id;
                echo json_encode([
                    'success' => true,
                    'user' => ['id' => $id, 'name' => $fullname, 'email' => $email, 'address' => $address]
                ]);
            } else {
                // return DB error (likely duplicate email)
                http_response_code(400);
                echo json_encode(['error' => 'Email already exists']);
            }
            $stmt->close();
            exit;
        }

        // delivery_login
        if ($action === 'delivery_login') {
            $email = trim($parsedJsonInput['email'] ?? '');
            $password = $parsedJsonInput['password'] ?? '';

            $stmt = $conn->prepare("SELECT CustomerRegistrationID, FullName, Password, Address, ContactNumber FROM customerregistration WHERE Email = ?");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $res = $stmt->get_result();

            if ($row = $res->fetch_assoc()) {
                if (password_verify($password, $row['Password'])) {
                    echo json_encode([
                        'success' => true,
                        'user' => [
                            'id' => $row['CustomerRegistrationID'],
                            'name' => $row['FullName'],
                            'email' => $email,
                            'address' => $row['Address'],
                            'contact' => $row['ContactNumber']
                        ]
                    ]);
                } else {
                    http_response_code(401);
                    echo json_encode(['error' => 'Invalid password']);
                }
            } else {
                http_response_code(404);
                echo json_encode(['error' => 'Email not found']);
            }
            $stmt->close();
            exit;
        }

        // update_user_details
        if ($action === 'update_user_details') {
            $user_id = intval($parsedJsonInput['user_id'] ?? 0);
            $fullname = trim($parsedJsonInput['fullname'] ?? '');
            $email = trim($parsedJsonInput['email'] ?? '');
            $contact = trim($parsedJsonInput['contact'] ?? '');
            $address = trim($parsedJsonInput['address'] ?? '');

            if ($user_id <= 0 || strlen($fullname) < 2 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid input']);
                exit;
            }

            $stmt = $conn->prepare("UPDATE customerregistration SET FullName = ?, Email = ?, ContactNumber = ?, Address = ? WHERE CustomerRegistrationID = ?");
            $stmt->bind_param("ssssi", $fullname, $email, $contact, $address, $user_id);

            if ($stmt->execute()) {
                if ($stmt->affected_rows > 0) {
                    echo json_encode(['success' => true]);
                } else {
                    http_response_code(404);
                    echo json_encode(['error' => 'User not found or no changes made']);
                }
            } else {
                http_response_code(500);
                echo json_encode(['error' => 'Database update failed']);
            }
            $stmt->close();
            exit;
        }

        // get_order_history
        if ($action === 'get_order_history') {
            $user_email = trim($parsedJsonInput['email'] ?? '');
            
            error_log("get_order_history called with email: " . $user_email);
            
            if (empty($user_email) || !filter_var($user_email, FILTER_VALIDATE_EMAIL)) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid email']);
                exit;
            }

            // Get orders from JSON files
            $orders = [];
            $ordersDir = $uploadsDir . 'orders/';
            error_log("Looking for orders in: " . $ordersDir);
            
            if (is_dir($ordersDir)) {
                $files = scandir($ordersDir);
                error_log("Found " . count($files) . " files in orders directory");
                
                foreach ($files as $file) {
                    if ($file !== '.' && $file !== '..' && pathinfo($file, PATHINFO_EXTENSION) === 'json') {
                        $orderData = json_decode(file_get_contents($ordersDir . $file), true);
                        if ($orderData && isset($orderData['customer']) && 
                            isset($orderData['customer']['email']) && 
                            $orderData['customer']['email'] === $user_email &&
                            $orderData['mode'] === 'delivery') {
                            // Debug: log review-detection for this order (temporary)
                            error_log('[customer_menu] delivered order ' . ($orderData['order_number'] ?? '[no-number]') . ' reviewed=' . ($reviewed ? '1' : '0') . ' json_rating=' . (isset($orderData['customer_rating']) ? var_export($orderData['customer_rating'], true) : 'null') . " json_review='" . substr($orderData['customer_review'] ?? '', 0, 120) . "' user_email=" . $user_email);

                            // Prefer order_number from JSON; fallback to filename when missing
                            $orderNumFromJson = isset($orderData['order_number']) && $orderData['order_number'] !== '' ? $orderData['order_number'] : pathinfo($file, PATHINFO_FILENAME);
                            $orders[] = [
                                'order_number' => $orderNumFromJson,
                                'timestamp' => $orderData['timestamp'],
                                'total' => $orderData['total'],
                                'status' => $orderData['status'] ?? 'pending'
                            ];
                            error_log("Found matching order: " . $orderData['order_number']);
                        }
                    }
                }
                // Sort by timestamp (newest first)
                usort($orders, function($a, $b) {
                    return strtotime($b['timestamp']) - strtotime($a['timestamp']);
                });
            }
            
            error_log("Returning " . count($orders) . " orders");
            echo json_encode(['success' => true, 'orders' => $orders]);
            exit;
        }

        // get_active_orders (pending, processing, out_for_delivery)
        if ($action === 'get_active_orders') {
            $user_email = trim($parsedJsonInput['email'] ?? '');
            
            error_log("get_active_orders called with email: " . $user_email);
            
            if (empty($user_email) || !filter_var($user_email, FILTER_VALIDATE_EMAIL)) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid email']);
                exit;
            }

            // Get active orders from JSON files
            $orders = [];
            $ordersDir = $uploadsDir . 'orders/';
            $activeStatuses = ['pending', 'processing', 'out_for_delivery'];
            
            if (is_dir($ordersDir)) {
                $files = scandir($ordersDir);
                
                foreach ($files as $file) {
                    if ($file !== '.' && $file !== '..' && pathinfo($file, PATHINFO_EXTENSION) === 'json') {
                        $orderData = json_decode(file_get_contents($ordersDir . $file), true);
                        if ($orderData && isset($orderData['customer']) && 
                            isset($orderData['customer']['email']) && 
                            $orderData['customer']['email'] === $user_email &&
                            $orderData['mode'] === 'delivery' &&
                            in_array($orderData['status'] ?? 'pending', $activeStatuses)) {
                            // Prefer order_number from JSON; fallback to filename when missing
                            $orderNumFromJson = isset($orderData['order_number']) && $orderData['order_number'] !== '' ? $orderData['order_number'] : pathinfo($file, PATHINFO_FILENAME);
                            $orders[] = [
                                'order_number' => $orderNumFromJson,
                                'timestamp' => $orderData['timestamp'],
                                'total' => $orderData['total'],
                                'status' => $orderData['status'] ?? 'pending',
                                'estimated_delivery_time' => $orderData['estimated_delivery_time'] ?? null,
                                'rider' => $orderData['rider'] ?? null
                            ];
                        }
                    }
                }
                // Sort by timestamp (newest first)
                usort($orders, function($a, $b) {
                    return strtotime($b['timestamp']) - strtotime($a['timestamp']);
                });
            }
            
            echo json_encode(['success' => true, 'orders' => $orders]);
            exit;
        }

        // get_delivered_orders
        if ($action === 'get_delivered_orders') {
            $user_email = trim($parsedJsonInput['email'] ?? '');
            
            error_log("get_delivered_orders called with email: " . $user_email);
            
            if (empty($user_email) || !filter_var($user_email, FILTER_VALIDATE_EMAIL)) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid email']);
                exit;
            }

            // Get delivered orders from moved JSON files in `deleted_json/`
            $orders = [];
            $ordersDir = $uploadsDir . 'orders/deleted_json/';

            // If the deleted_json directory doesn't exist, return empty list
            if (is_dir($ordersDir)) {
                $files = scandir($ordersDir);
                
                foreach ($files as $file) {
                    if ($file !== '.' && $file !== '..' && pathinfo($file, PATHINFO_EXTENSION) === 'json') {
                        $orderData = json_decode(file_get_contents($ordersDir . $file), true);
                        if ($orderData && isset($orderData['customer']) && 
                            isset($orderData['customer']['email']) && 
                            $orderData['customer']['email'] === $user_email &&
                            $orderData['mode'] === 'delivery' &&
                            ($orderData['status'] ?? 'pending') === 'delivered') {

                            // Determine whether this order has already been reviewed.
                            // Prefer reviews stored directly in the moved JSON (newer behavior),
                            // then fall back to the `orders` table and finally to
                            // the `delivery_order_reviews` analytics table.
                            $reviewed = false;
                            $customer_rating = null;
                            $customer_review = null;

                            // 1) Check JSON first (we persist reviews into the moved JSON on submit)
                            if (!empty($orderData['customer_rating'])) {
                                $reviewed = true;
                                $customer_rating = (int)$orderData['customer_rating'];
                            }
                            if (!$reviewed && !empty($orderData['customer_review'])) {
                                $reviewed = true;
                                $customer_review = $orderData['customer_review'];
                            }
                            // 2) If not found in JSON, check the `orders` table
                            $stmtR = $conn->prepare("SELECT customer_rating, customer_review FROM orders WHERE order_number = ? LIMIT 1");
                            if ($stmtR) {
                                $stmtR->bind_param('s', $orderData['order_number']);
                                if ($stmtR->execute()) {
                                    $resR = $stmtR->get_result();
                                    if ($resR && $rowR = $resR->fetch_assoc()) {
                                        if ($rowR['customer_rating'] !== null && $rowR['customer_rating'] !== '') {
                                            $reviewed = true;
                                            $customer_rating = (int)$rowR['customer_rating'];
                                        }
                                        if (!empty($rowR['customer_review'])) {
                                            $customer_review = $rowR['customer_review'];
                                            $reviewed = true;
                                        }
                                    }
                                }
                                $stmtR->close();
                            }

                            // Prefer order_number from JSON; fallback to filename when missing
                            $orderNumFromJson = isset($orderData['order_number']) && $orderData['order_number'] !== '' ? $orderData['order_number'] : pathinfo($file, PATHINFO_FILENAME);
                            $orders[] = [
                                'order_number' => $orderNumFromJson,
                                'timestamp' => $orderData['timestamp'],
                                'total' => $orderData['total'],
                                'status' => $orderData['status'] ?? 'pending',
                                'estimated_delivery_time' => $orderData['estimated_delivery_time'] ?? null,
                                'rider' => $orderData['rider'] ?? null,
                                'reviewed' => $reviewed,
                                'customer_rating' => $customer_rating,
                                'customer_review' => $customer_review
                            ];
                        }
                    }
                }
                // Sort by timestamp (newest first)
                usort($orders, function($a, $b) {
                    return strtotime($b['timestamp']) - strtotime($a['timestamp']);
                });
            }
            
            echo json_encode(['success' => true, 'orders' => $orders]);
            exit;
        }

        // submit_review
        if ($action === 'submit_review') {
            error_log('[customer_menu] submit_review called. Raw input: ' . substr($rawJsonInput ?? '', 0, 1000));
            $order_id = trim($parsedJsonInput['order_id'] ?? '');
            $star_rating = intval($parsedJsonInput['star_rating'] ?? 0);
            $review_text = trim($parsedJsonInput['review_text'] ?? '');
            $rider_name = trim($parsedJsonInput['rider_name'] ?? '');

            if (empty($order_id) || $star_rating < 1 || $star_rating > 5) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid input data']);
                exit;
            }

            // Get order details from JSON file
            $ordersDir = $uploadsDir . 'orders/deleted_json/';
            $orderFile = $ordersDir . $order_id . '.json';

            if (!file_exists($orderFile)) {
                http_response_code(404);
                echo json_encode(['error' => 'Order not found']);
                exit;
            }

            $orderData = json_decode(file_get_contents($orderFile), true);
            if (!$orderData || !isset($orderData['customer'])) {
                http_response_code(404);
                echo json_encode(['error' => 'Invalid order data']);
                exit;
            }

            // Get customer ID from customerregistration table using email
            $customer_email = $orderData['customer']['email'] ?? '';
            if (empty($customer_email)) {
                http_response_code(400);
                echo json_encode(['error' => 'Customer email not found in order data']);
                exit;
            }

            $stmt_customer = $conn->prepare("SELECT CustomerRegistrationID FROM customerregistration WHERE Email = ?");
            $stmt_customer->bind_param("s", $customer_email);
            $stmt_customer->execute();
            $result_customer = $stmt_customer->get_result();
            
            if ($result_customer->num_rows === 0) {
                http_response_code(404);
                echo json_encode(['error' => 'Customer not found in database']);
                exit;
            }
            
            $customer_row = $result_customer->fetch_assoc();
            $customer_id = $customer_row['CustomerRegistrationID'];
            $stmt_customer->close();

            // Get staff ID from session (assuming staff who processed the order)
            $staff_id = $_SESSION['id'] ?? null;

            // Prepare data for database insertion
            $customer_name = $orderData['customer']['fullname'] ?? 'Unknown Customer';
            $date_delivered = date('Y-m-d H:i:s', strtotime($orderData['timestamp']));

            // Extract numeric order_id from order_number (e.g., "DEL-181125-01" -> 18112501)
            $numeric_order_id = (int) preg_replace('/[^0-9]/', '', $order_id);

            // Persist review into the moved JSON file so the UI reads the review on refresh
            $json_saved = false;
            try {
                $orderData['customer_rating'] = $star_rating;
                $orderData['customer_review'] = $review_text;
                $tmpFile = $ordersDir . $order_id . '.json.tmp';
                if (file_put_contents($tmpFile, json_encode($orderData, JSON_PRETTY_PRINT)) === false) {
                    error_log('[customer_menu] Failed to write temp review JSON for ' . $order_id);
                } else {
                    // atomic replace
                    if (@rename($tmpFile, $orderFile)) {
                        $json_saved = true;
                    } else {
                        // attempt copy fallback
                        if (@copy($tmpFile, $orderFile)) {
                            @unlink($tmpFile);
                            $json_saved = true;
                        } else {
                            error_log('[customer_menu] Failed to move review JSON into place for ' . $order_id);
                        }
                    }
                }
            } catch (Exception $e) {
                error_log('[customer_menu] Exception while saving review into JSON: ' . $e->getMessage());
            }

                // First: attempt to update the main `orders` table with rating/review (if the columns exist)
                try {
                    $update = $conn->prepare("UPDATE orders SET customer_rating = ?, customer_review = ?, rating_timestamp = NOW() WHERE order_number = ?");
                    if ($update) {
                        $update->bind_param("iss", $star_rating, $review_text, $order_id);
                        if (!$update->execute()) {
                            error_log('[customer_menu] Failed to update orders table for order ' . $order_id . ': ' . $update->error);
                        }
                        $update->close();
                    } else {
                        error_log('[customer_menu] orders UPDATE prepare() failed: ' . $conn->error);
                    }
                } catch (Exception $e) {
                    error_log('[customer_menu] Exception while updating orders table: ' . $e->getMessage());
                }

                // Also keep the existing delivery_order_reviews insertion for backwards compatibility / analytics
                // but the table might not exist on some installs. Check first to avoid fatal errors.
                $tableCheck = $conn->query("SHOW TABLES LIKE 'delivery_order_reviews'");
                if ($tableCheck && $tableCheck->num_rows > 0) {
                    $stmt = $conn->prepare("INSERT INTO delivery_order_reviews (customer_id, customer_name, date_delivered, staff_id, order_id, rider_name, star_rating, review_text) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    if ($stmt) {
                        $stmt->bind_param("issiiiss", $customer_id, $customer_name, $date_delivered, $staff_id, $numeric_order_id, $rider_name, $star_rating, $review_text);
                        if ($stmt->execute()) {
                            echo json_encode(['success' => true, 'message' => 'Review submitted successfully', 'json_saved' => $json_saved]);
                        } else {
                            error_log('[customer_menu] Failed to insert into delivery_order_reviews: ' . $stmt->error);
                            // return success if orders update succeeded earlier; otherwise notify failure
                            echo json_encode(['success' => true, 'message' => 'Review saved to orders table (failed to insert analytics row)', 'json_saved' => $json_saved]);
                        }
                        $stmt->close();
                    } else {
                        error_log('[customer_menu] prepare() for delivery_order_reviews failed: ' . $conn->error);
                        echo json_encode(['success' => true, 'message' => 'Review saved to orders table (prepare failed)', 'json_saved' => $json_saved]);
                    }
                } else {
                    error_log('[customer_menu] delivery_order_reviews table not found; skipping insert.');
                    echo json_encode(['success' => true, 'message' => 'Review saved to orders table (reviews table missing)', 'json_saved' => $json_saved]);
                }

                exit;
        }

        // unknown action
        http_response_code(400);
        echo json_encode(['error' => 'Unknown action']);
        exit;
    }

    // If not handled above, fall through to normal HTML response (no action/order_number)
}

// Ensure $conn exists before using it
if (!$conn) {
    die("Database connection not established.");
}

// --- Stock availability helpers (copied/adapted from process_order/counter.php)
/**
 * Check if an ingredient has sufficient stock
 */
function hasIngredientsAvailable($conn, $ingredientName, $requiredQty = 1) {
    $total = 0.0;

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

    return $total >= floatval($requiredQty);
}

/**
 * Check if a menu item with specific size has all ingredients available
 * Returns array of missing ingredients (empty = available)
 */
function checkItemAvailability($conn, $itemId, $size = 'R', $checkBaseOnly = false) {
    $missingIngredients = [];
    $flavorPowders = [
        'Cheese Powder', 'Cheese',
        'Sour & Cream Powder', 'Sour & Cream',
        'BBQ Powder', 'BBQ',
        'Butter Cheese Powder', 'Butter Cheese',
        'Honey Butter Powder', 'Honey Butter'
    ];

    $stmt = $conn->prepare("SELECT ingredient_name, quantity_per_serving, unit, size FROM MenuItemIngredients WHERE item_id = ? ORDER BY id ASC");
    if (!$stmt) return $missingIngredients;
    $stmt->bind_param('i', $itemId);
    if (!$stmt->execute()) { $stmt->close(); return $missingIngredients; }

    $result = $stmt->get_result();
    if ($result && $result->num_rows === 0) { $stmt->close(); return ['__no_ingredients__']; }

    $req = trim((string)$size);
    $normalizedReq = null;
    if ($req === 'R') $normalizedReq = 'regular';
    elseif ($req === 'L') $normalizedReq = 'large';
    elseif (preg_match('/^[0-9]+$/', $req)) $normalizedReq = $req;
    else $normalizedReq = strtolower($req);

    while ($ingredient = $result->fetch_assoc()) {
        $ingredientName = trim($ingredient['ingredient_name']);
        if ($checkBaseOnly && in_array($ingredientName, $flavorPowders)) continue;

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
                if ($normalizedReq === 'regular' && in_array($rowLower, ['r','reg','regular'])) $includeRow = true;
                elseif ($normalizedReq === 'large' && in_array($rowLower, ['l','lg','large'])) $includeRow = true;
                elseif ($normalizedReq === $rowLower) $includeRow = true;
            }
        }

        if (!$includeRow) continue;

        $qtyNeeded = floatval($ingredient['quantity_per_serving']);
        if (!hasIngredientsAvailable($conn, $ingredientName, $qtyNeeded)) {
            $missingIngredients[] = $ingredientName;
        }
    }

    $stmt->close();
    return $missingIngredients;
}
// Fetch categories
$categories = $conn->query("SELECT * FROM category ORDER BY Name ASC");

// Selected category and its items
$selected_category = isset($_GET['category_id']) ? intval($_GET['category_id']) : null;
$items = null;
$catName = null;

if ($selected_category) {
    $stmt = $conn->prepare("SELECT * FROM category WHERE CategoryID = ?");
    $stmt->bind_param("i", $selected_category);
    $stmt->execute();
    $cres = $stmt->get_result();

    $selectedCategory = null;
    if ($cres && $r = $cres->fetch_assoc()) {
        $selectedCategory = $r;
        $catName = $r['Name'];
    }
    $stmt->close();

    $stmt2 = $conn->prepare("SELECT * FROM MenuItem WHERE CategoryID = ? ORDER BY ItemID ASC");
    $stmt2->bind_param("i", $selected_category);
    $stmt2->execute();
    $items = $stmt2->get_result();
    $stmt2->close();
}


// If opened via QR with ?order=ORD-xxxx, load the saved JSON order (if exists) so front-end can pre-populate cart
$loadedOrderJson = null;
if (!empty($_GET['order'])) {
    $orderKey = preg_replace('/[^A-Za-z0-9\-\_]/', '', $_GET['order']);
    $orderFile = $uploadsDir . 'orders/' . $orderKey . '.json';
    if (file_exists($orderFile)) {
        $loadedOrderJson = file_get_contents($orderFile);
        // keep as-is (JSON string) to pass to JS
    }
}

// Handle reset parameter to show entry screen
$showEntryScreen = isset($_GET['reset']) && $_GET['reset'] === '1';

// Handle AJAX requests for reservations
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    
    if ($_POST['action'] === 'get_tables') {
        $tables = [];
        $result = $conn->query("SELECT * FROM cafe_tables ORDER BY table_number");
        while ($row = $result->fetch_assoc()) {
            // Check if table has any confirmed reservations for today or future dates
            $today = date('Y-m-d');
            $stmt = $conn->prepare("SELECT COUNT(*) as reservation_count FROM table_reservations WHERE table_id = ? AND reservation_date >= ? AND status IN ('pending', 'confirmed')");
            $stmt->bind_param("is", $row['id'], $today);
            $stmt->execute();
            $reservation_result = $stmt->get_result();
            $reservation_data = $reservation_result->fetch_assoc();
            $stmt->close();

            // Also check JSON files for pending reservations
            $pending_dir = '../uploads/table_reservation_pending/';
            $json_count = 0;
            if (is_dir($pending_dir)) {
                $json_files = glob($pending_dir . '*.json');
                foreach ($json_files as $json_file) {
                    $json_data = json_decode(file_get_contents($json_file), true);
                    if ($json_data &&
                        isset($json_data['status']) && $json_data['status'] === 'pending' &&
                        $json_data['table_id'] == $row['id'] &&
                        $json_data['reservation_date'] >= $today) {
                        $json_count++;
                    }
                }
            }

            $row['is_reserved'] = ($reservation_data['reservation_count'] + $json_count) > 0;
            $tables[] = $row;
        }
        echo json_encode(['success' => true, 'tables' => $tables]);
        exit;
    }
    
    if ($_POST['action'] === 'get_table_reservations') {
        $date = $_POST['date'] ?? '';
        $table_id = $_POST['table_id'] ?? '';
        
        if (empty($date) || empty($table_id)) {
            echo json_encode(['success' => false, 'error' => 'Date and table ID required']);
            exit;
        }
        
        $reservations = [];
        // ONLY get confirmed reservations for calendar display
        $stmt = $conn->prepare("SELECT *, TIME_FORMAT(reservation_time, '%H:%i') as reservation_time_formatted FROM table_reservations WHERE reservation_date = ? AND table_id = ? AND status = 'confirmed'");
        $stmt->bind_param("si", $date, $table_id);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $row['reservation_time'] = $row['reservation_time_formatted'];
            unset($row['reservation_time_formatted']);
            $reservations[] = $row;
        }
        $stmt->close();
        
        // DO NOT include pending reservations from JSON files for calendar
        // Pending reservations should not mark calendar as reserved
        
        echo json_encode(['success' => true, 'reservations' => $reservations]);
        exit;
    }
    
    if ($_POST['action'] === 'make_reservation') {
        $table_id = $_POST['table_id'] ?? '';
        $date = $_POST['date'] ?? '';
        $time = $_POST['time'] ?? '';
        $customer_name = $_POST['customer_name'] ?? '';
        $customer_contact = $_POST['customer_contact'] ?? '';
        $number_of_guests = $_POST['number_of_guests'] ?? '';
        $notes = $_POST['notes'] ?? '';

        if (empty($table_id) || empty($date) || empty($time) || empty($customer_name) || empty($customer_contact) || empty($number_of_guests)) {
            echo json_encode(['success' => false, 'message' => 'All required fields must be filled']);
            exit;
        }

        // Check if reservation already exists in database
        $stmt = $conn->prepare("SELECT id FROM table_reservations WHERE table_id = ? AND reservation_date = ? AND TIME_FORMAT(reservation_time, '%H:%i') = ? AND status IN ('pending', 'confirmed')");
        $timeFormatted = date('H:i', strtotime($time));
        $stmt->bind_param("iss", $table_id, $date, $timeFormatted);
        $stmt->execute();
        $result = $stmt->get_result();
        
        if ($result->num_rows > 0) {
            echo json_encode(['success' => false, 'message' => 'This time slot is already reserved']);
            $stmt->close();
            exit;
        }
        $stmt->close();

        // Check if reservation JSON file already exists for this time slot
        $reservation_dir = '../uploads/table_reservation_pending/';
        if (!is_dir($reservation_dir)) {
            mkdir($reservation_dir, 0755, true);
        }

        $reservation_filename = $table_id . '_' . $date . '_' . str_replace(':', '-', $time) . '.json';
        $reservation_file = $reservation_dir . $reservation_filename;

        if (file_exists($reservation_file)) {
            echo json_encode(['success' => false, 'message' => 'This time slot is already reserved']);
            exit;
        }

        // Create reservation data
        $reservation_data = [
            'table_id' => $table_id,
            'customer_name' => $customer_name,
            'customer_contact' => $customer_contact,
            'reservation_date' => $date,
            'reservation_time' => $time,
            'number_of_guests' => $number_of_guests,
            'notes' => $notes,
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
            'id' => uniqid('reservation_', true)
        ];

        // Save to JSON file
        if (file_put_contents($reservation_file, json_encode($reservation_data, JSON_PRETTY_PRINT))) {
            echo json_encode(['success' => true, 'message' => 'Reservation created successfully']);
        } else {
            echo json_encode(['success' => false, 'message' => 'Failed to create reservation']);
        }

        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width, initial-scale=1" />
<title>Menu - Customer</title>

    <!-- Bootstrap 5 CSS (CDN) -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Font Awesome -->
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    <!-- Google Fonts for cursive title -->
    <link href="https://fonts.googleapis.com/css2?family=Dancing+Script:wght@400;700&family=Roboto:wght@300;400;500;700&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/canvas-confetti@1.6.0/dist/confetti.browser.min.js"></script>
<style>



:root { --accent: #2d6a4f; --card: #fff; }
body {margin: 0;font-family: Arial, sans-serif;background: #f6faf8;color: #0b3b2e;min-height: 100vh;display: flex;flex-direction: row;}
/* Sidebar */
.sidebar {width: 300px;background: linear-gradient(180deg, #eaf7ee, #ddf3e6);padding: 20px;box-shadow: 2px 0 8px rgba(0,0,0,0.05);overflow-y: auto;height: 100vh;flex-shrink: 0; }
.sidebar h2 { text-align:center; margin:0 0 16px; color:var(--accent); }
.cat { background:var(--card); border-radius:12px; padding:12px; margin-bottom:12px; cursor:pointer; display:flex; gap:10px; align-items:center; border:1px solid #e1efe3; }
.cat img { width:72px; height:56px; object-fit:cover; border-radius:8px; }
.cat .name { font-weight:600; color:var(--accent); }
.cat .type { font-size:12px; color:#557a66; }
.cat:hover { transform:translateY(-3px); box-shadow:0 8px 18px rgba(45,106,79,0.08); }
/* Main */
.main {flex: 1;padding: 20px;overflow-y: auto;min-height: 100vh;}
.header h1 { margin:0; color:var(--accent); }
.grid { display:grid; grid-template-columns:repeat(4,1fr); gap:20px; margin-top:18px; }
.card { background:var(--card); border-radius:12px; padding:12px; text-align:center; border:1px solid #e6efe7; display:flex; flex-direction:column; align-items:center; min-height:200px; cursor:pointer; position: relative; }
.card.unavailable { opacity: 0.6; cursor: not-allowed; filter: grayscale(50%); pointer-events: none; }
.card.unavailable:hover { transform: none; box-shadow: 0 10px 30px rgba(0,0,0,0.2); }
.not-available-badge { position: absolute; top: 10px; right: 10px; background: rgba(220, 53, 69, 0.95); color: white; padding: 4px 10px; border-radius: 12px; font-size: 11px; font-weight: 800; text-transform: uppercase; z-index: 10; box-shadow: 0 2px 8px rgba(0,0,0,0.3); }
.card img { width:100%; height:120px; object-fit:cover; border-radius:8px; margin-bottom:10px; }
.card h3 { margin:6px 0 4px; font-size:15px; color:#0b3b2e; }
.price { font-weight:700; color:var(--accent); font-size:14px; margin-top:auto; }
.empty { height:120px; display:flex; align-items:center; justify-content:center; color:#9aaea0; background:#fbfdfb; border-radius:8px; }

/* Responsive */
@media (max-width:1100px){ .grid{grid-template-columns:repeat(3,1fr)} .sidebar{width:240px} }
@media (max-width:800px){body{flex-direction:column}.sidebar{width:100%;box-shadow:none; height:auto; max-height:40vh; overflow:auto;}.grid{grid-template-columns:repeat(2,1fr)}.main { padding: 12px; }#cartButton { right: 20px; }}
@media (max-width:480px){ .grid{grid-template-columns:repeat(1,1fr)} }

/* ITEM MODAL */
.modal-inline { display:none; position:fixed; inset:0; background:rgba(0,0,0,0.7); z-index:10000; align-items:center; justify-content:center; padding:16px; }
.modal-inline .box { background:#fff; color:#0b3b2e; padding:18px; border-radius:10px; width:100%; max-width:760px; box-shadow:0 8px 20px rgba(0,0,0,0.2); }
.modal-inline h2 { margin:0 0 12px; font-size:18px; font-weight:600; }
.modal-inline img { width:100%; height:auto; border-radius:8px; margin-bottom:12px; }
.size-option { display:inline-block; padding:12px 18px; border:2px solid #e6efe7; border-radius:12px; margin-right:10px; cursor:pointer; font-weight:700; font-size:15px; background:#fff; color:#1b4332; box-shadow:0 6px 12px rgba(0,0,0,0.06); }
.size-option.selected { background:var(--accent); color:#fff; border-color:var(--accent); }
.addon-chip { display:inline-flex; align-items:center; gap:8px; padding:10px 12px; border-radius:12px; border:2px solid #f0f0f0; background:#fff; cursor:pointer; font-weight:600; font-size:13px; box-shadow:0 6px 12px rgba(0,0,0,0.04); margin:6px 6px 6px 0; }
.addon-chip.selected { background:var(--accent); color:#fff; border-color:var(--accent); }
.addon-chip .chip-price { font-size:12px; opacity:0.95; margin-left:6px; font-weight:700; }
.item-modal-divider { height:1px; background:linear-gradient(90deg,#e6efe7,#dfeff0); margin:14px 0; border-radius:2px; }
/* CART BUTTON - circular icon with badge in bottom-right */
#cartButton {position: fixed; right: 20px; bottom: 20px; background: var(--accent); color: #fff; border: none; border-radius: 50%; width:64px; height:64px; padding:0; font-size:16px; font-weight:700; cursor: pointer; box-shadow: 0 10px 30px rgba(45,106,79,0.18); display:flex; align-items:center; justify-content:center; z-index:10001;}
#cartButton svg { width:28px; height:28px; fill: #fff; }
#cartCount { position: absolute; top: -6px; right: -6px; display:inline-flex; align-items:center; justify-content:center; width:22px; height:22px; border-radius:50%; background:#fff; color:var(--accent); font-weight:800; box-shadow:0 4px 10px rgba(0,0,0,0.08); font-size:12px; }
/* ENTRY SCREEN - misty green overlay and improved card */
#entryScreen {position:fixed;inset:0;background: linear-gradient(180deg,#ebf7ee 0%, #e2f3e7 60%);display:flex;justify-content:center;align-items:center;z-index:99999;}
#tapEntryScreen {position:fixed;inset:0;background: linear-gradient(180deg,#f0f9f4 0%, #e8f5ed 50%, #d1f0e0 100%);display:flex;flex-direction:column;justify-content:flex-start;z-index:100000; overflow-y: scroll;}
.tap-section { background: linear-gradient(135deg, #22c55e, #16a34a); color: white; padding: 80px 50px; border-radius: 25px; margin: 30px 30px 10px 30px; box-shadow: 0 15px 35px rgba(34, 197, 94, 0.25); cursor: pointer; transition: all 0.3s ease; border: 2px solid rgba(255, 255, 255, 0.2); position: relative; overflow: hidden; }
.tap-section::before { content: ''; position: absolute; top: 0; left: -100%; width: 100%; height: 100%; background: linear-gradient(90deg, transparent, rgba(255, 255, 255, 0.2), transparent); transition: left 0.5s; }
.tap-section:hover::before { left: 100%; }
.tap-section:hover { transform: translateY(-5px); box-shadow: 0 20px 45px rgba(34, 197, 94, 0.3); }
.how-section { background: rgba(255, 255, 255, 0.01); padding: 40px 0; margin: 0; border-radius: 0; box-shadow: 0 10px 30px rgba(0, 0, 0, 0.08); border: none; backdrop-filter: blur(10px); }
.systems-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 20px; margin-top: 20px; }
.system-card { background: linear-gradient(135deg, #f0f9f4 0%, #e8f5ed 50%, #ffffff 100%); border: 2px solid rgba(34, 197, 94, 0.3); border-radius: 20px; padding: 25px; text-align: center; transition: all 0.4s ease; cursor: pointer; box-shadow: 0 8px 32px rgba(0, 0, 0, 0.1), 0 4px 16px rgba(34, 197, 94, 0.1); position: relative; overflow: hidden; }
.system-card::before { content: ''; position: absolute; top: 0; left: -100%; width: 100%; height: 100%; background: linear-gradient(90deg, transparent, rgba(255, 215, 0, 0.1), transparent); transition: left 0.6s; }
.system-card:hover::before { left: 100%; }
.system-card:hover { transform: translateY(-8px) scale(1.02); box-shadow: 0 16px 48px rgba(0, 0, 0, 0.15), 0 8px 24px rgba(34, 197, 94, 0.2); background: linear-gradient(135deg, #22c55e, #16a34a); color: white; border-color: rgba(255, 215, 0, 0.5); }
.system-card:hover .process { display: block; }
.system-card i { font-size: 48px; color: #22c55e; margin-bottom: 15px; transition: all 0.3s ease; filter: drop-shadow(0 2px 4px rgba(0, 0, 0, 0.1)); }
.system-card:hover i { color: #ffd700; transform: scale(1.1); filter: drop-shadow(0 4px 8px rgba(255, 215, 0, 0.3)); }
.system-card h4 { margin: 15px 0 10px; font-size: 22px; font-weight: 700; font-family: 'Roboto', sans-serif; text-transform: uppercase; letter-spacing: 1px; }
.system-card p { font-size: 15px; color: #666; font-family: 'Roboto', sans-serif; line-height: 1.6; font-style: italic; }
.system-card:hover p { color: rgba(255, 255, 255, 0.9); }
.process { margin-top: 20px; font-size: 14px; color: #555; text-align: left; font-family: 'Roboto', sans-serif; }
.system-card:hover .process { color: rgba(255, 255, 255, 0.9); }
.system-card:hover .process li { color: rgba(255, 255, 255, 0.9); }
.system-card:hover .process ul::before { background: #ffd700; }
.system-card:hover .process span { background: #ffd700; color: #22c55e; box-shadow: 0 2px 4px rgba(255, 215, 0, 0.4); }
.process ul { list-style: none; padding: 0; margin: 0; position: relative; }
.process ul::before { content: ''; position: absolute; left: 7px; top: 0; bottom: 0; width: 2px; background: #22c55e; }
.process li { margin-bottom: 10px; position: relative; padding-left: 30px; line-height: 1.4; }
.process li span { position: absolute; left: 0; top: 0; background: #22c55e; color: white; border-radius: 50%; width: 16px; height: 16px; display: flex; align-items: center; justify-content: center; font-size: 10px; font-weight: bold; z-index: 1; }
.image-carousel { position: relative; display: flex; align-items: center; justify-content: center; }
.arrow { position: absolute; top: 50%; transform: translateY(-50%); background: transparent; color: #22c55e; border: none; padding: 10px; cursor: pointer; font-size: 24px; transition: all 0.3s ease; z-index: 10; }
.arrow:hover { color: #16a34a; transform: translateY(-50%) scale(1.2); }
@media (min-width: 769px) {
    .mobile-slide { display: none !important; }
}
@media (max-width: 768px) {
    .desktop-slide { display: none !important; }
    .mobile-slide { display: flex !important; }
}
.left-arrow { left: 10px; }
.right-arrow { right: 10px; }
.entry-box {background:linear-gradient(180deg,#ffffff,#fbfff9);padding:28px 36px;border-radius:14px;text-align:center;min-width:320px;max-width:420px;box-shadow:0 30px 60px rgba(16,88,52,0.12);border:1px solid rgba(45,106,79,0.06);}
.entry-title { font-size:20px; margin:0 0 8px; color:#1f5b3f; font-weight:700; letter-spacing:0.2px; }
.entry-desc { font-size:13px; color:#4a6b5a; margin-bottom:16px; }
/* large action buttons */
.entry-actions { display:flex; gap:12px; justify-content:center; margin-bottom:8px; }
.entry-btn {flex:1;padding:12px 14px;border-radius:10px;font-weight:800;font-size:15px;color:#fff;border:none;cursor:pointer;display:flex;align-items:center;gap:10px;justify-content:center;box-shadow:0 8px 18px rgba(16,88,52,0.08);transition:transform .12s ease, box-shadow .12s ease;}
.entry-btn.kiosk { background:linear-gradient(180deg,#2d6a4f,#256b44); }
.entry-btn.delivery { background:linear-gradient(180deg,#40916c,#30865a); }
.entry-btn:hover { transform:translateY(-3px); box-shadow:0 18px 28px rgba(16,88,52,0.12); }
/* small helper under title */
.entry-sub { font-size:12px; color:#557a66; margin-top:10px; }
/* order mode badge unchanged */
#orderModeBadge {position: fixed;top: 18px;right: 20px;background:#fff;color:var(--accent);border:1px solid rgba(45,106,79,0.12);padding:8px 10px;border-radius:8px;cursor:pointer;box-shadow:0 4px 10px rgba(0,0,0,0.08);z-index:10002;font-weight:700;}

#profileBtn {position:fixed;top:18px;right:170px;background:#fff;color:var(--accent);border:1px solid rgba(45,106,79,0.12);padding:8px 10px;border-radius:8px;cursor:pointer;box-shadow:0 4px 10px rgba(0,0,0,0.08);z-index:10003;font-weight:700;}
/* CART PANEL — make it visually distinct from sidebar and ensure proper sizing/scrolling */
/* inner scroll area so header / total can stay visible if needed */
#cartPanel .items-wrap {max-height: calc(60vh - 80px);overflow-y: auto;padding-right: 6px;}
/* cart item styles */
.cart-item {display:flex;flex-direction:column;gap:8px;margin-bottom:10px;font-size:14px;padding:8px 6px;border-bottom:1px solid rgba(14,40,30,0.03);}
.cart-item .row-top {display: flex;flex-direction: column; /* stack name and price if needed */gap: 4px;align-items: flex-start;}
.cart-item .desc {font-weight: 600;color: #163c2a;white-space: normal; word-wrap: break-word; overflow: visible;}
.cart-item .price {align-self: flex-end; /* keep price to the right */}
.cart-item .actions {display:flex;justify-content:flex-end;gap:8px;}
.cart-item .actions button {border:none;padding:6px 8px;border-radius:8px;cursor:pointer;font-weight:700;font-size:13px;}
.cart-item .actions .edit { background:#f0f7f3; color:var(--accent); border:1px solid rgba(45,106,79,0.08); }
.cart-item .actions .del  { background:#f8d7da; color:#8a1f1f; border:1px solid rgba(217,83,79,0.12); }
/* CART PANEL - FIXED FOOTER PARA HINDI MA-TAKPAN NG SCROLL */
#cartPanel {position: fixed;right: 20px;bottom: 90px;width: 340px;max-width: calc(100% - 40px);background: #ffffff;border: 1px solid rgba(31, 91, 63, 0.1);border-radius: 16px;box-shadow: 0 20px 50px rgba(21,66,50,0.2);display: none;z-index: 11000;flex-direction: column;max-height: 70vh;overflow: hidden;font-family: inherit;}
.cart-header {padding: 12px 16px;border-bottom: 1px solid #e8f0e5;position: relative;background: #f8fcf9;border-radius: 16px 16px 0 0;}
.cart-header h3 {margin: 0;color: var(--accent);font-size: 18px;}
.items-wrap {flex: 1;overflow-y: auto;padding: 12px;padding-bottom: 8px;}
.cart-footer {padding: 12px;background: #f8fcf9;border-top: 1px solid #e8f0e5;border-radius: 0 0 16px 16px;}

#cartTotal {
    font-weight: 800;
    font-size: 18px;
    color: var(--accent);
    text-align: center;
    margin-bottom: 10px;
}

#checkoutBtn {
    width: 100%;
    padding: 14px;
    border-radius: 12px;
    background: linear-gradient(135deg, #2d6a4f, #1e5a3f);
    color: #fff;
    border: none;
    font-weight: 800;
    font-size: 16px;
    cursor: pointer;
    box-shadow: 0 6px 16px rgba(45,106,79,0.25);
    transition: all 0.2s ease;
}

#checkoutBtn:hover {
    transform: translateY(-2px);
    box-shadow: 0 10px 20px rgba(45,106,79,0.35);
}

#checkoutBtn:active {transform: translateY(0);}
.modal-overlay {
    position: fixed;
    inset: 0;
    background: rgba(0,0,0,0.5);
    display: flex;
    justify-content: center;
    align-items: center;
    z-index: 12000;
}
.modal-content {
    background: #fff;
    padding: 24px;
    border-radius: 12px;
    max-width: 320px;
    width: 100%;
    text-align: center;
}
.modal-actions { display: flex; justify-content: space-around; margin-top: 20px; }
.modal-actions button { padding: 8px 16px; border-radius: 8px; border: none; font-weight: 700; cursor: pointer; }
.modal-actions .btn-cancel { background: #ccc; color: #000; }
.modal-actions .btn-confirm { background: #d9534f; color: #fff; }
/* ===== Misty Green Delete Popup ===== */
#confirmDeleteModal {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(0, 0, 0, 0.45);
  z-index: 12000;
  justify-content: center;
  align-items: center;
  font-family: 'Poppins', sans-serif;
}

#confirmDeleteModal .modal-content.misty {
  background: #f0f7f4; /* misty green background */
  border: 2px solid #bcd3c2;
  border-radius: 16px;
  box-shadow: 0 10px 28px rgba(72, 96, 85, 0.25);
  padding: 24px 20px;
  text-align: center;
  max-width: 380px;
  width: 90%;
  animation: fadeIn 0.25s ease-out;
}

#confirmDeleteModal h3 {
  margin-bottom: 10px;
  color: #2d6a4f; /* deep green heading */
  font-size: 20px;
  font-weight: 700;
}

#confirmDeleteModal h3 i {
  color: #40916c;
  margin-right: 6px;
}

#confirmDeleteModal p {
  color: #52796f;
  font-size: 14px;
  margin-bottom: 22px;
}

#confirmDeleteModal .modal-actions {
  display: flex;
  justify-content: center;
  gap: 12px;
}

#confirmDeleteModal .modal-actions button {
  padding: 10px 16px;
  border-radius: 10px;
  font-weight: 600;
  cursor: pointer;
  transition: all 0.2s ease;
  min-width: 100px;
}

/* Cancel Button */
#confirmDeleteModal .btn-cancel {
  background: #d8f3dc;
  border: 1px solid #b7e4c7;
  color: #1b4332;
}
#confirmDeleteModal .btn-cancel:hover {
  background: #b7e4c7;
}

/* Confirm (Remove) Button */
#confirmDeleteModal .btn-confirm {
  background: #74c69d;
  border: 1px solid #52b788;
  color: #fff;
}
#confirmDeleteModal .btn-confirm:hover {
  background: #52b788;
}

/* Subtle fade/scale animation */
@keyframes fadeIn {
  from { opacity: 0; transform: scale(0.9); }
  to { opacity: 1; transform: scale(1); }
}
/* ===== Misty Green Edit Popup ===== */
#editCartModal {
  display: none;
  position: fixed;
  inset: 0;
  background: rgba(0,0,0,0.45);
  z-index: 12000;
  justify-content: center;
  align-items: center;
  font-family: 'Poppins', sans-serif;
}

#editCartModal .modal-content.misty {
  background: #f0f7f4;
  border: 2px solid #bcd3c2;
  border-radius: 16px;
  box-shadow: 0 10px 28px rgba(72,96,85,0.25);
  padding: 24px;
  max-width: 400px;
  width: 90%;
  animation: fadeIn 0.25s ease-out;
}

#editCartModal h3 {
  margin-bottom: 14px;
  color: #2d6a4f;
  font-size: 20px;
  font-weight: 700;
}

#editCartModal .input-group {
  display: flex;
  flex-direction: column;
  margin-bottom: 16px;
  text-align: left;
}

#editCartModal label {
  font-weight: 600;
  color: #1b4332;
  margin-bottom: 6px;
}

#editCartModal input,
#editCartModal textarea {
  border: 1px solid #b7e4c7;
  border-radius: 10px;
  padding: 10px;
  font-size: 14px;
  color: #2d6a4f;
  background: #fff;
  resize: none;
  outline: none;
}

#editCartModal input:focus,
#editCartModal textarea:focus {
  border-color: #74c69d;
  box-shadow: 0 0 5px rgba(116,198,157,0.4);
}

#editCartModal .modal-actions {
  display: flex;
  justify-content: center;
  gap: 12px;
}

#editCartModal .btn-cancel {
  background: #d8f3dc;
  border: 1px solid #b7e4c7;
  color: #1b4332;
}
#editCartModal .btn-cancel:hover { background: #b7e4c7; }

#editCartModal .btn-confirm {
  background: #74c69d;
  border: 1px solid #52b788;
  color: #fff;
}
#editCartModal .btn-confirm:hover { background: #52b788; }

/* Calendar Styles */
#reservationCalendar {
    width: 100vw;
    min-height: 100vh;
    background: #f8f9fa;
    display: none;
}

.reservations-calendar-container {
    width: 100%;
    max-width: none;
    margin: 0;
    background: white;
    border-radius: 0;
    box-shadow: none;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    gap: 20px;
    padding: 20px;
    min-height: calc(100vh - 40px);
}

.calendar-section {
    flex: 1;
    background: #f8fff9;
    border-radius: 15px;
    padding: 20px;
    border: 2px solid #e8f5ea;
}

.calendar-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 20px;
}

.calendar-header h6 {
    font-weight: 700;
    color: #2d6a4f;
    margin: 0;
}

.calendar-grid {
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 5px;
}

.calendar-day-header {
    text-align: center;
    font-weight: 600;
    color: #6b8e23;
    padding: 10px 0;
    font-size: 14px;
}

.calendar-days {
    grid-column: 1 / -1;
    display: grid;
    grid-template-columns: repeat(7, 1fr);
    gap: 5px;
}

.calendar-day {
    aspect-ratio: 1;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 8px;
    cursor: pointer;
    transition: all 0.3s ease;
    font-weight: 500;
    position: relative;
}

.calendar-day:hover {
    background: #52b788;
    color: white;
}

.calendar-day.selected {
    background: #4caf50;
    color: white;
    box-shadow: 0 4px 15px rgba(76, 175, 80, 0.3);
}

.calendar-day.today {
    border: 2px solid #52b788;
    font-weight: 700;
}

.calendar-day.has-reservations {
    background: #d4edda;
    color: #155724;
    font-weight: 700;
    border: 2px solid #c3e6cb;
}

.calendar-day.has-reservations:hover {
    background: #28a745;
    color: white;
    border-color: #28a745;
}

.calendar-day.disabled {
    color: #ccc;
    cursor: not-allowed;
}

.calendar-day.disabled:hover {
    background: transparent;
    color: #ccc;
}

.time-slots-section {
    flex: 1;
    background: #f8fff9;
    border-radius: 15px;
    padding: 20px;
    border: 2px solid #e8f5ea;
}

.selected-date-info {
    text-align: center;
    color: #6b8e23;
    margin-bottom: 20px;
}

.time-slots-container {
    margin-bottom: 20px;
}

.time-slots-date {
    color: #2d6a4f;
    font-weight: 700;
    margin-bottom: 15px;
    text-align: center;
}

.time-slots-grid {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: 12px;
}

.time-slot {
    padding: 15px 8px;
    border-radius: 8px;
    text-align: center;
    cursor: pointer;
    transition: all 0.3s ease;
    font-weight: 600;
    font-size: 13px;
    border: 2px solid #e8f5ea;
    min-height: 80px;
    display: flex;
    flex-direction: column;
    justify-content: center;
    align-items: center;
}

.time-slot.available {
    background: #e8f5ea;
    color: #2d6a4f;
}

.time-slot.available:hover {
    background: #52b788;
    color: white;
    transform: translateY(-2px);
}

.time-slot small {
    font-size: 10px;
    font-weight: 500;
    opacity: 0.8;
    margin-top: 2px;
}

.time-slot.booked {
    background: #ffebee;
    color: #c62828;
    border-color: #ffcdd2;
    cursor: not-allowed;
}

.time-slot.booked:hover {
    background: #ef5350;
    color: white;
    transform: translateY(-2px);
}

.time-slot.past {
    background: #f5f5f5;
    color: #9e9e9e;
    border-color: #e0e0e0;
    cursor: not-allowed;
    opacity: 0.6;
}

.time-slot.selected {
    background: #4caf50;
    color: white;
    border-color: #4caf50;
    box-shadow: 0 4px 15px rgba(76, 175, 80, 0.3);
}

.reservation-details {
    background: white;
    border-radius: 12px;
    padding: 20px;
    border: 2px solid #e8f5ea;
    margin-top: 20px;
}

.reservation-details h6 {
    color: #2d6a4f;
    margin-bottom: 15px;
}

.reservation-details-content {
    margin-bottom: 15px;
}

.reservation-detail-item {
    display: flex;
    justify-content: space-between;
    margin-bottom: 8px;
    padding: 8px 0;
    border-bottom: 1px solid #f0f0f0;
}

.reservation-detail-label {
    font-weight: 600;
    color: #6b8e23;
}

.reservation-detail-value {
    color: #2d6a4f;
}

.reservation-actions {
    display: flex;
    gap: 10px;
    justify-content: center;
}

.reserve-btn {
    background: linear-gradient(135deg, #81c784, #66bb6a);
    color: white;
    border: none;
    padding: 12px 24px;
    border-radius: 8px;
    font-size: 16px;
    font-weight: 600;
    cursor: pointer;
    transition: all 0.3s ease;
    box-shadow: 0 2px 8px rgba(129, 199, 132, 0.3);
}

.reserve-btn:hover {
    background: linear-gradient(135deg, #66bb6a, #4caf50);
    transform: translateY(-2px);
    box-shadow: 0 4px 15px rgba(129, 199, 132, 0.4);
}

.reserve-btn:disabled {
    background: #6c757d;
    cursor: not-allowed;
    transform: none;
    box-shadow: none;
}

.btn {
    display: inline-block;
    padding: 6px 12px;
    margin-bottom: 0;
    font-size: 14px;
    font-weight: 400;
    line-height: 1.42857143;
    text-align: center;
    white-space: nowrap;
    vertical-align: middle;
    cursor: pointer;
    border: 1px solid transparent;
    border-radius: 4px;
    text-decoration: none;
}

.btn-outline-primary {
    color: #007bff;
    background-color: transparent;
    border-color: #007bff;
}

.btn-outline-primary:hover {
    color: #fff;
    background-color: #007bff;
    border-color: #007bff;
}

.btn-outline-secondary {
    color: #6c757d;
    background-color: transparent;
    border-color: #6c757d;
}

.btn-outline-secondary:hover {
    color: #fff;
    background-color: #6c757d;
    border-color: #6c757d;
}

.btn-sm {
    padding: 5px 10px;
    font-size: 12px;
    border-radius: 3px;
}

@media (max-width: 768px) {
    .reservations-calendar-container {
        flex-direction: column;
        padding: 10px;
    }

    .date-time-row {
        flex-direction: column;
        gap: 15px;
    }

    .calendar-section,
    .time-slots-section {
        padding: 15px;
    }

    .time-slots-grid {
        grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
    }
}

/* Date-Time Row Layout */
.date-time-row {
    display: flex;
    gap: 20px;
    flex: 1;
}

/* Table Selection Styles */
.tables-selection-section {
    padding: 20px;
    background: #f8fff9;
    border-radius: 15px;
    margin: 20px;
    border: 2px solid #e8f5ea;
}

.tables-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(250px, 1fr));
    gap: 20px;
    margin-top: 20px;
}

.table-card {
    background: white;
    border-radius: 12px;
    padding: 16px;
    box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
    cursor: pointer;
    transition: all 0.3s ease;
    border: 2px solid #f0f0f0;
}

.table-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 8px 25px rgba(0, 0, 0, 0.15);
    border-color: #81c784;
}

.table-card img {
    width: 100%;
    height: 160px;
    object-fit: cover;
    border-radius: 8px;
    margin-bottom: 12px;
}

.table-card h6 {
    font-size: 18px;
    font-weight: 700;
    color: #2d6a4f;
    margin: 0 0 8px 0;
    text-align: center;
}

.table-info {
    font-size: 14px;
    color: #666;
    margin: 0;
    text-align: center;
    line-height: 1.4;
}

.table-info i {
    margin-right: 4px;
    color: #81c784;
}

/* Selected Table Info Styles */
.selected-table-info {
    margin-bottom: 30px;
}

.table-info-card {
    background: linear-gradient(135deg, #f8f9fa 0%, #e9ecef 100%);
    border-radius: 12px;
    padding: 20px;
    box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
    border: 2px solid #81c784;
}

.table-info-card h6 {
    color: #2d6a4f;
    font-weight: 700;
    margin-bottom: 15px;
    font-size: 18px;
}

.selected-table-details {
    display: flex;
    align-items: center;
    gap: 15px;
}

.selected-table-details .table-icon {
    font-size: 40px;
    color: #81c784;
}

.selected-table-details .table-text {
    flex: 1;
}

.selected-table-details .table-text h5 {
    margin: 0 0 5px 0;
    color: #2d6a4f;
    font-weight: 600;
}

.selected-table-details .table-text p {
    margin: 0;
    color: #666;
    font-size: 14px;
}

/* Reservation Modal Styles */
.modal-overlay {
    display: none;
    position: fixed;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    background: rgba(0, 0, 0, 0.6);
    backdrop-filter: blur(5px);
    justify-content: center;
    align-items: center;
    z-index: 10000;
    animation: fadeIn 0.3s ease-out;
}

@keyframes fadeIn {
    from { opacity: 0; }
    to { opacity: 1; }
}

.modal-content {
    background: linear-gradient(135deg, #ffffff 0%, #f8fff9 100%);
    border-radius: 20px;
    width: 800px;
    max-width: 95%;
    box-shadow: 0 20px 40px rgba(0, 0, 0, 0.2);
    animation: slideIn 0.3s ease-out;
    border: 2px solid #e8f5ea;
}

@keyframes slideIn {
    from {
        opacity: 0;
        transform: translateY(-30px) scale(0.95);
    }
    to {
        opacity: 1;
        transform: translateY(0) scale(1);
    }
}

.reservation-modal {
    padding: 0;
}

.modal-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 25px 30px 20px;
    border-bottom: 2px solid #e8f5ea;
    background: linear-gradient(135deg, #81c784 0%, #66bb6a 100%);
    border-radius: 18px 18px 0 0;
    color: white;
}

.modal-header h5 {
    margin: 0;
    font-size: 20px;
    font-weight: 700;
    display: flex;
    align-items: center;
    gap: 10px;
}

.close-btn {
    background: rgba(255, 255, 255, 0.2);
    border: none;
    border-radius: 50%;
    width: 35px;
    height: 35px;
    display: flex;
    align-items: center;
    justify-content: center;
    color: white;
    cursor: pointer;
    transition: all 0.3s ease;
    font-size: 16px;
}

.close-btn:hover {
    background: rgba(255, 255, 255, 0.3);
    transform: rotate(90deg);
}

.modal-body {
    padding: 25px;
    display: flex;
    flex-direction: column;
    gap: 20px;
}

.reservation-form-row {
    display: flex;
    gap: 20px;
    align-items: flex-start;
}

.reservation-form-group {
    flex: 1;
    margin-bottom: 0;
}

.reservation-form-label {
    display: block;
    font-weight: 600;
    color: #2d6a4f;
    margin-bottom: 8px;
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 14px;
}

.reservation-form-input,
.reservation-form-textarea {
    width: 100%;
    padding: 12px 15px;
    border: 2px solid #e8f5ea;
    border-radius: 10px;
    font-size: 14px;
    transition: all 0.3s ease;
    background: white;
    box-sizing: border-box;
}

.reservation-form-input:focus,
.reservation-form-textarea:focus {
    outline: none;
    border-color: #52b788;
    box-shadow: 0 0 0 3px rgba(82, 183, 136, 0.1);
}

.reservation-form-textarea {
    resize: vertical;
    min-height: 80px;
}

.form-text {
    font-size: 12px;
    color: #6c757d;
    margin-top: 5px;
}

.text-muted {
    color: #6c757d !important;
}

.modal-actions {
    display: flex;
    justify-content: flex-end;
    gap: 15px;
    padding-top: 15px;
    border-top: 1px solid #e8f5ea;
    grid-column: 1 / -1;
}

.notes-full-width {
    flex: none;
    width: 100%;
}

.btn {
    padding: 12px 24px;
    border: none;
    border-radius: 25px;
    font-weight: 600;
    font-size: 14px;
    cursor: pointer;
    transition: all 0.3s ease;
    display: flex;
    align-items: center;
    gap: 8px;
    min-width: 120px;
    justify-content: center;
}

.btn-success {
    background: linear-gradient(135deg, #81c784 0%, #66bb6a 100%);
    color: white;
    box-shadow: 0 4px 15px rgba(129, 199, 132, 0.3);
}

.btn-success:hover {
    background: linear-gradient(135deg, #66bb6a 0%, #4caf50 100%);
    transform: translateY(-2px);
    box-shadow: 0 6px 20px rgba(129, 199, 132, 0.4);
}

.btn-secondary {
    background: #f5f5f5;
    color: #666;
    border: 2px solid #e0e0e0;
}

.btn-secondary:hover {
    background: #e8e8e8;
    border-color: #ccc;
    transform: translateY(-1px);
}

/* Responsive design for smaller screens */
@media (max-width: 768px) {
    .modal-content {
        width: 95% !important;
        max-width: 95% !important;
    }
    
    .modal-body {
        padding: 20px;
    }
    
    .reservation-form-row {
        flex-direction: column;
        gap: 15px;
    
        gap: 15px !important;
        padding: 20px !important;
    }
    
    .modal-header h5 {
        font-size: 18px !important;
    }

}


.best-grid {
    position: relative;
    height: 350px;
    width: 1000px;
    left: 50%;
    transform: translateX(-50%);
}

.best-grid .card {
    position: absolute;
    top: 0;
    width: 350px;
    transition: all 0.5s ease;
}

.best-subtitle {
    text-align: center;
    margin-top: 20px;
    font-size: 24px;
    color: #22c55e;
    font-weight: bold;
    text-shadow: 2px 2px 4px rgba(0,0,0,0.1);
    animation: fadeInUp 1s ease-out;
    cursor: pointer;
    transition: all 0.3s ease;
}

.best-subtitle:hover {
    color: #16a34a;
    text-shadow: 2px 2px 8px rgba(34, 197, 94, 0.5);
    transform: scale(1.05);
}

@keyframes fadeInUp {
    from {
        opacity: 0;
        transform: translateY(20px);
    }
    to {
        opacity: 1;
        transform: translateY(0);
    }
}

#tapEntryScreen .faq-item {
    transition: all 0.3s ease;
}

#tapEntryScreen .faq-item:hover {
    background-color: rgba(34, 197, 94, 0.05);
    padding-left: 10px;
    border-radius: 8px;
}

#tapEntryScreen .faq-item:hover i {
    transform: rotate(90deg);
    color: #22c55e;
}

#tapEntryScreen .faq-container .card {
    animation: fadeInUp 0.8s ease-out;
    animation-delay: 0.4s;
}

#tapEntryScreen .details-container .detail-card:hover {
    transform: translateX(5px);
    box-shadow: 0 5px 15px rgba(34, 197, 94, 0.15);
}

#tapEntryScreen .details-container .card {
    animation: fadeInUp 0.8s ease-out;
    animation-delay: 0.5s;
}

#tapEntryScreen .footer-container a:hover {
    transform: scale(1.1);
    background: #16a34a;
}

#tapEntryScreen .footer-container {
    animation: fadeInUp 0.8s ease-out;
    animation-delay: 0.6s;
}

#tapEntryScreen .welcome-container #headerMenu a:hover {
    background: rgba(255,255,255,0.2);
    transform: translateX(5px);
}

/* Hamburger Menu Animation */
#tapEntryScreen .menu-toggle {
    display: none;
}

#tapEntryScreen .menu-icon-wrapper {
    width: 50px;
    height: 50px;
    background: rgba(255,255,255,0.1);
    border-radius: 50%;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: pointer;
    transition: all 0.4s cubic-bezier(0.175, 0.885, 0.32, 1.275);
    box-shadow: 0 3px 10px rgba(0, 0, 0, 0.2);
}

#tapEntryScreen .menu-icon-wrapper:hover {
    transform: scale(1.1);
    background: rgba(255,255,255,0.15);
}

#tapEntryScreen .hamburger-lines {
    width: 25px;
    height: 3px;
    background: white;
    display: block;
    position: absolute;
    transition: transform 200ms;
}

#tapEntryScreen .line-1 {
    transform: translate3d(0, -8px, 0);
}

#tapEntryScreen .line-2 {
    transform: translate3d(0, 0, 0);
}

#tapEntryScreen .line-3 {
    transform: translate3d(0, 8px, 0);
}

#tapEntryScreen .menu-toggle:checked ~ .menu-icon-wrapper {
    transform: scale(0.9);
}

#tapEntryScreen .menu-toggle:checked ~ .menu-icon-wrapper .line-1 {
    transform: translate3d(0, 0, 0) rotate(45deg);
}

#tapEntryScreen .menu-toggle:checked ~ .menu-icon-wrapper .line-2 {
    transform: translate3d(0, 0, 0) scale(0.1, 1);
}

#tapEntryScreen .menu-toggle:checked ~ .menu-icon-wrapper .line-3 {
    transform: translate3d(0, 0, 0) rotate(-45deg);
}

#tapEntryScreen .miamoreexperience-container p {
  font-size: 20px;
  color: #22c55e;
  font-weight: bold;
  text-shadow: 1px 1px 3px rgba(0, 0, 0, 0.1);
  line-height: 1.5;
  margin: 0;
  font-style: italic;
}

#tapEntryScreen .experience-btn {
  position: relative;
  transition: all 0.3s ease-in-out;
  box-shadow: 0px 10px 20px rgba(0, 0, 0, 0.2);
  padding-block: 0.5rem;
  padding-inline: 1.25rem;
  background-color: #22c55e;
  border-radius: 9999px;
  display: flex;
  align-items: center;
  justify-content: center;
  color: #fff;
  gap: 10px;
  font-weight: bold;
  border: 3px solid rgba(255, 255, 255, 0.3);
  outline: none;
  overflow: hidden;
  font-size: 15px;
  cursor: pointer;
}

#tapEntryScreen .experience-btn .icon {
  width: 24px;
  height: 24px;
  transition: all 0.3s ease-in-out;
}

#tapEntryScreen .experience-btn:hover {
  transform: scale(1.05);
  border-color: rgba(255, 255, 255, 0.6);
}

#tapEntryScreen .experience-btn:hover .icon {
  transform: translate(4px);
}

#tapEntryScreen .experience-btn:hover::before {
  animation: shine 1.5s ease-out infinite;
}

#tapEntryScreen .experience-btn::before {
  content: "";
  position: absolute;
  width: 100px;
  height: 100%;
  background-image: linear-gradient(
    120deg,
    rgba(255, 255, 255, 0) 30%,
    rgba(255, 255, 255, 0.8),
    rgba(255, 255, 255, 0) 70%
  );
  top: 0;
  left: -100px;
  opacity: 0.6;
}

@keyframes shine {
  0% {
    left: -100px;
  }

  60% {
    left: 100%;
  }

  to {
    left: 100%;
  }
}

/* Header shrink states */
#tapEntryScreen .welcome-container.header-normal {
    padding: 25px 30px;
}

#tapEntryScreen .welcome-container.header-normal #headerTitle {
    font-size: 28px;
}

#tapEntryScreen .welcome-container.header-normal #headerSubtitle {
    visibility: visible;
}

#tapEntryScreen .welcome-container.header-normal .menu-icon-wrapper {
    transform: scale(1);
}

#tapEntryScreen .welcome-container.header-shrunk {
    padding: 0 30px;
}

#tapEntryScreen .welcome-container.header-shrunk #headerTitle {
    font-size: 20px;
}

#tapEntryScreen .welcome-container.header-shrunk #headerSubtitle {
    visibility: hidden;
}

#tapEntryScreen .welcome-container.header-shrunk .menu-icon-wrapper {
    transform: scale(0.8);
}

</style>

</head>
<body>

<div id="tapEntryScreen" style="scrollbar-width: none; -ms-overflow-style: none;">
    <div class="welcome-container" id="stickyHeader" style="background: linear-gradient(135deg, #22c55e, #16a34a); margin: 0; position: sticky; top: 0; z-index: 1000; box-shadow: 0 4px 20px rgba(0, 0, 0, 0.1); transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);">
        <div style="display: flex; justify-content: space-between; align-items: center;">
            <div>
                <h3 id="headerTitle" style="font-family: 'Dancing Script', cursive; font-size: 28px; color: white; margin: 0; transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1);">Mi Amore Cafe</h3>
                <p id="headerSubtitle" style="font-style: italic; color: rgba(255,255,255,0.9); margin: 0; font-size: 14px; transition: all 0.4s cubic-bezier(0.4, 0, 0.2, 1); overflow: hidden;">Welcome to Mi Amore Cafe!</p>
            </div>
            <div style="position: relative;">
                <input type="checkbox" id="menuToggle" class="menu-toggle" onchange="toggleHeaderMenuWithAnimation()">
                <label for="menuToggle" class="menu-icon-wrapper">
                    <span class="hamburger-lines line-1"></span>
                    <span class="hamburger-lines line-2"></span>
                    <span class="hamburger-lines line-3"></span>
                </label>
            </div>
        </div>
        <div id="headerMenu" style="display: none; margin-top: 20px; padding-top: 20px; border-top: 1px solid rgba(255,255,255,0.2);">
            <a href="#featured-section" onclick="scrollToSection('featured-section')" style="display: block; color: white; text-decoration: none; padding: 10px 15px; border-radius: 8px; margin-bottom: 8px; transition: all 0.3s ease; background: rgba(255,255,255,0.1);">
                <i class="fas fa-images" style="margin-right: 10px;"></i>Featured
            </a>
            <a href="#bestseller-section" onclick="scrollToSection('bestseller-section')" style="display: block; color: white; text-decoration: none; padding: 10px 15px; border-radius: 8px; margin-bottom: 8px; transition: all 0.3s ease; background: rgba(255,255,255,0.1);">
                <i class="fas fa-star" style="margin-right: 10px;"></i>Best Seller
            </a>
            <a href="#ordering-section" onclick="scrollToSection('ordering-section')" style="display: block; color: white; text-decoration: none; padding: 10px 15px; border-radius: 8px; margin-bottom: 8px; transition: all 0.3s ease; background: rgba(255,255,255,0.1);">
                <i class="fas fa-info-circle" style="margin-right: 10px;"></i>Ordering Guide
            </a>
            <a href="#about-section" onclick="scrollToSection('about-section')" style="display: block; color: white; text-decoration: none; padding: 10px 15px; border-radius: 8px; margin-bottom: 8px; transition: all 0.3s ease; background: rgba(255,255,255,0.1);">
                <i class="fas fa-heart" style="margin-right: 10px;"></i>Mi Amore & Purpose
            </a>
            <a href="#faq-section" onclick="scrollToSection('faq-section')" style="display: block; color: white; text-decoration: none; padding: 10px 15px; border-radius: 8px; margin-bottom: 8px; transition: all 0.3s ease; background: rgba(255,255,255,0.1);">
                <i class="fas fa-question-circle" style="margin-right: 10px;"></i>FAQ
            </a>
            <a href="#details-section" onclick="scrollToSection('details-section')" style="display: block; color: white; text-decoration: none; padding: 10px 15px; border-radius: 8px; margin-bottom: 8px; transition: all 0.3s ease; background: rgba(255,255,255,0.1);">
                <i class="fas fa-map-marker-alt" style="margin-right: 10px;"></i>Location & Details
            </a>
            <a href="../logout.php" onclick="document.getElementById('headerMenu').style.display = 'none'; document.getElementById('menuToggle').checked = false;" style="display: block; color: white; text-decoration: none; padding: 10px 15px; border-radius: 8px; margin-bottom: 8px; transition: all 0.3s ease; background: rgba(255,255,255,0.1);">
                <i class="fas fa-user" style="margin-right: 10px;"></i>Owner & Staff
            </a>
        </div>
    </div>
    <div id="featured-section" class="image-container" style="margin: 0; text-align: center;">
        <div class="image-carousel">
            <button class="arrow left-arrow" onclick="changeImage(-1); event.stopPropagation();">&#10094;</button>
            <img id="cafeImage" src="" alt="Cafe Image" style="width: 1353px; height: 519px; object-fit: cover; cursor: pointer; transition: opacity 0.5s ease;" onclick="showEntryScreen()">
            <button class="arrow right-arrow" onclick="changeImage(1); event.stopPropagation();">&#10095;</button>
        </div>
    </div>
    <div id="experience-section" class="miamoreexperience-container" style="text-align: center; margin: 20px auto; width: 90%; padding: 20px; border-radius: 20px; background: rgba(255, 255, 255, 0.95); box-shadow: 0 10px 30px rgba(0, 0, 0, 0.08);">
        <div class="row">
            <div class="col-md-8" style="padding: 20px; text-align: center;">
                <p style="font-size: 20px; font-weight: 500; color: #16a34a; font-style: italic; margin: 0;">
                    <i class="fas fa-quote-left" style="color: #22c55e; font-size: 24px; margin-right: 10px;"></i>
                    Your trust inspires us to keep serving food and beverages made with care, passion, and only the best ingredients.
                    <i class="fas fa-quote-right" style="color: #22c55e; font-size: 24px; margin-left: 10px;"></i>
                </p>
            </div>
            <div class="col-md-4 text-center" style="padding: 20px; display: flex; align-items: center; justify-content: center;">
                <button class="btn btn-success btn-lg experience-btn">Experience Mi Amore <i class="fas fa-arrow-right icon"></i></button>
            </div>
        </div>
    </div>
    <div id="bestseller-section" class="features-container" style="padding: 40px 30px; margin: 0 auto 1cm auto; width: 90%; border-radius: 20px;">



        <div class="best-carousel">
            <div class="best-inner" style="overflow: hidden; position: relative;">
                <div class="best-slides" style="display: flex; transition: transform 0.5s ease;">
                    <div class="best-slide desktop-slide" style="min-width: 100%;">
                        <div class="best-grid" style="position: relative; height: 350px; width: 1000px; left: 50%; transform: translateX(-50%);">
                            <div class="card" style="position: absolute; left: 325px; top: 0; width: 350px; transform: scale(1) rotateY(0deg) translateZ(80px); filter: blur(0px); opacity: 1; z-index: 3; transition: all 0.5s ease; height: 350px; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.1);">
                                <img src="<?php echo $uploadsWeb; ?>wcm.png" class="card-img-top" style="width: 100%; height: 100%; object-fit: cover; border-radius: 10px 10px 0 0;">
                            </div>
                            <div class="card" style="position: absolute; left: 585px; top: 0; width: 350px; transform: scale(0.7) rotateY(15deg); filter: blur(4px); opacity: 0.4; z-index: 1; transition: all 0.5s ease; height: 350px; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.1);">
                                <img src="<?php echo $uploadsWeb; ?>11.png" class="card-img-top" style="width: 100%; height: 100%; object-fit: cover; border-radius: 10px 10px 0 0;">
                            </div>
                            <div class="card" style="position: absolute; left: 665px; top: 0; width: 350px; opacity: 0; z-index: 0; transition: all 0.5s ease; height: 350px; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.1);">
                                <img src="<?php echo $uploadsWeb; ?>16.png" class="card-img-top" style="width: 100%; height: 100%; object-fit: cover; border-radius: 10px 10px 0 0;">
                            </div>
                            <div class="card" style="position: absolute; left: 65px; top: 0; width: 350px; transform: scale(0.7) rotateY(-15deg); filter: blur(4px); opacity: 0.4; z-index: 1; transition: all 0.5s ease; height: 350px; border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.1);">
                                <img src="<?php echo $uploadsWeb; ?>41.png" class="card-img-top" style="width: 100%; height: 100%; object-fit: cover; border-radius: 10px 10px 0 0;">
                            </div>
                        </div>
                        <p class="best-subtitle">Drinks & Snacks You Can’t Resist</p>
                    </div>
                    <div class="best-slide mobile-slide" style="min-width: 33.33%; display: flex; justify-content: center;">
                        <div class="card" style="border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.1); transition: transform 0.3s ease; height: 100px; width: 100%; max-width: 200px;">
                            <img src="<?php echo $uploadsWeb; ?>wcm.png" class="card-img-top" style="width: 100%; height: 100%; object-fit: cover; border-radius: 10px 10px 0 0;">
                        </div>
                    </div>
                    <div class="best-slide mobile-slide" style="min-width: 33.33%; display: flex; justify-content: center;">
                        <div class="card" style="border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.1); transition: transform 0.3s ease; height: 100px; width: 100%; max-width: 200px;">
                            <img src="<?php echo $uploadsWeb; ?>11.png" class="card-img-top" style="width: 100%; height: 100%; object-fit: cover; border-radius: 10px 10px 0 0;">
                        </div>
                    </div>
                    <div class="best-slide mobile-slide" style="min-width: 33.33%; display: flex; justify-content: center;">
                        <div class="card" style="border-radius: 10px; box-shadow: 0 4px 12px rgba(0,0,0,0.1); transition: transform 0.3s ease; height: 100px; width: 100%; max-width: 200px;">
                            <img src="<?php echo $uploadsWeb; ?>16.png" class="card-img-top" style="width: 100%; height: 100%; object-fit: cover; border-radius: 10px 10px 0 0;">
                        </div>
                    </div>
                </div>
                <button class="arrow left-arrow best-arrow" onclick="changeBestSlide(-1)" style="position: absolute; top: 50%; left: 10px; transform: translateY(-50%); background: transparent; color: #22c55e; border: none; padding: 10px; cursor: pointer; font-size: 24px; transition: all 0.3s ease; z-index: 10;"><i class="fas fa-chevron-left"></i></button>
                <button class="arrow right-arrow best-arrow" onclick="changeBestSlide(1)" style="position: absolute; top: 50%; right: 10px; transform: translateY(-50%); background: transparent; color: #22c55e; border: none; padding: 10px; cursor: pointer; font-size: 24px; transition: all 0.3s ease; z-index: 10;"><i class="fas fa-chevron-right"></i></button>
            </div>
        </div>
    </div>
    <div id="ordering-section" class="how-section" style="margin-top: 0; text-align: center; padding: 20px;">
        <h4 style="font-size: 28px; font-weight: bold; color: #22c55e; margin-bottom: 10px;"><i class="fas fa-info-circle" style="color: #22c55e;"></i> How miamorecafe.shop Works</h4>
        <p style="font-size: 18px; color: #16a34a; font-weight: 500; margin-bottom: 30px; font-style: normal;">Here's a quick overview of our ordering options:</p>
        <div class="systems-grid">
            <div class="system-card">
                <i class="fas fa-store"></i>
                <h4>Walk-in</h4>
                <p>Enjoy your meal right here at the cafe – quick and convenient!</p>
                <div class="process">
                    <ul>
                        <li><span>1</span> Choose dine-in or take-out.</li>
                        <li><span>2</span> Browse the menu.</li>
                        <li><span>3</span> Place your order.</li>
                        <li><span>4</span> Pay at the counter.</li>
                    </ul>
                </div>
            </div>
            <div class="system-card">
                <i class="fas fa-truck"></i>
                <h4>Delivery</h4>
                <p>Get your favorite dishes delivered straight to your door!</p>
                <div class="process">
                    <ul>
                        <li><span>1</span> Login or create account.</li>
                        <li><span>2</span> Select delivery address.</li>
                        <li><span>3</span> Browse and order items.</li>
                        <li><span>4</span> Confirm and pay online.</li>
                    </ul>
                </div>
            </div>
            <div class="system-card">
                <i class="fas fa-calendar-check"></i>
                <h4>Reservations</h4>
                <p>Secure your spot and enjoy a hassle-free dining experience!</p>
                <div class="process">
                    <ul>
                        <li><span>1</span> Click "Make a table reservation".</li>
                        <li><span>2</span> Select date and time.</li>
                        <li><span>3</span> Choose table and details.</li>
                        <li><span>4</span> Confirm reservation.</li>
                    </ul>
                </div>
            </div>
        </div>
        
    </div>
    
    <!-- About Container -->
    <div id="about-section" class="about-container" style="margin-top: 1cm; margin-bottom: 1cm; width: 90%; margin-left: auto; margin-right: auto;">
        <!-- Main About Card -->
        <div class="card about-main-card" style="margin-bottom: 20px; border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border: none;">
            <div class="card-header" style="background: linear-gradient(135deg, #22c55e, #16a34a); color: white; text-align: center; padding: 20px; border-radius: 15px 15px 0 0;">
                <h3 style="margin: 0; font-weight: 700;"><i class="fas fa-heart"></i> About Mi Amore</h3>
            </div>
            <div class="card-body" style="padding: 30px;">
                <p style="text-align: justify; line-height: 1.6; color: #555;">
                    Mi Amore Cafe was founded in 2020 with a passion for bringing authentic Italian-inspired cuisine to our community. Our story began with a simple dream: to create a warm, welcoming space where families and friends can gather over delicious food and beverages. What makes us unique is our commitment to sustainability, local sourcing, and our signature espresso blends that transport you straight to Italy. We believe in fostering connections through food, and every cup of coffee and plate we serve is crafted with this philosophy in mind.
                </p>
            </div>
        </div>
        
        <!-- Mission and Vision Cards -->
        <div class="row">
            <div class="col-md-6">
                <div class="card mission-card" style="border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border: none; margin-bottom: 20px;">
                    <div class="card-header" style="background: linear-gradient(135deg, #16a34a, #15803d); color: white; text-align: center; padding: 20px; border-radius: 15px 15px 0 0;">
                        <h4 style="margin: 0; font-weight: 700;"><i class="fas fa-bullseye"></i> Our Mission</h4>
                    </div>
                    <div class="card-body" style="padding: 25px;">
                        <p style="text-align: justify; line-height: 1.6; color: #555;">
                            Our mission is to provide exceptional dining experiences by using only the freshest ingredients, prepared with love and care. We strive to create memorable moments for our customers through authentic Italian cuisine, friendly service, and a commitment to quality in every aspect of our operations.
                        </p>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card vision-card" style="border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border: none; margin-bottom: 20px;">
                    <div class="card-header" style="background: linear-gradient(135deg, #16a34a, #15803d); color: white; text-align: center; padding: 20px; border-radius: 15px 15px 0 0;">
                        <h4 style="margin: 0; font-weight: 700;"><i class="fas fa-eye"></i> Our Vision</h4>
                    </div>
                    <div class="card-body" style="padding: 25px;">
                        <p style="text-align: justify; line-height: 1.6; color: #555;">
                            To be the premier destination for Italian-inspired cuisine in our community, recognized for our commitment to excellence, sustainability, and creating lasting connections through food. We envision a future where Mi Amore Cafe is synonymous with quality, warmth, and authentic culinary experiences.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- FAQ Container -->
    <div id="faq-section" class="faq-container" style="margin-top: 1cm; margin-bottom: 1cm; width: 90%; margin-left: auto; margin-right: auto;">
        <div class="card" style="border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border: none;">
            <div class="card-header" style="background: linear-gradient(135deg, #22c55e, #16a34a); color: white; text-align: center; padding: 20px; border-radius: 15px 15px 0 0;">
                <h3 style="margin: 0; font-weight: 700;"><i class="fas fa-question-circle"></i> Frequently Asked Questions</h3>
            </div>
            <div class="card-body" style="padding: 30px;">
                <div class="faq-item" style="margin-bottom: 15px; border-bottom: 1px solid #e5e7eb; padding-bottom: 15px;">
                    <h5 style="color: #16a34a; font-weight: 600; margin-bottom: 8px; cursor: pointer;">
                        <i class="fas fa-chevron-right" style="margin-right: 8px; transition: transform 0.3s;"></i>
                        How do I place an order?
                    </h5>
                    <p style="color: #6b7280; line-height: 1.6; margin: 0;">
                        You can order via walk-in at our café, through our delivery service by logging in, or by making a reservation for dine-in. Simply choose your preferred method from our main menu.
                    </p>
                </div>
                <div class="faq-item" style="margin-bottom: 15px; border-bottom: 1px solid #e5e7eb; padding-bottom: 15px;">
                    <h5 style="color: #16a34a; font-weight: 600; margin-bottom: 8px; cursor: pointer;">
                        <i class="fas fa-chevron-right" style="margin-right: 8px; transition: transform 0.3s;"></i>
                        Do you offer vegetarian or vegan options?
                    </h5>
                    <p style="color: #6b7280; line-height: 1.6; margin: 0;">
                        Yes! We have a wide variety of vegetarian and vegan dishes, including our famous pasta primavera, fresh garden salads, and plant-based beverages.
                    </p>
                </div>
                <div class="faq-item" style="margin-bottom: 15px; border-bottom: 1px solid #e5e7eb; padding-bottom: 15px;">
                    <h5 style="color: #16a34a; font-weight: 600; margin-bottom: 8px; cursor: pointer;">
                        <i class="fas fa-chevron-right" style="margin-right: 8px; transition: transform 0.3s;"></i>
                        What are your delivery hours?
                    </h5>
                    <p style="color: #6b7280; line-height: 1.6; margin: 0;">
                        Delivery is available from 11:00 AM to 9:00 PM daily. Please note that delivery times may vary during peak hours and special holidays.
                    </p>
                </div>
                <div class="faq-item" style="margin-bottom: 15px; border-bottom: 1px solid #e5e7eb; padding-bottom: 15px;">
                    <h5 style="color: #16a34a; font-weight: 600; margin-bottom: 8px; cursor: pointer;">
                        <i class="fas fa-chevron-right" style="margin-right: 8px; transition: transform 0.3s;"></i>
                        Can I make reservations for large groups?
                    </h5>
                    <p style="color: #6b7280; line-height: 1.6; margin: 0;">
                        Absolutely! Click on "Make a table reservation" to book your spot. We recommend reserving for parties of 4 or more to ensure the best experience.
                    </p>
                </div>
                <div class="faq-item" style="margin-bottom: 0;">
                    <h5 style="color: #16a34a; font-weight: 600; margin-bottom: 8px; cursor: pointer;">
                        <i class="fas fa-chevron-right" style="margin-right: 8px; transition: transform 0.3s;"></i>
                        Do you have Wi-Fi available?
                    </h5>
                    <p style="color: #6b7280; line-height: 1.6; margin: 0;">
                        Yes! Free high-speed Wi-Fi is available throughout the cafe. We also have charging stations at select tables, perfect for remote work or casual browsing.
                    </p>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Details Container -->
    <div id="details-section" class="details-container" style="margin-top: 1cm; margin-bottom: 1cm; width: 90%; margin-left: auto; margin-right: auto;">
        <div class="card" style="border-radius: 15px; box-shadow: 0 10px 30px rgba(0,0,0,0.1); border: none; margin-bottom: 20px;">
            <div class="card-header" style="background: linear-gradient(135deg, #22c55e, #16a34a); color: white; text-align: center; padding: 20px; border-radius: 15px 15px 0 0;">
                <h3 style="margin: 0; font-weight: 700;"><i class="fas fa-map-marker-alt"></i> Address & Café Details</h3>
            </div>
            <div class="card-body" style="padding: 30px;">
                <div class="row">
                    <div class="col-md-6" style="margin-bottom: 20px;">
                        <div class="detail-card" style="background: #f9fafb; padding: 20px; border-radius: 12px; border-left: 4px solid #22c55e; transition: all 0.3s ease;">
                            <h5 style="color: #16a34a; font-weight: 600; margin-bottom: 12px;">
                                <i class="fas fa-location-arrow" style="margin-right: 10px;"></i>Physical Location
                            </h5>
                            <p style="color: #4b5563; line-height: 1.6; margin: 0;">
                                123 Main Street, Downtown City, State 12345<br>
                                Corner of Main St. and Elm Avenue<br>
                                Near Central Park and City Library
                            </p>
                        </div>
                    </div>
                    <div class="col-md-6" style="margin-bottom: 20px;">
                        <div class="detail-card" style="background: #f9fafb; padding: 20px; border-radius: 12px; border-left: 4px solid #22c55e; transition: all 0.3s ease;">
                            <h5 style="color: #16a34a; font-weight: 600; margin-bottom: 12px;">
                                <i class="fas fa-clock" style="margin-right: 10px;"></i>Store Hours
                            </h5>
                            <p style="color: #4b5563; line-height: 1.6; margin: 0;">
                                Monday - Friday: 7:00 AM - 9:00 PM<br>
                                Saturday - Sunday: 8:00 AM - 10:00 PM<br>
                                Happy Hour: 3:00 PM - 6:00 PM daily
                            </p>
                        </div>
                    </div>
                    <div class="col-md-6" style="margin-bottom: 20px;">
                        <div class="detail-card" style="background: #f9fafb; padding: 20px; border-radius: 12px; border-left: 4px solid #22c55e; transition: all 0.3s ease;">
                            <h5 style="color: #16a34a; font-weight: 600; margin-bottom: 12px;">
                                <i class="fas fa-landmark" style="margin-right: 10px;"></i>Nearby Landmarks
                            </h5>
                            <p style="color: #4b5563; line-height: 1.6; margin: 0;">
                                Central Park (5 min walk)<br>
                                City Library (3 min walk)<br>
                                Downtown Shopping District (10 min walk)<br>
                                Bus stops: Route 12, 45 nearby
                            </p>
                        </div>
                    </div>
                    <div class="col-md-6" style="margin-bottom: 20px;">
                        <div class="detail-card" style="background: #f9fafb; padding: 20px; border-radius: 12px; border-left: 4px solid #22c55e; transition: all 0.3s ease;">
                            <h5 style="color: #16a34a; font-weight: 600; margin-bottom: 12px;">
                                <i class="fas fa-utensils" style="margin-right: 10px;"></i>Dine-in & Takeaway
                            </h5>
                            <p style="color: #4b5563; line-height: 1.6; margin: 0;">
                                Both options available!<br>
                                Cozy indoor seating with scenic views<br>
                                Outdoor patio seating (weather permitting)<br>
                                Quick takeaway service available
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
    
    <!-- Footer -->
    <div class="footer-container" style="margin-top: 1cm; width: 100%; background: linear-gradient(135deg, #1f2937 0%, #111827 100%); padding: 40px 0; border-top: 4px solid #22c55e;">
        <div style="width: 90%; max-width: 1200px; margin: 0 auto;">
            <div class="row">
                <div class="col-md-4" style="margin-bottom: 20px; text-align: center;">
                    <h4 style="color: #22c55e; font-weight: 700; margin-bottom: 15px;">
                        <i class="fas fa-heart"></i> Mi Amore Cafe
                    </h4>
                    <p style="color: #d1d5db; line-height: 1.6; font-size: 14px;">
                        Serving authentic Italian-inspired cuisine with passion and quality since 2020.
                    </p>
                </div>
                <div class="col-md-4" style="margin-bottom: 20px; text-align: center;">
                    <h5 style="color: #22c55e; font-weight: 700; margin-bottom: 15px;">
                        <i class="fas fa-phone"></i> Contact Us
                    </h5>
                    <p style="color: #d1d5db; margin-bottom: 8px; font-size: 14px;">
                        <i class="fas fa-phone-alt" style="margin-right: 8px; color: #22c55e;"></i>+1 (234) 567-8900
                    </p>
                    <p style="color: #d1d5db; margin-bottom: 8px; font-size: 14px;">
                        <i class="fas fa-envelope" style="margin-right: 8px; color: #22c55e;"></i>info@miamorecafe.com
                    </p>
                    <p style="color: #d1d5db; margin: 0; font-size: 14px;">
                        <i class="fas fa-map-marker-alt" style="margin-right: 8px; color: #22c55e;"></i>123 Main Street, Downtown City
                    </p>
                </div>
                <div class="col-md-4" style="margin-bottom: 20px; text-align: center;">
                    <h5 style="color: #22c55e; font-weight: 700; margin-bottom: 15px;">
                        <i class="fas fa-share-alt"></i> Follow Us
                    </h5>
                    <div style="display: flex; justify-content: center; gap: 15px; flex-wrap: wrap;">
                        <a href="https://facebook.com/miamorecafe" target="_blank" style="background: #22c55e; color: white; width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.3s ease; font-size: 18px;">
                            <i class="fab fa-facebook-f"></i>
                        </a>
                        <a href="https://instagram.com/miamorecafe" target="_blank" style="background: #22c55e; color: white; width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.3s ease; font-size: 18px;">
                            <i class="fab fa-instagram"></i>
                        </a>
                        <a href="https://twitter.com/miamorecafe" target="_blank" style="background: #22c55e; color: white; width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.3s ease; font-size: 18px;">
                            <i class="fab fa-twitter"></i>
                        </a>
                        <a href="mailto:info@miamorecafe.com" style="background: #22c55e; color: white; width: 40px; height: 40px; border-radius: 50%; display: flex; align-items: center; justify-content: center; text-decoration: none; transition: all 0.3s ease; font-size: 18px;">
                            <i class="fas fa-envelope"></i>
                        </a>
                    </div>
                </div>
            </div>
            <div style="border-top: 1px solid #374151; margin-top: 30px; padding-top: 20px; text-align: center;">
                <p style="color: #9ca3af; font-size: 13px; margin: 0;">
                    &copy; 2025 Mi Amore Cafe. All rights reserved. | Crafted with <i class="fas fa-heart" style="color: #22c55e;"></i> for coffee and food lovers.
                </p>
            </div>
        </div>
    </div>
</div>

<div id="entryScreen" style="display:none;">
    <div class="entry-box">
        <!-- Initial Choices Section -->
        <div id="initialChoices" style="text-align:center;">
            <h2 class="entry-title">How will you order?</h2>
            <div class="entry-desc">Choose your ordering method: walk-in or delivery.</div>

            <div class="entry-actions" id="entryPrimary" style="display:flex; justify-content:center; gap:10px; flex-wrap:wrap;">
                <button class="entry-btn kiosk" onclick="startMode('walkin')">WALK-IN</button>
                <button class="entry-btn delivery" onclick="openAuth('delivery')">DELIVERY</button>
            </div>

            <div class="entry-sub" onclick="openAuth('reservation')" style="cursor:pointer;">Make a table reservation. Click here</div>

            <div class="entry-actions" id="walkinOptions" style="display:none;margin-top:12px;">
                <button class="entry-btn kiosk" onclick="startWalkinSubmode('dinein')">DINE-IN</button>
                <button class="entry-btn delivery" onclick="startWalkinSubmode('takeout')">TAKE-OUT</button>
            </div>


        </div>

        <!-- Delivery Login Section (hidden initially) -->
        <div id="deliveryAuth" style="display:none; position:relative;">
            <!-- close button -->
            <button type="button" onclick="backToInitialChoices()" aria-label="Close" style="position:absolute;right:10px;top:8px;background:transparent;border:none;font-size:22px;cursor:pointer;color:#6b8f80;">×</button>
            <h2 id="authTitle" style="text-align:center;color:#2d6a4f;margin-bottom:16px;">Delivery Login</h2>
            <form id="deliveryLoginForm" onsubmit="handleDeliveryLogin(event)">
                <div style="margin-bottom:12px;">
                    <label style="display:block;font-weight:600;color:#1b4332;">Email</label>
                    <input type="email" name="email" required style="width:100%;padding:10px;border:1px solid #b7e4c7;border-radius:8px;">
                </div>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-weight:600;color:#1b4332;">Password</label>
                    <input type="password" name="password" required style="width:100%;padding:10px;border:1px solid #b7e4c7;border-radius:8px;">
                </div>
                <div style="display:flex;gap:8px;">
                    <button type="submit" style="flex:1;padding:10px;background:#2d6a4f;color:#fff;border:none;border-radius:8px;font-weight:700;">Login</button>
                    <button type="button" id="registerBtn" onclick="showRegisterForm()" style="flex:1;padding:10px;background:#40916c;color:#fff;border:none;border-radius:8px;font-weight:700;">Register</button>
                </div>
            </form>
            <p id="deliveryError" style="color:#d9534f;text-align:center;margin-top:12px;display:none;"></p>
            <p id="authNote" style="font-size:12px; color:#666; text-align:center; margin-top:10px;">Note: If you have a delivery account, you can use it to login for reservations.</p>
        </div>

        <!-- Delivery Register Section (hidden initially) -->
        <div id="deliveryRegister" style="display:none;">
            <h2 id="registerTitle" style="text-align:center;color:#2d6a4f;margin-bottom:16px;">Create Delivery Account</h2>
            <form id="deliveryRegisterForm" onsubmit="handleDeliveryRegister(event)">
                <div style="margin-bottom:12px;">
                    <label style="display:block;font-weight:600;color:#1b4332;">Full Name</label>
                    <input type="text" name="fullname" required style="width:100%;padding:10px;border:1px solid #b7e4c7;border-radius:8px;">
                </div>
                <div style="margin-bottom:12px;">
                    <label style="display:block;font-weight:600;color:#1b4332;">Email</label>
                    <input type="email" name="email" required style="width:100%;padding:10px;border:1px solid #b7e4c7;border-radius:8px;">
                </div>
                <div style="margin-bottom:12px;">
                    <label style="display:block;font-weight:600;color:#1b4332;">Password</label>
                    <input type="password" name="password" required minlength="6" style="width:100%;padding:10px;border:1px solid #b7e4c7;border-radius:8px;">
                </div>
                <div style="margin-bottom:12px;">
                    <label style="display:block;font-weight:600;color:#1b4332;">Address</label>
                    <input type="text" name="address" list="addresses" required style="width:100%;padding:10px;border:1px solid #b7e4c7;border-radius:8px;">
                    <datalist id="addresses">
                        <option value="Acle, Tuy, Batangas">
                        <option value="Bayudbud, Tuy, Batangas">
                        <option value="Bolboc, Tuy, Batangas">
                        <option value="Dalima, Tuy, Batangas">
                        <option value="Dao, Tuy, Batangas">
                        <option value="Guinhawa, Tuy, Batangas">
                        <option value="Lumbangan, Tuy, Batangas">
                        <option value="Luntal, Tuy, Batangas">
                        <option value="Magahis, Tuy, Batangas">
                        <option value="Malibu, Tuy, Batangas">
                        <option value="Mataywanac, Tuy, Batangas">
                        <option value="Palincaro, Tuy, Batangas">
                        <option value="Sitio Luna, Poblacion, Tuy, Batangas">
                        <option value="Sitio Burgos, Poblacion, Tuy, Batangas">
                        <option value="Sitio Rizal, Poblacion, Tuy, Batangas">
                        <option value="Sitio Rillo, Poblacion, Tuy, Batangas">
                        <option value="Putol, Tuy, Batangas">
                        <option value="Sabang, Tuy, Batangas">
                        <option value="San Jose, Tuy, Batangas">
                        <option value="Sitio Putic, San Jose, Tuy, Batangas">
                        <option value="Talon, Tuy, Batangas">
                        <option value="Toong, Tuy, Batangas">
                        <option value="Tuyon-tuyon, Tuy, Batangas">
                    </datalist>
                </div>
                <div style="margin-bottom:16px;">
                    <label style="display:block;font-weight:600;color:#1b4332;">Contact Number</label>
                    <input type="text" name="contact" required style="width:100%;padding:10px;border:1px solid #b7e4c7;border-radius:8px;">
                </div>
                <div style="display:flex;gap:8px;">
                    <button type="submit" style="flex:1;padding:10px;background:#2d6a4f;color:#fff;border:none;border-radius:8px;font-weight:700;">Create Account</button>
                    <button type="button" onclick="showLoginForm()" style="flex:1;padding:10px;background:#ccc;color:#000;border:none;border-radius:8px;">Back to Login</button>
                </div>
            </form>
            <p id="registerError" style="color:#d9534f;text-align:center;margin-top:12px;display:none;"></p>
        </div>

        <!-- Register Success Section (hidden initially) -->
        <div id="registerSuccess" style="display:none; text-align:center;">
            <h2 style="color:#2d6a4f;">Success!</h2>
            <p style="color:#557a66;margin:16px 0;">Your account has been created successfully!</p>
            <button onclick="showLoginForm()" 
            style="padding:10px 20px;background:#2d6a4f;color:#fff;border:none;border-radius:8px;font-weight:700;">
        OK – Log in now
</button>
        </div>
    </div>
</div>

<!-- Reservation Calendar Section (hidden initially) -->
<div id="reservationCalendar">
    <!-- Tables Selection Section -->
    <div id="tableSelection" class="tables-selection-section">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h6 class="mb-0">Select a Table: <span class="badge bg-primary" id="tableCount">0 available</span></h6>
            <small class="text-muted">Click on any table to make a reservation</small>
        </div>
        <div class="tables-grid" id="reservationTablesGrid">
            <!-- Tables will be loaded here -->
        </div>
    </div>

    <!-- Calendar Section (hidden initially) -->
    <div class="reservations-calendar-container" id="calendarSection" style="display: none;">
        <!-- Selected Table Info -->
        <div class="selected-table-info">
            <div class="table-info-card">
                <h6><i class="fas fa-utensils"></i> Selected Table</h6>
                <div id="selectedTableDetails" class="selected-table-details">
                    <!-- Table details will be populated by JavaScript -->
                </div>
            </div>
        </div>

        <!-- Date and Time Selection Row -->
        <div class="date-time-row">
            <!-- Calendar Section -->
            <div class="calendar-section">
                <h6 style="color: #2d6a4f; font-weight: 700; margin-bottom: 15px; text-align: center;"><i class="fas fa-calendar-alt"></i> Select Date</h6>
                <div class="calendar-header">
                    <div style="display: flex; align-items: center; gap: 10px;">
                        <button class="btn btn-outline-primary btn-sm" onclick="backToTableSelection()" title="Back to Tables">
                            <i class="fas fa-arrow-left"></i> Back
                        </button>
                        <button class="btn btn-outline-secondary btn-sm" onclick="previousMonth()">
                            <i class="fas fa-chevron-left"></i>
                        </button>
                    </div>
                    <h6 id="calendarMonthYear" class="mb-0">November 2025</h6>
                    <button class="btn btn-outline-secondary btn-sm" onclick="nextMonth()">
                        <i class="fas fa-chevron-right"></i>
                    </button>
                </div>
                <div class="calendar-grid">
                    <div class="calendar-day-header">Sun</div>
                    <div class="calendar-day-header">Mon</div>
                    <div class="calendar-day-header">Tue</div>
                    <div class="calendar-day-header">Wed</div>
                    <div class="calendar-day-header">Thu</div>
                    <div class="calendar-day-header">Fri</div>
                    <div class="calendar-day-header">Sat</div>
                    <div id="calendarDays" class="calendar-days">
                        <!-- Calendar days will be populated by JavaScript -->
                    </div>
                </div>
            </div>

            <!-- Time Slots & Details Section -->
            <div class="time-slots-section">
                <h6 style="color: #2d6a4f; font-weight: 700; margin-bottom: 15px; text-align: center;"><i class="fas fa-clock"></i> Select Time</h6>
                <div id="selectedDateInfo" class="selected-date-info">
                    <h6><i class="fas fa-calendar-day"></i> Select a date to view available times</h6>
                </div>
                <div id="timeSlotsContainer" class="time-slots-container" style="display: none;">
                    <h6 id="timeSlotsDate" class="time-slots-date"></h6>
                    <div id="timeSlotsGrid" class="time-slots-grid">
                        <!-- Time slots will be populated by JavaScript -->
                    </div>
                </div>
            </div>1
        </div>
    </div>
</div>

<div class="sidebar">
    <h2>Menu Categories</h2>

    <!-- Category Filter Dropdown -->
    <form method="GET" id="categoryFilterForm" style="margin-bottom:12px;">
        <select name="category_type" onchange="this.form.submit()" class="form-select">
            <option value="">All</option>
            <option value="Drinks" <?php if(isset($_GET['category_type']) && $_GET['category_type']=='Drinks') echo 'selected'; ?>>Drinks</option>
            <option value="Food" <?php if(isset($_GET['category_type']) && $_GET['category_type']=='Food') echo 'selected'; ?>>Food</option>
        </select>
    </form>
    <script>
document.getElementById('categoryFilter').addEventListener('change', function(){
    const type = this.value;
    const params = new URLSearchParams(window.location.search);
    
    if(type) params.set('type', type);
    else params.delete('type');
    
    // Keep selected category if exists
    <?php if(isset($selected_category) && $selected_category): ?>
    params.set('category_id', '<?php echo $selected_category; ?>');
    <?php endif; ?>
    
    window.location.search = params.toString();
});
</script>

    <?php
    // Re-fetch categories based on filter
    $filterType = isset($_GET['category_type']) ? $_GET['category_type'] : '';
    if($filterType){
        $stmtCat = $conn->prepare("SELECT * FROM category WHERE Type=? ORDER BY Name ASC");
        $stmtCat->bind_param("s", $filterType);
        $stmtCat->execute();
        $categories = $stmtCat->get_result();
    } else {
        $typeFilter = isset($_GET['type']) ? $_GET['type'] : '';
    if ($typeFilter) {
        $stmt = $conn->prepare("SELECT * FROM category WHERE Type = ? ORDER BY Name ASC");
        $stmt->bind_param("s", $typeFilter);
        $stmt->execute();
        $categories = $stmt->get_result();
    } else {
        $categories = $conn->query("SELECT * FROM category ORDER BY Name ASC");
    }

    }
    ?>

    <?php while ($c = $categories->fetch_assoc()):
        $imgFile = !empty($c['Image']) ? $c['Image'] : '';
        $imgPath = ($imgFile && file_exists($uploadsDir . $imgFile)) ? $uploadsWeb . $imgFile : null;
    ?>
        <?php
            $isSelected = ($selected_category && $selected_category == $c['CategoryID']);
            $catStyle = $isSelected ? 'background:#66bb6a; color:#fff; border-color:#66bb6a;' : '';
            ?>
            <div class="cat" style="<?php echo $catStyle; ?>" onclick="location.href='?category_id=<?php echo intval($c['CategoryID']); ?><?php echo $filterType ? '&category_type=' . urlencode($filterType) : ''; ?>'">

            <?php if ($imgPath): ?>
                <img src="<?php echo htmlspecialchars($imgPath); ?>" alt="">
            <?php else: ?>
                <div style="width:72px;height:56px;border-radius:8px;background:#f0f7f2;display:flex;align-items:center;justify-content:center;color:#8aa89a;font-size:12px">No Img</div>
            <?php endif; ?>
            <div>
                <div class="name"><?php echo htmlspecialchars($c['Name']); ?></div>
                <div class="type"><?php echo htmlspecialchars($c['Type']); ?></div>
            </div>
        </div>
    <?php endwhile; ?>
</div>


<div class="main">
    <div class="header">
        <h1><?php echo $catName ? htmlspecialchars($catName) : 'Select a category'; ?></h1>
    </div>

    <?php if ($selected_category): ?>
        <?php if ($items && $items->num_rows > 0): ?>
            <div class="grid">
                <?php while ($it = $items->fetch_assoc()):
                    $itImg = !empty($it['Image']) ? $it['Image'] : '';
                    $itPath = ($itImg && file_exists($uploadsDir . $itImg)) ? $uploadsWeb . $itImg : null;
                    $jsItem = [
                        'id' => (int)$it['ItemID'],
                        'name' => $it['Name'],
                        'img' => $itPath,
                        'price' => isset($it['Price']) && $it['Price'] !== null ? (float)$it['Price'] : null,
                        'regular' => isset($it['RegularPrice']) && $it['RegularPrice'] !== null ? (float)$it['RegularPrice'] : null,
                        'large' => isset($it['LargePrice']) && $it['LargePrice'] !== null ? (float)$it['LargePrice'] : null,
                        'category_type' => $selectedCategory['Type'] ?? '',
                        'category_name' => $selectedCategory['Name'] ?? ''
                        ];
                    ?>
                    <?php
                    // Determine availability using MenuItemIngredients and stocks
                    $itemId = (int)$it['ItemID'];
                    $itemNameUpper = strtoupper(trim($it['Name']));
                    if ($itemNameUpper === 'CHEESE STICKS') {
                        $missingR = checkItemAvailability($conn, $itemId, '10', true);
                        $missingL = checkItemAvailability($conn, $itemId, '15', true);
                    } elseif ($itemNameUpper === 'HASH BROWN' || $itemNameUpper === 'HASHBROWN') {
                        $missingR = checkItemAvailability($conn, $itemId, '2', true);
                        $missingL = checkItemAvailability($conn, $itemId, '3', true);
                    } else {
                        $missingR = checkItemAvailability($conn, $itemId, 'R', true);
                        $missingL = checkItemAvailability($conn, $itemId, 'L', true);
                    }

                    // Strict policy: item is available only if both sizes are available (for food/drink categories)
                    $isAvailable = empty($missingR) && empty($missingL);
                    $unavailableClass = $isAvailable ? '' : ' unavailable';
                    $onclickAttr = $isAvailable ? "onclick='openItemModal(" . json_encode($jsItem, JSON_HEX_APOS|JSON_HEX_QUOT) . ")'" : '';
                ?>

                <div class="card<?php echo $unavailableClass; ?>" <?php echo $isAvailable ? 'role="button" ' . $onclickAttr : ''; ?>>
                    <?php if (!$isAvailable): ?>
                        <div class="not-available-badge">Not Available</div>
                    <?php endif; ?>
                    <?php if ($itPath): ?>
                        <img src="<?php echo htmlspecialchars($itPath); ?>" alt="<?php echo htmlspecialchars($it['Name']); ?>">
                    <?php else: ?>
                        <div class="empty">No image</div>
                    <?php endif; ?>
                    <h3><?php echo htmlspecialchars($it['Name']); ?></h3>
                </div>

                <!-- IDADAGDAG MO ITO DITO!!! -->
                
                <!-- TAPOS NA, NEXT ITEM NA -->
                <?php endwhile; ?>
            </div>
        <?php else: ?>
            <p style="margin-top:24px;color:#557a66">No items in this category.</p>
        <?php endif; ?>
    <?php else: ?>
        <p style="margin-top:24px;color:#557a66">Please select a category on the left to view its items.</p>
    <?php endif; ?>
</div>

<div id="itemModal" class="modal-inline" aria-hidden="true">
    <div class="box">
        <div style="display:flex;gap:18px;align-items:flex-start;flex-wrap:wrap;">
            <div style="width:48%;min-width:160px;">
                <img id="modalImg" src="" alt="" style="width:100%;border-radius:8px;">
            </div>
            <div style="flex:1; min-width:200px;">
                <h2 id="modalName"></h2>
                <!-- NEW: Note for items served with fries (category-level QUESADILLAS) -->
                <div id="modalNote" style="font-size:13px;color:#557a66;margin-top:8px;display:none;">Served with fries</div>

                <div id="modalSizes" style="margin-top:8px;"></div>
                
                <div id="modalTempWrapper" class="temp-section" style="margin-top:12px;display:none;">
                    <div style="font-weight:700;margin-bottom:8px;">Temperature</div>
                    <div id="modalTemperature" class="temp-grid"></div>
                </div>

                <!-- NEW: Flavors UI for Fries -->
                <div id="modalFlavorsWrapper" style="margin-top:12px;display:none;">
                    <div style="font-weight:700;margin-bottom:8px;">Fries Flavors</div>
                    <div id="modalFlavors" class="addons-grid"></div>
                </div>

                <div style="display:flex;gap:8px;align-items:center;margin-top:10px;">
                    <div>
                        <label style="font-size:13px">Qty</label>
                        <div style="display:flex;gap:6px;align-items:center;margin-top:6px;">
                            <button type="button" onclick="changeModalQty(-1)">-</button>
                            <div id="modalQty" style="min-width:30px;text-align:center">1</div>
                            <button type="button" onclick="changeModalQty(1)">+</button>
                        </div>
                    </div>
                    <div style="margin-left:auto;text-align:right;">
                        <div style="font-size:13px;color:#556a60">Price</div>
                        <div id="modalPrice" style="font-weight:800;font-size:18px">₱0.00</div>
                    </div>
                </div>

                <div class="item-modal-divider"></div>

                <div id="modalAddonsWrapper" class="addons-section" style="display:none;">
                    <div style="font-weight:700;margin-bottom:8px;">Add-ons</div>
                    <div id="modalAddons" class="addons-grid"></div>
                </div>

                <div style="margin-top:12px;text-align:right;">
                    <button onclick="closeItemModal()" style="margin-right:8px;padding:8px 12px;border-radius:8px;">Cancel</button>
                    <button onclick="addModalItemToCart()" style="padding:8px 12px;border-radius:8px;background:#2d6a4f;color:#fff;border:none;">Add to Cart</button>
                </div>

            </div>
        </div>
    </div>
</div>

<div style="z-index:10001;">
    <button id="cartButton" onclick="toggleCart()" aria-label="Open cart">
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" xmlns="http://www.w3.org/2000/svg">
            <path d="M7 4h-2l-1 2h2l2.4 7.59A3 3 0 0 0 11.23 16h6.04a3 3 0 0 0 2.83-2.01L22 6H6.21l-.94-2H7zm0 16a2 2 0 1 0 .001 3.999A2 2 0 0 0 7 20zm10 0a2 2 0 1 0 .001 3.999A2 2 0 0 0 17 20z" />
        </svg>
        <span id="cartCount">0</span>
        <span class="visually-hidden">Cart</span>
    </button>
</div>

<button id="profileBtn" onclick="openProfile()" style="display:none; margin-right:10px;">Profile</button>
<button id="orderModeBadge" onclick="openEntryScreen()" title="Change order mode">Set Mode</button>

<div id="cartPanel">
    <div class="cart-header">
        <h3>Cart</h3>
        <button onclick="toggleCart()" style="background:none;border:none;font-size:18px;color:#888;position:absolute;right:12px;top:8px;cursor:pointer;">×</button>
    </div>
    
    <div class="items-wrap">
        <div id="cartItems"></div>
    </div>
    
    <!-- TOTAL + CHECKOUT BUTTON: FIXED SA BABA, HINDI NA KASAMA SA SCROLL -->
    <div class="cart-footer">
        <div id="cartTotal">Total: ₱0.00</div>
        <button id="checkoutBtn" type="button">
            Proceed to Checkout
        </button>
    </div>
</div>
<!-- Custom Delete Confirmation Modal -->
<div id="confirmDeleteModal" class="modal-overlay" style="display:none;">
  <div class="modal-content">
    <h4>Remove Item</h4>
    <p>Are you sure you want to remove this item from your cart?</p>
    <div class="modal-actions">
      <button class="btn-cancel" onclick="closeDeleteModal()">Cancel</button>
      <button class="btn-confirm" onclick="confirmDeleteAction()">Remove</button>
    </div>
  </div>
</div>
<!-- EDIT CART ITEM MODAL -->
<!-- FULL EDIT MODAL - KATULAD NG ADD TO CART -->
<div id="editCartModal" class="modal-inline" style="display:none;" aria-hidden="true">
    <div class="box">
        <div style="display:flex;gap:18px;align-items:flex-start;flex-wrap:wrap;">
            <div style="width:48%;min-width:160px;">
                <img id="editModalImg" src="" alt="" style="width:100%;border-radius:8px;">
            </div>
            <div style="flex:1; min-width:200px;">
                <h2 id="editModalName"></h2>
                <div id="editModalNote" style="font-size:13px;color:#557a66;margin-top:8px;display:none;">Served with fries</div>

                <div id="editModalSizes" style="margin-top:8px;"></div>
                
                <div id="editModalTempWrapper" style="margin-top:12px;display:none;">
                    <div style="font-weight:700;margin-bottom:8px;">Temperature</div>
                    <div id="editModalTemperature"></div>
                </div>

                <div id="editModalFlavorsWrapper" style="margin-top:12px;display:none;">
                    <div style="font-weight:700;margin-bottom:8px;">Fries Flavors</div>
                    <div id="editModalFlavors"></div>
                </div>

                <div style="display:flex;gap:8px;align-items:center;margin-top:10px;">
                    <div>
                        <label style="font-size:13px">Qty</label>
                        <div style="display:flex;gap:6px;align-items:center;margin-top:6px;">
                            <button type="button" onclick="changeEditQty(-1)">-</button>
                            <div id="editModalQty">1</div>
                            <button type="button" onclick="changeEditQty(1)">+</button>
                        </div>
                    </div>
                    <div style="margin-left:auto;text-align:right;">
                        <div style="font-size:13px;color:#556a60">Price</div>
                        <div id="editModalPrice" style="font-weight:800;font-size:18px">₱0.00</div>
                    </div>
                </div>

                <div class="item-modal-divider"></div>

                <div id="editModalAddonsWrapper" style="display:none;">
                    <div style="font-weight:700;margin-bottom:8px;">Add-ons</div>
                    <div id="editModalAddons"></div>
                </div>

                <div style="margin-top:12px;text-align:right;">
                    <button onclick="closeEditModal()" style="margin-right:8px;padding:8px 12px;border-radius:8px;">Cancel</button>
                    <button onclick="saveFullEdit()" style="padding:8px 12px;border-radius:8px;background:#2d6a4f;color:#fff;border:none;">Save Changes</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Hidden form to POST cart data to order.php -->
<form id="orderForm" method="post" action="order.php" style="display:none;">
    <input type="hidden" name="cart" id="orderForm_cart" value="">
    <input type="hidden" name="orderMode" id="orderForm_mode" value="">
</form>

<script>
// === FIXED: EDIT FROM CART DATA DIRECTLY — NO NEED FOR window.menuItems! ===
// === ENTRY SCREEN & ORDER MODE (session-scoped) ===
let ORDER_MODE = null;

// Preloaded HOT image path (use existing upload if you have)
const HOT_IMAGE = '<?php echo htmlspecialchars($uploadsWeb . "HOT_IMAGE.png"); ?>'; // keep same filename if present

function startMode(mode){
    if(mode === 'walkin'){
        const primary = document.getElementById('entryPrimary');
        const walkin = document.getElementById('walkinOptions');
        const sub = document.querySelector('.entry-sub');
        if(primary) primary.style.display = 'none';
        if(walkin) walkin.style.display = 'flex';
        if(sub) sub.style.display = 'none';
        return;
    }
    if(mode === 'reservation'){
        // For reservation, show the reservation calendar instead of menu
        showReservationCalendar();
        return;
    }
    ORDER_MODE = mode;
    sessionStorage.setItem('orderMode', ORDER_MODE);
    document.getElementById('entryScreen').style.display = 'none';
    updateModeBadge();
}

function tapToContinue(){
    document.getElementById('tapEntryScreen').style.display = 'none';
    document.getElementById('entryScreen').style.display = 'flex';
}

function startWalkinSubmode(sub){
    ORDER_MODE = 'walkin:' + sub; // e.g. "walkin:dinein"
    sessionStorage.setItem('orderMode', ORDER_MODE);
    document.getElementById('entryScreen').style.display = 'none';
    updateModeBadge();
}

function openEntryScreen(){
    ORDER_MODE = null;
    sessionStorage.removeItem('orderMode');
    const tapEntry = document.getElementById('tapEntryScreen');
    const entry = document.getElementById('entryScreen');
    if(tapEntry) tapEntry.style.display = 'flex';
    if(entry) entry.style.display = 'none';
    const primary = document.getElementById('entryPrimary');
    const walkin = document.getElementById('walkinOptions');
    const sub = document.querySelector('.entry-sub');
    if(primary) primary.style.display = 'flex';
    if(walkin) walkin.style.display = 'none';
    if(sub) sub.style.display = 'block';
    updateModeBadge();
}

function updateModeBadge(){
    const btn = document.getElementById('orderModeBadge');
    const profileBtn = document.getElementById('profileBtn');
    if(!btn) return;
    if(ORDER_MODE){
        let label = ORDER_MODE;
        if(ORDER_MODE.startsWith('walkin:')){
            const sub = ORDER_MODE.split(':')[1] || '';
            label = 'Walk-in: ' + (sub.toUpperCase() === 'DINEIN' ? 'Dine-in' : (sub.toUpperCase() === 'TAKEOUT' ? 'Take-out' : sub));
            if(profileBtn) profileBtn.style.display = 'none';
        } else if(ORDER_MODE === 'delivery'){
            label = 'Delivery';
            if(profileBtn) profileBtn.style.display = 'inline-block';
        } else {
            if(profileBtn) profileBtn.style.display = 'none';
        }
        btn.textContent = label + ' (Change)';
    } else {
        if(profileBtn) profileBtn.style.display = 'none';
        btn.textContent = 'Set Mode';
    }
}

// === CART persistence using sessionStorage ===
let cart = {}; // store as mapping key->item

function saveCart(){
    try{
        sessionStorage.setItem('cafesystem_cart', JSON.stringify(cart));
    }catch(e){
        // ignore
    }
}

function loadCart(){
    try{
        const s = sessionStorage.getItem('cafesystem_cart');
        if(s){
            const parsed = JSON.parse(s);
            if(parsed && typeof parsed === 'object') cart = parsed;
            else cart = {};
        } else {
            cart = {};
        }
    }catch(e){
        cart = {};
    }
    renderCart();
}
let pendingDeleteKey = null;

// Called when user clicks "Remove" button
function deleteCartItem(key) {
    if (!key) return;
    pendingDeleteKey = key;
    document.getElementById('confirmDeleteModal').style.display = 'flex';
}

// Called when user confirms deletion in modal
function confirmDeleteAction() {
    if (pendingDeleteKey && cart[pendingDeleteKey]) {
        delete cart[pendingDeleteKey];
        saveCart();
        renderCart();
    }
    closeDeleteModal();
}

// Close the delete confirmation modal without deleting
function closeDeleteModal() {
    document.getElementById('confirmDeleteModal').style.display = 'none';
    pendingDeleteKey = null;
}


function closeDeleteModal(){
    document.getElementById('confirmDeleteModal').style.display = 'none';
    pendingDeleteKey = null;
}

let currentEditKey = null;
let editQty = 1;
let editSize = null;
let editTemp = null;
let editFlavor = null;
let editAddons = new Set();

function openEditModal(key) {
    const cartItem = cart[key];
    if (!cartItem) return;
    
    const originalItem = window.allMenuItems.find(i => i.id === cartItem.id);
    if (!originalItem) {
        alert("Item not found!");
        return;
    }

    modalItem = originalItem;
    currentEditKey = key;

    editQty = cartItem.qty || 1;
    editSize = cartItem.size || 'R';
    editTemp = cartItem.temp || null;
    editFlavor = cartItem.flavor || null;
    editAddons = new Set(cartItem.addons || []);

    document.getElementById('editModalName').textContent = originalItem.name;
    document.getElementById('editModalImg').src = originalItem.img || '';
    document.getElementById('editModalQty').textContent = editQty;

    document.getElementById('editModalNote').style.display = 
        (originalItem.category_name === 'QUESADILLAS') ? 'block' : 'none';

    // === SIZES ===
    const sizesDiv = document.getElementById('editModalSizes');
    sizesDiv.innerHTML = '';
    const sizeOptions = [];

    // compute uppercase names locally for decision logic
    const editCatName = (originalItem.category_name || '').toString().trim().toUpperCase();
    const editItemName = (originalItem.name || '').toString().trim().toUpperCase();
    const itemType = (originalItem.category_type || '').toLowerCase();

    const isFries = (editCatName === 'SNACKS' && editItemName === 'FRIES');
    const isCheeseSticks = (editItemName === 'CHEESE STICKS');
    const isHashBrown = (editItemName === 'HASH BROWN');

    // Special-sized food items: keep size choices when editing
    if (isCheeseSticks) {
        if (!editSize) editSize = '10';
        sizeOptions.push({ key: '10', label: '10 pcs', price: originalItem.regular || 60 });
        sizeOptions.push({ key: '15', label: '15 pcs', price: originalItem.large   || 80 });
    } else if (isHashBrown) {
        if (!editSize) editSize = '2';
        sizeOptions.push({ key: '2', label: '2 pcs', price: originalItem.regular || 70 });
        sizeOptions.push({ key: '3', label: '3 pcs', price: originalItem.large   || 100 });
    } else if (isFries) {
        if (!editSize) editSize = originalItem.large ? 'L' : (originalItem.regular ? 'R' : (originalItem.price ? 'S' : null));
        if (originalItem.regular) sizeOptions.push({ key: 'R', label: 'Regular', price: originalItem.regular });
        if (originalItem.large)   sizeOptions.push({ key: 'L', label: 'Large',   price: originalItem.large });
        if (sizeOptions.length === 0 && originalItem.price) sizeOptions.push({ key: 'S', label: 'Single', price: originalItem.price });
    } else if (itemType !== 'food') {
        // non-food items (drinks etc.) — normal size behavior
        if (!editSize && originalItem.regular) editSize = 'R';
        if (originalItem.regular) sizeOptions.push({ key: 'R', label: 'Regular', price: originalItem.regular });
        if (originalItem.large)   sizeOptions.push({ key: 'L', label: 'Large',   price: originalItem.large });
        if (originalItem.price && sizeOptions.length === 0) sizeOptions.push({ key: 'S', label: 'Single', price: originalItem.price });
    } else {
        // generic food items (no per-item sizes) — keep no buttons
        editSize = null;
    }

    sizeOptions.forEach((s) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'size-option' + (s.key === editSize ? ' selected' : '');
        btn.dataset.key = s.key;
        btn.dataset.price = s.price;
        btn.textContent = s.label;
        btn.onclick = function() {
            sizesDiv.querySelectorAll('.size-option').forEach(b => b.classList.remove('selected'));
            this.classList.add('selected');
            editSize = s.key;
            updateEditPrice();
        };
        sizesDiv.appendChild(btn);
    });

    // === TEMPERATURE ===
    const tempWrapper = document.getElementById('editModalTempWrapper');
    const tempDiv = document.getElementById('editModalTemperature');
    tempDiv.innerHTML = '';

    const catName = (originalItem.category_name || '').toUpperCase();
    const itemName = (originalItem.name || '').toUpperCase();

    const isBrewedCoffee = (catName === 'COFFEE' && itemName === 'BREWED COFFEE');
    const isSpecialHotIcedCategory = SPECIAL_ADDON_CATEGORIES.includes(catName);

    if (isBrewedCoffee || isSpecialHotIcedCategory) {
        tempWrapper.style.display = 'block';

        const isIcedOnly = itemName === 'MATCHA ICHIGO';

        const options = [
            {key: 'Iced', label: 'Iced', disabled: false},
            {key: 'Hot',  label: 'Hot',  disabled: isIcedOnly},
        ];

        options.forEach((t, index) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'size-option';
            if (editTemp === t.key && !t.disabled) btn.classList.add('selected');
            btn.dataset.key = t.key;
            btn.textContent = t.label;

            if (t.disabled) {
                btn.disabled = true;
                btn.style.opacity = 0.5;
                btn.style.cursor = 'not-allowed';
                btn.title = 'Available as Iced only';
            } else {
                btn.onclick = function() {
                    tempDiv.querySelectorAll('.size-option').forEach(b => b.classList.remove('selected'));
                    this.classList.add('selected');
                    editTemp = this.dataset.key;
                    document.getElementById('editModalImg').src = 
                        editTemp === 'Hot' ? HOT_IMAGE : (originalItem.img || '');
                    updateEditPrice();
                };
            }

            if (!editTemp && index === 0 && !t.disabled) {
                btn.classList.add('selected');
                editTemp = t.key;
                document.getElementById('editModalImg').src = 
                    editTemp === 'Hot' ? HOT_IMAGE : (originalItem.img || '');
            }

            tempDiv.appendChild(btn);
        });
    } else {
        tempWrapper.style.display = 'none';
        editTemp = null;
    }

    // === FLAVORS (Fries & Platters) ===
    const flavorWrapper = document.getElementById('editModalFlavorsWrapper');
    const flavorDiv = document.getElementById('editModalFlavors');
    flavorDiv.innerHTML = '';
    
    if (catName === 'SNACKS' && itemName === 'FRIES') {
        flavorWrapper.style.display = 'block';
        renderFlavorsForEdit(FRIES_FLAVORS);
    } else if (catName === 'PLATTERS') {
        flavorWrapper.style.display = 'block';
        renderFlavorsForEdit(PLATTERS_FLAVORS);
    } else {
        flavorWrapper.style.display = 'none';
        editFlavor = null;
    }

    if (editFlavor && flavorWrapper.style.display === 'block') {
        const savedBtn = flavorDiv.querySelector(`button[data-flavor="${editFlavor}"]`);
        if (savedBtn) {
            flavorDiv.querySelectorAll('.size-option').forEach(b => b.classList.remove('selected'));
            savedBtn.classList.add('selected');
            const map = (catName === 'SNACKS' && itemName === 'FRIES') ? FRIES_FLAVORS : PLATTERS_FLAVORS;
            const imgPath = map[editFlavor] || originalItem.img;
            document.getElementById('editModalImg').src = imgPath || '';
        }
    }

    // === ADDONS ===
    const addonsWrapper = document.getElementById('editModalAddonsWrapper');
    addonsWrapper.style.display = 'block';
    const addonsDiv = document.getElementById('editModalAddons');
    addonsDiv.innerHTML = '';
    renderAddonsForEdit(originalItem);

    editAddons.forEach(aid => {
        const chip = addonsDiv.querySelector(`.addon-chip[data-id="${aid}"]`);
        if (chip) chip.classList.add('selected');
    });

    updateEditPrice();
    document.getElementById('editCartModal').style.display = 'flex';
}

function closeEditModal() {
    document.getElementById('editCartModal').style.display = 'none';
    currentEditKey = null;
    editQty = 1; editSize = null; editTemp = null; editFlavor = null; editAddons = new Set();
}


function changeEditQty(val) {
    editQty = Math.max(1, editQty + val);
    document.getElementById('editModalQty').textContent = editQty;
    updateEditPrice();
}

function updateEditPrice() {
    let price = 0;

    const sizeBtn = document.querySelector('#editModalSizes .size-option.selected');
    if (sizeBtn) {
        price += parseFloat(sizeBtn.dataset.price || 0);
    } else if (modalItem && (modalItem.category_type?.toLowerCase() === 'food')) {
        // compute base price from the modal's item (no longer rely on out-of-scope variable)
        const computedBase = modalItem.regular || modalItem.large || modalItem.price || 0;
        price += parseFloat(computedBase || 0);
    }

    // Add addons
    editAddons.forEach(aid => {
        const addon = findAddonById(aid);
        if (addon) price += parseFloat(addon.price || 0);
    });

    price = price * editQty;
    document.getElementById('editModalPrice').textContent = '₱' + price.toFixed(2);
}


function renderEditTempOptions() {
    const container = document.getElementById('editModalTemperature');
    container.innerHTML = '';
    ['Iced', 'Hot'].forEach(t => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'size-option' + (editTemp === t ? ' selected' : '');
        btn.textContent = t;
        btn.onclick = () => {
            document.querySelectorAll('#editModalTemperature .size-option').forEach(b => b.classList.remove('selected'));
            btn.classList.add('selected');
            editTemp = t;
            // use modalItem (current item in edit modal) instead of undefined editItem
            document.getElementById('editModalImg').src = t === 'Hot' ? HOT_IMAGE : (modalItem.img || '');
        };
        container.appendChild(btn);
    });
}

function renderEditFlavors(map) {
    const container = document.getElementById('editModalFlavors');
    container.innerHTML = '';
    Object.keys(map).forEach(label => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'size-option' + (editFlavor === label ? ' selected' : '');
        btn.textContent = label;
        btn.onclick = () => {
            container.querySelectorAll('.size-option').forEach(b => b.classList.remove('selected'));
            btn.classList.add('selected');
            editFlavor = label;
            // use modalItem (current edit item) for fallback image
            const img = map[editFlavor] || (modalItem ? modalItem.img : '');
            document.getElementById('editModalImg').src = img || '';
            updateEditPrice();
        };
        container.appendChild(btn);
    });
}

function renderEditAddons(item) {
    const container = document.getElementById('editModalAddons');
    container.innerHTML = '';
    const catName = (item.category_name || '').toUpperCase();
    let addons = [];
    if (SPECIAL_ADDON_CATEGORIES.includes(catName)) addons = SPECIAL_ADDONS;
    else if (ADDON_CATEGORIES.includes(catName)) addons = ADDONS;
    if (catName === 'QUESADILLAS') addons.push({id:'extra_garlic_sauce', label:'Extra Garlic Sauce', price:20});

    addons.forEach(a => {
        const div = document.createElement('div');
        div.className = 'addon-chip' + (editAddons.has(a.id) ? ' selected' : '');
        div.dataset.id = a.id;
        div.innerHTML = `${a.label} <span class="chip-price">₱${a.price}</span>`;
        div.onclick = () => {
            if (editAddons.has(a.id)) {
                editAddons.delete(a.id);
                div.classList.remove('selected');
            } else {
                editAddons.add(a.id);
                div.classList.add('selected');
            }
            updateEditPrice();
        };
        container.appendChild(div);
    });
}

function saveFullEdit() {
    if (!currentEditKey || !modalItem) return;

    const subtotal = parseFloat(document.getElementById('editModalPrice').textContent.replace('₱','').trim()) || 0;
    const unit_price = editQty > 0 ? subtotal / editQty : 0;

    // Kunin ang selected size price
    const selectedSizeBtn = document.querySelector('#editModalSizes .size-option.selected');
    const basePrice = selectedSizeBtn ? parseFloat(selectedSizeBtn.dataset.price || 0) : 0;

    cart[currentEditKey] = {
        id: modalItem.id,
        name: modalItem.name,
        img: document.getElementById('editModalImg').src,
        regular: modalItem.regular,
        large: modalItem.large,
        price: modalItem.price,
        category_name: modalItem.category_name,

        qty: editQty,
        size: editSize,
        temp: editTemp,
        flavor: editFlavor,
        addons: [...editAddons],
        addon_names: [...editAddons].map(aid => findAddonById(aid)?.label || aid),
        unit_price: parseFloat(unit_price.toFixed(2)),
        price: parseFloat(subtotal.toFixed(2))
    };

    saveCart();
    renderCart();
    closeEditModal();
}

function renderCart() {
    const container = document.getElementById('cartItems');
    container.innerHTML = '';
    let total = 0;
    let itemCount = 0;

    Object.entries(cart).forEach(([key, item]) => {
        const div = document.createElement('div');
        div.className = 'cart-item';

        // determine name/labels safely
        const itemName = (item.name || '').toString().toUpperCase();
        const catName = (item.category_name || '').toString().toUpperCase();
        const catType = (item.category_type || '').toString().toLowerCase();

        // Build size label with rules:
        // - FRIES (SNACKS): show Fries(Large) or Fries(Regular) — no extra space
        // - CHEESE STICKS / HASH BROWN: show (15pcs) / (2pcs) based on numeric size key
        // - Other food items (category_type === 'food' and not explicit sized) -> do NOT show "Regular"
        let sizeLabel = '';
        if (catName === 'SNACKS' && itemName === 'FRIES') {
            if (item.size === 'L') sizeLabel = '(Large)';
            else if (item.size === 'R') sizeLabel = '(Regular)';
            else if (item.size === 'S') sizeLabel = '(Single)';
        } else if (itemName === 'CHEESE STICKS') {
            if (item.size) sizeLabel = ' (' + item.size + 'pcs)';
        } else if (itemName === 'HASH BROWN') {
            if (item.size) sizeLabel = ' (' + item.size + 'pcs)';
        } else {
            // drinks and other explicitly-sized items: show normal labels
            if (item.size === 'L') sizeLabel = ' (Large)';
            else if (item.size === 'R') sizeLabel = ' (Regular)';
            else if (item.size === 'S') sizeLabel = ' (Single)';
            // suppress "Regular" for generic food that doesn't have real size choices
            if (catType === 'food' && itemName !== 'CHEESE STICKS' && itemName !== 'HASH BROWN' && itemName !== 'FRIES') {
                sizeLabel = '';
            }
        }

        const tempLabel = item.temp ? ` [${item.temp}]` : '';
        const flavorLabel = item.flavor ? ` - ${item.flavor}` : '';
        const addonNames = (item.addon_names || []).join(', ');
        const addonsText = addonNames ? ' + ' + addonNames : '';

        // For FRIES we want name immediately followed by size with no extra space:
        const nameWithSize = (catName === 'SNACKS' && itemName === 'FRIES') ? (item.name + sizeLabel) : (item.name + sizeLabel);

        const descText = `${item.qty} × ${nameWithSize}${flavorLabel}${tempLabel}${addonsText}`;

        div.innerHTML = `
            <div class="row-top">
                <div class="desc">${descText}</div>
                <div class="price">₱${(item.price || 0).toFixed(2)}</div>
            </div>
            <div class="actions">
                <button class="edit" onclick="openEditModal('${key}')">Edit</button>
                <button class="del" onclick="deleteCartItem('${key}')">Remove</button>
            </div>
        `;

        container.appendChild(div);
        total += (item.price || 0);
        itemCount += (item.qty || 0);
    });

    document.getElementById('cartTotal').textContent = 'Total: ₱' + total.toFixed(2);
    document.getElementById('cartCount').textContent = itemCount > 0 ? itemCount : '0';

    if (Object.keys(cart).length === 0) {
        container.innerHTML = '<p style="color:#557a66; text-align:center; padding:20px;">Cart is empty.</p>';
    }
}

// If server provided an order JSON (opened via QR), populate sessionStorage cart only if cart is empty
(function populateFromServerOrder(){
    const serverJson = <?php echo $loadedOrderJson ? json_encode($loadedOrderJson, JSON_HEX_TAG|JSON_HEX_APOS|JSON_HEX_QUOT) : 'null'; ?>;
    if (!serverJson) return;
    try {
        const parsed = JSON.parse(serverJson);
        if (!parsed || !parsed.cart) return;
        const existing = sessionStorage.getItem('cafesystem_cart');
        if (existing) return; // don't overwrite an existing client cart
        // attempt to convert saved order cart entries into our cart shape
        const savedCart = parsed.cart;
        const newCart = {};
        // savedCart may be an array or object - attempt to normalize
        if (Array.isArray(savedCart)) {
            savedCart.forEach((it, idx) => {
                const key = (it.id || ('srv_' + idx)) + '_' + (it.size || 'S') + '_' + (it.temp || '') + '_' + ((it.addons && it.addons.length) ? it.addons.join('_') : '');
                newCart[key] = {
                    id: it.id || null,
                    name: it.name || it.item_name || ('Item ' + (it.id || idx)),
                    size: it.size || null,
                    temp: it.temp || null,
                    qty: it.qty || it.quantity || 1,
                    addons: it.addons || [],
                    addon_names: it.addon_names || [],
                    unit_price: parseFloat(it.unit_price || it.price || 0),
                    price: parseFloat(it.price || (it.unit_price ? it.unit_price * (it.qty||1) : 0))
                };
            });
        } else if (typeof savedCart === 'object') {
            // if saved as object map, try to copy
            Object.entries(savedCart).forEach(([k,v])=>{
                newCart[k] = v;
            });
        }
        if (Object.keys(newCart).length > 0) {
            sessionStorage.setItem('cafesystem_cart', JSON.stringify(newCart));
        }
    } catch(e){
        console.warn('Failed to parse server order JSON', e);
    }
})();


// On load: restore session-scoped mode if available. If none, force chooser.
window.addEventListener('load', () => {
    const saved = sessionStorage.getItem('orderMode');
    if(saved){
        ORDER_MODE = saved;
        const es = document.getElementById('entryScreen');
        if(es) es.style.display = 'none';
    } else {
        ORDER_MODE = null;
        const es = document.getElementById('entryScreen');
        if(es) es.style.display = 'flex';
        const primary = document.getElementById('entryPrimary');
        const walkin = document.getElementById('walkinOptions');
        if(primary) primary.style.display = 'flex';
        if(walkin) walkin.style.display = 'none';
    }
    // ensure cart is loaded and rendered
    loadCart();
    updateModeBadge();
});

// === CART & ITEM MODAL ===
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

// NEW: Fries flavors mapping (image filenames assumed .png in uploads/)
const FRIES_FLAVORS = {
    'PLAIN': null,               // default uses item image
    'CHEESE': '<?php echo $uploadsWeb; ?>CFR.png',
    'SOUR & CREAM': '<?php echo $uploadsWeb; ?>SCFR.png',
    'BBQ': '<?php echo $uploadsWeb; ?>BBQFR.png',
    'BUTTER CHEESE': '<?php echo $uploadsWeb; ?>BCFR.png',
    'HONEY BUTTER': '<?php echo $uploadsWeb; ?>HBFR.png'
};


// NEW: Platters flavors mapping (per-platter images). Use `DEFAULT` as fallback.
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

let modalItem=null, modalQtyVal=1, modalSelectedSize=null, modalSelectedAddons=new Set(), modalSelectedTemp=null, modalSelectedFlavor=null;

function openItemModal(item){
    modalItem = item; 
    modalQtyVal = 1; 
    modalSelectedSize = null; 
    modalSelectedAddons.clear(); 
    modalSelectedTemp = null; 
    modalSelectedFlavor = null;

    // === UNA MUNA: DECLARE ANG catName AT itemName ===
    const catName = (item.category_name || '').toUpperCase();
    const itemName = (item.name || '').toUpperCase();

    // === SET NAME + CHICKEN NUGGETS (5pcs) DESCRIPTION ===
    document.getElementById('modalName').textContent = item.name || '';
    // === BURAHIN LAHAT NG NAKARAANG DESCRIPTION ===
    document.querySelectorAll('#modalName + .item-desc').forEach(el => el.remove());

    // === CHICKEN NUGGETS (5pcs) ===
    if (catName === 'SNACKS' && itemName === 'CHICKEN NUGGETS') {
        const desc = document.createElement('div');
        desc.textContent = '(5pcs)';
        desc.className = 'item-desc';
        desc.style.cssText = `font-size:13px;color:#557a66;font-weight:500;margin-top:8px;text-align:left;font-style:italic;`;
        document.getElementById('modalName').after(desc);
    }

    // === PLATTERS DESCRIPTIONS ===
    else if (catName === 'PLATTERS') {
        let text = '';
        if (itemName === 'PLATTER # 1') text = '(fries, 5pcs cheese sticks, 1pc hash brown)';
        else if (itemName === 'PLATTER # 2') text = '(fries, 10pcs cheese sticks, 2pc hash brown)';
        else if (itemName === 'PLATTER # 3') text = '(fries, 10pcs cheese sticks, 2pc hash brown, 3pcs chicken nuggets)';

        if (text) {
            const desc = document.createElement('div');
            desc.textContent = text;
            desc.className = 'item-desc';
            desc.style.cssText = `font-size:13px;color:#557a66;font-weight:500;margin-top:8px;text-align:top;line-height:1.4;padding:0 10px;`;
            document.getElementById('modalName').after(desc);
        }
    }

    document.getElementById('modalImg').src = item.img || '';
    document.getElementById('modalQty').textContent = modalQtyVal;

    const sizesDiv = document.getElementById('modalSizes');
    sizesDiv.innerHTML = '';

    // === QUESADILLAS NOTE ===
    const noteEl = document.getElementById('modalNote');
    if (noteEl) {
        noteEl.style.display = (catName === 'QUESADILLAS') ? 'block' : 'none';
    }

    // === ADDONS LOGIC ===
    const showAddons = (
        ((item.category_type || '').toLowerCase() === 'drinks' && ADDON_CATEGORIES.includes(catName))
        || SPECIAL_ADDON_CATEGORIES.includes(catName)
    );

    // === Determine size options, now allowing FRIES to have Regular/Large ===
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

        // Check if selected size is 3 pcs
        if (modalSelectedSize === '3') {
            document.getElementById('itemImage').src = '<?php echo $uploadsWeb; ?>HB3.png';
            document.getElementById('itemImage').style.display = 'block';
        }
    }

    // NEW: If FRIES, show Regular and Large size choices (DB has both prices)
    else if (catName === 'SNACKS' && itemName === 'FRIES') {
        // prefer regular and large from DB; fallback to single price if only one present
        if (item.regular) sizeOptions.push({ key: 'R', label: 'Regular', price: item.regular });
        if (item.large)   sizeOptions.push({ key: 'L', label: 'Large',   price: item.large });
        if (sizeOptions.length === 0 && item.price) sizeOptions.push({ key: 'S', label: 'Single', price: item.price });

        modalSelectedSize = sizeOptions.length > 0 ? sizeOptions[0].key : 'S';
    }

    else if (item.category_type?.toLowerCase() === 'food') {
        // LAHAT NG IBA PANG FOOD = WALANG SIZE BUTTONS, PERO MAY PRESYO!
        const foodPrice = item.regular || item.large || item.price || 0;
        modalSelectedSize = 'R'; // invisible na key lang
        // HINDI NA GUMAGAWA NG BUTTONS, PERO MAY PRESYO PA RIN
        // updateModalPrice() will use foodPrice directly
    }
    else {
        // DRINKS LANG ANG MAY SIZE CHOICES
        if (item.regular) sizeOptions.push({ key: 'R', label: 'Regular', price: item.regular });
        if (item.large) sizeOptions.push({ key: 'L', label: 'Large', price: item.large });
        if (sizeOptions.length === 0 && item.price) sizeOptions.push({ key: 'S', label: 'Single', price: item.price });
        modalSelectedSize = sizeOptions.length > 0 ? sizeOptions[0].key : 'S';
    }

    // === RENDER BUTTONS (DRINKS + FRIES + other explicit size-items) ===
    sizesDiv.innerHTML = '';

    // Render size buttons when there are explicit size options available
    // (previously Cheese Sticks / Hash Brown were excluded; allow them if sizeOptions defined)
    if (sizeOptions.length > 0) {
        sizeOptions.forEach((s, idx) => {
            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'size-option';
            btn.dataset.key = s.key;
            btn.dataset.price = s.price;
            btn.textContent = s.label;
            if (idx === 0) btn.classList.add('selected');
            btn.onclick = function () {
                document.querySelectorAll('#modalSizes .size-option').forEach(b => b.classList.remove('selected'));
                this.classList.add('selected');
                modalSelectedSize = this.dataset.key;

                // Swap modal image for specific items with per-size images
                if (itemName === 'CHEESE STICKS') {
                    if (modalSelectedSize === '15') {
                        if (document.getElementById('modalImg')) document.getElementById('modalImg').src = '<?php echo $uploadsWeb; ?>CCS15.png';
                        if (document.getElementById('itemImage')) document.getElementById('itemImage').src = '<?php echo $uploadsWeb; ?>CCS15.png';
                    } else if (modalSelectedSize === '10') {
                        if (document.getElementById('modalImg')) document.getElementById('modalImg').src = '<?php echo $uploadsWeb; ?>10pcs.png';
                        if (document.getElementById('itemImage')) document.getElementById('itemImage').src = '<?php echo $uploadsWeb; ?>10pcs.png';
                    }
                }
                else if (itemName === 'HASH BROWN') {
                    // Use HB3 image for both 2 and 3 pcs (HB2 not available)
                    if (modalSelectedSize === '3' || modalSelectedSize === '2') {
                        if (document.getElementById('modalImg')) document.getElementById('modalImg').src = '<?php echo $uploadsWeb; ?>HB3.png';
                        if (document.getElementById('itemImage')) document.getElementById('itemImage').src = '<?php echo $uploadsWeb; ?>HB3.png';
                    }
                }

                updateModalPrice();
            };
            sizesDiv.appendChild(btn);
        });
    }

    // Temperature options
    const tempWrapper = document.getElementById('modalTempWrapper');

    // existing behavior: brewed coffee gets temp choices
    const isBrewedCoffee = (catName === 'COFFEE' && itemName === 'BREWED COFFEE');

    // NEW: also show temperature choices for premium matcha and specialty coffee categories
    const isSpecialHotIcedCategory = SPECIAL_ADDON_CATEGORIES.includes(catName);

    if (isBrewedCoffee || isSpecialHotIcedCategory){
        tempWrapper.style.display = 'block';
        renderTempOptions(item);
    } else {
        tempWrapper.style.display = 'none';
        modalSelectedTemp = null;
    }

    // NEW: Flavors for Snacks -> Fries OR Platters -> all items in that category
    const flavorsWrapper = document.getElementById('modalFlavorsWrapper');
    if (catName === 'SNACKS' && itemName === 'FRIES') {
        flavorsWrapper.style.display = 'block';
        renderFlavors(item, FRIES_FLAVORS);
    } else if (catName === 'PLATTERS') {
        flavorsWrapper.style.display = 'block';
        renderFlavors(item, PLATTERS_FLAVORS);
    } else {
        flavorsWrapper.style.display = 'none';
    }

    const addonsWrapper=document.getElementById('modalAddonsWrapper');
    // show addons if normally applicable OR special cases: FRIES (Honey Butter) or QUESADILLAS (Extra Garlic Sauce)
    if(showAddons || (catName === 'QUESADILLAS')){
        addonsWrapper.style.display='block';
        renderAddonsForModal(item);
    } else {
        addonsWrapper.style.display='none';
    }

    updateModalPrice();
    document.getElementById('itemModal').style.display='flex';
    document.getElementById('itemModal').setAttribute('aria-hidden', 'false');
}

// Temperature options rendering (existing)
function renderTempOptions(item){
    const tempContainer = document.getElementById('modalTemperature');
    tempContainer.innerHTML = '';

    const itemName = (item.name || '').toUpperCase();
    const isIcedOnly = itemName === 'MATCHA ICHIGO'; // example: iced-only

    const options = [
        {key: 'Iced', label: 'Iced', disabled: false},
        {key: 'Hot', label: 'Hot', disabled: isIcedOnly},
    ];

    options.forEach((t, index) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'size-option';
        btn.dataset.key = t.key;
        btn.textContent = t.label;



        if(t.disabled){
            btn.disabled = true;
            btn.style.opacity = 0.5;
            btn.style.cursor = 'not-allowed';
            btn.title = 'Available as Iced only';
        } else {
            btn.onclick = function(){
                document.querySelectorAll('#modalTemperature .size-option').forEach(b => b.classList.remove('selected'));
                this.classList.add('selected');
                modalSelectedTemp = this.dataset.key;

                if(modalSelectedTemp === 'Hot'){
                    document.getElementById('modalImg').src = HOT_IMAGE || (modalItem.img||'');
                } else {
                    document.getElementById('modalImg').src = modalItem.img || '';
                }

                updateModalPrice();
            };
        }

        // Pre-select default
        if(index === 0 && !t.disabled){
            btn.classList.add('selected');
            modalSelectedTemp = t.key;
            if(modalSelectedTemp === 'Hot'){
                document.getElementById('modalImg').src = HOT_IMAGE || (modalItem.img||'');
            } else {
                document.getElementById('modalImg').src = modalItem.img || '';
            }
        }

        tempContainer.appendChild(btn);
    });
}

    // NEW: render flavor buttons for Fries and Platters
function renderFlavors(item, mapping) {
    // mapping may be FRIES_FLAVORS (flat) or PLATTERS_FLAVORS (per-platter object)
    let map = mapping || FRIES_FLAVORS;

    // If mapping is nested per-item (like PLATTERS_FLAVORS), pick the one for this item or DEFAULT
    if (mapping && typeof mapping === 'object') {
        const rawName = (item && item.name) ? item.name.toString().trim() : '';
        const normName = rawName.toUpperCase();
        // attempt exact match first, then case-insensitive search among keys
        if (mapping[rawName]) {
            map = mapping[rawName];
        } else if (mapping[normName]) {
            map = mapping[normName];
        } else {
            // try to find a key that matches ignoring spacing/case (# vs no-space)
            const foundKey = Object.keys(mapping).find(k => k.toString().toUpperCase().replace(/\s+/g,'') === normName.replace(/\s+/g,''));
            if (foundKey && mapping[foundKey]) map = mapping[foundKey];
            else if (mapping['DEFAULT']) map = mapping['DEFAULT'];
        }
    }

    const container = document.getElementById('modalFlavors');
    container.innerHTML = '';
    const keys = Object.keys(map || {});
    modalSelectedFlavor = keys.length ? keys[0] : 'PLAIN'; // default to first available

    keys.forEach((label, idx) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'size-option' + (idx===0 ? ' selected' : '');
        btn.dataset.flavor = label;
        btn.textContent = label;
        btn.onclick = function(){
            document.querySelectorAll('#modalFlavors .size-option').forEach(b=>b.classList.remove('selected'));
            this.classList.add('selected');
            modalSelectedFlavor = this.dataset.flavor;
            // swap image according to flavor (null => use default item image)
            const mapped = (map && map[modalSelectedFlavor]) ? map[modalSelectedFlavor] : null;
            const imgEl = document.getElementById('modalImg');
            if (imgEl) imgEl.src = mapped ? mapped : (modalItem.img || '');
            const altImg = document.getElementById('itemImage');
            if (altImg) altImg.src = mapped ? mapped : (modalItem.img || '');
            updateModalPrice();
        };
        container.appendChild(btn);
    });
}

// Modified renderAddonsForModal: include Honey Butter for Fries
function renderAddonsForModal(item) {
    const addonsContainer = document.getElementById('modalAddons');
    addonsContainer.innerHTML = '';

    // Get category name safely
    const categoryName = (
        item.category_name ||
        item.category ||
        item.Name ||
        ''
    ).toString().trim().toUpperCase();

    const itemName = (item.name || '').toString().trim().toUpperCase();

    let applicableAddons = [];

    if (SPECIAL_ADDON_CATEGORIES.includes(categoryName)) {
        applicableAddons = SPECIAL_ADDONS.slice();
    } else if (ADDON_CATEGORIES.includes(categoryName)) {
        applicableAddons = ADDONS.slice();
    }
    // If this is the Quesadillas category, append Extra Garlic Sauce (₱20)
    if (categoryName === 'QUESADILLAS') {
        applicableAddons.push({id:'extra_garlic_sauce', label:'Extra Garlic Sauce', price:20});
    }

    if (applicableAddons.length === 0) {
        addonsContainer.innerHTML = `<div style="font-size:14px;color:#7f9a8f">No add-ons available for this category.</div>`;
        return;
    }

    applicableAddons.forEach(a => {
        const div = document.createElement('div');
        div.className = 'addon-chip';
        div.dataset.id = a.id;
        div.dataset.price = a.price;
        div.innerHTML = `${a.label} <span class="chip-price">₱${a.price}</span>`;
        div.onclick = function() {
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
    });
}

// NEW helper: find addon by id across known addon lists (including dynamic honey_butter)
function findAddonById(aid){
    const id = (aid || '').toString();
    let addon = ADDONS.find(x => x.id === id) || SPECIAL_ADDONS.find(x => x.id === id);
    if(!addon){
        // handle dynamically added addons (Honey Butter, Extra Garlic Sauce)
        if(id === 'honey_butter'){
            addon = { id: 'honey_butter', label: 'Honey Butter', price: 5 };
        } else if (id === 'extra_garlic_sauce'){
            addon = { id: 'extra_garlic_sauce', label: 'Extra Garlic Sauce', price: 20 };
        }
    }
    return addon || null;
}

function changeModalQty(val){ modalQtyVal=Math.max(1,modalQtyVal+val); document.getElementById('modalQty').textContent=modalQtyVal; updateModalPrice(); }

/* REPLACED: updateModalPrice now uses findAddonById so Honey Butter (and any future dynamic addons) are included */
function updateModalPrice(){
    let price = 0;

    // Exclude FRIES from the generic food branch so FRIES uses selected size if present
    const itemNameUpper = (modalItem && modalItem.name) ? modalItem.name.toString().toUpperCase() : '';
    const isGenericFoodNoSize = (modalItem.category_type?.toLowerCase() === 'food')
                                && itemNameUpper !== 'CHEESE STICKS'
                                && itemNameUpper !== 'HASH BROWN'
                                && itemNameUpper !== 'FRIES';

    // FOOD (except Cheese Sticks, Hash Brown, Fries which have explicit size handling) = direct price (walang size button)
    if (isGenericFoodNoSize) {
        price = modalItem.regular || modalItem.large || modalItem.price || 0;
    }
    // DRINKS or SPECIAL ITEMS or FRIES = from selected button
    else {
        const sizeBtn = document.querySelector('#modalSizes .size-option.selected');
        if (sizeBtn) price = parseFloat(sizeBtn.dataset.price || 0);
        else {
            // fallback for items without visible buttons
            price = modalItem.regular || modalItem.large || modalItem.price || 0;
        }
    }

    // add-ons, flavors, etc.
    if (modalSelectedFlavor === 'HONEY BUTTER') price += 5;
    modalSelectedAddons.forEach(aid => {
        const addon = findAddonById(aid);
        if (addon) price += parseFloat(addon.price || 0);
    });

    price = price * modalQtyVal;
    document.getElementById('modalPrice').textContent = '₱' + price.toFixed(2);
}

function closeItemModal(){ 
    document.getElementById('itemModal').style.display='none';
    document.getElementById('itemModal').setAttribute('aria-hidden', 'true');
}

function addModalItemToCart(){
    if(!modalItem) return;

    // === HINDI PWEDENG WALANG SIZE SA CHEESE STICKS O HASH BROWN ===
    if (
        (modalItem.name === 'Cheese Sticks' || modalItem.name === 'Hash Brown') &&
        !modalSelectedSize
    ) {
        alert('Pumili muna ng quantity bago i-add sa cart!');
        return;
    }

    const catName = (modalItem.category_name || '').toUpperCase();
    const showTempOptions = SPECIAL_ADDON_CATEGORIES.includes(catName);
    if (showTempOptions && !modalSelectedTemp) {
        alert('Please select a temperature (Iced or Hot).');
        return;
    }

    const subtotalText = document.getElementById('modalPrice').textContent.replace('₱','').trim();
    const subtotal = parseFloat(subtotalText) || 0;
    const qtyToAdd = modalQtyVal || 1;
    const unit_price = qtyToAdd > 0 ? (subtotal / qtyToAdd) : 0;

    // Build the unique key (same logic as before)
    const tempKey = modalSelectedTemp ? '_' + modalSelectedTemp : '';
    const addonsKey = [...modalSelectedAddons].sort().join('_');
    const flavorKey = modalSelectedFlavor ? '_' + modalSelectedFlavor.replace(/\s+/g,'') : '';
    const key = modalItem.id + '_' + (modalSelectedSize||'S') + tempKey + flavorKey + '_' + addonsKey;

    // CHECK IF EXACT SAME ITEM ALREADY EXISTS → INCREMENT QTY!
    if (cart[key]) {
        cart[key].qty += qtyToAdd;
        cart[key].price = parseFloat((cart[key].unit_price * cart[key].qty).toFixed(2));
    } else {
        // If not exists → create new entry (include category info for correct rendering)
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
            // NEW: include category metadata so renderCart knows how to format
            category_name: modalItem.category_name || null,
            category_type: modalItem.category_type || null
        };
    }

    saveCart();
    closeItemModal();
    renderCart();
}

// Update cart description to include flavor


function toggleCart() {
    const panel = document.getElementById('cartPanel');
    if (panel.style.display === 'flex') {
        panel.style.display = 'none';
    } else {
        panel.style.display = 'flex';
    }
}

// ✅ Hide "Walk-in / Delivery" screen after user chooses one
function chooseOrderMode(mode) {
  const entryScreen = document.getElementById("entry-screen");
  if (entryScreen) entryScreen.style.display = "none";

  // Save user’s choice so it doesn’t pop up again
  sessionStorage.setItem("orderMode", mode);

  // (Optional) You can store it in a hidden input if PHP needs it
  const modeInput = document.getElementById("orderModeInput");
  if (modeInput) modeInput.value = mode;
}

// ✅ When page loads, check if user already picked or if reset is requested
window.addEventListener("load", function () {
  const entryScreen = document.getElementById("entry-screen");
  const savedMode = sessionStorage.getItem("orderMode");
  const urlParams = new URLSearchParams(window.location.search);
  const isReset = urlParams.get('reset') === '1';

  if (savedMode && entryScreen && !isReset) {
    entryScreen.style.display = "none";
  } else if (entryScreen && isReset) {
    entryScreen.style.display = "flex";
    // Clear saved mode on reset
    sessionStorage.removeItem("orderMode");
  }});
// NEW: Checkout → Show Payment Options or Checkout Modal
document.getElementById('checkoutBtn').addEventListener('click', function(){
    if(Object.keys(cart).length === 0){
        alert('Your cart is empty. Add items before checkout.');
        return;
    }
    if(!ORDER_MODE){
        alert('Please choose an order mode first.');
        openEntryScreen();
        return;
    }

    document.getElementById('cartPanel').style.display = 'none';
    if (ORDER_MODE === 'delivery') {
        populateCheckoutModal();
        document.getElementById('checkoutModal').style.display = 'flex';
    } else {
        document.getElementById('paymentModal').style.display = 'flex';
    }
});

// Populate checkout modal
function populateCheckoutModal() {
    const checkoutItems = document.getElementById('checkoutItems');
    const checkoutTotal = document.getElementById('checkoutTotal');
    const deliveryFeeEl = document.getElementById('deliveryFee');
    checkoutItems.innerHTML = '';
    let total = 0;
    Object.values(cart).forEach(item => {
        // Build description similar to renderCart
        const itemName = (item.name || '').toString().toUpperCase();
        const catName = (item.category_name || '').toString().toUpperCase();
        const catType = (item.category_type || '').toString().toLowerCase();

        let sizeLabel = '';
        if (catName === 'SNACKS' && itemName === 'FRIES') {
            if (item.size === 'L') sizeLabel = '(Large)';
            else if (item.size === 'R') sizeLabel = '(Regular)';
            else if (item.size === 'S') sizeLabel = '(Single)';
        } else if (itemName === 'CHEESE STICKS') {
            if (item.size) sizeLabel = ' (' + item.size + 'pcs)';
        } else if (itemName === 'HASH BROWN') {
            if (item.size) sizeLabel = ' (' + item.size + 'pcs)';
        } else {
            if (item.size === 'L') sizeLabel = ' (Large)';
            else if (item.size === 'R') sizeLabel = ' (Regular)';
            else if (item.size === 'S') sizeLabel = ' (Single)';
            if (catType === 'food' && itemName !== 'CHEESE STICKS' && itemName !== 'HASH BROWN' && itemName !== 'FRIES') {
                sizeLabel = '';
            }
        }

        const tempLabel = item.temp ? ` [${item.temp}]` : '';
        const flavorLabel = item.flavor ? ` - ${item.flavor}` : '';
        const addonNames = (item.addon_names || []).join(', ');
        const addonsText = addonNames ? ' + ' + addonNames : '';

        const nameWithSize = (catName === 'SNACKS' && itemName === 'FRIES') ? (item.name + sizeLabel) : (item.name + sizeLabel);
        const descText = `${item.qty} × ${nameWithSize}${flavorLabel}${tempLabel}${addonsText}`;

        const itemDiv = document.createElement('div');
        itemDiv.className = 'checkout-line';
        itemDiv.innerHTML = `<div><strong>${descText}</strong></div><div>₱${item.price.toFixed(2)}</div>`;
        checkoutItems.appendChild(itemDiv);
        total += item.price;
    });

    // Delivery fee
    const deliveryUser = JSON.parse(sessionStorage.getItem('delivery_user') || 'null');
    let deliveryFee = 0;
    if (deliveryUser && deliveryUser.address) {
        const deliveryFees = {
            "Acle, Tuy, Batangas": 30.00,
            "Bayudbud, Tuy, Batangas": 35.00,
            "Bolboc, Tuy, Batangas": 35.00,
            "Dalima, Tuy, Batangas": 35.00,
            "Dao, Tuy, Batangas": 35.00,
            "Guinhawa, Tuy, Batangas": 30.00,
            "Lumbangan, Tuy, Batangas": 25.00,
            "Luntal, Tuy, Batangas": 25.00,
            "Magahis, Tuy, Batangas": 30.00,
            "Malibu, Tuy, Batangas": 30.00,
            "Mataywanac, Tuy, Batangas": 25.00,
            "Palincaro, Tuy, Batangas": 30.00,
            "Sitio Luna, Poblacion, Tuy, Batangas": 20.00,
            "Sitio Burgos, Poblacion, Tuy, Batangas": 20.00,
            "Sitio Rizal, Poblacion, Tuy, Batangas": 20.00,
            "Sitio Rillo, Poblacion, Tuy, Batangas": 20.00,
            "Putol, Tuy, Batangas": 30.00,
            "Sabang, Tuy, Batangas": 30.00,
            "San Jose, Tuy, Batangas": 30.00,
            "Sitio Putic, San Jose, Tuy, Batangas": 35.00,
            "Talon, Tuy, Batangas": 35.00,
            "Toong, Tuy, Batangas": 30.00,
            "Tuyon-tuyon, Tuy, Batangas": 25.00
        };
        deliveryFee = deliveryFees[deliveryUser.address] || 0;
    }
    deliveryFeeEl.textContent = deliveryFee.toFixed(2);
    total += deliveryFee;

    checkoutTotal.textContent = total.toFixed(2);

    // Pre-fill customer details if delivery user
    const form = document.getElementById('customerDetailsForm');
    if (deliveryUser) {
        form.fullname.value = deliveryUser.name || '';
        form.email.value = deliveryUser.email || '';
        form.contact.value = deliveryUser.contact || '';
        form.address.value = deliveryUser.address || '';
    }
}

// Handle customer details form submit
document.addEventListener('DOMContentLoaded', function() {
    document.getElementById('customerDetailsForm').addEventListener('submit', function(e) {
        e.preventDefault();
        const formData = new FormData(e.target);
        const customer = {
            fullname: formData.get('fullname'),
            email: formData.get('email'),
            contact: formData.get('contact'),
            address: formData.get('address'),
            notes: formData.get('notes'),
            payment: formData.get('payment')
        };
        // Validate
        if (!customer.fullname || !customer.email || !customer.contact || !customer.address || !customer.payment) {
            alert('Please fill all required fields.');
            return;
        }
    // Calculate delivery fee
    let deliveryFee = 0;
    const deliveryUser = JSON.parse(sessionStorage.getItem('delivery_user') || 'null');
    if (deliveryUser && deliveryUser.address) {
        const deliveryFees = {
            "Acle, Tuy, Batangas": 30.00,
            "Bayudbud, Tuy, Batangas": 35.00,
            "Bolboc, Tuy, Batangas": 35.00,
            "Dalima, Tuy, Batangas": 35.00,
            "Dao, Tuy, Batangas": 35.00,
            "Guinhawa, Tuy, Batangas": 30.00,
            "Lumbangan, Tuy, Batangas": 25.00,
            "Luntal, Tuy, Batangas": 25.00,
            "Magahis, Tuy, Batangas": 30.00,
            "Malibu, Tuy, Batangas": 30.00,
            "Mataywanac, Tuy, Batangas": 25.00,
            "Palincaro, Tuy, Batangas": 30.00,
            "Sitio Luna, Poblacion, Tuy, Batangas": 20.00,
            "Sitio Burgos, Poblacion, Tuy, Batangas": 20.00,
            "Sitio Rizal, Poblacion, Tuy, Batangas": 20.00,
            "Sitio Rillo, Poblacion, Tuy, Batangas": 20.00,
            "Putol, Tuy, Batangas": 30.00,
            "Sabang, Tuy, Batangas": 30.00,
            "San Jose, Tuy, Batangas": 30.00,
            "Sitio Putic, San Jose, Tuy, Batangas": 35.00,
            "Talon, Tuy, Batangas": 35.00,
            "Toong, Tuy, Batangas": 30.00,
            "Tuyon-tuyon, Tuy, Batangas": 25.00
        };
        deliveryFee = deliveryFees[deliveryUser.address] || 0;
    }
    // Save order — wait for server confirmation before clearing cart
    document.getElementById('checkoutModal').style.display = 'none';
    finalOrderNumber = generateOrderNumber();
    document.getElementById('finalOrderNumber').textContent = finalOrderNumber;

    saveOrderToServer(finalOrderNumber, customer.payment, customer, deliveryFee)
        .then(() => {
            // Clear cart after successful save
            clearCartAfterOrder();

            const thankYou = document.getElementById('thankYouScreen');
            setupThankYouButtons(); // Setup buttons based on order mode
            thankYou.style.display = 'flex';

            requestAnimationFrame(() => {
                requestAnimationFrame(() => {
                    playCelebrationConfetti();
                });
            });
        })
        .catch(err => {
            console.error('Save failed:', err);
            alert('Failed to place delivery order. Please try again.');
        });
});
});

// Handle profile form submission
document.addEventListener('DOMContentLoaded', function() {
    const profileForm = document.getElementById('profileForm');
    if (profileForm) {
        profileForm.addEventListener('submit', function(e) {
            e.preventDefault();
            
            if (!deliveryUser || !deliveryUser.id) {
                alert('You must be logged in to update your profile.');
                return;
            }
            
            const form = e.target;
            const data = {
                action: 'update_user_details',
                user_id: deliveryUser.id,
                fullname: form.fullname.value.trim(),
                email: form.email.value.trim(),
                contact: form.contact.value.trim(),
                address: form.address.value.trim()
            };

            fetch('customer_menu.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(data)
            })
            .then(r => {
                if (!r.ok) throw new Error(`HTTP ${r.status}`);
                return r.json();
            })
            .then(res => {
                if (res.success) {
                    // Update local user data
                    deliveryUser.name = data.fullname;
                    deliveryUser.email = data.email;
                    deliveryUser.contact = data.contact;
                    deliveryUser.address = data.address;
                    sessionStorage.setItem('delivery_user', JSON.stringify(deliveryUser));
                    alert('Your details have been updated successfully!');
                    document.getElementById('profileModal').style.display = 'none';
                } else {
                    alert('Update failed: ' + (res.error || 'Unknown error'));
                }
            })
            .catch(err => {
                console.error('Update failed:', err);
                alert('Network error. Try again.');
            });
        });
    }
});

// Initialize event listeners when DOM is ready
document.addEventListener('DOMContentLoaded', function() {
    // close checkout modal with ESC or background click
    document.addEventListener('keydown', (e) => { 
        if(e.key === 'Escape'){ 
            document.getElementById('checkoutModal').style.display = 'none';
            document.getElementById('profileModal').style.display = 'none';
            closeItemModal();
        }
    });
    
    const checkoutModal = document.getElementById('checkoutModal');
    if (checkoutModal) {
        checkoutModal.addEventListener('click', function(ev){
            if(ev.target === this) this.style.display = 'none';
        });
    }

    // close modal with ESC or background click
    const itemModal = document.getElementById('itemModal');
    if (itemModal) {
        itemModal.addEventListener('click', function(ev){
            if(ev.target === this) closeItemModal();
        });
    }
});

function openProfile() {
    if (!deliveryUser) return;
    document.querySelector('#profileForm [name="fullname"]').value = deliveryUser.name || '';
    document.querySelector('#profileForm [name="email"]').value = deliveryUser.email || '';
    document.querySelector('#profileForm [name="contact"]').value = deliveryUser.contact || '';
    document.querySelector('#profileForm [name="address"]').value = deliveryUser.address || '';
    
    // Default to details tab
    switchProfileTab('details');
    
    document.getElementById('profileModal').style.display = 'flex';
}

function switchProfileTab(tab) {
    const ordersTab = document.getElementById('ordersTab');
    const historyTab = document.getElementById('historyTab');
    const detailsTab = document.getElementById('detailsTab');
    const ordersContent = document.getElementById('ordersTabContent');
    const historyContent = document.getElementById('historyTabContent');
    const detailsContent = document.getElementById('detailsTabContent');
    
    // Reset all tabs to inactive style
    ordersTab.style.background = '#e1efe3';
    ordersTab.style.color = '#2d6a4f';
    historyTab.style.background = '#e1efe3';
    historyTab.style.color = '#2d6a4f';
    detailsTab.style.background = '#e1efe3';
    detailsTab.style.color = '#2d6a4f';
    
    // Hide all content
    ordersContent.style.display = 'none';
    historyContent.style.display = 'none';
    detailsContent.style.display = 'none';
    
    // Show selected tab and content
    if (tab === 'orders') {
        ordersTab.style.background = '#2d6a4f';
        ordersTab.style.color = 'white';
        ordersContent.style.display = 'block';
        loadActiveOrders();
    } else if (tab === 'history') {
        historyTab.style.background = '#2d6a4f';
        historyTab.style.color = 'white';
        historyContent.style.display = 'block';
        loadOrderHistory();
    } else if (tab === 'details') {
        detailsTab.style.background = '#2d6a4f';
        detailsTab.style.color = 'white';
        detailsContent.style.display = 'block';
    }
}

function loadActiveOrders() {
    console.log('loadActiveOrders called, deliveryUser:', deliveryUser);
    
    if (!deliveryUser) {
        document.getElementById('activeOrdersContainer').innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Active Orders</h3><p>Please log in to view active orders.</p>';
        return;
    }
    
    if (!deliveryUser.email) {
        document.getElementById('activeOrdersContainer').innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Active Orders</h3><p>Email not found in user data.</p>';
        return;
    }
    
    document.getElementById('activeOrdersContainer').innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Active Orders</h3><p>Loading active orders...</p>';
    
    console.log('Fetching active orders for email:', deliveryUser.email);
    
    fetch('customer_menu.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'get_active_orders',
            email: deliveryUser.email
        })
    })
    .then(response => {
        console.log('Response status:', response.status);
        return response.json();
    })
    .then(data => {
        console.log('Response data:', data);
        const container = document.getElementById('activeOrdersContainer');
        if (data.success && data.orders.length > 0) {
            const ordersHtml = data.orders.map(order => `
                <div class="order-item mb-3 p-3 border rounded">
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div>
                            <h6>${order.order_number}</h6>
                            <p class="mb-1">${new Date(order.timestamp).toLocaleString()}</p>
                            <p class="mb-1">Total: ₱${order.total}</p>
                            ${order.estimated_delivery_time ? `<p class="mb-1 text-info">Estimated Delivery: ${order.estimated_delivery_time}</p>` : ''}
                            ${order.rider ? `<p class="mb-1 text-primary"><i class="fas fa-motorcycle me-1"></i>Rider: ${order.rider.name} (${order.rider.contact})</p>` : ''}
                        </div>
                        <span class="badge bg-${getStatusColor(order.status)}">${order.status.replace('_', ' ')}</span>
                    </div>
                    ${order.status === 'delivered' ? `
                        <div class="thank-you-message mb-3 p-3 bg-success bg-opacity-10 border border-success rounded">
                            <div class="d-flex align-items-center mb-2">
                                <i class="fas fa-check-circle text-success me-2 fs-5"></i>
                                <h6 class="text-success mb-0">Order Delivered Successfully!</h6>
                            </div>
                            <p class="text-success mb-2">Thank you for choosing our cafe! We hope you enjoyed your meal.</p>
                            <small class="text-muted">Delivered on ${new Date(order.timestamp).toLocaleDateString()}</small>
                        </div>
                        ${order.reviewed ? `
                            <div class="existing-review mb-3 p-3 border rounded bg-white">
                                <h6 class="mb-2">Your review</h6>
                                <div class="star-display mb-2">
                                    ${Array.from({length:5}).map((_,i)=> i < (order.customer_rating||0) ? '<span style="color:#ffc107">★</span>' : '<span style="color:#ddd">★</span>').join('')}
                                </div>
                                ${order.customer_review ? '<p class="mb-0">' + escapeHtml(order.customer_review) + '</p>' : '<p class="mb-0 text-muted">No comment provided.</p>'}
                            </div>
                        ` : `
                            <div class="rating-section mb-3 p-3 border rounded bg-light">
                                <h6 class="mb-3">Rate Your Experience</h6>
                                <div class="star-rating mb-3" data-order-id="${order.order_number}">
                                    <span class="star" data-rating="1">★</span>
                                    <span class="star" data-rating="2">★</span>
                                    <span class="star" data-rating="3">★</span>
                                    <span class="star" data-rating="4">★</span>
                                    <span class="star" data-rating="5">★</span>
                                </div>
                                <textarea class="form-control mb-2" id="review-${order.order_number}" placeholder="Share your experience (optional)" rows="3"></textarea>
                                <button class="btn btn-primary btn-sm" onclick="submitReview('${order.order_number}', '${order.rider ? order.rider.name : ''}')">
                                    <i class="fas fa-paper-plane me-1"></i>Submit Review
                                </button>
                                <div id="review-status-${order.order_number}" class="mt-2"></div>
                            </div>
                        `}
                    ` : ''}
                    <div class="order-timeline">
                        ${renderOrderTimeline(order.status)}
                    </div>
                </div>
            `).join('');
            container.innerHTML = `<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Active Orders</h3>${ordersHtml}`;
        } else {
            container.innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Active Orders</h3><p>No active orders found.</p>';
        }
    })
    .catch(error => {
        console.error('Error loading active orders:', error);
        document.getElementById('activeOrdersContainer').innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Active Orders</h3><p>Error loading active orders.</p>';
    });
}

function loadOrderHistory() {
    console.log('loadOrderHistory called, deliveryUser:', deliveryUser);
    
    if (!deliveryUser) {
        document.getElementById('orderHistoryContainer').innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Order History</h3><p>Please log in to view order history.</p>';
        return;
    }
    
    if (!deliveryUser.email) {
        document.getElementById('orderHistoryContainer').innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Order History</h3><p>Email not found in user data.</p>';
        return;
    }
    
    document.getElementById('orderHistoryContainer').innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Order History</h3><p>Loading order history...</p>';
    
    console.log('Fetching order history for email:', deliveryUser.email);
    
    fetch('customer_menu.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'get_delivered_orders',
            email: deliveryUser.email
        })
    })
    .then(response => {
        console.log('Response status:', response.status);
        return response.json();
    })
    .then(data => {
        console.log('Response data:', data);
        const container = document.getElementById('orderHistoryContainer');
        if (data.success && data.orders.length > 0) {
            const ordersHtml = data.orders.map(order => `
                <div class="order-item mb-3 p-3 border rounded">
                    <div class="d-flex justify-content-between align-items-start mb-3">
                        <div>
                            <h6>${order.order_number}</h6>
                            <p class="mb-1">${new Date(order.timestamp).toLocaleString()}</p>
                            <p class="mb-1">Total: ₱${order.total}</p>
                            ${order.estimated_delivery_time ? `<p class="mb-1 text-info">Estimated Delivery: ${order.estimated_delivery_time}</p>` : ''}
                            ${order.rider ? `<p class="mb-1 text-primary"><i class="fas fa-motorcycle me-1"></i>Rider: ${order.rider.name} (${order.rider.contact})</p>` : ''}
                        </div>
                        <span class="badge bg-${getStatusColor(order.status)}">${order.status}</span>
                    </div>
                    ${order.status === 'delivered' ? `
                        <div class="thank-you-message mb-3 p-3 bg-success bg-opacity-10 border border-success rounded">
                            <div class="d-flex align-items-center mb-2">
                                <i class="fas fa-check-circle text-success me-2 fs-5"></i>
                                <h6 class="text-success mb-0">Order Delivered Successfully!</h6>
                            </div>
                            <p class="text-success mb-2">Thank you for choosing our cafe! We hope you enjoyed your meal.</p>
                            <small class="text-muted">Delivered on ${new Date(order.timestamp).toLocaleDateString()}</small>
                        </div>
                        ${order.reviewed || (order.customer_rating && order.customer_rating > 0) || (order.customer_review && order.customer_review.length > 0) ? `
                            <div class="existing-review mb-3 p-3 border rounded bg-white">
                                <h6 class="mb-2">Your review</h6>
                                <div class="star-display mb-2">
                                    ${Array.from({length:5}).map((_,i)=> i < (order.customer_rating||0) ? '<span style="color:#ffc107">★</span>' : '<span style="color:#ddd">★</span>').join('')}
                                </div>
                                ${order.customer_review ? '<p class="mb-0">' + escapeHtml(order.customer_review) + '</p>' : '<p class="mb-0 text-muted">No comment provided.</p>'}
                            </div>
                        ` : `
                            <div class="rating-section mb-3 p-3 border rounded bg-light">
                                <h6 class="mb-3">Rate Your Experience</h6>
                                <div class="star-rating mb-3" data-order-id="${order.order_number}">
                                    <span class="star" data-rating="1">★</span>
                                    <span class="star" data-rating="2">★</span>
                                    <span class="star" data-rating="3">★</span>
                                    <span class="star" data-rating="4">★</span>
                                    <span class="star" data-rating="5">★</span>
                                </div>
                                <textarea class="form-control mb-2" id="review-${order.order_number}" placeholder="Share your experience (optional)" rows="3"></textarea>
                                <button class="btn btn-primary btn-sm" onclick="submitReview('${order.order_number}', '${order.rider ? order.rider.name : ''}')">
                                    <i class="fas fa-paper-plane me-1"></i>Submit Review
                                </button>
                                <div id="review-status-${order.order_number}" class="mt-2"></div>
                            </div>
                        `}
                    ` : ''}
                    <div class="order-timeline">
                        ${renderOrderTimeline(order.status)}
                    </div>
                </div>
            `).join('');
            container.innerHTML = `<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Order History</h3>${ordersHtml}`;
        } else {
            container.innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Order History</h3><p>No orders found.</p>';
        }
    })
    .catch(error => {
        console.error('Error loading order history:', error);
        document.getElementById('orderHistoryContainer').innerHTML = '<h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Order History</h3><p>Error loading order history.</p>';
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

function escapeHtml(str) {
    if (!str) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function renderOrderTimeline(currentStatus) {
    const steps = [
        { key: 'pending', label: 'Pending', icon: '⏳' },
        { key: 'processing', label: 'Processing', icon: '👨‍🍳' },
        { key: 'out_for_delivery', label: 'Out for Delivery', icon: '🚚' },
        { key: 'delivered', label: 'Delivered', icon: '✅' }
    ];
    
    const statusOrder = ['pending', 'processing', 'out_for_delivery', 'delivered'];
    const currentIndex = statusOrder.indexOf(currentStatus);
    
    return `
        <div class="timeline-container" style="position: relative; display: flex; justify-content: space-between; align-items: center; margin-top: 15px; padding: 20px 10px 10px;">
            <div class="timeline-line" style="position: absolute; top: 30px; left: 50px; right: 50px; height: 2px; background: #e1efe3; z-index: 1;"></div>
            ${steps.map((step, index) => {
                const isCompleted = index < currentIndex;
                const isCurrent = index === currentIndex;
                const isUpcoming = index > currentIndex;
                
                let stepClass = 'timeline-step';
                let stepColor = '#e1efe3';
                let textColor = '#557a66';
                let iconColor = '#557a66';
                
                if (isCompleted) {
                    stepClass += ' completed';
                    stepColor = '#2d6a4f';
                    textColor = '#2d6a4f';
                    iconColor = '#2d6a4f';
                } else if (isCurrent) {
                    stepClass += ' current';
                    stepColor = '#74c69d';
                    textColor = '#2d6a4f';
                    iconColor = '#2d6a4f';
                } else {
                    stepClass += ' upcoming';
                    stepColor = '#f8fcf9';
                    textColor = '#999';
                    iconColor = '#ccc';
                }
                
                return `
                    <div class="${stepClass}" style="display: flex; flex-direction: column; align-items: center; flex: 1; z-index: 2; position: relative;">
                        <div class="timeline-circle" style="width: 40px; height: 40px; border-radius: 50%; background: ${stepColor}; display: flex; align-items: center; justify-content: center; margin-bottom: 8px; border: 2px solid ${isCurrent ? '#2d6a4f' : 'transparent'}; box-shadow: ${isCurrent ? '0 0 10px rgba(45,106,79,0.3)' : 'none'};">
                            <span style="font-size: 16px; color: ${iconColor};">${step.icon}</span>
                        </div>
                        <div class="timeline-label" style="font-size: 12px; text-align: center; color: ${textColor}; font-weight: ${isCurrent ? '600' : '400'};">
                            ${step.label}
                        </div>
                    </div>
                `;
            }).join('')}
        </div>
    `;
}

// Star rating functionality
document.addEventListener('DOMContentLoaded', function() {
    // Handle star rating clicks
    document.addEventListener('click', function(e) {
        if (e.target.classList.contains('star')) {
            const rating = parseInt(e.target.dataset.rating);
            const starRating = e.target.parentElement;
            const orderId = starRating.dataset.orderId;
            
            // Update visual rating
            updateStarRating(starRating, rating);
            
            // Store rating for submission
            starRating.dataset.selectedRating = rating;
        }
    });
});

function updateStarRating(starContainer, rating) {
    const stars = starContainer.querySelectorAll('.star');
    stars.forEach((star, index) => {
        if (index < rating) {
            star.classList.add('selected');
            star.style.color = '#ffc107';
        } else {
            star.classList.remove('selected');
            star.style.color = '#ddd';
        }
    });
}

function submitReview(orderId, riderName) {
    const starRating = document.querySelector(`[data-order-id="${orderId}"]`);
    const selectedRating = starRating ? starRating.dataset.selectedRating : null;
    const reviewText = document.getElementById(`review-${orderId}`).value.trim();
    const statusDiv = document.getElementById(`review-status-${orderId}`);
    
    if (!selectedRating || selectedRating < 1 || selectedRating > 5) {
        statusDiv.innerHTML = '<div class="alert alert-warning py-2">Please select a star rating.</div>';
        return;
    }
    
    // Disable button during submission
    const submitBtn = statusDiv.previousElementSibling;
    submitBtn.disabled = true;
    submitBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-1"></i>Submitting...';
    
    // Submit review
    fetch('customer_menu.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            action: 'submit_review',
            order_id: orderId,
            star_rating: parseInt(selectedRating),
            review_text: reviewText,
            rider_name: riderName
        })
    })
    .then(async response => {
        const text = await response.text();
        console.log('submit_review response status:', response.status, 'body:', text);
        try {
            return JSON.parse(text);
        } catch (e) {
            return { success: false, error: 'Server error: ' + text };
        }
    })
    .then(data => {
        if (data.success) {
            statusDiv.innerHTML = '<div class="alert alert-success py-2">Thank you for your review!</div>';
            // Hide the rating section after successful submission
            const ratingSection = statusDiv.closest('.rating-section');
            setTimeout(() => {
                ratingSection.style.display = 'none';
            }, 2000);
        } else {
            statusDiv.innerHTML = `<div class="alert alert-danger py-2">${data.error || 'Failed to submit review'}</div>`;
            submitBtn.disabled = false;
            submitBtn.innerHTML = '<i class="fas fa-paper-plane me-1"></i>Submit Review';
        }
    })
    .catch(err => {
        console.error('Review submission failed:', err);
        statusDiv.innerHTML = '<div class="alert alert-danger py-2">Network error. Please try again.</div>';
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<i class="fas fa-paper-plane me-1"></i>Submit Review';
    });
}

function renderFlavorsForEdit(mapping) {
    const container = document.getElementById('editModalFlavors');
    container.innerHTML = '';
    // mapping may be per-item (PLATTERS_FLAVORS) or flat (FRIES_FLAVORS)
    let map = mapping || FRIES_FLAVORS;
    if (mapping && typeof mapping === 'object') {
        const name = modalItem && modalItem.name ? modalItem.name.toString().trim() : '';
        if (mapping[name]) map = mapping[name];
        else if (mapping['DEFAULT']) map = mapping['DEFAULT'];
    }
    const keys = Object.keys(map || {});
    keys.forEach(label => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'size-option' + (editFlavor === label ? ' selected' : '');
        btn.textContent = label;
        btn.onclick = () => {
            container.querySelectorAll('.size-option').forEach(b => b.classList.remove('selected'));
            btn.classList.add('selected');
            editFlavor = label;
            const img = (map && map[label]) ? map[label] : (modalItem ? modalItem.img : '');
            document.getElementById('editModalImg').src = img || '';
            updateEditPrice();
        };
        container.appendChild(btn);
    });
}

function renderAddonsForEdit(item) {
    const container = document.getElementById('editModalAddons');
    container.innerHTML = '';
    const catName = (item.category_name || '').toUpperCase();
    let addons = [];
    if (SPECIAL_ADDON_CATEGORIES.includes(catName)) addons = SPECIAL_ADDONS;
    else if (ADDON_CATEGORIES.includes(catName)) addons = ADDONS;
    if (catName === 'QUESADILLAS') addons.push({id:'extra_garlic_sauce', label:'Extra Garlic Sauce', price:20});

    addons.forEach(a => {
        const div = document.createElement('div');
        div.className = 'addon-chip' + (editAddons.has(a.id) ? ' selected' : '');
        div.dataset.id = a.id;
        div.innerHTML = `${a.label} <span class="chip-price">₱${a.price}</span>`;
        div.onclick = () => {
            if (editAddons.has(a.id)) {
                editAddons.delete(a.id);
                div.classList.remove('selected');
            } else {
                editAddons.add(a.id);
                div.classList.add('selected');
            }
            updateEditPrice();
        };
        container.appendChild(div);
    });
}
</script>

<!-- Bootstrap 5 JS bundle -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js"></script>
<script>
// === GLOBAL: LAHAT NG MENU ITEMS (lahat ng category, once lang) ===
window.allMenuItems = window.allMenuItems || <?php
    // I-fetch LAHAT ng menu items (hindi lang sa current category)
    $allItemsQuery = $conn->query("
        SELECT mi.*, c.Name AS category_name, c.Type AS category_type 
        FROM MenuItem mi 
        LEFT JOIN Category c ON mi.CategoryID = c.CategoryID 
        ORDER BY mi.ItemID ASC
    ");
    
    $allJsItems = [];
    while ($row = $allItemsQuery->fetch_assoc()) {
        $imgFile = !empty($row['Image']) ? $row['Image'] : '';
        $imgPath = ($imgFile && file_exists($uploadsDir . $imgFile)) ? $uploadsWeb . $imgFile : null;
        
        $allJsItems[] = [
            'id' => (int)$row['ItemID'],
            'name' => $row['Name'],
            'img' => $imgPath,
            'price' => $row['Price'] !== null ? (float)$row['Price'] : null,
            'regular' => $row['RegularPrice'] !== null ? (float)$row['RegularPrice'] : null,
            'large' => $row['LargePrice'] !== null ? (float)$row['LargePrice'] : null,
            'category_type' => $row['category_type'] ?? '',
            'category_name' => $row['category_name'] ?? ''
        ];
    }
    echo json_encode($allJsItems, JSON_HEX_APOS | JSON_HEX_QUOT);
?>;

// Debug: makikita mo sa console kung may laman
console.log('All menu items loaded:', window.allMenuItems.length, 'items');

</script>
    <!-- MISTY GREEN PAYMENT MODAL -->
  <div id="paymentModal" class="modal-inline" style="display:none; background:rgba(0,0,0,0.7);">
    <div class="box" style="max-width:520px; background:#f8fcf9; border:2px solid #a8d5ba; border-radius:20px; box-shadow:0 20px 50px rgba(45,106,79,0.25);">
      <div style="text-align:center; padding:30px 20px 20px;">
        <h2 style="color:#2d6a4f; font-size:26px; margin:0 0 12px; font-weight:800;">
          How would you like to pay?
        </h2>
        <p style="color:#557a66; font-size:15px; margin:0 0 30px;">
          Choose your preferred payment method
        </p>
      </div>

      <div style="display:flex; gap:20px; justify-content:center; padding:0 30px 30px; flex-wrap:wrap;">
        <button onclick="choosePayment('cash')" 
                style="flex:1; min-width:180px; padding:22px 16px; background:#2d6a4f; color:white; border:none; border-radius:16px; font-size:18px; font-weight:800; cursor:pointer; box-shadow:0 10px 25px rgba(45,106,79,0.3); transition:all .2s;"
                onmouseover="this.style.background='#256b44'; this.style.transform='translateY(-4px)'"
                onmouseout="this.style.background='#2d6a4f'; this.style.transform='translateY(0)'">
          <span style="font-size:42px; display:block; margin-bottom:8px;">Cash</span>
          Pay at the counter
        </button>

        <button onclick="choosePayment('cashless')" 
                style="flex:1; min-width:180px; padding:22px 16px; background:#40916c; color:white; border:none; border-radius:16px; font-size:18px; font-weight:800; cursor:pointer; box-shadow:0 10px 25px rgba(64,145,108,0.3); transition:all .2s;"
                onmouseover="this.style.background='#30865a'; this.style.transform='translateY(-4px)'"
                onmouseout="this.style.background='#40916c'; this.style.transform='translateY(0)'">
          <span style="font-size:42px; display:block; margin-bottom:8px;">Cashless</span>
          Pay here. Skip the line!
        </button>
      </div>

      <div style="text-align:center; padding:0 30px 25px; color:#557a66; font-size:13px; line-height:1.5;">
        <strong>*Senior Citizen / PWD:</strong> Kindly proceed with cash payment then present your card at the counter.
      </div>
    </div>
  </div>

  <!-- CHECKOUT MODAL -->
  <div id="checkoutModal" class="modal-inline" style="display:none; background:rgba(0,0,0,0.7);">
    <div class="box" style="max-width:900px; background:#f8fcf9; border:2px solid #a8d5ba; border-radius:20px; box-shadow:0 20px 50px rgba(45,106,79,0.25);">
      <div style="text-align:center; padding:20px; position:relative;">
        <button onclick="document.getElementById('checkoutModal').style.display='none';" style="position:absolute; top:10px; right:20px; background:none; border:none; font-size:24px; color:#2d6a4f; cursor:pointer;">&times;</button>
        <h2 style="color:#2d6a4f; font-size:26px; margin:0; font-weight:800;">
          Checkout
        </h2>
      </div>
            <div class="row gx-3 gy-3 p-3">
                <!-- Order Summary -->
                <div class="col-12 col-md-6">
                    <div class="checkout-summary bg-white rounded-3 p-3 border" style="border-color:#e1efe3;">
                        <h3 class="h5 text-success mb-3" style="color:var(--accent);">Order Summary</h3>
                        <div id="checkoutItems" style="max-height:320px; overflow-y:auto; padding-right:6px;">
                            <!-- Items will be populated by JS -->
                        </div>
                        <div class="d-flex justify-content-between mt-3 pt-2 border-top" style="border-color:#e9f2ec!important;">
                            <div class="text-muted">Delivery Fee</div>
                            <div>₱<span id="deliveryFee">0.00</span></div>
                        </div>
                        <div class="d-flex justify-content-between align-items-center mt-3 pt-3 border-top" style="border-color:#e9f2ec!important;">
                            <div class="fw-bold">Total</div>
                            <div class="fs-5 fw-bold text-success">₱<span id="checkoutTotal">0.00</span></div>
                        </div>
                    </div>
                </div>
                <!-- Customer Details -->
                <div class="col-12 col-md-6">
                    <div class="checkout-customer bg-white rounded-3 p-3 border" style="border-color:#e1efe3;">
                        <h3 class="h5 text-success mb-3" style="color:var(--accent);">Customer Details</h3>
                        <form id="customerDetailsForm">
                            <div class="mb-3">
                                <label class="form-label fw-semibold text-success">Full Name</label>
                                <input type="text" name="fullname" required class="form-control form-control-lg" />
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-semibold text-success">Email</label>
                                <input type="email" name="email" required class="form-control form-control-lg" />
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-semibold text-success">Contact Number</label>
                                <input type="text" name="contact" required class="form-control form-control-lg" />
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-semibold text-success">Address</label>
                                <textarea name="address" required class="form-control" rows="3"></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-semibold text-success">Notes</label>
                                <textarea name="notes" class="form-control" rows="2"></textarea>
                            </div>
                            <div class="mb-3">
                                <label class="form-label fw-semibold text-success">Payment Method</label>
                                <select name="payment" required class="form-select form-select-lg">
                                    <option value="">Select Payment Method</option>
                                    <option value="cash_on_delivery">Cash on Delivery</option>
                                    <option value="gcash">Gcash</option>
                                </select>
                            </div>
                            <button type="submit" class="btn btn-success btn-lg w-100 fw-bold">Place Order</button>
                        </form>
                    </div>
                </div>
            </div>
    </div>
  </div>

  <!-- PROFILE MODAL -->
  <div id="profileModal" class="modal-inline" style="display:none; background:rgba(0,0,0,0.7);">
    <div class="box" style="max-width:600px; background:#f8fcf9; border:2px solid #a8d5ba; border-radius:20px; box-shadow:0 20px 50px rgba(45,106,79,0.25);">
      <div style="text-align:center; padding:20px; position:relative;">
        <button onclick="document.getElementById('profileModal').style.display='none';" style="position:absolute; top:10px; right:20px; background:none; border:none; font-size:24px; color:#2d6a4f; cursor:pointer;">&times;</button>
        <h2 style="color:#2d6a4f; font-size:26px; margin:0 0 20px; font-weight:800;">
          Profile
        </h2>
        <div style="display:flex; justify-content:center; gap:10px; margin-bottom:20px;">
          <button id="ordersTab" onclick="switchProfileTab('orders')" style="padding:10px 20px; background:#e1efe3; color:#2d6a4f; border:1px solid #a8d5ba; border-radius:8px; font-weight:600; cursor:pointer;">Orders</button>
          <button id="historyTab" onclick="switchProfileTab('history')" style="padding:10px 20px; background:#e1efe3; color:#2d6a4f; border:1px solid #a8d5ba; border-radius:8px; font-weight:600; cursor:pointer;">Order History</button>
          <button id="detailsTab" onclick="switchProfileTab('details')" style="padding:10px 20px; background:#2d6a4f; color:white; border:none; border-radius:8px; font-weight:600; cursor:pointer;">Customer Details</button>
        </div>
      </div>
      <div style="padding:0 20px 20px;">
        <div id="ordersTabContent" style="display:none;">
          <div id="activeOrdersContainer" style="background:#fff; border-radius:12px; padding:20px; border:1px solid #e1efe3; height:400px; overflow-y:auto;">
            <h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Active Orders</h3>
            <p style="color:#557a66;">Loading...</p>
          </div>
        </div>
        <div id="detailsTabContent" style="display:block;">
          <div style="background:#fff; border-radius:12px; padding:20px; border:1px solid #e1efe3; height:400px; overflow-y:auto;">
            <h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Edit Details</h3>
            <form id="profileForm">
              <div style="margin-bottom:12px;">
                <label style="display:block; font-weight:600; color:#2d6a4f;">Full Name</label>
                <input type="text" name="fullname" required style="width:100%; padding:8px; border:1px solid #a8d5ba; border-radius:8px;">
              </div>
              <div style="margin-bottom:12px;">
                <label style="display:block; font-weight:600; color:#2d6a4f;">Email</label>
                <input type="email" name="email" readonly style="width:100%; padding:8px; border:1px solid #a8d5ba; border-radius:8px; background:#f8fcf9; color:#666;">
              </div>
              <div style="margin-bottom:12px;">
                <label style="display:block; font-weight:600; color:#2d6a4f;">Contact Number</label>
                <input type="text" name="contact" required style="width:100%; padding:8px; border:1px solid #a8d5ba; border-radius:8px;">
              </div>
              <div style="margin-bottom:12px;">
                <label style="display:block; font-weight:600; color:#2d6a4f;">Address</label>
                <input type="text" name="address" list="profileAddresses" required style="width:100%; padding:8px; border:1px solid #a8d5ba; border-radius:8px;">
                <datalist id="profileAddresses">
                  <option value="Acle, Tuy, Batangas">
                  <option value="Bayudbud, Tuy, Batangas">
                  <option value="Bolboc, Tuy, Batangas">
                  <option value="Dalima, Tuy, Batangas">
                  <option value="Dao, Tuy, Batangas">
                  <option value="Guinhawa, Tuy, Batangas">
                  <option value="Lumbangan, Tuy, Batangas">
                  <option value="Luntal, Tuy, Batangas">
                  <option value="Magahis, Tuy, Batangas">
                  <option value="Malibu, Tuy, Batangas">
                  <option value="Mataywanac, Tuy, Batangas">
                  <option value="Palincaro, Tuy, Batangas">
                  <option value="Sitio Luna, Poblacion, Tuy, Batangas">
                  <option value="Sitio Burgos, Poblacion, Tuy, Batangas">
                  <option value="Sitio Rizal, Poblacion, Tuy, Batangas">
                  <option value="Sitio Rillo, Poblacion, Tuy, Batangas">
                  <option value="Putol, Tuy, Batangas">
                  <option value="Sabang, Tuy, Batangas">
                  <option value="San Jose, Tuy, Batangas">
                  <option value="Sitio Putic, San Jose, Tuy, Batangas">
                  <option value="Talon, Tuy, Batangas">
                  <option value="Toong, Tuy, Batangas">
                  <option value="Tuyon-tuyon, Tuy, Batangas">
                </datalist>
              </div>
              <button type="submit" style="width:100%; padding:12px; background:#2d6a4f; color:white; border:none; border-radius:8px; font-weight:600;">Update Details</button>
            </form>
          </div>
        </div>
        <div id="historyTabContent" style="display:none;">
          <div id="orderHistoryContainer" style="background:#fff; border-radius:12px; padding:20px; border:1px solid #e1efe3; height:400px; overflow-y:auto;">
            <h3 style="color:#2d6a4f; margin:0 0 16px; font-size:20px;">Order History</h3>
            <p style="color:#557a66;">Loading...</p>
          </div>
        </div>
      </div>
    </div>
  </div>

  <!-- MISTY GREEN THANK YOU SCREEN -->
    <style>
    /* Checkout modal small visual tweaks */
    .checkout-summary #checkoutItems .checkout-line { display:flex; justify-content:space-between; padding:8px 0; border-bottom:1px dashed #eef6f0; }
    .checkout-summary #checkoutItems .checkout-line:last-child { border-bottom:none; }
    .checkout-summary .fs-5 { font-size:1.05rem; }
    .checkout-customer .form-label { font-size:0.95rem; }
    @media (max-width:767px) {
        .box { max-width: 96% !important; }
        .checkout-summary, .checkout-customer { padding: 14px !important; }
        #checkoutModal .box { padding: 12px !important; }
    }
    /* Make checkout modal content scrollable while keeping header fixed */
    #checkoutModal .box { max-height: 85vh; display: flex; flex-direction: column; }
    #checkoutModal .box > .row { overflow-y: auto; flex: 1 1 auto; -webkit-overflow-scrolling: touch; }
    /* Ensure long checkout item lists wrap nicely */
    #checkoutModal .checkout-line { word-break: break-word; }
    </style>

    <div id="thankYouScreen" style="display:none; position:fixed; inset:0; background:linear-gradient(135deg, #2d6a4f, #1e5a3f); z-index:99999; justify-content:center; align-items:center; flex-direction:column; text-align:center; font-family:Arial, sans-serif; overflow:hidden;">

        <!-- Animated Background Circles -->
        <div class="ty-bg-circle large"></div>
        <div class="ty-bg-circle small"></div>

        <div class="thank-panel">
            <h1 class="ty-title">THANK YOU!</h1>

            <div class="order-card">
                <div class="order-label">Your Order Number</div>
                <div id="finalOrderNumber" class="order-number">090002</div>
            </div>

            <div id="thankYouButtons" class="thank-you-buttons">
                <!-- Buttons will be dynamically inserted here based on order mode -->
            </div>

            <p class="ty-subtext">Please proceed to the counter to complete your payment or wait for your order if delivery.</p>
        </div>

        <style>
        /* Thank you screen responsive styles */
        #thankYouScreen { padding: 24px; }
        .ty-bg-circle { position:absolute; border-radius:50%; background:rgba(255,255,255,0.07); animation:float 22s infinite; }
        .ty-bg-circle.large { width:600px; height:600px; top:-150px; left:-150px; }
        .ty-bg-circle.small { width:400px; height:400px; bottom:-100px; right:-100px; animation-direction:reverse; }

        .thank-panel { background:white; max-width:520px; width:100%; padding:22px; border-radius:20px; box-shadow:0 30px 80px rgba(0,0,0,0.18); display:flex; flex-direction:column; align-items:center; }
        .ty-title { color:#2d6a4f; font-weight:900; margin:8px 0 12px; font-size:clamp(20px,4.5vw,40px); }

        .order-card { background:#f0f7f4; width:100%; border-radius:14px; padding:16px; border:3px solid #a8d5ba; display:flex; flex-direction:column; align-items:center; }
        .order-label { color:#2d6a4f; font-weight:700; font-size:clamp(8px,2.5vw,10px); }
        .order-number { color:#2d6a4f; font-weight:900; margin-top:8px; font-size:clamp(10px,10vw,50px); letter-spacing:clamp(1px,2vw,12px); line-height:1; word-break:break-word; }

        .thank-you-buttons { display:flex; gap:14px; justify-content:center; margin-top:18px; flex-wrap:wrap; width:100%; }
        .thank-you-buttons .thank-btn { flex: 1 1 auto; min-width:140px; padding:12px 22px; border-radius:999px; border:none; font-weight:700; font-size:16px; cursor:pointer; box-shadow:0 10px 25px rgba(0,0,0,0.12); }
        .thank-you-buttons .stay-btn { background:#52b788; color:white; }
        .thank-you-buttons .logout-btn { background:#dc3545; color:white; }
        .thank-you-buttons .start-btn { background:#2d6a4f; color:white; }

        .ty-subtext { margin-top:18px; color:#2d6a4f; opacity:0.9; font-size:clamp(13px,2.5vw,18px); }

        @media (max-width:420px) {
            .thank-panel { padding:16px; }
            .order-number { font-size: clamp(28px, 14vw, 64px); letter-spacing:6px; }
            .thank-you-buttons .thank-btn { padding:12px 18px; font-size:15px; }
        }
        </style>
    </div>

  <style>
  .thank-you-message {
    animation: thankYouFadeIn 0.8s ease-out;
    position: relative;
    overflow: hidden;
  }
  
  .thank-you-message::before {
    content: '';
    position: absolute;
    top: 0;
    left: -100%;
    width: 100%;
    height: 100%;
    background: linear-gradient(90deg, transparent, rgba(25, 135, 84, 0.1), transparent);
    animation: thankYouShine 2s ease-in-out;
  }
  
  @keyframes thankYouFadeIn {
    from {
      opacity: 0;
      transform: translateY(-10px);
    }
    to {
      opacity: 1;
      transform: translateY(0);
    }
  }
  
  @keyframes thankYouShine {
    0% { left: -100%; }
    50% { left: 100%; }
    100% { left: 100%; }
  }

  .star-rating {
    display: flex;
    gap: 5px;
  }
  
  .star-rating .star {
    font-size: 30px;
    color: #ddd;
    cursor: pointer;
    transition: color 0.2s ease;
  }
  
  .star-rating .star:hover,
  .star-rating .star.selected {
    color: #ffc107;
  }
  
  .rating-section {
    animation: ratingFadeIn 0.5s ease-out;
  }
  
  @keyframes ratingFadeIn {
    from {
      opacity: 0;
      transform: translateY(-5px);
    }
    to {
      opacity: 1;
      transform: translateY(0);
    }
  }
  
  @keyframes float {
    0%, 100% { transform:translateY(0) rotate(0deg); }
    50% { transform:translateY(-30px) rotate(5deg); }
  }
  </style>

<script>
// === MISTY GREEN FINAL MASTERPIECE — CONFETTI ONCE, PERFECT, FOREVER ===
let finalOrderNumber = '';
let confettiHasPlayed = false; // ← ANG SIKRETO PARA HINDI MAGDODOBLE

function generateOrderNumber() {
    if (ORDER_MODE && ORDER_MODE.startsWith('walkin')) {
        const today = new Date();
        const dateStr = String(today.getDate()).padStart(2,'0') + String(today.getMonth()+1).padStart(2,'0') + String(today.getFullYear()).slice(-2);
        const key = 'order_counter_' + dateStr;
        let counter = parseInt(localStorage.getItem(key) || '0');
        counter++;
        localStorage.setItem(key, counter);
        return 'KIO-' + dateStr + '-' + String(counter).padStart(2,'0');
    } else {
        // Delivery orders: DEL-DDMMYY-NN format
        const today = new Date();
        const dateStr = String(today.getDate()).padStart(2,'0') + String(today.getMonth()+1).padStart(2,'0') + String(today.getFullYear()).slice(-2);
        const key = 'delivery_order_counter_' + dateStr;
        let counter = parseInt(localStorage.getItem(key) || '0');
        counter++;
        localStorage.setItem(key, counter);
        return 'DEL-' + dateStr + '-' + String(counter).padStart(2,'0');
    }
}

// PINAKAMAGANDANG CONFETTI — EXACTLY KASABAY NG ORDER NUMBER!
function playCelebrationConfetti() {
    if (confettiHasPlayed) return;
    confettiHasPlayed = true;

    // MAIN SABOG (mas malakas kaysa dati!)
    confetti({
        particleCount: 300,
        spread: 90,
        origin: { x: 0.5, y: 0.58 },
        colors: ['#a8d5ba', '#74c69d', '#52b788', '#40916c', '#2d6a4f'],
        scalar: 1.5,
        ticks: 220,
        gravity: 0.8,
        drift: 0.3
    });

    // LEFT & RIGHT BURSTS
    confetti({ particleCount: 100, angle: 60, spread: 80, origin: { x: 0, y: 0.7 } });
    confetti({ particleCount: 100, angle: 120, spread: 80, origin: { x: 1, y: 0.7 } });

    // GOLDEN RAIN FOR 3.5 SECONDS
    const end = Date.now() + 3500;
    (function goldenRain() {
        confetti({
            particleCount: 15,
            angle: 90,
            spread: 55,
            origin: { x: 0.5, y: 0 },
            colors: ['#a8d5ba', '#74c69d', '#52b788'],
            gravity: 0.6,
            scalar: 1.2
        });
        if (Date.now() < end) requestAnimationFrame(goldenRain);
    })();
}

// PAG CASH O CASHLESS — LUMABAS ANG THANK YOU + CONFETTI ONCE!
function choosePayment(method) {
    document.getElementById('paymentModal').style.display = 'none';

    // Generate a client candidate for order number but DO NOT display it yet.
    const clientOrderCandidate = generateOrderNumber();

    // Save to server and wait for confirmation before showing the order number
    saveOrderToServer(clientOrderCandidate, method, null, 0)
        .then((resJson) => {
            // Use server-authoritative order_number when available, otherwise fall back
            const serverOrder = (resJson && resJson.order_number) ? resJson.order_number : clientOrderCandidate;
            finalOrderNumber = serverOrder;

            // Update UI with the authoritative number
            const el = document.getElementById('finalOrderNumber');
            if (el) el.textContent = finalOrderNumber;

            // Clear cart after successful save
            clearCartAfterOrder();

            const thankYou = document.getElementById('thankYouScreen');
            setupThankYouButtons(); // Setup buttons based on order mode
            thankYou.style.display = 'flex';

            // Play confetti once after rendering
            requestAnimationFrame(() => {
                requestAnimationFrame(() => {
                    playCelebrationConfetti();
                });
            });
            return resJson;
        })
        .catch(err => {
            console.error('Save failed:', err);
            alert('Failed to place order. Please try again.');
        });
}

function saveOrderToServer(orderNum, paymentMethod, customer = null, deliveryFee = 0) {
    const subtotal = Object.values(cart).reduce((sum, item) => sum + (item.price || 0), 0);
    const total = (subtotal + deliveryFee).toFixed(2);
    const orderData = {
        order_number: orderNum,
        timestamp: new Date().toISOString(),
        mode: ORDER_MODE,
        payment: paymentMethod,
        subtotal: subtotal.toFixed(2),
        delivery_fee: deliveryFee.toFixed(2),
        total: total,
        status: 'pending', // Initial status for delivery orders
        cart: Object.values(cart).map(item => ({
            id: item.id,
            name: item.name,
            qty: item.qty,
            size: item.size || null,
            temp: item.temp || null,
            flavor: item.flavor || null,
            addons: item.addon_names || [],
            unit_price: item.unit_price,
            price: item.price
        }))
    };
    if (customer) {
        orderData.customer = customer;
    }

    // Return the fetch Promise so callers can act after save completes
    return fetch('', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ order_number: orderNum, data: orderData })
    }).then(response => {
        if (!response.ok) return Promise.reject(new Error('HTTP ' + response.status));
        return response.json().catch(() => null);
    }).then(resJson => {
        // If server returned an authoritative order number, use it
        try {
            if (resJson && isObject(resJson)) {
                if (resJson.order_number) {
                    finalOrderNumber = resJson.order_number;
                    const el = document.getElementById('finalOrderNumber');
                    if (el) el.textContent = finalOrderNumber;
                }
            }
        } catch(e) {
            // ignore
        }
        return resJson;
    }).catch(err => {
        console.error('Save failed:', err);
        return Promise.reject(err);
    });
}

// Helper used above to detect plain objects (avoids depending on frameworks)
function isObject(v) {
    return v !== null && typeof v === 'object' && !Array.isArray(v);
}

// START NEW ORDER — WALANG CONFETTI, INSTANT RELOAD, CLEAN SLATE!
function startNewOrder() {
    cart = {};
    sessionStorage.clear();
    ORDER_MODE = null;
    confettiHasPlayed = false; // ← PARA MAY CONFETTI ULIT SA SUSUNOD NA ORDER!
    
    document.getElementById('thankYouScreen').style.display = 'none';
    
    setTimeout(() => {
        window.location.href = 'customer_menu.php';
    }, 50);
}

// Clear cart after successful order: reset state, storage and UI
function clearCartAfterOrder() {
    // Clear in-memory cart
    cart = {};

    // Remove persisted cart key explicitly (more robust than saving empty object)
    try {
        sessionStorage.removeItem('cafesystem_cart');
    } catch(e) { console.warn('Failed to remove session cart', e); }

    // Update UI
    try { renderCart(); } catch(e) { console.warn('renderCart failed', e); }
    try {
        const panel = document.getElementById('cartPanel');
        if (panel) panel.style.display = 'none';
    } catch(e) {}
    try {
        const count = document.getElementById('cartCount');
        if (count) count.textContent = '0';
    } catch(e) {}
}

// STAY HERE — JUST HIDE THANK YOU SCREEN, KEEP EVERYTHING
function stayHere() {
    document.getElementById('thankYouScreen').style.display = 'none';
    // Keep cart and session intact
}

// LOGOUT — ASK CONFIRMATION THEN GO TO ORDER MODE SELECTION
function logoutAfterOrder() {
    if (confirm('Are you sure you want to logout?')) {
        // Clear everything and redirect to order mode selection
        cart = {};
        sessionStorage.clear();
        localStorage.removeItem('deliveryUser');
        ORDER_MODE = null;
        confettiHasPlayed = false;
        
        document.getElementById('thankYouScreen').style.display = 'none';
        
        setTimeout(() => {
            window.location.href = 'customer_menu.php?reset=1';
        }, 50);
    }
}

// SETUP THANK YOU BUTTONS BASED ON ORDER MODE
function setupThankYouButtons() {
    const buttonContainer = document.getElementById('thankYouButtons');
    
    if (ORDER_MODE === 'delivery') {
        // Delivery: Stay here and Logout buttons (use classes for consistent styling)
        buttonContainer.innerHTML = `
            <button class="thank-btn stay-btn" onclick="stayHere()">STAY HERE</button>
            <button class="thank-btn logout-btn" onclick="logoutAfterOrder()">LOGOUT</button>
        `;
    } else {
        // Walk-in: Start new order button
        buttonContainer.innerHTML = `
            <button class="thank-btn start-btn" onclick="startNewOrder()">START NEW ORDER</button>
        `;
    }
}

// SAFETY NET — HINDI MAGTRI-TRIGGER KAHIT ANO PA ANG MANGYARI
window.addEventListener('beforeunload', () => {
    confettiHasPlayed = false;
});

// === RESERVATION CALENDAR FUNCTIONS ===
let currentCalendarDate = new Date();
let selectedDate = null;
let selectedTimeSlot = null;
let availableTables = [];
let tableReservations = {};
let selectedTable = null;

function showReservationCalendar() {
    // Hide menu and show reservation calendar
    document.querySelector('.sidebar').style.display = 'none';
    document.querySelector('.main').style.display = 'none';
    document.getElementById('entryScreen').style.display = 'none';
    document.getElementById('reservationCalendar').style.display = 'block';
    
    // Hide cart button when in reservation view
    document.getElementById('cartButton').style.display = 'none';
    
    // Show table selection first
    document.getElementById('tableSelection').style.display = 'block';
    document.getElementById('calendarSection').style.display = 'none';
    
    // Load available tables
    loadAvailableTables();
}

function backToTableSelection() {
    // Hide calendar and show table selection
    document.getElementById('calendarSection').style.display = 'none';
    document.getElementById('tableSelection').style.display = 'block';
    
    // Reset calendar state
    selectedDate = null;
    selectedTimeSlot = null;
    selectedTable = null;
    currentCalendarDate = new Date();
    
    // Update selected table display
    updateSelectedTableDisplay();
}

function renderCalendar() {
    const calendarDays = document.getElementById('calendarDays');
    const monthYear = document.getElementById('calendarMonthYear');
    
    // Set month and year header
    const monthNames = ['January', 'February', 'March', 'April', 'May', 'June',
                       'July', 'August', 'September', 'October', 'November', 'December'];
    monthYear.textContent = `${monthNames[currentCalendarDate.getMonth()]} ${currentCalendarDate.getFullYear()}`;
    
    // Clear existing calendar
    calendarDays.innerHTML = '';
    
    // Get first day of month and last day
    const firstDay = new Date(currentCalendarDate.getFullYear(), currentCalendarDate.getMonth(), 1);
    const lastDay = new Date(currentCalendarDate.getFullYear(), currentCalendarDate.getMonth() + 1, 0);
    const startDate = new Date(firstDay);
    startDate.setDate(startDate.getDate() - firstDay.getDay());
    
    const endDate = new Date(lastDay);
    endDate.setDate(endDate.getDate() + (6 - lastDay.getDay()));
    
    // Generate calendar days
    const currentDate = new Date(startDate);
    while (currentDate <= endDate) {
        const dayDiv = document.createElement('div');
        dayDiv.className = 'calendar-day';
        
        const dayNumber = currentDate.getDate();
        const isCurrentMonth = currentDate.getMonth() === currentCalendarDate.getMonth();
        const isToday = currentDate.toDateString() === new Date().toDateString();
        const isPast = currentDate < new Date() && !isToday;
        
        if (!isCurrentMonth) {
            dayDiv.classList.add('disabled');
        } else if (isPast) {
            dayDiv.classList.add('disabled');
        } else {
            const dateToSelect = new Date(currentDate);
            dayDiv.onclick = () => selectDate(dateToSelect);
            if (selectedDate && currentDate.toDateString() === selectedDate.toDateString()) {
                dayDiv.classList.add('selected');
            }
        }
        
        if (isToday) {
            dayDiv.classList.add('today');
        }
        
        // Add reservation indicator - data already filtered to confirmed only
        const dateKey = currentDate.getFullYear() + '-' + 
                       String(currentDate.getMonth() + 1).padStart(2, '0') + '-' + 
                       String(currentDate.getDate()).padStart(2, '0');
        
        // Check if we have confirmed reservations for this date
        if (tableReservations[dateKey] && Array.isArray(tableReservations[dateKey]) && tableReservations[dateKey].length > 0) {
            dayDiv.classList.add('has-reservations');
        }
        
        dayDiv.textContent = dayNumber;
        calendarDays.appendChild(dayDiv);
        currentDate.setDate(currentDate.getDate() + 1);
    }
}

function previousMonth() {
    currentCalendarDate.setMonth(currentCalendarDate.getMonth() - 1);
    renderCalendar();
}

function nextMonth() {
    currentCalendarDate.setMonth(currentCalendarDate.getMonth() + 1);
    renderCalendar();
}

function selectDate(date) {
    selectedDate = date;
    selectedTimeSlot = null;
    renderCalendar();
    loadTimeSlots();
    updateReservationDetails();
}

function loadAvailableTables() {
    fetch('customer_menu.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: 'action=get_tables'
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            availableTables = data.tables;
            renderTableCards();
        }
    })
    .catch(error => console.error('Error loading tables:', error));
}

// Auto-refresh function to sync with staff reservations
function autoRefreshAvailability() {
    // Refresh table availability every 30 seconds
    setInterval(() => {
        loadAvailableTables();
        // If a date is selected, refresh time slots
        if (selectedDate && selectedTable) {
            loadTimeSlots();
        }
        // If calendar is visible, refresh it to show updated reservations
        if (document.getElementById('reservationCalendar').style.display === 'block') {
            renderCalendar();
        }
    }, 30000);
}

// Start auto-refresh when page loads
document.addEventListener('DOMContentLoaded', function() {
    loadAvailableTables();
    autoRefreshAvailability();
});

function getTableDisplayName(table) {
    if (table.table_number.startsWith('VIP')) {
        return `VIP Table ${table.table_number.replace('VIP-', '')}`;
    } else if (table.table_number.startsWith('OUT')) {
        return `Outdoor Table ${table.table_number.replace('OUT-', '')}`;
    } else if (table.table_number.startsWith('T')) {
        return `Table ${table.table_number.replace('T', '')}`;
    } else {
        return `Table ${table.table_number}`;
    }
}

function formatTime12Hour(hour24) {
    const hour = parseInt(hour24.split(':')[0]);
    const minute = parseInt(hour24.split(':')[1]);
    const period = hour >= 12 ? 'PM' : 'AM';
    const displayHour = hour === 0 ? 12 : hour > 12 ? hour - 12 : hour;
    return `${displayHour}:${minute.toString().padStart(2, '0')} ${period}`;
}

function renderTableCards() {
    const grid = document.getElementById('reservationTablesGrid');
    const count = document.getElementById('tableCount');
    
    count.textContent = `${availableTables.length} available`;
    grid.innerHTML = '';
    
    availableTables.forEach(table => {
        const card = document.createElement('div');
        card.className = 'table-card';
        card.onclick = () => selectTableForReservations(table.id);
        
        card.innerHTML = `
            ${table.picture ? 
                `<img src="../uploads/${table.picture}" alt="Table ${table.table_number}">` :
                `<div style="width: 100%; height: 160px; background: #f3f3f3; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                    <i class="fas fa-image" style="font-size: 48px; color: #dee2e6;"></i>
                </div>`
            }
            <h6>${getTableDisplayName(table)}</h6>
            <p class="table-info">
                <i class="fas fa-${table.table_type === 'outdoor' ? 'sun' : 'home'}"></i>
                ${table.table_type.charAt(0).toUpperCase() + table.table_type.slice(1)} •
                <i class="fas fa-users"></i>
                ${table.capacity} seats
                ${table.reservation_fee > 0 ? `<br><i class="fas fa-tag"></i> ₱${table.reservation_fee}` : ''}
            </p>
        `;
        
        grid.appendChild(card);
    });
}

function selectTableForReservations(tableId) {
    selectedTable = availableTables.find(table => table.id === tableId);
    
    // Update selected table display
    updateSelectedTableDisplay();
    
    // Hide table selection and show calendar
    document.getElementById('tableSelection').style.display = 'none';
    document.getElementById('calendarSection').style.display = 'block';
    
    // Initialize calendar
    currentCalendarDate = new Date();
    selectedDate = null;
    selectedTimeSlot = null;
    renderCalendar();
}

function updateSelectedTableDisplay() {
    const detailsDiv = document.getElementById('selectedTableDetails');
    
    if (selectedTable) {
        detailsDiv.innerHTML = `
            <div class="selected-table-details">
                <div class="table-icon">
                    <i class="fas fa-utensils"></i>
                </div>
                <div class="table-text">
                    <h5>${getTableDisplayName(selectedTable)}</h5>
                    <p><i class="fas fa-users"></i> Capacity: ${selectedTable.capacity} people</p>
                    <p><i class="fas fa-info-circle"></i> ${selectedTable.table_type.charAt(0).toUpperCase() + selectedTable.table_type.slice(1)} table</p>
                </div>
            </div>
        `;
    } else {
        detailsDiv.innerHTML = '<p>No table selected</p>';
    }
}

function loadTimeSlots() {
    if (!selectedDate || !selectedTable) return;
    
    const dateKey = selectedDate.getFullYear() + '-' + 
                   String(selectedDate.getMonth() + 1).padStart(2, '0') + '-' + 
                   String(selectedDate.getDate()).padStart(2, '0');
    fetch('customer_menu.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `action=get_table_reservations&date=${dateKey}&table_id=${selectedTable.id}`
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            tableReservations[dateKey] = data.reservations;
            renderTimeSlots();
        }
    })
    .catch(error => console.error('Error loading reservations:', error));
}

function renderTimeSlots() {
    const timeSlotsContainer = document.getElementById('timeSlotsContainer');
    const timeSlotsGrid = document.getElementById('timeSlotsGrid');
    const selectedDateInfo = document.getElementById('selectedDateInfo');
    
    if (!selectedDate) {
        timeSlotsContainer.style.display = 'none';
        selectedDateInfo.style.display = 'block';
        return;
    }
    
    selectedDateInfo.style.display = 'none';
    timeSlotsContainer.style.display = 'block';
    
    const dateStr = selectedDate.toLocaleDateString('en-US', { 
        weekday: 'long', 
        year: 'numeric', 
        month: 'long', 
        day: 'numeric' 
    });
    document.getElementById('timeSlotsDate').textContent = `Available times for ${dateStr}`;
    
    timeSlotsGrid.innerHTML = '';
    
    // Generate time slots based on day of week
    // Sunday: 9:00 AM to 8:00 PM, Monday-Saturday: 10:00 AM to 9:00 PM
    const timeSlots = [];
    const dayOfWeek = selectedDate.getDay(); // 0 = Sunday, 1-6 = Monday-Saturday
    const startHour = (dayOfWeek === 0) ? 9 : 10;
    const endHour = (dayOfWeek === 0) ? 20 : 21;
    
    for (let hour = startHour; hour <= endHour; hour++) {
        timeSlots.push(`${hour.toString().padStart(2, '0')}:00`);
    }
    
    const dateKey = selectedDate.getFullYear() + '-' + 
                   String(selectedDate.getMonth() + 1).padStart(2, '0') + '-' + 
                   String(selectedDate.getDate()).padStart(2, '0');
    const dayReservations = tableReservations[dateKey] || [];
    
    // Check if selected date is today
    const today = new Date();
    const isToday = selectedDate.toDateString() === today.toDateString();
    const currentTime = today.getHours() * 60 + today.getMinutes(); // Current time in minutes
    
    timeSlots.forEach(time => {
        const slotDiv = document.createElement('div');
        slotDiv.className = 'time-slot';
        
        // Parse slot time to minutes for comparison
        const [slotHour, slotMinute] = time.split(':').map(Number);
        const slotTimeMinutes = slotHour * 60 + slotMinute;
        
        // Check if this time slot is in the past (only for today)
        const isPast = isToday && slotTimeMinutes < currentTime;
        
        // Check if this time slot is booked for the selected table
        const isBooked = dayReservations.some(r => {
            // Normalize both times to HH:MM format for comparison
            const reservationTime = r.reservation_time.replace(/^(\d{1,2}:\d{2}).*$/, '$1');
            const slotTime = time.replace(/^(\d{1,2}:\d{2}).*$/, '$1');
            return reservationTime === slotTime;
        });
        
        // Get logged-in user's contact from sessionStorage or deliveryUser
        let userContact = sessionStorage.getItem('customer_reservation_contact');
        if (!userContact && deliveryUser && deliveryUser.contact) {
            userContact = deliveryUser.contact;
        }
        
        // Check if this reservation belongs to the logged-in user
        const isUserReservation = userContact && dayReservations.some(r => {
            const reservationTime = r.reservation_time.replace(/^(\d{1,2}:\d{2}).*$/, '$1');
            const slotTime = time.replace(/^(\d{1,2}:\d{2}).*$/, '$1');
            return reservationTime === slotTime && r.customer_contact === userContact;
        });
        
        if (isPast) {
            slotDiv.classList.add('past');
            slotDiv.innerHTML = `<i class="fas fa-times-circle"></i><br>${formatTime12Hour(time)}<br><small>Passed</small>`;
        } else if (!isBooked) {
            slotDiv.classList.add('available');
            slotDiv.innerHTML = `<i class="fas fa-plus-circle"></i><br>${formatTime12Hour(time)}<br><small>Available</small>`;
            slotDiv.onclick = () => selectTimeSlot(time);
        } else if (isUserReservation) {
            // Green for user's own reservation
            slotDiv.classList.add('booked');
            slotDiv.innerHTML = `<i class="fas fa-check-circle text-success"></i><br><span class="text-success">${formatTime12Hour(time)}</span><br><small class="text-success">Your Reservation</small>`;
        } else {
            // Red for other users' reservations
            slotDiv.classList.add('booked');
            slotDiv.innerHTML = `<i class="fas fa-times-circle text-danger"></i><br><span class="text-danger">${formatTime12Hour(time)}</span><br><small class="text-danger">Reserved</small>`;
        }
        
        if (selectedTimeSlot === time) {
            slotDiv.classList.add('selected');
            slotDiv.innerHTML = `<i class="fas fa-check-circle"></i><br>${formatTime12Hour(time)}<br><small>Selected</small>`;
        }
        
        timeSlotsGrid.appendChild(slotDiv);
    });
}

function selectTimeSlot(time) {
    selectedTimeSlot = time;
    renderTimeSlots();
    updateReservationDetails();
}

function updateReservationDetails() {
    if (!selectedDate || !selectedTimeSlot || !selectedTable) {
        return;
    }
    
    openReservationModal();
}

function openReservationModal() {
    if (!selectedDate || !selectedTimeSlot || !selectedTable) {
        alert('Please select a table, date and time slot first.');
        return;
    }

    // Populate modal with selected data
    document.getElementById('modalSelectedTable').value = getTableDisplayName(selectedTable);
    document.getElementById('modalTableId').value = selectedTable.id;

    const dateStr = selectedDate.toLocaleDateString('en-US', {
        weekday: 'long',
        year: 'numeric',
        month: 'long',
        day: 'numeric'
    });
    document.getElementById('modalReservationDate').value = dateStr;
    document.getElementById('modalReservationTime').value = formatTime12Hour(selectedTimeSlot);

    // Pre-fill customer data if logged in
    if (deliveryUser) {
        document.getElementById('modalCustomerName').value = deliveryUser.name || '';
        document.getElementById('modalCustomerContact').value = deliveryUser.contact || '';
    }

    // Show modal
    document.getElementById('reservationModal').style.display = 'flex';
}

function closeReservationModal() {
    document.getElementById('reservationModal').style.display = 'none';
    // Reset form
    document.getElementById('reservationForm').reset();
}

function makeReservation() {
    if (!selectedDate || !selectedTimeSlot || !selectedTable) {
        alert('Please select a table, date and time slot first.');
        return;
    }

    // Get form data
    const formData = new FormData(document.getElementById('reservationForm'));
    const customerName = formData.get('customer_name');
    const customerContact = formData.get('customer_contact');
    const numberOfGuests = formData.get('number_of_guests');
    const notes = formData.get('notes');

    // Validate required fields
    if (!customerName || !customerContact || !numberOfGuests) {
        alert('Please fill in all required fields.');
        return;
    }

    // Send reservation to server
    const dateKey = selectedDate.getFullYear() + '-' + 
                   String(selectedDate.getMonth() + 1).padStart(2, '0') + '-' + 
                   String(selectedDate.getDate()).padStart(2, '0');
    const data = {
        action: 'make_reservation',
        table_id: selectedTable.id,
        date: dateKey,
        time: selectedTimeSlot,
        customer_name: customerName,
        customer_contact: customerContact,
        number_of_guests: numberOfGuests,
        notes: notes
    };

    fetch('customer_menu.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams(data)
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            // Store customer contact for tracking their reservations
            sessionStorage.setItem('customer_reservation_contact', customerContact);
            
            alert(`Reservation made successfully!\n\nTable: ${getTableDisplayName(selectedTable)}\nDate: ${selectedDate.toLocaleDateString()}\nTime: ${formatTime12Hour(selectedTimeSlot)}\nCustomer: ${customerName}`);
            
            // Close modal and reset selections
            closeReservationModal();
            selectedDate = null;
            selectedTimeSlot = null;
            selectedTable = null;
            backToTableSelection();
            loadAvailableTables();
            
            // Show cart button when leaving reservation view
            document.getElementById('cartButton').style.display = 'flex';
        } else {
            alert('Failed to make reservation: ' + (data.message || 'Unknown error'));
        }
    })
    .catch(error => {
        console.error('Error making reservation:', error);
        alert('An error occurred while making the reservation. Please try again.');
    });
}

// Handle reservation form submission
document.addEventListener('DOMContentLoaded', function() {
    const reservationForm = document.getElementById('reservationForm');
    if (reservationForm) {
        reservationForm.addEventListener('submit', function(e) {
            e.preventDefault();
            makeReservation();
        });
    }
});

// Close modal when clicking outside
document.addEventListener('DOMContentLoaded', function() {
    const modal = document.getElementById('reservationModal');
    if (modal) {
        modal.addEventListener('click', function(e) {
            if (e.target === modal) {
                closeReservationModal();
            }
        });
    }
});

// Force show tapEntryScreen on load only if user hasn't seen welcome yet
document.addEventListener('DOMContentLoaded', function() {
    const hasSeenWelcome = sessionStorage.getItem('hasSeenWelcome');
    if (hasSeenWelcome) {
        document.getElementById('tapEntryScreen').style.display = 'none';
        document.getElementById('entryScreen').style.display = 'flex';
    } else {
        document.getElementById('tapEntryScreen').style.display = 'flex';
        document.getElementById('entryScreen').style.display = 'none';
    }
});

let currentImageIndex = 0;
const images = [
<?php
$featuredDir = $uploadsDir . 'miamoreweb/featured/';
$images = glob($featuredDir . '*.{jpg,jpeg,png,gif}', GLOB_BRACE);
if ($images) {
    foreach ($images as $image) {
        $filename = basename($image);
        echo "'" . addslashes($filename) . "',";
    }
} else {
    echo "'logo.png',";
}
?>
];

function changeImage(direction) {
    const img = document.getElementById('cafeImage');
    img.style.opacity = 0;
    setTimeout(() => {
        currentImageIndex += direction;
        if (currentImageIndex < 0) currentImageIndex = images.length - 1;
        if (currentImageIndex >= images.length) currentImageIndex = 0;
        img.src = '<?php echo $uploadsWeb; ?>miamoreweb/featured/' + images[currentImageIndex];
        img.style.opacity = 1;
    }, 250);
}

// Initialize first image
if (images.length > 0) {
    document.getElementById('cafeImage').src = '<?php echo $uploadsWeb; ?>miamoreweb/featured/' + images[0];
}

// Auto slide every 5 seconds
setInterval(() => changeImage(1), 5000);

// Auto slide for featured menu every 6 seconds
// setInterval(() => changeMenuSlide(1), 6000);

// Auto slide for best selling every 7 seconds
// setInterval(() => changeBestSlide(1), 7000);

// Add touch swipe functionality
const carousel = document.querySelector('.image-carousel');
let startX = 0;
carousel.addEventListener('touchstart', (e) => {
    startX = e.touches[0].clientX;
});
carousel.addEventListener('touchend', (e) => {
    let endX = e.changedTouches[0].clientX;
    let diffX = startX - endX;
    if (Math.abs(diffX) > 50) { // swipe threshold
        if (diffX > 0) {
            changeImage(1); // swipe left, next image
        } else {
            changeImage(-1); // swipe right, previous image
        }
    }
});

// Adjust container height based on image height
function adjustContainerHeight() {
    const img = document.getElementById('cafeImage');
    const container = document.querySelector('.image-container');
    const paddingTop = 20;
    const paddingBottom = 20;
    container.style.height = (img.offsetHeight + paddingTop + paddingBottom) + 'px';
}

// Show the entry screen
function showEntryScreen() {
    sessionStorage.setItem('hasSeenWelcome', 'true');
    document.getElementById('tapEntryScreen').style.display = 'none';
    document.getElementById('entryScreen').style.display = 'flex';
}

// Toggle header menu
function toggleHeaderMenu() {
    const menu = document.getElementById('headerMenu');
    if (menu.style.display === 'none' || menu.style.display === '') {
        menu.style.display = 'block';
    } else {
        menu.style.display = 'none';
    }
}

// Toggle header menu with animation
function toggleHeaderMenuWithAnimation() {
    const menu = document.getElementById('headerMenu');
    const checkbox = document.getElementById('menuToggle');
    
    if (checkbox.checked) {
        menu.style.display = 'block';
    } else {
        menu.style.display = 'none';
    }
}

// Scroll to section
function scrollToSection(sectionId) {
    const section = document.getElementById(sectionId);
    const header = document.getElementById('stickyHeader');
    if (section && header) {
        const headerHeight = header.offsetHeight;
        const elementPosition = section.offsetTop;
        const offsetPosition = elementPosition - headerHeight;
        
        tapEntryScreen.scrollTo({
            top: offsetPosition,
            behavior: 'smooth'
        });
        
        // Close menu after clicking and uncheck the toggle
        document.getElementById('headerMenu').style.display = 'none';
        document.getElementById('menuToggle').checked = false;
    }
    return false;
}

// Header shrink on scroll
let lastScrollTop = 0;
let isHeaderShrunk = false;
const tapEntryScreen = document.getElementById('tapEntryScreen');
const stickyHeader = document.getElementById('stickyHeader');
const headerTitle = document.getElementById('headerTitle');
const headerSubtitle = document.getElementById('headerSubtitle');

if (tapEntryScreen && stickyHeader) {
    let ticking = false;
    
    tapEntryScreen.addEventListener('scroll', function() {
        if (!ticking) {
            window.requestAnimationFrame(function() {
                let scrollTop = tapEntryScreen.scrollTop;
                
                if (scrollTop > 50 && !isHeaderShrunk) {
                    // Scrolling down past 50 - shrink header
                    stickyHeader.classList.remove('header-normal');
                    stickyHeader.classList.add('header-shrunk');
                    isHeaderShrunk = true;
                } else if (scrollTop <= 50 && isHeaderShrunk) {
                    // Scrolling up to top - expand header
                    stickyHeader.classList.remove('header-shrunk');
                    stickyHeader.classList.add('header-normal');
                    isHeaderShrunk = false;
                }
                
                lastScrollTop = scrollTop;
                ticking = false;
            });
            
            ticking = true;
        }
    });
}

// Initial header state
stickyHeader.classList.add('header-normal');
isHeaderShrunk = false;

// Slide functions for featured menu
let menuSlideIndex = 0;
function changeMenuSlide(direction) {
    const slides = document.querySelector('.menu-slides');
    let totalSlides;
    if (window.innerWidth > 768) {
        totalSlides = document.querySelectorAll('.menu-slide.desktop-slide').length;
    } else {
        totalSlides = document.querySelectorAll('.menu-slide.mobile-slide').length;
    }
    menuSlideIndex += direction;
    if (menuSlideIndex < 0) menuSlideIndex = totalSlides - 1;
    if (menuSlideIndex >= totalSlides) menuSlideIndex = 0;
    const slideWidth = window.innerWidth > 768 ? 100 : (100 / totalSlides);
    slides.style.transform = `translateX(-${menuSlideIndex * slideWidth}%)`;
}

// Slide functions for best selling
let bestSlideIndex = 0;
function changeBestSlide(direction) {
    const slides = document.querySelector('.best-slides');
    let totalSlides;
    if (window.innerWidth > 768) {
        totalSlides = 4; // 4 images for desktop
    } else {
        totalSlides = 3; // mobile
    }
    bestSlideIndex += direction;
    if (bestSlideIndex < 0) bestSlideIndex = totalSlides - 1;
    if (bestSlideIndex >= totalSlides) bestSlideIndex = 0;
    if (window.innerWidth > 768) {
        const cards = document.querySelectorAll('.best-grid .card');
        for (let i = 0; i < cards.length; i++) {
            let pos = (i - bestSlideIndex + 4) % 4;
            let left, transform, filter, opacity, zIndex;
            if (pos == 0) {
                left = '325px';
                transform = 'scale(1) rotateY(0deg) translateZ(80px)';
                filter = 'blur(0px)';
                opacity = '1';
                zIndex = '3';
            } else if (pos == 1) {
                left = '585px';
                transform = 'scale(0.7) rotateY(15deg)';
                filter = 'blur(4px)';
                opacity = '0.4';
                zIndex = '1';
            } else if (pos == 2) {
                left = '665px';
                transform = '';
                filter = '';
                opacity = '0';
                zIndex = '0';
            } else if (pos == 3) {
                left = '65px';
                transform = 'scale(0.7) rotateY(-15deg)';
                filter = 'blur(4px)';
                opacity = '0.4';
                zIndex = '1';
            }
            cards[i].style.left = left;
            cards[i].style.transform = transform;
            cards[i].style.filter = filter;
            cards[i].style.opacity = opacity;
            cards[i].style.zIndex = zIndex;
        }
    } else {
        const slideWidth = 100 / totalSlides;
        slides.style.transform = `translateX(-${bestSlideIndex * slideWidth}%)`;
    }
}

</script>
<script>
// === DELIVERY AUTHENTICATION ===
// === DELIVERY AUTHENTICATION ===
let deliveryUser = null;
let authMode = 'delivery'; // default

function openAuth(mode) {
    authMode = mode;
    // Replace the card content: hide initial, show login
    document.getElementById('initialChoices').style.display = 'none';
    showLoginForm();
}

function backToInitialChoices() {
    // Go back to initial choices
    document.getElementById('deliveryAuth').style.display = 'none';
    document.getElementById('deliveryRegister').style.display = 'none';
    document.getElementById('registerSuccess').style.display = 'none';
    document.getElementById('initialChoices').style.display = 'block';
}

function showLoginForm() {
    document.getElementById('deliveryRegister').style.display = 'none';
    document.getElementById('registerSuccess').style.display = 'none';
    document.getElementById('deliveryAuth').style.display = 'block';
    document.getElementById('deliveryError').style.display = 'none';
    document.getElementById('authTitle').innerText = authMode === 'delivery' ? 'Delivery Login' : 'Reservation Login';
    document.getElementById('authNote').innerText = authMode === 'delivery' ? 'Login to access delivery services.' : 'Note: If you have a delivery account, you can use it to login for reservations.';
}

function showRegisterForm() {
    document.getElementById('deliveryAuth').style.display = 'none';
    document.getElementById('registerSuccess').style.display = 'none';
    document.getElementById('deliveryRegister').style.display = 'block';
    document.getElementById('registerError').style.display = 'none';
    document.getElementById('registerTitle').innerText = authMode === 'delivery' ? 'Create Delivery Account' : 'Create Reservation Account';
}

function showRegisterSuccess() {
    document.getElementById('deliveryRegister').style.display = 'none';
    document.getElementById('deliveryAuth').style.display = 'none';
    document.getElementById('registerSuccess').style.display = 'block';
}

function handleDeliveryLogin(e) {
    e.preventDefault();
    const form = e.target;
    const email    = form.email.value.trim();
    const password = form.password.value;   // keep original (spaces are allowed)

    fetch('customer_menu.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delivery_login', email, password })
    })
    .then(r => {
        if (!r.ok) throw new Error(`HTTP ${r.status}`);
        return r.json();
    })
    .then(data => {
        if (data.success) {
            deliveryUser = data.user;
            sessionStorage.setItem('delivery_user', JSON.stringify(deliveryUser));

            // ---- ONLY NOW we start the delivery mode and show the menu ----
            startMode(authMode);          // hides entryScreen + shows badge
            // No need to close modal—startMode hides the whole entryScreen
        } else {
            document.getElementById('deliveryError').textContent = data.error || 'Invalid email or password';
            document.getElementById('deliveryError').style.display = 'block';
        }
    })
    .catch(err => {
        console.error('Login failed:', err);
        document.getElementById('deliveryError').textContent = 'Network or server error. Check console.';
        document.getElementById('deliveryError').style.display = 'block';
    });
}

function handleDeliveryRegister(e) {
    e.preventDefault();
    const form = e.target;
    const data = {
        action: 'delivery_register',
        fullname: form.fullname.value.trim(),
        email:    form.email.value.trim(),
        password: form.password.value,          // keep spaces if user typed them
        address:  form.address.value.trim(),
        contact:  form.contact.value.trim()
    };

    fetch('customer_menu.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(data)
    })
    .then(r => {
        if (!r.ok) throw new Error(`HTTP ${r.status}`);
        return r.json();
    })
    .then(res => {
        if (res.success) {
            // Show success message (replaces card content)
            showRegisterSuccess();
            // OPTIONAL: pre-fill email in login for next step
            document.querySelector('#deliveryLoginForm [name="email"]').value = data.email;
        } else {
            document.getElementById('registerError').textContent = res.error || 'Registration failed';
            document.getElementById('registerError').style.display = 'block';
        }
    })
    .catch(err => {
        console.error('Registration failed:', err);
        document.getElementById('registerError').textContent = 'Network error. Try again.';
        document.getElementById('registerError').style.display = 'block';
    });
}

// Auto-login if already registered (unchanged)
window.addEventListener('load', () => {
    const saved = sessionStorage.getItem('delivery_user');
    if (saved) {
        try {
            deliveryUser = JSON.parse(saved);
            if (ORDER_MODE === 'delivery') {
                document.getElementById('entryScreen').style.display = 'none';
            }
        } catch(e) { sessionStorage.removeItem('delivery_user'); }
    }
});
</script>

<!-- Reservation Modal -->
<div id="reservationModal" class="modal-overlay" style="display: none;">
    <div class="modal-content reservation-modal">
        <div class="modal-header">
            <h5><i class="fas fa-calendar-plus"></i> Add New Reservation</h5>
            <button type="button" class="close-btn" onclick="closeReservationModal()">
                <i class="fas fa-times"></i>
            </button>
        </div>
        <div class="modal-body">
            <form id="reservationForm">
                <!-- Row 1: Selected Table | Number of Guests -->
                <div class="reservation-form-row">
                    <div class="reservation-form-group">
                        <label class="reservation-form-label">
                            <i class="fas fa-utensils"></i> Selected Table
                        </label>
                        <input id="modalSelectedTable" type="text" class="reservation-form-input" readonly>
                        <input id="modalTableId" name="table_id" type="hidden">
                        <small class="form-text text-muted">
                            <i class="fas fa-lock"></i> Table is automatically selected based on your choice
                        </small>
                    </div>

                    <div class="reservation-form-group">
                        <label class="reservation-form-label">
                            <i class="fas fa-users"></i> Number of Guests
                        </label>
                        <select id="modalNumberOfGuests" name="number_of_guests" class="reservation-form-input" required>
                            <option value="">Select number of guests</option>
                            <option value="1">1 Guest</option>
                            <option value="2">2 Guests</option>
                            <option value="3">3 Guests</option>
                            <option value="4">4 Guests</option>
                            <option value="5">5 Guests</option>
                            <option value="6">6 Guests</option>
                            <option value="7">7 Guests</option>
                            <option value="8">8 Guests</option>
                        </select>
                    </div>
                </div>

                <!-- Row 2: Customer Name | Contact Number -->
                <div class="reservation-form-row">
                    <div class="reservation-form-group">
                        <label class="reservation-form-label">
                            <i class="fas fa-user"></i> Customer Name
                        </label>
                        <input id="modalCustomerName" name="customer_name" type="text" class="reservation-form-input" placeholder="Enter customer name" required>
                    </div>

                    <div class="reservation-form-group">
                        <label class="reservation-form-label">
                            <i class="fas fa-phone"></i> Contact Number
                        </label>
                        <input id="modalCustomerContact" name="customer_contact" type="tel" class="reservation-form-input" placeholder="Enter phone number" required>
                    </div>
                </div>

                <!-- Row 3: Reservation Date | Reservation Time -->
                <div class="reservation-form-row">
                    <div class="reservation-form-group">
                        <label class="reservation-form-label">
                            <i class="fas fa-calendar-alt"></i> Reservation Date
                        </label>
                        <input id="modalReservationDate" name="reservation_date" type="text" class="reservation-form-input" readonly>
                    </div>

                    <div class="reservation-form-group">
                        <label class="reservation-form-label">
                            <i class="fas fa-clock"></i> Reservation Time
                        </label>
                        <input id="modalReservationTime" name="reservation_time" type="text" class="reservation-form-input" readonly>
                    </div>
                </div>

                <!-- Row 4: Notes (full width) -->
                <div class="reservation-form-group notes-full-width">
                    <label class="reservation-form-label">
                        <i class="fas fa-sticky-note"></i> Notes (Optional)
                    </label>
                    <textarea id="modalNotes" name="notes" class="reservation-form-textarea" placeholder="Any special requests or notes..." rows="3"></textarea>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeReservationModal()">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" class="btn btn-success">
                        <i class="fas fa-calendar-check"></i> Make Reservation
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>

</body>
</html>