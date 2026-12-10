<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

if (!isLoggedIn()) {
    header("Location: ../auth/login.php");
    exit;
}
requireRole("customer");

$orderId = filter_var($_GET["order_id"] ?? 0, FILTER_VALIDATE_INT);
$userId = $_SESSION["user_id"];

if (!$orderId) {
    header("Location: my_orders.php");
    exit;
}

// Fetch order details
$stmt = $pdo->prepare("
    SELECT o.*, 
           u.full_name, u.email, u.phone,
           r.reservation_datetime, r.number_of_guests,
           t.table_number,
           (SELECT p.payment_status FROM payments p WHERE p.order_id = o.order_id ORDER BY p.payment_id DESC LIMIT 1) as payment_status,
           (SELECT p.payment_method FROM payments p WHERE p.order_id = o.order_id ORDER BY p.payment_id DESC LIMIT 1) as payment_method
    FROM orders o
    INNER JOIN users u ON o.customer_id = u.user_id
    LEFT JOIN reservations r ON o.reservation_id = r.reservation_id
    LEFT JOIN restaurant_tables t ON r.table_id = t.table_id
    WHERE o.order_id = ? AND o.customer_id = ?
");
$stmt->execute([$orderId, $userId]);
$order = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$order) {
    header("Location: my_orders.php");
    exit;
}

// If JSON status poll requested via AJAX
if (!empty($_SERVER["HTTP_X_REQUESTED_WITH"]) && strtolower($_SERVER["HTTP_X_REQUESTED_WITH"]) === "xmlhttprequest") {
    header("Content-Type: application/json");
    echo json_encode([
        "success" => true,
        "order_status" => $order["order_status"],
        "payment_status" => $order["payment_status"] ?? "pending"
    ]);
    exit;
}

