<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");

$message = "";
$messageType = "success";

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

        // ADD STAFF MEMBER
        if ($action === "add_staff") {
            $fullName = trim($_POST["full_name"] ?? "");
            $email = trim($_POST["email"] ?? "");
            $phone = trim($_POST["phone"] ?? "");
            $password = $_POST["password"] ?? "";

            if ($fullName === "" || $email === "" || $password === "") {
                $message = "Please fill in all required fields.";
                $messageType = "danger";
            } elseif (nameContainsNumbers($fullName)) {
                $message = "Staff names cannot contain numbers.";
                $messageType = "danger";
            } elseif (!isValidMobileNumber($phone)) {
                $message = "Enter an 11-digit mobile number using numbers only, or leave it blank.";
                $messageType = "danger";
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $message = "Please enter a valid email address.";
                $messageType = "danger";
            } elseif (!isStrongPassword($password)) {
                $message = "Password must be at least 8 characters and include an uppercase letter, a number, and a special character.";
                $messageType = "danger";
            } else {
                try {
                    // Check if email exists
                    $check = $pdo->prepare("SELECT user_id FROM users WHERE email = ?");
                    $check->execute([$email]);
                    if ($check->fetch()) {
                        $message = "Email is already registered.";
                        $messageType = "danger";
                    } else {
                        $hash = password_hash($password, PASSWORD_DEFAULT);
                        $stmt = $pdo->prepare("
                            INSERT INTO users (full_name, email, password, phone, role, account_status)
                            VALUES (?, ?, ?, ?, 'staff', 'active')
                        ");
                        $stmt->execute([$fullName, $email, $hash, $phone]);

                        $message = "Staff member added successfully.";
                        $messageType = "success";
                    }
                } catch (PDOException $e) {
                    $message = "Error creating staff account: " . $e->getMessage();
                    $messageType = "danger";
                }
            }
        }

        // UPDATE STAFF MEMBER
        elseif ($action === "update_staff") {
            $userId = filter_var($_POST["user_id"] ?? "", FILTER_VALIDATE_INT);
            $fullName = trim($_POST["full_name"] ?? "");
            $email = trim($_POST["email"] ?? "");
            $phone = trim($_POST["phone"] ?? "");
            $status = $_POST["account_status"] ?? "active";
            $newPassword = $_POST["new_password"] ?? "";

            if (!$userId || $fullName === "" || $email === "") {
                $message = "Invalid staff details.";
                $messageType = "danger";
            } elseif (nameContainsNumbers($fullName)) {
                $message = "Staff names cannot contain numbers.";
                $messageType = "danger";
            } elseif (!isValidMobileNumber($phone)) {
                $message = "Enter an 11-digit mobile number using numbers only, or leave it blank.";
                $messageType = "danger";
            } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $message = "Please enter a valid email address.";
                $messageType = "danger";
            } else {
                try {
                    // Check email uniqueness
                    $check = $pdo->prepare("SELECT user_id FROM users WHERE email = ? AND user_id != ?");
                    $check->execute([$email, $userId]);
                    if ($check->fetch()) {
                        $message = "That email is already in use by another user.";
                        $messageType = "danger";
                    } else {
                        if (!empty($newPassword)) {
                            if (!isStrongPassword($newPassword)) {
                                throw new Exception("New password must be at least 8 characters and include an uppercase letter, a number, and a special character.");
                            }
                            $hash = password_hash($newPassword, PASSWORD_DEFAULT);
                            $stmt = $pdo->prepare("
                                UPDATE users 
                                SET full_name = ?, email = ?, phone = ?, account_status = ?, password = ?
                                WHERE user_id = ? AND role = 'staff'
                            ");
                            $stmt->execute([$fullName, $email, $phone, $status, $hash, $userId]);
                        } else {
                            $stmt = $pdo->prepare("
                                UPDATE users 
                                SET full_name = ?, email = ?, phone = ?, account_status = ?
                                WHERE user_id = ? AND role = 'staff'
                            ");
                            $stmt->execute([$fullName, $email, $phone, $status, $userId]);
                        }

                        $message = "Staff member updated successfully.";
                        $messageType = "success";
                    }
                } catch (Exception $e) {
                    $message = "Error updating staff: " . $e->getMessage();
                    $messageType = "danger";
                }
            }
        }

        // TOGGLE STATUS
        elseif ($action === "toggle_status") {
            $userId = filter_var($_POST["user_id"] ?? "", FILTER_VALIDATE_INT);
            $newStatus = ($_POST["status"] === "active") ? "inactive" : "active";

            if ($userId) {
                $stmt = $pdo->prepare("UPDATE users SET account_status = ? WHERE user_id = ? AND role = 'staff'");
                $stmt->execute([$newStatus, $userId]);
                $message = "Staff account status changed to " . ucfirst($newStatus) . ".";
                $messageType = "success";
            }
        }
    }
}

