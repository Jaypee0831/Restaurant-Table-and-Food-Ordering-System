<?php
require_once __DIR__ . "/config/database.php";
require_once __DIR__ . "/includes/functions.php";
if (!isLoggedIn()) {
    header("Location: auth/login.php");
    exit;
}
ensureUniqueFeaturesSchema($pdo);
$userId = (int)$_SESSION["user_id"];
$notice = "";
$isAdminOrStaff = in_array($_SESSION["role"] ?? "", ["admin", "staff"], true);
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "finalize_account_action") {
    verifyCsrfToken();
    if (($_SESSION["role"] ?? "") !== "customer") {
        http_response_code(403);
        exit("Only customers can confirm this action.");
    }
    $requestId = filter_var($_POST["account_request_id"] ?? 0, FILTER_VALIDATE_INT);
    $requestStmt = $pdo->prepare("SELECT request_id, action_type FROM account_action_requests WHERE request_id = ? AND customer_id = ? AND request_status = 'approved' LIMIT 1");
    $requestStmt->execute([$requestId ?: 0, $userId]);
    $approvedRequest = $requestStmt->fetch(PDO::FETCH_ASSOC);
    if (!$approvedRequest) {
        $notice = "This approved account request is no longer available.";
    } else {
        try {
            $pdo->beginTransaction();
            if ($approvedRequest["action_type"] === "deactivate") {
                $pdo->prepare("UPDATE users SET account_status = 'inactive' WHERE user_id = ? AND role = 'customer'")->execute([$userId]);
            } else {
                $pdo->prepare("DELETE FROM users WHERE user_id = ? AND role = 'customer'")->execute([$userId]);
            }
            $pdo->prepare("UPDATE account_action_requests SET request_status = 'completed' WHERE request_id = ? AND request_status = 'approved'")->execute([(int)$approvedRequest["request_id"]]);
            $pdo->commit();
            $_SESSION = [];
            if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
            header("Location: " . ($approvedRequest["action_type"] === "delete" ? "auth/login.php?account_deleted=1" : "auth/login.php?account_deactivated=1"));
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $notice = $approvedRequest["action_type"] === "delete"
                ? "Your account has order or reservation history that must be retained, so it cannot be deleted. You can request deactivation instead."
                : "The account action could not be completed. Please contact the restaurant admin.";
            $noticeType = "warning";
        }
    }
} elseif ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "clear_notifications") {
    verifyCsrfToken();
    if (($_SESSION["role"] ?? "") !== "customer") {
        http_response_code(403);
        exit("Only customers can clear notifications from this page.");
    }
    $pdo->prepare("DELETE FROM notifications WHERE user_id = ?")->execute([$userId]);
    $notice = "Your notifications have been cleared.";
} elseif ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ?")->execute([$userId]);
    $notice = "Notifications marked as read.";
} elseif (!$isAdminOrStaff) {
    // Opening Notifications from the customer menu acknowledges the unread alerts,
    // so the navbar badge clears as soon as the customer has viewed them.
    $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0")->execute([$userId]);
}
$stmt = $pdo->prepare("SELECT notification_id, title, message, notification_type, account_action_request_id, is_read, created_at FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT 100");
$stmt->execute([$userId]);
$notifications = $stmt->fetchAll(PDO::FETCH_ASSOC);
$approvedAccountRequest = null;
$activeAccountNotificationId = filter_var($_GET["account_request"] ?? 0, FILTER_VALIDATE_INT);
if ($activeAccountNotificationId && ($_SESSION["role"] ?? "") === "customer") {
    $approvedAccountStmt = $pdo->prepare("SELECT ar.request_id, ar.action_type FROM notifications n JOIN account_action_requests ar ON ar.request_id = n.account_action_request_id WHERE n.notification_id = ? AND n.user_id = ? AND n.notification_type = 'account_action_approved' AND ar.customer_id = ? AND ar.request_status = 'approved' LIMIT 1");
    $approvedAccountStmt->execute([$activeAccountNotificationId, $userId, $userId]);
    $approvedAccountRequest = $approvedAccountStmt->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($approvedAccountRequest) {
        $pdo->prepare("UPDATE notifications SET is_read = 1 WHERE notification_id = ? AND user_id = ?")->execute([$activeAccountNotificationId, $userId]);
    }
}
$unreadCount = 0;
foreach ($notifications as $nItem) {
    if (empty($nItem["is_read"])) {
        $unreadCount++;
    }
}
$pageTitle = "Notifications";
if ($isAdminOrStaff) {
    include __DIR__ . "/includes/admin_header.php";
} else {
    include __DIR__ . "/includes/header.php";
}
?>
<main class="container py-4 pb-5" style="max-width: 920px;">
    <div class="card border-0 shadow-sm mb-4 overflow-hidden" style="border-radius: 18px;">
        <div class="p-4 text-white d-flex flex-wrap justify-content-between align-items-center gap-3" style="background: linear-gradient(135deg, var(--primary-dark, #26372e), var(--primary, #364d3f));">
            <div class="d-flex align-items-center gap-3">
                <span class="d-inline-flex align-items-center justify-content-center rounded-circle flex-shrink-0" style="width: 46px; height: 46px; background: rgba(230, 220, 184, 0.18); color: var(--tan-accent, #e6dcb8);">
                    <i class="bi bi-bell-fill fs-5" aria-hidden="true"></i>
                </span>
                <div>
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <h1 class="h4 font-serif fw-bold mb-0 text-white">Notifications</h1>
                        <?php if ($unreadCount > 0): ?>
                            <span class="badge rounded-pill px-2 py-1" style="background: rgba(230, 220, 184, 0.24); color: var(--tan-accent, #e6dcb8); font-size: 11px;"><?= $unreadCount ?> unread</span>
                        <?php endif; ?>
                    </div>
                    <p class="small mb-0 mt-1" style="color: rgba(255, 255, 255, 0.78);"><?php
                        $notificationRole = $_SESSION["role"] ?? "";
                        echo $notificationRole === "admin"
                            ? "New orders, reservations, and customer requests."
                            : ($notificationRole === "staff" ? "Order and reservation updates and reminders." : "Order status, reservation, and account updates.");
                    ?></p>
                </div>
            </div>
            <?php if ($notifications): ?>
                <div class="d-flex flex-wrap gap-2">
                    <form method="POST" class="m-0" data-confirm="Mark all notifications as read?" data-confirm-title="Mark all as read?" data-confirm-text="Mark All Read" data-confirm-variant="primary">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <button type="submit" class="btn btn-light btn-sm rounded-pill px-3 fw-semibold shadow-sm">
                            <i class="bi bi-check2-all me-1" aria-hidden="true"></i>Mark all read
                        </button>
                    </form>
                    <?php if (($_SESSION["role"] ?? "") === "customer"): ?>
                        <form method="POST" class="m-0" data-confirm="Permanently delete all your notifications? This cannot be undone." data-confirm-title="Clear all notifications?" data-confirm-text="Clear Notifications" data-confirm-variant="danger">
                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                            <input type="hidden" name="action" value="clear_notifications">
                            <button type="submit" class="btn btn-danger btn-sm rounded-pill px-3 fw-semibold shadow-sm">
                                <i class="bi bi-trash3 me-1" aria-hidden="true"></i>Clear notifications
                            </button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($notice): ?>
        <div class="alert alert-<?= e($noticeType ?? 'success') ?> alert-dismissible fade show rounded-4 shadow-sm border-0 mb-4" role="alert">
            <i class="bi bi-check-circle-fill me-2" aria-hidden="true"></i><?= e($notice) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if (!$notifications): ?>
        <div class="card border-0 shadow-sm text-center p-5" style="border-radius: 18px;">
            <div class="mx-auto mb-3 d-inline-flex align-items-center justify-content-center rounded-circle" style="width: 60px; height: 60px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark, #26372e);">
                <i class="bi bi-bell-slash fs-3" aria-hidden="true"></i>
            </div>
            <h2 class="h5 font-serif fw-bold mb-1">No notifications yet</h2>
            <p class="text-muted small mb-0">Updates about your reservations, orders, and account activity will appear here.</p>
        </div>
    <?php else: ?>
        <div class="d-flex flex-column gap-3">
            <?php foreach ($notifications as $notification): ?>
                <?php
                $isUnread = empty($notification["is_read"]);
                $notifType = $notification["notification_type"] ?? "";
                $approvedRequestLink = $notifType === "account_action_approved" && !empty($notification["account_action_request_id"]);
                $iconClass = "bi-calendar2-check";
                $iconBg = "var(--primary-soft, #e8efe9)";
                $iconColor = "var(--primary-dark, #26372e)";
                if ($notifType === "order_status") {
                    $iconClass = "bi-bag-check";
                } elseif ($notifType === "new_order") {
                    $iconClass = "bi-bag-plus";
                    $iconBg = "#e8f0e9";
                    $iconColor = "#31563c";
                } elseif ($notifType === "cancellation_request") {
                    $iconClass = "bi-exclamation-circle";
                    $iconBg = "#fff1d6";
                    $iconColor = "#8a641c";
                } elseif ($notifType === "account_action_request") {
                    $iconClass = "bi-person-exclamation";
                    $iconBg = "#f3eafa";
                    $iconColor = "#6a4385";
                } elseif ($notifType === "account_action_approved") {
                    $iconClass = "bi-shield-check";
                    $iconBg = "#fef0c7";
                    $iconColor = "#9a6700";
                }
                ?>
                <?php if ($approvedRequestLink): ?>
                    <a class="card border shadow-sm text-reset text-decoration-none p-3 p-md-4 <?= $isUnread ? 'border-success-subtle' : '' ?>"
                       style="border-radius: 16px; background: <?= $isUnread ? '#f4f8f5' : '#ffffff' ?>; <?= $isUnread ? 'border-left: 4px solid var(--primary-dark, #26372e) !important;' : '' ?>"
                       href="notifications.php?account_request=<?= (int)$notification["notification_id"] ?>">
                <?php else: ?>
                    <article class="card border shadow-sm p-3 p-md-4 <?= $isUnread ? 'border-success-subtle' : '' ?>"
                             style="border-radius: 16px; background: <?= $isUnread ? '#f4f8f5' : '#ffffff' ?>; <?= $isUnread ? 'border-left: 4px solid var(--primary-dark, #26372e) !important;' : '' ?>">
                <?php endif; ?>
                    <div class="d-flex align-items-start gap-3">
                        <span class="d-inline-flex align-items-center justify-content-center rounded-circle flex-shrink-0 mt-1" style="width: 40px; height: 40px; background: <?= $iconBg ?>; color: <?= $iconColor ?>;">
                            <i class="bi <?= $iconClass ?> fs-5" aria-hidden="true"></i>
                        </span>
                        <div class="flex-grow-1 min-w-0">
                            <div class="d-flex justify-content-between align-items-start gap-2 flex-wrap">
                                <div class="d-flex align-items-center gap-2 flex-wrap">
                                    <strong class="text-dark"><?= e($notification["title"]) ?></strong>
                                    <?php if ($isUnread): ?>
                                        <span class="badge rounded-pill bg-success-subtle text-success-emphasis border border-success-subtle" style="font-size: 11px;">Unread</span>
                                    <?php endif; ?>
                                    <?php if ($notifType === "order_status"): ?>
                                        <span class="badge rounded-pill text-bg-primary" style="font-size: 11px;">Order status</span>
                                    <?php elseif ($notifType === "new_order"): ?>
                                        <span class="badge rounded-pill bg-success-subtle text-success-emphasis border border-success-subtle" style="font-size: 11px;">New order</span>
                                    <?php elseif ($notifType === "new_reservation"): ?>
                                        <span class="badge rounded-pill bg-success-subtle text-success-emphasis border border-success-subtle" style="font-size: 11px;">New reservation</span>
                                    <?php elseif ($notifType === "cancellation_request"): ?>
                                        <span class="badge rounded-pill bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="font-size: 11px;">Cancellation request</span>
                                    <?php elseif ($notifType === "account_action_request"): ?>
                                        <span class="badge rounded-pill bg-info-subtle text-info-emphasis border border-info-subtle" style="font-size: 11px;">Account request</span>
                                    <?php elseif ($notifType === "account_action_approved"): ?>
                                        <span class="badge rounded-pill bg-warning-subtle text-warning-emphasis border border-warning-subtle" style="font-size: 11px;">Action required</span>
                                    <?php endif; ?>
                                </div>
                                <time class="small text-muted text-nowrap"><i class="bi bi-clock me-1" aria-hidden="true"></i><?= date("M j, Y · g:i A", strtotime($notification["created_at"])) ?></time>
                            </div>
                            <p class="text-secondary mb-0 mt-2" style="line-height: 1.55;"><?= e($notification["message"]) ?></p>
                            <?php if ($approvedRequestLink): ?>
                                <div class="mt-3">
                                    <span class="btn btn-sm btn-success rounded-pill px-3 fw-semibold">
                                        Review &amp; Confirm <i class="bi bi-arrow-right ms-1" aria-hidden="true"></i>
                                    </span>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                <?= $approvedRequestLink ? "</a>" : "</article>" ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</main>