// Fetch items
$itemsStmt = $pdo->prepare("
    SELECT oi.*, m.food_name, m.image, c.category_name
    FROM order_items oi
    LEFT JOIN menu_items m ON oi.food_id = m.food_id
    LEFT JOIN food_categories c ON m.category_id = c.category_id
    WHERE oi.order_id = ?
");
$itemsStmt->execute([$orderId]);
$orderItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = "Track Order #" . (int)$orderId;
include "../includes/header.php";

// Order steps mapping
$steps = [
    "confirmed" => ["title" => "Order Received", "desc" => "We received your order", "icon" => "bi-check2-circle"],
    "preparing" => ["title" => "Kitchen Preparing", "desc" => "Chefs are cooking your meal", "icon" => "bi-fire"],
    "ready"     => ["title" => "Ready to Serve", "desc" => ($order["order_type"] === "dine_in" ? "Ready to serve at table" : "Packaged for pickup"), "icon" => "bi-box2-heart"],
    "completed" => ["title" => "Completed", "desc" => "Order served & enjoyed", "icon" => "bi-stars"]
];

$currentStatus = $order["order_status"];
$stepIndexMap = [
    "pending"   => 1,
    "confirmed" => 1,
    "preparing" => 2,
    "ready"     => 3,
    "served"    => 4,
    "completed" => 4
];
$activeStepNum = $stepIndexMap[$currentStatus] ?? 1;
$isCancelled = in_array($currentStatus, ["cancelled", "rejected"], true);
?>

<div class="container py-4" style="max-width: 880px;">
    <!-- BREADCRUMB / BACK LINK -->
    <div class="d-flex justify-content-between align-items-center mb-3">
        <a href="my_orders.php" class="text-decoration-none text-muted small fw-semibold">
            &larr; Back to My Orders
        </a>
        <div class="d-flex gap-2">
            <a href="receipt.php?order_id=<?= (int)$orderId ?>" target="_blank" class="btn btn-sm btn-outline-dark rounded-pill px-3">
                <i class="bi bi-printer me-1"></i> Print Receipt
            </a>
            <a href="menu.php" class="btn btn-sm btn-bella-primary rounded-pill px-3">
                Order More
            </a>
        </div>
    </div>

    <!-- MAIN TRACKER CARD -->
    <div class="card border-0 shadow-sm p-4 p-md-5 mb-4 rounded-4 bg-white">
        <!-- HEADER -->
        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2 mb-4 pb-3 border-bottom">
            <div>
                <span class="badge bg-success-subtle text-success border border-success px-3 py-1 rounded-pill small mb-2">
                    Live Status Tracker
                </span>
                <h2 class="fw-bold text-dark mb-1 font-serif">Order #<?= (int)$orderId ?></h2>
                <small class="text-muted">
                    Placed on <?= date("F j, Y &bull; h:i A", strtotime($order["order_date"])) ?>
                </small>
            </div>
            <div class="text-md-end">
                <span class="fs-4 fw-bold text-success d-block">
                    ₱<?= number_format((float)($order["total_amount"] + ($order["reservation_credit"] ?? 0)), 2) ?>
                </span>
                <small class="text-muted">
                    <?= ucwords(str_replace("_", " ", $order["order_type"])) ?> 
                    <?php if (!empty($order["table_number"])): ?>
                        &bull; Table <?= e($order["table_number"]) ?>
                    <?php endif; ?>
                </small>
            </div>
        </div>

        <?php if ($isCancelled): ?>
            <div class="alert alert-danger d-flex align-items-center gap-3 p-3 rounded-3 mb-4">
                <i class="bi bi-x-circle fs-2 text-danger"></i>
                <div>
                    <h5 class="alert-heading mb-1 fw-bold">Order Cancelled</h5>
                    <p class="mb-0 small">This order has been cancelled. Please contact the front desk if you have any questions.</p>
                </div>
            </div>
        <?php else: ?>
            <!-- PROGRESS BAR STEPS -->
            <style>
                .tracker-timeline {
                    display: flex;
                    justify-content: space-between;
                    position: relative;
                    margin: 2.5rem 0 3rem;
                }
                .tracker-timeline::before {
                    content: '';
                    position: absolute;
                    top: 24px;
                    left: 20px;
                    right: 20px;
                    height: 4px;
                    background: #e2e8f0;
                    z-index: 1;
                }
                .tracker-timeline-fill {
                    position: absolute;
                    top: 24px;
                    left: 20px;
                    height: 4px;
                    background: var(--primary, #556B5D);
                    z-index: 2;
                    transition: width 0.5s ease;
                }
                .tracker-step {
                    position: relative;
                    z-index: 3;
                    text-align: center;
                    width: 25%;
                }
                .tracker-icon-circle {
                    width: 52px;
                    height: 52px;
                    border-radius: 50%;
                    background: #ffffff;
                    border: 3px solid #e2e8f0;
                    color: #94a3b8;
                    display: inline-flex;
                    align-items: center;
                    justify-content: center;
                    font-size: 1.25rem;
                    margin-bottom: 0.75rem;
                    transition: all 0.3s ease;
                }
                .tracker-step.completed .tracker-icon-circle {
                    background: var(--primary, #556B5D);
                    border-color: var(--primary, #556B5D);
                    color: #ffffff;
                }
                .tracker-step.active .tracker-icon-circle {
                    background: #ffffff;
                    border-color: var(--primary, #556B5D);
                    color: var(--primary, #556B5D);
                    box-shadow: 0 0 0 6px rgba(85, 107, 93, 0.15);
                    animation: pulseRing 2s infinite;
                }
                @keyframes pulseRing {
                    0% { box-shadow: 0 0 0 0 rgba(85, 107, 93, 0.35); }
                    70% { box-shadow: 0 0 0 10px rgba(85, 107, 93, 0); }
                    100% { box-shadow: 0 0 0 0 rgba(85, 107, 93, 0); }
                }
                @media (max-width: 576px) {
                    .tracker-timeline {
                        flex-direction: column;
                        gap: 1.5rem;
                        margin: 1.5rem 0;
                    }
                    .tracker-timeline::before, .tracker-timeline-fill {
                        display: none;
                    }
                    .tracker-step {
                        width: 100%;
                        display: flex;
                        align-items: center;
                        gap: 1rem;
                        text-align: left;
                    }
                    .tracker-icon-circle {
                        margin-bottom: 0;
                    }
                }
            </style>

            <?php
            $fillPercentages = [0 => 0, 1 => 15, 2 => 50, 3 => 85, 4 => 100];
            $fillWidth = $fillPercentages[$activeStepNum] ?? 15;
            ?>

            <div class="tracker-timeline">
                <div class="tracker-timeline-fill" style="width: calc(<?= $fillWidth ?>% - 30px);"></div>
                
                <div class="tracker-step <?= $activeStepNum >= 1 ? ($activeStepNum == 1 ? 'active' : 'completed') : '' ?>">
                    <div class="tracker-icon-circle">
                        <i class="bi bi-receipt"></i>
                    </div>
                    <div>
                        <div class="fw-bold text-dark small">Order Placed</div>
                        <small class="text-muted d-none d-md-block" style="font-size: 11px;"><?= $currentStatus === 'pending' ? 'Awaiting confirmation' : 'Kitchen received' ?></small>
                    </div>
                </div>

                <div class="tracker-step <?= $activeStepNum >= 2 ? ($activeStepNum == 2 ? 'active' : 'completed') : '' ?>">
                    <div class="tracker-icon-circle">
                        <i class="bi bi-fire"></i>
                    </div>
                    <div>
                        <div class="fw-bold text-dark small">Preparing</div>
                        <small class="text-muted d-none d-md-block" style="font-size: 11px;">Chefs cooking</small>
                    </div>
                </div>

                <div class="tracker-step <?= $activeStepNum >= 3 ? ($activeStepNum == 3 ? 'active' : 'completed') : '' ?>">
                    <div class="tracker-icon-circle">
                        <i class="bi bi-box2-heart"></i>
                    </div>
                    <div>
                        <div class="fw-bold text-dark small">Ready</div>
                        <small class="text-muted d-none d-md-block" style="font-size: 11px;"><?= $order['order_type'] === 'dine_in' ? 'Serving now' : 'Pickup ready' ?></small>
                    </div>
                </div>

                <div class="tracker-step <?= $activeStepNum >= 4 ? 'completed' : '' ?>">
                    <div class="tracker-icon-circle">
                        <i class="bi bi-stars"></i>
                    </div>
                    <div>
                        <div class="fw-bold text-dark small">Enjoy</div>
                        <small class="text-muted d-none d-md-block" style="font-size: 11px;">Order served</small>
                    </div>
                </div>
            </div>

            <!-- LIVE STATUS BADGE BANNER -->
            <div class="p-3 bg-light rounded-3 border mb-4 text-center">
                <span class="text-muted small">Current Status:</span>
                <strong class="<?= $currentStatus === 'pending' ? 'text-warning' : 'text-success' ?> ms-1 fw-bold fs-6" id="statusBadgeText">
                    <?= $currentStatus === 'pending' ? 'Awaiting restaurant confirmation' : ucfirst(e($order["order_status"])) ?>
                </strong>
                <small class="text-muted d-block mt-1" style="font-size: 11px;">
                    <i class="bi bi-arrow-repeat spin me-1"></i> Auto-checking updates in real-time...
                </small>
            </div>
        <?php endif; ?>

        <!-- ORDERED ITEMS LIST -->
        <h5 class="fw-bold mb-3 font-serif">Dishes Ordered</h5>
        <div class="border rounded-3 overflow-hidden mb-4">
            <?php foreach ($orderItems as $idx => $it): ?>
                <div class="p-3 d-flex align-items-center justify-content-between <?= $idx > 0 ? 'border-top' : '' ?> bg-white">
                    <div class="d-flex align-items-center gap-3">
                        <img src="<?= e(getFoodImageUrl($it["image"] ?? null)) ?>" alt="<?= e($it["food_name"]) ?>" class="rounded-3" style="width: 52px; height: 52px; object-fit: cover;">
                        <div>
                            <strong class="text-dark d-block"><?= e($it["food_name"]) ?></strong>
                            <small class="text-muted">Quantity: <?= (int)$it["quantity"] ?> &times; ₱<?= number_format((float)$it["unit_price"], 2) ?></small>
                            <?php if (!empty($it["special_instructions"])): ?>
                                <small class="d-block text-secondary fst-italic">Note: <?= e($it["special_instructions"]) ?></small>
                            <?php endif; ?>
                        </div>
                    </div>
                    <span class="fw-bold text-dark">
                        ₱<?= number_format((float)$it["subtotal"], 2) ?>
                    </span>
                </div>
            <?php endforeach; ?>
        </div>

        <!-- PAYMENT & DETAILS SUMMARY -->
        <div class="row g-3">
            <div class="col-md-6">
                <div class="p-3 bg-light rounded-3 h-100">
                    <h6 class="fw-bold mb-2 small text-uppercase text-muted">Dining & Customer</h6>
                    <div class="small mb-1"><strong>Name:</strong> <?= e($order["full_name"]) ?></div>
                    <div class="small mb-1"><strong>Contact:</strong> <?= e($order["phone"] ?: $order["email"]) ?></div>
                    <div class="small">
                        <strong>Fulfillment:</strong> <?= ucwords(str_replace("_", " ", $order["order_type"])) ?>
                        <?php if (!empty($order["table_number"])): ?>
                            (Table <?= e($order["table_number"]) ?>)
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <div class="col-md-6">
                <div class="p-3 bg-light rounded-3 h-100">
                    <h6 class="fw-bold mb-2 small text-uppercase text-muted">Payment Summary</h6>
                    <div class="small mb-1 d-flex justify-content-between">
                        <span>Method:</span>
                        <strong><?= strtoupper(e($order["payment_method"] ?? 'CASH')) ?></strong>
                    </div>
                    <div class="small mb-1 d-flex justify-content-between">
                        <span>Status:</span>
                        <span class="badge <?= ($order['payment_status'] ?? 'pending') === 'paid' ? 'bg-success' : 'bg-warning text-dark' ?>">
                            <?= ucfirst(e($order["payment_status"] ?? 'Pending')) ?>
                        </span>
                    </div>
                    <div class="small d-flex justify-content-between pt-1 border-top mt-1">
                        <span class="fw-bold">Total Paid/Due:</span>
                        <strong class="text-success fs-6">₱<?= number_format((float)($order["total_amount"] + ($order["reservation_credit"] ?? 0)), 2) ?></strong>
                    </div>
                    <?php if ((float)($order["reservation_credit"] ?? 0) > 0): ?>
                    <div class="small d-flex justify-content-between text-info">
                        <span>Reservation fee credit:</span>
                        <span>−₱<?= number_format((float)$order["reservation_credit"], 2) ?></span>
                    </div>
                    <div class="small d-flex justify-content-between fw-bold text-dark border-top pt-1 mt-1">
                        <span>Amount due at counter:</span>
                        <strong>₱<?= number_format((float)$order["total_amount"], 2) ?></strong>
                    </div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
// Auto-polling order status every 7 seconds
const currentOrderId = <?= (int)$orderId ?>;
let lastKnownStatus = <?= json_encode($order["order_status"]) ?>;

setInterval(() => {
    fetch(`track_order.php?order_id=${currentOrderId}`, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success && data.order_status !== lastKnownStatus) {
            // Reload page smoothly to update progress bar and status
            window.location.reload();
        }
    })
    .catch(err => console.log('Polling...', err));
}, 7000);
</script>

<?php include "../includes/footer.php"; ?>
