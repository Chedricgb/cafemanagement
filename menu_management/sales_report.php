<?php
// Attempt to resume OWNER session first.
session_name('OWNER_SESS');
session_start();

// If no active OWNER session, try to resume STAFF session.
if (!isset($_SESSION['id']) || empty($_SESSION['username'])) {
    session_write_close(); // Close the OWNER session before starting a new one
    session_name('STAFF_SESS');
    session_start();
}

// Now, check for authentication and role.
if (!isset($_SESSION['id']) || empty($_SESSION['username'])) {
    header('Location: ../login.php');
    exit();
}
if (isset($_SESSION['Role']) && $_SESSION['Role'] !== 'OWNER') {
    header('Location: /21/cafe/process_order/staff_report.php');
    exit();
}

include '../db_connect.php';

// $role = $_SESSION['Role'];

// Default to current month if not set, e.g., '2024-05'
$selected_month = isset($_GET['month']) && !empty($_GET['month']) ? $_GET['month'] : date('Y-m');
$start = date('Y-m-01', strtotime($selected_month));
$end = date('Y-m-t', strtotime($selected_month));

// Re-add staff filter logic
$filter_staff = null;
if (isset($_GET['staff']) && $_GET['staff'] !== 'all' && is_numeric($_GET['staff'])) {
    $filter_staff = intval($_GET['staff']);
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

if ($filter_staff !== null) {
    $where .= " AND staff_id = ?";
    $param_types .= 'i';
    $params[] = $filter_staff;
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

// Customer review distribution (star ratings)
$reviewCounts = [1=>0, 2=>0, 3=>0, 4=>0, 5=>0];
$totalReviews = 0;
$totalRatingSum = 0;

$revWhere = "DATE(date_delivered) BETWEEN ? AND ?";
$revParams = [$start, $end];
$revTypes = 'ss';

if ($filter_staff !== null) {
    $revWhere .= " AND staff_id = ?";
    $revTypes .= 'i';
    $revParams[] = $filter_staff;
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

// staff summary
$staffSummary = [];
$sql2 = "SELECT staff_id, staff_name, COUNT(*) AS cnt, IFNULL(SUM(total_amount),0) AS total_sales FROM orders WHERE DATE(created_at) BETWEEN ? AND ? GROUP BY staff_id, staff_name ORDER BY total_sales DESC";
$stmt2 = $conn->prepare($sql2);
if ($stmt2) {
    $stmt2->bind_param('ss', $start, $end);
    $stmt2->execute();
    $r2 = $stmt2->get_result();
    while ($row = $r2->fetch_assoc()) {
        $staffSummary[] = $row;
    }
    $stmt2->close();
}

// Top performer of the month
$topPerformer = null;
$sqlTop = "SELECT 
    o.staff_name, 
    IFNULL(SUM(o.total_amount), 0) AS monthly_sales,
    u.image as staff_image
FROM 
    orders o
LEFT JOIN
    users u ON o.staff_id = u.id
WHERE 
    MONTH(o.created_at) = MONTH(CURRENT_DATE()) AND YEAR(o.created_at) = YEAR(CURRENT_DATE())
    AND o.staff_id IS NOT NULL
GROUP BY 
    o.staff_id, o.staff_name, u.image
ORDER BY 
    monthly_sales DESC
LIMIT 1";

$resTop = $conn->query($sqlTop);
if ($resTop && $resTop->num_rows > 0) {
    $topPerformer = $resTop->fetch_assoc();
}

// Top items sold
$topItems = [];
$itemWhere = "DATE(o.created_at) BETWEEN ? AND ?";
$itemParams = [$start, $end];
$itemTypes = 'ss';

if ($filter_staff !== null) {
    $itemWhere .= " AND o.staff_id = ?";
    $itemTypes .= 'i';
    $itemParams[] = $filter_staff;
}

$sqlItems = "SELECT oi.name, SUM(oi.qty) AS qty, SUM(oi.total_price) AS revenue FROM order_items oi JOIN orders o ON oi.order_id = o.id WHERE {$itemWhere} GROUP BY oi.name ORDER BY revenue DESC LIMIT 12";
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

// Bottom items sold (least sold)
$bottomItems = [];
// Use the same where clause and params as top items
$sqlBottomItems = "SELECT oi.name, SUM(oi.qty) AS qty, SUM(oi.total_price) AS revenue FROM order_items oi JOIN orders o ON oi.order_id = o.id WHERE {$itemWhere} GROUP BY oi.name ORDER BY revenue ASC LIMIT 10";
$stmtBottomItems = $conn->prepare($sqlBottomItems);
if ($stmtBottomItems) {
    $stmtBottomItems->bind_param($itemTypes, ...$itemParams);
    $stmtBottomItems->execute();
    $ri_bottom = $stmtBottomItems->get_result();
    while ($r_bottom = $ri_bottom->fetch_assoc()) {
        $bottomItems[] = $r_bottom;
    }
    $stmtBottomItems->close();
}


?>
<!doctype html>
<html>
<head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width,initial-scale=1" />
    <title>Owner Business Report</title>
    <link rel="stylesheet" href="../bootstrap5/css/bootstrap.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <style>
        :root { --dark-green: #014421; --olive-green: #8A9A5B; --khaki-tan: #BCB88A; }
        body {

            padding: 1.5rem;
            background: linear-gradient(135deg, #e6f7ec, #d8f3dc); /* Light Green Gradient */
            background-attachment: fixed;
            font-family: 'Poppins', sans-serif;
            color: #343a40;
            overflow-x: hidden;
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
            font-size: 2rem;
            color: #074047;
        }
        .card {
            border: none;
            border-radius: 0.5rem;
            box-shadow: 0 0.15rem 1.75rem 0 rgba(58,59,69,.15);
            height: 100%;
            background-color: #fff;
            display: flex;
            flex-direction: column;
            transition: all 0.2s ease-in-out;
        }
        .card:hover {
            transform: translateY(-5px);
            box-shadow: 0 0.5rem 1.75rem 0 rgba(58,59,69,.2);
        }
        .card-header {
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
            background-color: var(--dark-green);
            border-color: var(--dark-green);
        }
        .btn-primary:hover {
            background-color: #176b66;
            border-color: #176b66;
        }
        .filter-card {
            background-color: #fff;
            padding: 1.5rem;
            border-radius: 0.5rem;
            position: relative;
            box-shadow: 0 0.15rem 1.75rem 0 rgba(58,59,69,.15);
        }
        .gradient-text {
            background: -webkit-linear-gradient(45deg, #074047, #1C8580);
            -webkit-background-clip: text;
            -webkit-text-fill-color: transparent;
        }
    </style>
</head>
<body>
    <div class="container-fluid">
        <div class="page-header d-flex justify-content-between align-items-center">
            <h3><i class="bi bi-graph-up"></i> <em>Owner Business Report</em></h3>
        </div>

        <div class="filter-card mb-4">
            <a href="sales_report.php" class="btn btn-sm btn-outline-secondary" style="position: absolute; top: 1rem; right: 1rem;" title="Refresh Data"><i class="bi bi-arrow-clockwise"></i></a>
            <form class="row g-3 align-items-end">
                <div class="col-auto" style="min-width: 200px;">
                    <label class="form-label fw-bold">Select Month</label>
                    <input type="month" name="month" class="form-control" value="<?= htmlspecialchars($selected_month) ?>">
                </div>
                <div class="col-auto">
                    <label class="form-label fw-bold">Filter by Staff</label>
                    <select name="staff" class="form-select">
                        <option value="all">All Staff</option>
                        <?php foreach ($staffList as $sid => $sname): ?>
                            <option value="<?= $sid ?>" <?= ($filter_staff !== null && $filter_staff === $sid) ? 'selected' : '' ?>><?= htmlspecialchars($sname) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-auto">
                    <button class="btn btn-primary"><i class="bi bi-funnel-fill"></i> Apply Filter</button>
                </div>
            </form>
        </div>

        <div class="row g-3">
            <div class="col-lg-4">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-pie-chart"></i> Order Count</h5></div>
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
                                        <td class="fw-bold"><?= htmlspecialchars($days[$i]) ?></td>
                                        <td><?= htmlspecialchars($counts[$i]) ?></td>
                                        <td>₱<?= number_format($sales[$i],2) ?></td>
                                    </tr>
                                <?php endfor; ?>
                                </tbody>
                            </table>
                        </div>
                        <table class="table table-sm mt-2 table-borderless">
                            <tfoot class="fw-bold table-group-divider"><tr><td>Total</td><td><?= array_sum($counts) ?></td><td>₱<?= number_format(array_sum($sales), 2) ?></td></tr></tfoot>
                        </table>
                        <p class="mt-2 mb-0 text-muted small">A daily breakdown of orders and sales.</p>
                    </div>
                </div>
            </div>
            <div class="col-lg-4 d-flex flex-column">
                <?php if ($topPerformer): ?>
                <div class="card mb-3">
                    <div class="card-header"><h5 class="card-title mb-0 justify-content-center"><i class="bi bi-award-fill"></i> Top Performer of the Month</h5></div>
                    <div class="card-body text-center d-flex flex-column justify-content-center align-items-center">
                        <?php
                            $imgUrl = '/cafe/bootstrap5/icons/person-circle.svg'; // Default
                            if (!empty($topPerformer['staff_image'])) {
                                $imgUrl = '/cafe/uploads/' . $topPerformer['staff_image'];
                            }
                        ?>
                        <img src="<?= $imgUrl ?>" alt="Staff" style="width: 80px; height: 80px; border-radius: 50%; object-fit: cover; border: 3px solid var(--misty-green);">
                        <h5 class="fw-bold mt-2 mb-0"><?= htmlspecialchars($topPerformer['staff_name']) ?></h5>
                        <p class="display-6 fw-bold gradient-text mb-0">₱<?= number_format($topPerformer['monthly_sales'], 2) ?></p>
                        <p class="text-muted mb-0">in total sales this month</p>
                    </div>
                </div>
                <?php endif; ?>
                <div class="card flex-grow-1">
                    <div class="card-header"><h5 class="card-title mb-0 justify-content-center"><i class="bi bi-star-fill"></i> Average Rating</h5></div>
                    <div class="card-body text-center d-flex flex-column justify-content-center">
                        <p class="display-4 fw-bold gradient-text mb-0"><?= number_format($averageRating, 2) ?></p>
                        <p class="text-muted mb-0">out of <?= $totalReviews ?> reviews</p>
                        <div style="position: relative; height: 130px; margin-top: 1rem;">
                            <canvas id="reviewPie"></canvas>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-lg-3">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-trophy"></i> Top Items Sold</h5></div>
                    <div class="card-body">
                        <div style="position: relative; height: 450px;">
                            <canvas id="topItemsBar"></canvas>
                        </div>
                        <p class="mt-2 mb-0 text-muted small">Top items sold by revenue.</p>
                    </div>
                </div>
            </div>
        </div>

        <div class="row g-3 mt-4">
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-people"></i> Staff Performance</h5></div>
                    <div class="card-body">
                        <table class="table table-hover mt-3">
                            <thead><tr><th>Staff</th><th>Orders</th><th>Sales</th></tr></thead>
                            <tbody>
                                <?php foreach ($staffSummary as $s): ?>
                                    <tr>
                                        <td><?= htmlspecialchars($s['staff_name']) ?></td>
                                        <td><?= intval($s['cnt']) ?></td>
                                        <td class="fw-bold">₱<?= number_format($s['total_sales'],2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
            <div class="col-lg-6">
                <div class="card">
                    <div class="card-header"><h5 class="card-title mb-0"><i class="bi bi-graph-down"></i> Least Sold Items</h5></div>
                    <div class="card-body">
                        <div style="position: relative; height: 300px;">
                            <canvas id="bottomItemsBar"></canvas>
                        </div>
                        <p class="mt-2 mb-0 text-muted small">Items with the lowest sales revenue in the selected period.</p>
                    </div>
                </div>
            </div>
        </div>


    </div>

    <script>
        const days = <?= json_encode($days) ?>;
        const counts = <?= json_encode($counts) ?>;
        const sales = <?= json_encode($sales) ?>;
        const topItems = <?= json_encode($topItems) ?>;
        const reviewCounts = <?= json_encode(array_values($reviewCounts)) ?>;
        const bottomItems = <?= json_encode($bottomItems) ?>;
        const totalReviews = <?= $totalReviews ?>;


        (function(){
            Chart.defaults.font.family = "'Poppins', sans-serif";
            Chart.defaults.font.size = 13;
            Chart.defaults.color = '#343a40';

            const themeScale = ['#15292E', '#074047', '#1C8580', '#549788', '#8fb9aa'];
 
            const ctxPie = document.getElementById('ordersPie').getContext('2d');
            new Chart(ctxPie, {
                type: 'pie',
                data: { labels: days, datasets: [{ label: 'Orders', data: counts, backgroundColor: themeScale.slice(0, Math.max(1, days.length)), borderColor: '#fff', borderWidth: 3 }] },
                options: { plugins: { legend: { position: 'bottom', labels: { usePointStyle: true } } }, responsive: true, maintainAspectRatio: false }
            });

            const ctxBar = document.getElementById('ordersBar').getContext('2d');
            new Chart(ctxBar, {
                type: 'bar',
                data: { labels: days, datasets: [{ label: 'Orders', data: counts, backgroundColor: 'rgba(28, 133, 128, 0.8)', borderRadius: 4, barPercentage: 0.7 }] },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, grid: { drawBorder: false } }, x: { grid: { display: false } } } }
            });

            const ctxLine = document.getElementById('salesLine').getContext('2d');
            new Chart(ctxLine, {
                type: 'line',
                data: { labels: days, datasets: [{ label: 'Sales (₱)', data: sales, borderColor: '#074047', backgroundColor: 'rgba(7, 64, 71, 0.1)', fill: true, tension: 0.3 }] },
                options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, grid: { drawBorder: false } }, x: { grid: { display: false } } } }
            });

            if (topItems && topItems.length) {
                const labels = topItems.map(i => i.name);
                const revenues = topItems.map(i => parseFloat(i.revenue));
                const ctxTop = document.getElementById('topItemsBar').getContext('2d');
                new Chart(ctxTop, {
                    type: 'bar',
                    data: { labels: labels, datasets: [{ label: 'Revenue (₱)', data: revenues, backgroundColor: 'rgba(28, 133, 128, 0.8)' }] },
                    options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, grid: { drawBorder: false } }, y: { grid: { display: false } } } }
                });
            } else {
                const el = document.getElementById('topItemsBar');
                if (el) {
                    const ctx = el.getContext('2d');
                    ctx.font = "14px 'Poppins', sans-serif"; ctx.textAlign = 'center'; ctx.fillStyle = '#6c757d';
                    ctx.fillText('No item data available for selected range', el.width / 2, el.height / 2);
                }
            }

            if (bottomItems && bottomItems.length) {
                const labels = bottomItems.map(i => i.name);
                const revenues = bottomItems.map(i => parseFloat(i.revenue));
                const ctxBottom = document.getElementById('bottomItemsBar').getContext('2d');
                new Chart(ctxBottom, {
                    type: 'bar',
                    data: { labels: labels, datasets: [{ label: 'Revenue (₱)', data: revenues, backgroundColor: 'rgba(84, 151, 136, 0.8)' }] },
                    options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, grid: { drawBorder: false } }, y: { grid: { display: false } } } }
                });
            } else {
                const el = document.getElementById('bottomItemsBar');
                if (el) {
                    const ctx = el.getContext('2d');
                    ctx.font = "14px 'Poppins', sans-serif"; ctx.textAlign = 'center'; ctx.fillStyle = '#6c757d';
                    ctx.fillText('No item data available for selected range', el.width / 2, el.height / 2);
                }
            }

            try {
                const reviewEl = document.getElementById('reviewPie');
                if (reviewEl && totalReviews > 0) {
                    const rc = reviewCounts.slice();
                    const labels = ['1 ★','2 ★','3 ★','4 ★','5 ★'];
                    const colors = ['#e74a3b', '#f0ad4e', '#549788', '#1C8580', '#074047'];
                    const ctxR = reviewEl.getContext('2d');
                    new Chart(ctxR, { type: 'doughnut', data: { labels: labels, datasets: [{ data: rc, backgroundColor: colors, borderWidth: 2, borderColor: '#fff' }] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { position: 'right', labels: { usePointStyle: true, padding: 15 } } }, cutout: '65%' } });
                } else if (reviewEl) {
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