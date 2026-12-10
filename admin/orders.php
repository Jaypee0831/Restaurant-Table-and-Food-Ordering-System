
<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");
ensureUniqueFeaturesSchema($pdo);

$message = "";
$messageType = "success";

// =====================================
// ORDER STATUS OPTIONS
// =====================================

$allowedStatuses = [
    "pending",
    "confirmed",
    "preparing",
    "ready",
    "served",
    "completed",
    "cancelled"
];

// =====================================
// HANDLE FORM SUBMISSION
// =====================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals(
            (string) csrfToken(),
            (string) $_POST["csrf_token"]
        )
    ) {
        $message = "Invalid request. Please refresh the page.";
        $messageType = "danger";

    } else {

        $action = $_POST["action"] ?? "";

        // UPDATE ORDER STATUS
        if ($action === "update_status") {

            $orderId = filter_var(
                $_POST["order_id"] ?? "",
                FILTER_VALIDATE_INT
            );

            $newStatus = $_POST["order_status"] ?? "";

            if ($orderId === false || $orderId < 1) {

                $message = "Invalid order selected.";
                $messageType = "danger";

            } elseif (!in_array($newStatus, $allowedStatuses, true)) {

                $message = "Invalid order status.";
                $messageType = "danger";

            } else {

                try {
                    $currentStmt = $pdo->prepare("SELECT order_status FROM orders WHERE order_id = ?");
                    $currentStmt->execute([$orderId]);
                    $currentStatus = $currentStmt->fetchColumn();

                    if ($currentStatus === false) {
                        $message = "Order not found.";
                        $messageType = "danger";
                    } elseif ($currentStatus === $newStatus) {
                        $message = "No changes made. The order already has this status.";
                    } elseif ($currentStatus === "pending" && !in_array($newStatus, ["confirmed", "cancelled"], true)) {
                        $message = "New orders must be confirmed before they can be prepared.";
                        $messageType = "warning";
                    } else {
                        $stmt = $pdo->prepare("
                            UPDATE orders
                            SET order_status = ?,
                                prepared_by = CASE WHEN ? = 'confirmed' THEN NULL ELSE prepared_by END,
                                prepared_by_name = CASE WHEN ? = 'confirmed' THEN NULL ELSE prepared_by_name END
                            WHERE order_id = ? AND order_status = ?
                        ");
                        $stmt->execute([$newStatus, $newStatus, $newStatus, $orderId, $currentStatus]);

                        if ($stmt->rowCount() > 0) {
                            logAudit($pdo, 'order_status_updated', 'order', (int)$orderId, "Admin updated order status to $newStatus");
                            $message = $newStatus === "confirmed"
                                ? "Order confirmed. Staff can now start preparing it."
                                : "Order status updated successfully.";

                            // Completed dine-in orders need cleaning before the next seating.
                            if ($newStatus === "completed") {
                                $tableRelease = $pdo->prepare("
                                    UPDATE restaurant_tables
                                    SET table_status = 'clean_up'
                                    WHERE table_id = (
                                        SELECT table_id FROM reservations
                                        WHERE reservation_id = (
                                            SELECT reservation_id FROM orders WHERE order_id = ?
                                        )
                                    )
                                    AND LOWER(table_status) IN ('occupied', 'reserved')
                                ");
                                $tableRelease->execute([$orderId]);
                            } elseif ($newStatus === "cancelled") {
                                $pdo->prepare("UPDATE payments SET payment_status = 'failed', payment_date = NULL WHERE order_id = ? AND payment_status = 'pending'")
                                    ->execute([$orderId]);
                            }
                        } else {
                            $message = "This order changed while you were reviewing it. Refresh the list and try again.";
                            $messageType = "warning";
                        }
                    }

                } catch (PDOException $e) {

                    $message = "Unable to update order status.";
                    $messageType = "danger";
                }
            }
        }
    }
}

// =====================================
// SEARCH AND FILTER
// =====================================

$search = trim($_GET["search"] ?? "");
$statusFilter = $_GET["status"] ?? "";
$typeFilter = $_GET["type"] ?? "";

$sql = "
    SELECT
        o.order_id,
        o.customer_id,
        o.reservation_id,
        o.order_type,
        o.total_amount,
        o.reservation_credit,
        (SELECT p.payment_status FROM payments p WHERE p.reservation_id = o.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS reservation_fee_status,
        o.order_status,
        o.order_date,
        o.dietary_tags,
        o.order_notes,

        u.full_name,
        u.email,
        u.phone,

        COALESCE(p.payment_count, 0) AS payment_count,
        p.payment_status,
        p.payment_method,
        p.payment_total

    FROM orders o

    INNER JOIN users u
        ON o.customer_id = u.user_id

    LEFT JOIN (
        SELECT
            order_id,
            COUNT(*) AS payment_count,
            GROUP_CONCAT(
                DISTINCT payment_status
                SEPARATOR ', '
            ) AS payment_status,
            GROUP_CONCAT(
                DISTINCT payment_method
                SEPARATOR ', '
            ) AS payment_method,
            SUM(amount) AS payment_total

        FROM payments
        WHERE order_id IS NOT NULL
        GROUP BY order_id

    ) p ON o.order_id = p.order_id

    WHERE 1 = 1
";

$params = [];

// SEARCH
if ($search !== "") {

    $sql .= "
        AND (
            CAST(o.order_id AS CHAR) LIKE ?
            OR u.full_name LIKE ?
            OR u.email LIKE ?
        )
    ";

    $searchValue = "%" . $search . "%";

    $params[] = $searchValue;
    $params[] = $searchValue;
    $params[] = $searchValue;
}

// FILTER BY STATUS
if (in_array($statusFilter, $allowedStatuses, true)) {

    $sql .= " AND o.order_status = ?";

    $params[] = $statusFilter;
}

// FILTER BY ORDER TYPE
$allowedTypes = [
    "dine_in",
    "takeaway",
    "advance"
];

if (in_array($typeFilter, $allowedTypes, true)) {

    $sql .= " AND o.order_type = ?";

    $params[] = $typeFilter;
}

$sql .= " ORDER BY o.order_id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$orders = $stmt->fetchAll(PDO::FETCH_ASSOC);

// =====================================
// ORDER STATISTICS
// =====================================

$statistics = $pdo->query("
    SELECT

        COUNT(*) AS total,

        SUM(
            CASE
                WHEN order_status = 'pending'
                THEN 1 ELSE 0
            END
        ) AS pending,

        SUM(
            CASE
                WHEN order_status = 'preparing'
                THEN 1 ELSE 0
            END
        ) AS preparing,

        SUM(
            CASE
                WHEN order_status = 'completed'
                THEN 1 ELSE 0
            END
        ) AS completed

    FROM orders
")->fetch(PDO::FETCH_ASSOC);

// =====================================
// GET ORDER DETAILS
// =====================================

$viewOrder = null;
$orderItems = [];
$orderPayments = [];

if (isset($_GET["view"])) {

    $viewId = filter_var(
        $_GET["view"],
        FILTER_VALIDATE_INT
    );

    if ($viewId !== false && $viewId > 0) {

        // ORDER INFORMATION
        $stmt = $pdo->prepare("
            SELECT
                o.*,
                u.full_name,
                u.email,
                u.phone

            FROM orders o

            INNER JOIN users u
                ON o.customer_id = u.user_id

            WHERE o.order_id = ?
        ");

        $stmt->execute([$viewId]);

        $viewOrder = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($viewOrder) {

            // ORDERED FOOD ITEMS
            $stmt = $pdo->prepare("
                SELECT
                    oi.order_item_id,
                    oi.quantity,
                    oi.unit_price,
                    oi.subtotal,
                    oi.special_instructions,
                    mi.food_name

                FROM order_items oi

                INNER JOIN menu_items mi
                    ON oi.food_id = mi.food_id

                WHERE oi.order_id = ?

                ORDER BY oi.order_item_id ASC
            ");

            $stmt->execute([$viewId]);

            $orderItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // FOOD CUSTOMIZATIONS
            foreach ($orderItems as &$item) {

                $customStmt = $pdo->prepare("
                    SELECT
                        customization_name,
                        customization_value,
                        additional_price

                    FROM food_customizations

                    WHERE order_item_id = ?
                ");

                $customStmt->execute([
                    $item["order_item_id"]
                ]);

                $item["customizations"] =
                    $customStmt->fetchAll(PDO::FETCH_ASSOC);
            }

            unset($item);

            // PAYMENT INFORMATION
            $stmt = $pdo->prepare("
                SELECT
                    payment_id,
                    amount,
                    payment_method,
                    payment_status,
                    reference_number,
                    payment_date,
                    created_at

                FROM payments

                WHERE order_id = ?

                ORDER BY payment_id DESC
            ");

            $stmt->execute([$viewId]);

            $orderPayments = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
}

// =====================================
// STATUS DISPLAY HELPER
// =====================================

function orderStatusBadge($status) {

    $colors = [
        "pending" => "warning",
        "confirmed" => "info",
        "preparing" => "primary",
        "ready" => "success",
        "served" => "success",
        "completed" => "success",
        "cancelled" => "danger"
    ];

    $color = $colors[$status] ?? "secondary";

    return '<span class="badge bg-' . $color . '">' .
        htmlspecialchars(ucfirst($status)) .
        '</span>';
}

// =====================================
// LOAD ADMIN LAYOUT
// =====================================

$pageTitle = "Orders";
include "../includes/admin_header.php";

?>

<div class="container-fluid py-3">

    <!-- PAGE HEADER -->
    <div class="admin-page-header d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <span class="dashboard-eyebrow">KITCHEN &amp; DISPATCH</span>
            <h2 class="font-serif mb-1">Order Management</h2>
            <p class="text-muted mb-0 small">Monitor customer orders, payments, and live preparation status.</p>
        </div>
        <span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-semibold">
            <i class="bi bi-receipt me-1"></i> <?php echo count($orders); ?> Orders
        </span>
    </div>

    <!-- MESSAGE -->
    <?php if ($message !== ""): ?>
        <div class="alert alert-<?php echo e($messageType); ?> alert-dismissible fade show mb-4" role="alert">
            <?php echo e($message); ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

        <div id="adminPendingOrdersNotice" class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-3 mb-4 <?= (int)($statistics["pending"] ?? 0) > 0 ? '' : 'd-none' ?>" role="status" aria-live="polite">
            <div>
                <strong><i class="bi bi-bell-fill me-2" aria-hidden="true"></i><span id="adminPendingOrdersMessage"><?= (int)$statistics["pending"] ?> customer order<?= (int)$statistics["pending"] === 1 ? '' : 's' ?> need confirmation.</span></strong>
                <div class="small mt-1">Staff can view these orders, but preparation stays locked until you confirm.</div>
            </div>
            <a href="orders.php?status=pending" class="btn btn-primary btn-sm">Review pending orders <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i></a>
        </div>

    <!-- UNIFIED STATUS TABS & SEARCH TOOLBAR -->
    <div class="card shadow-sm border-0 mb-4 admin-control-panel">
        <div class="card-body p-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 pb-3 border-bottom">
                <div class="d-flex flex-wrap gap-2">
                    <?php
                    $orderTabs = [
                        ""          => ["All", (int)$statistics["total"]],
                        "pending"   => ["Pending", (int)$statistics["pending"]],
                        "preparing" => ["Preparing", (int)$statistics["preparing"]],
                        "completed" => ["Completed", (int)$statistics["completed"]],
                    ];
                    foreach ($orderTabs as $oVal => [$oLabel, $oCount]):
                        $isOActive = ($statusFilter === $oVal);
                        $oParams = array_filter(["search" => $search, "type" => $typeFilter, "status" => $oVal], fn($v) => $v !== "");
                        $oHref = "orders.php" . (!empty($oParams) ? "?" . http_build_query($oParams) : "");
                    ?>
                        <a href="<?= e($oHref) ?>" class="btn btn-sm rounded-pill px-3 <?= $isOActive ? 'btn-primary' : 'btn-outline-secondary' ?>">
                            <?= e($oLabel) ?>
                            <span <?= $oVal === 'pending' ? 'id="adminPendingOrdersTabCount"' : '' ?> class="badge ms-1 <?= $isOActive ? 'bg-white text-dark' : 'bg-light text-dark' ?>"><?= $oCount ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <span class="small text-muted fw-semibold">Showing <?php echo count($orders); ?> order<?php echo count($orders) === 1 ? '' : 's'; ?></span>
            </div>

            <form method="GET">
                <div class="row g-2 align-items-center">
                    <div class="col-md-5">
                        <input type="text" name="search" class="form-control" placeholder="Search order ID, customer name, or email..." value="<?php echo e($search); ?>">
                    </div>
                    <div class="col-md-2">
                        <select name="status" class="form-select">
                            <option value="">All Statuses</option>
                            <?php foreach ($allowedStatuses as $status): ?>
                                <option value="<?php echo e($status); ?>" <?php echo $statusFilter === $status ? "selected" : ""; ?>><?php echo e(ucfirst($status)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <select name="type" class="form-select">
                            <option value="">All Types</option>
                            <option value="dine_in" <?php echo $typeFilter === "dine_in" ? "selected" : ""; ?>>Dine In</option>
                            <option value="takeaway" <?php echo $typeFilter === "takeaway" ? "selected" : ""; ?>>Takeaway</option>
                            <option value="advance" <?php echo $typeFilter === "advance" ? "selected" : ""; ?>>Advance</option>
                        </select>
                    </div>
                    <div class="col-md-3 d-flex gap-2">
                        <button type="submit" class="btn btn-primary flex-grow-1">
                            <i class="bi bi-search"></i> Search
                        </button>
                        <?php if ($search !== "" || $statusFilter !== "" || $typeFilter !== ""): ?>
                            <a href="orders.php" class="btn btn-outline-secondary">Reset</a>
                        <?php endif; ?>
                    </div>
                </div>
            </form>
        </div>
    </div>


    <!-- ================================= -->
    <!-- ORDER INTERACTIVE CARDS -->
    <!-- ================================= -->

    <div class="card shadow-sm border-0">

        <div class="card-body p-3 p-lg-4">

            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h5 class="mb-0 fw-bold">Customer Orders</h5>
                    <small class="text-muted">Interactive live order dispatch and status monitoring</small>
                </div>
                <span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-semibold">
                    <i class="bi bi-receipt me-1"></i> <?php echo count($orders); ?> Orders
                </span>
            </div>

            <div class="row g-3">
                <?php if (count($orders) > 0): ?>
                    <?php foreach ($orders as $order): ?>
                        <?php
                        $st = $order["order_status"];
                        $barColor = "bg-secondary";
                        if ($st === "pending") $barColor = "bg-warning";
                        elseif ($st === "confirmed") $barColor = "bg-info";
                        elseif ($st === "preparing") $barColor = "bg-primary";
                        elseif (in_array($st, ["ready", "served", "completed"], true)) $barColor = "bg-success";
                        elseif ($st === "cancelled") $barColor = "bg-danger";

                        $orderType = ucwords(str_replace("_", " ", $order["order_type"]));
                        ?>
                        <div class="col-md-6 col-xxl-4">
                            <div class="order-interactive-card h-100 d-flex flex-column overflow-hidden">
                                <div class="order-top-bar <?= $barColor ?>"></div>
                                <div class="p-3 p-lg-4 d-flex flex-column flex-grow-1">
                                    <!-- Header: Order ID & Status Badge -->
                                    <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                                        <span class="badge bg-light text-dark border fw-bold px-2 py-1">
                                            #<?php echo (int) $order["order_id"]; ?>
                                        </span>
                                        <?= orderStatusBadge($order["order_status"]) ?>
                                    </div>

                                    <!-- Customer Details -->
                                    <div class="mb-2">
                                        <h6 class="fw-bold text-dark mb-0 text-truncate" title="<?php echo e($order["full_name"]); ?>">
                                            <?php echo e($order["full_name"]); ?>
                                        </h6>
                                        <small class="text-muted text-truncate d-block">
                                            <i class="bi bi-envelope me-1"></i><?php echo e($order["email"]); ?>
                                        </small>
                                    </div>

                                    <!-- Info Box: Order Type, Date, Payment -->
                                    <div class="bg-light p-2 rounded-3 small mb-3">
                                        <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                            <span class="text-muted"><i class="bi bi-bag-check me-1"></i>Type:</span>
                                            <span class="badge bg-white text-dark border"><?= e($orderType) ?></span>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                            <span class="text-muted"><i class="bi bi-clock me-1"></i>Time:</span>
                                            <span class="text-dark fw-semibold"><?php echo date("M d", strtotime($order["order_date"])) . " &bull; " . date("h:i A", strtotime($order["order_date"])); ?></span>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center gap-2 mb-1">
                                            <span class="text-muted"><i class="bi bi-credit-card me-1"></i>Payment:</span>
                                            <div class="d-flex align-items-center flex-wrap justify-content-end gap-2">
                                                <?php if ((int) $order["payment_count"] > 0): ?>
                                                    <?php
                                                    $rawMethods = array_filter(array_map('trim', explode(", ", $order["payment_method"] ?? "")));
                                                    if (!empty($rawMethods)):
                                                        $formattedMethods = array_map(function ($m) {
                                                            $label = ucwords(str_replace("_", " ", $m));
                                                            return str_ireplace("Gcash", "GCash", $label);
                                                        }, $rawMethods);
                                                    ?>
                                                        <span class="badge bg-white text-dark border fw-semibold"><?= e(implode(", ", $formattedMethods)) ?></span>
                                                    <?php endif; ?>
                                                    <?php
                                                    $paymentStatuses = explode(", ", $order["payment_status"] ?? "");
                                                    foreach ($paymentStatuses as $paymentStatus):
                                                        $paymentColor = "warning";
                                                        if ($paymentStatus === "paid") $paymentColor = "success";
                                                        elseif ($paymentStatus === "failed") $paymentColor = "danger";
                                                        elseif ($paymentStatus === "refunded") $paymentColor = "secondary";
                                                    ?>
                                                        <span class="badge bg-<?php echo e($paymentColor); ?> py-1 px-2">
                                                            <?php echo e(ucfirst($paymentStatus)); ?>
                                                        </span>
                                                    <?php endforeach; ?>
                                                <?php elseif ((float)($order["reservation_credit"] ?? 0) > 0 && (float)$order["total_amount"] <= 0): ?>
                                                    <span class="badge bg-info text-dark py-1 px-2">
                                                        Fee Credit
                                                    </span>
                                                <?php else: ?>
                                                    <span class="badge bg-secondary py-1 px-2">
                                                        No Payment
                                                    </span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>

                                    <?php if (!empty($order["dietary_tags"]) || !empty($order["order_notes"])): ?>
                                        <div class="mb-2 d-flex flex-column gap-1">
                                            <?php if (!empty($order["dietary_tags"])): ?>
                                                <div class="small text-danger fw-semibold">
                                                    <i class="bi bi-exclamation-triangle-fill me-1"></i><?= e($order["dietary_tags"]) ?>
                                                </div>
                                            <?php endif; ?>
                                            <?php if (!empty($order["order_notes"])): ?>
                                                <div class="small text-muted text-truncate" title="<?= e($order["order_notes"]) ?>">
                                                    <i class="bi bi-chat-left-text me-1"></i><?= e($order["order_notes"]) ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>

                                    <!-- Total Amount & Quick Actions -->
                                    <div class="mt-auto pt-2 border-top">
                                        <div class="d-flex justify-content-between align-items-center mb-2">
                                            <span class="text-muted small">Total:</span>
                                            <span class="fs-6 fw-bold text-success">
                                                &#8369;<?php echo number_format((float)($order["total_amount"] + ($order["reservation_credit"] ?? 0)), 2); ?>
                                            </span>
                                        </div>
                                        <?php if ((float)($order["reservation_credit"] ?? 0) > 0): ?>
                                        <div class="d-flex justify-content-between align-items-center mb-1 small text-info">
                                            <span>Covered by fee credit:</span>
                                            <span>−&#8369;<?php echo number_format((float)$order["reservation_credit"], 2); ?></span>
                                        </div>
                                        <div class="d-flex justify-content-between align-items-center mb-2 small fw-bold">
                                            <span class="text-muted">Amount due:</span>
                                            <span class="text-dark">&#8369;<?php echo number_format((float)$order["total_amount"], 2); ?></span>
                                        </div>
                                        <?php endif; ?>

                                        <div class="d-flex flex-wrap gap-2">
                                            <a href="orders.php?view=<?php echo (int) $order["order_id"]; ?>"
                                               class="btn btn-sm btn-outline-info flex-grow-1">
                                                <i class="bi bi-eye me-1"></i>View
                                            </a>
                                            <?php if ($st === "pending"): ?>
                                                <form method="POST" class="flex-grow-1 m-0">
                                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                    <input type="hidden" name="action" value="update_status">
                                                    <input type="hidden" name="order_id" value="<?= (int)$order["order_id"] ?>">
                                                    <input type="hidden" name="order_status" value="confirmed">
                                                    <button type="submit" class="btn btn-sm btn-success w-100" data-confirm="Are you sure you want to confirm this order?" data-confirm-title="Confirm order?" data-confirm-text="Confirm Order" data-confirm-variant="success">
                                                        <i class="bi bi-check-circle me-1" aria-hidden="true"></i>Confirm order
                                                    </button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="col-12 text-center text-muted py-5">
                        <i class="bi bi-inbox fs-1 mb-2 d-block"></i>
                        No customer orders found matching your criteria.
                    </div>
                <?php endif; ?>
            </div>

        </div>

    </div>


    <!-- ================================= -->
    <!-- VIEW ORDER DETAILS MODAL -->
    <!-- ================================= -->

    <?php if ($viewOrder): ?>

        <div
            class="modal fade show"
            id="viewOrderModal"
            tabindex="-1"
            style="display:block; background:rgba(0,0,0,0.5);"
            aria-modal="true"
            role="dialog"
        >

            <div class="modal-dialog modal-lg modal-dialog-scrollable">

                <div class="modal-content">

                    <div class="modal-header">

                        <h5 class="modal-title">
                            Order Details #<?php echo (int) $viewOrder["order_id"]; ?>
                        </h5>

                        <a
                            href="orders.php"
                            class="btn-close"
                            aria-label="Close"
                        ></a>

                    </div>


                    <div class="modal-body">

                        <!-- CUSTOMER INFORMATION -->

                        <h6 class="mb-3">
                            Customer Information
                        </h6>

                        <p>
                            <strong>Name:</strong>
                            <?php echo e($viewOrder["full_name"]); ?>
                        </p>

                        <p>
                            <strong>Email:</strong>
                            <?php echo e($viewOrder["email"]); ?>
                        </p>

                        <p>
                            <strong>Phone:</strong>
                            <?php echo e($viewOrder["phone"] ?? "N/A"); ?>
                        </p>

                        <p>
                            <strong>Order Type:</strong>

                            <?php echo e(
                                ucwords(
                                    str_replace(
                                        "_",
                                        " ",
                                        $viewOrder["order_type"]
                                    )
                                )
                            ); ?>

                        </p>

                        <p>
                            <strong>Reservation ID:</strong>

                            <?php echo $viewOrder["reservation_id"]
                                ? (int) $viewOrder["reservation_id"]
                                : "N/A"; ?>
                        </p>

                        <p>
                            <strong>Order Date:</strong>

                            <?php echo e(
                                date(
                                    "F d, Y h:i A",
                                    strtotime($viewOrder["order_date"])
                                )
                            ); ?>

                        </p>

                        <p>
                            <strong>Order Status:</strong>

                            <?php echo orderStatusBadge(
                                $viewOrder["order_status"]
                            ); ?>

                        </p>

                        <?php if (!empty($viewOrder["dietary_tags"])): ?>
                            <div class="alert alert-danger py-2 px-3 small mb-2">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                                <strong>Dietary / Allergies:</strong> <?= e($viewOrder["dietary_tags"]) ?>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($viewOrder["order_notes"])): ?>
                            <div class="alert alert-warning py-2 px-3 small mb-2">
                                <i class="bi bi-chat-left-text me-1"></i>
                                <strong>Order Notes:</strong> <?= e($viewOrder["order_notes"]) ?>
                            </div>
                        <?php endif; ?>


                        <hr>


                        <!-- ORDERED ITEMS -->

                        <h6 class="mb-3">
                            Ordered Food Items
                        </h6>

                        <div class="table-responsive">

                            <table class="table table-bordered">

                                <thead>

                                    <tr>
                                        <th>Food Item</th>
                                        <th>Quantity</th>
                                        <th>Unit Price</th>
                                        <th>Subtotal</th>
                                    </tr>

                                </thead>


                                <tbody>

                                    <?php if (count($orderItems) > 0): ?>

                                        <?php foreach ($orderItems as $item): ?>

                                            <tr>

                                                <td>

                                                    <strong>
                                                        <?php echo e($item["food_name"]); ?>
                                                    </strong>

                                                    <?php if (!empty($item["special_instructions"])): ?>

                                                        <br>

                                                        <small class="text-muted">
                                                            Instructions:
                                                            <?php echo e($item["special_instructions"]); ?>
                                                        </small>

                                                    <?php endif; ?>


                                                    <?php if (count($item["customizations"]) > 0): ?>

                                                        <br>

                                                        <small class="text-muted">
                                                            Customizations:
                                                        </small>

                                                        <?php foreach ($item["customizations"] as $customization): ?>

                                                            <br>

                                                            <small class="text-muted">

                                                                <?php echo e($customization["customization_name"]); ?>:

                                                                <?php echo e($customization["customization_value"]); ?>

                                                                (+&#8369;<?php echo number_format(
                                                                    (float) $customization["additional_price"],
                                                                    2
                                                                ); ?>)

                                                            </small>

                                                        <?php endforeach; ?>

                                                    <?php endif; ?>

                                                </td>


                                                <td>
                                                    <?php echo (int) $item["quantity"]; ?>
                                                </td>


                                                <td>
                                                    &#8369;<?php echo number_format(
                                                        (float) $item["unit_price"],
                                                        2
                                                    ); ?>
                                                </td>


                                                <td>
                                                    &#8369;<?php echo number_format(
                                                        (float) $item["subtotal"],
                                                        2
                                                    ); ?>
                                                </td>

                                            </tr>

                                        <?php endforeach; ?>

                                    <?php else: ?>

                                        <tr>

                                            <td
                                                colspan="4"
                                                class="text-center text-muted"
                                            >
                                                No food items found.
                                            </td>

                                        </tr>

                                    <?php endif; ?>

                                </tbody>

                            </table>

                        </div>


                        <div class="text-end mb-4">
                            <?php $displayViewTotal = (float)$viewOrder["total_amount"] + (float)($viewOrder["reservation_credit"] ?? 0); ?>
                            <h5>
                                Order Total:
                                &#8369;<?php echo number_format($displayViewTotal, 2); ?>
                            </h5>
                            <?php if ((float)($viewOrder["reservation_credit"] ?? 0) > 0): ?>
                            <div class="text-muted small">
                                Reservation fee credit applied: −&#8369;<?php echo number_format((float)$viewOrder["reservation_credit"], 2); ?>
                                <br>
                                <strong>Amount due from customer: &#8369;<?php echo number_format((float)$viewOrder["total_amount"], 2); ?></strong>
                            </div>
                            <?php endif; ?>
                        </div>


                        <hr>


                        <!-- PAYMENT INFORMATION -->

                        <h6 class="mb-3">
                            Payment Information
                        </h6>

                        <?php if (count($orderPayments) > 0): ?>

                            <?php foreach ($orderPayments as $payment): ?>

                                <div class="card mb-3">

                                    <div class="card-body">

                                        <p>
                                            <strong>Payment ID:</strong>
                                            #<?php echo (int) $payment["payment_id"]; ?>
                                        </p>

                                        <p>
                                            <strong>Amount:</strong>

                                            &#8369;<?php echo number_format(
                                                (float) $payment["amount"],
                                                2
                                            ); ?>

                                        </p>

                                        <p>
                                            <strong>Method:</strong>

                                            <?php echo e(
                                                ucwords(
                                                    str_replace(
                                                        "_",
                                                        " ",
                                                        $payment["payment_method"]
                                                    )
                                                )
                                            ); ?>

                                        </p>

                                        <p>
                                            <strong>Status:</strong>

                                            <?php echo e(
                                                ucfirst($payment["payment_status"])
                                            ); ?>

                                        </p>

                                        <p>
                                            <strong>Reference Number:</strong>

                                            <?php echo e(
                                                $payment["reference_number"] ?? "N/A"
                                            ); ?>

                                        </p>

                                        <p class="mb-0">
                                            <strong>Payment Date:</strong>

                                            <?php echo $payment["payment_date"]
                                                ? e(date(
                                                    "M d, Y h:i A",
                                                    strtotime($payment["payment_date"])
                                                ))
                                                : "Not yet paid"; ?>
                                        </p>

                                    </div>

                                </div>

                            <?php endforeach; ?>

                        <?php else: ?>

                            <p class="text-muted">
                                No payment records found for this order.
                            </p>

                        <?php endif; ?>

                    </div>


                    <div class="modal-footer">

                        <a
                            href="orders.php"
                            class="btn btn-secondary"
                        >
                            Close
                        </a>

                    </div>

                </div>

            </div>

        </div>

    <?php endif; ?>


</div>

</div>
</div>

<?php if ($viewOrder): ?>

<script>
document.body.classList.add("modal-open");
document.body.style.overflow = "hidden";
</script>

<?php endif; ?>

<script>
(() => {
    const notice = document.getElementById('adminPendingOrdersNotice');
    const message = document.getElementById('adminPendingOrdersMessage');
    const tabCount = document.getElementById('adminPendingOrdersTabCount');

    async function refreshPendingOrders() {
        if (document.hidden) return;
        try {
            const response = await fetch('dashboard.php?ajax=pending_order_count', { cache: 'no-store' });
            if (!response.ok) return;
            const data = await response.json();
            const count = Number(data.pending_order_count) || 0;
            if (message) message.textContent = `${count} customer order${count === 1 ? '' : 's'} need confirmation.`;
            if (tabCount) tabCount.textContent = String(count);
            if (notice) notice.classList.toggle('d-none', count < 1);
        } catch (error) {
            // Leave the last known order count on screen if the background check fails.
        }
    }

    window.setInterval(refreshPendingOrders, 15000);
})();
</script>

</body>
</html>

