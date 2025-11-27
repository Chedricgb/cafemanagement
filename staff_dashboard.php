<?php
// Use role-specific session for staff
session_name('STAFF_SESS');
session_start();

// Strict role validation - only STAFF can access this dashboard
if (!isset($_SESSION['Role']) || $_SESSION['Role'] !== 'STAFF' || !isset($_SESSION['username']) || empty($_SESSION['username'])) {
    // Clear any invalid session
    @session_destroy();
    setcookie('STAFF_SESS', '', time() - 3600, '/');
    header("Location: login.php");
    exit();
}

// Allow OWNER session to coexist - no need to clear it

include 'db_connect.php';

$staff_id = intval($_SESSION['id']);
$staff_name = $_SESSION['username'];

// --- KPI & CHART DATA FETCHING ---

// --- Assumptions ---
$sales_target_monthly = 50000; // Assumed monthly sales target
$gross_profit_margin_rate = 0.40; // Assumed 40% gross profit margin

// --- Date Ranges ---
$current_month_start = date('Y-m-01');
$current_month_end = date('Y-m-t');
$last_year_month_start = date('Y-m-01', strtotime('-1 year'));
$last_year_month_end = date('Y-m-t', strtotime('-1 year'));

// --- KPI Calculations ---

// 1. Sales (Current Month)
$stmt_sales = $conn->prepare("SELECT IFNULL(SUM(total_amount), 0) as total_sales FROM orders WHERE staff_id = ? AND created_at BETWEEN ? AND ?");
$stmt_sales->bind_param("iss", $staff_id, $current_month_start, $current_month_end);
$stmt_sales->execute();
$sales_current_month = $stmt_sales->get_result()->fetch_assoc()['total_sales'] ?? 0;
$stmt_sales->close();

// 2. Sales Last Year (Same Month)
$stmt_sales_ly = $conn->prepare("SELECT IFNULL(SUM(total_amount), 0) as total_sales_ly FROM orders WHERE staff_id = ? AND created_at BETWEEN ? AND ?");
$stmt_sales_ly->bind_param("iss", $staff_id, $last_year_month_start, $last_year_month_end);
$stmt_sales_ly->execute();
$sales_last_year = $stmt_sales_ly->get_result()->fetch_assoc()['total_sales_ly'] ?? 0;
$stmt_sales_ly->close();

// 3. Gross Profit & Margin
$gross_profit = $sales_current_month * $gross_profit_margin_rate;
$gross_profit_margin = $sales_current_month > 0 ? ($gross_profit / $sales_current_month) * 100 : 0;

// 4. Target Achievement
$target_achievement = $sales_target_monthly > 0 ? ($sales_current_month / $sales_target_monthly) * 100 : 0;

// --- Chart Data ---

