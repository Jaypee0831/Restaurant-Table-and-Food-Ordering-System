<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("customer");
ensureUniqueFeaturesSchema($pdo);

$pageTitle = "My Account";
$userId    = (int)$_SESSION["user_id"];
$fullName  = $_SESSION["full_name"] ?? "Valued Guest";
$firstName = explode(" ", trim($fullName))[0];
$email     = $_SESSION["email"] ?? "";

// 1. Next upcoming reservation
$resStmt = $pdo->prepare("
    SELECT r.*, t.table_number, t.capacity
    FROM reservations r
    LEFT JOIN restaurant_tables t ON r.table_id = t.table_id
    WHERE r.customer_id = ?
      AND r.reservation_status IN ('pending','confirmed')
      AND DATE_ADD(r.reservation_datetime, INTERVAL r.duration_minutes MINUTE) >= NOW()
    ORDER BY r.reservation_datetime ASC
    LIMIT 1
");
$resStmt->execute([$userId]);
$nextVisit = $resStmt->fetch(PDO::FETCH_ASSOC);

// 2. Latest order
$orderStmt = $pdo->prepare("SELECT * FROM orders WHERE customer_id = ? ORDER BY order_date DESC LIMIT 1");
$orderStmt->execute([$userId]);
$activeOrder = $orderStmt->fetch(PDO::FETCH_ASSOC);

// 3. Single aggregated summary query
$summaryStmt = $pdo->prepare("
    SELECT
        (SELECT COUNT(*) FROM orders WHERE customer_id = ?) AS total_orders,
        (SELECT COUNT(*) FROM reservations WHERE customer_id = ?) AS total_res,
        (SELECT COALESCE(SUM(total_amount + COALESCE(reservation_credit, 0)), 0) FROM orders WHERE customer_id = ? AND order_status <> 'cancelled') AS total_spend,
        (SELECT COUNT(*) FROM customer_favorites cf INNER JOIN menu_items m ON m.food_id = cf.food_id WHERE cf.user_id = ? AND m.availability = 1) AS total_favs
");
$summaryStmt->execute([$userId, $userId, $userId, $userId]);
$summary     = $summaryStmt->fetch(PDO::FETCH_ASSOC) ?: [];
$totalOrders = (int)($summary["total_orders"] ?? 0);
$totalRes    = (int)($summary["total_res"] ?? 0);
$totalSpend  = (float)($summary["total_spend"] ?? 0);
$totalFavs   = (int)($summary["total_favs"] ?? 0);

// 4. Past orders (recent 5)
$histStmt = $pdo->prepare("
    SELECT o.*, GROUP_CONCAT(CONCAT(oi.quantity,'x ',m.food_name) SEPARATOR ', ') AS item_names
    FROM orders o
    LEFT JOIN order_items oi ON o.order_id = oi.order_id
    LEFT JOIN menu_items m   ON oi.food_id  = m.food_id
    WHERE o.customer_id = ?
    GROUP BY o.order_id
    ORDER BY o.order_date DESC
    LIMIT 5
");
$histStmt->execute([$userId]);
$pastOrders = $histStmt->fetchAll(PDO::FETCH_ASSOC);

// 5. Saved favorite dishes (up to 4)
$favStmt = $pdo->prepare("
    SELECT m.food_id, m.food_name, m.price, m.image, c.category_name
    FROM customer_favorites cf
    INNER JOIN menu_items m ON m.food_id = cf.food_id
    LEFT JOIN food_categories c ON c.category_id = m.category_id
    WHERE cf.user_id = ? AND m.availability = 1
    ORDER BY cf.created_at DESC
    LIMIT 4
");
$favStmt->execute([$userId]);
$favoriteDishes = $favStmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
?>

<!-- HERO -->
<div class="page-hero-banner py-4">
    <div class="container">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <span class="hero-subtitle-tag">YOUR PERSONAL CORNER</span>
                <h1 class="page-hero-title mb-1">Welcome back, <?= e($firstName) ?>.</h1>
                <p class="page-hero-desc mb-0">Your tables, orders, and favourite moments — all in one place.</p>
            </div>
            <a href="reservation.php" class="btn btn-bella-primary rounded-pill px-4">
                <i class="bi bi-calendar-plus"></i> Book a Table
            </a>
        </div>
    </div>
</div>

<div class="container py-4 pb-5">

    <?php if (isset($_GET["placed"])): ?>
        <div class="alert alert-success alert-dismissible fade show mb-4" role="alert">
            <i class="bi bi-check-circle-fill me-2"></i> Your order has been placed and sent to our kitchen.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php elseif (isset($_GET["booking_confirmed"])): ?>
        <div class="alert alert-success alert-dismissible fade show mb-4" role="alert">
            <i class="bi bi-calendar-check-fill me-2"></i> Your reservation request is in. We'll confirm it shortly.
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <div class="row g-4">

        <!-- SIDEBAR -->
        <div class="col-lg-3">
            <div class="acc-sidebar acc-sidebar-sticky">
                <div class="acc-sidebar-user">
                    <div class="acc-sidebar-user-name"><?= e($fullName) ?></div>
                    <div class="acc-sidebar-user-role">Customer</div>
                </div>

                <div class="acc-sidebar-title">My Account</div>

                <a href="dashboard.php"       class="acc-sidebar-link active"><i class="bi bi-grid-1x2"></i> Overview</a>
                <a href="my_reservations.php" class="acc-sidebar-link"><i class="bi bi-calendar3"></i> My Reservations</a>
                <a href="my_orders.php"       class="acc-sidebar-link"><i class="bi bi-bag"></i> My Orders</a>
                <a href="menu.php?favorites=1" class="acc-sidebar-link"><i class="bi bi-heart"></i> Favorites<?php if ($totalFavs > 0): ?> <span class="badge bg-light text-dark rounded-pill ms-1"><?= $totalFavs ?></span><?php endif; ?></a>
                <a href="menu.php"            class="acc-sidebar-link"><i class="bi bi-fork-knife"></i> Browse Menu</a>
                <a href="profile.php"         class="acc-sidebar-link"><i class="bi bi-person-circle"></i> Profile</a>

                <div class="mt-4 pt-3 border-top" style="border-color:rgba(255,255,255,.12)!important;">
                    <form action="../auth/logout.php" method="POST"
                          class="acc-sidebar-logout-form"
                          data-confirm="Are you sure you want to log out of your account?"
                          data-confirm-title="Log out?"
                          data-confirm-text="Log Out"
                          data-confirm-variant="danger">
                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                        <button type="submit" class="acc-sidebar-logout">
                            <i class="bi bi-box-arrow-right"></i><span>Log Out</span>
                        </button>
                    </form>
                </div>
            </div>
        </div>

        <!-- MAIN CONTENT -->
        <div class="col-lg-9">

            <!-- Quick Stats -->
            <div class="row g-3 mb-4">
                <div class="col-sm-4">
                    <div class="quick-stat-card">
                        <div class="quick-stat-icon"><i class="bi bi-bag-check"></i></div>
                        <div>
                            <div class="quick-stat-label">Total Orders</div>
                            <div class="quick-stat-val"><?= $totalOrders ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-4">
                    <div class="quick-stat-card">
                        <div class="quick-stat-icon" style="background:#EEF4F1;color:var(--primary-dark)"><i class="bi bi-calendar-check"></i></div>
                        <div>
                            <div class="quick-stat-label">Reservations</div>
                            <div class="quick-stat-val"><?= $totalRes ?></div>
                        </div>
                    </div>
                </div>
                <div class="col-sm-4">
                    <div class="quick-stat-card">
                        <div class="quick-stat-icon" style="background:#FEF9ED;color:#A68A4E"><i class="bi bi-wallet2"></i></div>
                        <div>
                            <div class="quick-stat-label">Total Spent</div>
                            <div class="quick-stat-val" style="font-size:19px;">₱<?= number_format($totalSpend, 0) ?></div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Two-Column: Next Visit + Active Order -->
            <div class="row g-3 mb-4">

                <!-- Next Visit Card -->
                <div class="col-md-7">
                    <div class="bella-card h-100">
                        <div class="bella-card-header">
                            <span class="info-label mb-0">Your Next Visit</span>
                            <?php if ($nextVisit): ?>
                                <span class="status-pill sp-<?= $nextVisit["reservation_status"] ?>">
                                    <i class="bi bi-calendar3"></i>
                                    <?= ucfirst(e($nextVisit["reservation_status"])) ?>
                                </span>
                            <?php endif; ?>
                        </div>
                        <div class="bella-card-body">
                            <?php if ($nextVisit): ?>
                                <h2 class="font-serif mb-2" style="font-size:1.6rem;">
                                    A table for <?= (int)$nextVisit["number_of_guests"] ?>.
                                </h2>
                                <div class="fw-semibold mb-1">
                                    <?= date("l, F d", strtotime($nextVisit["reservation_datetime"])) ?>
                                    &bull;
                                    <?= date("h:i A", strtotime($nextVisit["reservation_datetime"])) ?>
                                </div>
                                <p class="text-muted small mb-3">
                                    <?= !empty($nextVisit["table_number"]) ? "Table " . e($nextVisit["table_number"]) : "Main dining room" ?>
                                    &bull;
                                    Booking #RSV-<?= str_pad((string)$nextVisit["reservation_id"], 4, "0", STR_PAD_LEFT) ?>
                                </p>
                                <?php if (!empty($nextVisit["dietary_tags"])): ?>
                                    <div class="small text-danger fw-semibold mb-3">
                                        <i class="bi bi-heart-pulse me-1"></i>Dietary: <?= e($nextVisit["dietary_tags"]) ?>
                                    </div>
                                <?php endif; ?>
                                <div class="d-flex gap-2">
                                    <a href="my_reservations.php" class="btn btn-bella-primary btn-sm rounded-pill px-3">View Booking</a>
                                    <a href="menu.php?reservation_id=<?= (int)$nextVisit["reservation_id"] ?>" class="btn btn-bella-light btn-sm rounded-pill px-3">Pre-order Food</a>
                                </div>
                            <?php else: ?>
                                <h2 class="font-serif mb-2" style="font-size:1.5rem;">No upcoming visits.</h2>
                                <p class="text-muted small mb-4">Pick a date and time for your next table.</p>
                                <a href="reservation.php" class="btn btn-bella-primary btn-sm rounded-pill px-3">
                                    <i class="bi bi-calendar-plus me-1"></i>Reserve a Table
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Active Order Card -->
                <div class="col-md-5">
                    <div class="bella-card h-100" style="background:var(--tan-light);">
                        <div class="bella-card-header" style="border-color: rgba(0,0,0,.07);">
                            <span class="info-label mb-0">
                                <?= $activeOrder ? '#ORD-' . str_pad((string)$activeOrder["order_id"], 4, "0", STR_PAD_LEFT) : 'Latest Order' ?>
                            </span>
                        </div>
                        <div class="bella-card-body">
                            <?php if ($activeOrder):
                                $st = $activeOrder["order_status"];
                                $stepIdx = match($st) { 'pending','confirmed'=>1,'preparing'=>2,'ready','served'=>3,'completed'=>4, default=>0 };
                            ?>
                                <h3 class="font-serif mb-2" style="font-size:1.25rem;">Your latest order</h3>
                                <div class="small fw-semibold mb-1">
                                    <?php if ($st === 'pending'): ?>
                                        <span class="text-warning"><i class="bi bi-hourglass-split me-1"></i>Waiting for restaurant confirmation</span>
                                    <?php elseif (in_array($st, ['confirmed','preparing'])): ?>
                                        <span class="text-warning"><i class="bi bi-fire me-1"></i>In the kitchen</span>
                                    <?php elseif ($st === 'ready'): ?>
                                        <span class="text-success"><i class="bi bi-check-circle me-1"></i>Ready to serve</span>
                                    <?php else: ?>
                                        <span class="text-muted"><?= ucfirst(e($st)) ?></span>
                                    <?php endif; ?>
                                </div>
                                <p class="text-muted small mb-3">
                                    <?= ucfirst(str_replace('_',' ',$activeOrder["order_type"])) ?>
                                    &bull; ₱<?= number_format((float)$activeOrder["total_amount"] + (float)($activeOrder["reservation_credit"] ?? 0), 2) ?>
                                    <?php if ((float)($activeOrder["reservation_credit"] ?? 0) > 0): ?><span class="d-block text-success mt-1">Reservation credit applied: ₱<?= number_format((float)$activeOrder["reservation_credit"], 2) ?></span><?php endif; ?>
                                </p>

                                <!-- Mini progress -->
                                <div class="d-flex align-items-center gap-1 mb-3">
                                    <?php $psteps = ['Received','Preparing','Ready','Done'];
                                    foreach ($psteps as $i => $ps):
                                        $done = $stepIdx > $i; $cur = $stepIdx === $i + 1; ?>
                                        <div class="ohc-prog-dot <?= $done ? 'done' : ($cur ? 'current' : '') ?>" title="<?= $ps ?>" style="width:10px;height:10px;border-radius:50%;background:<?= $done ? 'var(--primary)' : ($cur ? '#fff' : 'var(--border-color)') ?>;border:2px solid <?= ($done||$cur) ? 'var(--primary)' : 'var(--border-color)' ?>;"></div>
                                        <?php if ($i < 3): ?><div style="flex:1;height:2px;background:<?= $stepIdx > $i+1 ? 'var(--primary)' : 'var(--border-color)' ?>;"></div><?php endif; ?>
                                    <?php endforeach; ?>
                                </div>

                                <div class="d-flex gap-2">
                                    <?php if (in_array($st, ['pending','confirmed','preparing','ready','served'])): ?>
                                        <a href="track_order.php?order_id=<?= (int)$activeOrder["order_id"] ?>" class="btn btn-bella-primary btn-sm rounded-pill px-3">
                                            <i class="bi bi-broadcast me-1"></i>Track
                                        </a>
                                    <?php endif; ?>
                                    <a href="my_orders.php" class="btn btn-bella-light btn-sm rounded-pill px-3">All Orders</a>
                                </div>
                            <?php else: ?>
                                <h3 class="font-serif mb-2" style="font-size:1.25rem;">Ready for something delicious?</h3>
                                <p class="text-muted small mb-4">Your active orders will appear here.</p>
                                <a href="menu.php" class="btn btn-bella-primary btn-sm rounded-pill px-3">Browse Menu &rarr;</a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Saved Favorites Card -->
            <?php if (count($favoriteDishes) > 0): ?>
            <div class="bella-card mb-4">
                <div class="bella-card-header">
                    <h3 class="font-serif mb-0" style="font-size:1.2rem;">Your Saved Favorites</h3>
                    <a href="menu.php?favorites=1" class="text-dark text-decoration-none small fw-semibold">See all (<?= $totalFavs ?>) &nearr;</a>
                </div>
                <div class="bella-card-body">
                    <div class="row g-3">
                        <?php foreach ($favoriteDishes as $fav): ?>
                        <div class="col-sm-6 col-md-3">
                            <div class="border rounded-4 p-2 h-100 d-flex flex-column bg-light">
                                <img src="<?= e(getFoodImageUrl($fav["image"] ?? null)) ?>" alt="<?= e($fav["food_name"]) ?>" class="rounded-3 w-100 mb-2" style="height: 88px; object-fit: cover;">
                                <div class="fw-bold small text-dark text-truncate" title="<?= e($fav["food_name"]) ?>"><?= e($fav["food_name"]) ?></div>
                                <div class="text-success small fw-semibold mb-2">&#8369;<?= number_format((float)$fav["price"], 2) ?></div>
                                <form method="POST" action="cart.php" class="mt-auto">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="action" value="add">
                                    <input type="hidden" name="food_id" value="<?= (int)$fav["food_id"] ?>">
                                    <input type="hidden" name="quantity" value="1">
                                    <button type="submit" class="btn btn-bella-primary btn-sm rounded-pill w-100">
                                        <i class="bi bi-bag-plus me-1"></i>Add
                                    </button>
                                </form>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <!-- Past Orders Card -->
            <div class="bella-card">
                <div class="bella-card-header">
                    <h3 class="font-serif mb-0" style="font-size:1.2rem;">Worth coming back for</h3>
                    <a href="my_orders.php" class="text-dark text-decoration-none small fw-semibold">View all &nearr;</a>
                </div>

                <?php if (count($pastOrders) > 0): ?>
                <div class="bella-card-body p-0">
                    <?php foreach ($pastOrders as $i => $pOrder):
                        $st2 = $pOrder["order_status"];
                        $stCls2 = match(true) {
                            in_array($st2,['confirmed','preparing']) => 'sp-preparing',
                            in_array($st2,['ready','completed','served']) => 'sp-completed',
                            $st2 === 'cancelled' => 'sp-cancelled',
                            default => ''
                        };
                    ?>
                    <div class="d-flex flex-wrap align-items-center gap-3 px-4 py-3 <?= $i < count($pastOrders)-1 ? 'border-bottom' : '' ?>">
                        <div class="flex-shrink-0 text-center" style="min-width:70px;">
                            <div class="fw-bold text-dark small">#ORD-<?= str_pad((string)$pOrder["order_id"], 4, "0", STR_PAD_LEFT) ?></div>
                            <div class="text-muted" style="font-size:11px;"><?= date("M d, Y", strtotime($pOrder["order_date"])) ?></div>
                        </div>
                        <div class="flex-grow-1 small text-muted text-truncate" style="min-width: 140px; max-width:280px;">
                            <?= e($pOrder["item_names"] ?: "Filipino specialties") ?>
                        </div>
                        <div class="fw-bold text-dark text-nowrap ms-auto" style="min-width:70px;text-align:right;">
                            ₱<?= number_format((float)$pOrder["total_amount"] + (float)($pOrder["reservation_credit"] ?? 0), 2) ?>
                        </div>
                        <div class="d-flex align-items-center gap-2">
                            <?php if (in_array($st2,['completed','served'])): ?>
                                <a href="receipt.php?order_id=<?= (int)$pOrder["order_id"] ?>" class="btn btn-bella-light btn-sm rounded-pill px-3">
                                    <i class="bi bi-receipt me-1"></i>Receipt
                                </a>
                            <?php else: ?>
                                <span class="status-pill <?= $stCls2 ?>" style="font-size:11px;"><?= ucfirst(e($st2)) ?></span>
                            <?php endif; ?>
                            <form method="POST" action="cart.php" class="d-inline">
                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                <input type="hidden" name="action" value="reorder">
                                <input type="hidden" name="order_id" value="<?= (int)$pOrder["order_id"] ?>">
                                <button type="submit" class="btn btn-bella-primary btn-sm rounded-pill px-3" title="Order Again">
                                    <i class="bi bi-arrow-repeat"></i>
                                </button>
                            </form>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php else: ?>
                <div class="bella-card-body text-center py-5">
                    <i class="bi bi-bag text-muted" style="font-size:2.2rem;display:block;margin-bottom:.75rem;"></i>
                    <p class="text-muted mb-3">No past orders yet. Discover what we have to offer.</p>
                    <a href="menu.php" class="btn btn-bella-primary btn-sm rounded-pill px-4">Explore Menu</a>
                </div>
                <?php endif; ?>
            </div>

        </div><!-- /col-lg-9 -->
    </div><!-- /row -->
</div>

<?php include "../includes/footer.php"; ?>
