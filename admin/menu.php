
<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");

$message = "";
$messageType = "success";

$uploadDirectory = __DIR__ . "/../uploads/menu/";
$imageDirectory = "uploads/menu/";

// =====================================
// CREATE UPLOAD FOLDER
// =====================================

if (!is_dir($uploadDirectory)) {
    mkdir($uploadDirectory, 0755, true);
}

// =====================================
// UPLOAD FOOD IMAGE
// =====================================

function menuUploadFoodImage($file, $uploadDirectory)
{
    if (!$file || $file["error"] === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    if ($file["error"] !== UPLOAD_ERR_OK) {
        throw new Exception("Image upload failed.");
    }

    if ($file["size"] > 5 * 1024 * 1024) {
        throw new Exception("Image must not exceed 5MB.");
    }

    $allowedTypes = [
        "image/jpeg" => "jpg",
        "image/png" => "png",
        "image/webp" => "webp"
    ];

    $mimeType = mime_content_type($file["tmp_name"]);

    if (!isset($allowedTypes[$mimeType])) {
        throw new Exception("Only JPG, PNG, and WEBP images are allowed.");
    }

    $fileName = bin2hex(random_bytes(16)) . "." . $allowedTypes[$mimeType];

    $destination = $uploadDirectory . $fileName;

    if (!move_uploaded_file($file["tmp_name"], $destination)) {
        throw new Exception("Unable to save the uploaded image.");
    }

    return $fileName;
}

// =====================================
// DELETE FOOD IMAGE
// =====================================

function menuDeleteFoodImage($image, $uploadDirectory)
{
    if (empty($image)) {
        return;
    }

    $fileName = basename($image);
    $filePath = $uploadDirectory . $fileName;

    if (is_file($filePath)) {
        unlink($filePath);
    }
}

// =====================================
// HANDLE FORM SUBMISSIONS
// =====================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // CHECK CSRF TOKEN
    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals(csrfToken(), $_POST["csrf_token"])
    ) {
        die("Invalid request. Please refresh the page.");
    }

    $action = $_POST["action"] ?? "";

    // Food categories are managed from this page alongside menu items.
    if ($action === "category_add") {
        $categoryName = trim($_POST["category_name"] ?? "");
        $categoryDescription = trim($_POST["category_description"] ?? "");
        if ($categoryName === "") {
            $message = "Category name is required.";
            $messageType = "danger";
        } else {
            try {
                $categoryStmt = $pdo->prepare("INSERT INTO food_categories (category_name, description) VALUES (?, ?)");
                $categoryStmt->execute([$categoryName, $categoryDescription]);
                $message = "Category added successfully.";
            } catch (PDOException $e) {
                $message = $e->getCode() === "23000" ? "This category already exists." : "Unable to add this category.";
                $messageType = "danger";
            }
        }
    }

    elseif ($action === "category_update") {
        $categoryId = (int)($_POST["category_id"] ?? 0);
        $categoryName = trim($_POST["category_name"] ?? "");
        $categoryDescription = trim($_POST["category_description"] ?? "");
        if ($categoryId <= 0 || $categoryName === "") {
            $message = "Please enter a valid category name.";
            $messageType = "danger";
        } else {
            try {
                $categoryStmt = $pdo->prepare("UPDATE food_categories SET category_name = ?, description = ? WHERE category_id = ?");
                $categoryStmt->execute([$categoryName, $categoryDescription, $categoryId]);
                $message = "Category updated successfully.";
            } catch (PDOException $e) {
                $message = $e->getCode() === "23000" ? "That category name is already being used." : "Unable to update this category.";
                $messageType = "danger";
            }
        }
    }

    elseif ($action === "category_delete") {
        $categoryId = (int)($_POST["category_id"] ?? 0);
        $itemCheck = $pdo->prepare("SELECT COUNT(*) FROM menu_items WHERE category_id = ?");
        $itemCheck->execute([$categoryId]);
        if ($categoryId <= 0) {
            $message = "Invalid category.";
            $messageType = "danger";
        } elseif ((int)$itemCheck->fetchColumn() > 0) {
            $message = "This category still has menu items. Move or delete those items before deleting the category.";
            $messageType = "danger";
        } else {
            try {
                $pdo->prepare("DELETE FROM food_categories WHERE category_id = ?")->execute([$categoryId]);
                $message = "Category deleted successfully.";
            } catch (PDOException $e) {
                $message = "Unable to delete this category.";
                $messageType = "danger";
            }
        }
    }

    // =====================================
    // ADD FOOD ITEM
    // =====================================

    if ($action === "add") {

        $categoryId = (int) ($_POST["category_id"] ?? 0);
        $foodName = trim($_POST["food_name"] ?? "");
        $description = trim($_POST["description"] ?? "");
        $price = $_POST["price"] ?? "";
        $ingredients = trim($_POST["ingredients"] ?? "");

        if (
            $categoryId <= 0 ||
            $foodName === "" ||
            !is_numeric($price) ||
            (float) $price < 0 ||
            (float) $price > 99999999.99
        ) {

            $message = "Please enter valid food information.";
            $messageType = "danger";

        } else {

            // CHECK CATEGORY
            $categoryCheck = $pdo->prepare("
                SELECT COUNT(*)
                FROM food_categories
                WHERE category_id = ?
            ");

            $categoryCheck->execute([$categoryId]);

            if (!$categoryCheck->fetchColumn()) {

                $message = "Selected category does not exist.";
                $messageType = "danger";

            } else {

                // CHECK DUPLICATE FOOD NAME
                $duplicateCheck = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM menu_items
                    WHERE food_name = ?
                    AND category_id = ?
                ");

                $duplicateCheck->execute([
                    $foodName,
                    $categoryId
                ]);

                if ($duplicateCheck->fetchColumn() > 0) {

                    $message = "This food item already exists in this category.";
                    $messageType = "danger";

                } else {

                    $uploadedImage = null;

                    try {

                        // UPLOAD IMAGE
                        $uploadedImage = menuUploadFoodImage(
                            $_FILES["image"] ?? null,
                            $uploadDirectory
                        );

                        // INSERT FOOD ITEM
                        $stmt = $pdo->prepare("
                            INSERT INTO menu_items
                            (
                                category_id,
                                food_name,
                                description,
                                price,
                                image,
                                ingredients,
                                availability
                            )
                            VALUES (?, ?, ?, ?, ?, ?, 1)
                        ");

                        $imagePath = $uploadedImage
                            ? $imageDirectory . $uploadedImage
                            : null;

                        $stmt->execute([
                            $categoryId,
                            $foodName,
                            $description,
                            $price,
                            $imagePath,
                            $ingredients
                        ]);

                        $message = "Food item added successfully.";

                    } catch (Exception $e) {

                        if ($uploadedImage) {
                            menuDeleteFoodImage(
                                $uploadedImage,
                                $uploadDirectory
                            );
                        }

                        $message = $e->getMessage();
                        $messageType = "danger";
                    }
                }
            }
        }
    }

    // =====================================
    // UPDATE FOOD ITEM
    // =====================================

    elseif ($action === "update") {

        $foodId = (int) ($_POST["food_id"] ?? 0);
        $categoryId = (int) ($_POST["category_id"] ?? 0);
        $foodName = trim($_POST["food_name"] ?? "");
        $description = trim($_POST["description"] ?? "");
        $price = $_POST["price"] ?? "";
        $ingredients = trim($_POST["ingredients"] ?? "");

        if (
            $foodId <= 0 ||
            $categoryId <= 0 ||
            $foodName === "" ||
            !is_numeric($price) ||
            (float) $price < 0 ||
            (float) $price > 99999999.99
        ) {

            $message = "Please enter valid food information.";
            $messageType = "danger";

        } else {

            // CHECK CATEGORY
            $categoryCheck = $pdo->prepare("
                SELECT COUNT(*)
                FROM food_categories
                WHERE category_id = ?
            ");

            $categoryCheck->execute([$categoryId]);

            if (!$categoryCheck->fetchColumn()) {

                $message = "Selected category does not exist.";
                $messageType = "danger";

            } else {

                // CHECK DUPLICATE FOOD NAME
                // EXCLUDE THE CURRENT FOOD ID

                $duplicateCheck = $pdo->prepare("
                    SELECT COUNT(*)
                    FROM menu_items
                    WHERE food_name = ?
                    AND category_id = ?
                    AND food_id != ?
                ");

                $duplicateCheck->execute([
                    $foodName,
                    $categoryId,
                    $foodId
                ]);

                if ($duplicateCheck->fetchColumn() > 0) {

                    $message = "This food item already exists in this category.";
                    $messageType = "danger";

                } else {

                    $uploadedImage = null;

                    try {

                        // GET EXISTING FOOD IMAGE
                        $check = $pdo->prepare("
                            SELECT image
                            FROM menu_items
                            WHERE food_id = ?
                        ");

                        $check->execute([$foodId]);

                        $oldFood = $check->fetch(PDO::FETCH_ASSOC);

                        if (!$oldFood) {
                            throw new Exception("Food item not found.");
                        }

                        // UPLOAD NEW IMAGE IF PROVIDED
                        $uploadedImage = menuUploadFoodImage(
                            $_FILES["image"] ?? null,
                            $uploadDirectory
                        );

                        // KEEP OLD IMAGE IF NO NEW IMAGE
                        $imagePath = $uploadedImage
                            ? $imageDirectory . $uploadedImage
                            : $oldFood["image"];

                        // UPDATE FOOD ITEM
                        $stmt = $pdo->prepare("
                            UPDATE menu_items
                            SET
                                category_id = ?,
                                food_name = ?,
                                description = ?,
                                price = ?,
                                image = ?,
                                ingredients = ?
                            WHERE food_id = ?
                        ");

                        $stmt->execute([
                            $categoryId,
                            $foodName,
                            $description,
                            $price,
                            $imagePath,
                            $ingredients,
                            $foodId
                        ]);

                        // DELETE OLD IMAGE AFTER SUCCESSFUL UPDATE
                        if ($uploadedImage) {

                            menuDeleteFoodImage(
                                $oldFood["image"],
                                $uploadDirectory
                            );
                        }

                        $message = "Food item updated successfully.";

                    } catch (Exception $e) {

                        if ($uploadedImage) {
                            menuDeleteFoodImage(
                                $uploadedImage,
                                $uploadDirectory
                            );
                        }

                        $message = $e->getMessage();
                        $messageType = "danger";
                    }
                }
            }
        }
    }

    // =====================================
    // DELETE FOOD ITEM
    // =====================================

    elseif ($action === "delete") {

        $foodId = (int) ($_POST["food_id"] ?? 0);

        try {

            // GET FOOD IMAGE
            $check = $pdo->prepare("
                SELECT image
                FROM menu_items
                WHERE food_id = ?
            ");

            $check->execute([$foodId]);

            $food = $check->fetch(PDO::FETCH_ASSOC);

            if (!$food) {
                throw new Exception("Food item not found.");
            }

            // DELETE FOOD
            $stmt = $pdo->prepare("
                DELETE FROM menu_items
                WHERE food_id = ?
            ");

            $stmt->execute([$foodId]);

            // DELETE IMAGE FILE
            menuDeleteFoodImage(
                $food["image"],
                $uploadDirectory
            );

            $message = "Food item deleted successfully.";

        } catch (PDOException $e) {

            $message = "Unable to delete this food item. It may already be used in an order.";
            $messageType = "danger";

        } catch (Exception $e) {

            $message = $e->getMessage();
            $messageType = "danger";
        }
    }

    // =====================================
    // TOGGLE AVAILABILITY
    // =====================================

    elseif ($action === "toggle") {

        $foodId = (int) ($_POST["food_id"] ?? 0);

        $stmt = $pdo->prepare("
            UPDATE menu_items
            SET availability = IF(availability = 1, 0, 1)
            WHERE food_id = ?
        ");

        $stmt->execute([$foodId]);

        $message = $stmt->rowCount() > 0
            ? "Food availability updated."
            : "No changes were made.";

    }
}

// =====================================
// GET ALL CATEGORIES
// =====================================

$categoryStmt = $pdo->query(" 
    SELECT fc.category_id, fc.category_name, fc.description, COUNT(mi.food_id) AS total_items
    FROM food_categories fc
    LEFT JOIN menu_items mi ON mi.category_id = fc.category_id
    GROUP BY fc.category_id, fc.category_name, fc.description
    ORDER BY fc.category_name ASC
 ");

$categories = $categoryStmt->fetchAll(PDO::FETCH_ASSOC);
$adminMenuSearchItems = $pdo->query("
    SELECT m.food_id, m.food_name, m.category_id, c.category_name
    FROM menu_items m
    LEFT JOIN food_categories c ON c.category_id = m.category_id
    ORDER BY m.food_name ASC
")->fetchAll(PDO::FETCH_ASSOC);

// =====================================
// SEARCH AND FILTER
// =====================================

$search = trim($_GET["search"] ?? "");
$filterCategory = (int) ($_GET["category"] ?? 0);

$sql = "
    SELECT
        m.*,
        c.category_name
    FROM menu_items m
    LEFT JOIN food_categories c
        ON m.category_id = c.category_id
    WHERE 1=1
";

$params = [];

if ($filterCategory > 0) {

    $sql .= " AND m.category_id = ?";

    $params[] = $filterCategory;
}

$sql .= " ORDER BY m.food_id DESC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$foods = $stmt->fetchAll(PDO::FETCH_ASSOC);

// =====================================
// ADMIN HEADER
// =====================================

$pageTitle = "Menu Management";
include "../includes/admin_header.php";

?>

<div class="container-fluid py-3">

    <!-- PAGE HEADER -->
    <div class="admin-page-header d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <span class="dashboard-eyebrow">CULINARY CATALOG</span>
            <h2 class="font-serif mb-1">Food Menu Management</h2>
            <p class="text-muted mb-0 small">Add, update, and organize dishes available for dine-in and pre-orders.</p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <span class="badge bg-light text-dark border px-3 py-2 rounded-pill fw-semibold">
                <i class="bi bi-egg-fried me-1"></i> <?= count($foods) ?> Dish<?= count($foods) === 1 ? '' : 'es' ?>
            </span>
        </div>
    </div>


    <!-- MESSAGE -->

    <?php if ($message !== ""): ?>

        <div class="alert alert-<?php echo e($messageType); ?> alert-dismissible fade show">

            <?php echo e($message); ?>

            <button
                type="button"
                class="btn-close"
                data-bs-dismiss="alert"
            ></button>

        </div>

    <?php endif; ?>

    <!-- FOOD CATEGORIES: manage categories without leaving Menu Management -->
    <section class="card shadow-sm mb-4" id="categories">
        <div class="card-body">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <div>
                    <h4 class="font-serif mb-1"><i class="bi bi-tags me-2"></i>Food Categories</h4>
                    <p class="text-muted small mb-0">Create and organize the sections used by your dishes.</p>
                </div>
                <span class="badge bg-light text-dark border rounded-pill px-3 py-2"><?= count($categories) ?> Categories</span>
            </div>
            <form method="POST" class="row g-2 align-items-end mb-3">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="category_add">
                <div class="col-md-4">
                    <label class="form-label" for="newCategoryName">Category name</label>
                    <input id="newCategoryName" type="text" name="category_name" class="form-control" maxlength="100" placeholder="e.g. Main Course" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label" for="newCategoryDescription">Description</label>
                    <input id="newCategoryDescription" type="text" name="category_description" class="form-control" placeholder="Short description (optional)">
                </div>
                <div class="col-md-2 d-grid">
                    <button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg me-1"></i>Add Category</button>
                </div>
            </form>
            <div class="row g-3">
                <?php if (!$categories): ?>
                    <div class="col-12 text-muted small">No categories yet. Add one above to start organizing dishes.</div>
                <?php endif; ?>
                <?php foreach ($categories as $category): ?>
                    <div class="col-sm-6 col-xl-4">
                        <div class="border rounded-3 p-3 h-100 d-flex flex-column">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <div>
                                    <h5 class="mb-1"><?= e($category['category_name']) ?></h5>
                                    <p class="text-muted small mb-2"><?= e($category['description'] ?: 'No description provided.') ?></p>
                                </div>
                                <span class="badge bg-light text-dark border text-nowrap"><?= (int)$category['total_items'] ?> dishes</span>
                            </div>
                            <div class="d-flex gap-2 mt-auto pt-2">
                                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editMenuCategory<?= (int)$category['category_id'] ?>"><i class="bi bi-pencil me-1"></i>Edit</button>
                                <form method="POST" class="m-0" data-confirm="Delete this category? Categories with dishes cannot be deleted." data-confirm-title="Delete category?" data-confirm-text="Delete" data-confirm-variant="danger">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="action" value="category_delete">
                                    <input type="hidden" name="category_id" value="<?= (int)$category['category_id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-danger" aria-label="Delete <?= e($category['category_name']) ?>"><i class="bi bi-trash"></i></button>
                                </form>
                                <a class="btn btn-sm btn-outline-secondary ms-auto" href="menu.php?category=<?= (int)$category['category_id'] ?>"><i class="bi bi-funnel me-1"></i>View dishes</a>
                            </div>
                        </div>
                    </div>
                    <div class="modal fade" id="editMenuCategory<?= (int)$category['category_id'] ?>" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog"><div class="modal-content">
                            <form method="POST">
                                <div class="modal-header"><h5 class="modal-title">Edit Category</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                                <div class="modal-body">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="action" value="category_update">
                                    <input type="hidden" name="category_id" value="<?= (int)$category['category_id'] ?>">
                                    <label class="form-label">Category name</label>
                                    <input type="text" name="category_name" class="form-control mb-3" maxlength="100" value="<?= e($category['category_name']) ?>" required>
                                    <label class="form-label">Description</label>
                                    <textarea name="category_description" class="form-control" rows="3"><?= e($category['description'] ?? '') ?></textarea>
                                </div>
                                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save Changes</button></div>
                            </form>
                        </div></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>


    <!-- ================================= -->
    <!-- ADD FOOD ITEM -->
    <!-- ================================= -->

    <div class="card shadow-sm mb-4">

        <div class="card-body">

            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
                <h5 class="mb-0">Add New Food Item</h5>
            </div>

            <form method="POST" enctype="multipart/form-data">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?php echo e(csrfToken()); ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="add"
                >

                <div class="row">

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Food Name
                        </label>

                        <input
                            type="text"
                            name="food_name"
                            class="form-control"
                            placeholder="Example: Chicken Adobo"
                            maxlength="150"
                            required
                        >

                    </div>

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Category
                        </label>

                        <select
                            name="category_id"
                            class="form-select"
                            required
                        >

                            <option value="">
                                Select Category
                            </option>

                            <?php foreach ($categories as $category): ?>

                                <option value="<?php echo e($category["category_id"]); ?>">

                                    <?php echo e($category["category_name"]); ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Price (&#8369;)
                        </label>

                        <input
                            type="number"
                            name="price"
                            class="form-control"
                            placeholder="Example: 150.00"
                            min="0"
                            max="99999999.99"
                            step="0.01"
                            required
                        >

                    </div>

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Food Image
                        </label>

                        <input
                            type="file"
                            name="image"
                            class="form-control"
                            accept=".jpg,.jpeg,.png,.webp"
                        >

                        <small class="text-muted">
                            JPG, PNG, or WEBP. Maximum 5MB.
                        </small>

                    </div>

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Description
                        </label>

                        <textarea
                            name="description"
                            class="form-control"
                            rows="3"
                            placeholder="Describe the food item."
                        ></textarea>

                    </div>

                    <div class="col-md-6 mb-3">

                        <label class="form-label">
                            Ingredients
                        </label>

                        <textarea
                            name="ingredients"
                            class="form-control"
                            rows="3"
                            placeholder="Example: Chicken, soy sauce, garlic, vinegar."
                        ></textarea>

                    </div>

                    <div class="col-12">

                        <button
                            type="submit"
                            class="btn btn-success"
                            <?php echo empty($categories) ? "disabled" : ""; ?>
                        >
                            Add Food Item
                        </button>

                        <?php if (empty($categories)): ?>

                            <small class="text-danger ms-2">
                                Add a category first.
                            </small>

                        <?php endif; ?>

                    </div>

                </div>

            </form>

        </div>

    </div>

    <!-- ================================= -->
    <!-- MENU SEARCH -->
    <!-- ================================= -->

    <div class="card shadow-sm mb-4 admin-control-panel">

        <div class="card-body admin-menu-search-panel">
            <div class="admin-menu-search-main">
                <label class="form-label fw-bold mb-2" for="adminMenuSearch">Search menu items</label>
                <div class="admin-menu-search-control">
                    <div class="input-group admin-menu-search-input-group">
                        <span class="input-group-text" aria-hidden="true"><i class="bi bi-search"></i></span>
                        <input
                            type="text"
                            id="adminMenuSearch"
                            class="form-control"
                            placeholder="Start typing a dish name..."
                            value="<?= e($search) ?>"
                            autocomplete="off"
                            aria-controls="adminMenuSearchSuggestions"
                            aria-expanded="false"
                        >
                        <button type="button" id="adminMenuSearchClear" class="btn admin-menu-search-clear <?= $search === '' ? 'd-none' : '' ?>" aria-label="Clear search" title="Clear search">
                            <i class="bi bi-x-circle-fill" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div id="adminMenuSearchSuggestions" class="admin-menu-search-suggestions" role="listbox" aria-label="Matching menu items"></div>
                </div>
                <small class="admin-menu-search-hint">Search by dish name. Matching items update as you type.</small>
            </div>
        </div>

    </div>


    <!-- ================================= -->
    <!-- FOOD MENU LIST (CARDS / KANBAN / TABLE) -->
    <!-- ================================= -->

    <div class="d-flex justify-content-end mb-3">
        <div class="btn-group btn-group-sm shadow-sm" role="group" aria-label="Menu view switcher">
            <button type="button" class="btn btn-outline-secondary active" id="btnMenuCards" onclick="switchMenuView('cards')">
                <i class="bi bi-grid-fill"></i> Cards
            </button>
            <button type="button" class="btn btn-outline-secondary" id="btnMenuKanban" onclick="switchMenuView('kanban')">
                <i class="bi bi-kanban"></i> Kanban
            </button>
            <button type="button" class="btn btn-outline-secondary" id="btnMenuTable" onclick="switchMenuView('table')">
                <i class="bi bi-table"></i> Table
            </button>
        </div>
    </div>

    <div id="adminMenuNoLiveResults" class="card border-0 shadow-sm p-5 text-center text-muted mb-4" style="display: none;">
        <i class="bi bi-search fs-1 mb-2" aria-hidden="true"></i>
        <h6>No food items match that search.</h6>
        <p class="small mb-0">Try another name or choose a different category.</p>
    </div>

    <!-- 1. CARDS VIEW -->
    <div id="menuCardsView" class="mb-4">
        <?php if (count($foods) > 0): ?>
            <div class="row g-3">
                <?php foreach ($foods as $food): ?>
                    <?php
                    $isAvail = ((int)$food["availability"] === 1);
                    $imgUrl = getFoodImageUrl($food["image"] ?? null);
                    ?>
                                    <div class="col-sm-6 col-lg-4 col-xxl-3 admin-menu-item" data-food-name="<?= e($food["food_name"]) ?>">
                        <div class="card h-100 border-0 shadow-sm overflow-hidden d-flex flex-column" style="border-radius: 14px;">
                            <div class="position-relative" style="height: 170px; background: #f3efe8;">
                                <img src="<?= e($imgUrl) ?>" alt="<?= e($food["food_name"]) ?>" class="w-100 h-100" style="object-fit: cover;">
                                <span class="badge bg-white text-dark border position-absolute top-0 start-0 m-2 fw-bold">
                                    #<?= (int)$food["food_id"] ?>
                                </span>
                                <span class="badge position-absolute top-0 end-0 m-2 <?= $isAvail ? 'bg-success' : 'bg-danger' ?>">
                                    <?= $isAvail ? 'Available' : 'Sold Out' ?>
                                </span>
                            </div>
                            <div class="card-body p-3 d-flex flex-column flex-grow-1">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <span class="text-uppercase fw-bold text-muted" style="font-size: 11px; letter-spacing: .8px;">
                                        <?= e($food["category_name"] ?? "Uncategorized") ?>
                                    </span>
                                    <span class="fw-bold text-success fs-6">
                                        &#8369;<?= number_format((float)$food["price"], 2) ?>
                                    </span>
                                </div>
                                <h6 class="fw-bold text-dark mb-1 text-truncate" title="<?= e($food["food_name"]) ?>">
                                    <?= e($food["food_name"]) ?>
                                </h6>
                                <p class="text-muted small mb-3 flex-grow-1" style="display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden;">
                                    <?= e($food["description"] ?: "No description provided.") ?>
                                </p>
                                <div class="pt-2 border-top d-flex gap-2">
                                    <button type="button" class="btn btn-sm btn-primary flex-grow-1" data-bs-toggle="modal" data-bs-target="#editFood<?= (int)$food["food_id"] ?>">
                                        <i class="bi bi-pencil me-1"></i>Edit
                                    </button>
                                    <form method="POST" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="food_id" value="<?= (int)$food["food_id"] ?>">
                                        <button type="submit" class="btn btn-sm <?= $isAvail ? 'btn-outline-danger' : 'btn-outline-success' ?>" title="<?= $isAvail ? 'Mark sold out on customer menu' : 'Make available on customer menu' ?>">
                                            <i class="bi <?= $isAvail ? 'bi-x-circle' : 'bi-check-circle' ?> me-1"></i><?= $isAvail ? 'Sold Out' : 'Make Available' ?>
                                        </button>
                                    </form>
                                    <form method="POST" class="d-inline" data-confirm="Are you sure you want to delete this food item?" data-confirm-title="Delete menu item?" data-confirm-text="Delete" data-confirm-variant="danger">
                                        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="food_id" value="<?= (int)$food["food_id"] ?>">
                                        <button type="submit" class="btn btn-sm btn-danger" title="Delete">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php else: ?>
            <div class="card border-0 shadow-sm p-5 text-center text-muted">
                <i class="bi bi-egg-fried fs-1 mb-2"></i>
                <h6>No food items found. Add your first food item.</h6>
            </div>
        <?php endif; ?>
    </div>

    <!-- 2. KANBAN VIEW (BY CATEGORY) -->
    <div id="menuKanbanView" class="mb-4" style="display:none;">
        <?php
        $kanbanCols = [];
        foreach ($categories as $cat) {
            $kanbanCols[(int)$cat["category_id"]] = [
                "title" => $cat["category_name"],
                "items" => []
            ];
        }
        $uncategorizedItems = [];
        foreach ($foods as $f) {
            $cid = (int)($f["category_id"] ?? 0);
            if ($cid > 0 && isset($kanbanCols[$cid])) {
                $kanbanCols[$cid]["items"][] = $f;
            } else {
                $uncategorizedItems[] = $f;
            }
        }
        if (!empty($uncategorizedItems)) {
            $kanbanCols[0] = ["title" => "Uncategorized", "items" => $uncategorizedItems];
        }
        if ($filterCategory > 0 && isset($kanbanCols[$filterCategory])) {
            $kanbanCols = [$filterCategory => $kanbanCols[$filterCategory]];
        }
        ?>
        <div class="kanban-board">
            <?php foreach ($kanbanCols as $col): ?>
                <div class="kanban-column">
                    <div class="kanban-header border-top border-4 border-success">
                        <h6 class="mb-0 fw-bold"><?= e($col["title"]) ?></h6>
                        <span class="badge rounded-pill bg-primary px-2 py-1"><?= count($col["items"]) ?></span>
                    </div>
                    <div class="kanban-cards">
                        <?php if (empty($col["items"])): ?>
                            <div class="text-center py-4 text-muted small">No dishes in this category</div>
                        <?php endif; ?>
                        <?php foreach ($col["items"] as $food): ?>
                            <?php
                            $isAvail = ((int)$food["availability"] === 1);
                            $imgUrl = getFoodImageUrl($food["image"] ?? null);
                            ?>
                            <div class="kanban-card admin-menu-item" data-food-name="<?= e($food["food_name"]) ?>">
                                <div class="d-flex align-items-center gap-2 mb-2">
                                    <img src="<?= e($imgUrl) ?>" alt="<?= e($food["food_name"]) ?>" class="rounded" style="width: 48px; height: 48px; object-fit: cover;">
                                    <div class="min-w-0 flex-grow-1">
                                        <div class="fw-bold text-dark text-truncate" title="<?= e($food["food_name"]) ?>">
                                            <?= e($food["food_name"]) ?>
                                        </div>
                                        <div class="d-flex align-items-center gap-2 small">
                                            <span class="text-success fw-bold">&#8369;<?= number_format((float)$food["price"], 2) ?></span>
                                            <span class="badge <?= $isAvail ? 'bg-success-subtle text-success border border-success' : 'bg-danger-subtle text-danger border border-danger' ?>" style="font-size: 10px;">
                                                <?= $isAvail ? 'Available' : 'Sold Out' ?>
                                            </span>
                                        </div>
                                    </div>
                                </div>
                                <div class="d-flex justify-content-between align-items-center pt-2 border-top mt-2 gap-1">
                                    <span class="text-muted small">#<?= (int)$food["food_id"] ?></span>
                                    <div class="d-flex gap-1">
                                        <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editFood<?= (int)$food["food_id"] ?>">
                                            Edit
                                        </button>
                                        <form method="POST" class="d-inline">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="food_id" value="<?= (int)$food["food_id"] ?>">
                                            <button type="submit" class="btn btn-sm <?= $isAvail ? 'btn-outline-danger' : 'btn-outline-success' ?>" title="<?= $isAvail ? 'Mark sold out on customer menu' : 'Make available on customer menu' ?>">
                                                <i class="bi <?= $isAvail ? 'bi-x-circle' : 'bi-check-circle' ?>"></i>
                                            </button>
                                        </form>
                                        <form method="POST" class="d-inline" data-confirm="Are you sure you want to delete this food item?" data-confirm-title="Delete menu item?" data-confirm-text="Delete" data-confirm-variant="danger">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="food_id" value="<?= (int)$food["food_id"] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" title="Delete">
                                                <i class="bi bi-trash"></i>
                                            </button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- 3. TABLE VIEW -->
    <div id="menuTableView" class="card shadow-sm" style="display:none;">

        <div class="card-body">

            <h5 class="mb-3">
                Food Menu List
            </h5>

            <div class="table-responsive">

                <table class="table table-hover align-middle">

                    <thead>

                        <tr>
                            <th>ID</th>
                            <th>Image</th>
                            <th>Food Name</th>
                            <th>Category</th>
                            <th>Price</th>
                            <th>Availability</th>
                            <th>Actions</th>
                        </tr>

                    </thead>

                    <tbody>

                        <?php if (count($foods) > 0): ?>

                            <?php foreach ($foods as $food): ?>

                                <?php $isAvail = ((int)$food["availability"] === 1); ?>

                                <tr class="admin-menu-item" data-food-name="<?= e($food["food_name"]) ?>">

                                    <td>
                                        <?php echo e($food["food_id"]); ?>
                                    </td>

                                    <td>

                                        <img
                                            src="<?php echo e(getFoodImageUrl($food["image"] ?? null)); ?>"
                                            alt="Food Image"
                                            width="65"
                                            height="55"
                                            style="object-fit: cover; border-radius: 6px;"
                                        >

                                    </td>

                                    <td>
                                        <strong>
                                            <?php echo e($food["food_name"]); ?>
                                        </strong>
                                    </td>

                                    <td>
                                        <?php echo e($food["category_name"] ?? "Uncategorized"); ?>
                                    </td>

                                    <td>
                                        &#8369;<?php echo number_format((float) $food["price"], 2); ?>
                                    </td>

                                    <td>

                                        <?php if ($isAvail): ?>

                                            <span class="badge bg-success">
                                                Available
                                            </span>

                                        <?php else: ?>

                                            <span class="badge bg-danger">
                                                Sold Out
                                            </span>

                                        <?php endif; ?>

                                    </td>

                                    <td>

                                        <!-- EDIT BUTTON -->

                                        <button
                                            type="button"
                                            class="btn btn-sm btn-primary"
                                            data-bs-toggle="modal"
                                            data-bs-target="#editFood<?php echo e($food["food_id"]); ?>"
                                        >
                                            Edit
                                        </button>


                                        <!-- TOGGLE AVAILABILITY -->

                                        <form method="POST" class="d-inline">

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?php echo e(csrfToken()); ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="toggle"
                                            >

                                            <input
                                                type="hidden"
                                                name="food_id"
                                                value="<?php echo e($food["food_id"]); ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-sm <?= $isAvail ? 'btn-outline-danger' : 'btn-outline-success' ?>"
                                                title="<?= $isAvail ? 'Mark sold out on customer menu' : 'Make available on customer menu' ?>"
                                            >
                                                <?= $isAvail ? 'Mark Sold Out' : 'Make Available' ?>
                                            </button>

                                        </form>


                                        <!-- DELETE BUTTON -->

                                        <form
                                            method="POST"
                                            class="d-inline"
                                            data-confirm="Are you sure you want to delete this food item?" data-confirm-title="Delete menu item?" data-confirm-text="Delete" data-confirm-variant="danger"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?php echo e(csrfToken()); ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="delete"
                                            >

                                            <input
                                                type="hidden"
                                                name="food_id"
                                                value="<?php echo e($food["food_id"]); ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-sm btn-danger"
                                            >
                                                Delete
                                            </button>

                                        </form>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php else: ?>

                            <tr>

                                <td colspan="7" class="text-center text-muted py-4">
                                    No food items found. Add your first food item.
                                </td>

                            </tr>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    </div>


    <!-- ================================= -->
    <!-- EDIT FOOD MODALS -->
    <!-- ================================= -->

    <?php foreach ($foods as $food): ?>

        <div
            class="modal fade"
            id="editFood<?php echo e($food["food_id"]); ?>"
            tabindex="-1"
            aria-hidden="true"
        >

            <div class="modal-dialog modal-lg">

                <div class="modal-content">

                    <form method="POST" enctype="multipart/form-data">

                        <div class="modal-header">

                            <h5 class="modal-title">
                                Edit Food Item
                            </h5>

                            <button
                                type="button"
                                class="btn-close"
                                data-bs-dismiss="modal"
                            ></button>

                        </div>

                        <div class="modal-body">

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?php echo e(csrfToken()); ?>"
                            >

                            <input
                                type="hidden"
                                name="action"
                                value="update"
                            >

                            <input
                                type="hidden"
                                name="food_id"
                                value="<?php echo e($food["food_id"]); ?>"
                            >

                            <div class="row">

                                <div class="col-md-6 mb-3">

                                    <label class="form-label">
                                        Food Name
                                    </label>

                                    <input
                                        type="text"
                                        name="food_name"
                                        class="form-control"
                                        maxlength="150"
                                        value="<?php echo e($food["food_name"]); ?>"
                                        required
                                    >

                                </div>

                                <div class="col-md-6 mb-3">

                                    <label class="form-label">
                                        Category
                                    </label>

                                    <select
                                        name="category_id"
                                        class="form-select"
                                        required
                                    >

                                        <?php foreach ($categories as $category): ?>

                                            <option
                                                value="<?php echo e($category["category_id"]); ?>"
                                                <?php echo $food["category_id"] == $category["category_id"] ? "selected" : ""; ?>
                                            >

                                                <?php echo e($category["category_name"]); ?>

                                            </option>

                                        <?php endforeach; ?>

                                    </select>

                                </div>

                                <div class="col-md-6 mb-3">

                                    <label class="form-label">
                                        Price (&#8369;)
                                    </label>

                                    <input
                                        type="number"
                                        name="price"
                                        class="form-control"
                                        min="0"
                                        max="99999999.99"
                                        step="0.01"
                                        value="<?php echo e($food["price"]); ?>"
                                        required
                                    >

                                </div>

                                <div class="col-md-6 mb-3">

                                    <label class="form-label">
                                        Change Food Image
                                    </label>

                                    <input
                                        type="file"
                                        name="image"
                                        class="form-control"
                                        accept=".jpg,.jpeg,.png,.webp"
                                    >

                                </div>

                                <div class="col-md-12 mb-3">

                                    <label class="form-label">
                                        Description
                                    </label>

                                    <textarea
                                        name="description"
                                        class="form-control"
                                        rows="3"
                                    ><?php echo e($food["description"] ?? ""); ?></textarea>

                                </div>

                                <div class="col-md-12 mb-3">

                                    <label class="form-label">
                                        Ingredients
                                    </label>

                                    <textarea
                                        name="ingredients"
                                        class="form-control"
                                        rows="3"
                                    ><?php echo e($food["ingredients"] ?? ""); ?></textarea>
                                </div>

                                <?php if (!empty($food["image"])): ?>

                                    <div class="col-12 mb-3">

                                        <label class="form-label">
                                            Current Image
                                        </label>

                                        <br>

                                        <img
                                            src="<?php echo e(getFoodImageUrl($food["image"])); ?>"
                                            alt="Current Food Image"
                                            width="120"
                                            style="border-radius: 8px; object-fit: cover;"
                                        >

                                    </div>

                                <?php endif; ?>

                            </div>

                        </div>

                        <div class="modal-footer">

                            <button
                                type="button"
                                class="btn btn-secondary"
                                data-bs-dismiss="modal"
                            >
                                Cancel
                            </button>

                            <button
                                type="submit"
                                class="btn btn-success"
                            >
                                Save Changes
                            </button>

                        </div>

                    </form>

                </div>

            </div>

        </div>

    <?php endforeach; ?>

</div>

</div>
</div>

<script>
function switchMenuView(view) {
    const views = {
        cards: { el: document.getElementById('menuCardsView'), btn: document.getElementById('btnMenuCards') },
        kanban: { el: document.getElementById('menuKanbanView'), btn: document.getElementById('btnMenuKanban') },
        table: { el: document.getElementById('menuTableView'), btn: document.getElementById('btnMenuTable') }
    };
    const active = views[view] ? view : 'cards';
    Object.entries(views).forEach(([k, item]) => {
        const isCurrent = (k === active);
        if (item.el) item.el.style.display = isCurrent ? '' : 'none';
        if (item.btn) item.btn.classList.toggle('active', isCurrent);
    });
    localStorage.setItem('admin_menu_view', active);
}

document.addEventListener('DOMContentLoaded', () => {
    const saved = localStorage.getItem('admin_menu_view');
    switchMenuView(['cards', 'kanban', 'table'].includes(saved) ? saved : 'cards');
});

const adminMenuSearchItems = <?= json_encode($adminMenuSearchItems, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
const adminMenuSearch = document.getElementById('adminMenuSearch');
const adminMenuSearchClear = document.getElementById('adminMenuSearchClear');
const adminMenuSuggestions = document.getElementById('adminMenuSearchSuggestions');
const adminMenuNoResults = document.getElementById('adminMenuNoLiveResults');

function updateAdminMenuSearch() {
    if (!adminMenuSearch || !adminMenuSuggestions) return;
    const query = adminMenuSearch.value.trim().toLocaleLowerCase();
    const matchingItems = query
        ? adminMenuSearchItems.filter(item => String(item.food_name).toLocaleLowerCase().startsWith(query)).slice(0, 8)
        : [];

    adminMenuSuggestions.replaceChildren();
    let visibleCount = 0;
    document.querySelectorAll('.admin-menu-item').forEach(item => {
        const matches = !query || item.dataset.foodName.toLocaleLowerCase().startsWith(query);
        item.classList.toggle('d-none', !matches);
        if (matches) visibleCount++;
    });
    document.querySelectorAll('.kanban-column').forEach(column => {
        const hasVisibleItem = column.querySelector('.admin-menu-item:not(.d-none)');
        column.classList.toggle('d-none', !hasVisibleItem);
    });
    if (adminMenuNoResults) adminMenuNoResults.style.display = visibleCount ? 'none' : '';

    if (!matchingItems.length) {
        adminMenuSuggestions.classList.remove('is-visible');
        adminMenuSearch.setAttribute('aria-expanded', 'false');
        return;
    }

    matchingItems.forEach(item => {
        const option = document.createElement('button');
        option.type = 'button';
        option.className = 'admin-menu-search-suggestion';
        option.setAttribute('role', 'option');
        const name = document.createElement('span');
        name.className = 'fw-semibold text-dark';
        name.textContent = item.food_name;
        const category = document.createElement('small');
        category.className = 'text-muted';
        category.textContent = item.category_name || 'Uncategorized';
        option.append(name, category);
        option.addEventListener('click', () => {
            adminMenuSearch.value = item.food_name;
            adminMenuSearchClear?.classList.remove('d-none');
            updateAdminMenuSearch();
            adminMenuSuggestions.classList.remove('is-visible');
            adminMenuSearch.setAttribute('aria-expanded', 'false');
        });
        adminMenuSuggestions.appendChild(option);
    });
    adminMenuSuggestions.classList.add('is-visible');
    adminMenuSearch.setAttribute('aria-expanded', 'true');
}

adminMenuSearch?.addEventListener('input', () => {
    adminMenuSearchClear?.classList.toggle('d-none', !adminMenuSearch.value);
    updateAdminMenuSearch();
});
adminMenuSearch?.addEventListener('focus', updateAdminMenuSearch);
adminMenuSearchClear?.addEventListener('click', () => {
    if (!adminMenuSearch) return;
    adminMenuSearch.value = '';
    adminMenuSearchClear.classList.add('d-none');
    updateAdminMenuSearch();
    adminMenuSuggestions?.classList.remove('is-visible');
    adminMenuSearch.setAttribute('aria-expanded', 'false');
    adminMenuSearch.focus();
});
document.addEventListener('click', event => {
    if (!event.target.closest('.admin-menu-search-control')) {
        adminMenuSuggestions?.classList.remove('is-visible');
        adminMenuSearch?.setAttribute('aria-expanded', 'false');
    }
});
updateAdminMenuSearch();
</script>

</body>
</html>

