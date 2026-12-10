<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("customer");
ensureUniqueFeaturesSchema($pdo);

$pageTitle = "My Orders";
$userId = $_SESSION["user_id"];
$orderNotice = $_SESSION["my_orders_notice"] ?? "";
unset($_SESSION["my_orders_notice"]);

if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "request_cancel_order") {
    verifyCsrfToken();
    $requestOrderId = filter_var($_POST["order_id"] ?? 0, FILTER_VALIDATE_INT);
    $requestComment = mb_substr(trim((string)($_POST["request_comment"] ?? "")), 0, 1000);
    if ($requestComment === "") {
        $_SESSION["my_orders_notice"] = "Please tell us why you are requesting cancellation.";
        header("Location: my_orders.php");
        exit;
    }
    if ($requestOrderId) {
        $orderCheck = $pdo->prepare("SELECT order_status FROM orders WHERE order_id = ? AND customer_id = ?");
        $orderCheck->execute([$requestOrderId, $userId]);
        $orderStatus = $orderCheck->fetchColumn();
        if ($orderStatus && in_array($orderStatus, ["pending", "confirmed", "preparing", "ready", "served"], true)) {
            $pendingCheck = $pdo->prepare("SELECT request_id FROM cancellation_requests WHERE request_type = 'order' AND target_id = ? AND customer_id = ? AND request_status = 'pending' LIMIT 1");
            $pendingCheck->execute([$requestOrderId, $userId]);
            if ($pendingCheck->fetchColumn()) {
                $_SESSION["my_orders_notice"] = "A cancellation request for this order is already waiting for admin review.";
            } else {
                $pdo->prepare("INSERT INTO cancellation_requests (request_type, target_id, customer_id, request_comment) VALUES ('order', ?, ?, ?)")
                    ->execute([$requestOrderId, $userId, $requestComment !== "" ? $requestComment : null]);
                $customerName = (string)($_SESSION["full_name"] ?? "A customer");
                $orderLabel = "#ORD-" . str_pad((string)$requestOrderId, 4, "0", STR_PAD_LEFT);
                notifyActiveAdmins(
                    $pdo,
                    "Order cancellation requested",
                    "$customerName requested cancellation of $orderLabel. Please review the request.",
                    "cancellation_request"
                );
                $_SESSION["my_orders_notice"] = "Your request to cancel Order #ORD-" . str_pad((string)$requestOrderId, 4, "0", STR_PAD_LEFT) . " has been sent to the admin.";
            }
        } else {
            $_SESSION["my_orders_notice"] = "This order can no longer be submitted for cancellation.";
        }
    }
    header("Location: my_orders.php");
    exit;
}

