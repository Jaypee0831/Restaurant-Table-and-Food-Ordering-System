<?php
// Run this script once per minute from Windows Task Scheduler or cron.
// It creates in-app notifications for the customer and all active staff/admin users
// when a reservation is within 15 minutes of its start time.
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/functions.php";

date_default_timezone_set("Asia/Manila");
ensureUniqueFeaturesSchema($pdo);
$pdo->exec("SET time_zone = '+08:00'");

$reservations = $pdo->query("
    SELECT r.reservation_id, r.customer_id, r.reservation_datetime, t.table_number
    FROM reservations r
    LEFT JOIN restaurant_tables t ON t.table_id = r.table_id
    WHERE r.reservation_status = 'confirmed'
      AND r.reminder_sent_at IS NULL
      AND r.reservation_datetime > NOW()
      AND r.reservation_datetime <= DATE_ADD(NOW(), INTERVAL 15 MINUTE)
    ORDER BY r.reservation_datetime ASC
")->fetchAll(PDO::FETCH_ASSOC);

$staffIds = $pdo->query("SELECT user_id FROM users WHERE role IN ('admin', 'staff') AND account_status = 'active'")->fetchAll(PDO::FETCH_COLUMN);
$insert = $pdo->prepare("INSERT INTO notifications (user_id, title, message, notification_type) VALUES (?, ?, ?, 'reservation_reminder')");
$markSent = $pdo->prepare("UPDATE reservations SET reminder_sent_at = NOW() WHERE reservation_id = ? AND reminder_sent_at IS NULL");

foreach ($reservations as $reservation) {
    $reservationId = (int)$reservation['reservation_id'];
    $when = date('M j, g:i A', strtotime($reservation['reservation_datetime']));
    $table = $reservation['table_number'] ?: 'assigned room/table';
    $message = "Reservation #{$reservationId} at {$table} starts at {$when}.";

    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare("SELECT reminder_sent_at FROM reservations WHERE reservation_id = ? FOR UPDATE");
        $lock->execute([$reservationId]);
        if ($lock->fetchColumn() !== null) {
            $pdo->commit();
            continue;
        }

        $insert->execute([(int)$reservation['customer_id'], 'Reservation in 15 minutes', $message]);
        foreach ($staffIds as $staffId) {
            $insert->execute([(int)$staffId, 'Upcoming reservation in 15 minutes', $message]);
        }
        $markSent->execute([$reservationId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

echo "Created reminders for " . count($reservations) . " reservation(s).\n";
