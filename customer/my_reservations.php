<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("customer");
ensureUniqueFeaturesSchema($pdo);
date_default_timezone_set("Asia/Manila");
$pdo->exec("SET time_zone = '+08:00'");

$pageTitle = "My Reservations";
$userId = $_SESSION["user_id"];
$message = "";
$msgType = "info";

if (isset($_GET["fee_paid"])) {
    $message = "Sample reservation fee marked paid. No real money was charged.";
}

// Handle Reschedule Request
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["action"]) && $_POST["action"] === "reschedule_res") {
    verifyCsrfToken();
    $resId = filter_var($_POST["reservation_id"] ?? 0, FILTER_VALIDATE_INT);
    $newDate = trim($_POST["reservation_date"] ?? "");
    $newTime = trim($_POST["reservation_time"] ?? "10:00:00");
    $newGuests = filter_var($_POST["number_of_guests"] ?? 0, FILTER_VALIDATE_INT);

    $validDate = DateTime::createFromFormat('!Y-m-d', $newDate);
    $weekday = $validDate ? (int)$validDate->format('N') : 0;
    $newDateTime = "$newDate $newTime";

    if (!$resId || !$validDate || $validDate->format('Y-m-d') !== $newDate) {
        $message = "Please select a valid reservation date.";
        $msgType = "danger";
    } elseif ($weekday === 1) {
        $message = "Bella Vista Dining is closed on Mondays. Please choose Tuesday–Sunday.";
        $msgType = "warning";
    } elseif (!in_array($newTime, ["10:00:00", "12:00:00", "14:00:00", "16:00:00", "18:00:00", "20:00:00"], true)) {
        $message = "Please choose a valid 2-hour dining time slot.";
        $msgType = "danger";
    } elseif ($newGuests === false || $newGuests < 1 || $newGuests > 20) {
        $message = "Guest count must be between 1 and 20.";
        $msgType = "danger";
    } elseif (strtotime($newDateTime) < time()) {
        $message = "New reservation schedule must be in the future.";
        $msgType = "warning";
    } else {
        try {
            $pdo->beginTransaction();
            $curStmt = $pdo->prepare("SELECT reservation_id, table_id, reservation_status, reservation_datetime, number_of_guests FROM reservations WHERE reservation_id = ? AND customer_id = ? FOR UPDATE");
            $curStmt->execute([$resId, $userId]);
            $curRes = $curStmt->fetch(PDO::FETCH_ASSOC);

            if (!$curRes || !in_array($curRes["reservation_status"], ["pending", "confirmed"], true)) {
                throw new Exception("This reservation can no longer be rescheduled.");
            }

            $availStmt = $pdo->prepare("
                SELECT t.table_id, t.table_number
                FROM restaurant_tables t
                WHERE t.table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
                  AND LOWER(t.table_status) IN ('available', 'reserved')
                  AND t.capacity >= ?
                  AND t.table_id NOT IN (
                      SELECT r.table_id FROM reservations r
                      WHERE r.table_id IS NOT NULL
                        AND r.reservation_id <> ?
                        AND r.reservation_status IN ('confirmed', 'pending')
                        AND r.reservation_datetime < DATE_ADD(?, INTERVAL 120 MINUTE)
                        AND DATE_ADD(r.reservation_datetime, INTERVAL r.duration_minutes MINUTE) > ?
                  )
                ORDER BY t.capacity ASC, t.table_number ASC
                LIMIT 1 FOR UPDATE
            ");
            $availStmt->execute([$newGuests, $resId, $newDateTime, $newDateTime]);
            $newTable = $availStmt->fetch(PDO::FETCH_ASSOC);

            if (!$newTable) {
                throw new Exception("No suitable table is available for $newGuests guests on $newDate at " . date("g:i A", strtotime($newTime)) . ".");
            }

            $oldTableId = $curRes["table_id"];
            $newTableId = (int)$newTable["table_id"];

            $pdo->prepare("UPDATE reservations SET table_id = ?, reservation_datetime = ?, number_of_guests = ? WHERE reservation_id = ?")
                ->execute([$newTableId, $newDateTime, $newGuests, $resId]);

            $pdo->prepare("UPDATE restaurant_tables SET table_status = 'reserved' WHERE table_id = ? AND LOWER(table_status) = 'available'")
                ->execute([$newTableId]);

            if ($oldTableId && (int)$oldTableId !== $newTableId) {
                $chkOld = $pdo->prepare("SELECT COUNT(*) FROM reservations WHERE table_id = ? AND reservation_id <> ? AND reservation_status IN ('pending','confirmed') AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW()");
                $chkOld->execute([$oldTableId, $resId]);
                if ((int)$chkOld->fetchColumn() === 0) {
                    $pdo->prepare("UPDATE restaurant_tables SET table_status = 'available' WHERE table_id = ? AND LOWER(table_status) = 'reserved'")->execute([$oldTableId]);
                }
            }

            logAudit($pdo, 'reservation_rescheduled', 'reservation', (int)$resId, "Customer rescheduled to $newDateTime ($newGuests guests, Table {$newTable['table_number']})");
            $pdo->commit();
            $message = "Reservation #" . str_pad((string)$resId, 4, "0", STR_PAD_LEFT) . " rescheduled to " . date("M d, Y · g:i A", strtotime($newDateTime)) . " (Table {$newTable['table_number']}).";
            $msgType = "success";
        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $message = $e->getMessage();
            $msgType = "danger";
        }
    }
}

// Submit a cancellation request for admin review; customers do not cancel reservations directly.
if ($_SERVER["REQUEST_METHOD"] === "POST" && ($_POST["action"] ?? "") === "request_cancel_res") {
    verifyCsrfToken();
    $resId = filter_var($_POST["reservation_id"] ?? 0, FILTER_VALIDATE_INT);
    $requestComment = mb_substr(trim((string)($_POST["request_comment"] ?? "")), 0, 1000);

    if ($requestComment === "") {
        $message = "Please tell us why you are requesting cancellation.";
        $msgType = "warning";
    } elseif ($resId) {
        $stmt = $pdo->prepare("SELECT reservation_status, reservation_datetime FROM reservations WHERE reservation_id = ? AND customer_id = ?");
        $stmt->execute([$resId, $userId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($res && in_array($res["reservation_status"], ["pending", "confirmed"], true) && strtotime($res["reservation_datetime"]) - time() >= 7200) {
            $pendingCheck = $pdo->prepare("SELECT request_id FROM cancellation_requests WHERE request_type = 'reservation' AND target_id = ? AND customer_id = ? AND request_status = 'pending' LIMIT 1");
            $pendingCheck->execute([$resId, $userId]);
            if ($pendingCheck->fetchColumn()) {
                $message = "A cancellation request for this reservation is already waiting for admin review.";
                $msgType = "info";
            } else {
                $pdo->prepare("INSERT INTO cancellation_requests (request_type, target_id, customer_id, request_comment) VALUES ('reservation', ?, ?, ?)")
                    ->execute([$resId, $userId, $requestComment !== "" ? $requestComment : null]);
                $customerName = (string)($_SESSION["full_name"] ?? "A customer");
                $reservationLabel = "#RSV-" . str_pad((string)$resId, 4, "0", STR_PAD_LEFT);
                notifyActiveAdmins(
                    $pdo,
                    "Reservation cancellation requested",
                    "$customerName requested cancellation of $reservationLabel. Please review the request.",
                    "cancellation_request"
                );
                $message = "Your request to cancel Reservation #" . str_pad((string)$resId, 4, "0", STR_PAD_LEFT) . " has been sent to the admin for review.";
                $msgType = "success";
            }
        } else {
            $message = "Cancellation requests must be submitted at least 2 hours before the reservation time.";
            $msgType = "warning";
        }
    }
}

// Handle Rating Submission
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["action"]) && $_POST["action"] === "rate_res") {
    verifyCsrfToken();
    $resId = filter_var($_POST["reservation_id"] ?? 0, FILTER_VALIDATE_INT);
    $systemRating = filter_var($_POST["system_rating"] ?? 0, FILTER_VALIDATE_INT);
    $reservationRating = filter_var($_POST["reservation_rating"] ?? 0, FILTER_VALIDATE_INT);
    $comment = trim((string)($_POST["comment"] ?? ""));
    if (strlen($comment) > 1000) {
        $comment = substr($comment, 0, 1000);
    }

    if (!$resId || $systemRating < 1 || $systemRating > 5 || $reservationRating < 1 || $reservationRating > 5) {
        $message = "Please select a 1 to 5 star rating for both the system quality and reservation quality.";
        $msgType = "warning";
    } else {
        $stmt = $pdo->prepare("SELECT reservation_status FROM reservations WHERE reservation_id = ? AND customer_id = ?");
        $stmt->execute([$resId, $userId]);
        $res = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$res || in_array($res["reservation_status"], ["cancelled", "rejected"], true)) {
            $message = "This reservation cannot be rated.";
            $msgType = "warning";
        } else {
            $dupStmt = $pdo->prepare("SELECT rating_id FROM reservation_ratings WHERE reservation_id = ?");
            $dupStmt->execute([$resId]);
            if ($dupStmt->fetch()) {
                $message = "You have already rated this reservation.";
                $msgType = "info";
            } else {
                $insStmt = $pdo->prepare("
                    INSERT INTO reservation_ratings (reservation_id, customer_id, system_rating, reservation_rating, comment)
                    VALUES (?, ?, ?, ?, ?)
                ");
                $insStmt->execute([$resId, $userId, $systemRating, $reservationRating, $comment !== "" ? $comment : null]);
                logAudit($pdo, 'reservation_rated', 'reservation', (int)$resId, "System: $systemRating/5, Reservation: $reservationRating/5");
                $message = "Thank you for rating Reservation #" . str_pad((string)$resId, 4, "0", STR_PAD_LEFT) . "!";
                $msgType = "success";
            }
        }
    }
}

// Fetch reservations
$stmt = $pdo->prepare("
    SELECT r.*, t.table_number, t.capacity,
           rr.system_rating, rr.reservation_rating, rr.comment AS rating_comment, rr.created_at AS rated_at,
           (SELECT cr.request_status FROM cancellation_requests cr WHERE cr.request_type = 'reservation' AND cr.target_id = r.reservation_id AND cr.customer_id = r.customer_id ORDER BY cr.requested_at DESC LIMIT 1) AS cancellation_request_status,
           (SELECT p.payment_id     FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_id,
           (SELECT p.amount FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_amount,
           (SELECT p.payment_status FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_status
    FROM reservations r
    LEFT JOIN restaurant_tables t ON r.table_id = t.table_id
    LEFT JOIN reservation_ratings rr ON r.reservation_id = rr.reservation_id
    WHERE r.customer_id = ?
    ORDER BY r.reservation_id DESC
");
$stmt->execute([$userId]);
$reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);

include "../includes/header.php";
?>

<!-- HERO -->
<div class="page-hero-banner py-4">
    <div class="container">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
            <div>
                <span class="hero-subtitle-tag">TABLE BOOKINGS</span>
                <h1 class="page-hero-title mb-1">My Reservations</h1>
                <p class="page-hero-desc mb-0">Your booked dining schedules and table assignments.</p>
            </div>
            <a href="reservation.php" class="btn btn-bella-primary rounded-pill px-4">
                <i class="bi bi-calendar-plus"></i> New Booking
            </a>
        </div>
    </div>
</div>

<div class="container py-4 pb-5">

    <?php if ($message): ?>
        <div class="alert alert-<?= $msgType ?> alert-dismissible fade show mb-4" role="alert">
            <i class="bi bi-<?= $msgType === 'success' ? 'check-circle' : ($msgType === 'warning' ? 'exclamation-triangle' : 'info-circle') ?> me-2"></i>
            <?= e($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <?php if (count($reservations) > 0): ?>

        <div class="row g-3">
        <?php foreach ($reservations as $r):
            $st = $r["reservation_status"];
            $resTimestamp = strtotime($r["reservation_datetime"]);
            $isPast  = $resTimestamp < time();
            $canAct  = in_array($st, ['pending','confirmed']) && !$isPast;
            $cancelRequestPending = ($r["cancellation_request_status"] ?? "") === "pending";
            $canCancel = $canAct && !$cancelRequestPending && ($resTimestamp - time() >= 7200);
            $hasFee  = (float)($r["reservation_fee"] ?? 0) > 0;
            $feePaid = ($r["fee_payment_status"] ?? "pending") === "paid";

            $stCls = match($st) {
                'confirmed' => 'res-status-confirmed',
                'pending'   => 'res-status-pending',
                'completed' => 'res-status-completed',
                'cancelled','rejected' => 'res-status-cancelled',
                default => 'res-status-secondary'
            };
            $stIcon = match($st) {
                'confirmed' => 'check-circle-fill',
                'pending'   => 'clock',
                'completed' => 'star-fill',
                'cancelled','rejected' => 'x-circle',
                default => 'circle'
            };
        ?>
        <div class="col-lg-6">
            <div class="res-card-item">

                <!-- Header Strip -->
                <div class="rci-header">
                    <div>
                        <div class="rci-label">RESERVATION</div>
                        <div class="rci-number">#RSV-<?= str_pad((string)$r["reservation_id"], 4, "0", STR_PAD_LEFT) ?></div>
                    </div>
                    <span class="rci-status <?= $stCls ?>">
                        <i class="bi bi-<?= $stIcon ?>"></i>
                        <?= ucfirst(e($st)) ?>
                    </span>
                </div>
                <?php if (($r["cancellation_request_status"] ?? "") === "declined"): ?>
                    <div class="px-3 pt-2"><span class="badge bg-secondary-subtle text-secondary border">Previous cancellation request declined</span></div>
                <?php endif; ?>

                <!-- Info Grid -->
                <div class="rci-body">
                    <div class="rci-info-grid">
                        <div class="rci-info-block">
                            <span class="rci-info-label"><i class="bi bi-calendar3 me-1"></i>Date &amp; Time</span>
                            <span class="rci-info-val">
                                <?= date("M d, Y", strtotime($r["reservation_datetime"])) ?>
                                <span class="rci-info-sub"><?= date("h:i A", strtotime($r["reservation_datetime"])) ?></span>
                            </span>
                        </div>
                        <div class="rci-info-block">
                            <span class="rci-info-label"><i class="bi bi-people me-1"></i>Guests</span>
                            <span class="rci-info-val"><?= (int)$r["number_of_guests"] ?> guests</span>
                        </div>
                        <div class="rci-info-block">
                            <span class="rci-info-label"><i class="bi bi-grid-1x2 me-1"></i>Table</span>
                            <span class="rci-info-val">
                                <?= !empty($r["table_number"]) ? 'Table ' . e($r["table_number"]) : 'Assigned on arrival' ?>
                            </span>
                        </div>
                        <div class="rci-info-block">
                            <span class="rci-info-label"><i class="bi bi-gift me-1"></i>Occasion</span>
                            <span class="rci-info-val">
                                <?= ($r["occasion"] !== "none") ? ucfirst(e($r["occasion"])) : '—' ?>
                            </span>
                        </div>
                        <?php if (!empty($r["dietary_tags"])): ?>
                        <div class="rci-info-block rci-fee-block">
                            <span class="rci-info-label"><i class="bi bi-heart-pulse me-1"></i>Dietary / Allergies</span>
                            <span class="rci-info-val text-danger">
                                <?= e($r["dietary_tags"]) ?>
                            </span>
                        </div>
                        <?php endif; ?>
                        <?php if ($hasFee): ?>
                        <div class="rci-info-block rci-fee-block">
                            <span class="rci-info-label"><i class="bi bi-wallet2 me-1"></i>Reservation fee (₱<?= number_format((float)$r["reservation_fee"], 2) ?> total)</span>
                            <span class="rci-info-val">
                                ₱<?= number_format((float)($r["fee_payment_amount"] ?? $r["reservation_fee"]), 2) ?>
                                <span class="badge ms-1 <?= $feePaid ? 'bg-success-subtle text-success border border-success' : 'bg-warning-subtle text-warning border border-warning' ?> fw-semibold" style="font-size:10px;">
                                    <?= $feePaid ? 'Paid' : 'Pending' ?>
                                </span>
                            </span>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($r["system_rating"]) && !empty($r["reservation_rating"])): ?>
                        <div class="rci-info-block rci-fee-block pt-2 border-top">
                            <span class="rci-info-label">Your Rating</span>
                            <div class="d-flex flex-wrap gap-3 small mt-1">
                                <span>
                                    <strong class="text-dark">System:</strong>
                                    <span class="text-warning"><?= str_repeat("★", (int)$r["system_rating"]) . str_repeat("☆", 5 - (int)$r["system_rating"]) ?></span>
                                    <span class="text-muted">(<?= (int)$r["system_rating"] ?>/5)</span>
                                </span>
                                <span>
                                    <strong class="text-dark">Reservation:</strong>
                                    <span class="text-warning"><?= str_repeat("★", (int)$r["reservation_rating"]) . str_repeat("☆", 5 - (int)$r["reservation_rating"]) ?></span>
                                    <span class="text-muted">(<?= (int)$r["reservation_rating"] ?>/5)</span>
                                </span>
                            </div>
                            <?php if (!empty($r["rating_comment"])): ?>
                                <div class="text-muted small fst-italic mt-1">"<?= e($r["rating_comment"]) ?>"</div>
                            <?php endif; ?>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Actions -->
                <?php if ($canAct): ?>
                <div class="rci-actions">
                    <?php if ($hasFee && !$feePaid): ?>
                        <a href="sample_payment.php?payment_id=<?= (int)$r["fee_payment_id"] ?>" class="btn btn-bella-primary btn-sm rounded-pill px-3">
                            <i class="bi bi-credit-card me-1"></i>Pay Reservation Fee (₱<?= number_format((float)$r["fee_payment_amount"], 2) ?>)
                        </a>
                    <?php endif; ?>
                    <a href="receipt.php?reservation_id=<?= (int)$r["reservation_id"] ?>" class="btn btn-bella-light btn-sm rounded-pill px-3">
                        <i class="bi bi-receipt me-1"></i>Receipt
                    </a>
                    <a href="menu.php?reservation_id=<?= (int)$r["reservation_id"] ?>" class="btn btn-outline-success btn-sm rounded-pill px-3">
                        <i class="bi bi-bag-plus me-1"></i>Pre-order Food
                    </a>
                    <button type="button" class="btn btn-bella-light btn-sm rounded-pill px-3"
                            onclick='openRescheduleModal(<?= json_encode([
                                "id" => (int)$r["reservation_id"],
                                "label" => "#RSV-" . str_pad((string)$r["reservation_id"], 4, "0", STR_PAD_LEFT),
                                "date" => date("Y-m-d", strtotime($r["reservation_datetime"])),
                                "time" => date("H:i:s", strtotime($r["reservation_datetime"])),
                                "guests" => (int)$r["number_of_guests"]
                            ]) ?>)'>
                        <i class="bi bi-calendar2-week me-1"></i>Reschedule
                    </button>
                    <?php if ($canCancel): ?>
                    <button type="button" class="btn btn-outline-danger btn-sm rounded-pill px-3"
                            onclick='openCancelReservationModal(<?= (int)$r["reservation_id"] ?>, <?= json_encode("#RSV-" . str_pad((string)$r["reservation_id"], 4, "0", STR_PAD_LEFT)) ?>)'>
                        <i class="bi bi-x-circle me-1"></i>Cancel
                    </button>
                    <?php elseif ($cancelRequestPending): ?>
                        <span class="badge bg-warning-subtle text-warning-emphasis border border-warning rounded-pill px-3 py-2">
                            <i class="bi bi-hourglass-split me-1"></i>Cancellation request pending
                        </span>
                    <?php else: ?>
                        <button type="button" class="btn btn-outline-secondary btn-sm rounded-pill px-3" disabled
                                title="Cancellation requests must be submitted at least 2 hours before the reservation.">
                            <i class="bi bi-x-circle me-1"></i>Cancel Closed
                        </button>
                    <?php endif; ?>
                </div>
                <?php elseif ($isPast || in_array($st, ['cancelled','rejected','completed'])): ?>
                <div class="rci-actions rci-actions-muted">
                    <?php if ($st === 'completed'): ?>
                        <a href="receipt.php?reservation_id=<?= (int)$r["reservation_id"] ?>" class="btn btn-bella-light btn-sm rounded-pill px-3">
                            <i class="bi bi-receipt me-1"></i>Receipt
                        </a>
                        <a href="reservation.php" class="btn btn-bella-light btn-sm rounded-pill px-3">
                            <i class="bi bi-calendar-plus me-1"></i>Book Again
                        </a>
                        <?php if (empty($r["system_rating"])): ?>
                            <button type="button" class="btn btn-bella-primary btn-sm rounded-pill px-3"
                                    onclick='openRateModal(<?= (int)$r["reservation_id"] ?>, <?= json_encode("#RSV-" . str_pad((string)$r["reservation_id"], 4, "0", STR_PAD_LEFT)) ?>)'>
                                <i class="bi bi-star-fill me-1"></i>Rate Experience
                            </button>
                        <?php else: ?>
                            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning rounded-pill px-3 py-2 d-inline-flex align-items-center">
                                <i class="bi bi-star-fill me-1"></i>Rated
                            </span>
                        <?php endif; ?>
                    <?php else: ?>
                        <span class="text-muted small"><i class="bi bi-clock-history me-1"></i><?= $isPast ? 'Reservation passed' : ucfirst($st) ?></span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

            </div>
        </div>
        <?php endforeach; ?>
        </div>

    <?php else: ?>
        <div class="empty-state py-5">
            <i class="bi bi-calendar-x" style="font-size:3rem;color:var(--primary-light);display:block;margin-bottom:1rem;"></i>
            <h3 class="font-serif fs-4 mb-2">No reservations yet</h3>
            <p class="text-muted mb-4">Book a table and enjoy a memorable dining experience.</p>
            <a href="reservation.php" class="btn btn-bella-primary rounded-pill px-4">
                <i class="bi bi-calendar-plus me-1"></i>Book a Table
            </a>
        </div>
    <?php endif; ?>

</div>

<!-- RESCHEDULE RESERVATION MODAL -->
<div class="modal fade" id="rescheduleModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 18px;">
            <form method="POST" action="my_reservations.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="reschedule_res">
                <input type="hidden" name="reservation_id" id="reschId">

                <div class="modal-header border-0 pb-0">
                    <div>
                        <span class="hero-subtitle-tag mb-0">MODIFY BOOKING</span>
                        <h5 class="modal-title font-serif fw-bold">Reschedule <span id="reschLabel"></span></h5>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label small fw-bold">New Reservation Date</label>
                        <input type="date" name="reservation_date" id="reschDate" class="form-control form-control-bella" min="<?= date('Y-m-d') ?>" required>
                        <small class="text-muted">Open Tuesday to Sunday (closed Mondays).</small>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-bold">Time Slot</label>
                        <select name="reservation_time" id="reschTime" class="form-select form-control-bella" required>
                            <option value="10:00:00">10:00 AM</option>
                            <option value="12:00:00">12:00 PM</option>
                            <option value="14:00:00">2:00 PM</option>
                            <option value="16:00:00">4:00 PM</option>
                            <option value="18:00:00">6:00 PM</option>
                            <option value="20:00:00">8:00 PM</option>
                        </select>
                    </div>
                    <div class="mb-2">
                        <label class="form-label small fw-bold">Number of Guests (1–20)</label>
                        <input type="number" name="number_of_guests" id="reschGuests" class="form-control form-control-bella" min="1" max="20" required>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-bella-light rounded-pill" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-bella-primary rounded-pill px-4">Confirm Reschedule</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- RATE RESERVATION MODAL -->
<div class="modal fade" id="rateReservationModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg" style="border-radius: 18px;">
            <form method="POST" action="my_reservations.php" id="rateReservationForm">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="action" value="rate_res">
                <input type="hidden" name="reservation_id" id="rateResId">
                <input type="hidden" name="system_rating" id="systemRatingInput" value="5">
                <input type="hidden" name="reservation_rating" id="reservationRatingInput" value="5">

                <div class="modal-header border-0 pb-0">
                    <div>
                        <span class="hero-subtitle-tag mb-0">FEEDBACK</span>
                        <h5 class="modal-title font-serif fw-bold">Rate <span id="rateResLabel"></span></h5>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3 p-3 rounded-3 bg-light">
                        <label class="form-label small fw-bold d-block mb-1">System Quality</label>
                        <small class="text-muted d-block mb-2">How was the booking system (ease of use, speed, and interface)?</small>
                        <div class="star-rating-group" data-target="systemRatingInput">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <button type="button" class="btn btn-link p-0 me-1 fs-4 text-warning star-btn" data-value="<?= $i ?>" aria-label="Rate system <?= $i ?> stars">
                                    <i class="bi bi-star-fill"></i>
                                </button>
                            <?php endfor; ?>
                        </div>
                    </div>

                    <div class="mb-3 p-3 rounded-3 bg-light">
                        <label class="form-label small fw-bold d-block mb-1">Reservation Quality</label>
                        <small class="text-muted d-block mb-2">How was your table reservation &amp; overall dining experience?</small>
                        <div class="star-rating-group" data-target="reservationRatingInput">
                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                <button type="button" class="btn btn-link p-0 me-1 fs-4 text-warning star-btn" data-value="<?= $i ?>" aria-label="Rate reservation <?= $i ?> stars">
                                    <i class="bi bi-star-fill"></i>
                                </button>
                            <?php endfor; ?>
                        </div>
                    </div>

                    <div class="mb-2">
                        <label class="form-label small fw-bold">Comments (Optional)</label>
                        <textarea name="comment" id="rateComment" class="form-control form-control-bella" rows="3" maxlength="1000" placeholder="Share what you liked or what we can improve..."></textarea>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-bella-light rounded-pill" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-bella-primary rounded-pill px-4">Submit Rating</button>
                </div>
            </form>
        </div>
    </div>
</div>

<div class="modal fade" id="confirmCancelReservationModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow" style="border-radius:18px;">
            <div class="modal-header border-0 pb-0">
                <div>
                    <span class="hero-subtitle-tag mb-0">PLEASE CONFIRM</span>
                    <h5 class="modal-title font-serif fw-bold">Request cancellation?</h5>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <form method="POST" action="my_reservations.php">
                <div class="modal-body pt-0">
                    <p class="mb-2">Send a request to cancel reservation <strong id="cancelReservationLabel"></strong>?</p>
                    <p class="small text-muted mb-0">The reservation stays active until an admin reviews your request.</p>
                    <label for="cancelReservationComment" class="form-label small fw-semibold mt-3 mb-1">Why are you requesting cancellation?</label>
                    <textarea name="request_comment" id="cancelReservationComment" class="form-control" rows="3" maxlength="1000" placeholder="Tell the admin why you need to cancel" required></textarea>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-bella-light rounded-pill px-3" data-bs-dismiss="modal">Keep Reservation</button>
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="request_cancel_res">
                    <input type="hidden" name="reservation_id" id="cancelReservationId">
                    <button type="submit" class="btn btn-danger rounded-pill px-3"><i class="bi bi-send me-1"></i>Send Request</button>
                </div>
            </form>
        </div>
    </div>
</div>

<script>
function openCancelReservationModal(reservationId, reservationLabel) {
    document.getElementById('cancelReservationId').value = reservationId;
    document.getElementById('cancelReservationLabel').textContent = reservationLabel;
    document.getElementById('cancelReservationComment').value = '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmCancelReservationModal')).show();
}

