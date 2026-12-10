<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

if (!isLoggedIn()) {
    header("Location: ../auth/register.php?msg=account_required&redirect=menu");
    exit;
}
requireRole("customer");
ensureUniqueFeaturesSchema($pdo);

$pageTitle = "Menu & Food Ordering";
$preorderNotice = "";
$checkoutCartNotice = $_SESSION["checkout_cart_notice"] ?? "";
unset($_SESSION["checkout_cart_notice"]);

if (isset($_GET["clear_preorder"])) {
    unset($_SESSION["preorder_reservation_id"]);
    $_SESSION["order_type"] = "pickup";
}
if (isset($_GET["reservation_id"])) {
    $preorderId = filter_var($_GET["reservation_id"], FILTER_VALIDATE_INT);
    $preorderStmt = $pdo->prepare("SELECT reservation_id FROM reservations WHERE reservation_id = ? AND customer_id = ? AND reservation_status IN ('pending','confirmed') AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW()");
    $preorderStmt->execute([$preorderId ?: 0, $_SESSION["user_id"]]);
    if ($preorderStmt->fetchColumn()) {
        $_SESSION["preorder_reservation_id"] = (int)$preorderId;
        $_SESSION["order_type"] = "dine_in";
        $preorderNotice = "Pre-ordering for reservation #" . (int)$preorderId . ". Your order will be connected to its table.";
    } else {
        $preorderNotice = "That reservation could not be selected for a pre-order.";
    }
}