// 1. Sales per Product (Current Month)
$sales_per_product = [];
$stmt_products = $conn->prepare("
    SELECT oi.name, SUM(oi.total_price) as product_sales
    FROM order_items oi
    JOIN orders o ON oi.order_id = o.id
    WHERE o.staff_id = ? AND o.created_at BETWEEN ? AND ?
    GROUP BY oi.name
    ORDER BY product_sales DESC
    LIMIT 10
");
$stmt_products->bind_param("iss", $staff_id, $current_month_start, $current_month_end);
$stmt_products->execute();
$result_products = $stmt_products->get_result();
while ($row = $result_products->fetch_assoc()) {
    $sales_per_product[] = $row;
}
$stmt_products->close();

// 2. Sales Growth (Last 12 Months)
$sales_growth_data = [];
for ($i = 11; $i >= 0; $i--) {
    $month_date = date('Y-m', strtotime("-$i months"));
    $month_start = date('Y-m-01', strtotime($month_date));
    $month_end = date('Y-m-t', strtotime($month_date));

    $stmt_growth = $conn->prepare("SELECT IFNULL(SUM(total_amount), 0) as monthly_sales FROM orders WHERE staff_id = ? AND created_at BETWEEN ? AND ?");
    $stmt_growth->bind_param("iss", $staff_id, $month_start, $month_end);
    $stmt_growth->execute();
    $monthly_sales = $stmt_growth->get_result()->fetch_assoc()['monthly_sales'] ?? 0;
    $stmt_growth->close();

    $sales_growth_data[] = [
        'month' => date('M Y', strtotime($month_date)),
        'sales' => $monthly_sales
    ];
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>Staff Dashboard</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <style>
        /* ✅ Smooth global fade-in animation */
        body {
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            margin: 0;
            padding: 20px;
            background: linear-gradient(135deg, #f0f4f0 0%, #e8f5e8 50%, #d4edda 100%);
            color: #2d4a22;
            overflow-x: hidden;
            animation: fadeIn 0.8s ease;
        }
        @keyframes fadeIn {
            from { opacity: 0; transform: translateY(10px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 20px;
            transition: transform 0.6s cubic-bezier(.22,1,.36,1);
        }
        .container.slided {
            transform: translateX(100vw);
        }

        h1 {
            text-align: center;
            margin-bottom: 10px;
            color: #1e3a1e;
            font-size: 2.4em;
            font-weight: 300;
            text-shadow: 0 2px 4px rgba(0,0,0,0.1);
            animation: slideDown 0.7s ease;
        }

        /* Signed-in user badge shown on Staff Dashboard */
        .staff-badge { text-align:center; margin-bottom:22px; color:#2e7d32; font-weight:700; }
        .staff-badge .name { font-size:18px; font-weight:800; }
        @keyframes slideDown {
            from { opacity: 0; transform: translateY(-20px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 25px;
        }

        /* ✅ Added soft hover lift + glow */
        .box {
            background: linear-gradient(145deg, #ffffff, #f8fff8);
            border: 1px solid rgba(46, 125, 50, 0.1);
            border-radius: 16px;
            padding: 25px;
            min-height: 120px;
            display: flex;
            align-items: center;
            gap: 20px;
            cursor: pointer;
            box-shadow: 0 8px 20px rgba(46,125,50,0.08);
            transition: all 0.35s ease;
            position: relative;
            opacity: 0;
            animation: fadeInUp 0.6s ease forwards;
        }
        /* Stagger animation */
        .box:nth-child(1) { animation-delay: 0.1s; }
        .box:nth-child(2) { animation-delay: 0.2s; }
        .box:nth-child(3) { animation-delay: 0.3s; }
        .box:nth-child(4) { animation-delay: 0.4s; }
        .box:nth-child(5) { animation-delay: 0.5s; }
        .box:nth-child(6) { animation-delay: 0.6s; }

        @keyframes fadeInUp {
            from { opacity: 0; transform: translateY(25px); }
            to { opacity: 1; transform: translateY(0); }
        }

        .box::before {
            content: '';
            position: absolute;
            top: 0;
            left: 0;
            width: 100%;
            height: 4px;
            background: linear-gradient(90deg, #4caf50, #66bb6a);
            transform: scaleX(0);
            transition: transform 0.3s ease;
        }

        .box:hover {
            transform: translateY(-8px) scale(1.02);
            box-shadow: 0 16px 40px rgba(46,125,50,0.2);
        }
        .box:hover::before {
            transform: scaleX(1);
        }

        .icon {
            width: 80px;
            height: 80px;
            border-radius: 12px;
            background: #e8f5e8;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 36px;
            color: #2e7d32;
            transition: transform 0.35s ease;
        }
        .box:hover .icon {
            transform: scale(1.14) rotate(3deg);
        }

        /* ✅ Smooth minimalist arrow button */
        .arrow-btn {
            position: fixed;
            left: 20px;
            top: 50%;
            transform: translateY(-50%);
            width: 50px;
            height: 50px;
            background: #c8e6c9;
            border: 2px solid #4caf50;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            cursor: pointer;
            box-shadow: 0 4px 12px rgba(46,125,50,0.25);
            transition: 0.4s ease;
            z-index: 1000;
            animation: fadeIn 0.7s ease;
        }

        .arrow-btn:hover {
            transform: translateY(-50%) scale(1.08);
            box-shadow: 0 10px 20px rgba(46,125,50,0.35);
        }

        .arrow-btn.right {
            left: auto;
            right: 20px;
        }
        .arrow-btn.right svg {
            transform: rotate(180deg);
        }

        .arrow-btn svg {
            width: 26px;
            height: 26px;
            stroke: #2e7d32;
            stroke-width: 2.8;
            fill: none;
            transition: 0.3s ease;
        }

        /* ✅ Dashboard slide-in animation */
        .dashboard {
            position: fixed;
            top: 0;
            left: -100%;
            width: 100%;
            height: 100vh; /* Use vh for full viewport height */
            background: linear-gradient(180deg, #00441b, #006d2c); /* New gradient background */
            color: #f0f0f0; /* Light text for dark background */
            box-sizing: border-box;
            padding: 40px 20px;
            transition: left 0.6s cubic-bezier(.22,1,.36,1);
            overflow-y: auto;
            z-index: 999;
        }
        .dashboard.active {
            left: 0;
        }

        .dashboard-content {
            max-width: 100%; /* Changed from 1200px to allow full width */
            margin: auto;
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(300px, 1fr));
            gap: 25px;
        }

        .chart-placeholder {
            background: rgba(0, 0, 0, 0.2); /* Semi-transparent dark card background */
            border-radius: 16px;
            padding: 25px;
            text-align: center;
            box-shadow: 0 4px 15px rgba(0,0,0,0.2); /* Adjusted shadow for dark theme */
            animation: fadeInUp 0.8s ease;
            border: 1px solid #41ab5d; /* Subtle border */
        }

        /* ✅ REVERSED DOTS */
        #swipeDots {
            position: fixed;
            bottom: 25px;
            width: 100%;
            display: flex;
            justify-content: center;
            gap: 14px;
            z-index: 3000;
        }

        .swipe-dot {
            width: 12px;
            height: 12px;
            background: #7fa67f;
            border-radius: 50%;
            opacity: 0.5;
            transition: 0.25s ease;
        }

        /* ✅ Added pulse for active dot */
        .swipe-dot.active {
            width: 22px;
            height: 22px;
            background: #4d7a4d;
            opacity: 1;
            animation: pulse 1.5s infinite ease-in-out;
        }

        /* --- NEW ANALYTICS STYLES --- */
        .analytics-grid {
            display: grid;
            grid-template-columns: 350px 1fr; /* Left column for KPIs, right for charts */
            gap: 25px;
            height: calc(100vh - 120px); /* Adjust height */
        }

        .kpi-panel {
            display: flex;
            flex-direction: column;
            gap: 15px;
            overflow-y: auto;
            padding-right: 15px;
        }

        .kpi-card {
            background: rgba(0, 0, 0, 0.2); /* Semi-transparent dark card background */
            border-radius: 16px;
            padding: 20px;
            box-shadow: 0 4px 15px rgba(0,0,0,0.2); /* Adjusted shadow for dark theme */
            border-left: 5px solid #74c476; /* New accent color for border */
            transition: transform 0.3s ease, box-shadow 0.3s ease;
        }

        .kpi-label {
            font-size: 0.9rem;
            font-weight: 600;
            color: #a1d99b; /* New primary accent color */
            margin-bottom: 5px;
        }

        .kpi-value {
            font-size: 2.2rem;
            font-weight: 700;
            color: #f0f0f0; /* Light text color */
            line-height: 1.1;
        }

        .chart-panel {
            display: grid;
            grid-template-rows: repeat(2, 1fr); /* Two rows for charts */
            grid-template-columns: repeat(2, 1fr); /* Two columns for charts */
            min-height: 0; /* Prevent grid from overflowing its container */
            gap: 25px;
        }
        .chart-placeholder {
            position: relative; /* Needed for canvas to be responsive */
            overflow: hidden; /* Prevent content from spilling out */
            display: flex;
            flex-direction: column;
        }

        @keyframes pulse {
            0% { transform: scale(1); }
            50% { transform: scale(1.15); }
            100% { transform: scale(1); }
        }
    </style>
</head>
<body>

    <div class="arrow-btn" id="arrowBtn">
        <svg viewBox="0 0 24 24">
            <path d="M14 6L8 12L14 18" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </div>

    <div class="container" id="mainContainer">
        <h1>Staff Dashboard</h1>

        <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;gap:12px;">
            <div class="staff-badge">Signed in as: <span class="name"><?php echo htmlspecialchars($staff_name); ?></span></div>
            <div><a href="logout.php?role=STAFF" class="secondary" style="text-decoration:none;">Logout</a></div>
        </div>

        <div class="grid">
            <!-- MENU BOX - MAY onclick na papunta sa counter.php -->
            <div class="box" onclick="window.location.href='process_order/counter.php'">
                <div class="icon">Menu</div>
                <div>
                    <div class="title">Menu</div>
                    <div class="subtitle">Manage food & drink</div>
                </div>
            </div>

            <!-- IBA PANG BOXES (pwede mo rin lagyan ng link in the future) -->
            <div class="box" onclick="window.location.href='process_order/delivery.php'">
                <div class="icon">Delivery</div>
                <div>
                    <div class="title">Delivery</div>
                    <div class="subtitle">Manage deliveries</div>
                </div>
            </div>

            <div class="box" onclick="window.location.href='process_order/reservation.php'">
                <div class="icon">Reservation</div>
                <div>
                    <div class="title">Reservation</div>
                    <div class="subtitle">Manage Table Reservations</div>
                </div>
            </div>

            <div class="box" onclick="window.location.href='process_order/inventory.php'"><div class="icon">Inventory</div><div><div class="title">Inventory</div><div class="subtitle">Stock</div></div></div>
            <div class="box" onclick="window.location.href='process_order/staff_report.php'"><div class="icon">Sales</div><div><div class="title">Sales</div><div class="subtitle">Reports</div></div></div>
            <div class="box" onclick="window.location.href='process_order/profile.php'"><div class="icon">Profile</div><div><div class="title">Profile</div><div class="subtitle">Account settings</div></div></div>
        </div>
    </div>

    <div class="dashboard" id="dashboardPanel">
        <h2 style="text-align:center; color: #f0f0f0; text-shadow: -1px -1px 0 #000, 1px -1px 0 #000, -1px 1px 0 #000, 1px 1px 0 #000;">Analytics Dashboard</h2>
        <div class="dashboard-content">
            <div class="analytics-grid">
                <!-- Left Panel: KPIs -->
                <div class="kpi-panel">
                    <div class="kpi-card">
                        <div class="kpi-label">Sales (This Month)</div>
                        <div class="kpi-value">₱<?= number_format($sales_current_month, 2) ?></div>
                    </div>
                    <div class="kpi-card">
                        <div class="kpi-label">Sales Target (Monthly)</div>
                        <div class="kpi-value">₱<?= number_format($sales_target_monthly, 2) ?></div>
                    </div>
                    <div class="kpi-card">
                        <div class="kpi-label">Target Achievement</div>
                        <div class="kpi-value"><?= number_format($target_achievement, 2) ?>%</div>
                    </div>
                    <div class="kpi-card">
                        <div class="kpi-label">Sales (Same Month Last Year)</div>
                        <div class="kpi-value">₱<?= number_format($sales_last_year, 2) ?></div>
                    </div>
                    <div class="kpi-card">
                        <div class="kpi-label">Gross Profit (Est.)</div>
                        <div class="kpi-value">₱<?= number_format($gross_profit, 2) ?></div>
                    </div>
                    <div class="kpi-card">
                        <div class="kpi-label">Gross Profit Margin (Est.)</div>
                        <div class="kpi-value"><?= number_format($gross_profit_margin, 2) ?>%</div>
                    </div>
                </div>

                <!-- Right Panel: Charts -->
                <div class="chart-panel">
                    <div class="chart-placeholder">
                        <h5 style="text-align:center; color: #f0f0f0;">Sales Growth (Last 12 Months)</h5>
                        <canvas id="salesGrowthChart"></canvas>
                    </div>
                    <div class="chart-placeholder">
                        <h5 style="text-align:center; color: #f0f0f0;">Actual Sales vs Target</h5>
                        <canvas id="salesVsTargetChart"></canvas>
                    </div>
                    <div class="chart-placeholder" style="grid-column: 1 / -1;">
                        <h5 style="text-align:center; color: #f0f0f0;">Top 10 Products by Sales (This Month)</h5>
                        <canvas id="salesPerProductChart"></canvas>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="swipeDots">
        <div class="swipe-dot" id="dot-left"></div>
        <div class="swipe-dot active" id="dot-right"></div>
    </div>

    <script>
        const arrowBtn = document.getElementById('arrowBtn');
        const mainContainer = document.getElementById('mainContainer');
        const dashboardPanel = document.getElementById('dashboardPanel');
        const dotLeft = document.getElementById("dot-left");
        const dotRight = document.getElementById("dot-right");

        arrowBtn.addEventListener('click', () => {
            mainContainer.classList.toggle('slided');
            dashboardPanel.classList.toggle('active');
            arrowBtn.classList.toggle('right');
            updateDots();
        });

        dotLeft.addEventListener("click", () => {
            mainContainer.classList.remove("slided");
            dashboardPanel.classList.remove("active");
            arrowBtn.classList.remove("right");
            updateDots();
        });

        dotRight.addEventListener("click", () => {
            mainContainer.classList.add("slided");
            dashboardPanel.classList.add("active");
            arrowBtn.classList.add("right");
            updateDots();
        });

        function updateDots() {
            if (!mainContainer.classList.contains("slided")) {
                dotLeft.classList.remove("active");
                dotRight.classList.add("active");
            } else {
                dotLeft.classList.add("active");
                dotRight.classList.remove("active");
            }
        }

        /* Two-finger swipe */
        let fingers = 0;
        let startX = 0;

        document.addEventListener("touchstart", (e) => {
            fingers = e.touches.length;
            if (fingers === 2) {
                startX = (e.touches[0].clientX + e.touches[1].clientX) / 2;
            }
        });

        document.addEventListener("touchend", (e) => {
            if (fingers !== 2) return;

            let endX = e.changedTouches[0].clientX;
            let diff = endX - startX;

            if (diff < -50) {
                mainContainer.classList.add("slided");
                dashboardPanel.classList.add("active");
                arrowBtn.classList.add("right");
            }
            if (diff > 50) {
                mainContainer.classList.remove("slided");
                dashboardPanel.classList.remove("active");
                arrowBtn.classList.remove("right");
            }

            updateDots();
        });

        // Show main dashboard by default on page load, unless URL requests analytics view
        (function(){
            const params = new URLSearchParams(window.location.search);
            const view = params.get('view');
            if (view === 'analytics') {
                // show analytics (right panel)
                mainContainer.classList.add('slided');
                dashboardPanel.classList.add('active');
                arrowBtn.classList.add('right');
            } else {
                // show main dashboard (left panel)
                mainContainer.classList.remove('slided');
                dashboardPanel.classList.remove('active');
                arrowBtn.classList.remove('right');
            }
            updateDots();
        })();

        // --- CHART.JS IMPLEMENTATION ---
        (function() {
            Chart.defaults.font.family = "'Segoe UI', Tahoma, Geneva, Verdana, sans-serif";
            Chart.defaults.plugins.legend.display = false;

            // 1. Sales Growth Chart (Line)
            const salesGrowthCtx = document.getElementById('salesGrowthChart').getContext('2d');
            const salesGrowthGradient = salesGrowthCtx.createLinearGradient(0, 0, 0, salesGrowthCtx.canvas.height);
            salesGrowthGradient.addColorStop(0, 'rgba(116, 196, 118, 0.5)'); // #74c476
            salesGrowthGradient.addColorStop(1, 'rgba(65, 171, 93, 0.1)');  // #41ab5d

            const salesGrowthData = <?= json_encode($sales_growth_data) ?>;
            new Chart(salesGrowthCtx, {
                type: 'line',
                data: {
                    labels: salesGrowthData.map(d => d.month),
                    datasets: [{
                        label: 'Monthly Sales',
                        data: salesGrowthData.map(d => d.sales),
                        borderColor: '#74c476',
                        backgroundColor: salesGrowthGradient,
                        fill: true,
                        tension: 0.4
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: { ticks: { color: '#a1d99b' }, grid: { color: 'rgba(161, 217, 155, 0.2)' } },
                        x: { ticks: { color: '#a1d99b' }, grid: { color: 'rgba(161, 217, 155, 0.2)' } }
                    }
                }
            });

            // 2. Actual Sales vs Target (Bar)
            const salesVsTargetCtx = document.getElementById('salesVsTargetChart').getContext('2d');
            new Chart(salesVsTargetCtx, {
                type: 'bar',
                data: {
                    labels: ['Target', 'Actual'],
                    datasets: [{
                        label: 'Sales',
                        data: [<?= $sales_target_monthly ?>, <?= $sales_current_month ?>],
                        backgroundColor: ['#41ab5d', '#74c476'],
                        borderRadius: 5
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: { ticks: { color: '#a1d99b' }, grid: { color: 'rgba(161, 217, 155, 0.2)' } },
                        x: { ticks: { color: '#a1d99b' }, grid: { color: 'rgba(161, 217, 155, 0.2)' } }
                    }
                }
            });

            // 3. Sales per Product (Horizontal Bar)
            const salesPerProductData = <?= json_encode($sales_per_product) ?>;
            const salesPerProductCtx = document.getElementById('salesPerProductChart').getContext('2d');
            new Chart(salesPerProductCtx, {
                type: 'bar',
                data: {
                    labels: salesPerProductData.map(p => p.name),
                    datasets: [{
                        label: 'Product Sales',
                        data: salesPerProductData.map(p => p.product_sales),
                        backgroundColor: '#41ab5d',
                        borderRadius: 5
                    }]
                },
                options: {
                    indexAxis: 'y', // Make it a horizontal bar chart
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: { ticks: { font: { size: 10 }, color: '#a1d99b' }, grid: { color: 'rgba(161, 217, 155, 0.2)' } },
                        x: { ticks: { color: '#a1d99b' }, grid: { color: 'rgba(161, 217, 155, 0.2)' } }
                    }
                }
            });

        })();
    </script>

</body>
</html>