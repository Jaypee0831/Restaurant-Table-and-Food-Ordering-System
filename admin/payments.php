<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");
ensureUniqueFeaturesSchema($pdo);

$message = "";
$messageType = "success";

$allowedStatuses = ["pending", "paid", "failed", "refunded"];
$allowedMethods = ["cash", "gcash", "card", "bank_transfer", "other"];

// =====================================
// HANDLE POST ACTIONS
// =====================================
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals((string) csrfToken(), (string) $_POST["csrf_token"])
    ) {
        $message = "Invalid security token. Please refresh the page.";
        $messageType = "danger";
    } else {
        $action = $_POST["action"] ?? "";

        if ($action === "update_payment") {
            $paymentId = filter_var($_POST["payment_id"] ?? "", FILTER_VALIDATE_INT);
            $status = trim($_POST["payment_status"] ?? "");
            $refNumber = trim($_POST["reference_number"] ?? "");
            $refundReason = trim($_POST["refund_reason"] ?? "");

            if (!$paymentId || !in_array($status, $allowedStatuses, true)) {
                $message = "Invalid payment data.";
                $messageType = "danger";
            } elseif (in_array($status, ["refunded", "failed"], true) && $refundReason === "") {
                $message = "Please enter a reason note when marking a payment as Refunded or Failed/Voided.";
                $messageType = "warning";
            } else {
                try {
                    $paymentDate = ($status === "paid") ? date("Y-m-d H:i:s") : null;
                    $isVoidOrRefund = in_array($status, ["refunded", "failed"], true);

                    $stmt = $pdo->prepare("
                        UPDATE payments 
                        SET payment_status = ?, reference_number = ?,
                            payment_date = CASE WHEN ? = 'paid' THEN COALESCE(payment_date, ?) ELSE NULL END,
                            refund_reason = CASE WHEN ? IN ('refunded','failed') THEN ? ELSE NULL END,
                            refunded_by = CASE WHEN ? IN ('refunded','failed') THEN ? ELSE NULL END,
                            refunded_at = CASE WHEN ? IN ('refunded','failed') THEN NOW() ELSE NULL END
                        WHERE payment_id = ?
                    ");
                    $stmt->execute([
                        $status, $refNumber,
                        $status, $paymentDate,
                        $status, $refundReason,
                        $status, $_SESSION["user_id"] ?? null,
                        $status,
                        $paymentId
                    ]);

                    $auditDetail = "Payment #$paymentId set to $status" . ($isVoidOrRefund ? " (Reason: $refundReason)" : "");
                    logAudit($pdo, $isVoidOrRefund ? 'payment_refund_void' : 'payment_updated', 'payment', (int)$paymentId, $auditDetail);

                    $message = "Payment #$paymentId updated successfully.";
                    $messageType = "success";
                } catch (PDOException $e) {
                    $message = "Error updating payment: " . $e->getMessage();
                    $messageType = "danger";
                }
            }
        }
    }
}

// Search & filters
$search = trim($_GET["search"] ?? "");
$statusFilter = trim($_GET["status"] ?? "");
$methodFilter = trim($_GET["method"] ?? "");

$sql = "
    SELECT 
        p.*,
        o.order_type,
        o.order_status,
        u_order.full_name AS order_customer,
        u_res.full_name AS res_customer,
        u_ref.full_name AS refunded_by_name
    FROM payments p
    LEFT JOIN orders o ON p.order_id = o.order_id
    LEFT JOIN users u_order ON o.customer_id = u_order.user_id
    LEFT JOIN reservations r ON p.reservation_id = r.reservation_id
    LEFT JOIN users u_res ON r.customer_id = u_res.user_id
    LEFT JOIN users u_ref ON p.refunded_by = u_ref.user_id
    WHERE 1=1
";
$params = [];

