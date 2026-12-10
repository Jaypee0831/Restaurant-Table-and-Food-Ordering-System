<?php
require_once "../config/database.php";
require_once "../includes/functions.php";
requireRole("customer");

$orderId = filter_var($_GET["order_id"] ?? 0, FILTER_VALIDATE_INT);
if (!$orderId || $orderId < 1) {
    header("Location: my_orders.php");
    exit;
}

$stmt = $pdo->prepare("SELECT o.order_id, p.payment_status FROM orders o LEFT JOIN payments p ON p.order_id = o.order_id WHERE o.order_id = ? AND o.customer_id = ? ORDER BY p.payment_id DESC LIMIT 1");
$stmt->execute([$orderId, $_SESSION["user_id"]]);
$payment = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$payment) {
    header("Location: my_orders.php");
    exit;
}

$pageTitle = "Payment Status";
include "../includes/header.php";
?>
<div class="container py-5">
    <div class="card border-0 shadow-sm p-4 mx-auto text-center" style="max-width: 620px; border-radius: var(--radius-md);">
        <?php if (($payment["payment_status"] ?? "pending") === "paid"): ?>
            <i class="bi bi-check-circle-fill text-success fs-1 mb-3"></i>
            <h1 class="font-serif">Sample payment complete</h1>
            <p class="text-muted">Order #<?= (int)$orderId ?> is marked Paid for demonstration purposes. No money was charged.</p>
        <?php else: ?>
            <i class="bi bi-hourglass-split text-warning fs-1 mb-3"></i>
            <h1 class="font-serif">Payment is still pending</h1>
            <p class="text-muted">Order #<?= (int)$orderId ?> has not been marked Paid. You can complete its sample payment or ask an admin to record cash payment.</p>
            <a href="my_orders.php" class="btn btn-outline-secondary rounded-pill px-4 mb-2">View my orders</a>
        <?php endif; ?>
        <a href="dashboard.php" class="btn btn-bella-primary rounded-pill px-4 mt-2">Back to my account</a>
    </div>
</div>
<?php include "../includes/footer.php"; ?>
