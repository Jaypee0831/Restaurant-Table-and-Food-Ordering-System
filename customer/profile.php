<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("customer");
ensureUniqueFeaturesSchema($pdo);

$pageTitle = "Profile & Preferences";
$userId = $_SESSION["user_id"];
$message = "";
$messageType = "success";

// Handle Profile Updates
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();

    $action = $_POST["action"] ?? "profile_update";
    if ($action === "request_account_action") {
        $requestedAction = $_POST["account_action"] ?? "";
        if (!in_array($requestedAction, ["deactivate", "delete"], true)) {
            $message = "Choose a valid account action.";
            $messageType = "danger";
        } else {
            $activeRequest = $pdo->prepare("SELECT request_id FROM account_action_requests WHERE customer_id = ? AND request_status IN ('pending', 'approved') LIMIT 1");
            $activeRequest->execute([$userId]);
            if ($activeRequest->fetchColumn()) {
                $message = "You already have an account action request awaiting completion.";
                $messageType = "warning";
            } else {
                $pdo->prepare("INSERT INTO account_action_requests (customer_id, action_type) VALUES (?, ?)")->execute([$userId, $requestedAction]);
                $accountActionLabel = $requestedAction === "delete" ? "delete" : "deactivate";
                notifyActiveAdmins(
                    $pdo,
                    "Customer account action requested",
                    ($_SESSION["full_name"] ?? "A customer") . " requested to $accountActionLabel their account. Please review the request.",
                    "account_action_request"
                );
                $message = "Your request to " . ($requestedAction === "delete" ? "delete" : "deactivate") . " your account was sent to the admin for review.";
                $messageType = "success";
            }
        }
    } else {

    $fullName = trim($_POST["full_name"] ?? "");
    $phone = trim($_POST["phone"] ?? "");
    $password = $_POST["new_password"] ?? "";

    if ($fullName === "") {
        $message = "Please enter your full name.";
        $messageType = "danger";
    } elseif (nameContainsNumbers($fullName)) {
        $message = "Your name cannot contain numbers.";
        $messageType = "danger";
    } elseif (!isValidMobileNumber($phone)) {
        $message = "Enter an 11-digit mobile number using numbers only, or leave it blank.";
        $messageType = "danger";
    } else {
        try {
            if (!empty($password)) {
                if (!isStrongPassword($password)) {
                    throw new Exception("Password must be at least 8 characters and include an uppercase letter, a number, and a special character.");
                }
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("UPDATE users SET full_name = ?, phone = ?, password = ? WHERE user_id = ?");
                $stmt->execute([$fullName, $phone, $hash, $userId]);
            } else {
                $stmt = $pdo->prepare("UPDATE users SET full_name = ?, phone = ? WHERE user_id = ?");
                $stmt->execute([$fullName, $phone, $userId]);
            }

            $_SESSION["full_name"] = $fullName;
            $message = "Profile updated successfully.";
            $messageType = "success";
        } catch (Exception $e) {
            $message = $e->getMessage();
            $messageType = "danger";
        }
    }
    }
}

$activeRequestStmt = $pdo->prepare("SELECT action_type, request_status FROM account_action_requests WHERE customer_id = ? AND request_status IN ('pending', 'approved') ORDER BY requested_at DESC LIMIT 1");
$activeRequestStmt->execute([$userId]);
$activeAccountRequest = $activeRequestStmt->fetch(PDO::FETCH_ASSOC);

// Fetch user data
$uStmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ?");
$uStmt->execute([$userId]);
$user = $uStmt->fetch(PDO::FETCH_ASSOC);

include "../includes/header.php";
?>

<div class="page-hero-banner py-4">
    <div class="container">
        <span class="hero-subtitle-tag">ACCOUNT SETTINGS</span>
        <h1 class="page-hero-title mb-1">Profile &amp; Preferences</h1>
        <p class="page-hero-desc mb-0">Update your contact details and account security.</p>
    </div>
</div>