function openRescheduleModal(data) {
    document.getElementById('reschId').value = data.id;
    document.getElementById('reschLabel').textContent = data.label;
    document.getElementById('reschDate').value = data.date;
    document.getElementById('reschTime').value = data.time;
    document.getElementById('reschGuests').value = data.guests;
    new bootstrap.Modal(document.getElementById('rescheduleModal')).show();
}

function setStarGroupValue(group, val) {
    const inputId = group.getAttribute('data-target');
    document.getElementById(inputId).value = val;
    group.querySelectorAll('.star-btn').forEach(btn => {
        const starVal = parseInt(btn.getAttribute('data-value'), 10);
        const icon = btn.querySelector('i');
        if (starVal <= val) {
            icon.className = 'bi bi-star-fill';
            btn.classList.remove('text-secondary');
            btn.classList.add('text-warning');
        } else {
            icon.className = 'bi bi-star';
            btn.classList.remove('text-warning');
            btn.classList.add('text-secondary');
        }
    });
}

document.querySelectorAll('.star-rating-group').forEach(group => {
    group.querySelectorAll('.star-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            setStarGroupValue(group, parseInt(btn.getAttribute('data-value'), 10));
        });
    });
});

function openRateModal(id, label) {
    document.getElementById('rateResId').value = id;
    document.getElementById('rateResLabel').textContent = label;
    document.getElementById('rateComment').value = '';
    document.querySelectorAll('.star-rating-group').forEach(group => setStarGroupValue(group, 5));
    new bootstrap.Modal(document.getElementById('rateReservationModal')).show();
}
</script>

