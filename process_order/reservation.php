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

$view_only = isset($_GET['view_only']) && $_GET['view_only'] == '1';

// Create tables if they don't exist
$createTablesQuery = "
CREATE TABLE IF NOT EXISTS cafe_tables (
    id INT AUTO_INCREMENT PRIMARY KEY,
    table_number VARCHAR(10) NOT NULL UNIQUE,
    capacity INT NOT NULL,
    reservation_fee DECIMAL(10,2) DEFAULT 0.00,
    table_type ENUM('indoor', 'outdoor') DEFAULT 'indoor',
    picture VARCHAR(255) DEFAULT NULL
);

CREATE TABLE IF NOT EXISTS table_reservations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    table_id INT NOT NULL,
    customer_name VARCHAR(100) NOT NULL,
    customer_contact VARCHAR(20),
    reservation_date DATE NOT NULL,
    reservation_time TIME NOT NULL,
    number_of_guests INT NOT NULL,
    status ENUM('pending', 'confirmed', 'cancelled', 'completed') DEFAULT 'pending',
    notes TEXT,
    staff_name VARCHAR(100),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (table_id) REFERENCES cafe_tables(id) ON DELETE CASCADE
);
";

if ($conn->multi_query($createTablesQuery)) {
    do {
        // Consume all results
        if ($result = $conn->store_result()) {
            $result->free();
        }
    } while ($conn->next_result());
}

// Auto-complete reservations that have passed (1 hour after reservation time)
$autoCompleteQuery = "
    UPDATE table_reservations
    SET status = 'completed'
    WHERE status = 'confirmed'
    AND CONCAT(reservation_date, ' ', reservation_time) < DATE_SUB(NOW(), INTERVAL 1 HOUR)
";
$conn->query($autoCompleteQuery);$uploadsDir = dirname(__DIR__) . '/uploads/';
$uploadsWeb = '/cafe/uploads/';

// ensure table pictures upload folder exists
if (!is_dir($uploadsDir . 'tables')) {
    @mkdir($uploadsDir . 'tables', 0755, true);
}

// Handle AJAX requests
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    header('Content-Type: application/json');
    $action = $_POST['action'];

    if ($action === 'add_table') {
        $table_number = trim($_POST['table_number'] ?? '');
        $capacity = intval($_POST['capacity'] ?? 0);
        $reservation_fee = floatval($_POST['reservation_fee'] ?? 0);
        $table_type = $_POST['table_type'] ?? 'indoor';

        if (empty($table_number) || $capacity <= 0) {
            echo json_encode(['success' => false, 'error' => 'Invalid table data']);
            exit;
        }

        if (!in_array($table_type, ['indoor', 'outdoor'])) {
            echo json_encode(['success' => false, 'error' => 'Invalid table type']);
            exit;
        }

        $picture = null;

        // Handle picture upload (optional)
        if (isset($_FILES['picture']) && $_FILES['picture']['error'] === UPLOAD_ERR_OK) {
            $file = $_FILES['picture'];
            $allowedTypes = ['image/jpeg', 'image/jpg', 'image/png', 'image/gif'];
            $maxSize = 5 * 1024 * 1024; // 5MB

            if (!in_array($file['type'], $allowedTypes)) {
                echo json_encode(['success' => false, 'error' => 'Invalid file type. Only JPG, PNG, and GIF are allowed.']);
                exit;
            }

            if ($file['size'] > $maxSize) {
                echo json_encode(['success' => false, 'error' => 'File size too large. Maximum 5MB allowed.']);
                exit;
            }

            $ext = pathinfo($file['name'], PATHINFO_EXTENSION);
            $filename = $table_number . '_' . time() . '.' . $ext;
            $filepath = $uploadsDir . 'tables/' . $filename;

            if (move_uploaded_file($file['tmp_name'], $filepath)) {
                $picture = 'tables/' . $filename;
            } else {
                echo json_encode(['success' => false, 'error' => 'Failed to upload picture.']);
                exit;
            }
        }

        $stmt = $conn->prepare("INSERT INTO cafe_tables (table_number, capacity, reservation_fee, table_type, picture) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("sidss", $table_number, $capacity, $reservation_fee, $table_type, $picture);

        if ($stmt->execute()) {
            $inserted_id = $stmt->insert_id;
            if ($inserted_id > 0) {
                echo json_encode(['success' => true, 'message' => 'Table added successfully', 'id' => $inserted_id]);
            } else {
                echo json_encode(['success' => false, 'error' => 'Table was not inserted']);
            }
        } else {
            echo json_encode(['success' => false, 'error' => 'Database error: ' . $stmt->error]);
        }
        $stmt->close();
        exit;
    }

    if ($action === 'delete_table') {
        $table_id = intval($_POST['table_id'] ?? 0);

        $stmt = $conn->prepare("DELETE FROM cafe_tables WHERE id = ?");
        $stmt->bind_param("i", $table_id);

        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => 'Table deleted successfully']);
        } else {
            echo json_encode(['success' => false, 'error' => $conn->error]);
        }
        exit;

    } elseif ($_POST['action'] === 'add_reservation') {
        // Add new reservation
        $table_id = intval($_POST['table_id']);
        $customer_name = trim($_POST['customer_name']);
        $customer_contact = trim($_POST['customer_contact'] ?? '');
        $reservation_date = $_POST['reservation_date'];
        $reservation_time = $_POST['reservation_time'];
        $number_of_guests = intval($_POST['number_of_guests']);
        $notes = trim($_POST['notes'] ?? '');
        $staff_name = trim($_POST['staff_name']);

        // Validate required fields
        if (empty($table_id) || empty($customer_name) || empty($reservation_date) || empty($reservation_time) || $number_of_guests < 1) {
            echo json_encode(['success' => false, 'error' => 'Please fill in all required fields']);
            exit;
        }

        // Check if table exists and has capacity
        $stmt = $conn->prepare("SELECT capacity FROM cafe_tables WHERE id = ?");
        $stmt->bind_param("i", $table_id);
        $stmt->execute();
        $result = $stmt->get_result();

        if ($result->num_rows === 0) {
            echo json_encode(['success' => false, 'error' => 'Selected table does not exist']);
            exit;
        }

        $table = $result->fetch_assoc();
        if ($number_of_guests > $table['capacity']) {
            echo json_encode(['success' => false, 'error' => 'Number of guests exceeds table capacity']);
            exit;
        }

        // Check for conflicting reservations
        // Convert time to HH:MM format for comparison
        $timeFormatted = date('H:i', strtotime($reservation_time));
        $stmt = $conn->prepare("SELECT r.id FROM table_reservations r WHERE r.table_id = ? AND r.reservation_date = ? AND TIME_FORMAT(r.reservation_time, '%H:%i') = ? AND r.status != 'cancelled'");
        $stmt->bind_param("iss", $table_id, $reservation_date, $timeFormatted);
        $stmt->execute();
        $conflictResult = $stmt->get_result();

        if ($conflictResult->num_rows > 0) {
            echo json_encode(['success' => false, 'error' => 'This table is already reserved for the selected date and time']);
            exit;
        }

        // Insert reservation
        $stmt = $conn->prepare("INSERT INTO table_reservations (table_id, customer_name, customer_contact, reservation_date, reservation_time, number_of_guests, status, notes, staff_name) VALUES (?, ?, ?, ?, ?, ?, 'confirmed', ?, ?)");
        $stmt->bind_param("issssiss", $table_id, $customer_name, $customer_contact, $reservation_date, $reservation_time, $number_of_guests, $notes, $staff_name);

        if ($stmt->execute()) {
            $newReservationId = $conn->insert_id;
            echo json_encode([
                'success' => true, 
                'message' => 'Reservation created successfully',
                'reservation' => [
                    'id' => $newReservationId,
                    'table_id' => $table_id,
                    'customer_name' => $customer_name,
                    'customer_contact' => $customer_contact,
                    'reservation_date' => $reservation_date,
                    'reservation_time' => $timeFormatted, // Use formatted time for consistency
                    'number_of_guests' => $number_of_guests,
                    'status' => 'confirmed',
                    'notes' => $notes,
                    'staff_name' => $staff_name,
                    'table_number' => '' // Will be set by JavaScript
                ]
            ]);
        } else {
            echo json_encode(['success' => false, 'error' => $conn->error]);
        }
        exit;

    } elseif ($_POST['action'] === 'delete_reservation') {
        // Delete reservation
        $reservation_id = intval($_POST['reservation_id']);

        $stmt = $conn->prepare("DELETE FROM table_reservations WHERE id = ?");
        $stmt->bind_param("i", $reservation_id);

        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => 'Reservation deleted successfully']);
        } else {
            echo json_encode(['success' => false, 'error' => $conn->error]);
        }
        exit;

    } elseif ($_POST['action'] === 'complete_reservation') {
        // Mark reservation as completed
        $reservation_id = intval($_POST['reservation_id']);

        $stmt = $conn->prepare("UPDATE table_reservations SET status = 'completed' WHERE id = ?");
        $stmt->bind_param("i", $reservation_id);

        if ($stmt->execute()) {
            echo json_encode(['success' => true, 'message' => 'Reservation marked as completed']);
        } else {
            echo json_encode(['success' => false, 'error' => $conn->error]);
        }
        exit;

    } elseif ($_POST['action'] === 'approve_pending_reservation') {
        $reservation_id = $_POST['reservation_id'] ?? '';

        if (empty($reservation_id)) {
            echo json_encode(['success' => false, 'message' => 'Reservation ID is required']);
            exit;
        }

        // Find the JSON file
        $pending_dir = '../uploads/table_reservation_pending/';
        $json_files = glob($pending_dir . '*.json');

        $found = false;
        foreach ($json_files as $json_file) {
            $json_data = json_decode(file_get_contents($json_file), true);
            if ($json_data && $json_data['id'] === $reservation_id && $json_data['status'] === 'pending') {
                // Move to database
                $stmt = $conn->prepare("INSERT INTO table_reservations (table_id, customer_name, customer_contact, reservation_date, reservation_time, number_of_guests, status, notes, staff_name, created_at) VALUES (?, ?, ?, ?, ?, ?, 'confirmed', ?, ?, ?)");
                $stmt->bind_param("issssisss", $json_data['table_id'], $json_data['customer_name'], $json_data['customer_contact'], $json_data['reservation_date'], $json_data['reservation_time'], $json_data['number_of_guests'], $json_data['notes'], $staff_name, $json_data['created_at']);

                if ($stmt->execute()) {
                    // Delete the JSON file
                    unlink($json_file);
                    echo json_encode(['success' => true, 'message' => 'Reservation approved successfully']);
                    $found = true;
                } else {
                    echo json_encode(['success' => false, 'message' => 'Failed to save reservation to database']);
                }
                break;
            }
        }

        if (!$found) {
            echo json_encode(['success' => false, 'message' => 'Reservation not found']);
        }
        exit;

    } elseif ($_POST['action'] === 'reject_pending_reservation') {
        $reservation_id = $_POST['reservation_id'] ?? '';

        if (empty($reservation_id)) {
            echo json_encode(['success' => false, 'message' => 'Reservation ID is required']);
            exit;
        }

        // Find and delete the JSON file
        $pending_dir = '../uploads/table_reservation_pending/';
        $json_files = glob($pending_dir . '*.json');

        $found = false;
        foreach ($json_files as $json_file) {
            $json_data = json_decode(file_get_contents($json_file), true);
            if ($json_data && $json_data['id'] === $reservation_id && $json_data['status'] === 'pending') {
                unlink($json_file);
                echo json_encode(['success' => true, 'message' => 'Reservation rejected']);
                $found = true;
                break;
            }
        }

        if (!$found) {
            echo json_encode(['success' => false, 'message' => 'Reservation not found']);
        }
        exit;
    }
}

