<?php
session_name('STAFF_SESS');
session_start();

if (!isset($_SESSION['id']) || empty($_SESSION['username'])) {
    header('Location: ../login.php');
    exit();
}

include '../db_connect.php';

$staff_id = intval($_SESSION['id']);
$role = isset($_SESSION['Role']) ? $_SESSION['Role'] : '';
$staff_name = isset($_SESSION['username']) ? $_SESSION['username'] : '';

// date range defaults (last 7 days)
$end = isset($_GET['end']) ? $_GET['end'] : date('Y-m-d');
$start = isset($_GET['start']) ? $_GET['start'] : date('Y-m-d', strtotime($end.' -6 days'));

// if owner and selected staff provided, filter by that
$filter_staff = null;
$filter_staff_name = null;
// allow filtering by numeric staff id or by staff name (case-insensitive)
if ($role === 'OWNER') {
    if (isset($_GET['staff']) && $_GET['staff'] !== 'all') {
        $filter_staff = intval($_GET['staff']);
    }
    if (isset($_GET['staff_name']) && trim($_GET['staff_name']) !== '') {
        $filter_staff_name = trim($_GET['staff_name']);
    }
}

// fetch staff list (for owner) from orders table
$staffList = [];
$res = $conn->query("SELECT DISTINCT staff_id, staff_name FROM orders WHERE staff_id IS NOT NULL AND staff_id != '' ORDER BY staff_name");
if ($res) {
    while ($r = $res->fetch_assoc()) {
        $sid = intval($r['staff_id']);
        if ($sid <= 0) continue;
        $staffList[$sid] = $r['staff_name'];
    }
}

// build where clause
$where = "DATE(created_at) BETWEEN ? AND ?";
$params = [$start, $end];
$param_types = 'ss';

if ($role === 'STAFF') {
    $where .= " AND staff_id = ?";
    $param_types .= 'i';
    $params[] = $staff_id;
} else {
    // OWNER: prefer numeric staff id filter, but allow staff_name filter
    if ($filter_staff !== null) {
        $where .= " AND staff_id = ?";
        $param_types .= 'i';
        $params[] = $filter_staff;
    } elseif ($filter_staff_name !== null) {
        $where .= " AND LOWER(staff_name) = LOWER(?)";
        $param_types .= 's';
        $params[] = $filter_staff_name;
    }
}

// orders per day
$sql = "SELECT DATE(created_at) AS dt, COUNT(*) AS cnt, IFNULL(SUM(total_amount),0) AS total_sales FROM orders WHERE {$where} GROUP BY DATE(created_at) ORDER BY DATE(created_at) ASC";
$stmt = $conn->prepare($sql);
if ($stmt) {
    $stmt->bind_param($param_types, ...$params);
    $stmt->execute();
    $result = $stmt->get_result();
    $days = [];
    $counts = [];
    $sales = [];
    while ($r = $result->fetch_assoc()) {
        $days[] = $r['dt'];
        $counts[] = intval($r['cnt']);
        $sales[] = floatval($r['total_sales']);
    }
    $stmt->close();
} else {
    $days = [];
    $counts = [];
    $sales = [];
}

// Customer review distribution (star ratings) from delivery_order_reviews
$reviewCounts = [1=>0, 2=>0, 3=>0, 4=>0, 5=>0];
$totalReviews = 0;
$totalRatingSum = 0;

// 1. Get ratings from delivery_order_reviews table
$revWhere = "DATE(date_delivered) BETWEEN ? AND ?";
$revParams = [$start, $end];
$revTypes = 'ss';
if ($role === 'STAFF') {
    // limit to this staff
    $revWhere .= " AND (staff_id = ? OR staff_name = ?)";
    $revTypes .= 'is';
    $revParams[] = $staff_id;
    $revParams[] = $staff_name;
} else {
    if ($filter_staff !== null) {
        $revWhere .= " AND staff_id = ?";
        $revTypes .= 'i';
        $revParams[] = $filter_staff;
    } elseif ($filter_staff_name !== null) {
        $revWhere .= " AND LOWER(staff_name) = LOWER(?)";
        $revTypes .= 's';
        $revParams[] = $filter_staff_name;
    }
}

