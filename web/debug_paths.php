<?php
/**
 * DEBUG SCRIPT - Upload this to hosting to check paths and database
 * DELETE THIS FILE AFTER DEBUGGING
 */

error_reporting(E_ALL);
ini_set('display_errors', 1);

header('Content-Type: text/html; charset=UTF-8');
echo "<h1>🔍 Comprehensive Debug Information</h1>";
echo "<style>body{font-family:Arial,sans-serif;padding:20px;max-width:1200px;margin:auto} pre{background:#f5f5f5;padding:15px;border-radius:8px;overflow-x:auto;} .success{color:green;font-weight:bold;} .error{color:red;font-weight:bold;} .warning{color:orange;font-weight:bold;} h2{background:#2d6a4f;color:white;padding:10px;border-radius:8px;}</style>";

// ============ DATABASE CONNECTION TEST ============
echo "<h2>1. DATABASE CONNECTION TEST</h2>";
echo "<pre>";
$dbFile = __DIR__ . '/../db_connect.php';
echo "Looking for db_connect.php at: $dbFile\n";
if (file_exists($dbFile)) {
    echo "<span class='success'>✓ db_connect.php found!</span>\n";
    try {
        include $dbFile;
        if (isset($conn) && !$conn->connect_error) {
            echo "<span class='success'>✓ Database connection successful!</span>\n";
            echo "Server: " . ($servername ?? 'unknown') . "\n";
            echo "Database: " . ($database ?? 'unknown') . "\n";
            
            // Test a simple query
            $result = $conn->query("SELECT COUNT(*) as cnt FROM MenuItem");
            if ($result) {
                $row = $result->fetch_assoc();
                echo "<span class='success'>✓ MenuItem table: " . $row['cnt'] . " items found</span>\n";
            } else {
                echo "<span class='error'>✗ Could not query MenuItem table: " . $conn->error . "</span>\n";
            }
            
            // Test Category table
            $catResult = $conn->query("SELECT COUNT(*) as cnt FROM Category");
            if ($catResult) {
                $catRow = $catResult->fetch_assoc();
                echo "<span class='success'>✓ Category table: " . $catRow['cnt'] . " categories found</span>\n";
            }
        } else {
            echo "<span class='error'>✗ DATABASE CONNECTION FAILED!</span>\n";
            if (isset($conn) && $conn->connect_error) {
                echo "Error: " . $conn->connect_error . "\n";
            }
            echo "\n<span class='warning'>⚠ You need to update db_connect.php with Hostinger credentials!</span>\n";
            echo "Get them from: Hostinger Panel > Databases > MySQL Databases\n";
        }
    } catch (Exception $e) {
        echo "<span class='error'>✗ Exception: " . $e->getMessage() . "</span>\n";
    }
} else {
    echo "<span class='error'>✗ db_connect.php NOT found!</span>\n";
}
echo "</pre>";

// Server variables
echo "<h2>2. Server Variables</h2>";
echo "<pre>";
echo "HTTP_HOST: " . ($_SERVER['HTTP_HOST'] ?? 'not set') . "\n";
echo "SCRIPT_NAME: " . ($_SERVER['SCRIPT_NAME'] ?? 'not set') . "\n";
echo "REQUEST_URI: " . ($_SERVER['REQUEST_URI'] ?? 'not set') . "\n";
echo "DOCUMENT_ROOT: " . ($_SERVER['DOCUMENT_ROOT'] ?? 'not set') . "\n";
echo "HTTPS: " . ($_SERVER['HTTPS'] ?? 'not set') . "\n";
echo "SERVER_PORT: " . ($_SERVER['SERVER_PORT'] ?? 'not set') . "\n";
echo "__DIR__: " . __DIR__ . "\n";
echo "</pre>";

// Calculate paths like customer_menu.php does
$protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || $_SERVER['SERVER_PORT'] == 443) ? "https://" : "http://";
$host = $_SERVER['HTTP_HOST'];
$scriptDir = dirname($_SERVER['SCRIPT_NAME']);
$baseDir = dirname($scriptDir);

echo "<h2>3. Calculated Paths</h2>";
echo "<pre>";
echo "Protocol: " . $protocol . "\n";
echo "Host: " . $host . "\n";
echo "Script Dir (dirname of SCRIPT_NAME): " . $scriptDir . "\n";
echo "Base Dir (parent of script dir): " . $baseDir . "\n";

// Handle edge cases
if ($baseDir === '/' || $baseDir === '\\' || $baseDir === '.') {
    $baseDir = '';
    echo "Base Dir (after cleanup): [empty string]\n";
}

$baseUrl = $protocol . $host . $baseDir;
$currentDirUrl = $protocol . $host . ($scriptDir === '/' || $scriptDir === '\\' || $scriptDir === '.' ? '' : $scriptDir);

echo "\nBaseUrl: " . $baseUrl . "\n";
echo "CurrentDirUrl: " . $currentDirUrl . "\n";
echo "</pre>";

// Check uploads directories
echo "<h2>4. Uploads Directory Check</h2>";
echo "<pre>";

$uploadsDirCandidateParent = __DIR__ . '/../uploads/';
$uploadsDirCandidateLocal = __DIR__ . '/uploads/';