// Initialize sample Filipino items from reference picture if database is completely empty
$itemCount = $pdo->query("SELECT COUNT(*) FROM menu_items")->fetchColumn();
if ($itemCount == 0) {
    try {
        // Ensure default categories exist
        $cats = ["Starters", "Mains", "Desserts", "Drinks"];
        $catMap = [];
        foreach ($cats as $cName) {
            $stmt = $pdo->prepare("SELECT category_id FROM food_categories WHERE category_name = ?");
            $stmt->execute([$cName]);
            $cid = $stmt->fetchColumn();
            if (!$cid) {
                $ins = $pdo->prepare("INSERT INTO food_categories (category_name, description) VALUES (?, ?)");
                $ins->execute([$cName, "$cName dishes"]);
                $cid = $pdo->lastInsertId();
            }
            $catMap[$cName] = $cid;
        }

        // Insert sample reference dishes
        $sampleDishes = [
            ["Crispy Pata", $catMap["Mains"], "Crispy deep-fried pork leg, served with special spiced soy dipping sauce.", 800.00, "https://images.unsplash.com/photo-1544025162-d76694265947?w=500&auto=format&fit=crop&q=80"],
            ["Bicol Express", $catMap["Mains"], "Spicy pork stewed in creamy coconut milk and rich chili paste.", 200.00, "https://images.unsplash.com/photo-1546069901-ba9599a7e63c?w=500&auto=format&fit=crop&q=80"],
            ["Adobong Manok", $catMap["Mains"], "Classic tender chicken simmered in garlic, vinegar, and savory soy sauce.", 200.00, "https://images.unsplash.com/photo-1598515214211-89d3c73ae83b?w=500&auto=format&fit=crop&q=80"],
            ["Lumpiang Sariwa", $catMap["Starters"], "Fresh vegetable spring rolls wrapped in delicate crepe with sweet peanut glaze.", 150.00, "https://images.unsplash.com/photo-1540420773420-3366772f4999?w=500&auto=format&fit=crop&q=80"],
            ["Halo-halo", $catMap["Desserts"], "Mixed shaved ice dessert with sweetened fruits, purple yam, and creamy leche flan.", 50.00, "https://images.unsplash.com/photo-1563805042-7684c019e1cb?w=500&auto=format&fit=crop&q=80"],
            ["Sago't Gulaman", $catMap["Drinks"], "Refreshing brown sugar sago pearl drink infused with delicate jelly cubes.", 50.00, "https://images.unsplash.com/photo-1513558161293-cdaf765ed2fd?w=500&auto=format&fit=crop&q=80"]
        ];

        $insDish = $pdo->prepare("
            INSERT INTO menu_items (food_name, category_id, description, price, image, availability)
            VALUES (?, ?, ?, ?, ?, 1)
        ");
        foreach ($sampleDishes as $d) {
            $insDish->execute($d);
        }
    } catch (Exception $e) {
        // Silently continue if cannot seed
    }
}

// Fetch categories for filters
$categories = $pdo->query("SELECT * FROM food_categories WHERE LOWER(category_name) NOT LIKE '%combo%' ORDER BY category_name ASC")->fetchAll(PDO::FETCH_ASSOC);
$menuSearchItems = $pdo->query("SELECT m.food_name, c.category_name, m.price FROM menu_items m LEFT JOIN food_categories c ON c.category_id = m.category_id WHERE m.availability = 1 AND (c.category_name IS NULL OR LOWER(c.category_name) NOT LIKE '%combo%') ORDER BY m.food_name ASC")->fetchAll(PDO::FETCH_ASSOC);

// Search, category & favorites parameters
$search = trim($_GET["search"] ?? "");
$categoryFilter = filter_var($_GET["category"] ?? 0, FILTER_VALIDATE_INT);
$favoritesOnly = !empty($_GET["favorites"]);

$favStmt = $pdo->prepare("SELECT food_id FROM customer_favorites WHERE user_id = ?");
$favStmt->execute([$_SESSION["user_id"]]);
$favoriteIds = array_map('intval', $favStmt->fetchAll(PDO::FETCH_COLUMN));

$sql = "
    SELECT m.*, c.category_name 
    FROM menu_items m
    LEFT JOIN food_categories c ON m.category_id = c.category_id
    WHERE (c.category_name IS NULL OR LOWER(c.category_name) NOT LIKE '%combo%')
";
$params = [];

$sql .= " ORDER BY m.food_name ASC";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$foodItems = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Cart calculation
if (!isset($_SESSION["cart"])) $_SESSION["cart"] = [];
if (!isset($_SESSION["order_type"])) $_SESSION["order_type"] = "pickup";

$cartSubtotal = 0;
$cartTotalCount = 0;
$hasRequiredMainOrMerienda = false;
foreach ($_SESSION["cart"] as $it) {
    $cartSubtotal += ($it["price"] * $it["quantity"]);
    $cartTotalCount += $it["quantity"];
    $categoryName = strtolower((string)($it["category_name"] ?? ""));
    if (str_contains($categoryName, "main") || str_contains($categoryName, "merienda")) $hasRequiredMainOrMerienda = true;
}
$serviceFee = ($cartSubtotal > 0) ? 3.00 : 0.00;
$grandTotal = $cartSubtotal;

include "../includes/header.php";
?>

<!-- ==========================================
     HERO BANNER (Matching Design Reference #2)
     ========================================== -->
<div class="page-hero-banner">
    <div class="container">
        <div class="d-flex flex-wrap justify-content-between align-items-end">
            <div>
                <span class="hero-subtitle-tag">THE BELLA VISTA MENU</span>
                <h1 class="page-hero-title">Find your next favorite.</h1>
                <p class="page-hero-desc mb-0">
                    Explore our menu, customize your order, and add dishes to your bag.
                </p>
            </div>
            <div class="mt-3 mt-md-0">
                <span class="badge px-3 py-2 rounded-pill fw-semibold" style="background-color: var(--tan-accent); color: var(--primary-dark); font-size: 13px;">
                    <i class="bi bi-circle-fill text-success me-1" style="font-size: 8px;"></i> Freshly prepared for you
                </span>
            </div>
        </div>
    </div>
</div>

<div class="container py-4 menu-page">
    <?php if ($checkoutCartNotice): ?>
        <div class="alert alert-warning" role="alert"><?= e($checkoutCartNotice) ?></div>
    <?php endif; ?>
    <?php if ($preorderNotice): ?>
        <div class="alert alert-info d-flex justify-content-between align-items-center gap-3">
            <span><?= e($preorderNotice) ?></span>
            <?php if (!empty($_SESSION["preorder_reservation_id"])): ?>
                <a class="btn btn-sm btn-outline-primary text-nowrap" href="menu.php?clear_preorder=1"
                   data-confirm="Clear the linked pre-order reservation from your bag?"
                   data-confirm-title="Clear pre-order?"
                   data-confirm-text="Clear Pre-order"
                   data-confirm-variant="danger">Clear pre-order</a>
            <?php endif; ?>
        </div>
    <?php endif; ?>
    <!-- SEARCH & CATEGORY PILLS BAR -->
    <div class="mb-4 menu-toolbar">
        <!-- SEARCH BAR (Centered & Clean) -->
        <div class="row justify-content-center mb-3">
            <div class="col-md-8 col-lg-6">
                <form method="GET" action="menu.php" class="d-flex gap-2">
                    <div class="menu-search-control flex-grow-1">
                    <div class="input-group menu-search-field rounded-pill overflow-hidden border bg-white shadow-sm">
                        <span class="input-group-text bg-white border-0 rounded-0 ps-3 text-muted">
                            <i class="bi bi-search"></i>
                        </span>
                        <input type="text" id="menuDishSearch" name="search" class="form-control border-0 shadow-none py-2" autocomplete="off" aria-controls="menuSearchSuggestions" aria-expanded="false"
                               placeholder="Search dishes or ingredients..." 
                               value="<?= e($search) ?>">
                        <?php if ($search !== ""): ?>
                            <a href="menu.php<?= $categoryFilter ? '?category=' . (int)$categoryFilter : '' ?>" 
                               class="btn btn-white bg-white border-0 rounded-0 text-muted d-flex align-items-center px-2"
                               title="Clear search">
                                <i class="bi bi-x-circle-fill"></i>
                            </a>
                        <?php endif; ?>
                    </div>
                    <div id="menuSearchSuggestions" class="menu-search-suggestions" role="listbox" aria-label="Matching dishes"></div>
                    </div>
                    <input type="hidden" id="menuCategoryInput" name="category" value="<?= $categoryFilter ? (int)$categoryFilter : '' ?>">
                    <input type="hidden" id="menuFavoritesInput" name="favorites" value="<?= $favoritesOnly ? '1' : '' ?>">
                    <button type="submit" class="btn btn-bella-primary rounded-pill px-4 shadow-sm text-nowrap">
                        Search
                    </button>
                </form>
            </div>
        </div>

        <!-- CATEGORY PILL SELECTOR (Centered & Balanced) -->
        <div class="d-flex justify-content-center">
            <div class="category-pill-group d-flex flex-wrap justify-content-center gap-2">
                <a href="menu.php<?= $search ? '?search=' . urlencode($search) : '' ?>" data-category-filter="" data-favorites-filter="0"
                   class="category-pill <?= (empty($categoryFilter) && !$favoritesOnly) ? 'active' : '' ?>">
                    All Dishes
                </a>
                <a href="menu.php?favorites=1<?= $search ? '&search=' . urlencode($search) : '' ?>" data-category-filter="" data-favorites-filter="1"
                   class="category-pill <?= $favoritesOnly ? 'active' : '' ?>">
                    <i class="bi bi-heart-fill text-danger me-1"></i>Favorites
                </a>
                <?php foreach ($categories as $cat): ?>
                    <a href="menu.php?category=<?= (int)$cat["category_id"] ?><?= $search ? '&search=' . urlencode($search) : '' ?>" data-category-filter="<?= (int)$cat["category_id"] ?>" data-favorites-filter="0"
                       class="category-pill <?= ($categoryFilter == $cat["category_id"]) ? 'active' : '' ?>">
                        <?= e($cat["category_name"]) ?>
                    </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>

    <!-- MAIN FOOD DISHES GRID (Full width uncluttered view) -->
    <div class="row g-4 menu-food-grid">
        <?php if (count($foodItems) > 0): ?>
            <?php foreach ($foodItems as $dish): ?>
                <?php $isDishAvailable = (int)($dish["availability"] ?? 0) === 1; ?>
                <div class="col-sm-6 col-lg-4 col-xl-3 menu-live-dish" data-food-name="<?= e($dish["food_name"]) ?>" data-category-id="<?= (int)$dish["category_id"] ?>" data-favorite="<?= in_array((int)$dish["food_id"], $favoriteIds, true) ? '1' : '0' ?>">
                    <div class="food-card h-100 d-flex flex-column <?= $isDishAvailable ? '' : 'food-card-soldout' ?>">
                        <div class="food-card-img-wrap">
                            <img src="<?= e(getFoodImageUrl($dish["image"] ?? null)) ?>" alt="<?= e($dish["food_name"]) ?>" class="food-card-img" loading="lazy">
                            <?php if (!$isDishAvailable): ?>
                                <span class="food-soldout-badge"><i class="bi bi-x-circle-fill me-1"></i>Sold Out</span>
                            <?php endif; ?>
                            <?php $isFavDish = in_array((int)$dish["food_id"], $favoriteIds, true); ?>
                            <button type="button"
                                    class="btn btn-sm bg-white rounded-circle shadow-sm position-absolute top-0 end-0 m-2 d-inline-flex align-items-center justify-content-center"
                                    style="width: 34px; height: 34px;"
                                    title="Toggle Favorite"
                                    onclick="toggleFavoriteAjax(<?= (int)$dish['food_id'] ?>, this)">
                                <i class="bi bi-heart<?= $isFavDish ? '-fill text-danger' : ' text-muted' ?>"></i>
                            </button>
                        </div>

                        <div class="p-3 d-flex flex-column flex-grow-1">
                            <span class="food-card-category mb-1">
                                <?= e($dish["category_name"] ?? 'Chef Special') ?>
                            </span>

                            <h4 class="food-card-title mb-1">
                                <?= e($dish["food_name"]) ?>
                            </h4>

                            <p class="food-card-desc mb-3 text-muted small flex-grow-1">
                                <?= e($dish["description"] ?: 'Prepared fresh with heirloom Filipino seasonings and local herbs.') ?>
                            </p>

                            <div class="food-card-footer d-flex align-items-center justify-content-between pt-2 border-top mt-auto gap-2">
                                <span class="food-card-price mb-0 fs-6 fw-bold">
                                    ₱<?= number_format((float)$dish["price"], 2) ?>
                                </span>

                                <!-- ADD TO BAG ACTIONS -->
                                <?php
                                $dishAddons = getAddonsForDish((string)$dish["food_name"], (string)($dish["category_name"] ?? ""));
                                $showSpice  = dishSupportsSpiceLevel((string)($dish["category_name"] ?? ""));
                                $custPayload = [
                                    "id"        => (int)$dish["food_id"],
                                    "name"      => (string)$dish["food_name"],
                                    "price"     => (float)$dish["price"],
                                    "showSpice" => $showSpice,
                                    "addons"    => array_map(
                                        fn($k, $v) => ["name" => $k, "price" => (float)$v],
                                        array_keys($dishAddons),
                                        array_values($dishAddons)
                                    ),
                                ];
                                ?>
                                <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                    <?php if (!$isDishAvailable): ?>
                                        <button type="button" class="btn btn-sm btn-secondary rounded-pill px-3" disabled aria-label="<?= e($dish["food_name"]) ?> is sold out">Sold Out</button>
                                    <?php else: ?>
                                    <button type="button"
                                            class="btn btn-sm btn-bella-light rounded-pill px-2 py-1 btn-add-cart-ajax fw-semibold text-nowrap"
                                            title="Customize <?= e($dish["food_name"]) ?>"
                                            onclick='openCustomizeModal(<?= json_encode($custPayload, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>
                                        <i class="bi bi-sliders2"></i> Customize
                                    </button>
                                    <button type="button" 
                                            class="food-card-add-btn flex-shrink-0" 
                                            title="Quick add to bag" 
                                            onclick="addToBagAjax(<?= (int)$dish['food_id'] ?>, 1)">
                                        <i class="bi bi-plus-lg"></i>
                                    </button>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
            <div id="menuLiveNoResults" class="col-12 py-5 text-center text-muted d-none">
                <i class="bi bi-egg-fried fs-1 d-block mb-3 text-secondary"></i>
                <h5 id="menuLiveNoResultsHeading">No dishes match these filters.</h5>
                <p class="small">Try another category or search term.</p>
            </div>
        <?php else: ?>
            <div class="col-12 py-5 text-center text-muted">
                <i class="bi bi-egg-fried fs-1 d-block mb-3 text-secondary"></i>
                <h5>No dishes found.</h5>
                <p class="small">Try searching with different terms or selecting another category.</p>
                <a href="menu.php" class="btn btn-bella-light btn-sm mt-2">Clear Filters</a>
            </div>
        <?php endif; ?>
    </div>

    <!-- ALLERGY NOTICE -->
    <div class="p-3 bg-white rounded-4 border mt-4 text-center text-muted small shadow-sm mx-auto" style="max-width: 720px;">
        <i class="bi bi-info-circle me-1 text-primary"></i>
        Please tell our kitchen about any dietary preferences or allergies.
    </div>
</div>

<!-- FLOATING BAG TRIGGER (Positioned neatly above the AI chat support button) -->
<button type="button" 
        class="btn btn-bella-primary shadow-lg position-fixed d-flex align-items-center gap-2 rounded-pill px-3 py-2" 
        style="bottom: 92px; right: 24px; z-index: 1040; transition: transform 0.2s, box-shadow 0.2s; border: 2px solid #ffffff;"
        id="floatingBagBtn"
        data-bs-toggle="offcanvas" 
        data-bs-target="#sideCartOffcanvas" 
        aria-controls="sideCartOffcanvas"
        title="View Order Bag"
        onmouseover="this.style.transform='translateY(-2px)'"
        onmouseout="this.style.transform='translateY(0)'">
    <i class="bi bi-bag-fill fs-5"></i>
    <span class="fw-bold d-none d-sm-inline">Your Bag</span>
    <span class="badge bg-white text-dark rounded-pill fw-bold px-2 py-1 ms-1 floating-bag-count">
        <?= $cartTotalCount ?>
    </span>
</button>

<!-- RIGHT SIDE CART DRAWER (Offcanvas Side Panel) -->
<div class="offcanvas offcanvas-end shadow-lg" tabindex="-1" id="sideCartOffcanvas" aria-labelledby="sideCartOffcanvasLabel" style="width: 420px; max-width: 90vw;">
    <div class="offcanvas-header border-bottom py-3">
        <div class="d-flex align-items-center gap-2">
            <i class="bi bi-bag-check-fill text-success fs-4"></i>
            <div>
                <h5 class="offcanvas-title fw-bold mb-0" id="sideCartOffcanvasLabel">Your Order Bag</h5>
                <small class="text-muted" id="drawerItemCountSubtitle"><?= $cartTotalCount ?> <?= $cartTotalCount === 1 ? 'item' : 'items' ?> added</small>
            </div>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
    </div>

    <div class="offcanvas-body d-flex flex-column p-3">
        <!-- ORDER TYPE TOGGLE IN DRAWER -->
        <div class="order-type-toggle mb-3">
            <button type="button" class="order-type-btn w-50 <?= ($_SESSION["order_type"] === 'pickup') ? 'active' : '' ?>" id="drawerTogglePickup" onclick="setDrawerOrderType('pickup')">
                Pickup
            </button>
            <button type="button" class="order-type-btn w-50 <?= ($_SESSION["order_type"] === 'dine_in') ? 'active' : '' ?>" id="drawerToggleDineIn" onclick="setDrawerOrderType('dine_in')">
                Dine-in
            </button>
        </div>

        <!-- ITEMS CONTAINER -->
        <div class="flex-grow-1 overflow-auto pe-1" id="drawerCartItems">
            <!-- Dynamic items rendered via JavaScript -->
            <div class="text-center py-5 text-muted empty-cart-msg <?= count($_SESSION["cart"]) > 0 ? 'd-none' : '' ?>">
                <i class="bi bi-bag-x fs-1 d-block mb-2 text-secondary"></i>
                <h6>Your bag is empty.</h6>
                <p class="small">Add some delicious dishes from our menu!</p>
            </div>
            <div id="drawerCartItemList"></div>
        </div>

        <!-- DRAWER FOOTER: TOTALS & CHECKOUT -->
        <div class="border-top pt-3 mt-auto">
            <div class="d-flex justify-content-between align-items-center mb-2">
                <span class="text-muted">Subtotal:</span>
                <strong class="text-dark fs-6" id="drawerSubtotal">₱<?= number_format((float)$cartSubtotal, 2) ?></strong>
            </div>
            <div class="d-flex justify-content-between align-items-center mb-3">
                <span class="fw-bold fs-5 text-dark">Total:</span>
                <span class="fw-bold fs-5 text-success" id="drawerTotal">₱<?= number_format((float)$grandTotal, 2) ?></span>
            </div>

            <div class="d-grid gap-2">
                <div id="mealRequirementNotice" class="small text-warning mb-2 <?= count($_SESSION["cart"]) > 0 && !$hasRequiredMainOrMerienda ? '' : 'd-none' ?>">Add at least one main dish or merienda to continue. Drinks and desserts can be added with it.</div>
                <a href="checkout.php" class="btn btn-bella-primary py-3 rounded-pill fw-bold text-center" id="drawerCheckoutBtn" <?= count($_SESSION["cart"]) === 0 || !$hasRequiredMainOrMerienda ? 'style="pointer-events:none; opacity:0.6;" aria-disabled="true"' : '' ?>>
                    Continue to checkout &rarr;
                </a>
                <button type="button" class="btn btn-light rounded-pill py-2 text-muted small" data-bs-dismiss="offcanvas">
                    Add more dishes
                </button>
            </div>
        </div>
    </div>
</div>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;
let cartOffcanvasInstance = null;

function keepMenuPosition(scrollY = window.scrollY) {
    window.requestAnimationFrame(() => window.scrollTo(0, scrollY));
    window.setTimeout(() => window.scrollTo(0, scrollY), 80);
}

document.addEventListener('DOMContentLoaded', () => {
    const offcanvasEl = document.getElementById('sideCartOffcanvas');
    if (offcanvasEl) {
        cartOffcanvasInstance = new bootstrap.Offcanvas(offcanvasEl);
        if (new URLSearchParams(window.location.search).get('open_bag') === '1') {
            cartOffcanvasInstance.show();
        }
    }
    // Initial fetch to populate drawer items
    refreshCartDrawer();
});

function addToBagAjax(foodId, quantity = 1) {
    const menuScrollY = window.scrollY;
    const formData = new FormData();
    formData.append('csrf_token', CSRF_TOKEN);
    formData.append('action', 'add');
    formData.append('food_id', foodId);
    formData.append('quantity', quantity);

    fetch('cart.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            updateCartUI(data);
            keepMenuPosition(menuScrollY);
            if (window.BellaToast) {
                window.BellaToast.show('Dish added to your bag.', 'success', 2400);
            }
        } else if (window.BellaToast) {
            keepMenuPosition(menuScrollY);
            window.BellaToast.show(data.message || 'Unable to add item to bag.', 'error');
        }
    })
    .catch(err => {
        console.error('Add to cart failed:', err);
        keepMenuPosition(menuScrollY);
        if (window.BellaToast) {
            window.BellaToast.show('Network error while adding item.', 'error');
        }
    });
}

