
<?php

require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");
ensureUniqueFeaturesSchema($pdo);

if (($_GET["ajax"] ?? "") === "pending_order_count") {
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode([
        "pending_order_count" => (int)$pdo->query("SELECT COUNT(*) FROM orders WHERE order_status = 'pending'")->fetchColumn()
    ]);
    exit;
}

$cancellationMessage = "";
$cancellationMessageType = "success";
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "handle_cancellation_request") {
    verifyCsrfToken();
    $requestId = filter_var($_POST["request_id"] ?? 0, FILTER_VALIDATE_INT);
    $decision = $_POST["decision"] ?? "";
    try {
        if (!$requestId || !in_array($decision, ["cancel", "decline"], true)) {
            throw new Exception("Invalid cancellation request.");
        }
        $pdo->beginTransaction();
        $requestStmt = $pdo->prepare("SELECT * FROM cancellation_requests WHERE request_id = ? AND request_status = 'pending' FOR UPDATE");
        $requestStmt->execute([$requestId]);
        $cancelRequest = $requestStmt->fetch(PDO::FETCH_ASSOC);
        if (!$cancelRequest) throw new Exception("This request has already been handled.");

        if ($decision === "decline") {
            $pdo->prepare("UPDATE cancellation_requests SET request_status = 'declined', handled_by = ?, handled_at = NOW() WHERE request_id = ?")
                ->execute([(int)$_SESSION["user_id"], $requestId]);
            $cancellationMessage = "Cancellation request declined.";
        } elseif ($cancelRequest["request_type"] === "order") {
            $orderStmt = $pdo->prepare("SELECT order_status FROM orders WHERE order_id = ? FOR UPDATE");
            $orderStmt->execute([(int)$cancelRequest["target_id"]]);
            $orderStatus = $orderStmt->fetchColumn();
            if (!$orderStatus || in_array($orderStatus, ["completed", "cancelled"], true)) {
                throw new Exception("That order is already complete or cancelled.");
            }
            $pdo->prepare("UPDATE orders SET order_status = 'cancelled' WHERE order_id = ?")
                ->execute([(int)$cancelRequest["target_id"]]);
            $pdo->prepare("UPDATE payments SET payment_status = 'failed', payment_date = NULL WHERE order_id = ? AND payment_status = 'pending'")
                ->execute([(int)$cancelRequest["target_id"]]);
            $pdo->prepare("UPDATE cancellation_requests SET request_status = 'approved', handled_by = ?, handled_at = NOW() WHERE request_id = ?")
                ->execute([(int)$_SESSION["user_id"], $requestId]);
            logAudit($pdo, 'order_cancelled_by_request', 'order', (int)$cancelRequest["target_id"], 'Admin approved customer cancellation request');
            $cancellationMessage = "Order #" . (int)$cancelRequest["target_id"] . " cancelled from the request notice.";
        } else {
            $resStmt = $pdo->prepare("SELECT table_id, reservation_status FROM reservations WHERE reservation_id = ? FOR UPDATE");
            $resStmt->execute([(int)$cancelRequest["target_id"]]);
            $reservation = $resStmt->fetch(PDO::FETCH_ASSOC);
            if (!$reservation || !in_array($reservation["reservation_status"], ["pending", "confirmed"], true)) {
                throw new Exception("That reservation is no longer active.");
            }
            $reservationId = (int)$cancelRequest["target_id"];
            $pdo->prepare("UPDATE reservations SET reservation_status = 'cancelled' WHERE reservation_id = ?")
                ->execute([$reservationId]);
            $pdo->prepare("UPDATE orders SET order_status = 'cancelled' WHERE reservation_id = ? AND order_status IN ('pending', 'confirmed', 'preparing', 'ready', 'served')")
                ->execute([$reservationId]);
            $pdo->prepare("UPDATE cancellation_requests cr INNER JOIN orders o ON o.order_id = cr.target_id SET cr.request_status = 'approved', cr.handled_by = ?, cr.handled_at = NOW() WHERE cr.request_type = 'order' AND cr.request_status = 'pending' AND o.reservation_id = ?")
                ->execute([(int)$_SESSION["user_id"], $reservationId]);
            $pdo->prepare("UPDATE payments p INNER JOIN orders o ON o.order_id = p.order_id SET p.payment_status = 'failed', p.payment_date = NULL WHERE o.reservation_id = ? AND o.order_status = 'cancelled' AND p.payment_status = 'pending'")
                ->execute([$reservationId]);
            if (!empty($reservation["table_id"])) {
                $activeTableCheck = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE table_id = ? AND reservation_id <> ? AND reservation_status IN ('pending', 'confirmed') AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW()");
                $activeTableCheck->execute([(int)$reservation["table_id"], $reservationId]);
                if ((int)$activeTableCheck->fetchColumn() === 0) {
                    $pdo->prepare("UPDATE restaurant_tables SET table_status = 'available' WHERE table_id = ? AND LOWER(table_status) IN ('reserved', 'occupied')")
                        ->execute([(int)$reservation["table_id"]]);
                }
            }
            $pdo->prepare("UPDATE cancellation_requests SET request_status = 'approved', handled_by = ?, handled_at = NOW() WHERE request_id = ?")
                ->execute([(int)$_SESSION["user_id"], $requestId]);
            logAudit($pdo, 'reservation_cancelled_by_request', 'reservation', $reservationId, 'Admin approved customer cancellation request');
            $cancellationMessage = "Reservation #" . str_pad((string)$reservationId, 4, "0", STR_PAD_LEFT) . " cancelled from the request notice.";
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $cancellationMessage = $e->getMessage();
        $cancellationMessageType = "warning";
    }
}

// ==========================================
// DASHBOARD STATISTICS (Single aggregated query + revenue)
// ==========================================
$stats = $pdo->query("
    SELECT
        (SELECT COUNT(*) FROM users WHERE role = 'customer') AS customer_count,
        (SELECT COUNT(*) FROM users WHERE role = 'staff') AS staff_count,
        (SELECT COUNT(*) FROM menu_items) AS food_count,
        (SELECT COUNT(*) FROM reservations) AS reservation_count,
        (SELECT COUNT(*) FROM orders) AS order_count,
        (SELECT COUNT(*) FROM restaurant_tables WHERE table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$') AS table_count,
        (SELECT COUNT(*) FROM reservations WHERE reservation_status = 'pending') AS pending_reservation_count,
        (SELECT COUNT(*) FROM orders WHERE order_status = 'pending') AS pending_order_count
")->fetch(PDO::FETCH_ASSOC);

$customerCount           = (int)($stats['customer_count'] ?? 0);
$staffCount              = (int)($stats['staff_count'] ?? 0);
$foodCount               = (int)($stats['food_count'] ?? 0);
$reservationCount        = (int)($stats['reservation_count'] ?? 0);
$orderCount              = (int)($stats['order_count'] ?? 0);
$tableCount              = (int)($stats['table_count'] ?? 0);
$pendingReservationCount = (int)($stats['pending_reservation_count'] ?? 0);
$pendingOrderCount       = (int)($stats['pending_order_count'] ?? 0);

$staffOnDuty = $pdo->query("
    SELECT user_id, full_name, email, account_status, staff_on_duty, staff_on_duty_since
    FROM users
    WHERE role = 'staff'
    ORDER BY (staff_on_duty = 1 AND account_status = 'active') DESC, full_name ASC
")->fetchAll(PDO::FETCH_ASSOC);
$staffOnDutyCount = count(array_filter($staffOnDuty, static fn($staff) => (int)$staff['staff_on_duty'] === 1 && $staff['account_status'] === 'active'));

$pendingCancellationRequests = $pdo->query("
    SELECT cr.request_id, cr.request_type, cr.target_id, cr.requested_at, cr.request_comment,
           u.full_name AS customer_name,
           o.order_status, o.order_date, o.total_amount,
           r.reservation_status, r.reservation_datetime, r.number_of_guests,
           (SELECT COUNT(*) FROM orders linked WHERE linked.reservation_id = r.reservation_id AND linked.order_status IN ('pending', 'confirmed', 'preparing', 'ready', 'served')) AS attached_order_count
    FROM cancellation_requests cr
    INNER JOIN users u ON u.user_id = cr.customer_id
    LEFT JOIN orders o ON cr.request_type = 'order' AND o.order_id = cr.target_id
    LEFT JOIN reservations r ON cr.request_type = 'reservation' AND r.reservation_id = cr.target_id
    WHERE cr.request_status = 'pending'
    ORDER BY cr.requested_at ASC
")->fetchAll(PDO::FETCH_ASSOC);

// Count collected payments only; exclude canceled orders and canceled reservation deposits.
$totalRevenue = getCollectedRevenue($pdo);


// ==========================================
// RECENT RESERVATIONS
// ==========================================

$recentReservations = $pdo->query("
    SELECT
        r.reservation_id,
        u.full_name,
        r.reservation_datetime,
        r.number_of_guests,
        r.reservation_status,
        r.occasion,
        r.occasion_message,
        r.staff_preparation_notes
    FROM reservations r
    INNER JOIN users u
        ON r.customer_id = u.user_id
    ORDER BY r.created_at DESC
    LIMIT 5
")->fetchAll();


// ==========================================
// RECENT ORDERS
// ==========================================

$recentOrders = $pdo->query("
    SELECT
        o.order_id,
        u.full_name,
        o.total_amount,
        o.order_status,
        o.order_date
    FROM orders o
    INNER JOIN users u
        ON o.customer_id = u.user_id
    ORDER BY o.order_date DESC
    LIMIT 5
")->fetchAll();


// Include admin header
$pageTitle = "Dashboard";
include "../includes/admin_header.php";

?>

<!-- ======================================
     DASHBOARD OVERVIEW
======================================= -->

<div class="dashboard-welcome mb-4 d-flex flex-wrap justify-content-between align-items-center gap-3">
    <div class="dashboard-welcome-copy">
        <span class="dashboard-eyebrow">RESTAURANT OVERVIEW</span>
        <h1 class="font-serif mb-1">Welcome back, <?= e(explode(' ', trim($_SESSION['full_name'] ?? 'Admin'))[0]) ?>.</h1>
        <p class="mb-0">Here’s how Bella Vista is doing today.</p>
    </div>
    <div class="dashboard-actions">
        <a href="reservations.php" class="btn dashboard-action-primary"><i class="bi bi-calendar-check" aria-hidden="true"></i><span>Reservations</span></a>
        <a href="orders.php" class="btn dashboard-action-secondary"><i class="bi bi-receipt" aria-hidden="true"></i><span>Orders</span></a>
        <a href="reports.php" class="btn dashboard-action-secondary"><i class="bi bi-bar-chart-line" aria-hidden="true"></i><span>Reports</span></a>
    </div>
</div>

    <div id="dashboardNewOrdersNotice" class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-3 dashboard-new-orders-notice <?= $pendingOrderCount > 0 ? '' : 'd-none' ?>" role="status" aria-live="polite">
        <div class="d-flex align-items-start gap-3">
            <span class="dashboard-new-orders-icon"><i class="bi bi-bell-fill" aria-hidden="true"></i></span>
            <div>
                <strong id="dashboardNewOrdersMessage"><?= $pendingOrderCount ?> new customer order<?= $pendingOrderCount === 1 ? '' : 's' ?> waiting for confirmation</strong>
                <div class="small mt-1">Staff can see the orders now. They can start preparing only after you confirm them.</div>
            </div>
        </div>
        <a href="orders.php?status=pending" class="btn btn-primary dashboard-review-orders">Review and confirm orders <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
    </div>

<?php if ($cancellationMessage): ?>
    <div class="alert alert-<?= e($cancellationMessageType) ?> alert-dismissible fade show" role="alert">
        <?= e($cancellationMessage) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
<?php endif; ?>

<?php if ($pendingCancellationRequests): ?>
    <div class="content-box mb-4 border border-warning-subtle dashboard-request-panel">
        <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
            <div>
                <h4 class="mb-1"><i class="bi bi-bell me-2 text-warning"></i>Cancellation requests</h4>
                <p class="text-muted small mb-0">Review and action customer requests from here.</p>
            </div>
            <span class="badge rounded-pill bg-warning text-dark px-3 py-2"><?= count($pendingCancellationRequests) ?> pending</span>
        </div>
        <div class="d-flex flex-column gap-2">
            <?php foreach ($pendingCancellationRequests as $cancelRequest): ?>
                <?php
                    $isOrderRequest = $cancelRequest["request_type"] === "order";
                    $targetLabel = $isOrderRequest
                        ? "Order #" . str_pad((string)$cancelRequest["target_id"], 4, "0", STR_PAD_LEFT)
                        : "Reservation #" . str_pad((string)$cancelRequest["target_id"], 4, "0", STR_PAD_LEFT);
                    $cancelConfirm = "Approve cancellation of " . $targetLabel . "?";
                    if (!$isOrderRequest && (int)$cancelRequest["attached_order_count"] > 0) {
                        $cancelConfirm .= " This will also cancel " . (int)$cancelRequest["attached_order_count"] . " attached order(s).";
                    }
                ?>
                <div class="border rounded-3 p-3 d-flex flex-wrap justify-content-between align-items-center gap-3 dashboard-request-card">
                    <div>
                        <div class="fw-semibold">
                            <?= e($cancelRequest["customer_name"]) ?> requested to cancel <?= e($targetLabel) ?>
                            <span class="badge bg-light text-dark border ms-1"><?= $isOrderRequest ? 'Order' : 'Reservation' ?></span>
                        </div>
                        <div class="small text-muted mt-1">
                            <?php if ($isOrderRequest): ?>
                                Status: <?= e(ucfirst((string)$cancelRequest["order_status"])) ?>
                                &bull; Placed <?= e(date("M j, Y · g:i A", strtotime($cancelRequest["order_date"]))) ?>
                                &bull; ₱<?= number_format((float)$cancelRequest["total_amount"], 2) ?>
                            <?php else: ?>
                                Scheduled <?= e(date("M j, Y · g:i A", strtotime($cancelRequest["reservation_datetime"]))) ?>
                                &bull; <?= (int)$cancelRequest["number_of_guests"] ?> guest(s)
                                <?php if ((int)$cancelRequest["attached_order_count"] > 0): ?>
                                    &bull; Also cancels <?= (int)$cancelRequest["attached_order_count"] ?> attached order(s)
                                <?php endif; ?>
                            <?php endif; ?>
                            &bull; Requested <?= e(date("M j, Y · g:i A", strtotime($cancelRequest["requested_at"]))) ?>
                        </div>
                        <?php if (!empty($cancelRequest["request_comment"])): ?>
                            <div class="small mt-2 p-2 rounded bg-light dashboard-request-comment"><strong>Customer comment:</strong> <?= nl2br(e($cancelRequest["request_comment"])) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="d-flex gap-2 flex-wrap dashboard-request-actions">
                        <form method="POST" class="m-0" data-confirm="<?= e($cancelConfirm) ?>" data-confirm-title="Confirm cancellation?" data-confirm-text="Yes, Cancel" data-confirm-variant="danger">
                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                            <input type="hidden" name="action" value="handle_cancellation_request">
                            <input type="hidden" name="request_id" value="<?= (int)$cancelRequest["request_id"] ?>">
                            <input type="hidden" name="decision" value="cancel">
                            <button type="submit" class="btn btn-danger btn-sm"><i class="bi bi-x-circle me-1"></i>Cancel <?= $isOrderRequest ? 'Order' : 'Reservation' ?></button>
                        </form>
                        <form method="POST" class="m-0" data-confirm="Decline this cancellation request?" data-confirm-title="Decline request?" data-confirm-text="Decline" data-confirm-variant="warning">
                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                            <input type="hidden" name="action" value="handle_cancellation_request">
                            <input type="hidden" name="request_id" value="<?= (int)$cancelRequest["request_id"] ?>">
                            <input type="hidden" name="decision" value="decline">
                            <button type="submit" class="btn btn-outline-secondary btn-sm">Decline</button>
                        </form>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>


<!-- DASHBOARD STATISTICS -->

<div class="dashboard-cards dashboard-stat-grid">

    <div class="dashboard-card"><a class="dashboard-card-link" href="customers.php" aria-label="View all customers">
        <div class="d-flex align-items-center justify-content-between"><span class="stat-icon"><i class="bi bi-people"></i></span><i class="bi bi-arrow-up-right stat-arrow" aria-hidden="true"></i></div>
        <p>Total Customers</p>
        <h2><?php echo $customerCount; ?></h2>
    </a></div>

    <div class="dashboard-card"><a class="dashboard-card-link" href="staff.php" aria-label="Manage staff accounts">
        <div class="d-flex align-items-center justify-content-between"><span class="stat-icon"><i class="bi bi-person-badge"></i></span><i class="bi bi-arrow-up-right stat-arrow" aria-hidden="true"></i></div>
        <p>Total Staff</p>
        <h2><?php echo $staffCount; ?></h2>
    </a></div>

    <div class="dashboard-card"><a class="dashboard-card-link" href="menu.php" aria-label="Manage menu items">
        <div class="d-flex align-items-center justify-content-between"><span class="stat-icon"><i class="bi bi-egg-fried"></i></span><i class="bi bi-arrow-up-right stat-arrow" aria-hidden="true"></i></div>
        <p>Total Food Items</p>
        <h2><?php echo $foodCount; ?></h2>
    </a></div>

    <div class="dashboard-card"><a class="dashboard-card-link" href="reservations.php" aria-label="View all reservations">
        <div class="d-flex align-items-center justify-content-between"><span class="stat-icon"><i class="bi bi-calendar-check"></i></span><i class="bi bi-arrow-up-right stat-arrow" aria-hidden="true"></i></div>
        <p>Total Reservations</p>
        <h2><?php echo $reservationCount; ?></h2>
    </a></div>

    <div class="dashboard-card"><a class="dashboard-card-link" href="orders.php" aria-label="View all orders">
        <div class="d-flex align-items-center justify-content-between"><span class="stat-icon"><i class="bi bi-receipt"></i></span><i class="bi bi-arrow-up-right stat-arrow" aria-hidden="true"></i></div>
        <p>Total Orders</p>
        <h2><?php echo $orderCount; ?></h2>
    </a></div>

    <div class="dashboard-card"><a class="dashboard-card-link" href="tables.php" aria-label="Manage restaurant tables">
        <div class="d-flex align-items-center justify-content-between"><span class="stat-icon"><i class="bi bi-grid-3x3"></i></span><i class="bi bi-arrow-up-right stat-arrow" aria-hidden="true"></i></div>
        <p>Restaurant Tables</p>
        <h2><?php echo $tableCount; ?></h2>
    </a></div>

    <div class="dashboard-card"><a class="dashboard-card-link" href="reservations.php?status=pending" aria-label="View pending reservations">
        <div class="d-flex align-items-center justify-content-between"><span class="stat-icon stat-icon-alert"><i class="bi bi-hourglass-split"></i></span><i class="bi bi-arrow-up-right stat-arrow" aria-hidden="true"></i></div>
        <p>Pending Reservations</p>
        <h2><?php echo $pendingReservationCount; ?></h2>
    </a></div>

    <div class="dashboard-card"><a class="dashboard-card-link" href="orders.php?status=pending" aria-label="View pending orders">
        <div class="d-flex align-items-center justify-content-between"><span class="stat-icon stat-icon-alert"><i class="bi bi-bell"></i></span><i class="bi bi-arrow-up-right stat-arrow" aria-hidden="true"></i></div>
        <p>Pending Orders</p>
        <h2 id="dashboardPendingOrderCount"><?php echo $pendingOrderCount; ?></h2>
    </a></div>

    <div class="dashboard-card revenue-card"><a class="dashboard-card-link" href="payments.php?status=paid" aria-label="View paid payments">
        <div class="d-flex align-items-center justify-content-between"><span class="stat-icon"><i class="bi bi-currency-exchange"></i></span><i class="bi bi-arrow-up-right stat-arrow" aria-hidden="true"></i></div>
        <p>Total Revenue</p>
        <h2>&#8369;<?php echo number_format((float)$totalRevenue, 2); ?></h2>
    </a></div>

</div>


<div class="content-box mb-4 dashboard-staff-panel">
    <div class="d-flex justify-content-between align-items-center gap-3 mb-3">
        <div>
            <h4 class="mb-1">Staff duty status</h4>
            <p class="text-muted small mb-0">Status updates when staff sign in and sign out.</p>
        </div>
        <span class="badge rounded-pill bg-success-subtle text-success border border-success px-3 py-2"><?= $staffOnDutyCount ?> on duty</span>
    </div>
    <?php if ($staffOnDuty): ?>
        <div class="row g-2">
            <?php foreach ($staffOnDuty as $staff): ?>
                <?php $isStaffOnDuty = (int)$staff["staff_on_duty"] === 1 && $staff["account_status"] === "active"; ?>
                <div class="col-sm-6 col-lg-4 col-xl-3">
                    <div class="d-flex justify-content-between align-items-center gap-2 border rounded-3 p-3 h-100 staff-duty-card">
                        <div class="min-w-0">
                            <div class="fw-semibold text-truncate"><?= e($staff["full_name"]) ?></div>
                            <div class="small text-muted text-truncate"><?= e($staff["email"]) ?></div>
                            <?php if ($isStaffOnDuty && !empty($staff["staff_on_duty_since"])): ?>
                                <div class="small text-muted">Since <?= e(date("g:i A", strtotime($staff["staff_on_duty_since"]))) ?></div>
                            <?php endif; ?>
                        </div>
                        <span class="badge rounded-pill staff-duty-status <?= $isStaffOnDuty ? 'is-on-duty' : 'is-off-duty' ?>">
                            <?= $isStaffOnDuty ? 'On duty' : 'Off duty' ?>
                        </span>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <div class="text-muted small">No staff accounts have been added yet.</div>
    <?php endif; ?>
</div>


<!-- ======================================
     RECENT RESERVATIONS
======================================= -->

<div class="row g-4 dashboard-activity">
<div class="col-12 col-xxl-6"><div class="content-box h-100 dashboard-activity-panel">

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4 class="mb-0">Recent Reservations</h4>
        <a href="reservations.php" class="btn btn-sm btn-outline-secondary dashboard-view-all">View all <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
    </div>

    <div class="table-responsive">
    <table class="table admin-table table-hover align-middle mb-0">

        <thead>
            <tr>
                <th>ID</th>
                <th>Customer</th>
                <th>Schedule</th>
                <th>Guests</th>
                <th>Occasion / Notes</th>
                <th>Status</th>
            </tr>
        </thead>

        <tbody>

        <?php if (count($recentReservations) > 0): ?>

            <?php foreach ($recentReservations as $reservation): ?>

                <tr>

                    <td class="fw-semibold text-muted">#<?php echo e($reservation['reservation_id']); ?></td>

                    <td class="fw-semibold"><?php echo e($reservation['full_name']); ?></td>

                    <td class="text-nowrap small"><?php echo e(date('M d, Y · g:i A', strtotime($reservation['reservation_datetime']))); ?></td>

                    <td><?php echo e($reservation['number_of_guests']); ?></td>

                    <td class="small">
                        <strong><?= e(ucfirst(str_replace('_', ' ', $reservation['occasion'] ?: 'none'))) ?></strong>
                        <?php if (!empty($reservation['occasion_message'])): ?>
                            <div class="text-muted"><?= e($reservation['occasion_message']) ?></div>
                        <?php elseif (!empty($reservation['staff_preparation_notes'])): ?>
                            <div class="text-muted"><?= e($reservation['staff_preparation_notes']) ?></div>
                        <?php else: ?>
                            <div class="text-muted">No special requests</div>
                        <?php endif; ?>
                    </td>

                    <td>
                        <span class="status-pill status-<?= e(strtolower($reservation['reservation_status'])) ?>"><?php echo e(ucfirst($reservation['reservation_status'])); ?></span>
                    </td>

                </tr>

            <?php endforeach; ?>

        <?php else: ?>

            <tr>
                <td colspan="6" class="text-center text-muted py-4">No reservations found.</td>
            </tr>

        <?php endif; ?>

        </tbody>

    </table>
    </div>

</div></div>


<!-- ======================================
     RECENT ORDERS
======================================= -->

<div class="col-12 col-xxl-6"><div class="content-box h-100 dashboard-activity-panel">

    <div class="d-flex justify-content-between align-items-center mb-3">
        <h4 class="mb-0">Recent Orders</h4>
        <a href="orders.php" class="btn btn-sm btn-outline-secondary dashboard-view-all">View all <i class="bi bi-arrow-right" aria-hidden="true"></i></a>
    </div>

    <div class="table-responsive">
    <table class="table admin-table table-hover align-middle mb-0">

        <thead>
            <tr>
                <th>ID</th>
                <th>Customer</th>
                <th>Total Amount</th>
                <th>Status</th>
                <th>Order Date</th>
            </tr>
        </thead>

        <tbody>

        <?php if (count($recentOrders) > 0): ?>

            <?php foreach ($recentOrders as $order): ?>

                <tr>

                    <td class="fw-semibold text-muted">#<?php echo e($order['order_id']); ?></td>

                    <td class="fw-semibold"><?php echo e($order['full_name']); ?></td>

                    <td class="fw-semibold text-nowrap">&#8369;<?php echo number_format((float)$order['total_amount'], 2); ?></td>

                    <td>
                        <span class="status-pill status-<?= e(strtolower($order['order_status'])) ?>"><?php echo e(ucfirst($order['order_status'])); ?></span>
                    </td>

                    <td class="text-nowrap small"><?php echo e(date('M d, Y · g:i A', strtotime($order['order_date']))); ?></td>

                </tr>

            <?php endforeach; ?>

        <?php else: ?>

            <tr>
                <td colspan="5" class="text-center text-muted py-4">No orders found.</td>
            </tr>

        <?php endif; ?>

        </tbody>

    </table>
    </div>

</div></div></div>

</div>
</div>

<script>
(() => {
    if (!('IntersectionObserver' in window) || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    const targets = document.querySelectorAll(
        '.dashboard-welcome, #dashboardNewOrdersNotice, .dashboard-request-panel, .dashboard-stat-grid, .dashboard-staff-panel, .dashboard-activity-panel'
    );
    if (!targets.length) return;

    const observer = new IntersectionObserver((entries, currentObserver) => {
        entries.forEach((entry) => {
            if (!entry.isIntersecting) return;
            entry.target.classList.add('is-scroll-visible');
            currentObserver.unobserve(entry.target);
        });
    }, { threshold: 0.08, rootMargin: '0px 0px -24px 0px' });

    targets.forEach((target) => {
        target.classList.add('dashboard-scroll-reveal');
        observer.observe(target);
    });
    document.documentElement.classList.add('dashboard-scroll-reveal-ready');
})();
</script>

<script>
(() => {
    const notice = document.getElementById('dashboardNewOrdersNotice');
    const noticeMessage = document.getElementById('dashboardNewOrdersMessage');
    const countCard = document.getElementById('dashboardPendingOrderCount');

    async function refreshPendingOrders() {
        if (document.hidden) return;
        try {
            const response = await fetch('dashboard.php?ajax=pending_order_count', { cache: 'no-store' });
            if (!response.ok) return;
            const data = await response.json();
            const count = Number(data.pending_order_count) || 0;
            if (countCard) countCard.textContent = String(count);
            if (noticeMessage) {
                noticeMessage.textContent = `${count} new customer order${count === 1 ? '' : 's'} waiting for confirmation`;
            }
            if (notice) notice.classList.toggle('d-none', count < 1);
        } catch (error) {
            // Keep the dashboard usable if the background count check is unavailable.
        }
    }

    window.setInterval(refreshPendingOrders, 15000);
})();
</script>

</body>
</html>