<style>
/* ── Reservation Cards ───────────────────────── */
.res-card-item {
    background: #fff;
    border: 1px solid var(--border-light);
    border-radius: 18px;
    box-shadow: 0 2px 12px rgba(35,43,37,.05);
    overflow: hidden;
    height: 100%;
    display: flex;
    flex-direction: column;
    transition: box-shadow .2s ease, transform .2s ease;
}
.res-card-item:hover { box-shadow: 0 6px 24px rgba(35,43,37,.09); transform: translateY(-2px); }

.rci-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 18px 22px 14px;
    background: var(--primary-dark);
    color: #fff;
}
.rci-label { font-size: 10px; font-weight: 700; letter-spacing: 1.4px; color: rgba(255,255,255,.65); text-transform: uppercase; }
.rci-number { font-family: var(--font-heading); font-size: 20px; font-weight: 700; color: #fff; }

.rci-status {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 5px 13px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: .3px;
}
.res-status-confirmed { background: #d1fae5; color: #065f46; }
.res-status-pending   { background: #fef9c3; color: #92400e; }
.res-status-completed { background: #ede9fe; color: #5b21b6; }
.res-status-cancelled { background: #fee2e2; color: #991b1b; }
.res-status-secondary { background: #f3f4f6; color: #6b7280; }

.rci-body { padding: 18px 22px; flex: 1; }

.rci-info-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 14px 20px;
}
.rci-fee-block { grid-column: 1 / -1; }

.rci-info-block { display: flex; flex-direction: column; gap: 2px; }
.rci-info-label { font-size: 11px; font-weight: 700; letter-spacing: .5px; color: var(--text-muted); text-transform: uppercase; }
.rci-info-val { font-size: 14px; font-weight: 600; color: var(--text-dark); display: flex; align-items: center; gap: 6px; flex-wrap: wrap; }
.rci-info-sub { font-size: 12px; color: var(--text-muted); font-weight: 500; display: block; }

.rci-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 8px;
    padding: 14px 22px;
    border-top: 1px solid var(--border-light);
    background: #faf8f5;
}
.rci-actions-muted { background: #f9f9f9; }

@media (max-width: 575.98px) {
    .rci-info-grid { grid-template-columns: 1fr; }
    .rci-actions { padding: 12px 16px; }
    .rci-body { padding: 16px; }
    .rci-header { padding: 14px 16px 12px; }
}
</style>

<?php include "../includes/footer.php"; ?>
