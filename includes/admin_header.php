
<?php
require_once __DIR__ . "/functions.php";
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#26372e">

    <title><?= isset($pageTitle) ? e($pageTitle) . ' - Bella Vista Admin' : 'Admin Dashboard - Bella Vista' ?></title>

    <!-- Bootstrap CSS -->
    <link
        href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css"
        rel="stylesheet"
    >
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@400;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

    <!-- Admin CSS -->
    <link
        rel="stylesheet"
        href="/Restaurant%20Management%20%26%20Table%20Reservation/assets/css/admin.css?v=<?= @filemtime(__DIR__ . '/../assets/css/admin.css') ?: 7 ?>"
    >

    <!-- Bootstrap JavaScript (Required for Modals) -->
    <script
        src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
        defer
    ></script>
    <script
        src="/Restaurant%20Management%20%26%20Table%20Reservation/assets/js/script.js?v=<?= @filemtime(__DIR__ . '/../assets/js/script.js') ?: 1 ?>"
        defer
    ></script>

</head>
<body class="admin-app">
<script>
if (window.self !== window.top) {
    window.top.location.href = window.location.href;
}
</script>
<div class="admin-layout <?= ($pageTitle ?? '') === 'Dashboard' ? 'admin-dashboard-layout' : '' ?>">

    <!-- SIDEBAR -->
    <?php include __DIR__ . "/sidebar.php"; ?>

    <!-- MAIN CONTENT -->
    <div class="main-content">

        <!-- TOPBAR -->
        <header class="topbar" aria-label="Admin page header">
            <div class="topbar-heading">
                <span class="topbar-kicker">Bella Vista · Admin</span>
                <h4 class="mb-0"><?= isset($pageTitle) ? e($pageTitle) : 'Admin Dashboard' ?></h4>
            </div>

            <?php
            $unreadNotificationCount = 0;
            if (isset($pdo)) {
                try {
                    $unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
                    $unreadStmt->execute([(int)($_SESSION["user_id"] ?? 0)]);
                    $unreadNotificationCount = (int)$unreadStmt->fetchColumn();
                } catch (Throwable $e) { $unreadNotificationCount = 0; }
            }
            ?>
            <div class="topbar-actions">
                <a href="/Restaurant%20Management%20%26%20Table%20Reservation/notifications.php" class="btn btn-outline-secondary btn-sm">
                    <i class="bi bi-bell"></i> Notifications<?php if ($unreadNotificationCount): ?> <span class="badge bg-danger"><?= $unreadNotificationCount ?></span><?php endif; ?>
                </a>
            </div>
        </header>

        <!-- PAGE CONTENT CONTINUES HERE -->