function updateCartQtyAjax(cartKey, action) {
    const formData = new FormData();
    formData.append('csrf_token', CSRF_TOKEN);
    formData.append('action', action);
    formData.append('cart_key', cartKey);

    fetch('cart.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            updateCartUI(data);
        }
    });
}

function toggleFavoriteAjax(foodId, btn) {
    const menuScrollY = window.scrollY;
    const fd = new FormData();
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('action', 'toggle_favorite');
    fd.append('food_id', foodId);
    fetch('cart.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: fd
    })
    .then(r => r.json())
    .then(d => {
        if (d.success) {
            const icon = btn.querySelector('i');
            icon.className = d.favorited ? 'bi bi-heart-fill text-danger' : 'bi bi-heart text-muted';
            const dishCard = btn.closest('.menu-live-dish');
            if (dishCard) {
                dishCard.dataset.favorite = d.favorited ? '1' : '0';
                updateMenuSearchSuggestions();
            }
            keepMenuPosition(menuScrollY);
            if (window.BellaToast) {
                window.BellaToast.show(d.favorited ? 'Saved to your favorites!' : 'Removed from favorites.', 'info', 2000);
            }
        }
    });
}

let customizeDishBasePrice = 0;
let customizeDishShowSpice = true;

function escapeCustHtml(str) {
    return String(str).replace(/[&<>"']/g, m => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[m]));
}

function openCustomizeModal(dish) {
    const menuScrollY = window.scrollY;
    customizeDishBasePrice = parseFloat(dish.price) || 0;
    customizeDishShowSpice = dish.showSpice !== false;

    document.getElementById('custFoodId').value = dish.id;
    document.getElementById('custFoodTitle').textContent = dish.name;
    document.getElementById('custQty').value = 1;
    document.getElementById('custNote').value = '';

    const spiceGroup = document.getElementById('custSpiceGroup');
    if (spiceGroup) {
        spiceGroup.classList.toggle('d-none', !customizeDishShowSpice);
    }

    document.querySelectorAll('input[name="cust_spice"]').forEach(r => { r.checked = (r.value === 'Regular'); });

    const addonsList = document.getElementById('custAddonsList');
    const addons = Array.isArray(dish.addons) ? dish.addons : [];
    if (addons.length === 0) {
        addonsList.innerHTML = '<div class="text-muted small">No add-ons available for this item.</div>';
    } else {
        addonsList.innerHTML = addons.map(a => {
            const p = parseFloat(a.price) || 0;
            const safeName = escapeCustHtml(a.name);
            const priceHtml = p > 0
                ? `<strong class="text-dark">+₱${p.toFixed(2)}</strong>`
                : `<span class="badge bg-success-subtle text-success border border-success">Free</span>`;
            return `
                <label class="d-flex justify-content-between align-items-center p-2 rounded border bg-light small" style="cursor: pointer;">
                    <span>
                        <input type="checkbox" name="cust_addons[]" value="${safeName}" data-price="${p}" class="form-check-input me-2" onchange="updateCustomizePrice()">
                        ${safeName}
                    </span>
                    ${priceHtml}
                </label>
            `;
        }).join('');
    }

    updateCustomizePrice();
    const customizeModal = document.getElementById('customizeDishModal');
    customizeModal.addEventListener('hidden.bs.modal', () => keepMenuPosition(menuScrollY), { once: true });
    bootstrap.Modal.getOrCreateInstance(customizeModal).show();
}

function updateCustomizePrice() {
    let extra = 0;
    document.querySelectorAll('input[name="cust_addons[]"]:checked').forEach(c => {
        extra += parseFloat(c.dataset.price || '0');
    });
    const qty = Math.max(1, parseInt(document.getElementById('custQty').value || '1', 10));
    const total = (customizeDishBasePrice + extra) * qty;
    document.getElementById('custTotalLabel').textContent = `₱${total.toLocaleString('en-PH', {minimumFractionDigits: 2})}`;
}

function submitCustomizedDish() {
    const fd = new FormData();
    fd.append('csrf_token', CSRF_TOKEN);
    fd.append('action', 'add');
    fd.append('food_id', document.getElementById('custFoodId').value);
    fd.append('quantity', document.getElementById('custQty').value);
    const spice = customizeDishShowSpice
        ? (document.querySelector('input[name="cust_spice"]:checked')?.value || 'Regular')
        : 'Regular';
    fd.append('spice_level', spice);
    document.querySelectorAll('input[name="cust_addons[]"]:checked').forEach(c => fd.append('addons[]', c.value));
    const kitchenNote = document.getElementById('custNote').value.trim();
    const noteParts = [];
    if (kitchenNote) noteParts.push(kitchenNote);
    fd.append('dish_note', noteParts.join(' | '));

    fetch('cart.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: fd
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            updateCartUI(data);
            bootstrap.Modal.getInstance(document.getElementById('customizeDishModal'))?.hide();
            if (window.BellaToast) window.BellaToast.show('Customized dish added to bag!', 'success', 2400);
        }
    });
}

