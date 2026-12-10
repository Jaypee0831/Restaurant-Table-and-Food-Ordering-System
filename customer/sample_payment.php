<?php
require_once "../config/database.php";
require_once "../includes/functions.php";
requireRole("customer");

$paymentId = filter_var($_GET["payment_id"] ?? $_POST["payment_id"] ?? 0, FILTER_VALIDATE_INT);
if (!$paymentId || $paymentId < 1) {
    header("Location: my_orders.php");
    exit;
}

$paymentQuery = $pdo->prepare("SELECT p.payment_id, p.amount, p.payment_method, p.payment_status, p.reference_number, p.order_id, p.reservation_id, o.order_id AS linked_order_id, r.reservation_id AS linked_reservation_id, r.reservation_fee FROM payments p LEFT JOIN orders o ON o.order_id = p.order_id LEFT JOIN reservations r ON r.reservation_id = p.reservation_id WHERE p.payment_id = ? AND (o.customer_id = ? OR (p.order_id IS NULL AND r.customer_id = ?)) LIMIT 1");
$paymentQuery->execute([$paymentId, $_SESSION["user_id"], $_SESSION["user_id"]]);
$payment = $paymentQuery->fetch(PDO::FETCH_ASSOC);
$isReservationPayment = $payment && $payment["order_id"] === null && !empty($payment["reservation_id"]);
$isOrderDemoPayment = $payment && $payment["order_id"] !== null && in_array($payment["payment_method"], ["card", "gcash", "bank_transfer"], true);
if (!$payment || (!$isReservationPayment && !$isOrderDemoPayment)) {
    header("Location: my_orders.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();
    if ($payment["payment_status"] === "pending") {
        $demoMethod = $_POST["demo_method"] ?? $payment["payment_method"];
        if (!in_array($demoMethod, ["card", "gcash", "maya"], true)) $demoMethod = "";
        $payerName = trim($_POST["payer_name"] ?? "");
        $payerEmail = trim($_POST["payer_email"] ?? "");
        $payerPhone = trim($_POST["payer_phone"] ?? "");
        $cardName = trim($_POST["card_name"] ?? "");
        $cardNumber = preg_replace('/\D+/', '', $_POST["card_number"] ?? "");
        $cardExpiry = trim($_POST["card_expiry"] ?? "");
        $cardCvv = trim($_POST["card_cvv"] ?? "");
        $walletMethod = in_array($demoMethod, ["gcash", "maya"], true);
        $invalidWallet = $walletMethod && ($payerName === "" || nameContainsNumbers($payerName) || !filter_var($payerEmail, FILTER_VALIDATE_EMAIL) || !isValidMobileNumber($payerPhone, true));
        $invalidCard = $demoMethod === "card" && ($cardName === "" || nameContainsNumbers($cardName) || strlen($cardNumber) < 12 || strlen($cardNumber) > 19 || !preg_match('/^(0[1-9]|1[0-2])\/[0-9]{2}$/', $cardExpiry) || !preg_match('/^[0-9]{3,4}$/', $cardCvv));
        if (!$demoMethod || $invalidWallet || $invalidCard) {
            $formError = $invalidCard
                ? "Enter a cardholder name, a 12–19 digit demo card number, an expiry in MM/YY format, and a 3–4 digit CVV."
                : "Enter your name, valid email, and an 11-digit mobile number to continue.";
        } else {
            $storedMethod = $demoMethod === "maya" ? "bank_transfer" : $demoMethod;
            $demoReference = "DEMO-" . strtoupper($demoMethod) . "-" . (int)$payment["payment_id"];
            $markPaid = $pdo->prepare("UPDATE payments SET payment_method = ?, payment_status = 'paid', payment_date = NOW(), reference_number = ? WHERE payment_id = ? AND payment_status = 'pending'");
            $markPaid->execute([$storedMethod, $demoReference, (int)$payment["payment_id"]]);
            unset($_SESSION["demo_wallet_details"]);
            unset($_SESSION["demo_card_ready"]);
            if ($payment["order_id"] === null) {
                $afterResRedirect = $_SESSION["after_res_payment_redirect"] ?? "";
                unset($_SESSION["after_res_payment_redirect"]);
                if ($afterResRedirect !== "") {
                    header("Location: " . $afterResRedirect);
                } else {
                    header("Location: my_reservations.php?fee_paid=1");
                }
            } else {
                header("Location: receipt.php?order_id=" . (int)$payment["order_id"]);
            }
            exit;
        }
    }
}

$pageTitle = "Sample Payment";
$reservationPayment = $isReservationPayment;
$defaultDemoMethod = $payment["payment_method"] === "bank_transfer" ? "maya" : $payment["payment_method"];
$walletDetails = $_SESSION["demo_wallet_details"] ?? [];
$paymentLabel = $reservationPayment
    ? "Reservation fee downpayment"
    : "Order #" . (int)$payment["order_id"] . " total";
include "../includes/header.php";
?>
<div class="container py-5">
    <div class="card border-0 shadow-sm p-4 p-md-5 mx-auto" style="max-width: 620px; border-radius: var(--radius-md);">
        <div class="text-center">
            <span class="badge text-bg-warning mb-3">DEMO ONLY</span>
            <h1 class="font-serif">Sample Payment</h1>
            <p class="text-muted">This screen demonstrates the payment flow. It will not contact a bank, GCash, or a payment provider.</p>
        </div>
        <?php if (!empty($formError)): ?><div class="alert alert-danger"><?= e($formError) ?></div><?php endif; ?>
        <div class="bg-light rounded-3 p-3 my-3 d-flex justify-content-between align-items-center">
            <span><?= e($paymentLabel) ?><?= $reservationPayment ? " #" . (int)$payment["reservation_id"] : "" ?></span>
            <strong class="fs-5">&#8369;<?= number_format((float)$payment["amount"], 2) ?></strong>
        </div>
        <?php if ($payment["payment_status"] === "pending"): ?>
            <form method="POST" class="mt-2">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="payment_id" value="<?= (int)$payment["payment_id"] ?>">
                <label class="form-label" for="demoMethod">Payment method</label>
                    <select name="demo_method" id="demoMethod" class="form-select mb-3" required>
                        <option value="gcash" <?= $defaultDemoMethod === 'gcash' ? 'selected' : '' ?>>GCash (Demo)</option>
                        <option value="maya" <?= $defaultDemoMethod === 'maya' ? 'selected' : '' ?>>Maya (Demo)</option>
                        <option value="card" <?= $defaultDemoMethod === 'card' ? 'selected' : '' ?>>Card (Demo)</option>
                    </select>
                <div id="walletFields" data-payment-fields="wallet">
                    <p class="small text-muted">Enter sample GCash or Maya contact details. This is a demo; no real payment is made.</p>
                    <label class="form-label" for="payerName">Name</label>
                    <input class="form-control mb-2" id="payerName" name="payer_name" value="<?= e($_POST['payer_name'] ?? $walletDetails['name'] ?? $_SESSION['full_name'] ?? '') ?>" required>
                    <label class="form-label" for="payerPhone">Mobile number (11 digits)</label>
                    <input class="form-control mb-2" id="payerPhone" name="payer_phone" inputmode="numeric" maxlength="11" pattern="[0-9]{11}" placeholder="09171234567" value="<?= e($_POST['payer_phone'] ?? $walletDetails['phone'] ?? '') ?>" required>
                    <label class="form-label" for="payerEmail">Email address</label>
                    <input type="email" class="form-control mb-3" id="payerEmail" name="payer_email" value="<?= e($_POST['payer_email'] ?? $walletDetails['email'] ?? $_SESSION['email'] ?? '') ?>" required>
                </div>
                <div id="cardFields" data-payment-fields="card" hidden>
                    <p class="small text-muted">Use sample card details for this demo. No real card is charged or stored.</p>
                    <label class="form-label" for="demoCardName">Cardholder name</label>
                    <input class="form-control mb-2" id="demoCardName" name="card_name" autocomplete="cc-name" value="<?= e($_POST['card_name'] ?? $_SESSION['full_name'] ?? '') ?>">
                    <label class="form-label" for="demoCardNumber">Demo card number (12–19 digits)</label>
                    <input class="form-control mb-2" id="demoCardNumber" name="card_number" inputmode="numeric" autocomplete="off" maxlength="23" placeholder="4111 1111 1111 1111" value="<?= e($_POST['card_number'] ?? '') ?>">
                    <div class="row g-3 mb-3"><div class="col-6"><label class="form-label" for="demoCardExpiry">Expiry (MM/YY)</label><input class="form-control" id="demoCardExpiry" name="card_expiry" placeholder="12/30" maxlength="5" value="<?= e($_POST['card_expiry'] ?? '') ?>"></div><div class="col-6"><label class="form-label" for="demoCardCvv">CVV (3–4 digits)</label><input class="form-control" id="demoCardCvv" name="card_cvv" inputmode="numeric" maxlength="4" placeholder="123" value="<?= e($_POST['card_cvv'] ?? '') ?>"></div></div>
                </div>
                <button type="submit" class="btn btn-bella-primary w-100 rounded-pill py-3">Complete Sample Payment</button>
            </form>
        <?php else: ?>
            <div class="alert alert-success text-center">This demo payment is marked <?= e($payment["payment_status"]) ?>.</div>
            <a href="<?= $reservationPayment ? "my_reservations.php" : "receipt.php?order_id=" . (int)$payment["order_id"] ?>" class="btn btn-bella-primary w-100 rounded-pill"><?= $reservationPayment ? "View my reservations" : "View order receipt" ?></a>
        <?php endif; ?>
        <a href="<?= $reservationPayment ? "my_reservations.php" : "my_orders.php" ?>" class="btn btn-link text-muted mt-2"><?= $reservationPayment ? "Cancel and return to reservations" : "Cancel and return to orders" ?></a>
    </div>
</div>
<script>
(() => {
    const method = document.getElementById('demoMethod');
    const groups = {
        wallet: document.getElementById('walletFields'),
        card: document.getElementById('cardFields')
    };
    const updateFields = () => {
        const selected = method.value === 'card' ? 'card' : 'wallet';
        Object.entries(groups).forEach(([type, group]) => {
            const active = type === selected;
            group.hidden = !active;
            group.querySelectorAll('input').forEach(input => {
                input.disabled = !active;
                input.required = active;
            });
        });
    };
    method.addEventListener('change', updateFields);
    updateFields();
})();
</script>
<?php include "../includes/footer.php"; ?>
