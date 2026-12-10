<?php
require_once "includes/functions.php";

$base = "/Restaurant%20Management%20%26%20Table%20Reservation";

// Redirect admins and staff to their dedicated consoles
if (isLoggedIn()) {
    if ($_SESSION["role"] === "admin") {
        header("Location: $base/admin/dashboard.php");
        exit;
    } elseif ($_SESSION["role"] === "staff") {
        header("Location: $base/staff/dashboard.php");
        exit;
    }
}

$userLoggedIn = isLoggedIn();

// Target action URLs based on authentication
$reserveAction = $userLoggedIn ? "$base/customer/reservation.php" : "$base/auth/register.php?msg=account_required&redirect=reservation";
$orderAction = $userLoggedIn ? "$base/customer/menu.php" : "$base/auth/register.php?msg=account_required&redirect=menu";

// Feature three named dishes with their matching menu photos.
$foodGalleryItems = [
    ["name" => "Kare-Kare", "path" => "uploads/menu/025aa9e44b46e904380f54bff86e925d.jpg"],
    ["name" => "Chicharon Bulaklak", "path" => "uploads/menu/0ae2dba8c6031ba7dff63c3946bbd589.jpg"],
    ["name" => "Leche Flan", "path" => "uploads/menu/2acd2b8bb02567bf9c7b684110ca9af6.jpg"],
];
$foodGalleryItems = array_map(static function (array $item) use ($base): array {
    if (!is_file(__DIR__ . "/" . $item["path"])) {
        $item["path"] = "assets/images/foods/main.jpeg";
    }
    $item["image"] = $base . "/" . $item["path"];
    return $item;
}, $foodGalleryItems);

$pageTitle = "Farm to Table Dining & Reservations";
include "includes/header.php";
?>