$tblCheck = $conn->query("SHOW TABLES LIKE 'delivery_order_reviews'");
if ($tblCheck && $tblCheck->num_rows > 0) {
    $sqlRev = "SELECT star_rating, COUNT(*) AS cnt FROM delivery_order_reviews WHERE {$revWhere} AND star_rating > 0 GROUP BY star_rating";
    $stmtRev = $conn->prepare($sqlRev);
    if ($stmtRev) {
        $stmtRev->bind_param($revTypes, ...$revParams);
        $stmtRev->execute();
        $rr = $stmtRev->get_result();
        while ($rrr = $rr->fetch_assoc()) {
            $rating = intval($rrr['star_rating']);
            $cnt = intval($rrr['cnt']);
            if (isset($reviewCounts[$rating])) {
                $reviewCounts[$rating] = $cnt;
                $totalReviews += $cnt;
                $totalRatingSum += $rating * $cnt;
            }
        }
        $stmtRev->close();
    }
}



// 2. Get ratings from the main 'orders' table (for non-delivery orders)
// This now uses 'customer_rating' as the column name.
$sqlOrdersRev = "SELECT customer_rating, COUNT(*) AS cnt FROM orders WHERE {$where} AND customer_rating > 0 GROUP BY customer_rating";
$stmtOrdersRev = $conn->prepare($sqlOrdersRev);
if ($stmtOrdersRev) {
    $stmtOrdersRev->bind_param($param_types, ...$params); // Reuse params from main query
    $stmtOrdersRev->execute();
    $res = $stmtOrdersRev->get_result();
    while ($row = $res->fetch_assoc()) {
        $rating = intval($row['customer_rating']);
        if (isset($reviewCounts[$rating])) {
            $reviewCounts[$rating] += intval($row['cnt']);
            $totalReviews += intval($row['cnt']);
            $totalRatingSum += $rating * intval($row['cnt']);
        }
    }
    $stmtOrdersRev->close();
}

$averageRating = ($totalReviews > 0) ? $totalRatingSum / $totalReviews : 0;
// staff summary (for owner)
$staffSummary = [];
if ($role === 'OWNER') {
    // This query needs to respect the staff filter if one is applied.
    $summaryWhere = "DATE(created_at) BETWEEN ? AND ?";
    $summaryParams = [$start, $end];
    $summaryTypes = 'ss';

    if ($filter_staff !== null) {
        $summaryWhere .= " AND staff_id = ?";
        $summaryTypes .= 'i';
        $summaryParams[] = $filter_staff;
    }
    $sql2 = "SELECT staff_id, staff_name, COUNT(*) AS cnt, IFNULL(SUM(total_amount),0) AS total_sales FROM orders WHERE {$summaryWhere} AND staff_id > 0 GROUP BY staff_id, staff_name ORDER BY cnt DESC";
    $stmt2 = $conn->prepare($sql2);
    if ($stmt2) {
        $stmt2->bind_param($summaryTypes, ...$summaryParams);
        $stmt2->execute();
        $r2 = $stmt2->get_result();
        while ($row = $r2->fetch_assoc()) {
            $staffSummary[] = $row;
        }
        $stmt2->close();
    }
}

// Top items sold by this staff in range
$topItems = [];
// Build staff filter fragment for the item query (reuse start/end and selected staff)
$itemWhere = "DATE(o.created_at) BETWEEN ? AND ?";
$itemParams = [$start, $end];
$itemTypes = 'ss';
if ($role === 'STAFF') {
    $itemWhere .= " AND o.staff_id = ?";
    $itemTypes .= 'i';
    $itemParams[] = $staff_id;
} else {
    if ($filter_staff !== null) {
        $itemWhere .= " AND o.staff_id = ?";
        $itemTypes .= 'i';
        $itemParams[] = $filter_staff;
    } elseif ($filter_staff_name !== null) {
        $itemWhere .= " AND LOWER(o.staff_name) = LOWER(?)";
        $itemTypes .= 's';
        $itemParams[] = $filter_staff_name;
    }
}