// Get tables data
$tables = [];
$tablesResult = $conn->query("SELECT * FROM cafe_tables ORDER BY table_number");
while ($row = $tablesResult->fetch_assoc()) {
    $tables[] = $row;
}

// Get reservations data with table information
$reservations = [];
$reservationsQuery = "
    SELECT r.*, t.table_number, TIME_FORMAT(r.reservation_time, '%H:%i') as reservation_time_formatted
    FROM table_reservations r
    LEFT JOIN cafe_tables t ON r.table_id = t.id
    WHERE r.status = 'confirmed'
    ORDER BY r.reservation_date DESC, r.reservation_time DESC
";
$reservationsResult = $conn->query($reservationsQuery);
while ($row = $reservationsResult->fetch_assoc()) {
    $row['reservation_time'] = $row['reservation_time_formatted']; // Use formatted time for comparison
    unset($row['reservation_time_formatted']);
    $reservations[] = $row;
}

// Load pending reservations from JSON files (for notifications only, not for calendar)
$pending_reservations = [];
$pending_dir = '../uploads/table_reservation_pending/';
if (is_dir($pending_dir)) {
    $json_files = glob($pending_dir . '*.json');
    foreach ($json_files as $json_file) {
        $json_data = json_decode(file_get_contents($json_file), true);
        if ($json_data && isset($json_data['status']) && $json_data['status'] === 'pending') {
            // Get table information
            $table_query = "SELECT table_number FROM cafe_tables WHERE id = ?";
            $stmt = $conn->prepare($table_query);
            $stmt->bind_param("i", $json_data['table_id']);
            $stmt->execute();
            $table_result = $stmt->get_result();
            $table_info = $table_result->fetch_assoc();
            $stmt->close();

            $json_data['table_number'] = $table_info ? $table_info['table_number'] : 'Unknown';
            $json_data['source'] = 'json'; // Mark as from JSON file
            $pending_reservations[] = $json_data;
        }
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Table & Reservation Management</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css" rel="stylesheet">
    <style>
        body {
            font-family: 'Poppins', sans-serif;
            background: linear-gradient(135deg, #d8f3dc, #b7e4c7, #95d5b2);
            background-attachment: fixed;
            min-height: 100vh;
            margin: 0;
            padding: 0;
        }

        .header {
            background: rgba(255, 255, 255, 0.95);
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
            padding: 15px 0;
            text-align: center;
            color: #145a32;
            border-bottom: 3px solid #81c784;
            position: sticky;
            top: 0;
            z-index: 1000;
            backdrop-filter: blur(10px);
        }

        .header .logo {
            display: inline-flex;
            align-items: center;
            gap: 15px;
            font-size: 24px;
            font-weight: 700;
        }

        .header .logo img {
            width: 45px;
            height: 45px;
            border-radius: 50%;
            object-fit: cover;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.15);
            transition: transform 0.3s ease;
        }

        .header .logo img:hover {
            transform: scale(1.05);
        }

        .header-info {
            position: absolute;
            right: 20px;
            top: 50%;
            transform: translateY(-50%);
            display: flex;
            align-items: center;
            gap: 15px;
        }

        .staff-name {
            font-size: 16px;
            font-weight: 600;
            color: #145a32;
        }

        .back-btn {
            border-color: #81c784;
            color: #145a32;
            font-weight: 600;
            transition: all 0.3s ease;
        }

        .back-btn:hover {
            background-color: #81c784;
            border-color: #66bb6a;
            color: white;
            transform: translateY(-1px);
        }

        .card {
            background: rgba(255, 255, 255, 0.95);
            border: none;
            border-radius: 15px;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.1);
            margin-bottom: 20px;
            transition: transform 0.3s ease, box-shadow 0.3s ease;
            overflow: hidden;
        }

        .card:hover {
            transform: translateY(-2px);
            box-shadow: 0 12px 35px rgba(0, 0, 0, 0.15);
        }

        .card-header {
            background: linear-gradient(135deg, #81c784, #66bb6a);
            border: none;
            padding: 15px 20px;
            font-weight: 600;
        }

        .card-header.bg-primary {
            background: linear-gradient(135deg, #2196f3, #1976d2);
        }

        .btn-primary {
            background: linear-gradient(135deg, #81c784, #66bb6a);
            border: none;
            border-radius: 25px;
            padding: 10px 20px;
            font-weight: 600;
            transition: all 0.3s ease;
        }

        .btn-primary:hover {
            background: linear-gradient(135deg, #66bb6a, #4caf50);
            transform: translateY(-2px);
            box-shadow: 0 6px 15px rgba(102, 187, 106, 0.4);
        }

        .btn-danger {
            background: linear-gradient(135deg, #ef5350, #f44336);
            border: none;
        }

        .container-fluid {
            padding: 20px;
            animation: fadeInUp 0.6s ease-out;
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

        .card-body {
            padding: 20px;
        }

        .table-responsive {
            border-radius: 10px;
            overflow: hidden;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.05);
        }

        .btn-sm {
            padding: 6px 12px;
            font-size: 0.85em;
        }

        .modal-body {
            padding: 25px;
        }

        .badge {
            font-size: 0.75em;
            padding: 6px 10px;
            border-radius: 15px;
            font-weight: 600;
        }

        .bg-info {
            background: linear-gradient(135deg, #17a2b8, #138496) !important;
        }

        .bg-warning {
            background: linear-gradient(135deg, #ffc107, #e0a800) !important;
            color: #212529 !important;
        }

        .table-picture {
            width: 60px;
            height: 60px;
            object-fit: cover;
            border-radius: 8px;
            border: 2px solid #e9ecef;
            transition: transform 0.3s ease;
        }

        .table-picture:hover {
            transform: scale(1.1);
        }

        .no-picture {
            width: 60px;
            height: 60px;
            border: 2px dashed #dee2e6;
            border-radius: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            color: #6c757d;
            font-size: 20px;
        }

        .form-control[type="file"] {
            padding: 8px;
        }

        .form-control[type="file"]:focus {
            border-color: #81c784;
            box-shadow: 0 0 0 0.2rem rgba(129, 199, 132, 0.25);
        }

        /* Card-based table design */
        .tables-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
            gap: 20px;
            margin-top: 20px;
        }

        .table-card {
            background: #ffffff;
            border-radius: 14px;
            box-shadow: 0 8px 18px rgba(0,0,0,0.08);
            padding: 15px;
            text-align: center;
            transition: transform .18s ease;
            border: 1px solid #cce3de;
            cursor: pointer;
            display: flex;
            flex-direction: column;
        }

        .table-card:hover {
            transform: translateY(-6px);
            box-shadow: 0 14px 24px rgba(82,183,136,0.18);
        }

        .table-card img {
            width: 100%;
            height: 160px;
            object-fit: cover;
            border-radius: 12px;
            background: #f3f3f3;
        }

        .table-card h6 {
            margin: 10px 0 4px;
            color: #2d6a4f;
            font-weight: 600;
        }

        .table-card .table-info {
            color: #2d6a4f;
            margin: 0;
            font-size: 13px;
        }

        .add-table-card {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            border: 3px dashed #52b788;
            border-radius: 20px;
            background: linear-gradient(135deg, #f8fff9 0%, #e8f5ea 100%);
            padding: 30px 20px;
            font-weight: 700;
            color: #2d6a4f;
            transition: all 0.4s ease;
            min-height: 220px;
            position: relative;
            overflow: hidden;
            cursor: pointer;
            box-shadow: 0 4px 15px rgba(82, 183, 136, 0.1);
        }

        .add-table-card::before {
            content: '';
            position: absolute;
            top: -50%;
            left: -50%;
            width: 200%;
            height: 200%;
            background: linear-gradient(45deg, transparent, rgba(82, 183, 136, 0.1), transparent);
            transform: rotate(45deg);
            transition: all 0.6s ease;
            opacity: 0;
        }

        .add-table-card:hover {
            background: linear-gradient(135deg, #d9f7e3 0%, #c7f0d1 100%);
            transform: translateY(-5px) scale(1.02);
            border-color: #4caf50;
            box-shadow: 0 8px 25px rgba(82, 183, 136, 0.3);
        }

        .add-table-card:hover::before {
            opacity: 1;
            animation: shimmer 1.5s ease-in-out;
        }

        @keyframes shimmer {
            0% { transform: translateX(-100%) translateY(-100%) rotate(45deg); }
            100% { transform: translateX(100%) translateY(100%) rotate(45deg); }
        }

        .add-table-card i {
            font-size: 56px;
            margin-bottom: 15px;
            color: #52b788;
            transition: all 0.3s ease;
            filter: drop-shadow(0 2px 4px rgba(82, 183, 136, 0.3));
        }

        .add-table-card:hover i {
            color: #4caf50;
            transform: scale(1.1) rotate(90deg);
        }

        .add-table-card div:first-of-type {
            font-size: 18px;
            margin-bottom: 8px;
            text-shadow: 0 1px 2px rgba(0, 0, 0, 0.1);
        }

        .small-note {
            font-size: 13px;
            color: #6b8e23;
            margin-top: 8px;
            font-weight: 500;
            opacity: 0.8;
            transition: opacity 0.3s ease;
        }

        .add-table-card:hover .small-note {
            opacity: 1;
        }

        /* Modal Styles */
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
            z-index: 1000;
            animation: fadeIn 0.3s ease-out;
        }

        @keyframes fadeIn {
            from { opacity: 0; }
            to { opacity: 1; }
        }

        .modal-content {
            background: linear-gradient(135deg, #ffffff 0%, #f8fff9 100%);
            border-radius: 20px;
            width: 480px;
            max-width: 90%;
            max-height: none;
            overflow-y: visible;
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

        .add-table-modal {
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

        .add-table-form {
            padding: 25px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 20px;
        }

        .form-group {
            display: flex;
            flex-direction: column;
        }

        .form-group label {
            font-weight: 600;
            color: #2d6a4f;
            margin-bottom: 8px;
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
        }

        .form-group input,
        .form-group select {
            padding: 12px 15px;
            border: 2px solid #e8f5ea;
            border-radius: 10px;
            font-size: 14px;
            transition: all 0.3s ease;
            background: white;
        }

        .form-group textarea {
            padding: 12px 15px;
            border: 2px solid #e8f5ea;
            border-radius: 10px;
            font-size: 14px;
            transition: all 0.3s ease;
            background: white;
            resize: vertical;
            min-height: 80px;
        }

        .form-group input:focus,
        .form-group select:focus,
        .form-group textarea:focus {
            outline: none;
            border-color: #52b788;
            box-shadow: 0 0 0 3px rgba(82, 183, 136, 0.1);
        }

        .form-group input::placeholder {
            color: #aaa;
        }

        .file-upload-group {
            margin-bottom: 20px;
        }

        .file-upload-area {
            position: relative;
            border: 2px dashed #52b788;
            border-radius: 12px;
            padding: 20px;
            text-align: center;
            background: #f8fff9;
            transition: all 0.3s ease;
            cursor: pointer;
            margin-bottom: 10px;
        }

        .file-upload-area:hover {
            border-color: #4caf50;
            background: #e8f5ea;
        }

        .file-input {
            position: absolute;
            width: 100%;
            height: 100%;
            opacity: 0;
            cursor: pointer;
        }

        .file-upload-content {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
        }

        .file-upload-content i {
            font-size: 32px;
            color: #52b788;
        }

        .upload-text {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .primary-text {
            font-weight: 600;
            color: #2d6a4f;
        }

        .secondary-text {
            font-size: 12px;
            color: #6b8e23;
        }

        .file-info {
            font-size: 12px;
            color: #6b8e23;
            display: flex;
            align-items: center;
            gap: 5px;
            justify-content: center;
        }

        .modal-actions {
            display: flex;
            justify-content: flex-end;
            gap: 15px;
            padding-top: 15px;
            border-top: 1px solid #e8f5ea;
        }

        .table-details-actions {
            justify-content: center !important;
            padding-top: 10px !important;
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

        .btn-primary {
            background: linear-gradient(135deg, #81c784 0%, #66bb6a 100%);
            color: white;
            box-shadow: 0 4px 15px rgba(129, 199, 132, 0.3);
        }

        .btn-primary:hover {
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

        /* Table Details Modal Styles */
        .table-details-modal {
            max-width: 500px;
            padding: 0;
        }

        .table-details-content {
            padding: 30px;
        }

        .table-image-section {
            text-align: center;
            margin-bottom: 25px;
        }

        .table-image-container {
            position: relative;
            display: inline-block;
        }

        .table-image-container img {
            width: 140px;
            height: 140px;
            object-fit: cover;
            border-radius: 20px;
            border: 4px solid #e8f5ea;
            box-shadow: 0 8px 25px rgba(0, 0, 0, 0.1);
            transition: all 0.3s ease;
        }

        .table-image-container img:hover {
            transform: scale(1.05);
            box-shadow: 0 12px 35px rgba(0, 0, 0, 0.15);
        }

        .image-placeholder {
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 100%;
            background: linear-gradient(135deg, #f5f5f5 0%, #e8e8e8 100%);
            border-radius: 20px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            color: #999;
            border: 4px solid #e8f5ea;
        }

        .image-placeholder i {
            font-size: 32px;
            margin-bottom: 5px;
        }

        .image-placeholder span {
            font-size: 12px;
            font-weight: 500;
        }

        .table-info-section {
            text-align: center;
        }

        .table-title {
            margin-bottom: 25px;
        }

        .table-title h3 {
            color: #2d6a4f;
            font-size: 28px;
            font-weight: 700;
            margin: 0 0 10px 0;
            text-shadow: 0 2px 4px rgba(0, 0, 0, 0.1);
        }

        .table-type-badge {
            display: inline-block;
            padding: 6px 16px;
            background: linear-gradient(135deg, #81c784 0%, #66bb6a 100%);
            color: white;
            border-radius: 20px;
            font-size: 12px;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            box-shadow: 0 4px 15px rgba(129, 199, 132, 0.3);
        }

        .table-details-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 20px;
            margin-bottom: 30px;
        }

        .detail-item {
            display: flex;
            align-items: center;
            gap: 15px;
            padding: 15px;
            background: #f8fff9;
            border-radius: 12px;
            border: 2px solid #e8f5ea;
            transition: all 0.3s ease;
        }

        .detail-item:hover {
            background: #e8f5ea;
            border-color: #52b788;
            transform: translateY(-2px);
            box-shadow: 0 6px 20px rgba(82, 183, 136, 0.15);
        }

        .detail-icon {
            width: 45px;
            height: 45px;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            color: white;
            background: linear-gradient(135deg, #52b788 0%, #4caf50 100%);
            box-shadow: 0 4px 15px rgba(82, 183, 136, 0.3);
        }

        .detail-content {
            flex: 1;
        }

        .detail-label {
            display: block;
            font-size: 11px;
            color: #6b8e23;
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            margin-bottom: 2px;
        }

        .detail-value {
            display: block;
            font-size: 16px;
            font-weight: 700;
            color: #2d6a4f;
        }

        /* Status specific styling */
        #statusIcon {
            color: #4caf50;
        }

        #tableDetailStatus {
            color: #4caf50;
        }

        /* Add Reservation Modal Styles */
        .add-reservation-modal {
            max-width: 700px;
            width: 95%;
            max-width: min(700px, 95vw);
            padding: 0;
        }

        .add-reservation-form {
            padding: 25px;
        }

        .form-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 20px;
            margin-bottom: 20px;
        }

        .form-group input:disabled,
        .form-group select:disabled,
        .form-group textarea:disabled,
        .form-group input[readonly],
        .form-group select[readonly],
        .form-group textarea[readonly] {
            background-color: #f8f9fa;
            color: #6c757d;
            cursor: not-allowed;
            opacity: 0.7;
            border: 2px solid #e9ecef;
        }

        .form-group select[readonly] {
            background-image: none; /* Remove dropdown arrow for readonly select */
        }

        /* Responsive design for smaller screens */
        @media (max-width: 768px) {
            .add-reservation-modal {
                max-width: 95vw;
                width: 95vw;
            }

            .form-grid {
                grid-template-columns: 1fr;
                gap: 15px;
            }

            .add-reservation-form {
                padding: 20px;
            }
        }

        .coming-soon {
            text-align: center;
            padding: 40px 20px;
            color: #666;
        }

        .coming-soon i {
            font-size: 48px;
            margin-bottom: 20px;
            color: #ccc;
        }

        .coming-soon h3 {
            margin-bottom: 15px;
            color: #999;
        }

        /* Table Selection Styles */
        .tables-selection-section {
            margin-bottom: 20px;
        }

        /* Calendar Styles */
        .reservations-calendar-container {
            display: flex;
            gap: 20px;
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

        .time-slot.reserved {
            background: #ffebee;
            color: #c62828;
            border-color: #ffcdd2;
            cursor: pointer;
        }

        .time-slot.reserved:hover {
            background: #ef5350;
            color: white;
            transform: translateY(-2px);
        }

        .time-slot.disabled {
            background: #f8f9fa;
            color: #6c757d;
            border-color: #dee2e6;
            cursor: not-allowed;
            opacity: 0.6;
        }

        .time-slot.completed {
            background-color: #28a745;
            color: white;
            border: 2px solid #218838;
        }
        .time-slot.completed:hover {
            background-color: #218838;
        }

        .reservation-details {
            background: white;
            border-radius: 12px;
            padding: 20px;
            border: 2px solid #e8f5ea;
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

        @media (max-width: 768px) {
            .reservations-calendar-container {
                flex-direction: column;
            }
        }

        /* Tab styling */
        .tabs {
            display: flex;
            background: rgba(255, 255, 255, 0.9);
            border-radius: 12px;
            padding: 5px;
            margin-bottom: 20px;
            box-shadow: 0 4px 15px rgba(0, 0, 0, 0.1);
        }

        @media (max-width: 768px) {
            .tabs {
                flex-direction: column;
                gap: 5px;
            }

            .tab-button {
                padding: 15px 20px;
                font-size: 16px;
            }
        }

        .tab-button {
            flex: 1;
            padding: 12px 20px;
            border: none;
            background: transparent;
            color: #666;
            font-weight: 600;
            border-radius: 8px;
            cursor: pointer;
            transition: all 0.3s ease;
            font-size: 14px;
        }

        .tab-button.active {
            background: linear-gradient(135deg, #81c784, #66bb6a);
            color: white;
            box-shadow: 0 2px 8px rgba(129, 199, 132, 0.3);
        }

        .tab-button:hover:not(.active) {
            background: rgba(129, 199, 132, 0.1);
            color: #2d6a4f;
        }

        .tab-content {
            display: none;
        }

        .tab-content.active {
            display: block;
        }

        .coming-soon {
            text-align: center;
            padding: 50px 20px;
            color: #666;
        }

        .coming-soon i {
            font-size: 64px;
            color: #81c784;
            margin-bottom: 20px;
        }

        .coming-soon h3 {
            color: #2d6a4f;
            margin-bottom: 15px;
        }

        /* Notification Styles */
        .notifications-list {
            max-height: 400px;
            overflow-y: auto;
        }

        .notification-item {
            background: #f8f9fa;
            border: 1px solid #e9ecef;
            border-radius: 8px;
            padding: 15px;
            margin-bottom: 15px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.1);
        }

        .notification-header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 10px;
            border-bottom: 1px solid #dee2e6;
            padding-bottom: 8px;
        }

        .notification-header strong {
            color: #2d6a4f;
            font-size: 16px;
        }

        .notification-body p {
            margin: 5px 0;
            font-size: 14px;
            color: #495057;
        }

        .notification-actions {
            margin-top: 15px;
            display: flex;
            gap: 10px;
            justify-content: flex-end;
        }

        .notification-actions .btn {
            padding: 6px 12px;
            font-size: 12px;
        }
    </style>
</head>
<body>
    <div class="header">
        <div class="logo">
            <img src="../uploads/logo.jpg" alt="Mi Amore Cafe Logo" onerror="this.style.display='none'">
            <span>Table & Reservation Management</span>
        </div>
        <div class="header-info">
            <?php if (!$view_only): ?>
            <span class="staff-name">Welcome, <?php echo htmlspecialchars($staff_name); ?>!</span>
            <a href="../staff_dashboard.php" class="btn btn-outline-primary btn-sm back-btn">
                <i class="fas fa-arrow-left"></i> Back to Dashboard
            </a>
            <?php endif; ?>
        </div>
    </div>

    <div class="container-fluid mt-4">
        <!-- Tab Navigation -->
        <div class="tabs">
            <button class="tab-button active" onclick="openTab('tables')">
                <i class="fas fa-chair"></i> Table Management
            </button>
            <button class="tab-button" onclick="openTab('reservations')">
                <i class="fas fa-calendar-check"></i> Reservations
            </button>
        </div>

        <!-- Tables Management Tab -->
        <div id="tables-tab" class="tab-content active">
            <div class="card">
                <div class="card-header bg-success text-white">
                    <h5 class="mb-0"><i class="fas fa-chair"></i> Tables Management</h5>
                </div>
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h6 class="mb-0">Current Tables: <span class="badge bg-primary"><?php echo count($tables); ?></span></h6>
                        <small class="text-muted">Click on any table to view details</small>
                    </div>
                    <div class="tables-grid" id="tablesGrid">
                        <?php if (!$view_only): ?>
                        <!-- Add Table Card -->
                        <div class="add-table-card" onclick="openAddTableModal()">
                            <i class="fas fa-plus-circle"></i>
                            <div>Add New Table</div>
                            <div class="small-note">✨ Click to create a new table</div>
                        </div>
                        <?php endif; ?>

                        <!-- Table Cards -->
                        <?php foreach ($tables as $table): ?>
                        <div class="table-card" onclick="openTableDetails(<?php echo $table['id']; ?>)">
                            <?php if ($table['picture']): ?>
                                <img src="<?php echo $uploadsWeb . $table['picture']; ?>" alt="Table <?php echo htmlspecialchars($table['table_number']); ?>">
                            <?php else: ?>
                                <div style="width: 100%; height: 160px; background: #f3f3f3; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                                    <i class="fas fa-image" style="font-size: 48px; color: #dee2e6;"></i>
                                </div>
                            <?php endif; ?>
                            <h6><?php echo htmlspecialchars($table['table_number']); ?></h6>
                            <p class="table-info">
                                <i class="fas fa-<?php echo $table['table_type'] === 'outdoor' ? 'sun' : 'home'; ?>"></i>
                                <?php echo ucfirst($table['table_type']); ?> •
                                <?php echo $table['capacity']; ?> seats •
                                ₱<?php echo number_format($table['reservation_fee'], 2); ?>
                            </p>
                            <div style="margin-top: 8px;">
                                <span class="badge bg-success">
                                    Available
                                </span>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
        </div>

        <!-- Reservations Management Tab -->
        <div id="reservations-tab" class="tab-content">
            <div class="card">
                <div class="card-header bg-primary text-white d-flex justify-content-between align-items-center">
                    <h5 class="mb-0"><i class="fas fa-calendar-check"></i> Reservations Management</h5>
                    <?php if (!$view_only): ?>
                    <button class="btn btn-light btn-sm" onclick="openNotificationModal()">
                        <i class="fas fa-bell"></i> Notifications
                    </button>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <!-- Tables Selection Section -->
                    <div id="tablesSelection" class="tables-selection-section">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <h6 class="mb-0">Select a Table: <span class="badge bg-primary"><?php echo count($tables); ?> available</span></h6>
                        </div>
                        <div class="tables-grid" id="reservationTablesGrid">
                            <?php foreach ($tables as $table): ?>
                            <div class="table-card" onclick="selectTableForReservations(<?php echo $table['id']; ?>)">
                                <?php if ($table['picture']): ?>
                                <img src="<?php echo $uploadsWeb . $table['picture']; ?>" alt="Table <?php echo htmlspecialchars($table['table_number']); ?>">
                                <?php else: ?>
                                <div style="width: 100%; height: 160px; background: #f3f3f3; border-radius: 12px; display: flex; align-items: center; justify-content: center;">
                                    <i class="fas fa-image" style="font-size: 48px; color: #dee2e6;"></i>
                                </div>
                                <?php endif; ?>
                                <h6><?php echo htmlspecialchars($table['table_number']); ?></h6>
                                <p class="table-info">
                                    <i class="fas fa-<?php echo $table['table_type'] === 'outdoor' ? 'sun' : 'home'; ?>"></i>
                                    <?php echo ucfirst($table['table_type']); ?> •
                                    <i class="fas fa-users"></i>
                                    <?php echo $table['capacity']; ?> seats
                                </p>
                            </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <!-- Calendar Section (hidden initially) -->
                    <div class="reservations-calendar-container" id="reservationsCalendar" style="display: none;">
                        <!-- Calendar Section -->
                        <div class="calendar-section">
                            <div class="calendar-header">
                                <div style="display: flex; align-items: center; gap: 10px;">
                                    <button class="btn btn-outline-primary btn-sm" onclick="backToTablesSelection()" title="Back to Tables">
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
                            <div id="selectedDateInfo" class="selected-date-info">
                                <h6><i class="fas fa-calendar-day"></i> Select a date to view available times</h6>
                            </div>
                            <div id="timeSlotsContainer" class="time-slots-container" style="display: none;">
                                <h6 id="timeSlotsDate" class="time-slots-date"></h6>
                                <div id="timeSlotsGrid" class="time-slots-grid">
                                    <!-- Time slots will be populated by JavaScript -->
                                </div>
                            </div>
                            <div id="reservationDetails" class="reservation-details" style="display: none;">
                                <h6><i class="fas fa-info-circle"></i> Reservation Details</h6>
                                <div id="reservationDetailsContent" class="reservation-details-content">
                                    <!-- Reservation details will be populated by JavaScript -->
                                </div>
                                <div class="reservation-actions">
                                    <!-- Actions will be populated by JavaScript -->
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Add Table Modal -->
    <div id="addTableModal" class="modal-overlay">
        <div class="modal-content add-table-modal">
            <div class="modal-header">
                <h5><i class="fas fa-plus-circle"></i> Add New Table</h5>
                <button type="button" class="close-btn" onclick="closeAddTableModal()">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <form id="addTableForm" class="add-table-form">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="table_number">
                            <i class="fas fa-hashtag"></i> Table Number
                        </label>
                        <input id="table_number" name="table_number" type="text" placeholder="e.g., T1, A5, VIP-01" required>
                    </div>

                    <div class="form-group">
                        <label for="capacity">
                            <i class="fas fa-users"></i> Capacity
                        </label>
                        <input id="capacity" name="capacity" type="number" placeholder="Number of seats" min="1" required>
                    </div>

                    <div class="form-group">
                        <label for="reservation_fee">
                            <i class="fas fa-peso-sign"></i> Reservation Fee
                        </label>
                        <input id="reservation_fee" name="reservation_fee" type="number" placeholder="0.00" min="0" step="0.01" required>
                    </div>

                    <div class="form-group">
                        <label for="table_type">
                            <i class="fas fa-map-marker-alt"></i> Table Type
                        </label>
                        <select id="table_type" name="table_type" required>
                            <option value="indoor">🏠 Indoor</option>
                            <option value="outdoor">🌳 Outdoor</option>
                        </select>
                    </div>
                </div>

                <div class="form-group file-upload-group">
                    <label for="picture">
                        <i class="fas fa-camera"></i> Table Picture
                    </label>
                    <div class="file-upload-area">
                        <input id="picture" name="picture" type="file" accept="image/*" class="file-input">
                        <div class="file-upload-content">
                            <i class="fas fa-cloud-upload-alt"></i>
                            <div class="upload-text">
                                <span class="primary-text">Choose table image</span>
                                <span class="secondary-text">or drag and drop</span>
                            </div>
                        </div>
                    </div>
                    <div class="file-info">
                        <i class="fas fa-info-circle"></i> Picture is optional. Accepted: JPG, PNG, GIF (Max 5MB)
                    </div>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeAddTableModal()">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-plus"></i> Add Table
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Table Details Modal -->
    <div id="tableDetailsModal" class="modal-overlay">
        <div class="modal-content table-details-modal">
            <div class="modal-header">
                <h5><i class="fas fa-info-circle"></i> Table Details</h5>
                <button type="button" class="close-btn" onclick="closeTableDetails()">
                    <i class="fas fa-times"></i>
                </button>
            </div>

            <div class="table-details-content">
                <div class="table-image-section">
                    <div class="table-image-container">
                        <img id="tableDetailImg" src="" alt="Table Image">
                        <div class="image-placeholder">
                            <i class="fas fa-image"></i>
                            <span>No Image</span>
                        </div>
                    </div>
                </div>

                <div class="table-info-section">
                    <div class="table-title">
                        <h3 id="tableDetailNumber">Table Number</h3>
                        <span id="tableDetailType" class="table-type-badge">Type</span>
                    </div>

                    <div class="table-details-grid">
                        <div class="detail-item">
                            <div class="detail-icon">
                                <i class="fas fa-users"></i>
                            </div>
                            <div class="detail-content">
                                <span class="detail-label">Capacity</span>
                                <span class="detail-value" id="tableDetailCapacity">0</span> seats
                            </div>
                        </div>

                        <div class="detail-item">
                            <div class="detail-icon">
                                <i class="fas fa-peso-sign"></i>
                            </div>
                            <div class="detail-content">
                                <span class="detail-label">Reservation Fee</span>
                                <span class="detail-value">₱<span id="tableDetailFee">0.00</span></span>
                            </div>
                        </div>

                        <div class="detail-item">
                            <div class="detail-icon">
                                <i class="fas fa-circle" id="statusIcon"></i>
                            </div>
                            <div class="detail-content">
                                <span class="detail-label">Status</span>
                                <span class="detail-value" id="tableDetailStatus">Available</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="modal-actions table-details-actions">
                <button type="button" class="btn btn-secondary" onclick="closeTableDetails()">
                    <i class="fas fa-times"></i> Close
                </button>
                <button type="button" class="btn btn-danger" onclick="deleteTableFromModal()">
                    <i class="fas fa-trash-alt"></i> Delete Table
                </button>
            </div>
        </div>
    </div>

    <!-- Add Reservation Modal -->
    <div id="addReservationModal" class="modal-overlay">
        <div class="modal-content add-reservation-modal">
            <div class="modal-header">
                <h5><i class="fas fa-calendar-plus"></i> Add New Reservation</h5>
                <button type="button" class="close-btn" onclick="closeAddReservationModal()">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <form id="addReservationForm" class="add-reservation-form">
                <div class="form-grid">
                    <div class="form-group">
                        <label for="reservation_table_display">
                            <i class="fas fa-chair"></i> Selected Table
                        </label>
                        <input id="reservation_table_display" type="text" readonly style="background-color: #f8f9fa; color: #6c757d; cursor: not-allowed; border: 2px solid #e9ecef;">
                        <input id="reservation_table_id" name="table_id" type="hidden">
                        <small class="text-muted">
                            <i class="fas fa-lock"></i> Table is automatically selected based on your choice
                        </small>
                    </div>

                    <div class="form-group">
                        <label for="customer_name">
                            <i class="fas fa-user"></i> Customer Name
                        </label>
                        <input id="customer_name" name="customer_name" type="text" placeholder="Enter customer name" required>
                    </div>

                    <div class="form-group">
                        <label for="customer_contact">
                            <i class="fas fa-phone"></i> Contact Number
                        </label>
                        <input id="customer_contact" name="customer_contact" type="tel" placeholder="Enter phone number">
                    </div>

                    <div class="form-group">
                        <label for="number_of_guests">
                            <i class="fas fa-users"></i> Number of Guests
                        </label>
                        <input id="number_of_guests" name="number_of_guests" type="number" placeholder="Number of guests" min="1" required>
                    </div>

                    <div class="form-group">
                        <label for="reservation_date">
                            <i class="fas fa-calendar"></i> Reservation Date
                        </label>
                        <input id="reservation_date" name="reservation_date" type="date" min="<?php echo date('Y-m-d'); ?>" required>
                    </div>

                    <div class="form-group">
                        <label for="reservation_time">
                            <i class="fas fa-clock"></i> Reservation Time
                        </label>
                        <input id="reservation_time" name="reservation_time" type="time" required>
                    </div>
                </div>

                <div class="form-group">
                    <label for="reservation_notes">
                        <i class="fas fa-sticky-note"></i> Notes (Optional)
                    </label>
                    <textarea id="reservation_notes" name="notes" rows="3" placeholder="Any special requests or notes..."></textarea>
                </div>

                <div class="modal-actions">
                    <button type="button" class="btn btn-secondary" onclick="closeAddReservationModal()">
                        <i class="fas fa-times"></i> Cancel
                    </button>
                    <button type="submit" class="btn btn-primary">
                        <i class="fas fa-calendar-check"></i> Create Reservation
                    </button>
                </div>
            </form>
        </div>
    </div>

    <!-- Notification Modal -->
    <div id="notificationModal" class="modal-overlay">
        <div class="modal-content">
            <div class="modal-header">
                <h5><i class="fas fa-bell"></i> New Reservation Requests</h5>
                <button type="button" class="close-btn" onclick="closeNotificationModal()">
                    <i class="fas fa-times"></i>
                </button>
            </div>
            <div class="modal-body">
                <div id="notificationContent">
                    <!-- Notifications will be loaded here -->
                </div>
            </div>
            <div class="modal-actions">
                <button type="button" class="btn btn-primary" onclick="closeNotificationModal()">
                    <i class="fas fa-check"></i> Close
                </button>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
        let tablesData = <?php echo json_encode($tables); ?>;
        let reservationsData = <?php echo json_encode($reservations); ?>; // Only confirmed reservations
        let pendingReservationsData = <?php echo json_encode($pending_reservations); ?>; // Pending reservations for notifications
        let selectedTableId = null;
        let viewOnly = <?php echo $view_only ? 'true' : 'false'; ?>;

        // Calendar Variables
        let currentDate = new Date();
        let selectedDate = null;
        let selectedReservation = null;

        // Initialize calendar when reservations tab is opened
        function initializeCalendar() {
            renderCalendar();
        }

        // Render calendar
        function renderCalendar() {
            const calendarDays = document.getElementById('calendarDays');
            const monthYear = document.getElementById('calendarMonthYear');

            // Set month and year header
            const monthNames = ['January', 'February', 'March', 'April', 'May', 'June',
                              'July', 'August', 'September', 'October', 'November', 'December'];
            monthYear.textContent = `${monthNames[currentDate.getMonth()]} ${currentDate.getFullYear()}`;

            // Clear previous days
            calendarDays.innerHTML = '';

            // Get first day of month and last day
            const firstDay = new Date(currentDate.getFullYear(), currentDate.getMonth(), 1);
            const lastDay = new Date(currentDate.getFullYear(), currentDate.getMonth() + 1, 0);
            const today = new Date();

            // Add empty cells for days before first day of month
            for (let i = 0; i < firstDay.getDay(); i++) {
                const emptyDay = document.createElement('div');
                emptyDay.className = 'calendar-day disabled';
                calendarDays.appendChild(emptyDay);
            }

            // Add days of month
            for (let day = 1; day <= lastDay.getDate(); day++) {
                const dayElement = document.createElement('div');
                dayElement.className = 'calendar-day';
                dayElement.textContent = day;

                const currentDay = new Date(currentDate.getFullYear(), currentDate.getMonth(), day);

                // Check if it's today
                if (currentDay.toDateString() === today.toDateString()) {
                    dayElement.classList.add('today');
                }

                // Check if date has CONFIRMED reservations only
                const currentDayString = currentDay.getFullYear() + '-' + 
                                       String(currentDay.getMonth() + 1).padStart(2, '0') + '-' + 
                                       String(currentDay.getDate()).padStart(2, '0');
                
                // Only check reservationsData which contains confirmed reservations only
                let hasConfirmedReservations = false;
                if (reservationsData && Array.isArray(reservationsData)) {
                    hasConfirmedReservations = reservationsData.some(reservation =>
                        reservation &&
                        reservation.reservation_date === currentDayString &&
                        (!selectedTableId || reservation.table_id == selectedTableId)
                    );
                }
                
                if (hasConfirmedReservations) {
                    dayElement.classList.add('has-reservations');
                }

                // Check if date is in the past (disable past dates)
                const todayStart = new Date(today.getFullYear(), today.getMonth(), today.getDate());
                if (currentDay < todayStart) {
                    dayElement.classList.add('disabled');
                } else {
                    // Add click event
                    dayElement.onclick = () => selectDate(currentDay);
                }

                calendarDays.appendChild(dayElement);
            }
        }

        // Navigate to previous month
        function previousMonth() {
            currentDate.setMonth(currentDate.getMonth() - 1);
            renderCalendar();
            clearSelection();
        }

        // Navigate to next month
        function nextMonth() {
            currentDate.setMonth(currentDate.getMonth() + 1);
            renderCalendar();
            clearSelection();
        }

        // Select a date
        function selectDate(date) {
            selectedDate = date;
            selectedReservation = null;

            // Update calendar UI
            document.querySelectorAll('.calendar-day').forEach(day => {
                day.classList.remove('selected');
            });
            event.target.classList.add('selected');

            // Show time slots
            showTimeSlots(date);
        }

        // Clear selection
        function clearSelection() {
            selectedDate = null;
            selectedReservation = null;
            document.querySelectorAll('.calendar-day').forEach(day => {
                day.classList.remove('selected');
            });
            document.getElementById('selectedDateInfo').style.display = 'block';
            document.getElementById('timeSlotsContainer').style.display = 'none';
            document.getElementById('reservationDetails').style.display = 'none';
        }

        // Show time slots for selected date
        function showTimeSlots(date) {
            const dateString = date.getFullYear() + '-' + 
                              String(date.getMonth() + 1).padStart(2, '0') + '-' + 
                              String(date.getDate()).padStart(2, '0');
            const dayOfWeek = date.getDay(); // 0 = Sunday, 1-6 = Monday-Saturday

            // Hide date info and show time slots
            document.getElementById('selectedDateInfo').style.display = 'none';
            document.getElementById('timeSlotsContainer').style.display = 'block';
            document.getElementById('reservationDetails').style.display = 'none';

            // Set date header
            const dateOptions = { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric' };
            document.getElementById('timeSlotsDate').textContent = date.toLocaleDateString('en-US', dateOptions);

            // Generate time slots based on day
            const timeSlots = generateTimeSlots(dayOfWeek);
            const timeSlotsGrid = document.getElementById('timeSlotsGrid');
            timeSlotsGrid.innerHTML = '';

            timeSlots.forEach(slot => {
                const timeSlot = document.createElement('div');
                timeSlot.className = 'time-slot';

                // Check reservation status for this time slot
                const reservation = reservationsData.find(res =>
                    res.reservation_date === dateString &&
                    res.reservation_time === slot.time24 &&
                    (!selectedTableId || res.table_id == selectedTableId)
                );
                const isReserved = !!reservation;
                const isCompleted = reservation && reservation.status === 'completed';

                // Check if this time slot has already passed (for today's date)
                const today = new Date();
                const todayString = today.getFullYear() + '-' + 
                                   String(today.getMonth() + 1).padStart(2, '0') + '-' + 
                                   String(today.getDate()).padStart(2, '0');
                const isToday = dateString === todayString;
                const slotTime = new Date(dateString + 'T' + slot.time24);
                const hasPassed = isToday && slotTime < today;

                if (isCompleted) {
                    timeSlot.classList.add('completed');
                    timeSlot.innerHTML = `<i class="fas fa-check-circle"></i><br>${slot.time12}<br><small>Completed</small>`;
                    timeSlot.onclick = () => showReservationDetails(dateString, slot.time24);
                } else if (isReserved) {
                    timeSlot.classList.add('reserved');
                    timeSlot.innerHTML = `<i class="fas fa-clock"></i><br>${slot.time12}<br><small>Reserved</small>`;
                    timeSlot.onclick = () => showReservationDetails(dateString, slot.time24);
                } else if (hasPassed) {
                    timeSlot.classList.add('disabled');
                    timeSlot.innerHTML = `<i class="fas fa-clock"></i><br>${slot.time12}<br><small>Passed</small>`;
                } else {
                    timeSlot.classList.add('available');
                    if (!viewOnly) {
                        timeSlot.innerHTML = `<i class="fas fa-plus-circle"></i><br>${slot.time12}<br><small>Available</small>`;
                        timeSlot.onclick = () => createReservation(dateString, slot.time24);
                    } else {
                        timeSlot.innerHTML = `<i class="fas fa-check-circle"></i><br>${slot.time12}<br><small>Available</small>`;
                    }
                }

                timeSlotsGrid.appendChild(timeSlot);
            });
        }

        // Format time to 12-hour format
        function formatTime12Hour(time24) {
            const [hours, minutes] = time24.split(':').map(Number);
            const displayHour = hours === 0 ? 12 : hours > 12 ? hours - 12 : hours;
            const ampm = hours >= 12 ? 'PM' : 'AM';
            return `${displayHour}:${minutes.toString().padStart(2, '0')} ${ampm}`;
        }

        // Generate time slots based on day of week
        function generateTimeSlots(dayOfWeek) {
            const slots = [];
            let startHour, endHour;

            if (dayOfWeek === 0) { // Sunday: 9am to 8pm
                startHour = 9;
                endHour = 20;
            } else { // Monday-Saturday: 10am to 9pm
                startHour = 10;
                endHour = 21;
            }

            for (let hour = startHour; hour <= endHour; hour++) {
                const time24 = `${hour.toString().padStart(2, '0')}:00`;
                const displayHour = hour === 0 ? 12 : hour > 12 ? hour - 12 : hour;
                const ampm = hour >= 12 ? 'PM' : 'AM';
                const time12 = `${displayHour}:00 ${ampm}`;
                
                slots.push({
                    time24: time24,
                    time12: time12
                });
            }

            return slots;
        }

        // Create reservation for selected time
        function createReservation(dateString, timeString) {
            // Pre-fill the add reservation modal with selected date and time
            document.getElementById('reservation_date').value = dateString;
            document.getElementById('reservation_time').value = timeString;
            // Pre-select the table if one is selected
            if (selectedTableId) {
                document.getElementById('reservation_table_id').value = selectedTableId;
                // Find the table details and display them
                const selectedTable = tablesData.find(table => table.id == selectedTableId);
                if (selectedTable) {
                    document.getElementById('reservation_table_display').value = 
                        selectedTable.table_number + ' (' + selectedTable.capacity + ' seats, ' + 
                        selectedTable.table_type.charAt(0).toUpperCase() + selectedTable.table_type.slice(1) + ')';
                }
            }
            openAddReservationModal();
        }

        // Show reservation details for selected time
        function showReservationDetails(dateString, timeString) {
            const reservation = reservationsData.find(res =>
                res.reservation_date === dateString &&
                res.reservation_time === timeString &&
                (!selectedTableId || res.table_id == selectedTableId)
            );

            if (reservation) {
                selectedReservation = reservation;

                document.getElementById('timeSlotsContainer').style.display = 'none';
                document.getElementById('reservationDetails').style.display = 'block';

                const detailsContent = document.getElementById('reservationDetailsContent');
                detailsContent.innerHTML = `
                    <div class="reservation-detail-item">
                        <span class="reservation-detail-label">Customer:</span>
                        <span class="reservation-detail-value">${reservation.customer_name}</span>
                    </div>
                    <div class="reservation-detail-item">
                        <span class="reservation-detail-label">Contact:</span>
                        <span class="reservation-detail-value">${reservation.customer_contact || 'N/A'}</span>
                    </div>
                    <div class="reservation-detail-item">
                        <span class="reservation-detail-label">Table:</span>
                        <span class="reservation-detail-value">${reservation.table_number}</span>
                    </div>
                    <div class="reservation-detail-item">
                        <span class="reservation-detail-label">Guests:</span>
                        <span class="reservation-detail-value">${reservation.number_of_guests}</span>
                    </div>
                    <div class="reservation-detail-item">
                        <span class="reservation-detail-label">Time:</span>
                        <span class="reservation-detail-value">${formatTime12Hour(reservation.reservation_time)}</span>
                    </div>
                    <div class="reservation-detail-item">
                        <span class="reservation-detail-label">Status:</span>
                        <span class="reservation-detail-value">
                            <span class="badge bg-${
                                reservation.status === 'confirmed' ? 'success' :
                                reservation.status === 'pending' ? 'warning' :
                                reservation.status === 'cancelled' ? 'danger' :
                                reservation.status === 'completed' ? 'info' : 'secondary'
                            }">${reservation.status.charAt(0).toUpperCase() + reservation.status.slice(1)}</span>
                        </span>
                    </div>
                    <div class="reservation-detail-item">
                        <span class="reservation-detail-label">Staff:</span>
                        <span class="reservation-detail-value">${reservation.staff_name || 'N/A'}</span>
                    </div>
                    ${reservation.notes ? `
                    <div class="reservation-detail-item">
                        <span class="reservation-detail-label">Notes:</span>
                        <span class="reservation-detail-value">${reservation.notes}</span>
                    </div>
                    ` : ''}
                `;
                
                // Update actions based on status
                const actionsContainer = document.querySelector('.reservation-actions');
                if (reservation.status === 'completed') {
                    actionsContainer.innerHTML = `
                        <button class="btn btn-outline-secondary btn-sm" onclick="closeReservationDetails()">
                            <i class="fas fa-times"></i> Close
                        </button>
                    `;
                } else {
                    actionsContainer.innerHTML = `
                        <button class="btn btn-outline-success btn-sm" onclick="completeReservationFromDetails()">
                            <i class="fas fa-check"></i> Mark Completed
                        </button>
                        <button class="btn btn-outline-danger btn-sm" onclick="deleteReservationFromDetails()">
                            <i class="fas fa-trash"></i> Delete
                        </button>
                    `;
                }
            }
        }

        // Delete reservation from details
        function deleteReservationFromDetails() {
            if (selectedReservation) {
                deleteReservation(selectedReservation.id);
            }
        }

        // Mark reservation as completed from details
        function completeReservationFromDetails() {
            if (selectedReservation) {
                if (confirm('Mark this reservation as completed?')) {
                    const formData = new FormData();
                    formData.append('action', 'complete_reservation');
                    formData.append('reservation_id', selectedReservation.id);

                    fetch(window.location.href, {
                        method: 'POST',
                        body: formData
                    })
                    .then(response => response.json())
                    .then(data => {
                        if (data.success) {
                            alert('Reservation marked as completed!');
                            // Update the reservation in the data array
                            selectedReservation.status = 'completed';
                            // Refresh the details view
                            showReservationDetails(selectedReservation.reservation_date, selectedReservation.reservation_time);
                            // Re-render calendar to update highlighting
                            renderCalendar();
                        } else {
                            alert('Error updating reservation: ' + (data.error || 'Unknown error'));
                        }
                    })
                    .catch(error => {
                        console.error('Error:', error);
                        alert('Error updating reservation. Please try again.');
                    });
                }
            }
        }

        // Close reservation details
        function closeReservationDetails() {
            document.getElementById('reservationDetails').style.display = 'none';
            document.getElementById('timeSlotsContainer').style.display = 'block';
        }

        // Reservation Modal Functions
        function openAddReservationModal() {
            document.getElementById('addReservationModal').style.display = 'flex';
            document.body.style.overflow = 'hidden';
            // Set minimum date to today
            const today = new Date().toISOString().split('T')[0];
            document.getElementById('reservation_date').min = today;
        }

        function closeAddReservationModal() {
            document.getElementById('addReservationModal').style.display = 'none';
            document.getElementById('addReservationForm').reset();
            document.getElementById('reservation_table_display').value = '';
            document.body.style.overflow = 'auto';
        }

        // Close reservation modal when clicking on overlay
        document.getElementById('addReservationModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeAddReservationModal();
            }
        });

        // Notification Modal Functions
        function openNotificationModal() {
            document.getElementById('notificationModal').style.display = 'flex';
            document.body.style.overflow = 'hidden';
            loadNotifications();
        }

        function closeNotificationModal() {
            document.getElementById('notificationModal').style.display = 'none';
            document.body.style.overflow = 'auto';
        }

        // Auto-refresh function to sync with customer reservations
        function autoRefreshReservations() {
            // Refresh every 30 seconds to check for new customer reservations
            setInterval(() => {
                if (document.getElementById('reservations-tab').classList.contains('active')) {
                    loadNotifications();
                    if (typeof renderCalendar === 'function') {
                        renderCalendar();
                    }
                }
            }, 30000);
        }

        // Start auto-refresh when page loads
        document.addEventListener('DOMContentLoaded', function() {
            autoRefreshReservations();
        });

        function loadNotifications() {
            const notificationContent = document.getElementById('notificationContent');
            notificationContent.innerHTML = '<div class="text-center"><i class="fas fa-spinner fa-spin"></i> Loading...</div>';

            // Use pendingReservationsData which contains only pending reservations from JSON files
            const pendingReservations = pendingReservationsData || [];

            if (pendingReservations.length === 0) {
                notificationContent.innerHTML = '<div class="text-center text-muted"><i class="fas fa-info-circle fa-2x mb-2"></i><br>No new reservation requests.</div>';
                return;
            }

            let notificationsHtml = '<div class="notifications-list">';
            pendingReservations.forEach(reservation => {
                const reservationDate = new Date(reservation.reservation_date + ' ' + reservation.reservation_time);
                const formattedDate = reservationDate.toLocaleDateString();
                const formattedTime = reservationDate.toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'});

                notificationsHtml += `
                    <div class="notification-item">
                        <div class="notification-header">
                            <strong>New Reservation Request</strong>
                            <small class="text-muted">${reservation.created_at}</small>
                        </div>
                        <div class="notification-body">
                            <p><strong>Table:</strong> ${reservation.table_number}</p>
                            <p><strong>Customer:</strong> ${reservation.customer_name}</p>
                            <p><strong>Contact:</strong> ${reservation.customer_contact}</p>
                            <p><strong>Date & Time:</strong> ${formattedDate} at ${formattedTime}</p>
                            <p><strong>Guests:</strong> ${reservation.number_of_guests}</p>
                            ${reservation.notes ? `<p><strong>Notes:</strong> ${reservation.notes}</p>` : ''}
                        </div>
                        <div class="notification-actions">
                            <button class="btn btn-success btn-sm" onclick="approveReservation('${reservation.id}')">
                                <i class="fas fa-check"></i> Approve
                            </button>
                            <button class="btn btn-danger btn-sm" onclick="rejectReservation('${reservation.id}')">
                                <i class="fas fa-times"></i> Reject
                            </button>
                        </div>
                    </div>
                `;
            });
            notificationsHtml += '</div>';
            notificationContent.innerHTML = notificationsHtml;
        }

        function approveReservation(reservationId) {
            if (confirm('Are you sure you want to approve this reservation?')) {
                fetch(window.location.href, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({
                        action: 'approve_pending_reservation',
                        reservation_id: reservationId
                    })
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert('Reservation approved successfully!');
                        closeNotificationModal();
                        
                        // Reload the page to refresh all data including calendar
                        location.reload();
                    } else {
                        alert('Failed to approve reservation: ' + (data.message || 'Unknown error'));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('An error occurred while approving the reservation.');
                });
            }
        }

        function rejectReservation(reservationId) {
            if (confirm('Are you sure you want to reject this reservation?')) {
                fetch(window.location.href, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: new URLSearchParams({
                        action: 'reject_pending_reservation',
                        reservation_id: reservationId
                    })
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert('Reservation rejected.');
                        closeNotificationModal();
                        
                        // Reload the page to refresh all data
                        location.reload();
                    } else {
                        alert('Failed to reject reservation: ' + (data.message || 'Unknown error'));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('An error occurred while rejecting the reservation.');
                });
            }
        }

        // Close notification modal when clicking on overlay
        document.getElementById('notificationModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeNotificationModal();
            }
        });

        // Reservation Form Submission
        document.getElementById('addReservationForm').addEventListener('submit', function(e) {
            e.preventDefault();

            const formData = new FormData(this);
            formData.append('action', 'add_reservation');
            formData.append('staff_name', '<?php echo addslashes($staff_name); ?>');

            fetch(window.location.href, {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert('Reservation created successfully!');
                    closeAddReservationModal();
                    
                    // Add the new reservation to the data array
                    if (data.reservation) {
                        // Find table number for the reservation
                        const table = tablesData.find(t => t.id == data.reservation.table_id);
                        data.reservation.table_number = table ? table.table_number : 'Unknown';
                        reservationsData.push(data.reservation);
                    }
                    
                    // Switch to reservations tab
                    openTab('reservations');
                    
                    // Ensure calendar is initialized and re-render
                    initializeCalendar();
                    if (selectedDate) {
                        showTimeSlots(selectedDate);
                    }
                } else {
                    alert('Error creating reservation: ' + (data.error || 'Unknown error'));
                }
            })
            .catch(error => {
                console.error('Error:', error);
                alert('Error creating reservation. Please try again.');
            });
        });

        // View Reservation (placeholder)
        function viewReservation(id) {
            const reservation = reservationsData.find(r => r.id == id);
            if (reservation) {
                // Convert date string to Date object and select it
                const date = new Date(reservation.reservation_date);
                selectDate(date);
                // Show the reservation details
                setTimeout(() => {
                    showReservationDetails(reservation.reservation_date, reservation.reservation_time);
                }, 100);
            }
        }

        // Edit Reservation (placeholder)
        function editReservation(id) {
            alert('Edit reservation functionality coming soon!');
        }

        // Delete Reservation
        function deleteReservation(id) {
            if (confirm('Are you sure you want to delete this reservation?')) {
                const formData = new FormData();
                formData.append('action', 'delete_reservation');
                formData.append('reservation_id', id);

                fetch(window.location.href, {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert('Reservation deleted successfully!');
                        
                        // Remove the reservation from the data array
                        const index = reservationsData.findIndex(r => r.id == id);
                        if (index > -1) {
                            reservationsData.splice(index, 1);
                        }
                        
                        // Switch to reservations tab
                        openTab('reservations');
                        
                        // Clear selection and re-render
                        clearSelection();
                        renderCalendar();
                        
                        // If we were viewing details of the deleted reservation, hide them
                        document.getElementById('reservationDetails').style.display = 'none';
                        document.getElementById('timeSlotsContainer').style.display = 'none';
                        document.getElementById('selectedDateInfo').style.display = 'block';
                    } else {
                        alert('Error deleting reservation: ' + (data.error || 'Unknown error'));
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('Error deleting reservation. Please try again.');
                });
            }
        }

        // Initialize calendar when page loads
        document.addEventListener('DOMContentLoaded', function() {
            // Initialize calendar when reservations tab becomes active
            const reservationsTab = document.getElementById('reservations-tab');
            
            // Check if reservations tab is already active on page load
            if (reservationsTab.classList.contains('active')) {
                initializeCalendar();
            }
            
            const observer = new MutationObserver(function(mutations) {
                mutations.forEach(function(mutation) {
                    if (mutation.type === 'attributes' && mutation.attributeName === 'class') {
                        if (reservationsTab.classList.contains('active')) {
                            initializeCalendar();
                        }
                    }
                });
            });
            observer.observe(reservationsTab, { attributes: true });
        });

        // Tab switching function
        function openTab(tabName) {
            // Hide all tab contents
            const tabContents = document.querySelectorAll('.tab-content');
            tabContents.forEach(content => content.classList.remove('active'));

            // Remove active class from all tab buttons
            const tabButtons = document.querySelectorAll('.tab-button');
            tabButtons.forEach(button => button.classList.remove('active'));

            // Show selected tab content
            document.getElementById(tabName + '-tab').classList.add('active');

            // Handle reservations tab specific logic
            if (tabName === 'reservations') {
                // Show tables selection and hide calendar by default
                document.getElementById('tablesSelection').style.display = 'block';
                document.getElementById('reservationsCalendar').style.display = 'none';
                selectedTableId = null;
                clearSelection();
            }

            // Add active class to corresponding button (only if called from click event)
            if (event && event.target) {
                event.target.classList.add('active');
            } else {
                // Find and activate the corresponding button
                const targetButton = document.querySelector(`.tab-button[onclick*="${tabName}"]`);
                if (targetButton) {
                    targetButton.classList.add('active');
                }
            }
        }

        // Select table for reservations
        function selectTableForReservations(tableId) {
            selectedTableId = tableId;
            // Hide tables selection and show calendar
            document.getElementById('tablesSelection').style.display = 'none';
            document.getElementById('reservationsCalendar').style.display = 'flex';
            // Initialize calendar if not already done
            initializeCalendar();
            // Clear any previous selection
            clearSelection();
        }

        // Back to tables selection
        function backToTablesSelection() {
            selectedTableId = null;
            // Hide calendar and show tables selection
            document.getElementById('reservationsCalendar').style.display = 'none';
            document.getElementById('tablesSelection').style.display = 'block';
            // Clear any previous selection
            clearSelection();
        }

        // Open add table modal
        function openAddTableModal() {
            document.getElementById('addTableModal').style.display = 'flex';
            document.body.style.overflow = 'hidden'; // Prevent background scrolling
        }

        // Close add table modal
        function closeAddTableModal() {
            document.getElementById('addTableModal').style.display = 'none';
            document.getElementById('addTableForm').reset();
            document.body.style.overflow = 'auto'; // Restore scrolling
        }

        // Close modal when clicking on overlay
        document.getElementById('addTableModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeAddTableModal();
            }
        });

        // Close table details modal when clicking on overlay
        document.getElementById('tableDetailsModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeTableDetails();
            }
        });

        // Open table details modal
        function openTableDetails(tableId) {
            const table = tablesData.find(t => t.id == tableId);
            if (!table) return;

            selectedTableId = tableId;

            // Set modal content
            const imgElement = document.getElementById('tableDetailImg');
            const placeholder = document.querySelector('.image-placeholder');

            if (table.picture) {
                imgElement.src = '<?php echo $uploadsWeb; ?>' + table.picture;
                imgElement.style.display = 'block';
                placeholder.style.display = 'none';
            } else {
                imgElement.style.display = 'none';
                placeholder.style.display = 'flex';
            }

            document.getElementById('tableDetailNumber').textContent = table.table_number;
            document.getElementById('tableDetailType').innerHTML = '<i class="fas fa-' + (table.table_type === 'outdoor' ? 'sun' : 'home') + '"></i> ' + table.table_type.charAt(0).toUpperCase() + table.table_type.slice(1);
            document.getElementById('tableDetailCapacity').textContent = table.capacity;
            document.getElementById('tableDetailFee').textContent = parseFloat(table.reservation_fee).toFixed(2);
            document.getElementById('tableDetailStatus').textContent = 'Available';

            // Update status styling
            updateStatusStyling('Available');

            document.getElementById('tableDetailsModal').style.display = 'flex';
            document.body.style.overflow = 'hidden'; // Prevent background scrolling
        }

        // Close table details modal
        function closeTableDetails() {
            document.getElementById('tableDetailsModal').style.display = 'none';
            document.body.style.overflow = 'auto'; // Restore scrolling
            selectedTableId = null;
        }

        // Update status styling
        function updateStatusStyling(status) {
            const statusIcon = document.getElementById('statusIcon');
            const statusText = document.getElementById('tableDetailStatus');

            // Reset classes
            statusIcon.className = 'fas fa-circle';

            if (status === 'Available') {
                statusIcon.style.color = '#4caf50';
                statusText.style.color = '#4caf50';
            } else if (status === 'Reserved') {
                statusIcon.style.color = '#ff9800';
                statusText.style.color = '#ff9800';
            } else if (status === 'Occupied') {
                statusIcon.style.color = '#f44336';
                statusText.style.color = '#f44336';
            }
        }

        // Delete table from modal
        function deleteTableFromModal() {
            if (!selectedTableId) return;

            if (confirm('Are you sure you want to delete this table? This will also delete all associated reservations.')) {
                const formData = new FormData();
                formData.append('action', 'delete_table');
                formData.append('table_id', selectedTableId);

                fetch('', {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert(data.message);
                        location.reload();
                    } else {
                        alert('Error: ' + data.error);
                    }
                })
                .catch(error => {
                    console.error('Error:', error);
                    alert('An error occurred while deleting the table.');
                });
            }
        }

        // Add Table Form Submission
        document.getElementById('addTableForm').addEventListener('submit', function(e) {
            e.preventDefault();

            const formData = new FormData(this);
            formData.append('action', 'add_table');

            fetch('', {
                method: 'POST',
                body: formData
            })
            .then(response => response.json())
            .then(data => {
                if (data.success) {
                    alert(data.message + (data.id ? ' (ID: ' + data.id + ')' : ''));
                    closeAddTableModal();
                    location.reload();
                } else {
                    alert('Error: ' + data.error);
                }
            })
            .catch(error => {
                console.error('Fetch error:', error);
                alert('Network error occurred while adding the table.');
            });
        });

        // Close modals when clicking outside
        document.getElementById('addTableModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeAddTableModal();
            }
        });

        document.getElementById('tableDetailsModal').addEventListener('click', function(e) {
            if (e.target === this) {
                closeTableDetails();
            }
        });
    </script>
</body>
</html>
