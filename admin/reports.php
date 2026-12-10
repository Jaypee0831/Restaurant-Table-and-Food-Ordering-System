<?php
require_once "../config/database.php";
require_once "../includes/functions.php";
require_once "../config/gemini.php";

requireRole("admin");
ensureUniqueFeaturesSchema($pdo);

$filterType = $_GET["filter_type"] ?? "month";
if (!in_array($filterType, ["day", "month", "year"], true)) $filterType = "month";
$filterValue = trim((string)($_GET["filter_value"] ?? ""));
$today = date("Y-m-d");
if ($filterType === "day") {
    $parsedFilterDate = DateTime::createFromFormat("!Y-m-d", $filterValue);
    if (!$parsedFilterDate || $parsedFilterDate->format("Y-m-d") !== $filterValue) $filterValue = $today;
    $startDate = $endDate = $filterValue;
    $periodLabel = date("M j, Y", strtotime($startDate));
} elseif ($filterType === "year") {
    if (!preg_match('/^\d{4}$/', $filterValue) || (int)$filterValue < 2000 || (int)$filterValue > 2100) $filterValue = date("Y");
    $startDate = $filterValue . "-01-01";
    $endDate = $filterValue . "-12-31";
    $periodLabel = $filterValue;
} else {
    $parsedFilterMonth = DateTime::createFromFormat("!Y-m", $filterValue);
    if (!$parsedFilterMonth || $parsedFilterMonth->format("Y-m") !== $filterValue) $filterValue = date("Y-m");
    $startDate = $filterValue . "-01";
    $endDate = date("Y-m-t", strtotime($startDate));
    $periodLabel = date("F Y", strtotime($startDate));
}
$dayFilterValue = $filterType === "day" ? $filterValue : $today;
$monthFilterValue = $filterType === "month" ? $filterValue : date("Y-m");
$yearFilterValue = $filterType === "year" ? $filterValue : date("Y");
$filterQuery = http_build_query(["filter_type" => $filterType, "filter_value" => $filterValue]);

// SUMMARY FOR THE SELECTED DAY, MONTH, OR YEAR
$dailyRevenue = getCollectedRevenue($pdo, $startDate, $endDate);

