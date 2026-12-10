<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

header("Content-Type: application/json");

$guests = filter_var($_GET["guests"] ?? 2, FILTER_VALIDATE_INT);
$resDate = trim($_GET["date"] ?? date("Y-m-d"));
$resTime = trim($_GET["time"] ?? "10:00:00");
$requestedCategory = trim($_GET["category"] ?? "auto");

if ($guests === false || $guests < 1) {
    $guests = 2;
}
if (!in_array($requestedCategory, ["auto", "standard", "family", "vip"], true)) {
    $requestedCategory = "auto";
}

$validDate = DateTime::createFromFormat('!Y-m-d', $resDate);
$weekday = $validDate ? (int)$validDate->format('N') : 0;
$dateTimeStr = "$resDate $resTime";

if ($weekday === 1) {
    echo json_encode([
        "available" => false,
        "reason" => "closed",
        "message" => "The restaurant is closed on Mondays."
    ]);
    exit;
}

if (!in_array($resTime, ["10:00:00", "12:00:00", "14:00:00", "16:00:00", "18:00:00", "20:00:00"], true)) {
    echo json_encode([
        "available" => false,
        "reason" => "invalid_time",
        "message" => "Please select a valid dining time slot."
    ]);
    exit;
}

if (strtotime($dateTimeStr) < time()) {
    echo json_encode([
        "available" => false,
        "reason" => "past_time",
        "message" => "Selected reservation time is in the past."
    ]);
    exit;
}

try {
    // 1. Check max capacity across system
    $maxCapStmt = $pdo->query("SELECT MAX(capacity) AS max_cap FROM restaurant_tables WHERE table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'");
    $maxCapacity = (int)($maxCapStmt->fetchColumn() ?: 20);

    if ($guests > $maxCapacity) {
        echo json_encode([
            "available" => false,
            "reason" => "exceeds_max_capacity",
            "message" => "Our largest table seats up to $maxCapacity guests. For $guests guests, we cannot accommodate this party at a single table."
        ]);
        exit;
    }

    // 2. Honor an optional category preference while allocating the exact table automatically.
    $categoryWhere = match ($requestedCategory) {
        "standard" => "AND t.table_number REGEXP '^S[1-4]$'",
        "family" => "AND t.table_number REGEXP '^F[1-3]$'",
        "vip" => "AND t.table_number REGEXP '^VIP Room [12]$'",
        default => "",
    };
    $tableQuery = $pdo->prepare("
        SELECT t.table_id, t.table_number, t.capacity 
        FROM restaurant_tables t
        WHERE t.table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
          AND LOWER(t.table_status) IN ('available', 'reserved')
          AND t.capacity >= ?
          $categoryWhere
          AND t.table_id NOT IN (
              SELECT table_id 
              FROM reservations 
              WHERE table_id IS NOT NULL 
                AND reservation_status IN ('confirmed', 'pending')
                AND reservation_datetime < DATE_ADD(?, INTERVAL 120 MINUTE)
                AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > ?
          )
        ORDER BY t.capacity ASC, t.table_number ASC 
        LIMIT 1
    ");
    $tableQuery->execute([$guests, $dateTimeStr, $dateTimeStr]);
    $assignedTable = $tableQuery->fetch(PDO::FETCH_ASSOC);

    if ($assignedTable) {
        $assignedNumber = $assignedTable["table_number"];
        $tableDisplayName = str_starts_with($assignedNumber, "VIP Room")
            ? "VIP Function Room " . substr($assignedNumber, strlen("VIP Room "))
            : (str_starts_with($assignedNumber, "F") ? "Family Table " . $assignedNumber : "Standard Table " . $assignedNumber);
        $reservationFee = str_starts_with($assignedNumber, "VIP Room")
            ? 2500 + (max(0, $guests - 15) * 300)
            : (str_starts_with($assignedNumber, "F") ? 500 : 0);

        echo json_encode([
            "available" => true,
            "table_number" => $assignedTable["table_number"],
            "capacity" => (int)$assignedTable["capacity"],
            "reservation_fee" => $reservationFee,
            "upfront_fee" => $reservationFee,
            "minimum_order" => str_starts_with($assignedNumber, "F") ? 1000 : 0,
            "message" => $tableDisplayName . " (capacity: " . $assignedTable["capacity"] . " guests) is available."
        ]);
        exit;
    }

    // 3. If not available, determine whether all tables are taken or just none large enough
    $allTablesCheck = $pdo->prepare("
        SELECT MAX(t.capacity) as max_avail, COUNT(t.table_id) as total_free
        FROM restaurant_tables t
        WHERE t.table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
          AND LOWER(t.table_status) IN ('available', 'reserved')
          AND t.table_id NOT IN (
              SELECT table_id 
              FROM reservations 
              WHERE table_id IS NOT NULL 
                AND reservation_status IN ('confirmed', 'pending')
                AND reservation_datetime < DATE_ADD(?, INTERVAL 120 MINUTE)
                AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > ?
          )
    ");
    $allTablesCheck->execute([$dateTimeStr, $dateTimeStr]);
    $checkRow = $allTablesCheck->fetch(PDO::FETCH_ASSOC);
    $totalFree = (int)($checkRow["total_free"] ?? 0);
    $maxAvail = (int)($checkRow["max_avail"] ?? 0);

    if ($requestedCategory !== "auto") {
        $categoryNames = ["standard" => "Standard Tables", "family" => "Family Tables", "vip" => "VIP Function Rooms"];
        echo json_encode([
            "available" => false,
            "reason" => "category_unavailable",
            "message" => "No available " . $categoryNames[$requestedCategory] . " can fit $guests guests at this time. Choose automatic assignment, another category, or a different time."
        ]);
        exit;
    }

    if ($totalFree === 0) {
        echo json_encode([
            "available" => false,
            "reason" => "fully_occupied",
            "message" => "All tables are fully occupied for this schedule. Please select another time or date."
        ]);
    } else {
        echo json_encode([
            "available" => false,
            "reason" => "capacity_exceeded",
            "max_available_capacity" => $maxAvail,
            "message" => "No available table can seat $guests guests. The largest remaining table only seats up to $maxAvail guests."
        ]);
    }
} catch (Exception $e) {
    echo json_encode([
        "available" => false,
        "reason" => "error",
        "message" => "Unable to check table availability at this moment."
    ]);
}