echo "Checking parent uploads (__DIR__/../uploads/): " . realpath($uploadsDirCandidateParent) . "\n";
echo "  - Exists: " . (is_dir($uploadsDirCandidateParent) ? '<span class="success">YES</span>' : '<span class="error">NO</span>') . "\n";

echo "\nChecking local uploads (__DIR__/uploads/): " . realpath($uploadsDirCandidateLocal) . "\n";
echo "  - Exists: " . (is_dir($uploadsDirCandidateLocal) ? '<span class="success">YES</span>' : '<span class="error">NO</span>') . "\n";

// Determine which one will be used
if (is_dir($uploadsDirCandidateParent)) {
    $uploadsDir = realpath($uploadsDirCandidateParent) . '/';
    $uploadsWeb = $baseUrl . '/uploads/';
    echo "\n<span class='success'>Using PARENT uploads folder</span>\n";
} elseif (is_dir($uploadsDirCandidateLocal)) {
    $uploadsDir = realpath($uploadsDirCandidateLocal) . '/';
    $uploadsWeb = $currentDirUrl . '/uploads/';
    echo "\n<span class='warning'>Using LOCAL uploads folder</span>\n";
} else {
    $uploadsDir = __DIR__ . '/../uploads/';
    $uploadsWeb = $baseUrl . '/uploads/';
    echo "\n<span class='error'>No uploads folder found! Using fallback</span>\n";
}

echo "\nFinal uploadsDir: " . $uploadsDir . "\n";
echo "Final uploadsWeb: " . $uploadsWeb . "\n";
echo "</pre>";

// Check for featured images
echo "<h2>5. Featured Images Check</h2>";
echo "<pre>";
$featuredDir = $uploadsDir . 'miamoreweb/featured/';
echo "Featured Dir: " . $featuredDir . "\n";
echo "Exists: " . (is_dir($featuredDir) ? '<span class="success">YES</span>' : '<span class="error">NO</span>') . "\n";

if (is_dir($featuredDir)) {
    $images = glob($featuredDir . '*.{jpg,jpeg,png,gif}', GLOB_BRACE);
    echo "Images found: " . count($images) . "\n";
    if ($images) {
        foreach ($images as $image) {
            $filename = basename($image);
            echo "  - " . $filename . " (URL: " . $uploadsWeb . "miamoreweb/featured/" . $filename . ")\n";
        }
    }
}
echo "</pre>";

// Test image URLs
echo "<h2>6. Test Image Display</h2>";
echo "<p>If images appear below, the URLs are correct:</p>";

if (is_dir($featuredDir)) {
    $images = glob($featuredDir . '*.{jpg,jpeg,png,gif}', GLOB_BRACE);
    if ($images) {
        foreach ($images as $image) {
            $filename = basename($image);
            $url = $uploadsWeb . 'miamoreweb/featured/' . $filename;
            echo "<div style='display:inline-block;margin:10px;text-align:center;'>";
            echo "<img src='" . htmlspecialchars($url) . "' style='max-width:200px;max-height:150px;border:2px solid #ccc;border-radius:8px;'><br>";
            echo "<small>" . htmlspecialchars($filename) . "</small>";
            echo "</div>";
        }
    }
}

// JavaScript constants preview
echo "<h2>7. JavaScript Constants</h2>";
echo "<pre>";
echo "UPLOADS_BASE_URL: '" . htmlspecialchars($uploadsWeb) . "'\n";
echo "BASE_URL: '" . htmlspecialchars($baseUrl) . "'\n";
echo "</pre>";

echo "<hr><h2>🔧 TROUBLESHOOTING TIPS</h2>";
echo "<div style='background:#fff3cd;border:1px solid #ffc107;padding:20px;border-radius:8px;margin-bottom:20px;'>";
echo "<h3>If Database Connection Failed:</h3>";
echo "<ol>";
echo "<li>Go to <strong>Hostinger Panel → Databases → MySQL Databases</strong></li>";
echo "<li>Note your database name, username, and password</li>";
echo "<li>Edit <code>db_connect.php</code> with these values:</li>";
echo "</ol>";
echo "<pre style='background:#f8f9fa;padding:10px;'>";
echo htmlspecialchars('<?php
$servername = "localhost"; // Usually "localhost" on Hostinger
$username = "u12345678_youruser"; // Your Hostinger DB username
$password = "YourActualPassword"; // Your Hostinger DB password
$database = "u12345678_yourdatabase"; // Your Hostinger database name

$conn = new mysqli($servername, $username, $password, $database);
if ($conn->connect_error) {
    die("Connection failed: " . $conn->connect_error);
}
?>');
echo "</pre>";
echo "</div>";

echo "<div style='background:#d4edda;border:1px solid #28a745;padding:20px;border-radius:8px;margin-bottom:20px;'>";
echo "<h3>Expected File Structure on Hostinger (public_html):</h3>";
echo "<pre style='background:#f8f9fa;padding:10px;'>";
echo "public_html/
├── db_connect.php
├── index.php
├── login.php
├── cafemanagement.sql (import this to database)
├── uploads/
│   ├── miamoreweb/
│   │   └── featured/
│   └── ...
├── web/
│   ├── customer_menu.php ← Main customer page
│   └── debug_paths.php (this file)
└── ...";
echo "</pre>";
echo "</div>";

echo "<hr><p style='color:#888;'>⚠️ DELETE THIS FILE (debug_paths.php) after debugging!</p>";
?>
