<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("customer");
ensureUniqueFeaturesSchema($pdo);

$orderId       = filter_var($_GET["order_id"] ?? 0, FILTER_VALIDATE_INT);
$reservationId = filter_var($_GET["reservation_id"] ?? 0, FILTER_VALIDATE_INT);
$userId        = $_SESSION["user_id"];
$rateMsg       = "";
$rateMsgType   = "success";

if (!$orderId && !$reservationId) {
    header("Location: my_orders.php");
    exit;
}

// Handle Rating Submission on Receipt
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["action"]) && $_POST["action"] === "rate_res") {
    verifyCsrfToken();
    $postResId         = filter_var($_POST["reservation_id"] ?? 0, FILTER_VALIDATE_INT);
    $systemRating      = filter_var($_POST["system_rating"] ?? 0, FILTER_VALIDATE_INT);
    $reservationRating = filter_var($_POST["reservation_rating"] ?? 0, FILTER_VALIDATE_INT);
    $comment           = trim((string)($_POST["comment"] ?? ""));
    if (strlen($comment) > 1000) {
        $comment = substr($comment, 0, 1000);
    }

    if (!$postResId || $systemRating < 1 || $systemRating > 5 || $reservationRating < 1 || $reservationRating > 5) {
        $rateMsg     = "Please select a 1 to 5 star rating for both System Quality and Reservation Quality.";
        $rateMsgType = "warning";
    } else {
        $chkStmt = $pdo->prepare("SELECT reservation_status FROM reservations WHERE reservation_id = ? AND customer_id = ?");
        $chkStmt->execute([$postResId, $userId]);
        $chkRes = $chkStmt->fetch(PDO::FETCH_ASSOC);

        if (!$chkRes || in_array($chkRes["reservation_status"], ["cancelled", "rejected"], true)) {
            $rateMsg     = "This reservation cannot be rated.";
            $rateMsgType = "warning";
        } else {
            $dupStmt = $pdo->prepare("SELECT rating_id FROM reservation_ratings WHERE reservation_id = ?");
            $dupStmt->execute([$postResId]);
            if ($dupStmt->fetch()) {
                $rateMsg     = "You have already rated this reservation.";
                $rateMsgType = "info";
            } else {
                $insStmt = $pdo->prepare("
                    INSERT INTO reservation_ratings (reservation_id, customer_id, system_rating, reservation_rating, comment)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $insStmt->execute([$postResId, $userId, $systemRating, $reservationRating, $comment !== "" ? $comment : null]);
                logAudit($pdo, 'reservation_rated', 'reservation', (int)$postResId, "System: $systemRating/5, Reservation: $reservationRating/5");
                $rateMsg     = "Thank you for rating our system and reservation service!";
                $rateMsgType = "success";
            }
        }
    }
}

$isResOnly = false;
$order     = null;
$resOnly   = null;
$items     = [];

if ($orderId) {
    // Fetch order
    $stmt = $pdo->prepare("
        SELECT o.*,
               u.full_name, u.email, u.phone,
               r.reservation_datetime, r.number_of_guests, r.occasion, r.reservation_fee, r.reservation_status,
               t.table_number,
               p.payment_method, p.payment_status, p.created_at AS payment_date,
               COALESCE((SELECT SUM(fp.amount) FROM payments fp WHERE fp.reservation_id = o.reservation_id AND fp.order_id IS NULL AND fp.payment_status = 'paid'), 0) AS res_downpayment_amount,
               (SELECT fp.payment_status FROM payments fp WHERE fp.reservation_id = o.reservation_id AND fp.order_id IS NULL ORDER BY fp.payment_id DESC LIMIT 1) AS res_downpayment_status
        FROM orders o
        INNER JOIN users u ON o.customer_id = u.user_id
        LEFT JOIN reservations r   ON o.reservation_id = r.reservation_id
        LEFT JOIN restaurant_tables t ON r.table_id = t.table_id
        LEFT JOIN payments p ON p.order_id = o.order_id
        WHERE o.order_id = ? AND o.customer_id = ?
        ORDER BY p.payment_id DESC
        LIMIT 1
    ");
    $stmt->execute([$orderId, $userId]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        header("Location: my_orders.php");
        exit;
    }

    // Fetch items
    $itemsStmt = $pdo->prepare("
        SELECT oi.quantity, oi.unit_price, m.food_name, c.category_name
        FROM order_items oi
        LEFT JOIN menu_items m ON oi.food_id = m.food_id
        LEFT JOIN food_categories c ON m.category_id = c.category_id
        WHERE oi.order_id = ?
    ");
    $itemsStmt->execute([$orderId]);
    $items = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

    $subtotal     = array_sum(array_map(fn($i) => (float)$i["quantity"] * (float)$i["unit_price"], $items));
    $serviceFee   = round($subtotal * 0.005, 2);
    $taxAmt       = round($subtotal * 0.012, 2);
    $resFee       = (float)($order["reservation_fee"] ?? 0);
    $resDownpay   = (float)($order["res_downpayment_amount"] ?? 0);
    $resPayStatus = $order["res_downpayment_status"] ?? "pending";
    $resCreditRaw = 0.00;
    $grossTotal   = $subtotal + $serviceFee + $taxAmt;
    $amountDue    = (float)$order["total_amount"] + (float)($order["reservation_credit"] ?? 0);
    $reservationFeeChargedNow = max(0.0, $amountDue - $grossTotal);

    $orderNum     = "#ORD-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT);
    $printDate    = date("F d, Y · h:i A", strtotime($order["order_date"]));
    $targetResId  = !empty($order["reservation_id"]) ? (int)$order["reservation_id"] : 0;
    $targetResSt  = $order["reservation_status"] ?? "";
} else {
    $isResOnly = true;
    $stmt = $pdo->prepare("
        SELECT r.*, u.full_name, u.email, u.phone, t.table_number, t.capacity,
               COALESCE((SELECT SUM(fp.amount) FROM payments fp WHERE fp.reservation_id = r.reservation_id AND fp.order_id IS NULL AND fp.payment_status = 'paid'), 0) AS res_downpayment_amount,
               (SELECT fp.payment_status FROM payments fp WHERE fp.reservation_id = r.reservation_id AND fp.order_id IS NULL ORDER BY fp.payment_id DESC LIMIT 1) AS res_downpayment_status,
               (SELECT fp.payment_method FROM payments fp WHERE fp.reservation_id = r.reservation_id AND fp.order_id IS NULL ORDER BY fp.payment_id DESC LIMIT 1) AS res_payment_method,
               (SELECT fp.reference_number FROM payments fp WHERE fp.reservation_id = r.reservation_id AND fp.order_id IS NULL ORDER BY fp.payment_id DESC LIMIT 1) AS res_reference_number
        FROM reservations r
        INNER JOIN users u ON r.customer_id = u.user_id
        LEFT JOIN restaurant_tables t ON r.table_id = t.table_id
        WHERE r.reservation_id = ? AND r.customer_id = ?
        LIMIT 1
    ");
    $stmt->execute([$reservationId, $userId]);
    $resOnly = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$resOnly) {
        header("Location: my_reservations.php");
        exit;
    }

    $resFee       = (float)($resOnly["reservation_fee"] ?? 0);
    $resDownpay   = (float)($resOnly["res_downpayment_amount"] ?? 0);
    $resPayStatus = $resOnly["res_downpayment_status"] ?? "pending";
    $orderNum     = "#RSV-" . str_pad((string)$reservationId, 4, "0", STR_PAD_LEFT);
    $printDate    = date("F d, Y · h:i A", strtotime($resOnly["reservation_datetime"]));
    $targetResId  = (int)$reservationId;
    $targetResSt  = $resOnly["reservation_status"] ?? "";
}

$existingRating = null;
$canRateOnReceipt = $targetResId > 0 && !in_array($targetResSt, ["cancelled", "rejected"], true);
if ($targetResId > 0) {
    $rStmt = $pdo->prepare("SELECT system_rating, reservation_rating, comment, created_at FROM reservation_ratings WHERE reservation_id = ? LIMIT 1");
    $rStmt->execute([$targetResId]);
    $existingRating = $rStmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$base = "/Restaurant%20Management%20%26%20Table%20Reservation";
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Receipt <?= $orderNum ?> — Bella Vista</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= $base ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
    <script src="<?= $base ?>/assets/js/script.js?v=<?= @filemtime(__DIR__ . '/../assets/js/script.js') ?: 1 ?>" defer></script>
<style>
/* ── Screen layout ─────────────────────────── */
body { background: #F0EDE7; }
.receipt-wrap {
    max-width: 540px;
    margin: 48px auto;
    padding: 0 16px 64px;
}
.receipt-actions {
    display: flex;
    gap: 10px;
    justify-content: flex-end;
    margin-bottom: 20px;
}

/* ── Receipt Card ──────────────────────────── */
.receipt {
    background: #fff;
    border-radius: 20px;
    box-shadow: 0 8px 40px rgba(35,43,37,.12);
    overflow: hidden;
}

/* Header */
.receipt-header {
    background: var(--primary-dark);
    color: #fff;
    padding: 32px 32px 24px;
    text-align: center;
}
.receipt-header svg { stroke: #E6DCB8; margin-bottom: 10px; }
.receipt-brand { font-family: 'Playfair Display', serif; font-size: 26px; font-weight: 600; margin-bottom: 2px; }
.receipt-brand-sub { font-size: 10px; letter-spacing: 2.5px; text-transform: uppercase; color: #E6DCB8; font-weight: 700; }
.receipt-divider { width: 44px; height: 2px; background: #C2A66B; margin: 14px auto 0; border-radius: 2px; }

/* Order Meta Band */
.receipt-meta-band {
    background: #F8F5F0;
    border-bottom: 1px dashed #DDD7CB;
    padding: 16px 32px;
    display: flex;
    justify-content: space-between;
    gap: 12px;
    flex-wrap: wrap;
}
.receipt-meta-item { display: flex; flex-direction: column; }
.receipt-meta-label { font-size: 10px; font-weight: 700; letter-spacing: 1.2px; color: #888; text-transform: uppercase; }
.receipt-meta-val { font-size: 13.5px; font-weight: 600; color: #232B25; margin-top: 2px; }

/* Items */
.receipt-items { padding: 20px 32px; }
.receipt-items-title {
    font-size: 10px; font-weight: 700; letter-spacing: 1.4px; text-transform: uppercase;
    color: #888; margin-bottom: 12px; padding-bottom: 8px;
    border-bottom: 1px solid #EFECE6;
}
.ritem {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
    padding: 8px 0;
    border-bottom: 1px solid #F5F2ED;
}
.ritem:last-child { border-bottom: none; }
.ritem-name { font-size: 13.5px; font-weight: 600; color: #232B25; }
.ritem-cat { font-size: 11px; color: #888; }
.ritem-qty { font-size: 12px; color: #888; white-space: nowrap; }
.ritem-price { font-size: 14px; font-weight: 700; color: #232B25; white-space: nowrap; }

/* Totals */
.receipt-totals {
    padding: 16px 32px;
    background: #FDFCFA;
    border-top: 1px dashed #DDD7CB;
}
.rt-row {
    display: flex;
    justify-content: space-between;
    font-size: 13px;
    color: #666;
    margin-bottom: 7px;
}
.rt-row.credit { color: #15803d; }
.rt-row.total {
    font-family: 'Playfair Display', serif;
    font-size: 20px;
    font-weight: 700;
    color: #232B25;
    border-top: 1.5px solid #DDD7CB;
    padding-top: 10px;
    margin-top: 6px;
    margin-bottom: 0;
}

/* Footer */
.receipt-footer {
    padding: 20px 32px 28px;
    text-align: center;
    background: #fff;
    border-top: 1px solid #EFECE6;
}
.receipt-footer p { font-size: 12.5px; color: #888; margin: 0; line-height: 1.6; }
.receipt-footer strong { color: #37463C; }

/* ── Print ─────────────────────────────────── */
@media print {
    @page { size: 80mm auto; margin: 0; }
    body { background: #fff !important; }
    .receipt-wrap { margin: 0 !important; padding: 0 !important; max-width: 100% !important; }
    .receipt { border-radius: 0 !important; box-shadow: none !important; }
    .receipt-actions, .no-print { display: none !important; }
    .receipt-header { padding: 20px 24px 16px !important; }
    .receipt-meta-band, .receipt-items, .receipt-totals, .receipt-footer { padding-inline: 24px !important; }
    .ritem-name { font-size: 12px !important; }
    .rt-row.total { font-size: 17px !important; }
}
</style>
</head>
<body class="role-customer">

<div class="receipt-wrap">

    <!-- Action Buttons (hidden on print) -->
    <div class="receipt-actions flex-wrap">
        <a href="<?= $isResOnly ? 'my_reservations.php' : 'my_orders.php' ?>" class="btn btn-bella-light btn-sm rounded-pill px-3 me-auto">
            <i class="bi bi-arrow-left me-1"></i> <?= $isResOnly ? 'My Reservations' : 'My Orders' ?>
        </a>
        <?php if ($canRateOnReceipt): ?>
            <?php if ($existingRating): ?>
                <button type="button" class="btn btn-outline-warning btn-sm rounded-pill px-3 text-dark fw-semibold" data-bs-toggle="modal" data-bs-target="#rateServiceModal">
                    <i class="bi bi-star-fill text-warning me-1"></i> Rated (<?= (int)$existingRating["system_rating"] ?>/5 &bull; <?= (int)$existingRating["reservation_rating"] ?>/5)
                </button>
            <?php else: ?>
                <button type="button" class="btn btn-warning btn-sm rounded-pill px-3 fw-semibold" data-bs-toggle="modal" data-bs-target="#rateServiceModal">
                    <i class="bi bi-star-fill me-1"></i> Rate Services
                </button>
            <?php endif; ?>
        <?php endif; ?>
        <button onclick="window.print()" class="btn btn-bella-primary btn-sm rounded-pill px-4">
            <i class="bi bi-printer me-1"></i> Print Receipt
        </button>
    </div>

    <?php if ($rateMsg): ?>
    <div class="alert alert-<?= e($rateMsgType) ?> alert-dismissible fade show border-0 shadow-sm rounded-4 mb-3 no-print" role="alert">
        <?= e($rateMsg) ?>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
    <?php endif; ?>

    <?php if ($isResOnly && isset($_GET["new_booking"])): ?>
    <div class="alert alert-success border-0 shadow-sm rounded-4 mb-3 no-print">
        <i class="bi bi-check-circle-fill me-2"></i>
        <strong>Reservation Complete!</strong> Here is your booking receipt. Click <strong>Rate Services</strong> above to share your feedback.
    </div>
    <?php endif; ?>

    <!-- Receipt Card -->
    <div class="receipt">

        <!-- Header -->
        <div class="receipt-header">
            <svg width="38" height="38" viewBox="0 0 100 100" fill="none" stroke-width="3.5" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="50" cy="22" r="8" fill="none" stroke="currentColor"/>
                <path d="M10 80 L35 42 L60 75 L80 50 L95 80 Z" fill="none" stroke="currentColor"/>
                <path d="M25 78 L50 48 L75 78" fill="none" stroke="currentColor"/>
            </svg>
            <div class="receipt-brand">Bella Vista</div>
            <div class="receipt-brand-sub"><?= $isResOnly ? 'Reservation Receipt' : 'Dining Experience' ?></div>
            <div class="receipt-divider"></div>
        </div>

        <?php if ($isResOnly): ?>
        <!-- Reservation Meta Band -->
        <div class="receipt-meta-band">
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Reservation</span>
                <span class="receipt-meta-val"><?= $orderNum ?></span>
            </div>
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Schedule</span>
                <span class="receipt-meta-val"><?= $printDate ?></span>
            </div>
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Party &amp; Table</span>
                <span class="receipt-meta-val">
                    <?= (int)$resOnly["number_of_guests"] ?> Guests
                    <?php if (!empty($resOnly["table_number"])): ?>
                        &bull; Table <?= e($resOnly["table_number"]) ?>
                    <?php endif; ?>
                </span>
            </div>
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Customer</span>
                <span class="receipt-meta-val"><?= e($resOnly["full_name"]) ?></span>
            </div>
            <?php if (!empty($resOnly["res_payment_method"])): ?>
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Payment</span>
                <span class="receipt-meta-val"><?= ucfirst(str_replace('_', ' ', $resOnly["res_payment_method"])) ?></span>
            </div>
            <?php endif; ?>
        </div>

        <div class="receipt-items">
            <div class="receipt-items-title">Reservation Details</div>
            <div class="ritem">
                <div>
                    <div class="ritem-name">Status</div>
                    <div class="ritem-cat">Current booking status</div>
                </div>
                <div class="ritem-price"><?= ucfirst(e($resOnly["reservation_status"])) ?></div>
            </div>
            <?php if (!empty($resOnly["occasion"]) && $resOnly["occasion"] !== "none"): ?>
            <div class="ritem">
                <div>
                    <div class="ritem-name">Occasion</div>
                    <?php if (!empty($resOnly["occasion_message"])): ?>
                        <div class="ritem-cat"><?= e($resOnly["occasion_message"]) ?></div>
                    <?php endif; ?>
                </div>
                <div class="ritem-price"><?= ucfirst(str_replace('_', ' ', e($resOnly["occasion"]))) ?></div>
            </div>
            <?php endif; ?>
            <?php if (!empty($resOnly["res_reference_number"])): ?>
            <div class="ritem">
                <div><div class="ritem-name">Payment Reference</div></div>
                <div class="ritem-qty"><?= e($resOnly["res_reference_number"]) ?></div>
            </div>
            <?php endif; ?>
        </div>

        <div class="receipt-totals">
            <div class="rt-row">
                <span>Total Reservation Fee</span>
                <span>₱<?= number_format($resFee, 2) ?></span>
            </div>
            <div class="rt-row">
                <span>Reservation payment (<?= $resPayStatus === "paid" ? "Paid" : "Pending" ?>)</span>
                <span>₱<?= number_format($resDownpay, 2) ?></span>
            </div>
            <div class="rt-row total">
                <span>Balance at Restaurant</span>
                <span>₱<?= number_format(max(0, $resFee - $resDownpay), 2) ?></span>
            </div>
        </div>

        <div class="receipt-footer">
            <p>Thank you for reserving with us!<br>
            <strong>Bella Vista Dining</strong> &bull; Tables are held for 15 minutes past your booking time.</p>
        </div>
        <?php else: ?>

        <!-- Meta Band -->
        <div class="receipt-meta-band">
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Order</span>
                <span class="receipt-meta-val"><?= $orderNum ?></span>
            </div>
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Date</span>
                <span class="receipt-meta-val"><?= $printDate ?></span>
            </div>
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Type</span>
                <span class="receipt-meta-val">
                    <?= ($order["order_type"] === "dine_in") ? "Dine-in" : "Takeout" ?>
                    <?php if (!empty($order["table_number"])): ?>
                        &bull; Table <?= e($order["table_number"]) ?>
                    <?php endif; ?>
                </span>
            </div>
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Customer</span>
                <span class="receipt-meta-val"><?= e($order["full_name"]) ?></span>
            </div>
            <?php if (!empty($order["payment_method"])): ?>
            <div class="receipt-meta-item">
                <span class="receipt-meta-label">Payment</span>
                <span class="receipt-meta-val"><?= ucfirst(str_replace('_', ' ', $order["payment_method"])) ?></span>
            </div>
            <?php endif; ?>
        </div>

        <!-- Items -->
        <div class="receipt-items">
            <div class="receipt-items-title">Order Items</div>
            <?php foreach ($items as $item): ?>
                <div class="ritem">
                    <div>
                        <div class="ritem-name"><?= e($item["food_name"]) ?></div>
                        <?php if (!empty($item["category_name"])): ?>
                            <div class="ritem-cat"><?= e($item["category_name"]) ?></div>
                        <?php endif; ?>
                    </div>
                    <div class="text-end">
                        <div class="ritem-qty"><?= (int)$item["quantity"] ?> × ₱<?= number_format((float)$item["unit_price"], 2) ?></div>
                        <div class="ritem-price">₱<?= number_format((float)$item["quantity"] * (float)$item["unit_price"], 2) ?></div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- Totals -->
        <div class="receipt-totals">
            <div class="rt-row">
                <span>Subtotal</span>
                <span>₱<?= number_format($subtotal, 2) ?></span>
            </div>
            <div class="rt-row">
                <span>Service fee %0.5</span>
                <span>₱<?= number_format($serviceFee, 2) ?></span>
            </div>
            <div class="rt-row">
                <span>Tax %1.2</span>
                <span>₱<?= number_format($taxAmt, 2) ?></span>
            </div>
            <div class="rt-row total">
                <span>Food Order Total</span>
                <span>₱<?= number_format($grossTotal, 2) ?></span>
            </div>
            <?php if (!empty($order["reservation_id"]) && $resFee > 0): ?>
            <div class="rt-row" style="border-top: 1px dashed #E6DCB8; margin-top: 8px; padding-top: 8px;">
                <span>Reservation Fee Total (<?= e($order["table_number"] ?: "Reserved") ?>)</span>
                <span>₱<?= number_format($resFee, 2) ?></span>
            </div>
            <?php if ($resDownpay > 0): ?><div class="rt-row"><span>Reservation fee paid</span><span>₱<?= number_format($resDownpay, 2) ?></span></div><?php endif; ?>
            <?php if ($resFee > $resDownpay): ?><div class="rt-row"><span>Reservation balance at restaurant</span><span>₱<?= number_format($resFee - $resDownpay, 2) ?></span></div><?php endif; ?>
            <?php if ($reservationFeeChargedNow > 0): ?><div class="rt-row"><span>Reservation amount included in this order</span><span>₱<?= number_format($reservationFeeChargedNow, 2) ?></span></div><?php endif; ?>
            <?php endif; ?>
            <div class="rt-row" style="font-weight:700; border-top: 2px solid #E6DCB8; margin-top: 4px; padding-top: 8px;">
                <span>Total Payment</span>
                <span>₱<?= number_format($amountDue, 2) ?></span>
            </div>
        </div>

        <!-- Footer -->
        <div class="receipt-footer">
            <p>Thank you for dining with us!<br>
            <strong>Bella Vista Dining</strong> &bull; We hope to see you again soon.</p>
            <?php if (!empty($order["occasion"]) && $order["occasion"] !== "none"): ?>
                <p class="mt-2" style="color:var(--primary-dark);font-weight:600;">
                    <i class="bi bi-gift me-1"></i>Special occasion: <?= ucfirst(e($order["occasion"])) ?>
                </p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

    </div><!-- /receipt -->

    <?php if ($canRateOnReceipt): ?>
    <div class="modal fade no-print" id="rateServiceModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg" style="border-radius: 20px;">
                <div class="modal-header border-0 pb-0">
                    <div>
                        <span class="hero-subtitle-tag mb-0">FEEDBACK</span>
                        <h5 class="modal-title font-serif fw-bold"><?= $existingRating ? 'Your Service Rating' : 'Rate Our Services' ?></h5>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php if ($existingRating): ?>
                        <p class="text-muted small mb-3">Thank you for rating your experience with Bella Vista Dining.</p>
                        <div class="d-flex flex-column gap-2 p-3 rounded-3 bg-light">
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="small fw-semibold text-dark">System Quality</span>
                                <span>
                                    <span class="text-warning"><?= str_repeat("★", (int)$existingRating["system_rating"]) . str_repeat("☆", 5 - (int)$existingRating["system_rating"]) ?></span>
                                    <span class="small text-muted ms-1">(<?= (int)$existingRating["system_rating"] ?>/5)</span>
                                </span>
                            </div>
                            <div class="d-flex justify-content-between align-items-center">
                                <span class="small fw-semibold text-dark">Reservation Quality</span>
                                <span>
                                    <span class="text-warning"><?= str_repeat("★", (int)$existingRating["reservation_rating"]) . str_repeat("☆", 5 - (int)$existingRating["reservation_rating"]) ?></span>
                                    <span class="small text-muted ms-1">(<?= (int)$existingRating["reservation_rating"] ?>/5)</span>
                                </span>
                            </div>
                            <?php if (!empty($existingRating["comment"])): ?>
                                <div class="pt-2 mt-1 border-top small text-muted fst-italic">"<?= e($existingRating["comment"]) ?>"</div>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <p class="text-muted small mb-3">How was your booking system experience and reservation service?</p>
                        <form method="POST" action="receipt.php?<?= $isResOnly ? 'reservation_id=' . (int)$reservationId : 'order_id=' . (int)$orderId ?>">
                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                            <input type="hidden" name="action" value="rate_res">
                            <input type="hidden" name="reservation_id" value="<?= (int)$targetResId ?>">
                            <input type="hidden" name="system_rating" id="receiptSystemRating" value="5">
                            <input type="hidden" name="reservation_rating" id="receiptReservationRating" value="5">

                            <div class="mb-3 p-3 rounded-3 bg-light">
                                <label class="form-label small fw-bold d-block mb-1">System Quality</label>
                                <small class="text-muted d-block mb-2">Ease of booking, interface &amp; speed</small>
                                <div class="receipt-star-group" data-target="receiptSystemRating">
                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                        <button type="button" class="btn btn-link p-0 me-1 fs-4 text-warning r-star-btn" data-value="<?= $i ?>" aria-label="Rate system <?= $i ?> stars">
                                            <i class="bi bi-star-fill"></i>
                                        </button>
                                    <?php endfor; ?>
                                </div>
                            </div>

                            <div class="mb-3 p-3 rounded-3 bg-light">
                                <label class="form-label small fw-bold d-block mb-1">Reservation Quality</label>
                                <small class="text-muted d-block mb-2">Reservation setup, table options &amp; service</small>
                                <div class="receipt-star-group" data-target="receiptReservationRating">
                                    <?php for ($i = 1; $i <= 5; $i++): ?>
                                        <button type="button" class="btn btn-link p-0 me-1 fs-4 text-warning r-star-btn" data-value="<?= $i ?>" aria-label="Rate reservation <?= $i ?> stars">
                                            <i class="bi bi-star-fill"></i>
                                        </button>
                                    <?php endfor; ?>
                                </div>
                            </div>

                            <div class="mb-3">
                                <label class="form-label small fw-bold">Comments (Optional)</label>
                                <textarea name="comment" class="form-control form-control-bella" rows="2" maxlength="1000" placeholder="Share your feedback..."></textarea>
                            </div>

                            <div class="d-flex justify-content-end gap-2">
                                <button type="button" class="btn btn-bella-light rounded-pill px-3" data-bs-dismiss="modal">Close</button>
                                <button type="submit" class="btn btn-bella-primary rounded-pill px-4 fw-semibold">
                                    <i class="bi bi-star-fill me-1"></i> Submit Rating
                                </button>
                            </div>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
<script>
// Auto-print if ?print=1 in URL
if (new URLSearchParams(location.search).get('print') === '1') {
    window.addEventListener('load', () => window.print());
}
document.querySelectorAll('.receipt-star-group').forEach(group => {
    const inputId = group.getAttribute('data-target');
    const buttons = group.querySelectorAll('.r-star-btn');
    buttons.forEach(btn => {
        btn.addEventListener('click', () => {
            const val = parseInt(btn.getAttribute('data-value'), 10);
            document.getElementById(inputId).value = val;
            buttons.forEach(b => {
                const sv = parseInt(b.getAttribute('data-value'), 10);
                const icon = b.querySelector('i');
                if (sv <= val) {
                    icon.className = 'bi bi-star-fill';
                    b.classList.remove('text-secondary');
                    b.classList.add('text-warning');
                } else {
                    icon.className = 'bi bi-star';
                    b.classList.remove('text-warning');
                    b.classList.add('text-secondary');
                }
            });
        });
    });
});
</script>
</body>
</html>
