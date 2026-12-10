<?php
$adminNav = [
    ['dashboard.php', 'Dashboard', 'bi-speedometer2'],
    ['menu.php', 'Menu Management', 'bi-egg-fried'],
    ['tables.php', 'Table Management', 'bi-grid-3x3'],
    ['reservations.php', 'Reservations', 'bi-calendar-check'],
    ['orders.php', 'Orders', 'bi-receipt'],
    ['customers.php', 'Customers', 'bi-people'],
    ['staff.php', 'Staff Accounts', 'bi-person-badge'],
    ['payments.php', 'Payments', 'bi-credit-card'],
    ['reports.php', 'Reports', 'bi-bar-chart-line'],
    ['activity_log.php', 'Activity Log', 'bi-clock-history'],
];
$activeAdminPage = basename($_SERVER['PHP_SELF']);
?>
<aside class="sidebar" aria-label="Admin workspace sidebar">
    <a class="sidebar-brand" href="/Restaurant%20Management%20%26%20Table%20Reservation/admin/dashboard.php" aria-label="Bella Vista admin dashboard">
        <span class="sidebar-brand-mark"><i class="bi bi-stars" aria-hidden="true"></i></span>
        <span><strong>Bella Vista</strong><small>ADMIN CONSOLE</small></span>
    </a>
    <div class="sidebar-section-label">RESTAURANT MANAGEMENT</div>
    <nav class="sidebar-nav" aria-label="Admin navigation">
        <?php foreach ($adminNav as [$file, $label, $icon]): ?>
            <a href="/Restaurant%20Management%20%26%20Table%20Reservation/admin/<?= e($file) ?>" class="<?= $activeAdminPage === $file ? 'active' : '' ?>" <?= $activeAdminPage === $file ? 'aria-current="page"' : '' ?>>
                <i class="bi <?= e($icon) ?>" aria-hidden="true"></i><span><?= e($label) ?></span>
            </a>
        <?php endforeach; ?>
        <form
            action="/Restaurant%20Management%20%26%20Table%20Reservation/auth/logout.php"
            method="POST"
            class="sidebar-logout-form"
            data-confirm="Are you sure you want to log out of the admin console?"
            data-confirm-title="Log out?"
            data-confirm-text="Log out"
            data-confirm-variant="danger"
        >
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <button type="submit" class="sidebar-logout-btn">
                <i class="bi bi-box-arrow-right" aria-hidden="true"></i><span>Logout</span>
            </button>
        </form>
    </nav>
</aside>