$sqlItems = "SELECT oi.name, SUM(oi.qty) AS qty, SUM(oi.total_price) AS revenue FROM order_items oi JOIN orders o ON oi.order_id = o.id WHERE {$itemWhere} GROUP BY oi.name ORDER BY qty DESC LIMIT 12";
$stmtItems = $conn->prepare($sqlItems);
if ($stmtItems) {
    $stmtItems->bind_param($itemTypes, ...$itemParams);
    $stmtItems->execute();
    $ri = $stmtItems->get_result();
    while ($r = $ri->fetch_assoc()) {
        $topItems[] = $r;
    }
    $stmtItems->close();
}

?>
<!doctype html>
<html>
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width,initial-scale=1" />
    <title>Staff Report</title>
    <link rel="stylesheet" href="../bootstrap5/css/bootstrap.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root { --primary-green: #3A5A40; --accent-tan: #DDA15E; }
        body {
            padding: 1.5rem;
            background: linear-gradient(135deg, #f8f9fa, #e9ecef);
            background-attachment: fixed;
            font-family: 'Poppins', sans-serif;
            color: #343a40; /* Darker text for better readability */
            overflow-x: hidden; /* Prevent horizontal scroll */
        }
        .page-header {
            background-color: #fff;
            padding: 1.5rem;
            border-radius: 0.5rem;
            margin-bottom: 1.5rem;
            box-shadow: 0 0.15rem 1.75rem 0 rgba(58,59,69,.15);
        }
        .page-header h3 {
            font-weight: 600;
            color: #074047;
        }
        .card {
            border: none;
            border-radius: 0.5rem;
            box-shadow: 0 0.15rem 1.75rem 0 rgba(58,59,69,.15);
            height: 100%;
            background-color: #fff;
            color: #343a40;
            display: flex;
            flex-direction: column;
            transition: all 0.2s ease-in-out;
        }
        .card:hover {
            transform: translateY(-5px);
            box-shadow: 0 0.5rem 1.75rem 0 rgba(58,59,69,.2);
        }
        .card .card-header {
            background-color: #f8f9fa;
            padding: 0.75rem 1.25rem;
            border-bottom: 1px solid #dee2e6;
            border-top-left-radius: 0.5rem;
            border-top-right-radius: 0.5rem;
        }
        .card .card-body {
            flex: 1 1 auto;
        }
        .card-title {
            font-weight: 500;
            color: #074047;
            display: flex;
            align-items: center;
            transition: color 0.2s ease-in-out;
        }
        .card-title .bi {
            margin-right: 0.5rem;
            color: #1C8580;
            transition: color 0.2s ease-in-out;
        }
        .card:hover .card-title, .card:hover .card-title .bi {
            color: #15292E;
        }
        .form-control, .form-select {
            border-radius: 0.375rem;
        }
        .btn-primary {
            background-color: #1C8580;
            border-color: #1C8580;
        }
        .btn-primary:hover {
            background-color: #176b66;
            border-color: #176b66;
        }
        .card .text-muted {
            color: #6c757d !important;
        }
        .card .table {
            color: #343a40;
        }
        .card .table-striped > tbody > tr:nth-of-type(odd) > * {
            background-color: rgba(0,0,0,0.03);
        }
        .card .table-group-divider {
            border-top-color: #dee2e6;
        }
    </style>
</head>
<body>
    <div class="container-fluid" style="padding-left: 2rem; padding-right: 2rem;">
        <div class="page-header d-flex justify-content-between align-items-center">
            <h3><i class="bi bi-person-workspace"></i> <em>Staff Report: <?= htmlspecialchars($staff_name) ?></em></h3>
            <a href="../staff_dashboard.php" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back to Dashboard</a>
        </div>

        <form class="row g-3 mb-4 align-items-end">
            <div class="col-auto">
                <label class="form-label">Start</label>
                <input type="date" name="start" class="form-control" value="<?= htmlspecialchars($start) ?>">
            </div>
            <div class="col-auto">
                <label class="form-label">End</label>
                <input type="date" name="end" class="form-control" value="<?= htmlspecialchars($end) ?>">
            </div>
            <?php if ($role === 'OWNER'): ?>
            <div class="col-auto">
                <label class="form-label">Staff</label>
                <select name="staff" class="form-select">
                    <option value="all">All</option>
                    <?php foreach ($staffList as $sid => $sname): ?>
                        <option value="<?= $sid ?>" <?= (isset($_GET['staff']) && intval($_GET['staff'])=== $sid) ? 'selected' : '' ?>><?= htmlspecialchars($sname) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="col-auto">
                <button class="btn btn-primary"><i class="bi bi-funnel"></i> Apply Filter</button>
            </div>
        </form>

        <div class="row g-3">
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-pie-chart"></i> Order Count Distribution</h5></div>
                    <div class="card-body">
                        <div style="position: relative; height: 220px;">
                            <canvas id="ordersPie"></canvas>
                        </div>
                        <p class="mt-3 mb-0 text-muted small">Distribution of total orders per day.</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-bar-chart-line"></i> Daily Orders</h5></div>
                    <div class="card-body">
                        <div style="position: relative; height: 220px;">
                            <canvas id="ordersBar"></canvas>
                        </div>
                        <p class="mt-3 mb-0 text-muted small">Total number of orders per day.</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-graph-up-arrow"></i> Daily Sales</h5></div>
                    <div class="card-body">
                        <div style="position: relative; height: 220px;">
                            <canvas id="salesLine"></canvas>
                        </div>
                        <p class="mt-3 mb-0 text-muted small">Total sales (₱) over the selected period.</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-3 mt-1">
            <div class="col-lg-5">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-table"></i> Daily Summary</h5></div>
                    <div class="card-body">
                        <table class="table table-striped table-sm">
                            <thead><tr><th>Date</th><th>Orders</th><th>Sales</th></tr></thead>
                        </table>
                        <div style="position: relative; height: 200px; overflow-y: auto;">
                            <table class="table table-striped table-sm table-borderless">
                                <tbody class="small">
                                <?php for ($i=0;$i<count($days);$i++): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($days[$i]) ?></td>
                                        <td><?= htmlspecialchars($counts[$i]) ?></td>
                                        <td>₱<?= number_format($sales[$i],2) ?></td>
                                    </tr>
                                <?php endfor; ?>
                                </tbody>
                            </table>
                        </div>
                        <table class="table table-sm mt-2">
                            <tfoot class="fw-bold table-group-divider"><tr><td>Total</td><td><?= array_sum($counts) ?></td><td>₱<?= number_format(array_sum($sales), 2) ?></td></tr></tfoot>
                        </table>
                        <p class="mt-2 mb-0 text-muted small">A daily breakdown of orders and sales.</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-3 d-flex flex-column">
                <div class="card mb-3">
                    <div class="card-header"><h5 class="card-title mb-0 justify-content-center"><i class="bi bi-star-fill"></i> Average Rating</h5></div>
                    <div class="card-body text-center d-flex flex-column justify-content-center">
                        <p class="display-4 fw-bold mb-0"><?= number_format($averageRating, 2) ?></p>
                        <p class="text-muted mb-0">out of <?= $totalReviews ?> reviews</p>
                    </div>
                </div>
                <div class="card flex-grow-1">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-pie-chart-fill"></i> Rating Breakdown</h5></div>
                    <div class="card-body">
                        <div style="position: relative; height: 130px;">
                            <canvas id="reviewPie"></canvas>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-trophy"></i> Top Items Sold</h5></div>
                    <div class="card-body">
                        <div style="position: relative; height: 250px;">
                            <canvas id="topItemsBar"></canvas>
                        </div>
                        <p class="mt-2 mb-0 text-muted small">Top items sold by quantity.</p>
                    </div>
                </div>
            </div>
        </div>

        <?php if ($role === 'OWNER'): ?>
        <div class="card mt-4">
            <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-people"></i> Staff Performance</h5></div>
            <div class="card-body">
                <table class="table table-hover mt-3">
                    <thead><tr><th>Staff</th><th>Orders</th><th>Sales</th></tr></thead>
                    <tbody>
                        <?php foreach ($staffSummary as $s): ?>
                            <tr>
                                <td><?= htmlspecialchars($s['staff_name']) ?></td>
                                <td><?= intval($s['cnt']) ?></td>
                                <td>₱<?= number_format($s['total_sales'],2) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

    </div>

    <script>
        const days = <?= json_encode($days) ?>;
        const counts = <?= json_encode($counts) ?>;
        const sales = <?= json_encode($sales) ?>;
        const topItems = <?= json_encode($topItems) ?>;
        const reviewCounts = <?= json_encode(array_values($reviewCounts)) ?>; // indexed by 0..4 -> ratings 1..5
        const totalReviews = <?= $totalReviews ?>;


        (function(){
            // Set global font for Chart.js
            Chart.defaults.font.family = "'Poppins', sans-serif";
            Chart.defaults.font.size = 13;
            Chart.defaults.color = '#343a40'; /* Dark text for charts */

            const themeColors = ['#15292E', '#074047', '#1C8580', '#549788', '#8fb9aa'];

            // Pie
            const ctxPie = document.getElementById('ordersPie').getContext('2d');
            new Chart(ctxPie, {
                type: 'pie',
                data: { labels: days, datasets: [{ label: 'Orders', data: counts, backgroundColor: themeColors.slice(0, Math.max(1, days.length)) }] },
                options: { plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, color: '#343a40' } } }, responsive: true, maintainAspectRatio: false }
            });

            // Bar (counts)
            const ctxBar = document.getElementById('ordersBar').getContext('2d');
            new Chart(ctxBar, {
                type: 'bar',
                data: { labels: days, datasets: [{ label: 'Orders', data: counts, backgroundColor: 'rgba(28, 133, 128, 0.8)', borderRadius: 4, barPercentage: 0.7 }] },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, grid: { drawBorder: false }, ticks: { color: '#343a40' } }, x: { grid: { display: false }, ticks: { color: '#343a40' } } } }
            });

            // Line (sales)
            const ctxLine = document.getElementById('salesLine').getContext('2d');
            new Chart(ctxLine, {
                type: 'line',
                data: { labels: days, datasets: [{ label: 'Sales (₱)', data: sales, borderColor: '#074047', backgroundColor: 'rgba(7, 64, 71, 0.1)', fill: true, tension: 0.3 }] },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, grid: { drawBorder: false }, ticks: { color: '#343a40' } }, x: { grid: { display: false }, ticks: { color: '#343a40' } } } }
            });

            // Top items horizontal bar
            if (topItems && topItems.length) {
                const labels = topItems.map(i => i.name);
                const revenues = topItems.map(i => parseFloat(i.revenue));
                const ctxTop = document.getElementById('topItemsBar').getContext('2d');
                new Chart(ctxTop, {
                    type: 'bar',
                    data: { labels: labels, datasets: [{ label: 'Revenue (₱)', data: revenues, backgroundColor: 'rgba(28, 133, 128, 0.8)' }] },
                    options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, grid: { drawBorder: false }, ticks: { color: '#343a40' } }, y: { grid: { display: false }, ticks: { color: '#343a40' } } } }
                });
            } else {
                const el = document.getElementById('topItemsBar');
                if (el) {
                    const ctx = el.getContext('2d'); //
                    ctx.font = "14px 'Poppins', sans-serif"; ctx.textAlign = 'center'; ctx.fillStyle = '#6c757d';
                    ctx.fillText('No item data available for selected range', el.width / 2, el.height / 2);
                }
            }

            // Review pie (ratings 1..5)
            try {
                const reviewEl = document.getElementById('reviewPie');
                if (reviewEl && totalReviews > 0) {
                    const rc = reviewCounts.slice();
                    const labels = ['1 ★','2 ★','3 ★','4 ★','5 ★'];
                    const colors = ['#e74a3b', '#f0ad4e', '#549788', '#1C8580', '#074047'];
                    const ctxR = reviewEl.getContext('2d');
                    new Chart(ctxR, { type: 'doughnut', data: { labels: labels, datasets: [{ data: rc, backgroundColor: colors, borderWidth: 2, borderColor: '#fff' }] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'right', labels: { usePointStyle: true, padding: 15, color: '#343a40' } } }, cutout: '65%' } });
                } else if (reviewEl) {
                    // Display a message if there are no reviews
                    const ctx = reviewEl.getContext('2d');
                    const {width, height} = reviewEl;
                    ctx.font = "14px 'Poppins', sans-serif";
                    ctx.textAlign = 'center';
                    ctx.fillStyle = '#6c757d';
                    ctx.fillText('No review data available', width / 2, height / 2);
                }
            } catch (e) { console.warn('review pie error', e); }

        })();
    </script>
</body>
</html>