<div class="container py-4 pb-5">
    <?php if ($message): ?>
        <div class="alert alert-<?= e($messageType) ?> alert-dismissible fade show mx-auto mb-4" style="max-width: 650px;" role="alert">
            <?= e($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="card p-4 border-0 shadow-sm mx-auto" style="max-width: 650px; border-radius: var(--radius-md); background: #FFFFFF;">
        <form method="POST" action="profile.php">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="action" value="profile_update">

            <div class="row g-3">
                <div class="col-12">
                    <label class="form-label small text-muted fw-semibold">Email address (Account ID)</label>
                    <input type="email" class="form-control form-control-bella" value="<?= e($user["email"]) ?>" readonly>
                    <small class="text-muted">Email address cannot be changed.</small>
                </div>

                <div class="col-md-6">
                    <label class="form-label small text-muted fw-semibold">Full name</label>
                    <input type="text" name="full_name" class="form-control form-control-bella" 
                           value="<?= e($user["full_name"]) ?>" required>
                </div>

                <div class="col-md-6">
                    <label class="form-label small text-muted fw-semibold">Phone number</label>
                    <input type="text" name="phone" class="form-control form-control-bella" 
                           value="<?= e($user["phone"] ?? "") ?>" placeholder="09171234567">
                </div>

                <div class="col-12 mt-3 pt-3 border-top">
                    <label class="form-label small text-muted fw-semibold">New Password (leave blank to keep current)</label>
                    <input type="password" name="new_password" class="form-control form-control-bella" 
                           minlength="8" pattern="(?=.*[A-Z])(?=.*[0-9])(?=.*[^A-Za-z0-9\s]).{8,}" title="At least 8 characters, including an uppercase letter, a number, and a special character." placeholder="Leave blank to keep current">
                    <small class="text-muted">If changing it: at least 8 characters, with 1 uppercase letter, 1 number, and 1 special character.</small>
                </div>

                <div class="col-12 mt-4 d-flex gap-2">
                    <button type="submit" class="btn btn-bella-primary rounded-pill px-4">
                        Save Profile Changes
                    </button>
                    <a href="dashboard.php" class="btn btn-bella-light rounded-pill px-4">
                        Back to Overview
                    </a>
                </div>
            </div>
        </form>
    </div>

    <div class="card p-4 border-0 shadow-sm mx-auto mt-4" style="max-width: 650px; border-radius: var(--radius-md); background: #FFFFFF;">
        <h2 class="h5 mb-2">Account actions</h2>
        <p class="text-muted small">You can ask an admin to deactivate or delete your account. If approved, you’ll receive a notification and can confirm the action there.</p>
        <?php if ($activeAccountRequest): ?>
            <div class="alert alert-info mb-0">
                Your request to <?= $activeAccountRequest["action_type"] === "delete" ? "delete" : "deactivate" ?> your account is <?= $activeAccountRequest["request_status"] === "pending" ? "waiting for admin review" : "approved and waiting for your confirmation" ?>.
                <?php if ($activeAccountRequest["request_status"] === "approved"): ?> <a href="../notifications.php">Open your notification</a>.<?php endif; ?>
            </div>
        <?php else: ?>
            <div class="d-flex flex-wrap gap-2">
                <form method="POST" action="profile.php" data-confirm="Send an account deactivation request to the admin? Your account will remain active until the request is approved and you confirm it." data-confirm-title="Request account deactivation?" data-confirm-text="Send Request" data-confirm-variant="warning">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="request_account_action">
                    <input type="hidden" name="account_action" value="deactivate">
                    <button type="submit" class="btn btn-outline-warning">Request deactivation</button>
                </form>
                <form method="POST" action="profile.php" data-confirm="Send an account deletion request to the admin? Your account will remain until the request is approved and you confirm it." data-confirm-title="Request account deletion?" data-confirm-text="Send Request" data-confirm-variant="danger">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="request_account_action">
                    <input type="hidden" name="account_action" value="delete">
                    <button type="submit" class="btn btn-outline-danger">Request account deletion</button>
                </form>
            </div>
        <?php endif; ?>
    </div>
</div>

<?php include "../includes/footer.php"; ?>