function setDrawerOrderType(type) {
    const formData = new FormData();
    formData.append('csrf_token', CSRF_TOKEN);
    formData.append('action', 'set_order_type');
    formData.append('order_type', type);

    fetch('cart.php', {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: formData
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            document.getElementById('drawerTogglePickup').classList.toggle('active', type === 'pickup');
            document.getElementById('drawerToggleDineIn').classList.toggle('active', type === 'dine_in');
        }
    });
}

function refreshCartDrawer() {
    fetch('cart.php?json=1', {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(res => res.json())
    .then(data => {
        if (data.success) {
            updateCartUI(data);
        }
    });
}

function updateCartUI(data) {
    // Update both floating and navbar badge counters
    document.querySelectorAll('.floating-bag-count, .bag-badge').forEach(el => {
        el.textContent = data.itemCount;
    });
    const subtitle = document.getElementById('drawerItemCountSubtitle');
    if (subtitle) {
        subtitle.textContent = `${data.itemCount} ${data.itemCount === 1 ? 'item' : 'items'} added`;
    }

    // Update totals
    const subtotalEl = document.getElementById('drawerSubtotal');
    const totalEl = document.getElementById('drawerTotal');
    if (subtotalEl) subtotalEl.textContent = `₱${data.subtotal}`;
    if (totalEl) totalEl.textContent = `₱${data.total}`;

    const checkoutBtn = document.getElementById('drawerCheckoutBtn');
    const hasRequiredFood = (data.cart || []).some(item => /main|merienda/i.test(item.category_name || ''));
    const requirementNotice = document.getElementById('mealRequirementNotice');
    if (requirementNotice) requirementNotice.classList.toggle('d-none', data.itemCount === 0 || hasRequiredFood);
    if (checkoutBtn) {
        if (data.itemCount > 0 && hasRequiredFood) {
            checkoutBtn.style.pointerEvents = 'auto';
            checkoutBtn.style.opacity = '1';
            checkoutBtn.removeAttribute('aria-disabled');
        } else {
            checkoutBtn.style.pointerEvents = 'none';
            checkoutBtn.style.opacity = '0.6';
            checkoutBtn.setAttribute('aria-disabled', 'true');
        }
    }

    // Render Items List in Drawer
    const listContainer = document.getElementById('drawerCartItemList');
    const emptyMsg = document.querySelector('.empty-cart-msg');

    if (data.cart && data.cart.length > 0) {
        if (emptyMsg) emptyMsg.classList.add('d-none');
        let html = '';
        data.cart.forEach(item => {
            const cKey = item.cart_key || String(item.food_id);
            const modHtml = item.special_instructions
                ? `<div class="text-muted" style="font-size:11px; line-height:1.25;">${escapeCustHtml(item.special_instructions)}</div>`
                : '';
            html += `
                <div class="order-item-row p-2 mb-2 bg-light rounded-3 d-flex align-items-center gap-2">
                    <img src="${escapeCustHtml(item.image_url)}" alt="${escapeCustHtml(item.food_name)}" class="rounded-3" style="width: 52px; height: 52px; object-fit: cover;">
                    <div class="flex-grow-1 overflow-hidden">
                        <div class="fw-bold text-dark text-truncate small">${escapeCustHtml(item.food_name)}</div>
                        <div class="text-success small fw-semibold">₱${item.formatted_price}</div>
                        ${modHtml}
                    </div>
                    <div class="qty-control d-flex align-items-center gap-1 bg-white border rounded-pill px-2 py-1">
                        <button type="button" class="btn btn-sm p-0 border-0 text-muted" onclick="updateCartQtyAjax('${cKey}', 'decrease')">&minus;</button>
                        <span class="px-2 small fw-bold">${item.quantity}</span>
                        <button type="button" class="btn btn-sm p-0 border-0 text-muted" onclick="updateCartQtyAjax('${cKey}', 'increase')">&#43;</button>
                    </div>
                </div>
            `;
        });
        if (listContainer) listContainer.innerHTML = html;
    } else {
        if (emptyMsg) emptyMsg.classList.remove('d-none');
        if (listContainer) listContainer.innerHTML = '';
    }
}

const menuSearchItems = <?= json_encode($menuSearchItems, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const menuDishSearch = document.getElementById('menuDishSearch');
const menuSearchSuggestions = document.getElementById('menuSearchSuggestions');
const menuSearchForm = menuDishSearch?.closest('form');
const menuCategoryInput = document.getElementById('menuCategoryInput');
const menuFavoritesInput = document.getElementById('menuFavoritesInput');
let activeMenuCategory = new URLSearchParams(location.search).get('category') || '';
let activeMenuFavorites = new URLSearchParams(location.search).get('favorites') === '1';

function syncMenuFilterControls() {
    document.querySelectorAll('.category-pill[data-category-filter]').forEach(link => {
        const category = link.dataset.categoryFilter || '';
        const favorites = link.dataset.favoritesFilter === '1';
        link.classList.toggle('active', favorites
            ? activeMenuFavorites
            : !activeMenuFavorites && category === activeMenuCategory);
    });
    if (menuCategoryInput) menuCategoryInput.value = activeMenuCategory;
    if (menuFavoritesInput) menuFavoritesInput.value = activeMenuFavorites ? '1' : '';
}

function updateMenuFilterUrl() {
    const params = new URLSearchParams(location.search);
    params.delete('category');
    params.delete('favorites');
    const query = menuDishSearch?.value.trim() || '';
    if (activeMenuCategory) params.set('category', activeMenuCategory);
    if (activeMenuFavorites) params.set('favorites', '1');
    if (query) params.set('search', query);
    else params.delete('search');
    const queryString = params.toString();
    history.pushState(null, '', `${location.pathname}${queryString ? `?${queryString}` : ''}`);
}

document.querySelectorAll('.category-pill[data-category-filter]').forEach(link => {
    link.addEventListener('click', event => {
        event.preventDefault();
        activeMenuCategory = link.dataset.categoryFilter || '';
        activeMenuFavorites = link.dataset.favoritesFilter === '1';
        syncMenuFilterControls();
        updateMenuFilterUrl();
        updateMenuSearchSuggestions();
    });
});

window.addEventListener('popstate', () => {
    const params = new URLSearchParams(location.search);
    activeMenuCategory = params.get('category') || '';
    activeMenuFavorites = params.get('favorites') === '1';
    if (menuDishSearch) menuDishSearch.value = params.get('search') || '';
    syncMenuFilterControls();
    updateMenuSearchSuggestions();
});

function updateMenuSearchSuggestions() {
    if (!menuDishSearch || !menuSearchSuggestions) return;
    const query = menuDishSearch.value.trim().toLocaleLowerCase();
    menuSearchSuggestions.replaceChildren();
    const matchingItems = query
        ? menuSearchItems.filter(item => String(item.food_name).toLocaleLowerCase().startsWith(query)).slice(0, 8)
        : [];

    const menuCards = Array.from(document.querySelectorAll('.menu-live-dish'));
    let visibleMenuCards = 0;
    menuCards.forEach(card => {
        const matchesSearch = !query || card.dataset.foodName.toLocaleLowerCase().startsWith(query);
        const matchesCategory = !activeMenuCategory || card.dataset.categoryId === activeMenuCategory;
        const matchesFavorites = !activeMenuFavorites || card.dataset.favorite === '1';
        const matches = matchesSearch && matchesCategory && matchesFavorites;
        card.classList.toggle('d-none', !matches);
        if (matches) visibleMenuCards++;
    });
    const noResults = document.getElementById('menuLiveNoResults');
    const noResultsQuery = document.getElementById('menuLiveQuery');
    if (noResults && menuCards.length) {
        noResults.classList.toggle('d-none', visibleMenuCards > 0);
        if (noResultsQuery) noResultsQuery.textContent = menuDishSearch.value.trim();
    }

    if (!matchingItems.length) {
        menuSearchSuggestions.classList.remove('is-visible');
        menuDishSearch.setAttribute('aria-expanded', 'false');
        return;
    }

    matchingItems.forEach(item => {
        const option = document.createElement('button');
        option.type = 'button';
        option.className = 'menu-search-suggestion';
        option.setAttribute('role', 'option');
        const dish = document.createElement('span');
        dish.className = 'fw-semibold text-dark';
        dish.textContent = item.food_name;
        const meta = document.createElement('small');
        meta.className = 'text-muted';
        meta.textContent = `${item.category_name || 'Dish'} · ₱${Number(item.price).toLocaleString('en-PH', {minimumFractionDigits: 2})}`;
        option.append(dish, meta);
        option.addEventListener('click', () => {
            menuDishSearch.value = item.food_name;
            menuSearchSuggestions.classList.remove('is-visible');
            menuDishSearch.setAttribute('aria-expanded', 'false');
            menuSearchForm.requestSubmit();
        });
        menuSearchSuggestions.appendChild(option);
    });

    menuSearchSuggestions.classList.add('is-visible');
    menuDishSearch.setAttribute('aria-expanded', 'true');
}

menuDishSearch?.addEventListener('input', updateMenuSearchSuggestions);
menuDishSearch?.addEventListener('focus', updateMenuSearchSuggestions);
syncMenuFilterControls();
updateMenuSearchSuggestions();
document.addEventListener('click', event => {
    if (!event.target.closest('.menu-search-control')) {
        menuSearchSuggestions?.classList.remove('is-visible');
        menuDishSearch?.setAttribute('aria-expanded', 'false');
    }
});
</script>

<!-- DISH CUSTOMIZER MODAL -->
<div class="modal fade" id="customizeDishModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 18px;">
            <div class="modal-header border-0 pb-0">
                <div>
                    <span class="hero-subtitle-tag mb-0">CUSTOMIZE DISH</span>
                    <h5 class="modal-title font-serif fw-bold" id="custFoodTitle">Dish</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="hidden" id="custFoodId">

                <div class="mb-3" id="custSpiceGroup">
                    <label class="form-label small fw-bold text-dark d-block">Spice Level</label>
                    <div class="d-flex gap-2">
                        <?php foreach (['Regular', 'Mild', 'Spicy'] as $sp): ?>
                            <label class="btn btn-sm btn-outline-secondary rounded-pill px-3">
                                <input type="radio" name="cust_spice" value="<?= $sp ?>" class="form-check-input me-1" <?= $sp === 'Regular' ? 'checked' : '' ?>>
                                <?= $sp ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-bold text-dark d-block">Suggested Add-Ons</label>
                    <div class="d-flex flex-column gap-2" id="custAddonsList" style="max-height: 240px; overflow-y: auto;"></div>
                </div>

                <div class="row g-2 align-items-center">
                    <div class="col-4">
                        <label class="form-label small fw-bold text-dark">Quantity</label>
                        <input type="number" id="custQty" class="form-control form-control-bella" min="1" max="20" value="1" oninput="updateCustomizePrice()">
                    </div>
                    <div class="col-8">
                        <label class="form-label small fw-bold text-dark">Allergy / Kitchen Note</label>
                        <input type="text" id="custNote" class="form-control form-control-bella" placeholder="e.g. No peanuts, sauce on side">
                    </div>
                </div>
            </div>
            <div class="modal-footer border-0 pt-0 d-flex justify-content-between align-items-center">
                <div>
                    <small class="text-muted d-block">Item Total</small>
                    <strong class="font-serif fs-5" id="custTotalLabel">₱0.00</strong>
                </div>
                <button type="button" class="btn btn-bella-primary rounded-pill px-4" onclick="submitCustomizedDish()">
                    <i class="bi bi-bag-plus"></i> Add to Bag
                </button>
            </div>
        </div>
    </div>
</div>

<?php include "../includes/footer.php"; ?>
