<?php
require_once __DIR__ . "/config/database.php";
require_once __DIR__ . "/includes/functions.php";

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");

$role = (string)($_SESSION["role"] ?? "");
$userId = (int)($_SESSION["user_id"] ?? 0);
if ($userId < 1 || !in_array($role, ["customer", "staff", "admin"], true)) {
    http_response_code(401);
    echo json_encode(["error" => "Authentication required."]);
    exit;
}

// Prepare app-owned tables/columns once for an authenticated session before
// using them in the refresh signature.
if (empty($_SESSION["_schema_v9_ok"]) && empty($_SESSION["_refresh_schema_attempted"])) {
    ensureUniqueFeaturesSchema($pdo);
    $_SESSION["_refresh_schema_attempted"] = true;
}

// This endpoint is read-only. Release the session lock before any database
// work so the background poll does not block actions in another tab.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// A disabled account should be signed out on its next refresh check.
$accountStmt = $pdo->prepare("SELECT account_status FROM users WHERE user_id = ? AND role = ? LIMIT 1");
$accountStmt->execute([$userId, $role]);
if ($accountStmt->fetchColumn() !== "active") {
    http_response_code(401);
    echo json_encode(["error" => "This account is no longer active."]);
    exit;
}

$customerOnly = $role === "customer";
$fingerprints = [];

$fingerprints["users"] = refreshFingerprint(
    $pdo,
    "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', user_id, account_status, staff_on_duty, staff_on_duty_since, updated_at))) FROM users" . ($customerOnly ? " WHERE user_id = ?" : ""),
    $customerOnly ? [$userId] : []
);
$fingerprints["orders"] = refreshFingerprint(
    $pdo,
    "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', order_id, customer_id, reservation_id, order_type, total_amount, reservation_credit, order_status, dietary_tags, order_notes, prepared_by, prepared_by_name, order_date))) FROM orders" . ($customerOnly ? " WHERE customer_id = ?" : ""),
    $customerOnly ? [$userId] : []
);
$fingerprints["reservations"] = refreshFingerprint(
    $pdo,
    "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', reservation_id, customer_id, table_id, reservation_datetime, duration_minutes, number_of_guests, reservation_fee, reservation_status, dietary_tags, staff_preparation_notes, preparation_completed, reminder_sent_at))) FROM reservations" . ($customerOnly ? " WHERE customer_id = ?" : ""),
    $customerOnly ? [$userId] : []
);

if ($customerOnly) {
    $fingerprints["payments"] = refreshFingerprint(
        $pdo,
        "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', p.payment_id, p.order_id, p.reservation_id, p.amount, p.payment_status, p.payment_method, p.reference_number, p.payment_date)))
         FROM payments p
         LEFT JOIN orders o ON o.order_id = p.order_id
         LEFT JOIN reservations r ON r.reservation_id = p.reservation_id
         WHERE o.customer_id = ? OR r.customer_id = ?",
        [$userId, $userId]
    );
    $fingerprints["notifications"] = refreshFingerprint(
        $pdo,
        "SELECT COUNT(*), COALESCE(SUM(is_read = 0), 0), MAX(notification_id) FROM notifications WHERE user_id = ?",
        [$userId]
    );
    $fingerprints["favorites"] = refreshFingerprint(
        $pdo,
        "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', user_id, food_id, created_at))) FROM customer_favorites WHERE user_id = ?",
        [$userId]
    );
} else {
    $fingerprints["payments"] = refreshFingerprint(
        $pdo,
        "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', payment_id, order_id, reservation_id, amount, payment_status, payment_method, reference_number, payment_date))) FROM payments"
    );
    $fingerprints["notifications"] = refreshFingerprint(
        $pdo,
        "SELECT COUNT(*), COALESCE(SUM(is_read = 0), 0), MAX(notification_id) FROM notifications"
    );
}

$fingerprints["cancellation_requests"] = refreshFingerprint(
    $pdo,
    "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', request_id, request_type, target_id, customer_id, request_comment, request_status, requested_at, handled_by, handled_at))) FROM cancellation_requests" . ($customerOnly ? " WHERE customer_id = ?" : ""),
    $customerOnly ? [$userId] : []
);
$fingerprints["account_action_requests"] = refreshFingerprint(
    $pdo,
    "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', request_id, customer_id, action_type, request_status, requested_at, handled_by, handled_at))) FROM account_action_requests" . ($customerOnly ? " WHERE customer_id = ?" : ""),
    $customerOnly ? [$userId] : []
);
$fingerprints["tables"] = refreshFingerprint(
    $pdo,
    "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', table_id, table_number, capacity, table_status))) FROM restaurant_tables"
);
$fingerprints["categories"] = refreshFingerprint(
    $pdo,
    "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', category_id, category_name, description, created_at))) FROM food_categories"
);
$fingerprints["menu"] = refreshFingerprint(
    $pdo,
    "SELECT COUNT(*), BIT_XOR(CRC32(CONCAT_WS('|', food_id, category_id, availability, updated_at))) FROM menu_items"
);

if (!$customerOnly) {
    $fingerprints["audit_logs"] = refreshFingerprint(
        $pdo,
        "SELECT COALESCE(MAX(log_id), 0) FROM audit_logs"
    );
}

echo json_encode([
    "signature" => hash("sha256", json_encode($fingerprints, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
]);

function refreshFingerprint(PDO $pdo, string $sql, array $params = []): array
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return array_values($stmt->fetch(PDO::FETCH_NUM) ?: [0, 0]);
}