<?php if ($approvedAccountRequest): $approvedActionLabel = $approvedAccountRequest["action_type"] === "delete" ? "delete" : "deactivate"; ?>
<div class="modal fade" id="accountActionApprovalModal" tabindex="-1" aria-labelledby="accountActionApprovalTitle" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg overflow-hidden" style="border-radius: 18px;">
            <div class="modal-header border-0 text-white px-4 py-3" style="background: linear-gradient(135deg, var(--primary-dark, #26372e), var(--primary, #364d3f));">
                <div class="d-flex align-items-center gap-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-circle flex-shrink-0" style="width: 40px; height: 40px; background: rgba(230, 220, 184, 0.18); color: var(--tan-accent, #e6dcb8);">
                        <i class="bi bi-shield-check fs-5" aria-hidden="true"></i>
                    </span>
                    <div>
                        <span class="text-uppercase d-block fw-bold" style="font-size: 10px; letter-spacing: 1.8px; color: var(--tan-accent, #e6dcb8);">Account Action</span>
                        <h2 class="modal-title fs-5 font-serif fw-bold mb-0" id="accountActionApprovalTitle">Account request approved</h2>
                    </div>
                </div>
                <a href="notifications.php" class="btn-close btn-close-white" aria-label="Close"></a>
            </div>
            <div class="modal-body p-4" style="background: var(--cream-bg, #faf8f3);">
                <div class="bg-white border rounded-4 p-3 shadow-sm">
                    <p class="mb-2 text-dark fw-medium">The admin approved your request to <strong><?= e($approvedActionLabel) ?></strong> your account.</p>
                    <?php if ($approvedActionLabel === "delete"): ?>
                        <p class="text-danger small mb-0"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>Confirming permanently deletes your account. Account history may prevent deletion.</p>
                    <?php else: ?>
                        <p class="text-muted small mb-0"><i class="bi bi-info-circle me-1" aria-hidden="true"></i>Confirming deactivates your account and signs you out. You will need the admin to reactivate it.</p>
                    <?php endif; ?>
                </div>
            </div>
            <div class="modal-footer border-0 bg-white px-4 py-3 gap-2">
                <a href="notifications.php" class="btn btn-light border rounded-pill px-4">Cancel</a>
                <form method="POST" class="m-0" data-confirm="Confirm that you want to <?= e($approvedActionLabel) ?> your account now?" data-confirm-title="Confirm account action?" data-confirm-text="<?= $approvedActionLabel === "delete" ? "Delete Account" : "Deactivate Account" ?>" data-confirm-variant="danger">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>"><input type="hidden" name="action" value="finalize_account_action"><input type="hidden" name="account_request_id" value="<?= (int)$approvedAccountRequest["request_id"] ?>">
                    <button type="submit" class="btn btn-danger rounded-pill px-4 fw-semibold"><?= $approvedActionLabel === "delete" ? "Delete Account" : "Deactivate Account" ?></button>
                </form>
            </div>
        </div>
    </div>
</div>
<script>document.addEventListener('DOMContentLoaded', () => bootstrap.Modal.getOrCreateInstance(document.getElementById('accountActionApprovalModal')).show());</script>
<?php endif; ?>
<?php if ($isAdminOrStaff): ?>
    </div></div>
<?php else: ?>
    <?php include __DIR__ . "/includes/footer.php"; ?>
<?php endif; ?>
