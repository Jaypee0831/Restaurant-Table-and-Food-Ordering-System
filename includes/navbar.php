<?php
$currentPage = basename($_SERVER['PHP_SELF']);
$base = "/Restaurant%20Management%20%26%20Table%20Reservation";
$userLoggedIn = isLoggedIn();
$notificationLinkLabel = "Notifications";

$menuUrl = $userLoggedIn ? "$base/customer/menu.php" : "$base/auth/register.php?msg=account_required&redirect=menu";
$resUrl = $userLoggedIn ? "$base/customer/reservation.php" : "$base/auth/register.php?msg=account_required&redirect=reservation";
$bagUrl = $userLoggedIn ? "$base/customer/menu.php#orderBagSection" : "$base/auth/register.php?msg=account_required&redirect=menu";
$accUrl = $userLoggedIn ? "$base/customer/dashboard.php" : "$base/auth/login.php";
$isMenuPage = $currentPage === 'menu.php';
$isReservationPage = $currentPage === 'reservation.php';
$isAboutPage = $currentPage === 'about.php';
$isAccountPage = in_array($currentPage, ['dashboard.php', 'my_orders.php', 'my_reservations.php'], true);
$bagCountValue = (int)($bagCount ?? 0);
$unreadNotificationCount = 0;
if ($userLoggedIn && isset($pdo)) {
    try {
        $unreadStmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0");
        $unreadStmt->execute([(int)$_SESSION["user_id"]]);
        $unreadNotificationCount = (int)$unreadStmt->fetchColumn();
    } catch (Throwable $e) {
        $unreadNotificationCount = 0;
    }
}
?>
<nav class="bella-navbar" aria-label="Main navigation">
    <div class="container bella-navbar-inner d-flex justify-content-between align-items-center">
        <a href="<?= $base ?>/index.php" class="bella-brand" aria-label="Bella Vista Dining home">
            <svg class="bella-brand-logo" viewBox="0 0 100 100" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <circle cx="50" cy="22" r="8" fill="none" stroke="currentColor"/>
                <path d="M10 80 L35 42 L60 75 L80 50 L95 80 Z" fill="none" stroke="currentColor"/>
                <path d="M25 78 L50 48 L75 78" fill="none" stroke="currentColor"/>
            </svg>
            <span class="bella-brand-text">
                <span class="bella-brand-title">Bella Vista</span>
                <span class="bella-brand-sub">Dining</span>
            </span>
        </a>

        <ul class="bella-nav-links d-none d-lg-flex" aria-label="Site pages">
            <li><a href="<?= $base ?>/index.php" <?= $currentPage === 'index.php' ? 'class="active" aria-current="page"' : '' ?>>Home</a></li>
            <li><a href="<?= $base ?>/about.php" <?= $isAboutPage ? 'class="active" aria-current="page"' : '' ?>>Our Story</a></li>
            <li><a href="<?= $menuUrl ?>" <?= $isMenuPage ? 'class="active" aria-current="page"' : '' ?>>Menu</a></li>
            <li><a href="<?= $resUrl ?>" <?= $isReservationPage ? 'class="active" aria-current="page"' : '' ?>>Reservations</a></li>
            <li><a href="<?= $accUrl ?>" <?= $isAccountPage ? 'class="active" aria-current="page"' : '' ?>><?= $userLoggedIn ? 'My Account' : 'Sign In' ?></a></li>
            <?php if ($userLoggedIn): ?><li><a href="<?= $base ?>/notifications.php" aria-label="<?= e($notificationLinkLabel) ?><?= $unreadNotificationCount ? ', ' . $unreadNotificationCount . ' unread' : '' ?>"><i class="bi bi-bell" aria-hidden="true"></i> <?= e($notificationLinkLabel) ?><?php if ($unreadNotificationCount): ?> <span class="badge bg-danger" aria-hidden="true"><?= $unreadNotificationCount ?></span><?php endif; ?></a></li><?php endif; ?>
            <li>
                <a href="<?= $bagUrl ?>" class="bella-bag-link" aria-label="Shopping bag, <?= $bagCountValue ?> item<?= $bagCountValue === 1 ? '' : 's' ?>">
                    <i class="bi bi-bag" aria-hidden="true"></i><span>Bag</span>
                    <span class="bag-badge" aria-hidden="true"><?= $bagCountValue ?></span>
                </a>
            </li>
        </ul>

        <div class="bella-navbar-actions">
            <a href="<?= $resUrl ?>" class="bella-nav-btn d-none d-sm-inline-flex">
                <span>Reserve a table</span><i class="bi bi-arrow-up-right" aria-hidden="true"></i>
            </a>
            <button id="mobileNavToggle" class="bella-mobile-toggle d-lg-none" type="button" data-bs-toggle="collapse" data-bs-target="#mobileNav" aria-controls="mobileNav" aria-expanded="false" aria-label="Toggle navigation menu">
                <i class="bi bi-list" aria-hidden="true"></i>
                <i class="bi bi-x-lg" aria-hidden="true"></i>
            </button>
        </div>
    </div>

    <div class="collapse d-lg-none bella-mobile-nav" id="mobileNav">
        <div class="container bella-mobile-nav-inner">
            <ul class="bella-mobile-links list-unstyled mb-0" aria-label="Site pages">
                <li><a href="<?= $base ?>/index.php" <?= $currentPage === 'index.php' ? 'class="active" aria-current="page"' : '' ?>><i class="bi bi-house-door" aria-hidden="true"></i>Home</a></li>
                <li><a href="<?= $base ?>/about.php" <?= $isAboutPage ? 'class="active" aria-current="page"' : '' ?>><i class="bi bi-book" aria-hidden="true"></i>Our Story</a></li>
                <li><a href="<?= $menuUrl ?>" <?= $isMenuPage ? 'class="active" aria-current="page"' : '' ?>><i class="bi bi-journal-richtext" aria-hidden="true"></i>Menu</a></li>
                <li><a href="<?= $resUrl ?>" <?= $isReservationPage ? 'class="active" aria-current="page"' : '' ?>><i class="bi bi-calendar2-check" aria-hidden="true"></i>Reservations</a></li>
                <li><a href="<?= $accUrl ?>" <?= $isAccountPage ? 'class="active" aria-current="page"' : '' ?>><i class="bi bi-person-circle" aria-hidden="true"></i><?= $userLoggedIn ? 'My Account' : 'Sign In' ?></a></li>
                <?php if ($userLoggedIn): ?><li><a href="<?= $base ?>/notifications.php" aria-label="<?= e($notificationLinkLabel) ?><?= $unreadNotificationCount ? ', ' . $unreadNotificationCount . ' unread' : '' ?>"><i class="bi bi-bell" aria-hidden="true"></i><?= e($notificationLinkLabel) ?><?php if ($unreadNotificationCount): ?> <span class="badge bg-danger" aria-hidden="true"><?= $unreadNotificationCount ?></span><?php endif; ?></a></li><?php endif; ?>
                <li><a href="<?= $bagUrl ?>"><i class="bi bi-bag" aria-hidden="true"></i>Bag <span class="bag-badge"><?= $bagCountValue ?></span></a></li>
            </ul>
            <a href="<?= $resUrl ?>" class="bella-mobile-reserve">
                <span>Reserve a table</span><i class="bi bi-arrow-right" aria-hidden="true"></i>
            </a>
        </div>
    </div>
</nav>