$stmt = $pdo->prepare("
    SELECT o.*,
           (o.total_amount + COALESCE(o.reservation_credit, 0)) AS display_total,
           (SELECT p.payment_status FROM payments p WHERE p.order_id = o.order_id ORDER BY p.payment_id DESC LIMIT 1) AS payment_status,
           (SELECT p.payment_id   FROM payments p WHERE p.order_id = o.order_id ORDER BY p.payment_id DESC LIMIT 1) AS payment_id,
           (SELECT p.payment_method FROM payments p WHERE p.order_id = o.order_id ORDER BY p.payment_id DESC LIMIT 1) AS payment_method,
           (SELECT p.payment_id   FROM payments p WHERE p.reservation_id = o.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_id,
           (SELECT p.payment_status FROM payments p WHERE p.reservation_id = o.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_status,
           (SELECT cr.request_status FROM cancellation_requests cr WHERE cr.request_type = 'order' AND cr.target_id = o.order_id AND cr.customer_id = o.customer_id ORDER BY cr.requested_at DESC LIMIT 1) AS cancellation_request_status,
           GROUP_CONCAT(CONCAT(oi.quantity, 'x ', m.food_name) SEPARATOR ', ') AS item_summary
    FROM orders o
    LEFT JOIN order_items oi ON o.order_id = oi.order_id
    LEFT JOIN menu_items m ON oi.food_id = m.food_id
    WHERE o.customer_id = ?
    GROUP BY o.order_id
    ORDER BY o.order_id DESC
");
$stmt->execute([$userId]);
$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
?>

<!-- HERO -->
<div class="page-hero-banner py-4">
    <div class="container">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <span class="hero-subtitle-tag">ORDER HISTORY</span>
                <h1 class="page-hero-title mb-1">My Orders</h1>
                <p class="page-hero-desc mb-0">Track all your current and past dining orders.</p>
            </div>
            <a href="menu.php" class="btn btn-bella-primary rounded-pill px-4">
                <i class="bi bi-bag-plus"></i> Place New Order
            </a>
        </div>
    </div>
</div>

<div class="container py-4 pb-5">

    <?php if ($orderNotice): ?>
        <div class="alert alert-info alert-dismissible fade show" role="alert">
            <i class="bi bi-info-circle me-2"></i><?= e($orderNotice) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (count($orders) > 0): ?>

        <div class="row g-3">
        <?php foreach ($orders as $ord):
            $st = $ord["order_status"];
            $payStatus = $ord["payment_status"] ?? null;

            // Status colour
            $statusCls = "status-pill-secondary";
            if (in_array($st, ['pending','confirmed','preparing'])) $statusCls = "status-pill-warning";
            elseif (in_array($st, ['ready','completed','served'])) $statusCls = "status-pill-success";
            elseif ($st === 'cancelled') $statusCls = "status-pill-danger";

            // Progress step
            $stepIdx = match($st) {
                'confirmed' => 1, 'preparing' => 2, 'ready', 'served' => 3, 'completed' => 4,
                default => 0
            };
        ?>
        <div class="col-12">
            <div class="order-history-card">

                <!-- Card Top Row -->
                <div class="ohc-top">
                    <div class="ohc-id-col">
                        <span class="ohc-label">ORDER</span>
                        <span class="ohc-id">#ORD-<?= str_pad((string)$ord["order_id"], 4, "0", STR_PAD_LEFT) ?></span>
                    </div>
                    <div class="ohc-meta-col">
                        <span class="ohc-label">DATE</span>
                        <span class="ohc-meta-val"><?= date("M d, Y · h:i A", strtotime($ord["order_date"])) ?></span>
                    </div>
                    <div class="ohc-meta-col">
                        <span class="ohc-label">TYPE</span>
                        <span class="badge bg-light text-dark border fw-semibold">
                            <?= ($ord["order_type"] === 'dine_in') ? '<i class="bi bi-fork-knife me-1"></i>Dine-in' : '<i class="bi bi-bag me-1"></i>Takeout' ?>
                        </span>
                    </div>
                    <div class="ohc-meta-col">
                        <span class="ohc-label">TOTAL</span>
                        <span class="ohc-total">₱<?= number_format((float)$ord["display_total"], 2) ?></span>
                    </div>
                    <div class="ohc-status-col">
                        <span class="ohc-status-pill <?= $statusCls ?>">
                            <?= $st === 'pending' ? 'Awaiting confirmation' : ucfirst(e($st)) ?>
                        </span>
                    </div>
                </div>

                <!-- Items Summary -->
                <?php if (!empty($ord["item_summary"])): ?>
                <div class="ohc-items">
                    <i class="bi bi-receipt me-2 text-muted"></i>
                    <span class="text-muted small"><?= e($ord["item_summary"]) ?></span>
                </div>
                <?php endif; ?>

                <!-- Progress Bar -->
                <?php if ($st !== 'cancelled'): ?>
                <div class="ohc-progress">
                    <?php
                    $psteps = ['Received','Preparing','Ready','Completed'];
                    foreach ($psteps as $i => $ps):
                        $done = $stepIdx > $i;
                        $cur  = $stepIdx === $i + 1;
                    ?>
                    <div class="ohc-prog-step <?= $done ? 'done' : ($cur ? 'current' : '') ?>">
                        <div class="ohc-prog-dot"></div>
                        <span><?= $ps ?></span>
                    </div>
                    <?php if ($i < 3): ?><div class="ohc-prog-line <?= $stepIdx > $i + 1 ? 'done' : '' ?>"></div><?php endif; ?>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>

                <!-- Bottom Actions Row -->
                <div class="ohc-actions">
                    <!-- Payment status badge -->
                    <div class="ohc-pay-status">
                        <?php if ((float)$ord["total_amount"] <= 0 && (float)$ord["reservation_credit"] > 0 && ($ord["fee_payment_status"] ?? "") === "paid"): ?>
                            <span class="badge bg-success-subtle text-success border border-success fw-semibold">
                                <i class="bi bi-check-circle me-1"></i>Fully Paid
                            </span>
                        <?php elseif ($payStatus === 'paid'): ?>
                            <span class="badge bg-success-subtle text-success border border-success fw-semibold">
                                <i class="bi bi-check-circle me-1"></i>Paid
                            </span>
                        <?php elseif ($payStatus === 'pending'): ?>
                            <span class="badge bg-warning-subtle text-warning border border-warning fw-semibold">
                                <i class="bi bi-clock me-1"></i>Payment Pending
                            </span>
                        <?php elseif ($payStatus === 'failed'): ?>
                            <span class="badge bg-danger-subtle text-danger border border-danger fw-semibold">
                                <i class="bi bi-x-circle me-1"></i>Payment Failed
                            </span>
                        <?php else: ?>
                            <span class="badge bg-secondary-subtle text-secondary fw-semibold">No payment record</span>
                        <?php endif; ?>
                    </div>

                    <!-- Action Buttons -->
                    <div class="d-flex gap-2 flex-wrap">
                        <?php if ($payStatus === 'pending' && in_array($ord["payment_method"], ['card','gcash','bank_transfer'], true) && !empty($ord["payment_id"])): ?>
                            <a href="sample_payment.php?payment_id=<?= (int)$ord["payment_id"] ?>" class="btn btn-bella-primary btn-sm rounded-pill px-3">
                                <i class="bi bi-credit-card me-1"></i>Complete Payment
                            </a>
                        <?php elseif ($payStatus === 'pending' && $ord["payment_method"] === 'cash'): ?>
                            <span class="text-muted small align-self-center"><i class="bi bi-cash me-1"></i>Pay at restaurant</span>
                        <?php endif; ?>

                        <?php if (($ord["fee_payment_status"] ?? "") === "pending" && !empty($ord["fee_payment_id"])): ?>
                            <a href="sample_payment.php?payment_id=<?= (int)$ord["fee_payment_id"] ?>" class="btn btn-outline-warning btn-sm rounded-pill px-3">Pay Downpayment</a>
                        <?php endif; ?>

                        <?php if (in_array($st, ['pending','confirmed','preparing','ready','served'])): ?>
                            <a href="track_order.php?order_id=<?= (int)$ord["order_id"] ?>" class="btn btn-outline-success btn-sm rounded-pill px-3">
                                <i class="bi bi-broadcast me-1"></i>Track Order
                            </a>
                        <?php endif; ?>

                        <?php if (in_array($st, ['completed','served'])): ?>
                            <a href="receipt.php?order_id=<?= (int)$ord["order_id"] ?>" class="btn btn-bella-light btn-sm rounded-pill px-3">
                                <i class="bi bi-receipt me-1"></i>Receipt
                            </a>
                        <?php endif; ?>

                        <?php if (($ord["cancellation_request_status"] ?? "") === "pending"): ?>
                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning rounded-pill px-3 py-2 align-self-center">
                                <i class="bi bi-hourglass-split me-1"></i>Cancellation request pending
                            </span>
                        <?php else: ?>
                            <?php if (($ord["cancellation_request_status"] ?? "") === "declined"): ?>
                                <span class="badge bg-secondary-subtle text-secondary border rounded-pill px-3 py-2 align-self-center">Previous request declined</span>
                            <?php endif; ?>
                            <?php if (in_array($st, ['pending','confirmed','preparing','ready','served'], true)): ?>
                                <button type="button" class="btn btn-outline-danger btn-sm rounded-pill px-3" onclick='openOrderCancelRequestModal(<?= (int)$ord["order_id"] ?>, <?= json_encode("#ORD-" . str_pad((string)$ord["order_id"], 4, "0", STR_PAD_LEFT)) ?>)'>
                                    <i class="bi bi-x-circle me-1"></i>Request Cancellation
                                </button>
                            <?php endif; ?>
                        <?php endif; ?>

                        <form method="POST" action="cart.php" class="d-inline">
                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                            <input type="hidden" name="action" value="reorder">
                            <input type="hidden" name="order_id" value="<?= (int)$ord["order_id"] ?>">
                            <button type="submit" class="btn btn-bella-light btn-sm rounded-pill px-3">
                                <i class="bi bi-arrow-repeat me-1"></i>Order Again
                            </button>
                        </form>
                    </div>
                </div>

            </div>
        </div>
        <?php endforeach; ?>
        </div>

    <?php else: ?>
        <div class="empty-state py-5">
            <i class="bi bi-bag-x" style="font-size:3rem;color:var(--primary-light);display:block;margin-bottom:1rem;"></i>
            <h3 class="font-serif fs-4 mb-2">No orders yet</h3>
            <p class="text-muted mb-4">Explore our menu and place your first order.</p>
            <a href="menu.php" class="btn btn-bella-primary rounded-pill px-4">Browse Menu</a>
        </div>
    <?php endif; ?>

</div>

<div class="modal fade" id="orderCancelRequestModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow" style="border-radius:18px;">
            <div class="modal-header border-0 pb-0">
                <div>
                    <span class="hero-subtitle-tag mb-0">CANCELLATION REQUEST</span>
                    <h5 class="modal-title font-serif fw-bold">Why are you requesting cancellation?</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="my_orders.php">
                <div class="modal-body">
                    <p class="small text-muted">Order <strong id="orderCancelRequestLabel"></strong> will remain active until the admin reviews your request.</p>
                    <label for="orderCancelRequestComment" class="form-label small fw-semibold">Reason</label>
                    <textarea name="request_comment" id="orderCancelRequestComment" class="form-control" rows="3" maxlength="1000" placeholder="Tell the admin why you need to cancel" required></textarea>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-bella-light rounded-pill px-3" data-bs-dismiss="modal">Keep Order</button>
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="request_cancel_order">
                    <input type="hidden" name="order_id" id="orderCancelRequestId">
                    <button type="submit" class="btn btn-danger rounded-pill px-3"><i class="bi bi-send me-1"></i>Send Request</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openOrderCancelRequestModal(orderId, orderLabel) {
    document.getElementById('orderCancelRequestId').value = orderId;
    document.getElementById('orderCancelRequestLabel').textContent = orderLabel;
    document.getElementById('orderCancelRequestComment').value = '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('orderCancelRequestModal')).show();
}
</script>

<style>
/* ── Order History Cards ─────────────────────── */
.order-history-card {
    background: #fff;
    border: 1px solid var(--border-light);
    border-radius: 18px;
    box-shadow: 0 2px 12px rgba(35,43,37,.05);
    overflow: hidden;
    transition: box-shadow .2s ease;
}
.order-history-card:hover { box-shadow: 0 6px 24px rgba(35,43,37,.09); }

.ohc-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 20px;
    padding: 20px 24px 16px;
    border-bottom: 1px solid var(--border-light);
}
.ohc-label {
    display: block;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 1.4px;
    color: var(--text-muted);
    text-transform: uppercase;
    margin-bottom: 3px;
}
.ohc-id-col { min-width: 90px; }
.ohc-id { font-family: var(--font-heading); font-size: 17px; font-weight: 700; color: var(--primary-dark); }
.ohc-meta-col { flex: 1; min-width: 110px; }
.ohc-meta-val { font-size: 13.5px; font-weight: 600; color: var(--text-dark); }
.ohc-total { font-family: var(--font-heading); font-size: 18px; font-weight: 700; color: var(--text-dark); }
.ohc-status-col { margin-left: auto; }
.ohc-status-pill {
    display: inline-block;
    padding: 5px 14px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: .3px;
}
.status-pill-secondary { background: #f0f0f0; color: #555; }
.status-pill-warning   { background: #fff8e1; color: #b45309; border: 1px solid #fcd34d; }
.status-pill-success   { background: #f0fdf4; color: #15803d; border: 1px solid #86efac; }
.status-pill-danger    { background: #fef2f2; color: #b91c1c; border: 1px solid #fca5a5; }

.ohc-items {
    padding: 10px 24px;
    background: #faf8f5;
    border-bottom: 1px solid var(--border-light);
}

/* Progress Steps */
.ohc-progress {
    display: flex;
    align-items: center;
    padding: 14px 24px;
    border-bottom: 1px solid var(--border-light);
    gap: 0;
}
.ohc-prog-step {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    min-width: 60px;
}
.ohc-prog-dot {
    width: 12px; height: 12px;
    border-radius: 50%;
    background: var(--border-color);
    border: 2px solid var(--border-color);
    transition: all .2s;
}
.ohc-prog-step.done  .ohc-prog-dot { background: var(--primary); border-color: var(--primary); }
.ohc-prog-step.current .ohc-prog-dot { background: #fff; border-color: var(--primary); box-shadow: 0 0 0 3px rgba(85,107,93,.2); }
.ohc-prog-step span { font-size: 10px; font-weight: 600; color: var(--text-muted); white-space: nowrap; }
.ohc-prog-step.done span, .ohc-prog-step.current span { color: var(--primary-dark); }
.ohc-prog-line { flex: 1; height: 2px; background: var(--border-color); margin: 0 4px; margin-bottom: 14px; }
.ohc-prog-line.done { background: var(--primary); }

.ohc-actions {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 14px 24px;
}
.ohc-pay-status { display: flex; align-items: center; }

@media (max-width: 575.98px) {
    .ohc-top { gap: 12px; padding: 16px; }
    .ohc-actions { padding: 12px 16px; }
    .ohc-progress { padding: 12px 16px; }
    .ohc-items { padding: 10px 16px; }
}
</style>

<?php include "../includes/footer.php"; ?>
