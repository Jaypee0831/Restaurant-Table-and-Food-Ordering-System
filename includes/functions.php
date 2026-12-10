
<?php

if (session_status() === PHP_SESSION_NONE) {

    $secure = !empty($_SERVER['HTTPS']) &&
              $_SERVER['HTTPS'] !== 'off';

    session_set_cookie_params([
        'httponly' => true,
        'secure' => $secure,
        'samesite' => 'Lax'
    ]);

    session_start();
}

// Check if user is logged in
function isLoggedIn() {
    if (!isset($_SESSION['user_id'])) {
        return false;
    }

    // A customer may be removed or deactivated while their browser session is
    // still open. Validate once per request so stale sessions cannot continue
    // loading pages with an account that is no longer active.
    global $pdo;
    if (!($pdo instanceof PDO)) {
        return true;
    }

    static $validatedUserId = null;
    static $validatedStatus = false;
    $userId = (int)$_SESSION['user_id'];
    if ($validatedUserId === $userId) {
        return $validatedStatus;
    }

    $validatedUserId = $userId;
    $stmt = $pdo->prepare("SELECT role, account_status FROM users WHERE user_id = ? LIMIT 1");
    $stmt->execute([$userId]);
    $account = $stmt->fetch(PDO::FETCH_ASSOC);
    $validatedStatus = $account
        && ($account['account_status'] ?? '') === 'active'
        && ($account['role'] ?? '') === ($_SESSION['role'] ?? '');

    if (!$validatedStatus) {
        $_SESSION = [];
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    return (bool)$validatedStatus;
}

// Check user role
function hasRole($role) {
    return isLoggedIn() &&
           isset($_SESSION['role']) &&
           $_SESSION['role'] === $role;
}

// Protect pages from unauthorized access
function requireRole($role) {

    if (!isLoggedIn()) {
       $loginPath = $role === "admin"
           ? "/Restaurant%20Management%20%26%20Table%20Reservation/admin/login.php"
           : "/Restaurant%20Management%20%26%20Table%20Reservation/auth/login.php";
       header("Location: " . $loginPath);
        exit;
    }

    if (!hasRole($role)) {
        http_response_code(403);
        exit("Access denied. You are not authorized to view this page.");
    }
}

// Generate CSRF token
function csrfToken() {

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function isValidMobileNumber(?string $phone, bool $required = false): bool {
    $phone = trim((string)$phone);
    if ($phone === '') return !$required;
    return preg_match('/^[0-9]{11}$/D', $phone) === 1;
}

function nameContainsNumbers(string $name): bool {
    return preg_match('/\p{N}/u', $name) === 1;
}

function isStrongPassword(string $password): bool {
    $length = function_exists('mb_strlen') ? mb_strlen($password) : strlen($password);
    return $length >= 8
        && preg_match('/[A-Z]/', $password) === 1
        && preg_match('/[0-9]/', $password) === 1
        && preg_match('/[^A-Za-z0-9\s]/', $password) === 1;
}

/** Sum paid revenue while excluding payments tied to cancelled orders/reservations. */
function getCollectedRevenue(PDO $pdo, ?string $startDate = null, ?string $endDate = null, ?string $onDate = null): float {
    $sql = "SELECT COALESCE(SUM(p.amount), 0)
        FROM payments p
        LEFT JOIN orders o ON o.order_id = p.order_id
        LEFT JOIN reservations r ON r.reservation_id = p.reservation_id
        WHERE p.payment_status = 'paid'
          AND ((p.order_id IS NOT NULL AND o.order_status <> 'cancelled')
            OR (p.order_id IS NULL AND (p.reservation_id IS NULL OR r.reservation_status NOT IN ('cancelled', 'rejected'))))";
    $params = [];
    if ($onDate !== null) {
        $sql .= " AND DATE(COALESCE(p.payment_date, p.created_at)) = ?";
        $params[] = $onDate;
    } elseif ($startDate !== null && $endDate !== null) {
        $sql .= " AND DATE(COALESCE(p.payment_date, p.created_at)) BETWEEN ? AND ?";
        $params[] = $startDate;
        $params[] = $endDate;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (float)$stmt->fetchColumn();
}

/**
 * Send a simple pre‑order email containing a one‑time link.
 * This is a placeholder – in production replace with proper PHPMailer usage.
 */
function sendPreorderEmail(string $toEmail, int $reservationId, string $token): void {
    $link = "https://{$_SERVER['HTTP_HOST']}/Restaurant%20Management%20%26%20Table%20Reservation/customer/order.php?token=$token";
    $subject = "Your reservation #$reservationId – place your pre‑order whenever you’re ready";
    $message = "Dear guest,\n\nThank you for reserving a table with us. You can place your pre‑order using the link below (valid for 7 days):\n\n$link\n\nBest regards,\nRestaurant Team";
    // Simple mail() fallback – replace with PHPMailer if configured.
    @mail($toEmail, $subject, $message);
}

/**
 * Validate a reservation token and return the associated reservation ID.
 */
function validateReservationToken(string $token): ?int {
    global $pdo;
    $stmt = $pdo->prepare("SELECT reservation_id, expires_at FROM reservation_tokens WHERE token = ?");
    $stmt->execute([$token]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($row && strtotime($row['expires_at']) >= time()) {
        // Token is valid – optionally delete it to make one‑time use.
        $pdo->prepare("DELETE FROM reservation_tokens WHERE token = ?")->execute([$token]);
        return (int)$row['reservation_id'];
    }
    return null;
}



// Verify CSRF token
function verifyCsrfToken() {

    if (
        !isset($_POST['csrf_token']) ||
        !isset($_SESSION['csrf_token']) ||
        !hash_equals(
            $_SESSION['csrf_token'],
            $_POST['csrf_token']
        )
    ) {
        http_response_code(403);
        exit("Invalid security token. Please reload the page.");
    }
}

// Escape output to prevent HTML injection
function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        'UTF-8'
    );
}

/**
 * Safely resolves and returns the absolute web URL for a food image.
 * Handles:
 * - Empty / null: returns high-quality fallback food photo
 * - External URLs (http/https): returns as-is
 * - Clean filenames ('abc.jpg'): maps to /uploads/menu/abc.jpg
 * - Paths already starting with 'uploads/': correctly prefixes root base URL without doubling
 * - Accidental doubled prefixes ('uploads/menu/uploads/menu/...')
 */
function getFoodImageUrl($imagePath) {
    $base = "/Restaurant%20Management%20%26%20Table%20Reservation";
    $fallback = "https://images.unsplash.com/photo-1546069901-ba9599a7e63c?w=500&auto=format&fit=crop&q=80";

    if (empty($imagePath)) {
        return $fallback;
    }

    $imagePath = trim((string)$imagePath);
    if ($imagePath === "") {
        return $fallback;
    }

    if (str_starts_with($imagePath, "http://") || str_starts_with($imagePath, "https://")) {
        return $imagePath;
    }

    $clean = ltrim($imagePath, "/\\");

    // Remove any accidental repeated "uploads/menu/" prefixes
    while (str_starts_with($clean, "uploads/menu/uploads/menu/")) {
        $clean = substr($clean, 13);
    }

    if (str_starts_with($clean, "uploads/")) {
        return $base . "/" . $clean;
    }

    return $base . "/uploads/menu/" . $clean;
}

/**
 * Ensure new feature columns and tables exist once per session.
 */
function ensureUniqueFeaturesSchema(PDO $pdo): void {
    if (!empty($_SESSION['_schema_v9_ok'])) return;
    try {
        $pdo->exec("ALTER TABLE users ADD COLUMN IF NOT EXISTS staff_on_duty TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN IF NOT EXISTS staff_on_duty_since DATETIME NULL");
        $pdo->exec("ALTER TABLE reservations ADD COLUMN IF NOT EXISTS dietary_tags VARCHAR(255) NULL AFTER occasion_message");
        $pdo->exec("ALTER TABLE reservations ADD COLUMN IF NOT EXISTS reminder_sent_at DATETIME NULL");
        $pdo->exec("ALTER TABLE orders ADD COLUMN IF NOT EXISTS dietary_tags VARCHAR(255) NULL AFTER order_status, ADD COLUMN IF NOT EXISTS order_notes TEXT NULL AFTER dietary_tags, ADD COLUMN IF NOT EXISTS prepared_by INT NULL AFTER order_notes, ADD COLUMN IF NOT EXISTS prepared_by_name VARCHAR(100) NULL AFTER prepared_by");
        $pdo->exec("ALTER TABLE payments ADD COLUMN IF NOT EXISTS refund_reason VARCHAR(255) NULL AFTER reference_number, ADD COLUMN IF NOT EXISTS refunded_by INT NULL AFTER refund_reason, ADD COLUMN IF NOT EXISTS refunded_at DATETIME NULL AFTER refunded_by");
        $pdo->exec("CREATE TABLE IF NOT EXISTS customer_favorites (user_id INT NOT NULL, food_id INT NOT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (user_id, food_id)) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (log_id INT AUTO_INCREMENT PRIMARY KEY, user_id INT NULL, user_name VARCHAR(100) NOT NULL, user_role VARCHAR(30) NOT NULL, action_type VARCHAR(60) NOT NULL, entity_type VARCHAR(40) NOT NULL, entity_id INT NULL, details TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_audit_entity (entity_type, entity_id), INDEX idx_audit_created (created_at)) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS reservation_ratings (rating_id INT AUTO_INCREMENT PRIMARY KEY, reservation_id INT NOT NULL UNIQUE, customer_id INT NOT NULL, system_rating TINYINT NOT NULL, reservation_rating TINYINT NOT NULL, comment TEXT NULL, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, INDEX idx_rating_customer (customer_id)) ENGINE=InnoDB");
        $pdo->exec("CREATE TABLE IF NOT EXISTS cancellation_requests (
            request_id INT AUTO_INCREMENT PRIMARY KEY,
            request_type ENUM('order', 'reservation') NOT NULL,
            target_id INT NOT NULL,
            customer_id INT NOT NULL,
            request_comment TEXT NULL,
            request_status ENUM('pending', 'approved', 'declined') NOT NULL DEFAULT 'pending',
            requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            handled_by INT NULL,
            handled_at DATETIME NULL,
            INDEX idx_cancel_request_status (request_status, requested_at),
            INDEX idx_cancel_request_target (request_type, target_id, customer_id)
        ) ENGINE=InnoDB");
        $pdo->exec("ALTER TABLE cancellation_requests ADD COLUMN IF NOT EXISTS request_comment TEXT NULL AFTER customer_id");
        $pdo->exec("ALTER TABLE notifications ADD COLUMN IF NOT EXISTS account_action_request_id INT NULL AFTER notification_type");
        $pdo->exec("CREATE TABLE IF NOT EXISTS account_action_requests (
            request_id INT AUTO_INCREMENT PRIMARY KEY,
            customer_id INT NOT NULL,
            action_type ENUM('deactivate', 'delete') NOT NULL,
            request_status ENUM('pending', 'approved', 'declined', 'completed') NOT NULL DEFAULT 'pending',
            requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            handled_by INT NULL,
            handled_at DATETIME NULL,
            INDEX idx_account_action_status (request_status, requested_at),
            INDEX idx_account_action_customer (customer_id, request_status)
        ) ENGINE=InnoDB");
        $_SESSION['_schema_v9_ok'] = true;
    } catch (Throwable $e) {
        // Ignore if database user lacks ALTER privileges
    }
}

/**
 * Record an accountability entry in audit_logs without interrupting the main flow.
 */
function logAudit(PDO $pdo, string $actionType, string $entityType, ?int $entityId, string $details = ''): void {
    try {
        $stmt = $pdo->prepare("
            INSERT INTO audit_logs (user_id, user_name, user_role, action_type, entity_type, entity_id, details)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->execute([
            $_SESSION['user_id'] ?? null,
            $_SESSION['full_name'] ?? 'System',
            $_SESSION['role'] ?? 'system',
            $actionType,
            $entityType,
            $entityId,
            $details
        ]);
    } catch (Throwable $e) {
        // Silently ignore if audit table isn't migrated yet
    }
}

/** Create an in-app notification for every active administrator. */
function notifyActiveAdmins(PDO $pdo, string $title, string $message, string $type): void {
    try {
        $stmt = $pdo->prepare("INSERT INTO notifications (user_id, title, message, notification_type)
            SELECT user_id, ?, ?, ? FROM users WHERE role = 'admin' AND account_status = 'active'");
        $stmt->execute([$title, $message, $type]);
    } catch (Throwable $e) {
        error_log('Admin notification could not be created: ' . $e->getMessage());
    }
}

/**
 * Master catalog of dish-specific add-ons and their prices.
 * Keys are normalized lowercase dish names.
 */
function getDishAddonsCatalog(): array {
    return [
        // Merienda
        "banana cue" => [
            "Extra Caramelized Sugar" => 10.00,
            "Extra Banana (1 pc)" => 15.00,
            "Sesame Seeds" => 5.00,
        ],
        "biko" => [
            "Extra Latik" => 15.00,
            "Extra Coconut Milk Sauce" => 10.00,
            "Toasted Sesame Seeds" => 5.00,
        ],
        "ensaymada" => [
            "Extra Cheese" => 15.00,
            "Extra Butter" => 10.00,
            "Extra Sugar" => 5.00,
        ],
        "puto" => [
            "Extra Cheese" => 10.00,
            "Salted Egg" => 15.00,
            "Grated Coconut" => 10.00,
        ],
        "turon" => [
            "Vanilla Ice Cream" => 25.00,
            "Extra Caramel Drizzle" => 10.00,
            "Cheese Filling" => 15.00,
        ],
        // Desserts
        "bibingka" => [
            "Extra Salted Egg" => 15.00,
            "Extra Cheese" => 15.00,
            "Extra Grated Coconut" => 10.00,
            "Extra Butter" => 10.00,
        ],
        "buko pandan" => [
            "Extra Sago" => 10.00,
            "Extra Pandan Jelly" => 10.00,
            "Extra Young Coconut" => 20.00,
            "Extra Cream" => 15.00,
        ],
        "halo-halo" => [
            "Extra Leche Flan" => 25.00,
            "Extra Ube Ice Cream" => 25.00,
            "Extra Cheese" => 10.00,
            "Extra Sago" => 10.00,
            "Extra Sweet Beans" => 15.00,
        ],
        "leche flan" => [
            "Extra Caramel Syrup" => 10.00,
            "Whipped Cream" => 15.00,
            "Extra Leche Flan" => 40.00,
        ],
        // Main Course
        "bicol express" => [
            "Extra Rice" => 15.00,
            "Extra Pork" => 40.00,
            "Extra Chili" => 5.00,
            "Extra Coconut Sauce" => 20.00,
        ],
        "bulalo" => [
            "Extra Beef" => 60.00,
            "Extra Bone Marrow" => 50.00,
            "Extra Vegetables" => 20.00,
            "Extra Rice" => 15.00,
            "Extra Soup" => 0.00,
        ],
        "chicken adobo" => [
            "Extra Rice" => 15.00,
            "Extra Chicken" => 50.00,
            "Extra Adobo Sauce" => 0.00,
            "Extra Boiled Egg" => 15.00,
        ],
        "adobong manok" => [
            "Extra Rice" => 15.00,
            "Extra Chicken" => 50.00,
            "Extra Adobo Sauce" => 0.00,
            "Extra Boiled Egg" => 15.00,
        ],
        "chicken inasal" => [
            "Extra Rice" => 15.00,
            "Extra Chicken" => 60.00,
            "Extra Chicken Oil" => 10.00,
            "Extra Atchara" => 15.00,
        ],
        "crispy pata" => [
            "Extra Rice" => 15.00,
            "Extra Soy-Vinegar Dip" => 10.00,
            "Extra Garlic Rice" => 25.00,
            "Extra Serving of Crispy Pork" => 100.00,
        ],
        "kare-kare" => [
            "Extra Rice" => 15.00,
            "Extra Peanut Sauce" => 20.00,
            "Extra Bagoong" => 15.00,
            "Extra Vegetables" => 20.00,
            "Extra Meat" => 50.00,
        ],
        "lechon kawali" => [
            "Extra Rice" => 15.00,
            "Extra Lechon Kawali" => 60.00,
            "Extra Liver Sauce" => 15.00,
            "Extra Atchara" => 15.00,
        ],
        "pininyahang manok" => [
            "Extra Rice" => 15.00,
            "Extra Chicken" => 50.00,
            "Extra Pineapple" => 15.00,
            "Extra Creamy Sauce" => 20.00,
        ],
        "pork sisig" => [
            "Extra Rice" => 15.00,
            "Extra Egg" => 15.00,
            "Extra Chili" => 5.00,
            "Extra Pork" => 40.00,
            "Extra Mayonnaise" => 10.00,
        ],
        "sinigang na baboy" => [
            "Extra Rice" => 15.00,
            "Extra Pork" => 40.00,
            "Extra Soup" => 0.00,
            "Extra Vegetables" => 20.00,
            "Extra Shrimp Paste" => 15.00,
        ],
        // Beverages
        "buko juice" => [
            "Extra Coconut Meat" => 15.00,
            "Extra Sugar Syrup" => 5.00,
            "Extra Ice" => 0.00,
        ],
        "calamansi juice" => [
            "Extra Calamansi" => 10.00,
            "Extra Sugar Syrup" => 5.00,
            "Extra Ice" => 0.00,
        ],
        "sago't gulaman" => [
            "Extra Sago" => 10.00,
            "Extra Gulaman" => 10.00,
            "Extra Sugar Syrup" => 5.00,
            "Extra Ice" => 0.00,
        ],
        "sagot gulaman" => [
            "Extra Sago" => 10.00,
            "Extra Gulaman" => 10.00,
            "Extra Sugar Syrup" => 5.00,
            "Extra Ice" => 0.00,
        ],
    ];
}

/**
 * Returns [addonName => price] for a given dish name and category fallback.
 */
function getAddonsForDish(string $foodName, string $categoryName = ''): array {
    $catalog = getDishAddonsCatalog();
    $cat = strtolower(trim($categoryName));
    $key = strtolower(trim(preg_replace('/\s+/', ' ', $foodName)));
    if (isset($catalog[$key])) {
        return $catalog[$key];
    }

    if (str_contains($cat, 'beverage') || str_contains($cat, 'drink')) {
        return [
            "Extra Sugar Syrup" => 5.00,
            "Extra Ice" => 0.00,
        ];
    }
    if (str_contains($cat, 'dessert')) {
        return [
            "Extra Leche Flan" => 25.00,
            "Extra Cheese" => 10.00,
            "Extra Sago" => 10.00,
        ];
    }
    if (str_contains($cat, 'merienda')) {
        return [
            "Extra Cheese" => 15.00,
            "Extra Butter" => 10.00,
            "Extra Caramel Drizzle" => 10.00,
        ];
    }

    return [
        "Extra Rice" => 15.00,
        "Extra Garlic Rice" => 25.00,
        "Extra Chili" => 5.00,
        "Extra Atchara" => 15.00,
    ];
}

/**
 * Whether a dish category supports spice level customization.
 */
function dishSupportsSpiceLevel(string $categoryName = ''): bool {
    $cat = strtolower(trim($categoryName));
    return !str_contains($cat, 'beverage')
        && !str_contains($cat, 'drink')
        && !str_contains($cat, 'dessert')
        && !str_contains($cat, 'merienda');
}

?>