if ($search !== "") {
    $sql .= " AND (p.reference_number LIKE ? OR p.payment_id = ? OR p.order_id = ? OR u_order.full_name LIKE ? OR u_res.full_name LIKE ?)";
    $params[] = "%$search%";
    $params[] = is_numeric($search) ? (int)$search : 0;
    $params[] = is_numeric($search) ? (int)$search : 0;
    $params[] = "%$search%";
    $params[] = "%$search%";
}

if ($statusFilter !== "" && in_array($statusFilter, $allowedStatuses, true)) {
    $sql .= " AND p.payment_status = ?";
    $params[] = $statusFilter;
}

if ($methodFilter !== "" && in_array($methodFilter, $allowedMethods, true)) {
    $sql .= " AND p.payment_method = ?";
    $params[] = $methodFilter;
}

$sql .= " ORDER BY p.created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Metrics
$metrics = $pdo->query("
    SELECT 
        COUNT(*) AS total_count,
        COALESCE(SUM(CASE WHEN p.payment_status = 'paid'
            AND ((p.order_id IS NOT NULL AND o.order_status <> 'cancelled')
              OR (p.order_id IS NULL AND (p.reservation_id IS NULL OR r.reservation_status NOT IN ('cancelled','rejected'))))
            THEN p.amount ELSE 0 END), 0) AS total_revenue,
        COALESCE(SUM(CASE WHEN p.payment_status = 'pending' THEN 1 ELSE 0 END), 0) AS pending_count,
        COALESCE(SUM(CASE WHEN p.payment_status = 'paid' THEN 1 ELSE 0 END), 0) AS paid_count
    FROM payments p
    LEFT JOIN orders o ON o.order_id = p.order_id
    LEFT JOIN reservations r ON r.reservation_id = p.reservation_id
")->fetch(PDO::FETCH_ASSOC);

$pageTitle = "Payments";
include "../includes/admin_header.php";
?>

<div class="container-fluid py-3">

    <div class="admin-page-header d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <span class="dashboard-eyebrow">BILLING &amp; LEDGER</span>
            <h2 class="font-serif mb-1">Payment Transactions</h2>
            <p class="text-muted mb-0 small">Track and verify customer payments across GCash, Cards, and Cash receipts.</p>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= e($messageType) ?> alert-dismissible fade show" role="alert">
            <?= e($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- STATS -->
    <div class="row g-3 mb-4">
        <div class="col-md-3">
            <div class="card p-3 shadow-sm border-0 border-start border-success border-4">
                <small class="text-muted text-uppercase fw-semibold">Total Revenue Collected</small>
                <h3 class="mt-2 mb-0 text-success">&#8369;<?= number_format((float)$metrics["total_revenue"], 2) ?></h3>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 shadow-sm border-0">
                <small class="text-muted text-uppercase fw-semibold">Total Transactions</small>
                <h3 class="mt-2 mb-0"><?= (int)$metrics["total_count"] ?></h3>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 shadow-sm border-0 border-start border-success border-4">
                <small class="text-muted text-uppercase fw-semibold">Paid Count</small>
                <h3 class="mt-2 mb-0 text-success"><?= (int)$metrics["paid_count"] ?></h3>
            </div>
        </div>
        <div class="col-md-3">
            <div class="card p-3 shadow-sm border-0 border-start border-warning border-4">
                <small class="text-muted text-uppercase fw-semibold">Pending Verification</small>
                <h3 class="mt-2 mb-0 text-warning"><?= (int)$metrics["pending_count"] ?></h3>
            </div>
        </div>
    </div>

    <!-- FILTER BAR -->
    <div class="card shadow-sm border-0 mb-4 admin-control-panel">
        <div class="card-body p-3">
            <form method="GET" action="payments.php" class="row g-2 align-items-center">
                <div class="col-md-5 col-lg-5">
                    <input type="text" name="search" class="form-control" 
                           placeholder="Search Ref #, Payment ID, Order ID, Customer..." 
                           value="<?= e($search) ?>">
                </div>
                <div class="col-6 col-md-2">
                    <select name="status" class="form-select">
                        <option value="">All Statuses</option>
                        <?php foreach ($allowedStatuses as $st): ?>
                            <option value="<?= e($st) ?>" <?= $statusFilter === $st ? "selected" : "" ?>><?= ucfirst(e($st)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <select name="method" class="form-select">
                        <option value="">All Methods</option>
                        <?php foreach ($allowedMethods as $m): ?>
                            <option value="<?= e($m) ?>" <?= $methodFilter === $m ? "selected" : "" ?>><?= strtoupper(e($m)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary flex-grow-1"><i class="bi bi-funnel"></i> Filter</button>
                    <a href="payments.php" class="btn btn-outline-secondary flex-shrink-0">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <!-- PAYMENT RECORDS HEADER -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h5 class="mb-0 font-serif">Payment Records (<?= count($payments) ?>)</h5>
            <small class="text-muted">Click Update on any transaction to verify or adjust its status</small>
        </div>
    </div>

    <!-- PAYMENT RECORDS CARD GRID -->
    <div class="row g-3">
        <?php if (count($payments) > 0): ?>
            <?php foreach ($payments as $p): ?>
                <?php
                $pst = strtolower($p["payment_status"]);
                $barColor = "bg-secondary";
                $pillClass = "";
                if ($pst === "paid") {
                    $barColor = "bg-success";
                    $pillClass = "status-confirmed";
                } elseif ($pst === "pending") {
                    $barColor = "bg-warning";
                    $pillClass = "status-pending";
                } elseif ($pst === "failed") {
                    $barColor = "bg-danger";
                    $pillClass = "status-cancelled";
                } elseif ($pst === "refunded") {
                    $barColor = "bg-info";
                    $pillClass = "status-preparing";
                }
                $customerName = $p["order_customer"] ?: ($p["res_customer"] ?: 'Guest');
                ?>
                <div class="col-md-6 col-xxl-4">
                    <div class="reservation-interactive-card h-100 d-flex flex-column overflow-hidden">
                        <div class="reservation-card-bar <?= $barColor ?>"></div>
                        <div class="p-3 p-lg-4 d-flex flex-column flex-grow-1">
                            <!-- Card Header -->
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                                <div class="min-w-0">
                                    <div class="d-flex align-items-center gap-2 mb-1">
                                        <span class="badge bg-light text-dark border fw-bold">#<?= (int)$p["payment_id"] ?></span>
                                        <h6 class="fw-bold text-dark mb-0 text-truncate"><?= e($customerName) ?></h6>
                                    </div>
                                    <div class="small">
                                        <?php if ($p["order_id"]): ?>
                                            <a href="orders.php?view=<?= (int)$p["order_id"] ?>" class="text-decoration-none fw-semibold">
                                                Order #<?= (int)$p["order_id"] ?>
                                            </a>
                                            <span class="text-muted">&middot; <?= ucfirst(e($p["order_type"] ?? 'Order')) ?></span>
                                        <?php elseif ($p["reservation_id"]): ?>
                                            <a href="reservations.php?edit=<?= (int)$p["reservation_id"] ?>" class="text-decoration-none fw-semibold">
                                                Reservation #<?= (int)$p["reservation_id"] ?>
                                            </a>
                                        <?php else: ?>
                                            <span class="text-muted">General Transaction</span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <span class="status-pill <?= $pillClass ?> flex-shrink-0">
                                    <?= ucfirst(e($p["payment_status"])) ?>
                                </span>
                            </div>

                            <!-- Amount Highlight -->
                            <div class="d-flex justify-content-between align-items-baseline mb-3">
                                <span class="small text-muted fw-semibold text-uppercase" style="letter-spacing: 0.04em;">Amount</span>
                                <span class="fs-4 font-serif fw-bold text-dark">&#8369;<?= number_format((float)$p["amount"], 2) ?></span>
                            </div>

                            <!-- Metadata Strip -->
                            <div class="res-meta-grid mb-3">
                                <div class="res-meta-cell">
                                    <span class="res-meta-label">Method</span>
                                    <strong class="res-meta-val"><?= strtoupper(e($p["payment_method"])) ?></strong>
                                </div>
                                <div class="res-meta-cell">
                                    <span class="res-meta-label">Reference #</span>
                                    <strong class="res-meta-val" title="<?= e($p["reference_number"] ?: 'N/A') ?>"><?= e($p["reference_number"] ?: 'N/A') ?></strong>
                                </div>
                                <div class="res-meta-cell">
                                    <span class="res-meta-label">Date</span>
                                    <strong class="res-meta-val"><?= date("M d · g:i A", strtotime($p["created_at"])) ?></strong>
                                </div>
                            </div>

                            <?php if (!empty($p["refund_reason"])): ?>
                                <div class="p-2 rounded-3 mb-3 small" style="background: #FEF2F2; border: 1px solid #FECACA; color: #991B1B;">
                                    <strong><i class="bi bi-shield-exclamation me-1"></i><?= $pst === 'refunded' ? 'Refund' : 'Void' ?> Note:</strong>
                                    <?= e($p["refund_reason"]) ?>
                                    <?php if (!empty($p["refunded_by_name"])): ?>
                                        <div class="text-muted mt-1" style="font-size: 11px;">
                                            Approved by <?= e($p["refunded_by_name"]) ?>
                                            <?= !empty($p["refunded_at"]) ? '· ' . date("M d, g:i A", strtotime($p["refunded_at"])) : '' ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>

                            <!-- Footer Action -->
                            <div class="mt-auto pt-3 border-top d-flex justify-content-end">
                                <button class="btn btn-sm btn-outline-primary w-100" data-bs-toggle="modal" data-bs-target="#payModal<?= (int)$p["payment_id"] ?>">
                                    <i class="bi bi-pencil-square"></i> Update Transaction
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- MODAL -->
                <div class="modal fade" id="payModal<?= (int)$p["payment_id"] ?>" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog modal-dialog-centered">
                        <div class="modal-content text-start">
                            <form method="POST" action="payments.php">
                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                <input type="hidden" name="action" value="update_payment">
                                <input type="hidden" name="payment_id" value="<?= (int)$p["payment_id"] ?>">

                                <div class="modal-header">
                                    <h5 class="modal-title font-serif">Update Payment #<?= (int)$p["payment_id"] ?></h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <div class="mb-3">
                                        <label class="form-label">Payment Amount</label>
                                        <input type="text" class="form-control" value="&#8369;<?= number_format((float)$p["amount"], 2) ?>" readonly>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label">Payment Status</label>
                                        <select name="payment_status" class="form-select" required>
                                            <?php foreach ($allowedStatuses as $st): ?>
                                                <option value="<?= e($st) ?>" <?= $p["payment_status"] === $st ? "selected" : "" ?>>
                                                    <?= ucfirst(e($st)) ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                    <div class="mb-3">
                                        <label class="form-label">Reference Number / Transaction Note</label>
                                        <input type="text" name="reference_number" class="form-control" value="<?= e($p["reference_number"] ?? "") ?>">
                                    </div>
                                    <div class="mb-0">
                                        <label class="form-label">Refund / Void Reason (required for Refunded / Failed)</label>
                                        <input type="text" name="refund_reason" class="form-control" placeholder="e.g. Customer requested cancellation, duplicate charge..." value="<?= e($p["refund_reason"] ?? "") ?>">
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-primary">Save Payment</button>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="col-12">
                <div class="card p-5 text-center text-muted border-0 shadow-sm">
                    <i class="bi bi-credit-card fs-1 mb-2"></i>
                    <h6>No payment records found matching your filters.</h6>
                </div>
            </div>
        <?php endif; ?>
    </div>

</div>

</div> <!-- main-content end -->
</div> <!-- admin-layout end -->

</body>
</html>

