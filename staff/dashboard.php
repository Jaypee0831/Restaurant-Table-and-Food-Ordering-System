<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("staff");
ensureUniqueFeaturesSchema($pdo);
date_default_timezone_set("Asia/Manila");
$pdo->exec("SET time_zone = '+08:00'");

$message = "";
$messageType = "success";
$notifyCustomerOrderStatus = static function (int $orderId, string $status) use ($pdo): void {
    $orderCustomer = $pdo->prepare("SELECT customer_id FROM orders WHERE order_id = ? LIMIT 1");
    $orderCustomer->execute([$orderId]);
    $customerId = (int)$orderCustomer->fetchColumn();
    if ($customerId < 1) return;
    $labels = ["preparing" => "being prepared", "ready" => "ready for pickup/service", "served" => "served", "completed" => "completed"];
    if (!isset($labels[$status])) return;
    $displayId = "OE-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT);
    $pdo->prepare("INSERT INTO notifications (user_id, title, message, notification_type) VALUES (?, ?, ?, 'order_status')")
        ->execute([$customerId, "Order status updated", "Your order #$displayId is now " . $labels[$status] . "."]);
};

// Handle Status Updates from Staff
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();
    $action = $_POST["action"] ?? "";

    if ($action === "update_order_status") {
        $orderId = filter_var($_POST["order_id"] ?? 0, FILTER_VALIDATE_INT);
        $newStatus = $_POST["order_status"] ?? "";
        $currentStatus = $_POST["current_status"] ?? "";
        $staffId = (int)$_SESSION["user_id"];
        $staffName = trim((string)($_SESSION["full_name"] ?? "Staff"));
        $nextStatus = ["confirmed" => "preparing", "preparing" => "ready", "ready" => "served", "served" => "completed"];

        if ($orderId && $currentStatus === "pending" && $newStatus === "preparing") {
            $message = "This new order is waiting for admin confirmation before preparation can start.";
            $messageType = "warning";
        } elseif ($orderId && isset($nextStatus[$currentStatus]) && $nextStatus[$currentStatus] === $newStatus) {
            if ($currentStatus === "confirmed" && $newStatus === "preparing") {
                $stmt = $pdo->prepare("
                    UPDATE orders
                    SET order_status = 'preparing', prepared_by = ?, prepared_by_name = ?
                    WHERE order_id = ? AND order_status = 'confirmed'
                ");
                $stmt->execute([$staffId, $staffName, $orderId]);
                if ($stmt->rowCount() > 0) {
                    logAudit($pdo, 'order_status_updated', 'order', (int)$orderId, "$staffName started preparing order");
                    $notifyCustomerOrderStatus((int)$orderId, "preparing");
                    $message = "You are now preparing Order #OE-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT) . ".";
                } else {
                    $chk = $pdo->prepare("SELECT prepared_by_name, prepared_by, order_status FROM orders WHERE order_id = ?");
                    $chk->execute([$orderId]);
                    $row = $chk->fetch(PDO::FETCH_ASSOC);
                    if (($row["order_status"] ?? "") === "preparing" && (int)($row["prepared_by"] ?? 0) !== $staffId) {
                        $taker = !empty($row["prepared_by_name"]) ? $row["prepared_by_name"] : "another staff member";
                        $message = "Order #OE-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT) . " is already taken by $taker and unavailable to prepare.";
                    } else {
                        $message = "Order #OE-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT) . " has changed status. Refresh the dashboard and try again.";
                    }
                    $messageType = "warning";
                }
            } elseif ($currentStatus === "preparing" && $newStatus === "ready") {
                $stmt = $pdo->prepare("
                    UPDATE orders
                    SET order_status = 'ready'
                    WHERE order_id = ? AND order_status = 'preparing' AND (prepared_by = ? OR prepared_by IS NULL OR prepared_by = 0)
                ");
                $stmt->execute([$orderId, $staffId]);
                if ($stmt->rowCount() > 0) {
                    logAudit($pdo, 'order_status_updated', 'order', (int)$orderId, "$staffName marked order ready");
                    $notifyCustomerOrderStatus((int)$orderId, "ready");
                    $message = "Order #OE-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT) . " marked Ready.";
                } else {
                    $chk = $pdo->prepare("SELECT prepared_by_name FROM orders WHERE order_id = ?");
                    $chk->execute([$orderId]);
                    $taker = $chk->fetchColumn() ?: "another staff member";
                    $message = "Only $taker can mark Order #OE-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT) . " as Ready.";
                    $messageType = "warning";
                }
            } else {
                $stmt = $pdo->prepare("UPDATE orders SET order_status = ? WHERE order_id = ? AND order_status = ?");
                $stmt->execute([$newStatus, $orderId, $currentStatus]);
                if ($newStatus === "completed" && $stmt->rowCount() > 0) {
                    $pdo->prepare("
                        UPDATE restaurant_tables
                        SET table_status = 'clean_up'
                        WHERE table_id = (
                            SELECT table_id FROM reservations
                            WHERE reservation_id = (
                                SELECT reservation_id FROM orders WHERE order_id = ?
                            )
                        )
                        AND LOWER(table_status) IN ('occupied', 'reserved')
                    ")->execute([$orderId]);
                }
                if ($stmt->rowCount() > 0) {
                    logAudit($pdo, 'order_status_updated', 'order', (int)$orderId, "Moved from $currentStatus to $newStatus");
                    $notifyCustomerOrderStatus((int)$orderId, $newStatus);
                }
                $message = $stmt->rowCount() ? "Order #$orderId moved to " . ucfirst($newStatus) . "." : "This order was already updated. Refresh the queue.";
            }
        }
    } elseif ($action === "release_order") {
        $orderId = filter_var($_POST["order_id"] ?? 0, FILTER_VALIDATE_INT);
        $staffId = (int)$_SESSION["user_id"];
        $staffName = trim((string)($_SESSION["full_name"] ?? "Staff"));
        if ($orderId) {
            $relStmt = $pdo->prepare("
                UPDATE orders
                SET order_status = 'confirmed', prepared_by = NULL, prepared_by_name = NULL
                WHERE order_id = ? AND order_status = 'preparing' AND prepared_by = ?
            ");
            $relStmt->execute([$orderId, $staffId]);
            if ($relStmt->rowCount() > 0) {
                logAudit($pdo, 'order_released', 'order', (int)$orderId, "$staffName released order back to kitchen queue");
                $message = "Order #OE-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT) . " released back to the queue.";
            } else {
                $message = "Unable to release that order.";
                $messageType = "warning";
            }
        }
    } elseif ($action === "collect_cash") {
        $orderId = filter_var($_POST["order_id"] ?? 0, FILTER_VALIDATE_INT);
        $staffName = trim((string)($_SESSION["full_name"] ?? "Staff"));
        if ($orderId) {
            $payStmt = $pdo->prepare("
                UPDATE payments
                SET payment_status = 'paid', payment_date = NOW()
                WHERE order_id = ? AND payment_method = 'cash' AND payment_status = 'pending'
            ");
            $payStmt->execute([$orderId]);
            if ($payStmt->rowCount() > 0) {
                logAudit($pdo, 'cash_payment_collected', 'payment', (int)$orderId, "$staffName collected cash payment at counter");
                $message = "Cash payment collected for Order #OE-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT) . ".";
            } else {
                $message = "No pending cash payment found for that order.";
                $messageType = "warning";
            }
        }
    } elseif ($action === "clean_table") {
        $tableId = filter_var($_POST["table_id"] ?? 0, FILTER_VALIDATE_INT);
        if ($tableId) {
            $cleanStmt = $pdo->prepare("
                UPDATE restaurant_tables t
                SET table_status = CASE WHEN EXISTS (
                    SELECT 1 FROM reservations r
                    WHERE r.table_id = t.table_id
                      AND r.reservation_status IN ('pending','confirmed')
                      AND DATE_ADD(r.reservation_datetime, INTERVAL r.duration_minutes MINUTE) > NOW()
                ) THEN 'reserved' ELSE 'available' END
                WHERE t.table_id = ? AND LOWER(t.table_status) = 'clean_up'
            ");
            $cleanStmt->execute([$tableId]);
            if ($cleanStmt->rowCount() > 0) {
                logAudit($pdo, 'table_cleaned', 'table', (int)$tableId, "Marked table #$tableId clean and ready");
                $completeReservations = $pdo->prepare("UPDATE reservations SET reservation_status = 'completed' WHERE table_id = ? AND reservation_status IN ('pending', 'confirmed') AND reservation_datetime <= NOW()");
                $completeReservations->execute([$tableId]);
                if ($completeReservations->rowCount() > 0) {
                    logAudit($pdo, 'reservation_completed_after_cleaning', 'table', (int)$tableId, "Completed {$completeReservations->rowCount()} started reservation(s) after table cleanup");
                }
            }
            $message = $cleanStmt->rowCount() ? "Table marked clean and ready." : "That table is no longer waiting for cleanup.";
        }
    } elseif ($action === "prep_done") {
        $resId = filter_var($_POST["reservation_id"] ?? 0, FILTER_VALIDATE_INT);
        if ($resId) {
            $stmt = $pdo->prepare("UPDATE reservations SET preparation_completed = 1 WHERE reservation_id = ? AND reservation_status = 'confirmed' AND preparation_completed = 0");
            $stmt->execute([$resId]);
            if ($stmt->rowCount() > 0) {
                logAudit($pdo, 'reservation_prep_done', 'reservation', (int)$resId, "Marked table preparation ready");
                $message = "Reservation #$resId table marked ready.";
            } else {
                $statusStmt = $pdo->prepare("SELECT reservation_status, preparation_completed FROM reservations WHERE reservation_id = ?");
                $statusStmt->execute([$resId]);
                $reservationPrepStatus = $statusStmt->fetch(PDO::FETCH_ASSOC);
                if (!$reservationPrepStatus) {
                    $message = "Reservation not found.";
                } elseif ($reservationPrepStatus["reservation_status"] !== "confirmed") {
                    $message = "Table preparation is available after the admin confirms the reservation.";
                } else {
                    $message = "This reservation's table is already marked ready.";
                }
                $messageType = "warning";
            }
        }
    }
}

// Fetch Active Kitchen Orders
$kitchenOrders = $pdo->query("
    SELECT o.*, u.full_name AS customer_name, u.phone AS customer_phone,
           COALESCE(NULLIF(o.prepared_by_name, ''), su.full_name) AS preparer_name,
           rt.table_number AS order_table_number,
           (SELECT p.payment_status FROM payments p WHERE p.order_id = o.order_id ORDER BY p.payment_id DESC LIMIT 1) AS payment_status,
           (SELECT p.payment_method FROM payments p WHERE p.order_id = o.order_id ORDER BY p.payment_id DESC LIMIT 1) AS payment_method,
           (SELECT p.amount FROM payments p WHERE p.order_id = o.order_id ORDER BY p.payment_id DESC LIMIT 1) AS payment_amount,
           GROUP_CONCAT(CONCAT(oi.quantity, ' × ', m.food_name,
               IF(COALESCE(oi.special_instructions, '') <> '', CONCAT(' — ', oi.special_instructions), '')) SEPARATOR '\n') AS items_text
    FROM orders o
    LEFT JOIN users u ON o.customer_id = u.user_id
    LEFT JOIN users su ON o.prepared_by = su.user_id
    LEFT JOIN reservations r ON o.reservation_id = r.reservation_id
    LEFT JOIN restaurant_tables rt ON r.table_id = rt.table_id
    LEFT JOIN order_items oi ON o.order_id = oi.order_id
    LEFT JOIN menu_items m ON oi.food_id = m.food_id
    WHERE o.order_status IN ('pending', 'confirmed', 'preparing', 'ready', 'served')
    GROUP BY o.order_id
    ORDER BY FIELD(o.order_status, 'pending', 'confirmed', 'preparing', 'ready', 'served'), o.order_id DESC
")->fetchAll(PDO::FETCH_ASSOC);

$currentStaffId = (int)$_SESSION["user_id"];
$activePrepList = array_values(array_filter($kitchenOrders, static fn($o) => $o["order_status"] === "preparing" && !empty($o["preparer_name"])));
$pendingAdminOrderCount = count(array_filter($kitchenOrders, static fn($o) => $o["order_status"] === "pending"));
$staffOrderStates = [];
foreach ($kitchenOrders as $kitchenOrder) {
    if (in_array($kitchenOrder["order_status"], ["pending", "confirmed"], true)) {
        $staffOrderStates[(string)(int)$kitchenOrder["order_id"]] = $kitchenOrder["order_status"];
    }
}

// Keep cleanup work visible even after the related reservation date has passed.
$tablesNeedingCleaning = $pdo->query("SELECT table_id, table_number, capacity FROM restaurant_tables WHERE LOWER(table_status) = 'clean_up' AND table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$' ORDER BY table_number ASC")->fetchAll(PDO::FETCH_ASSOC);

// Fetch upcoming reservations and show any linked pre-orders on their booking cards.
$todayReservations = $pdo->query("
    SELECT r.*, u.full_name AS customer_name, u.phone AS customer_phone, t.table_number, t.table_status,
           (SELECT GROUP_CONCAT(DISTINCT o.order_id ORDER BY o.order_id SEPARATOR ',')
            FROM orders o WHERE o.reservation_id = r.reservation_id AND o.order_status <> 'cancelled') AS linked_order_ids,
           (SELECT GROUP_CONCAT(UPPER(o.order_status) ORDER BY o.order_id SEPARATOR ', ')
            FROM orders o WHERE o.reservation_id = r.reservation_id AND o.order_status <> 'cancelled') AS linked_order_statuses,
           (SELECT GROUP_CONCAT(CONCAT(oi.quantity, ' × ', m.food_name,
                    IF(COALESCE(oi.special_instructions, '') <> '', CONCAT(' — ', oi.special_instructions), '')) SEPARATOR '\n')
            FROM orders o
            INNER JOIN order_items oi ON oi.order_id = o.order_id
            INNER JOIN menu_items m ON m.food_id = oi.food_id
            WHERE o.reservation_id = r.reservation_id AND o.order_status <> 'cancelled') AS preorder_items
    FROM reservations r
    LEFT JOIN users u ON r.customer_id = u.user_id
    LEFT JOIN restaurant_tables t ON r.table_id = t.table_id
    WHERE r.reservation_datetime >= CURDATE()
      AND r.reservation_status IN ('confirmed', 'pending')
    ORDER BY r.reservation_id DESC
    LIMIT 50
")->fetchAll(PDO::FETCH_ASSOC);

$base = "/Restaurant%20Management%20%26%20Table%20Reservation";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Operations Console - Bella Vista</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= $base ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" defer></script>
    <script src="<?= $base ?>/assets/js/script.js?v=<?= @filemtime(__DIR__ . '/../assets/js/script.js') ?: 1 ?>" defer></script>
    
    <style>
        body { background-color: var(--cream-bg); }
        .staff-nav { background-color: var(--primary-dark); color: #FFF; padding: 12px 0; border-bottom: 1px solid rgba(255,255,255,.08); }
        .kitchen-card { background: #FFF; border-radius: var(--radius-md); border: 1px solid var(--border-light) !important; border-left: 4px solid var(--primary) !important; }
        .dashboard-panel { border-radius: var(--radius-md); }
        .dashboard-panel h4 { color: var(--text-dark); }
    </style>
</head>
<body class="staff-dashboard">
<script>
if (window.self !== window.top) {
    window.top.location.href = window.location.href;
}
(() => {
    const key = 'formScrollY:' + location.pathname;
    const previousY = sessionStorage.getItem(key);
    if (previousY !== null) {
        sessionStorage.removeItem(key);
        const restoreScroll = () => window.scrollTo({ top: Number(previousY), behavior: 'instant' });
        window.addEventListener('DOMContentLoaded', () => requestAnimationFrame(restoreScroll));
        window.addEventListener('load', () => requestAnimationFrame(restoreScroll));
    }
    document.addEventListener('submit', event => {
        if (event.target instanceof HTMLFormElement && event.target.method.toLowerCase() === 'post') {
            sessionStorage.setItem(key, String(window.scrollY));
        }
    }, true);
})();
</script>
<nav class="staff-nav">
    <div class="container d-flex justify-content-between align-items-center">
        <div class="d-flex align-items-center gap-2">
            <span class="font-serif fs-4 fw-bold">Bella Vista Staff Console</span>
            <span class="badge bg-warning text-dark">Staff Duty</span>
        </div>
        <div class="d-flex align-items-center gap-3">
            <span class="text-white-50 small">Staff: <strong><?= e($_SESSION["full_name"]) ?></strong></span>
            <form action="../auth/logout.php" method="POST" class="d-inline">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <button type="submit" class="btn btn-sm btn-outline-light rounded-pill px-3">Logout</button>
            </form>
        </div>
    </div>
</nav>

<div class="page-hero-banner py-4">
    <div class="container d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div>
            <span class="hero-subtitle-tag">STAFF WORKSPACE</span>
            <h1 class="page-hero-title mb-1">Service Dashboard</h1>
            <p class="page-hero-desc mb-0">Shared work queues for the team: prepare orders and get today’s tables ready.</p>
        </div>
        <span class="badge rounded-pill px-3 py-2" style="background: var(--tan-accent); color: var(--primary-dark);">On duty</span>
    </div>
</div>

<div class="container py-2 pb-5">

    <?php if ($message): ?>
        <div class="alert alert-<?= e($messageType) ?> alert-dismissible fade show" role="alert">
            <i class="bi bi-check-circle me-1"></i><?= e($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- KITCHEN TICKETS / ACTIVE ORDERS -->
        <div class="col-lg-7">
            <div class="card border-0 shadow-sm p-4 dashboard-panel">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                    <h4 class="font-serif fs-4 mb-0">Kitchen orders <span class="staff-count"><?= count($kitchenOrders) ?></span></h4>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        </div>
                </div>

                <?php if ($pendingAdminOrderCount > 0): ?>
                    <div class="alert alert-warning d-flex align-items-start gap-2 py-2 px-3 mb-3 small" role="status">
                        <i class="bi bi-bell-fill mt-1" aria-hidden="true"></i>
                        <div><strong><?= $pendingAdminOrderCount ?> new customer order<?= $pendingAdminOrderCount === 1 ? '' : 's' ?> waiting for admin confirmation.</strong> These orders are visible to the kitchen, but preparation is locked until an admin confirms them.</div>
                    </div>
                <?php endif; ?>

                <?php if (!empty($activePrepList)): ?>
                    <div class="alert alert-info py-2 px-3 small mb-3">
                        <div class="fw-bold mb-1"><i class="bi bi-people-fill me-1"></i>Currently Being Prepared:</div>
                        <div class="d-flex flex-wrap gap-2">
                            <?php foreach ($activePrepList as $prep): ?>
                                <?php $isSelf = ((int)($prep["prepared_by"] ?? 0) === $currentStaffId); ?>
                                <span class="badge rounded-pill <?= $isSelf ? 'bg-success' : 'bg-secondary' ?>">
                                    <?= $isSelf ? 'You' : e($prep["preparer_name"]) ?> &rarr; #OE-<?= str_pad((string)$prep["order_id"], 4, "0", STR_PAD_LEFT) ?>
                                </span>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="d-flex flex-column gap-3">
                    <?php if (count($kitchenOrders) > 0): ?>
                        <?php foreach ($kitchenOrders as $k):
                            $prepById = (int)($k["prepared_by"] ?? 0);
                            $prepByName = (string)($k["preparer_name"] ?? "");
                            $takenByOther = ($k["order_status"] === 'preparing' && $prepById > 0 && $prepById !== $currentStaffId);
                            $takenByMe = ($k["order_status"] === 'preparing' && $prepById === $currentStaffId);
                        ?>
                            <div class="kitchen-card staff-order-card p-3 shadow-sm border <?= $takenByOther ? 'opacity-75' : '' ?>" id="staff-order-<?= (int)$k["order_id"] ?>">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                    <div>
                                        <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                            <h5 class="mb-0 fw-bold">Order #OE-<?= str_pad((string)$k["order_id"], 4, "0", STR_PAD_LEFT) ?></h5>
                                            <?php if ($k["order_type"] === "dine_in"): ?>
                                                <span class="badge bg-primary-subtle text-primary border border-primary">
                                                    <i class="bi bi-grid-1x2 me-1"></i>Dine-In<?= !empty($k["order_table_number"]) ? " · Table " . e($k["order_table_number"]) : " · Walk-in" ?>
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-info-subtle text-info border border-info">
                                                    <i class="bi bi-bag-check me-1"></i>Pickup · Code #OE-<?= str_pad((string)$k["order_id"], 4, "0", STR_PAD_LEFT) ?>
                                                </span>
                                            <?php endif; ?>
                                            <?php
                                            $pStat = $k["payment_status"] ?? "pending";
                                            $pMeth = $k["payment_method"] ?? "";
                                            ?>
                                            <?php if ($pStat === "paid"): ?>
                                                <span class="badge bg-success-subtle text-success border border-success">
                                                    <i class="bi bi-check-circle me-1"></i>Paid<?= $pMeth ? " (" . ucfirst(str_replace("_", " ", e($pMeth))) . ")" : "" ?>
                                                </span>
                                            <?php elseif ($pMeth === "cash"): ?>
                                                <span class="badge bg-warning-subtle text-warning border border-warning">
                                                    <i class="bi bi-cash-coin me-1"></i>Unpaid Cash (&#8369;<?= number_format((float)($k["payment_amount"] ?? $k["total_amount"]), 2) ?>)
                                                </span>
                                            <?php else: ?>
                                                <span class="badge bg-secondary-subtle text-secondary border">
                                                    Payment: <?= ucfirst(e($pStat)) ?>
                                                </span>
                                            <?php endif; ?>
                                        </div>
                                        <small class="text-muted">
                                            Customer: <strong><?= e($k["customer_name"]) ?></strong>
                                            <?php if ($k["order_type"] !== "dine_in" && !empty($k["customer_phone"])): ?>
                                                &bull; <i class="bi bi-telephone me-1"></i><?= e($k["customer_phone"]) ?>
                                            <?php endif; ?>
                                        </small>
                                    </div>
                                    <span class="badge <?= $k["order_status"] === 'ready' ? 'bg-success' : ($k["order_status"] === 'pending' ? 'bg-info text-dark' : 'bg-warning text-dark') ?>">
                                        <?= $k["order_status"] === 'pending' ? 'Awaiting admin' : ucfirst(e($k["order_status"])) ?>
                                    </span>
                                </div>

                                <div class="staff-order-card-meta d-flex flex-wrap align-items-center gap-2 mb-3">
                                    <button type="button" class="btn btn-sm btn-outline-success rounded-pill staff-order-details-trigger" data-bs-toggle="modal" data-bs-target="#staffOrderDetails<?= (int)$k["order_id"] ?>">
                                        <i class="bi bi-card-list me-1" aria-hidden="true"></i>View order details
                                    </button>
                                    <?php if (!empty($k["dietary_tags"])): ?>
                                        <span class="badge rounded-pill text-bg-danger-subtle text-danger-emphasis"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>Dietary note</span>
                                    <?php endif; ?>
                                    <?php if (!empty($k["order_notes"])): ?>
                                        <span class="badge rounded-pill bg-warning-subtle text-warning-emphasis"><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>Kitchen note</span>
                                    <?php endif; ?>
                                </div>

                                <?php if ($k["order_status"] === 'pending'): ?>
                                    <div class="alert alert-info py-2 px-3 mb-3 small fw-semibold d-flex align-items-center gap-2">
                                        <i class="bi bi-shield-lock-fill" aria-hidden="true"></i>
                                        <span>Awaiting admin confirmation before kitchen preparation.</span>
                                    </div>
                                <?php endif; ?>

                                <?php if ($takenByOther): ?>
                                    <div class="alert alert-secondary py-2 px-3 mb-3 small fw-semibold d-flex align-items-center gap-2">
                                        <i class="bi bi-lock-fill text-dark"></i>
                                        <span><?= e($prepByName ?: "Another staff member") ?> is preparing Order #OE-<?= str_pad((string)$k["order_id"], 4, "0", STR_PAD_LEFT) ?> &mdash; unavailable to prepare.</span>
                                    </div>
                                <?php elseif ($takenByMe): ?>
                                    <div class="alert alert-success py-1 px-2 mb-3 small fw-semibold d-flex align-items-center gap-2">
                                        <i class="bi bi-person-check-fill"></i>
                                        <span>You are preparing this order.</span>
                                    </div>
                                <?php endif; ?>

                                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                                    <small class="text-muted">Placed <?= date("h:i A", strtotime($k["order_date"])) ?></small>
                                    <div class="d-flex flex-wrap align-items-center gap-2">
                                        <?php if (($k["payment_method"] ?? "") === "cash" && ($k["payment_status"] ?? "") === "pending"): ?>
                                            <form method="POST" class="d-inline" onsubmit="return confirm('Confirm cash payment collected from customer?');">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                <input type="hidden" name="action" value="collect_cash">
                                                <input type="hidden" name="order_id" value="<?= (int)$k["order_id"] ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-success">
                                                    <i class="bi bi-cash-coin me-1"></i>Collect Cash
                                                </button>
                                            </form>
                                        <?php endif; ?>

                                        <div class="btn-group btn-group-sm">
                                        <?php if ($k["order_status"] === 'pending'): ?>
                                            <button type="button" class="btn btn-secondary" disabled aria-disabled="true">
                                                <i class="bi bi-lock-fill me-1"></i>Waiting for admin
                                            </button>
                                        <?php elseif ($k["order_status"] === 'confirmed'): ?>
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                <input type="hidden" name="action" value="update_order_status">
                                                <input type="hidden" name="order_id" value="<?= (int)$k["order_id"] ?>">
                                                <input type="hidden" name="current_status" value="confirmed">
                                                <input type="hidden" name="order_status" value="preparing">
                                                <button type="submit" class="btn btn-warning">Start Preparing</button>
                                            </form>
                                        <?php elseif ($k["order_status"] === 'preparing'): ?>
                                            <?php if ($takenByOther): ?>
                                                <button type="button" class="btn btn-secondary" disabled>
                                                    <i class="bi bi-lock-fill me-1"></i>Preparing by <?= e($prepByName ?: "Other Staff") ?>
                                                </button>
                                            <?php else: ?>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                    <input type="hidden" name="action" value="release_order">
                                                    <input type="hidden" name="order_id" value="<?= (int)$k["order_id"] ?>">
                                                    <button type="submit" class="btn btn-outline-secondary" title="Release back to queue">Release</button>
                                                </form>
                                                <form method="POST" class="d-inline">
                                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                    <input type="hidden" name="action" value="update_order_status">
                                                    <input type="hidden" name="order_id" value="<?= (int)$k["order_id"] ?>">
                                                    <input type="hidden" name="current_status" value="preparing">
                                                    <input type="hidden" name="order_status" value="ready">
                                                    <button type="submit" class="btn btn-success">Mark Ready</button>
                                                </form>
                                            <?php endif; ?>
                                        <?php elseif ($k["order_status"] === 'ready'): ?>
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                <input type="hidden" name="action" value="update_order_status">
                                                <input type="hidden" name="order_id" value="<?= (int)$k["order_id"] ?>">
                                                <input type="hidden" name="current_status" value="ready">
                                                <input type="hidden" name="order_status" value="served">
                                                <button type="submit" class="btn btn-primary">Mark Served</button>
                                            </form>
                                        <?php elseif ($k["order_status"] === 'served'): ?>
                                            <form method="POST">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                <input type="hidden" name="action" value="update_order_status">
                                                <input type="hidden" name="order_id" value="<?= (int)$k["order_id"] ?>">
                                                <input type="hidden" name="current_status" value="served">
                                                <input type="hidden" name="order_status" value="completed">
                                                <button type="submit" class="btn btn-outline-success">Complete service</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                    </div>
                                </div>
                            </div>
                            <div class="modal fade" id="staffOrderDetails<?= (int)$k["order_id"] ?>" tabindex="-1" aria-labelledby="staffOrderDetailsTitle<?= (int)$k["order_id"] ?>" aria-hidden="true">
                                <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                                    <div class="modal-content staff-order-details-modal">
                                        <div class="modal-header">
                                            <div>
                                                <span class="text-uppercase small fw-bold text-muted">Kitchen order</span>
                                                <h2 class="modal-title h5 font-serif fw-bold mb-0" id="staffOrderDetailsTitle<?= (int)$k["order_id"] ?>">Order #OE-<?= str_pad((string)$k["order_id"], 4, "0", STR_PAD_LEFT) ?></h2>
                                            </div>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close order details"></button>
                                        </div>
                                        <div class="modal-body">
                                            <div class="staff-order-detail-summary mb-3">
                                                <div><span>Customer</span><strong><?= e($k["customer_name"]) ?></strong></div>
                                                <?php if (!empty($k["customer_phone"])): ?><div><span>Phone</span><strong><?= e($k["customer_phone"]) ?></strong></div><?php endif; ?>
                                                <div><span>Order type</span><strong><?= $k["order_type"] === "dine_in" ? "Dine-in" . (!empty($k["order_table_number"]) ? " · Table " . e($k["order_table_number"]) : " · Walk-in") : "Pickup" ?></strong></div>
                                                <div><span>Placed</span><strong><?= date("h:i A", strtotime($k["order_date"])) ?></strong></div>
                                                <div><span>Payment</span><strong><?= ucfirst(e((string)$pStat)) ?><?= $pMeth ? " · " . ucfirst(e(str_replace("_", " ", (string)$pMeth))) : "" ?></strong></div>
                                            </div>
                                            <h3 class="h6 fw-bold mb-2">Items</h3>
                                            <div class="staff-order-detail-items mb-3"><?= e($k["items_text"] ?? "No item details available.") ?></div>
                                            <?php if (!empty($k["dietary_tags"])): ?>
                                                <div class="staff-order-detail-note staff-order-detail-allergy mb-2"><strong><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>Dietary preferences / allergens</strong><div><?= e($k["dietary_tags"]) ?></div></div>
                                            <?php endif; ?>
                                            <?php if (!empty($k["order_notes"])): ?>
                                                <div class="staff-order-detail-note"><strong><i class="bi bi-chat-left-text me-1" aria-hidden="true"></i>Kitchen note</strong><div><?= e($k["order_notes"]) ?></div></div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="text-center py-5 text-muted">
                            <i class="bi bi-check2-all fs-1 text-success d-block mb-2"></i>
                            All orders prepared and served! Kitchen is clear.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- UPCOMING TABLE RESERVATIONS -->
        <div class="col-lg-5">
            <div class="card border-0 shadow-sm p-4 dashboard-panel">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div>
                        <h4 class="font-serif fs-4 mb-0">Upcoming reservations <span class="staff-count"><?= count($todayReservations) ?></span></h4>
                        <small class="text-muted">Reservation pre-orders appear with their bookings.</small>
                    </div>
                    <span class="badge staff-list-limit">Next 50</span>
                </div>

                <?php if ($tablesNeedingCleaning): ?>
                    <div class="mb-3 p-3 rounded-4 border shadow-sm" style="background: #fffaf0; border-color: #f1d79a !important;">
                        <div class="d-flex justify-content-between align-items-center mb-2 pb-2 border-bottom" style="border-color: rgba(217, 169, 64, 0.25) !important;">
                            <div class="d-flex align-items-center gap-2">
                                <span class="d-inline-flex align-items-center justify-content-center rounded-circle" style="width: 28px; height: 28px; background: #fef0c7; color: #9a6700;">
                                    <i class="bi bi-stars" aria-hidden="true"></i>
                                </span>
                                <h5 class="h6 fw-bold mb-0 text-dark">Tables needing cleaning</h5>
                            </div>
                            <span class="badge rounded-pill px-2 py-1" style="background: #fef0c7; color: #854d0e;"><?= count($tablesNeedingCleaning) ?></span>
                        </div>
                        <div class="d-flex flex-column gap-2">
                            <?php foreach ($tablesNeedingCleaning as $cleanupTable): ?>
                                <div class="d-flex justify-content-between align-items-center gap-3 bg-white border rounded-3 px-3 py-2 shadow-sm">
                                    <div class="d-flex align-items-center gap-2 min-w-0">
                                        <span class="d-inline-flex align-items-center justify-content-center rounded-circle flex-shrink-0" style="width: 34px; height: 34px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark, #26372e);">
                                            <i class="bi bi-grid-3x3-gap" aria-hidden="true"></i>
                                        </span>
                                        <div class="min-w-0">
                                            <div class="fw-bold text-dark small">Table <?= e($cleanupTable["table_number"]) ?></div>
                                            <div class="text-muted" style="font-size: 12px;"><?= (int)$cleanupTable["capacity"] ?> seats &bull; Clean-up needed</div>
                                        </div>
                                    </div>
                                    <form method="POST" class="m-0 flex-shrink-0"
                                          data-confirm="Mark Table <?= e($cleanupTable['table_number']) ?> as clean and ready?"
                                          data-confirm-title="Mark table clean?"
                                          data-confirm-text="Mark Clean"
                                          data-confirm-variant="success">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="clean_table">
                                        <input type="hidden" name="table_id" value="<?= (int)$cleanupTable["table_id"] ?>">
                                        <button type="submit" class="btn btn-sm btn-success rounded-pill px-3 fw-semibold text-nowrap">
                                            <i class="bi bi-check2-circle me-1" aria-hidden="true"></i>Mark Clean
                                        </button>
                                    </form>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="d-flex flex-column gap-3">
                    <?php if (count($todayReservations) > 0): ?>
                        <?php foreach ($todayReservations as $res): ?>
                            <?php $preorderOrderIds = array_values(array_filter(array_map('intval', explode(',', (string)($res["linked_order_ids"] ?? ""))))); ?>
                            <div class="staff-reservation-card p-3 border rounded shadow-sm bg-white">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <div class="fw-bold">
                                        <?= !empty($res["table_number"]) ? "Table " . e($res["table_number"]) : "Unassigned" ?>
                                    </div>
                                    <div class="d-flex flex-wrap justify-content-end gap-1">
                                        <span class="badge reservation-status-badge <?= $res["reservation_status"] === 'confirmed' ? 'is-confirmed' : 'is-pending' ?>">
                                            <?= $res["reservation_status"] === 'confirmed' ? 'Confirmed' : 'Needs confirmation' ?>
                                        </span>
                                        <span class="badge staff-reservation-guests">
                                            <i class="bi bi-people me-1" aria-hidden="true"></i><?= (int)$res["number_of_guests"] ?> guests
                                        </span>
                                    </div>
                                </div>
                                <div class="small text-dark mb-1">
                                    <strong><?= e($res["customer_name"]) ?></strong>
                                    <span class="staff-reservation-time"><i class="bi bi-calendar-event me-1" aria-hidden="true"></i><?= date("D, M j, Y · h:i A", strtotime($res["reservation_datetime"])) ?></span>
                                </div>
                                <div class="staff-order-card-meta d-flex flex-wrap align-items-center gap-2 mt-2 mb-3">
                                    <button type="button" class="btn btn-sm btn-outline-success rounded-pill staff-order-details-trigger" data-bs-toggle="modal" data-bs-target="#staffReservationDetails<?= (int)$res["reservation_id"] ?>">
                                        <i class="bi bi-card-list me-1" aria-hidden="true"></i>View reservation details
                                    </button>
                                    <?php if ($preorderOrderIds): ?><span class="badge rounded-pill bg-primary-subtle text-primary-emphasis"><i class="bi bi-bag-check me-1" aria-hidden="true"></i>Pre-order attached</span><?php endif; ?>
                                    <?php if (!empty($res["dietary_tags"])): ?><span class="badge rounded-pill text-bg-danger-subtle text-danger-emphasis"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>Dietary note</span><?php endif; ?>
                                    <?php if (($res["occasion"] ?? "none") !== "none" || !empty($res["occasion_message"]) || !empty($res["staff_preparation_notes"])): ?><span class="badge rounded-pill bg-warning-subtle text-warning-emphasis"><i class="bi bi-stars me-1" aria-hidden="true"></i>Special request</span><?php endif; ?>
                                </div>

                                <div class="d-flex justify-content-between align-items-center mt-2 pt-2 border-top">
                                    <?php if (strtolower($res["table_status"] ?? '') === 'clean_up'): ?>
                                        <span class="small staff-table-state needs-cleanup"><i class="bi bi-stars me-1" aria-hidden="true"></i>Clean-up needed</span>
                                    <?php elseif ($res["preparation_completed"]): ?>
                                        <span class="small staff-table-state is-ready"><i class="bi bi-check-circle-fill me-1" aria-hidden="true"></i>Table ready</span>
                                    <?php elseif ($res["reservation_status"] === 'pending'): ?>
                                        <span class="small staff-table-state awaiting-confirmation"><i class="bi bi-hourglass-split me-1" aria-hidden="true"></i>Waiting for admin confirmation</span>
                                    <?php else: ?>
                                        <span class="small staff-table-state prep-pending"><i class="bi bi-circle me-1" aria-hidden="true"></i>Table prep pending</span>
                                    <?php endif; ?>
                                    <?php if (strtolower($res["table_status"] ?? '') !== 'clean_up' && !$res["preparation_completed"] && $res["reservation_status"] === 'confirmed'): ?>
                                        <form method="POST">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="prep_done">
                                            <input type="hidden" name="reservation_id" value="<?= (int)$res["reservation_id"] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-success"><i class="bi bi-check2 me-1" aria-hidden="true"></i>Mark Table Ready</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </div>
                            <div class="modal fade" id="staffReservationDetails<?= (int)$res["reservation_id"] ?>" tabindex="-1" aria-labelledby="staffReservationDetailsTitle<?= (int)$res["reservation_id"] ?>" aria-hidden="true">
                                <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                                    <div class="modal-content staff-order-details-modal">
                                        <div class="modal-header">
                                            <div>
                                                <span class="text-uppercase small fw-bold text-muted">Upcoming reservation</span>
                                                <h2 class="modal-title h5 font-serif fw-bold mb-0" id="staffReservationDetailsTitle<?= (int)$res["reservation_id"] ?>">Reservation #RSV-<?= str_pad((string)$res["reservation_id"], 4, "0", STR_PAD_LEFT) ?></h2>
                                            </div>
                                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close reservation details"></button>
                                        </div>
                                        <div class="modal-body">
                                            <div class="staff-order-detail-summary mb-3">
                                                <div><span>Customer</span><strong><?= e($res["customer_name"]) ?></strong></div>
                                                <?php if (!empty($res["customer_phone"])): ?><div><span>Phone</span><strong><?= e($res["customer_phone"]) ?></strong></div><?php endif; ?>
                                                <div><span>Table</span><strong><?= !empty($res["table_number"]) ? "Table " . e($res["table_number"]) : "Unassigned" ?></strong></div>
                                                <div><span>Date and time</span><strong><?= date("l, M j, Y · h:i A", strtotime($res["reservation_datetime"])) ?></strong></div>
                                                <div><span>Party size</span><strong><?= (int)$res["number_of_guests"] ?> guests</strong></div>
                                                <div><span>Status</span><strong><?= ucfirst(e($res["reservation_status"])) ?></strong></div>
                                                <div><span>Duration</span><strong><?= (int)$res["duration_minutes"] ?> minutes</strong></div>
                                                <div><span>Reservation fee</span><strong>₱<?= number_format((float)$res["reservation_fee"], 2) ?></strong></div>
                                            </div>
                                            <?php if (!empty($res["dietary_tags"])): ?>
                                                <div class="staff-order-detail-note staff-order-detail-allergy mb-2"><strong><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>Dietary preferences / allergens</strong><div><?= e($res["dietary_tags"]) ?></div></div>
                                            <?php endif; ?>
                                            <?php if (($res["occasion"] ?? "none") !== "none" || !empty($res["occasion_message"]) || !empty($res["staff_preparation_notes"])): ?>
                                                <div class="staff-order-detail-note mb-3">
                                                    <strong><i class="bi bi-stars me-1" aria-hidden="true"></i>Special requests</strong>
                                                    <?php if (($res["occasion"] ?? "none") !== "none"): ?><div><b>Occasion:</b> <?= e(ucfirst(str_replace('_', ' ', $res["occasion"]))) ?></div><?php endif; ?>
                                                    <?php if (!empty($res["occasion_message"])): ?><div><?= e($res["occasion_message"]) ?></div><?php endif; ?>
                                                    <?php if (!empty($res["staff_preparation_notes"])): ?><div><b>Staff note:</b> <?= e($res["staff_preparation_notes"]) ?></div><?php endif; ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if ($preorderOrderIds): ?>
                                                <h3 class="h6 fw-bold mb-2"><i class="bi bi-bag-check me-1 text-success" aria-hidden="true"></i>Attached pre-order</h3>
                                                <div class="d-flex flex-wrap gap-1 mb-2">
                                                    <?php foreach ($preorderOrderIds as $preorderOrderId): ?><span class="badge bg-primary">Order #OE-<?= str_pad((string)$preorderOrderId, 4, "0", STR_PAD_LEFT) ?></span><?php endforeach; ?>
                                                    <?php if (!empty($res["linked_order_statuses"])): ?><span class="badge bg-secondary"><?= e($res["linked_order_statuses"]) ?></span><?php endif; ?>
                                                </div>
                                                <?php if (!empty($res["preorder_items"])): ?><div class="staff-order-detail-items"><?= e($res["preorder_items"]) ?></div><?php endif; ?>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <div class="text-center py-5 text-muted">
                            <i class="bi bi-calendar4-week fs-1 text-secondary d-block mb-2"></i>
                            No upcoming reservations are scheduled. New bookings will appear here.
                        </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const currentOrderStates = <?= json_encode($staffOrderStates, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    const autoBtn = document.getElementById('toggleAutoRefreshBtn');
    const autoLabel = document.getElementById('autoRefreshLabel');
    const chimeBtn = document.getElementById('toggleChimeBtn');
    const chimeIcon = document.getElementById('chimeIcon');
    const chimeLabel = document.getElementById('chimeLabel');

    let autoEnabled = true;
    let chimeEnabled = localStorage.getItem('staff_order_chime') !== 'off';

    function playNewOrderChime() {
        try {
            const Ctx = window.AudioContext || window.webkitAudioContext;
            if (!Ctx) return;
            const ctx = new Ctx();
            const now = ctx.currentTime;
            [660, 880].forEach((freq, idx) => {
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.setValueAtTime(freq, now + idx * 0.14);
                gain.gain.setValueAtTime(0.08, now + idx * 0.14);
                gain.gain.exponentialRampToValueAtTime(0.001, now + idx * 0.14 + 0.25);
                osc.connect(gain);
                gain.connect(ctx.destination);
                osc.start(now + idx * 0.14);
                osc.stop(now + idx * 0.14 + 0.26);
            });
        } catch (e) {}
    }

    const prevOrderStatesRaw = sessionStorage.getItem('staff_known_order_states');
    if (prevOrderStatesRaw) {
        try {
            const prevOrderStates = JSON.parse(prevOrderStatesRaw);
            const hasNewOrConfirmed = Object.entries(currentOrderStates).some(([id, status]) =>
                !prevOrderStates[id] || (prevOrderStates[id] === 'pending' && status === 'confirmed')
            );
            if (hasNewOrConfirmed && chimeEnabled) {
                playNewOrderChime();
            }
        } catch (e) {}
    }
    sessionStorage.setItem('staff_known_order_states', JSON.stringify(currentOrderStates));

    function renderToggles() {
        if (autoLabel) autoLabel.textContent = autoEnabled ? 'Auto: ON (Live)' : 'Auto: OFF';
        if (autoBtn) autoBtn.className = 'btn btn-sm rounded-pill px-3 ' + (autoEnabled ? 'btn-success' : 'btn-outline-secondary');
        if (chimeLabel) chimeLabel.textContent = chimeEnabled ? 'Chime: ON' : 'Chime: OFF';
        if (chimeIcon) chimeIcon.className = chimeEnabled ? 'bi bi-bell-fill me-1' : 'bi bi-bell-slash me-1';
        if (chimeBtn) chimeBtn.className = 'btn btn-sm rounded-pill px-3 ' + (chimeEnabled ? 'btn-outline-primary' : 'btn-outline-secondary');
    }
    renderToggles();

    if (autoBtn) {
        autoBtn.addEventListener('click', () => {
            autoEnabled = !autoEnabled;
            localStorage.setItem('staff_auto_refresh', autoEnabled ? 'on' : 'off');
            renderToggles();
        });
    }
    if (chimeBtn) {
        chimeBtn.addEventListener('click', () => {
            chimeEnabled = !chimeEnabled;
            localStorage.setItem('staff_order_chime', chimeEnabled ? 'on' : 'off');
            renderToggles();
            if (chimeEnabled) playNewOrderChime();
        });
    }

});
</script>

</body>
</html>