// Search and filter
$search = trim($_GET["search"] ?? "");
$statusFilter = trim($_GET["status"] ?? "");

$sql = "SELECT user_id, full_name, email, phone, account_status, created_at FROM users WHERE role = 'staff'";
$params = [];

if ($search !== "") {
    $sql .= " AND (full_name LIKE ? OR email LIKE ? OR phone LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}

if ($statusFilter !== "") {
    $sql .= " AND account_status = ?";
    $params[] = $statusFilter;
}

$sql .= " ORDER BY created_at DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$staffList = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Counts
$totalStaff = count($staffList);
$activeStaff = 0;
foreach ($staffList as $s) {
    if ($s["account_status"] === "active") $activeStaff++;
}

// Edit specific staff
$editStaff = null;
if (isset($_GET["edit"])) {
    $editId = filter_var($_GET["edit"], FILTER_VALIDATE_INT);
    if ($editId) {
        $sStmt = $pdo->prepare("SELECT * FROM users WHERE user_id = ? AND role = 'staff'");
        $sStmt->execute([$editId]);
        $editStaff = $sStmt->fetch(PDO::FETCH_ASSOC);
    }
}

$pageTitle = "Staff Management";
include "../includes/admin_header.php";
?>

<div class="container-fluid py-3">

    <div class="admin-page-header d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <span class="dashboard-eyebrow">TEAM &amp; ACCESS</span>
            <h2 class="font-serif mb-1">Staff Accounts</h2>
            <p class="text-muted mb-0 small">Create and oversee restaurant staff members and their permissions.</p>
        </div>
        <button class="btn btn-primary" data-bs-toggle="collapse" data-bs-target="#addStaffCollapse">
            <i class="bi bi-plus-lg"></i> Add Staff Member
        </button>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= e($messageType) ?> alert-dismissible fade show" role="alert">
            <?= e($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <!-- ADD STAFF COLLAPSIBLE FORM -->
    <div class="collapse mb-4" id="addStaffCollapse">
        <div class="card shadow-sm border-0">
            <div class="card-header bg-white py-3">
                <h5 class="mb-0 font-serif">Register New Staff Member</h5>
            </div>
            <div class="card-body p-4">
                <form method="POST" action="staff.php">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="add_staff">

                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Full Name *</label>
                            <input type="text" name="full_name" class="form-control" placeholder="e.g. Maria Santos" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Email Address *</label>
                            <input type="email" name="email" class="form-control" placeholder="e.g. maria@bellavista.com" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Phone Number</label>
                            <input type="text" name="phone" class="form-control" placeholder="e.g. 09171234567">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Password * (Min 8 characters)</label>
                            <input type="password" name="password" class="form-control" minlength="8" pattern="(?=.*[A-Z])(?=.*[0-9])(?=.*[^A-Za-z0-9\s]).{8,}" title="At least 8 characters, including an uppercase letter, a number, and a special character." required>
                            <small class="text-muted">At least 8 characters, with 1 uppercase letter, 1 number, and 1 special character.</small>
                        </div>
                        <div class="col-12 mt-3">
                            <button type="submit" class="btn btn-primary px-4">Create Staff Account</button>
                            <button type="button" class="btn btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#addStaffCollapse">Cancel</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- EDIT STAFF FORM -->
    <?php if ($editStaff): ?>
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                <h5 class="mb-0 font-serif">Edit Staff: <?= e($editStaff["full_name"]) ?></h5>
                <a href="staff.php" class="btn-close"></a>
            </div>
            <div class="card-body p-4">
                <form method="POST" action="staff.php">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="update_staff">
                    <input type="hidden" name="user_id" value="<?= (int)$editStaff["user_id"] ?>">

                    <div class="row g-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Full Name *</label>
                            <input type="text" name="full_name" class="form-control" value="<?= e($editStaff["full_name"]) ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Email *</label>
                            <input type="email" name="email" class="form-control" value="<?= e($editStaff["email"]) ?>" required>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Phone Number</label>
                            <input type="text" name="phone" class="form-control" value="<?= e($editStaff["phone"] ?? "") ?>" placeholder="09171234567">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Account Status</label>
                            <select name="account_status" class="form-select">
                                <option value="active" <?= $editStaff["account_status"] === "active" ? "selected" : "" ?>>Active</option>
                                <option value="inactive" <?= $editStaff["account_status"] === "inactive" ? "selected" : "" ?>>Inactive</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Change Password (leave blank to keep current)</label>
                            <input type="password" name="new_password" class="form-control" minlength="8" pattern="(?=.*[A-Z])(?=.*[0-9])(?=.*[^A-Za-z0-9\s]).{8,}" title="At least 8 characters, including an uppercase letter, a number, and a special character." placeholder="Leave blank to keep current">
                            <small class="text-muted">If changing it: at least 8 characters, with 1 uppercase letter, 1 number, and 1 special character.</small>
                        </div>
                        <div class="col-12 mt-3 pt-2 border-top d-flex gap-2">
                            <button type="submit" class="btn btn-success px-4">Save Changes</button>
                            <a href="staff.php" class="btn btn-secondary">Cancel</a>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    <?php endif; ?>

    <!-- STATS -->
    <div class="row g-3 mb-4">
        <div class="col-md-6">
            <div class="card p-3 shadow-sm border-0">
                <small class="text-muted text-uppercase fw-semibold">Total Staff Accounts</small>
                <h3 class="mt-2 mb-0"><?= $totalStaff ?></h3>
            </div>
        </div>
        <div class="col-md-6">
            <div class="card p-3 shadow-sm border-0 border-start border-success border-4">
                <small class="text-muted text-uppercase fw-semibold">Active Staff</small>
                <h3 class="mt-2 mb-0 text-success"><?= $activeStaff ?></h3>
            </div>
        </div>
    </div>

    <!-- FILTER & SEARCH -->
    <div class="card shadow-sm border-0 mb-4 admin-control-panel">
        <div class="card-body p-3">
            <form method="GET" action="staff.php" class="row g-2 align-items-center">
                <div class="col-md-6">
                    <input type="text" name="search" class="form-control" placeholder="Search staff name, email, or phone..." value="<?= e($search) ?>">
                </div>
                <div class="col-md-3">
                    <select name="status" class="form-select">
                        <option value="">All Statuses</option>
                        <option value="active" <?= $statusFilter === "active" ? "selected" : "" ?>>Active</option>
                        <option value="inactive" <?= $statusFilter === "inactive" ? "selected" : "" ?>>Inactive</option>
                    </select>
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary flex-grow-1"><i class="bi bi-funnel"></i> Filter</button>
                    <a href="staff.php" class="btn btn-outline-secondary flex-shrink-0">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <!-- STAFF HEADER -->
    <div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
        <div>
            <h5 class="mb-0 font-serif">Staff Members (<?= count($staffList) ?>)</h5>
            <small class="text-muted">Manage staff profiles, credentials, and account access</small>
        </div>
    </div>

    <!-- STAFF CARD GRID -->
    <div class="row g-3">
        <?php if (count($staffList) > 0): ?>
            <?php foreach ($staffList as $st): ?>
                <?php
                $isActive = ($st["account_status"] === "active");
                $nameParts = preg_split('/\s+/', trim((string)$st["full_name"]));
                $initials = strtoupper(substr($nameParts[0] ?? 'S', 0, 1) . substr($nameParts[1] ?? '', 0, 1));
                ?>
                <div class="col-md-6 col-xxl-4">
                    <div class="reservation-interactive-card h-100 d-flex flex-column overflow-hidden">
                        <div class="reservation-card-bar <?= $isActive ? 'bg-success' : 'bg-secondary' ?>"></div>
                        <div class="p-3 p-lg-4 d-flex flex-column flex-grow-1">
                            <!-- Card Header -->
                            <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                                <div class="d-flex align-items-center gap-3 min-w-0">
                                    <div class="stat-icon-wrap stat-bg-green fw-bold font-serif" style="width: 44px; height: 44px; font-size: 16px;">
                                        <?= e($initials) ?>
                                    </div>
                                    <div class="min-w-0">
                                        <h6 class="fw-bold text-dark mb-0 text-truncate"><?= e($st["full_name"]) ?></h6>
                                        <small class="text-muted">Staff #<?= (int)$st["user_id"] ?></small>
                                    </div>
                                </div>
                                <span class="status-pill <?= $isActive ? 'status-confirmed' : 'status-cancelled' ?> flex-shrink-0">
                                    <?= $isActive ? 'Active' : 'Inactive' ?>
                                </span>
                            </div>

                            <!-- Staff Details Strip -->
                            <div class="p-3 rounded-3 mb-3 small" style="background: #F8F5F0; border: 1px solid var(--border);">
                                <div class="d-flex justify-content-between align-items-center mb-2 gap-2">
                                    <span class="text-muted"><i class="bi bi-envelope me-1"></i>Email</span>
                                    <strong class="text-dark text-truncate"><?= e($st["email"]) ?></strong>
                                </div>
                                <div class="d-flex justify-content-between align-items-center mb-2 gap-2">
                                    <span class="text-muted"><i class="bi bi-telephone me-1"></i>Phone</span>
                                    <strong class="text-dark"><?= e($st["phone"] ?: '—') ?></strong>
                                </div>
                                <div class="d-flex justify-content-between align-items-center gap-2">
                                    <span class="text-muted"><i class="bi bi-calendar3 me-1"></i>Joined</span>
                                    <strong class="text-dark"><?= date("M d, Y", strtotime($st["created_at"])) ?></strong>
                                </div>
                            </div>

                            <!-- Footer Actions -->
                            <div class="mt-auto pt-3 border-top d-flex justify-content-between align-items-center gap-2">
                                <a href="staff.php?edit=<?= (int)$st["user_id"] ?>" class="btn btn-sm btn-outline-secondary">
                                    <i class="bi bi-pencil"></i> Edit
                                </a>
                                <form method="POST" action="staff.php" class="m-0" data-confirm="Toggle status for this staff member?" data-confirm-title="Update staff status?" data-confirm-text="Confirm" data-confirm-variant="primary">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="action" value="toggle_status">
                                    <input type="hidden" name="user_id" value="<?= (int)$st["user_id"] ?>">
                                    <input type="hidden" name="status" value="<?= e($st["account_status"]) ?>">
                                    <button type="submit" class="btn btn-sm <?= $isActive ? 'btn-outline-secondary' : 'btn-primary' ?>">
                                        <i class="bi bi-<?= $isActive ? 'person-dash' : 'person-check' ?>"></i>
                                        <?= $isActive ? 'Deactivate' : 'Activate' ?>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="col-12">
                <div class="card p-5 text-center text-muted border-0 shadow-sm">
                    <i class="bi bi-person-badge fs-1 mb-2"></i>
                    <h6>No staff members found matching your filters.</h6>
                </div>
            </div>
        <?php endif; ?>
    </div>

</div>

</div> <!-- main-content end -->
</div> <!-- admin-layout end -->

</body>
</html>

