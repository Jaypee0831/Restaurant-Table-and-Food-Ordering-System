
<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");
ensureUniqueFeaturesSchema($pdo);

$message = "";
$messageType = "success";

// =====================================
// HANDLE FORM SUBMISSIONS
// =====================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // Verify CSRF token
    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals(csrfToken(), $_POST["csrf_token"])
    ) {
        die("Invalid request. Please refresh the page.");
    }

    $action = $_POST["action"] ?? "";

    if ($action === "account_action_decision") {
        $requestId = filter_var($_POST["request_id"] ?? 0, FILTER_VALIDATE_INT);
        $decision = $_POST["decision"] ?? "";
        if (!$requestId || !in_array($decision, ["approve", "decline"], true)) {
            $message = "Invalid account action request.";
            $messageType = "danger";
        } else {
            $requestStmt = $pdo->prepare("SELECT ar.*, u.full_name FROM account_action_requests ar JOIN users u ON u.user_id = ar.customer_id WHERE ar.request_id = ? AND ar.request_status = 'pending' AND u.role = 'customer'");
            $requestStmt->execute([$requestId]);
            $accountRequest = $requestStmt->fetch(PDO::FETCH_ASSOC);
            if (!$accountRequest) {
                $message = "This request has already been handled.";
                $messageType = "warning";
            } else {
                $newStatus = $decision === "approve" ? "approved" : "declined";
                $pdo->prepare("UPDATE account_action_requests SET request_status = ?, handled_by = ?, handled_at = NOW() WHERE request_id = ? AND request_status = 'pending'")
                    ->execute([$newStatus, (int)$_SESSION["user_id"], $requestId]);
                $actionLabel = $accountRequest["action_type"] === "delete" ? "delete" : "deactivate";
                $title = $decision === "approve" ? "Account request approved" : "Account request declined";
                $notificationMessage = $decision === "approve"
                    ? "Your request to $actionLabel your account was approved. Open this notification to confirm the action."
                    : "Your request to $actionLabel your account was declined by the admin.";
                $pdo->prepare("INSERT INTO notifications (user_id, title, message, notification_type, account_action_request_id) VALUES (?, ?, ?, ?, ?)")
                    ->execute([(int)$accountRequest["customer_id"], $title, $notificationMessage, $decision === "approve" ? "account_action_approved" : "account_action_declined", $requestId]);
                $message = "Account request $newStatus for " . $accountRequest["full_name"] . ".";
            }
        }
    }

    // =====================================
    // ACTIVATE / DEACTIVATE CUSTOMER
    // =====================================
    elseif ($action === "toggle_status") {

        $userId = (int) ($_POST["user_id"] ?? 0);

        if ($userId <= 0) {

            $message = "Invalid customer.";
            $messageType = "danger";

        } else {

            $stmt = $pdo->prepare("
                UPDATE users
                SET account_status =
                    CASE
                        WHEN account_status = 'active' THEN 'inactive'
                        ELSE 'active'
                    END
                WHERE user_id = ?
                AND role = 'customer'
            ");

            $stmt->execute([$userId]);

            if ($stmt->rowCount() > 0) {
                $message = "Customer account status updated successfully.";
            } else {
                $message = "Customer not found or status was not changed.";
                $messageType = "danger";
            }
        }
    }

    // =====================================
    // DELETE CUSTOMER
    // =====================================
    elseif ($action === "delete") {

        $userId = (int) ($_POST["user_id"] ?? 0);

        if ($userId <= 0) {

            $message = "Invalid customer.";
            $messageType = "danger";

        } else {

            try {

                $stmt = $pdo->prepare("
                    DELETE FROM users
                    WHERE user_id = ?
                    AND role = 'customer'
                ");

                $stmt->execute([$userId]);

                if ($stmt->rowCount() > 0) {
                    $message = "Customer deleted successfully.";
                } else {
                    $message = "Customer not found.";
                    $messageType = "danger";
                }

            } catch (PDOException $e) {

                $message = "Unable to delete this customer because their account may have existing orders or reservations. Deactivate the account instead.";
                $messageType = "danger";
            }
        }
    }
}

// =====================================
// SEARCH CUSTOMERS
// =====================================

$search = trim($_GET["search"] ?? "");

if ($search !== "") {

    $stmt = $pdo->prepare("
        SELECT
            user_id,
            full_name,
            email,
            phone,
            account_status,
            created_at
        FROM users
        WHERE role = 'customer'
        AND (
            full_name LIKE ?
            OR email LIKE ?
            OR phone LIKE ?
        )
        ORDER BY user_id DESC
    ");

    $searchValue = "%" . $search . "%";

    $stmt->execute([
        $searchValue,
        $searchValue,
        $searchValue
    ]);

} else {

    $stmt = $pdo->query("
        SELECT
            user_id,
            full_name,
            email,
            phone,
            account_status,
            created_at
        FROM users
        WHERE role = 'customer'
        ORDER BY user_id DESC
    ");
}

$customers = $stmt->fetchAll(PDO::FETCH_ASSOC);

$accountActionRequests = $pdo->query("SELECT ar.request_id, ar.customer_id, ar.action_type, ar.requested_at, u.full_name, u.email FROM account_action_requests ar JOIN users u ON u.user_id = ar.customer_id WHERE ar.request_status = 'pending' AND u.role = 'customer' ORDER BY ar.requested_at ASC")->fetchAll(PDO::FETCH_ASSOC);

// =====================================
// CUSTOMER STATISTICS
// =====================================

$totalCustomers = $pdo->query("
    SELECT COUNT(*)
    FROM users
    WHERE role = 'customer'
")->fetchColumn();

$activeCustomers = $pdo->query("
    SELECT COUNT(*)
    FROM users
    WHERE role = 'customer'
    AND account_status = 'active'
")->fetchColumn();

$inactiveCustomers = $pdo->query("
    SELECT COUNT(*)
    FROM users
    WHERE role = 'customer'
    AND account_status = 'inactive'
")->fetchColumn();

// =====================================
// ADMIN HEADER
// =====================================

$pageTitle = "Customers";
include "../includes/admin_header.php";
?>

<div class="container-fluid py-3">

    <!-- PAGE HEADER -->
    <div class="admin-page-header d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <span class="dashboard-eyebrow">GUEST DIRECTORY</span>
            <h2 class="font-serif mb-1">Customer Management</h2>
            <p class="text-muted mb-0 small">Manage registered customers, contact details, and account statuses.</p>
        </div>
    </div>

    <!-- MESSAGE -->
    <?php if ($message !== ""): ?>

        <div class="alert alert-<?php echo e($messageType); ?>">
            <?php echo e($message); ?>
        </div>

    <?php endif; ?>

    <div class="card shadow-sm mb-4">
        <div class="card-body">
            <div class="d-flex justify-content-between align-items-center mb-3">
                <div><h5 class="mb-1">Account action requests</h5><small class="text-muted">Approve or decline customer requests. Approved actions still require customer confirmation.</small></div>
                <span class="badge bg-warning-subtle text-dark border"><?= count($accountActionRequests) ?> pending</span>
            </div>
            <?php if (!$accountActionRequests): ?>
                <p class="text-muted small mb-0">No account action requests are waiting for review.</p>
            <?php else: ?>
                <div class="table-responsive"><table class="table align-middle mb-0">
                    <thead><tr><th>Customer</th><th>Request</th><th>Requested</th><th class="text-end">Review</th></tr></thead>
                    <tbody><?php foreach ($accountActionRequests as $accountRequest): ?>
                        <tr>
                            <td><strong><?= e($accountRequest["full_name"]) ?></strong><div class="small text-muted"><?= e($accountRequest["email"]) ?></div></td>
                            <td><?= $accountRequest["action_type"] === "delete" ? "Delete account" : "Deactivate account" ?></td>
                            <td><?= e(date("M j, Y · g:i A", strtotime($accountRequest["requested_at"]))) ?></td>
                            <td><div class="d-flex justify-content-end gap-2">
                                <form method="POST" class="m-0" data-confirm="Approve this customer’s request to <?= e($accountRequest["action_type"]) ?> their account? The customer will still confirm the action." data-confirm-title="Approve account request?" data-confirm-text="Approve" data-confirm-variant="primary">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="account_action_decision"><input type="hidden" name="request_id" value="<?= (int)$accountRequest["request_id"] ?>"><input type="hidden" name="decision" value="approve"><button class="btn btn-sm btn-success" type="submit">Approve</button>
                                </form>
                                <form method="POST" class="m-0" data-confirm="Decline this account action request?" data-confirm-title="Decline request?" data-confirm-text="Decline" data-confirm-variant="danger">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="account_action_decision"><input type="hidden" name="request_id" value="<?= (int)$accountRequest["request_id"] ?>"><input type="hidden" name="decision" value="decline"><button class="btn btn-sm btn-outline-danger" type="submit">Decline</button>
                                </form>
                            </div></td>
                        </tr>
                    <?php endforeach; ?></tbody>
                </table></div>
            <?php endif; ?>
        </div>
    </div>


    <!-- ================================= -->
    <!-- CUSTOMER STATISTICS -->
    <!-- ================================= -->

    <div class="row mb-4">

        <div class="col-md-4 mb-3">

            <div class="card shadow-sm">
                <div class="card-body">

                    <h6 class="text-muted">Total Customers</h6>

                    <h3>
                        <?php echo e($totalCustomers); ?>
                    </h3>

                </div>
            </div>

        </div>


        <div class="col-md-4 mb-3">

            <div class="card shadow-sm">
                <div class="card-body">

                    <h6 class="text-muted">Active Customers</h6>

                    <h3 class="text-success">
                        <?php echo e($activeCustomers); ?>
                    </h3>

                </div>
            </div>

        </div>


        <div class="col-md-4 mb-3">

            <div class="card shadow-sm">
                <div class="card-body">

                    <h6 class="text-muted">Inactive Customers</h6>

                    <h3 class="text-danger">
                        <?php echo e($inactiveCustomers); ?>
                    </h3>

                </div>
            </div>

        </div>

    </div>


    <!-- ================================= -->
    <!-- SEARCH CUSTOMERS -->
    <!-- ================================= -->

    <div class="card shadow-sm mb-4 admin-control-panel">

        <div class="card-body">

            <form method="GET">

                <div class="row">

                    <div class="col-md-10 mb-2">

                        <input
                            type="text"
                            name="search"
                            class="form-control"
                            placeholder="Search customer name, email, or phone..."
                            value="<?php echo e($search); ?>"
                        >

                    </div>

                    <div class="col-md-2 mb-2">

                        <button
                            type="submit"
                            class="btn btn-primary w-100"
                        >
                            <i class="bi bi-search"></i> Search
                        </button>

                    </div>

                </div>

                <?php if ($search !== ""): ?>

                    <a href="customers.php" class="text-decoration-none">
                        Clear Search
                    </a>

                <?php endif; ?>

            </form>

        </div>

    </div>


    <!-- ================================= -->
    <!-- CUSTOMER INTERACTIVE CARDS -->
    <!-- ================================= -->

    <div class="card shadow-sm border-0 p-3">

        <div class="card-body">

            <div class="d-flex justify-content-between align-items-center mb-4">
                <div>
                    <h5 class="mb-0 fw-bold">Customer Directory</h5>
                    <small class="text-muted">Registered diners and account profiles</small>
                </div>
                <span class="badge bg-success-subtle text-success border border-success px-3 py-2 rounded-pill fw-semibold">
                    <i class="bi bi-people-fill me-1"></i> <?php echo count($customers); ?> Customers
                </span>
            </div>

            <style>
                .customer-interactive-card {
                    border-radius: 14px;
                    border: 1px solid #e2e8f0;
                    background: #ffffff;
                    transition: all 0.25s ease;
                    box-shadow: 0 2px 6px rgba(0,0,0,0.04);
                }
                .customer-interactive-card:hover {
                    transform: translateY(-3px);
                    box-shadow: 0 8px 20px rgba(0,0,0,0.08);
                    border-color: #cbd5e1;
                }
                .customer-avatar {
                    width: 44px;
                    height: 44px;
                    border-radius: 50%;
                    background: #f1f5f9;
                    color: #475569;
                    display: flex;
                    align-items: center;
                    justify-content: center;
                    font-weight: 700;
                    font-size: 1.1rem;
                }
            </style>

            <div class="row g-3">
                <?php if (count($customers) > 0): ?>
                    <?php foreach ($customers as $customer): ?>
                        <?php
                        $initials = strtoupper(substr(trim($customer["full_name"]), 0, 1));
                        $isActive = $customer["account_status"] === "active";
                        ?>
                        <div class="col-md-6 col-lg-4 col-xl-3">
                            <div class="customer-interactive-card h-100 p-3 d-flex flex-column">
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="customer-avatar bg-primary-subtle text-primary">
                                            <?= $initials ?: 'U' ?>
                                        </div>
                                        <div>
                                            <span class="badge bg-light text-dark border">
                                                #<?php echo e($customer["user_id"]); ?>
                                            </span>
                                        </div>
                                    </div>
                                    <span class="badge rounded-pill px-2 py-1 <?= $isActive ? 'bg-success-subtle text-success border border-success' : 'bg-danger-subtle text-danger border border-danger' ?>">
                                        <?= $isActive ? 'Active' : 'Inactive' ?>
                                    </span>
                                </div>

                                <h6 class="fw-bold text-dark mb-1 text-truncate" title="<?php echo e($customer["full_name"]); ?>">
                                    <?php echo e($customer["full_name"]); ?>
                                </h6>

                                <div class="small text-muted mb-3">
                                    <div class="text-truncate mb-1" title="<?php echo e($customer["email"]); ?>">
                                        <i class="bi bi-envelope me-1"></i><?php echo e($customer["email"]); ?>
                                    </div>
                                    <div>
                                        <i class="bi bi-telephone me-1"></i><?php echo e($customer["phone"] ?: "No phone registered"); ?>
                                    </div>
                                </div>

                                <div class="bg-light p-2 rounded-3 small mb-3 mt-auto d-flex justify-content-between align-items-center">
                                    <span class="text-muted"><i class="bi bi-calendar-check me-1"></i>Joined:</span>
                                    <strong class="text-dark"><?php echo e(date("M d, Y", strtotime($customer["created_at"]))); ?></strong>
                                </div>

                                <div class="pt-2 border-top d-flex gap-1 justify-content-between align-items-center">
                                    <div class="btn-group btn-group-sm flex-grow-1">
                                        <button
                                            type="button"
                                            class="btn btn-outline-info"
                                            data-bs-toggle="modal"
                                            data-bs-target="#viewCustomer<?php echo e($customer["user_id"]); ?>"
                                            title="View Details"
                                        >
                                            <i class="bi bi-eye"></i>
                                        </button>
                                    </div>

                                    <form
                                        method="POST"
                                        class="d-inline"
                                        data-confirm="Change status for this customer?"
                                        data-confirm-title="Update customer status?"
                                        data-confirm-text="Confirm"
                                        data-confirm-variant="primary"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?php echo e(csrfToken()); ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="user_id" value="<?php echo e($customer["user_id"]); ?>">
                                        <button
                                            type="submit"
                                            class="btn btn-sm <?= $isActive ? 'btn-outline-warning' : 'btn-outline-success' ?>"
                                            title="<?= $isActive ? 'Deactivate' : 'Activate' ?>"
                                        >
                                            <i class="bi bi-power"></i>
                                        </button>
                                    </form>

                                    <form
                                        method="POST"
                                        class="d-inline"
                                        data-confirm="Permanently delete this customer account? This cannot be undone."
                                        data-confirm-title="Delete customer?"
                                        data-confirm-text="Delete"
                                        data-confirm-variant="danger"
                                    >
                                        <input type="hidden" name="csrf_token" value="<?php echo e(csrfToken()); ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="user_id" value="<?php echo e($customer["user_id"]); ?>">
                                        <button
                                            type="submit"
                                            class="btn btn-sm btn-outline-danger"
                                            title="Delete Customer"
                                        >
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                <?php else: ?>
                    <div class="col-12 text-center text-muted py-5">
                        <i class="bi bi-inbox fs-1 mb-2 d-block"></i>
                        <?php if ($search !== ""): ?>
                            No customers found matching your search.
                        <?php else: ?>
                            No registered customers found.
                        <?php endif; ?>
                    </div>
                <?php endif; ?>
            </div>

        </div>

    </div>


    <!-- ================================= -->
    <!-- CUSTOMER MODALS -->
    <!-- IMPORTANT: OUTSIDE THE TABLE -->
    <!-- ================================= -->

    <?php foreach ($customers as $customer): ?>


        <!-- VIEW CUSTOMER MODAL -->

        <div
            class="modal fade"
            id="viewCustomer<?php echo e($customer["user_id"]); ?>"
            tabindex="-1"
            aria-hidden="true"
        >

            <div class="modal-dialog">

                <div class="modal-content">

                    <div class="modal-header">

                        <h5 class="modal-title">
                            Customer Details
                        </h5>

                        <button
                            type="button"
                            class="btn-close"
                            data-bs-dismiss="modal"
                        ></button>

                    </div>


                    <div class="modal-body">

                        <p>
                            <strong>Customer ID:</strong>
                            <?php echo e($customer["user_id"]); ?>
                        </p>

                        <p>
                            <strong>Full Name:</strong>
                            <?php echo e($customer["full_name"]); ?>
                        </p>

                        <p>
                            <strong>Email:</strong>
                            <?php echo e($customer["email"]); ?>
                        </p>

                        <p>
                            <strong>Phone:</strong>
                            <?php echo e($customer["phone"] ?? "N/A"); ?>
                        </p>

                        <p>
                            <strong>Account Status:</strong>
                            <?php echo e(ucfirst($customer["account_status"])); ?>
                        </p>

                        <p>
                            <strong>Registration Date:</strong>
                            <?php echo e(date("F d, Y h:i A", strtotime($customer["created_at"]))); ?>
                        </p>

                    </div>


                    <div class="modal-footer">

                        <button
                            type="button"
                            class="btn btn-secondary"
                            data-bs-dismiss="modal"
                        >
                            Close
                        </button>

                    </div>

                </div>

            </div>

        </div>


    <?php endforeach; ?>


</div>

</div>
</div>
</body>
</html>

