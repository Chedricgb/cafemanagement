<?php
// Use role-specific session for owner
session_name('OWNER_SESS');
session_start();

// Strict role validation - only OWNER can access this dashboard
if (!isset($_SESSION['Role']) || $_SESSION['Role'] !== 'OWNER' || !isset($_SESSION['username'])) {
    // Clear any invalid session
    @session_destroy();
    setcookie('OWNER_SESS', '', time() - 3600, '/');
    header("Location: login.php");
    exit();
}

// Allow STAFF session to coexist - no need to clear it
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>MI AMORE Café — Owner Dashboard</title>

<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">

<style>
    /* ===== GENERAL STYLES ===== */
    body {
        margin: 0;
        font-family: "Poppins", sans-serif;
        background: linear-gradient(135deg, #d8f3dc, #b7e4c7, #95d5b2);
        background-attachment: fixed;
        overflow-x: hidden;
        animation: fadeIn 1s ease-in-out;
    }

    @keyframes fadeIn {
        from { opacity: 0; transform: scale(0.98); }
        to { opacity: 1; transform: scale(1); }
    }

    /* ===== HEADER ===== */
    header {
        background: rgba(255, 255, 255, 0.95);
        box-shadow: 0 4px 12px rgba(0, 0, 0, 0.1);
        text-align: center;
        padding: 20px 10px;
        color: #145a32;
        border-bottom: 3px solid #81c784;
        animation: slideDown 0.8s ease-out;
    }

    header .logo {
        display: inline-flex;
        align-items: center;
        gap: 10px;
        font-size: 26px;
        font-weight: 700;
        letter-spacing: 1px;
    }

    header img {
        width: 50px;
        height: 50px;
        border-radius: 50%;
        object-fit: cover;
        box-shadow: 0 0 10px rgba(0, 0, 0, 0.15);
        animation: floatLogo 3s ease-in-out infinite;
    }

    @keyframes floatLogo {
        0%, 100% { transform: translateY(0); }
        50% { transform: translateY(-5px); }
    }

    @keyframes slideDown {
        from { transform: translateY(-50px); opacity: 0; }
        to { transform: translateY(0); opacity: 1; }
    }

    /* ===== NAVIGATION BAR ===== */
    nav.navbar {
        background: rgba(240, 255, 240, 0.9);
        backdrop-filter: blur(10px);
        border-bottom: 2px solid #c8e6c9;
        box-shadow: 0 2px 12px rgba(0, 0, 0, 0.05);
    }

    .navbar-nav .nav-link {
        color: #1b5e20 !important;
        font-weight: 600;
        border-radius: 25px;
        transition: all 0.3s ease;
        padding: 8px 16px !important;
    }

    .navbar-nav .nav-link:hover,
    .navbar-nav .nav-link.active {
        background: linear-gradient(135deg, #81c784, #66bb6a);
        color: white !important;
        box-shadow: 0 4px 10px rgba(102, 187, 106, 0.4);
        transform: translateY(-2px);
    }

    /* ===== MAIN CONTENT ===== */
    .main-container {
        position: relative;
        margin: 20px auto;
        width: 95%;
        height: calc(100vh - 200px);
        background: rgba(255, 255, 255, 0.85);
        border-radius: 25px;
        box-shadow: 0 8px 25px rgba(0, 0, 0, 0.15);
        overflow: hidden;
        animation: floatUp 1s ease;
    }

    @keyframes floatUp {
        from { opacity: 0; transform: translateY(30px); }
        to { opacity: 1; transform: translateY(0); }
    }

    iframe {
        width: 100%;
        height: 100%;
        border: none;
        border-radius: 25px;
    }

    /* ===== DECORATIVE GLOW ===== */
    .glow {
        position: absolute;
        border-radius: 50%;
        filter: blur(80px);
        opacity: 0.6;
        z-index: -1;
        animation: pulseGlow 6s ease-in-out infinite alternate;
    }

    @keyframes pulseGlow {
        from { transform: scale(1); opacity: 0.5; }
        to { transform: scale(1.2); opacity: 0.8; }
    }

    .glow1 {
        width: 250px;
        height: 250px;
        background: #b7e4c7;
        top: 60px;
        left: 50px;
    }

    .glow2 {
        width: 300px;
        height: 300px;
        background: #95d5b2;
        bottom: 40px;
        right: 80px;
    }

    /* ===== FOOTER ===== */
    footer {
        text-align: center;
        background: rgba(255, 255, 255, 0.95);
        color: #145a32;
        padding: 12px;
        font-size: 14px;
        border-top: 2px solid #a5d6a7;
        box-shadow: 0 -2px 10px rgba(0,0,0,0.05);
    }
</style>
</head>
<body>

<!-- Decorative Glow -->
<div class="glow glow1"></div>
<div class="glow glow2"></div>

<!-- HEADER -->
<header>
    <div class="logo">
        <img src="../uploads/cafe_logo.png" alt="Cafe Logo" onerror="this.style.display='none'">
        ☕ MI AMORE CAFÉ
    </div>
    <div style="font-size:14px; color:#388e3c; margin-top:5px;">Owner Dashboard</div>
</header>

<!-- ✅ RESPONSIVE BOOTSTRAP NAVBAR -->
<nav class="navbar navbar-expand-lg">
    <div class="container-fluid justify-content-center">
        <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#ownerNav">
            <span class="navbar-toggler-icon"></span>
        </button>

        <div class="collapse navbar-collapse justify-content-center" id="ownerNav">
            <ul class="navbar-nav gap-2 text-center">
                <li class="nav-item"><a class="nav-link" href="menu_management/menu_management.php" target="content_frame">Menu Management</a></li>
                <li class="nav-item"><a class="nav-link" href="menu_management/staff_management.php" target="content_frame">Staff Management</a></li>
                <li class="nav-item"><a class="nav-link" href="process_order/reservation.php?view_only=1" target="content_frame">Table Reservations</a></li>
                <li class="nav-item"><a class="nav-link" href="#" onclick="loadComingSoon('Inventory')">Inventory</a></li>
                <li class="nav-item"><a class="nav-link" href="menu_management/sales_report.php" target="content_frame">Sales Report</a></li>
                <li class="nav-item"><a class="nav-link text-danger fw-bold" href="logout.php?role=OWNER">Logout</a></li>
            </ul>
        </div>
    </div>
</nav>

<!-- MAIN CONTENT -->
<div class="main-container">
    <iframe name="content_frame" title="Dashboard Content"></iframe>
</div>

<!-- FOOTER -->
<footer>© 2019–<?php echo date("Y"); ?> MI AMORE Café | All Rights Reserved</footer>

<!-- ✅ BOOTSTRAP JS -->
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>

<!-- ACTIVE LINK SCRIPT -->
<script>
const navLinks = document.querySelectorAll(".nav-link");

navLinks.forEach(link => {
    link.addEventListener("click", function() {
        navLinks.forEach(l => l.classList.remove("active"));
        this.classList.add("active");
    });
});

function loadComingSoon(section) {
    alert(section + " coming soon!");
    navLinks.forEach(l => l.classList.remove("active"));
}
</script>

</body>
</html>