<!-- ==========================================
     TOP SCHEDULE BAR (Design Reference #1)
     ========================================== -->
<div class="home-quick-book py-2 text-white">
    <div class="container d-flex flex-wrap justify-content-between align-items-center gap-3">
        <div class="font-serif fw-bold" style="font-size: 16px;">
            Reserve a table for every occasion.
        </div>
        <form method="GET" action="<?= $reserveAction ?>" class="d-flex flex-wrap align-items-center gap-3 m-0">
            <?php if (!$userLoggedIn): ?>
                <input type="hidden" name="msg" value="account_required">
                <input type="hidden" name="redirect" value="reservation">
            <?php endif; ?>

            <?php
            $defaultQuickDate = strtotime('+1 day');
            if (date('N', $defaultQuickDate) === '1') {
                $defaultQuickDate = strtotime('+2 days');
            }
            ?>
           
        </form>
    </div>
</div>

<!-- ==========================================
     HERO BANNER SECTION (Design Reference #1)
     ========================================== -->
<div class="home-hero position-relative text-white"
     style="background: url('assets/images/foods/main.jpeg') center center / cover no-repeat;">
    <div class="container position-relative py-5" style="z-index: 2;">
        <div class="row align-items-center">
            <div class="col-lg-8">
                <span class="home-kicker">FARM TO TABLE · FILIPINO CUISINE</span>
                <h1 class="display-3 font-serif fw-normal mb-3 home-title">
                    Bella Vista Dining
                </h1>
                <p class="lead mb-4 text-white-50 home-description">
                    A premier farm-to-table dining experience with exceptional Filipino cuisine and a scenic mountain view.
                </p>

                <!-- CTA BUTTONS (Design Reference #1) -->
                <div class="d-flex flex-wrap gap-3 mb-4 home-actions">
                    <a href="<?= $reserveAction ?>" class="btn btn-bella-gold px-4 shadow">
                        <i class="bi bi-grid-3x3-gap-fill"></i> Reserve a Table
                    </a>
                    <a href="<?= $orderAction ?>" class="btn btn-bella-primary home-btn-secondary px-4 shadow">
                        <i class="bi bi-cup-hot-fill"></i> Order Food
                    </a>
                    <button type="button"
                            class="btn btn-outline-light rounded-pill px-4 shadow-sm"
                            style="background: rgba(255,255,255,0.10); backdrop-filter: blur(8px);"
                            data-bs-toggle="modal"
                            data-bs-target="#howToOrderModal">
                        <i class="bi bi-question-circle me-1"></i> How to Order
                    </button>
                </div>
            </div>
        </div>

        <!-- HIGHLIGHT PILL BAR (Design Reference #1) -->
        <div class="home-highlights bg-white text-dark shadow-lg p-3 px-4 d-none d-md-flex align-items-center justify-content-between mt-2">
            <div class="d-flex align-items-center gap-3">
                <i class="bi bi-flower1 fs-3" style="color: var(--gold-dark);"></i>
                <div>
                    <div class="fw-bold fs-6">Fresh, Local Ingredients</div>
                    <small class="text-muted">Farm-to-table goodness</small>
                </div>
            </div>
            <div class="vr mx-2 opacity-25"></div>
            <div class="d-flex align-items-center gap-3">
                <i class="bi bi-brightness-high fs-3" style="color: var(--gold-dark);"></i>
                <div>
                    <div class="fw-bold fs-6">Scenic Dining</div>
                    <small class="text-muted">Dine with a view</small>
                </div>
            </div>
            <div class="vr mx-2 opacity-25"></div>
            <div class="d-flex align-items-center gap-3">
                <i class="bi bi-suit-club-fill fs-3" style="color: var(--gold-dark);"></i>
                <div>
                    <div class="fw-bold fs-6">For Every Occasion</div>
                    <small class="text-muted">Families, couples, and groups</small>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- ==========================================
     THE BELLA VISTA EXPERIENCE SECTION
     ========================================== -->
<div class="home-experience py-5 text-white">
    <div class="container text-center py-4">
        <span class="hero-subtitle-tag" style="color: var(--tan-accent); font-size: 13px;">
            THE BELLA VISTA EXPERIENCE
        </span>
        <h2 class="display-5 font-serif my-3" style="font-style: italic;">
            Where Nature Meets Exceptional Dining
        </h2>
        <p class="text-white-50 mx-auto" style="max-width: 650px; font-size: 16px;">
            Fresh flavors, beautiful views, and moments worth remembering. Every dish is crafted from locally grown produce and heirloom Filipino recipes.
        </p>

        <div class="row g-4 mt-4 text-start">
            <div class="col-md-4">
                <div class="card p-4 h-100 border-0" style="background: rgba(255,255,255,0.05); border-radius: var(--radius-md);">
                    <i class="bi bi-clock-history fs-2 mb-3" style="color: var(--tan-accent);"></i>
                    <h5 class="font-serif text-white">Tables for Every Group</h5>
                    <p class="text-white-50 small mb-0">
                        Standard tables seat up to 4, Family tables up to 8, and VIP rooms up to 20 guests.
                    </p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card p-4 h-100 border-0" style="background: rgba(255,255,255,0.05); border-radius: var(--radius-md);">
                    <i class="bi bi-bag-check fs-2 mb-3" style="color: var(--tan-accent);"></i>
                    <h5 class="font-serif text-white">Seamless Food Ordering</h5>
                    <p class="text-white-50 small mb-0">
                        Pre-order for an existing reservation or choose dine-in for automatic table assignment.
                    </p>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card p-4 h-100 border-0" style="background: rgba(255,255,255,0.05); border-radius: var(--radius-md);">
                    <i class="bi bi-calendar-event fs-2 mb-3" style="color: var(--tan-accent);"></i>
                    <h5 class="font-serif text-white">Special Occasions</h5>
                    <p class="text-white-50 small mb-0">
                        Celebrate birthdays, romantic date nights, and family milestones with personalized kitchen preparation notes.
                    </p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- FOOD GALLERY -->
<section class="py-5 bg-light" aria-labelledby="foodGalleryTitle">
    <div class="container">
        <div class="d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
            <div>
                <span class="text-uppercase fw-semibold small text-success">From our menu</span>
                <h2 id="foodGalleryTitle" class="font-serif mb-1">A taste of Bella Vista</h2>
                <p class="text-muted mb-0">A few dishes currently featured in our kitchen.</p>
            </div>
            <a href="<?= e($orderAction) ?>" class="btn btn-bella-primary rounded-pill px-4">Explore the Menu</a>
        </div>
        <div class="row g-3 g-lg-4">
            <?php foreach ($foodGalleryItems as $item): ?>
                <div class="col-6 col-lg-4">
                    <a href="<?= e($orderAction) ?>" class="food-gallery-card d-block text-decoration-none text-dark">
                        <figure class="bg-white rounded-4 shadow-sm overflow-hidden h-100 mb-0">
                            <img src="<?= e($item["image"]) ?>" alt="<?= e($item["name"]) ?>" loading="lazy" style="width: 100%; aspect-ratio: 4 / 3; object-fit: cover;">
                            <figcaption class="p-3 fw-semibold"><?= e($item["name"]) ?></figcaption>
                        </figure>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- HOW TO ORDER MODAL -->
<div class="modal fade" id="howToOrderModal" tabindex="-1" aria-labelledby="howToOrderModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content border-0 shadow-lg overflow-hidden">
            <div class="modal-header border-0 text-white px-4 py-3" style="background: linear-gradient(135deg, var(--primary-dark), var(--primary));">
                <div>
                    <span class="d-block text-uppercase fw-bold" style="font-size: 10px; letter-spacing: 2px; color: var(--tan-accent);">QUICK GUIDE</span>
                    <h5 class="modal-title font-serif fw-bold mb-0" id="howToOrderModalLabel">How to Order at Bella Vista Dining</h5>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4" style="background: var(--cream-bg);">
                <div class="row g-3">
                    <div class="col-md-6">
                        <div class="bg-white p-3 rounded-4 border h-100 shadow-sm">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center fw-bold" style="width: 28px; height: 28px; background: var(--primary-dark); color: #fff;">1</span>
                                <h6 class="font-serif fw-bold mb-0">Sign In or Create Account</h6>
                            </div>
                            <p class="text-muted small mb-0">
                                Log in or register in seconds so you can save favorites, book tables, and track your orders.
                            </p>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="bg-white p-3 rounded-4 border h-100 shadow-sm">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center fw-bold" style="width: 28px; height: 28px; background: var(--primary-dark); color: #fff;">2</span>
                                <h6 class="font-serif fw-bold mb-0">Pick &amp; Customize Dishes</h6>
                            </div>
                            <p class="text-muted small mb-0">
                                Tap <strong>+</strong> to quick-add or <strong>Customize</strong> for spice level, add-ons, and allergy notes. Include at least one <strong>Main Course</strong> or <strong>Merienda</strong> to checkout.
                            </p>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="bg-white p-3 rounded-4 border h-100 shadow-sm">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center fw-bold" style="width: 28px; height: 28px; background: var(--primary-dark); color: #fff;">3</span>
                                <h6 class="font-serif fw-bold mb-0">Dine-In, Pre-Order, or Pickup</h6>
                            </div>
                            <p class="text-muted small mb-0">
                                At checkout, choose <strong>Pickup</strong>, <strong>Walk-in Dine-In</strong>, or link your meal to an upcoming <strong>Table Reservation</strong> and flag any dietary needs.
                            </p>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="bg-white p-3 rounded-4 border h-100 shadow-sm">
                            <div class="d-flex align-items-center gap-2 mb-2">
                                <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center fw-bold" style="width: 28px; height: 28px; background: var(--primary-dark); color: #fff;">4</span>
                                <h6 class="font-serif fw-bold mb-0">Pay &amp; Track Live</h6>
                            </div>
                            <p class="text-muted small mb-0">
                                Card, GCash, and Maya checkout options are demo-only and do not process real payments. Settle real on-site payments with restaurant staff, then follow kitchen progress in <strong>My Orders</strong>.
                            </p>
                        </div>
                    </div>
                </div>

                <div class="alert alert-light border mt-3 mb-0 py-2 px-3 small d-flex align-items-center gap-2">
                    <i class="bi bi-clock text-success fs-5"></i>
                    <span><strong>Dining Hours:</strong> Open Tuesday–Sunday, 10:00 AM – 10:00 PM (Closed Mondays).</span>
                </div>
            </div>
            <div class="modal-footer border-0 bg-white px-4 py-3 d-flex justify-content-between flex-wrap gap-2">
                <button type="button" class="btn btn-bella-light rounded-pill px-4" data-bs-dismiss="modal">Close</button>
                <div class="d-flex gap-2">
                    <a href="<?= $reserveAction ?>" class="btn btn-bella-gold rounded-pill px-4">
                        <i class="bi bi-calendar-check me-1"></i> Reserve a Table
                    </a>
                    <a href="<?= $orderAction ?>" class="btn btn-bella-primary rounded-pill px-4">
                        <i class="bi bi-bag-plus me-1"></i> Start Ordering
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const quickDate = document.getElementById('homeQuickDate');
    if (quickDate) {
        quickDate.addEventListener('change', () => {
            if (!quickDate.value) return;
            const d = new Date(quickDate.value + 'T00:00:00');
            if (d.getDay() === 1 && window.BellaToast) {
                window.BellaToast.show('Bella Vista Dining is closed on Mondays. Please select Tuesday–Sunday.', 'warning', 4500);
            }
        });
    }
});
</script>

<?php include "includes/footer.php"; ?>