$dailyCoversStmt = $pdo->prepare("
    SELECT COALESCE(SUM(number_of_guests), 0)
    FROM reservations
    WHERE DATE(reservation_datetime) BETWEEN ? AND ? AND reservation_status IN ('confirmed', 'completed')
");
$dailyCoversStmt->execute([$startDate, $endDate]);
$dailyCovers = (int)$dailyCoversStmt->fetchColumn();

$dailyCancelStmt = $pdo->prepare("
    SELECT
        (SELECT COUNT(*) FROM orders WHERE DATE(order_date) BETWEEN ? AND ? AND order_status = 'cancelled') +
        (SELECT COUNT(*) FROM reservations WHERE DATE(reservation_datetime) BETWEEN ? AND ? AND reservation_status IN ('cancelled','rejected')) AS cancel_total,
        (SELECT COUNT(*) FROM payments WHERE DATE(COALESCE(refunded_at, created_at)) BETWEEN ? AND ? AND payment_status = 'refunded') AS refund_count
");
$dailyCancelStmt->execute([$startDate, $endDate, $startDate, $endDate, $startDate, $endDate]);
$dailyCancelRow = $dailyCancelStmt->fetch(PDO::FETCH_ASSOC);

$dailyTopStmt = $pdo->prepare("
    SELECT m.food_name, SUM(oi.quantity) AS qty
    FROM order_items oi
    INNER JOIN orders o ON o.order_id = oi.order_id
    INNER JOIN menu_items m ON m.food_id = oi.food_id
    WHERE DATE(o.order_date) BETWEEN ? AND ? AND o.order_status <> 'cancelled'
    GROUP BY m.food_id, m.food_name
    ORDER BY qty DESC
    LIMIT 1
");
$dailyTopStmt->execute([$startDate, $endDate]);
$dailyTopItem = $dailyTopStmt->fetch(PDO::FETCH_ASSOC);

// 1. Overall Revenue & Orders in date range
$orderStats = $pdo->prepare("
    SELECT 
        COUNT(*) AS total_orders,
        COALESCE(SUM(CASE WHEN order_type = 'dine_in' THEN 1 ELSE 0 END), 0) AS dine_in_count,
        COALESCE(SUM(CASE WHEN order_type = 'takeaway' THEN 1 ELSE 0 END), 0) AS takeaway_count,
        COALESCE((
            SELECT SUM(p.amount)
            FROM payments p
            LEFT JOIN orders paid_orders ON paid_orders.order_id = p.order_id
            WHERE p.payment_status = 'paid'
              AND (
                    paid_orders.order_status = 'completed'
                    OR (p.order_id IS NULL AND EXISTS (
                        SELECT 1 FROM orders covered_order
                        WHERE covered_order.reservation_id = p.reservation_id
                          AND covered_order.order_status = 'completed'
                    ))
              )
              AND DATE(COALESCE(p.payment_date, p.created_at)) BETWEEN ? AND ?
        ), 0) AS completed_sales
    FROM orders
    WHERE DATE(order_date) BETWEEN ? AND ?
");
$orderStats->execute([$startDate, $endDate, $startDate, $endDate]);
$salesData = $orderStats->fetch(PDO::FETCH_ASSOC);
$salesData["total_sales"] = getCollectedRevenue($pdo, $startDate, $endDate);

// 2. Reservation stats in date range
$resStats = $pdo->prepare("
    SELECT 
        COUNT(*) AS total_reservations,
        COALESCE(SUM(CASE WHEN reservation_status = 'confirmed' THEN 1 ELSE 0 END), 0) AS confirmed_count,
        COALESCE(SUM(CASE WHEN reservation_status = 'completed' THEN 1 ELSE 0 END), 0) AS completed_count,
        COALESCE(SUM(CASE WHEN reservation_status IN ('cancelled', 'rejected') THEN 1 ELSE 0 END), 0) AS cancelled_count
    FROM reservations
    WHERE DATE(reservation_datetime) BETWEEN ? AND ?
");
$resStats->execute([$startDate, $endDate]);
$resData = $resStats->fetch(PDO::FETCH_ASSOC);

// 3. Top selling menu items
$topItems = $pdo->prepare("
    SELECT 
        m.food_name,
        c.category_name,
        SUM(oi.quantity) AS total_qty,
        SUM(oi.subtotal) AS total_revenue
    FROM order_items oi
    INNER JOIN orders o ON oi.order_id = o.order_id
    INNER JOIN menu_items m ON oi.food_id = m.food_id
    LEFT JOIN food_categories c ON m.category_id = c.category_id
    WHERE DATE(o.order_date) BETWEEN ? AND ?
      AND o.order_status <> 'cancelled'
      AND (
          EXISTS (SELECT 1 FROM payments p WHERE p.order_id = o.order_id AND p.payment_status = 'paid')
          OR EXISTS (
              SELECT 1 FROM payments p
              WHERE p.reservation_id = o.reservation_id
                AND p.order_id IS NULL
                AND p.payment_status = 'paid'
          )
      )
    GROUP BY m.food_id, m.food_name, c.category_name
    ORDER BY total_qty DESC
    LIMIT 10
");
$topItems->execute([$startDate, $endDate]);
$popularDishes = $topItems->fetchAll(PDO::FETCH_ASSOC);

// 4. Table utilization
$tableUsage = $pdo->prepare("
    SELECT 
        t.table_number,
        t.capacity,
        COUNT(r.reservation_id) AS booking_count
    FROM restaurant_tables t
    LEFT JOIN reservations r ON t.table_id = r.table_id AND DATE(r.reservation_datetime) BETWEEN ? AND ?
    WHERE t.table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
    GROUP BY t.table_id
    ORDER BY t.table_number ASC
");
$tableUsage->execute([$startDate, $endDate]);
$tablesReport = $tableUsage->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = "Reports";
include "../includes/admin_header.php";

// AI Shift Insights Copilot (uses Gemini if requested & configured, with instant smart fallback)
$aiShiftBrief = "";
$aiCancels = (int)($dailyCancelRow["cancel_total"] ?? 0);
$aiRefunds = (int)($dailyCancelRow["refund_count"] ?? 0);
$aiTopName = $dailyTopItem["food_name"] ?? "No items sold yet";
$aiTopQty = (int)($dailyTopItem["qty"] ?? 0);

if (!empty($_GET["ai_brief"])) {
    $briefPrompt = "You are Bella AI Ops Copilot for Bella Vista Dining. Summarize restaurant performance for the selected reporting period in 2-3 concise, actionable sentences for the manager.";
    $briefContext = "Period: $periodLabel. Revenue: ₱" . number_format($dailyRevenue, 2)
        . ". Covers Served: $dailyCovers guests. Cancellations: $aiCancels. Refunds: $aiRefunds. Top Dish: $aiTopName ($aiTopQty sold).";
    $aiShiftBrief = callGeminiAI($briefPrompt, [["role" => "user", "text" => $briefContext]]) ?: "";
}
if ($aiShiftBrief === "") {
    $revText = $dailyRevenue > 0
        ? "Revenue for $periodLabel reached ₱" . number_format($dailyRevenue, 2) . " across $dailyCovers served covers."
        : "No paid revenue has been recorded yet for $periodLabel.";
    $topText = $aiTopQty > 0
        ? " Top performer: $aiTopName ($aiTopQty sold) — ensure prep stock is topped up."
        : " Monitor incoming orders to spot the period's top-moving dish.";
    $riskText = ($aiCancels + $aiRefunds) > 0
        ? " Watch out for $aiCancels cancellation(s) and $aiRefunds refund(s); review details in Activity Log."
        : " Zero cancellations or refunds recorded for this period.";
    $aiShiftBrief = $revText . $topText . $riskText;
}
?>

<div class="container-fluid py-3">

    <div class="admin-page-header d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <span class="dashboard-eyebrow">PERFORMANCE &amp; INSIGHTS</span>
            <h2 class="font-serif mb-1">Reports &amp; Analytics</h2>
            <p class="text-muted mb-0 small">Overview of restaurant performance, sales, bookings, and food trends.</p>
        </div>
        <div>
            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#reportFilterModal">
                <i class="bi bi-funnel me-1"></i>Filter <span class="badge bg-light text-dark ms-1"><?= e(ucfirst($filterType)) ?> · <?= e($periodLabel) ?></span>
            </button>
        </div>
    </div>

    <!-- SUMMARY FOR THE SELECTED REPORT PERIOD -->
    <div class="card shadow-sm border-0 mb-4" style="background: linear-gradient(135deg, #FFFFFF 0%, #F8F5F0 100%);">
        <div class="card-body p-3 p-lg-4">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <span class="dashboard-eyebrow">PERIOD SUMMARY</span>
                    <h5 class="font-serif mb-0">Summary Report &mdash; <?= e($periodLabel) ?></h5>
                </div>
            </div>
            <div class="row g-3">
                <div class="col-6 col-lg-3">
                    <div class="p-3 rounded-3 bg-white border">
                        <small class="text-muted text-uppercase fw-bold" style="font-size: 10px; letter-spacing: .05em;">Paid Revenue</small>
                        <div class="fs-4 font-serif fw-bold text-dark mt-1">&#8369;<?= number_format($dailyRevenue, 2) ?></div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="p-3 rounded-3 bg-white border">
                        <small class="text-muted text-uppercase fw-bold" style="font-size: 10px; letter-spacing: .05em;">Covers Served</small>
                        <div class="fs-4 font-serif fw-bold text-dark mt-1"><?= $dailyCovers ?> Guests</div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="p-3 rounded-3 bg-white border">
                        <small class="text-muted text-uppercase fw-bold" style="font-size: 10px; letter-spacing: .05em;">Cancellations / Refunds</small>
                        <div class="fs-4 font-serif fw-bold text-dark mt-1"><?= (int)($dailyCancelRow["cancel_total"] ?? 0) ?> / <?= (int)($dailyCancelRow["refund_count"] ?? 0) ?></div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="p-3 rounded-3 bg-white border">
                        <small class="text-muted text-uppercase fw-bold" style="font-size: 10px; letter-spacing: .05em;">Top Selling Item</small>
                        <div class="fs-6 fw-bold text-dark mt-2 text-truncate" title="<?= e($dailyTopItem["food_name"] ?? "No sales") ?>">
                            <?= e($dailyTopItem["food_name"] ?? "No sales yet") ?>
                            <?php if (!empty($dailyTopItem["qty"])): ?>
                                <span class="badge bg-light text-dark border ms-1"><?= (int)$dailyTopItem["qty"] ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- BELLA AI SHIFT INSIGHTS COPILOT -->
    <div class="card shadow-sm border-0 mb-4" style="border-left: 4px solid var(--primary) !important;">
        <div class="card-body p-3 p-lg-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div class="flex-grow-1">
                <div class="d-flex align-items-center gap-2 mb-1">
                    <span class="badge rounded-pill" style="background: rgba(85,107,93,0.12); color: var(--primary-dark);">
                        <i class="bi bi-stars me-1"></i>Bella AI Shift Copilot
                    </span>
                </div>
                <p class="mb-0 text-dark small" style="line-height: 1.55;">
                    <?= e($aiShiftBrief) ?>
                </p>
            </div>
            <a href="reports.php?<?= e($filterQuery) ?>&ai_brief=1"
               class="btn btn-sm btn-outline-primary rounded-pill px-3 flex-shrink-0">
                <i class="bi bi-arrow-clockwise me-1"></i> Refresh AI Brief
            </a>
        </div>
    </div>

    <!-- KPI STATS -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card p-3 shadow-sm border-0 border-start border-success border-4">
                <small class="text-muted text-uppercase fw-semibold">Total Paid Revenue</small>
                <h3 class="mt-2 mb-0 text-success">&#8369;<?= number_format((float)$salesData["total_sales"], 2) ?></h3>
                <small class="text-muted"><?= (int)$salesData["total_orders"] ?> total orders</small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 shadow-sm border-0 border-start border-info border-4">
                <small class="text-muted text-uppercase fw-semibold">Completed Sales</small>
                <h3 class="mt-2 mb-0 text-info">&#8369;<?= number_format((float)$salesData["completed_sales"], 2) ?></h3>
                <small class="text-muted">Settled and fulfilled orders</small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 shadow-sm border-0 border-start border-primary border-4">
                <small class="text-muted text-uppercase fw-semibold">Dine-in vs Takeaway</small>
                <h3 class="mt-2 mb-0"><?= (int)$salesData["dine_in_count"] ?> / <?= (int)$salesData["takeaway_count"] ?></h3>
                <small class="text-muted">Dine-in vs Takeaway orders</small>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 shadow-sm border-0 border-start border-warning border-4">
                <small class="text-muted text-uppercase fw-semibold">Total Table Bookings</small>
                <h3 class="mt-2 mb-0 text-warning"><?= (int)$resData["total_reservations"] ?></h3>
                <small class="text-muted"><?= (int)$resData["confirmed_count"] ?> Confirmed | <?= (int)$resData["completed_count"] ?> Completed</small>
            </div>
        </div>
    </div>

    <div class="row g-4">
        <!-- TOP SELLING DISHES -->
        <div class="col-lg-6">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0">Top 10 Selling Dishes</h5>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Dish</th>
                                <th>Category</th>
                                <th class="text-center">Qty Sold</th>
                                <th class="text-end">Revenue</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (count($popularDishes) > 0): ?>
                                <?php foreach ($popularDishes as $dish): ?>
                                    <tr>
                                        <td><strong><?= e($dish["food_name"]) ?></strong></td>
                                        <td><span class="badge bg-light text-dark border"><?= e($dish["category_name"] ?? 'General') ?></span></td>
                                        <td class="text-center fw-bold"><?= (int)$dish["total_qty"] ?></td>
                                        <td class="text-end text-success fw-bold">&#8369;<?= number_format((float)$dish["total_revenue"], 2) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php else: ?>
                                <tr>
                                    <td colspan="4" class="text-center text-muted py-4">No dish sales recorded in this period.</td>
                                </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- 20 FIXED TABLES UTILIZATION -->
        <div class="col-lg-6">
            <div class="card shadow-sm border-0 h-100">
                <div class="card-header bg-white py-3">
                    <h5 class="mb-0">Table Booking Frequency</h5>
                </div>
                <div class="table-responsive" style="max-height: 480px; overflow-y: auto;">
                    <table class="table table-hover align-middle mb-0">
                        <thead class="table-light">
                            <tr>
                                <th>Table #</th>
                                <th>Capacity</th>
                                <th>Total Bookings</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($tablesReport as $tbl): ?>
                                <tr>
                                    <td><strong><?= e($tbl["table_number"]) ?></strong></td>
                                    <td><?= (int)$tbl["capacity"] ?> Persons</td>
                                    <td>
                                        <span class="badge <?= $tbl["booking_count"] > 0 ? 'bg-success' : 'bg-secondary' ?>">
                                            <?= (int)$tbl["booking_count"] ?> reservations
                                        </span>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>

</div>

<div class="modal fade" id="reportFilterModal" tabindex="-1" aria-labelledby="reportFilterTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="GET" action="reports.php">
                <div class="modal-header">
                    <h2 class="modal-title fs-5" id="reportFilterTitle"><i class="bi bi-funnel me-2"></i>Filter Reports</h2>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label" for="reportFilterType">Choose a period</label>
                    <select class="form-select mb-3" id="reportFilterType" name="filter_type">
                        <option value="day" <?= $filterType === "day" ? "selected" : "" ?>>Day</option>
                        <option value="month" <?= $filterType === "month" ? "selected" : "" ?>>Month</option>
                        <option value="year" <?= $filterType === "year" ? "selected" : "" ?>>Year</option>
                    </select>
                    <div id="reportFilterDayWrap" class="report-period-value">
                        <label class="form-label" for="reportFilterDay">Select day</label>
                        <input class="form-control" id="reportFilterDay" name="filter_value" type="date" value="<?= e($dayFilterValue) ?>" <?= $filterType === "day" ? "" : "disabled" ?> required>
                    </div>
                    <div id="reportFilterMonthWrap" class="report-period-value">
                        <label class="form-label" for="reportFilterMonth">Select month</label>
                        <input class="form-control" id="reportFilterMonth" name="filter_value" type="month" value="<?= e($monthFilterValue) ?>" <?= $filterType === "month" ? "" : "disabled" ?> required>
                    </div>
                    <div id="reportFilterYearWrap" class="report-period-value">
                        <label class="form-label" for="reportFilterYear">Select year</label>
                        <input class="form-control" id="reportFilterYear" name="filter_value" type="number" min="2000" max="2100" step="1" value="<?= e($yearFilterValue) ?>" <?= $filterType === "year" ? "" : "disabled" ?> required>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="bi bi-funnel me-1"></i>Filter</button>
                </div>
            </form>
        </div>
    </div>
</div>
<script>
(() => {
    const selector = document.getElementById('reportFilterType');
    if (!selector) return;
    const fields = {
        day: { wrap: document.getElementById('reportFilterDayWrap'), input: document.getElementById('reportFilterDay') },
        month: { wrap: document.getElementById('reportFilterMonthWrap'), input: document.getElementById('reportFilterMonth') },
        year: { wrap: document.getElementById('reportFilterYearWrap'), input: document.getElementById('reportFilterYear') }
    };
    const updatePeriodField = () => Object.entries(fields).forEach(([type, field]) => {
        const active = selector.value === type;
        field.wrap.hidden = !active;
        field.input.disabled = !active;
    });
    selector.addEventListener('change', updatePeriodField);
    updatePeriodField();
})();
</script>

</div> <!-- main-content end -->
</div> <!-- admin-layout end -->

</body>
</html>

