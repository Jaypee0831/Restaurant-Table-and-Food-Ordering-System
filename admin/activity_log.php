<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");
ensureUniqueFeaturesSchema($pdo);

$entityFilter = trim($_GET["entity"] ?? "");
$search = trim($_GET["search"] ?? "");

$sql = "SELECT * FROM audit_logs WHERE 1=1";
$params = [];

if ($entityFilter !== "" && in_array($entityFilter, ["reservation", "order", "payment", "table"], true)) {
    $sql .= " AND entity_type = ?";
    $params[] = $entityFilter;
}
if ($search !== "") {
    $sql .= " AND (user_name LIKE ? OR action_type LIKE ? OR details LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
}
$sql .= " ORDER BY created_at DESC, log_id DESC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$logs = $stmt->fetchAll(PDO::FETCH_ASSOC);

$pageTitle = "Activity Log";
include "../includes/admin_header.php";
?>

<div class="container-fluid py-3">

    <div class="admin-page-header d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <span class="dashboard-eyebrow">ACCOUNTABILITY &amp; SHIFT OPS</span>
            <h2 class="font-serif mb-1">Activity &amp; Audit Log</h2>
            <p class="text-muted mb-0 small">Track reservation confirmations, table updates, order status changes, and payment refunds.</p>
        </div>
        <span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-semibold">
            <?= count($logs) ?> Recent Events
        </span>
    </div>

    <div class="card shadow-sm border-0 mb-4 admin-control-panel">
        <div class="card-body p-3">
            <form method="GET" action="activity_log.php" class="row g-2 align-items-center">
                <div class="col-md-6">
                    <input type="text" name="search" class="form-control" placeholder="Search staff/admin name, action, or details..." value="<?= e($search) ?>">
                </div>
                <div class="col-md-3">
                    <select name="entity" class="form-select">
                        <option value="">All Categories</option>
                        <option value="reservation" <?= $entityFilter === "reservation" ? "selected" : "" ?>>Reservations</option>
                        <option value="order" <?= $entityFilter === "order" ? "selected" : "" ?>>Orders</option>
                        <option value="payment" <?= $entityFilter === "payment" ? "selected" : "" ?>>Payments &amp; Refunds</option>
                        <option value="table" <?= $entityFilter === "table" ? "selected" : "" ?>>Tables</option>
                    </select>
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary flex-grow-1"><i class="bi bi-funnel"></i> Filter</button>
                    <a href="activity_log.php" class="btn btn-outline-secondary flex-shrink-0">Reset</a>
                </div>
            </form>
        </div>
    </div>

    <div class="card shadow-sm border-0">
        <div class="card-header bg-white py-3">
            <h5 class="mb-0 font-serif">Audit Trail</h5>
        </div>
        <div class="table-responsive">
            <table class="table admin-table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th>Timestamp</th>
                        <th>Actor</th>
                        <th>Role</th>
                        <th>Action</th>
                        <th>Target</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($logs) > 0): ?>
                        <?php foreach ($logs as $log): ?>
                            <tr>
                                <td class="text-nowrap small text-muted"><?= date("M d, Y · g:i A", strtotime($log["created_at"])) ?></td>
                                <td class="fw-semibold"><?= e($log["user_name"]) ?></td>
                                <td><span class="badge bg-light text-dark border text-uppercase" style="font-size: 10px;"><?= e($log["user_role"]) ?></span></td>
                                <td><span class="status-pill"><?= e(ucwords(str_replace("_", " ", $log["action_type"]))) ?></span></td>
                                <td class="text-nowrap small fw-semibold"><?= e(ucfirst($log["entity_type"])) ?><?= $log["entity_id"] ? " #" . (int)$log["entity_id"] : "" ?></td>
                                <td class="small text-muted"><?= e($log["details"] ?: "—") ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="6" class="text-center text-muted py-5">No audit activity recorded yet.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

</div>
</div>
</body>
</html>
