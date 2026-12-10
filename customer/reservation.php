<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

if (!isLoggedIn()) {
    header("Location: ../auth/register.php?msg=account_required&redirect=reservation");
    exit;
}
requireRole("customer");
ensureUniqueFeaturesSchema($pdo);

$pageTitle = "Reserve a Table";

$error = "";
$success = "";

// Pre-fill user details if logged in
$customerId = $_SESSION["user_id"] ?? null;
$fullName = $_SESSION["full_name"] ?? "";
$email = $_SESSION["email"] ?? "";
$phone = "";

if ($customerId) {
    $uStmt = $pdo->prepare("SELECT full_name, email, phone FROM users WHERE user_id = ?");
    $uStmt->execute([$customerId]);
    $uData = $uStmt->fetch(PDO::FETCH_ASSOC);
    if ($uData) {
        $fullName = $uData["full_name"];
        $email = $uData["email"];
        $phone = $uData["phone"] ?? "";
    }
}

// Ensure the specification's table inventory exists, including on existing databases.
$tableInventory = [
    "S1" => 4, "S2" => 4, "S3" => 4, "S4" => 4,
    "F1" => 8, "F2" => 8, "F3" => 8,
    "VIP Room 1" => 20, "VIP Room 2" => 20,
];
$addTable = $pdo->prepare("INSERT IGNORE INTO restaurant_tables (table_number, capacity, table_status) VALUES (?, ?, 'Available')");
foreach ($tableInventory as $tableNumber => $capacity) {
    $addTable->execute([$tableNumber, $capacity]);
}

// Default booking values
$selectedDate = $_POST["reservation_date"] ?? $_GET["reservation_date"] ?? date("Y-m-d", strtotime("+1 day"));
$selectedTime = $_POST["reservation_time"] ?? $_GET["reservation_time"] ?? "10:00:00";
$guestInput = $_POST["number_of_guests"] ?? $_GET["number_of_guests"] ?? 2;
$parsedGuests = filter_var($guestInput, FILTER_VALIDATE_INT);
$guests = ($parsedGuests === false || $parsedGuests < 1) ? 2 : $parsedGuests;
$selectedTableCategory = trim($_POST["table_category"] ?? $_GET["table_category"] ?? "auto");
if (!in_array($selectedTableCategory, ["auto", "standard", "family", "vip"], true)) {
    $selectedTableCategory = "auto";
}
$selectedPreorderOption = trim($_POST["preorder_option"] ?? "");
$selectedReservationPaymentChoice = trim($_POST["reservation_payment_choice"] ?? "");

$activeReservationStmt = $pdo->prepare("SELECT r.reservation_id, r.reservation_datetime, r.duration_minutes, r.number_of_guests, r.reservation_status, r.reservation_fee, t.table_number FROM reservations r LEFT JOIN restaurant_tables t ON t.table_id = r.table_id WHERE r.customer_id = ? AND r.reservation_status IN ('pending', 'confirmed') AND DATE_ADD(r.reservation_datetime, INTERVAL r.duration_minutes MINUTE) > NOW() ORDER BY r.reservation_datetime ASC LIMIT 1");
$activeReservationStmt->execute([(int)$customerId]);
$activeReservation = $activeReservationStmt->fetch(PDO::FETCH_ASSOC) ?: null;

// Handle reservation booking submission
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();

    if ($activeReservation) {
        $error = "You already have an upcoming reservation. You can make another reservation after it has been completed or cancelled.";
    } else {

    $name = trim($_POST["full_name"] ?? "");
    $userEmail = trim($_POST["email"] ?? "");
    $userPhone = trim($_POST["phone"] ?? "");
    $resDate = trim($_POST["reservation_date"] ?? "");
    $resTime = trim($_POST["reservation_time"] ?? "10:00:00");
    $occasion = trim($_POST["occasion"] ?? "none");
    $specialRequests = trim($_POST["special_requests"] ?? "");
    $dietaryArr = array_filter(array_map('trim', (array)($_POST["dietary_tags"] ?? [])));
    $dietaryTags = implode(", ", array_slice($dietaryArr, 0, 8));
    $submittedGuests = filter_var($_POST["number_of_guests"] ?? "", FILTER_VALIDATE_INT);
    $guests = ($submittedGuests === false || $submittedGuests < 1) ? 2 : $submittedGuests;
    $selectedTableCategory = trim($_POST["table_category"] ?? "auto");
    $preorderOption = trim($_POST["preorder_option"] ?? "");
    $reservationPaymentChoice = trim($_POST["reservation_payment_choice"] ?? "");
    $termsAccepted = ($_POST["terms_accepted"] ?? "") === "1";

    $dateTimeStr = "$resDate $resTime";
    $validDate = DateTime::createFromFormat('!Y-m-d', $resDate);
    $weekday = $validDate ? (int) $validDate->format('N') : 0;
    $slotTime = strtotime($resDate . ' ' . $resTime);
    $opening = strtotime($resDate . ' 10:00:00');
    $closing = strtotime($resDate . ' 20:00:00');

    if ($name === "" || $userEmail === "" || $resDate === "") {
        $error = "Please fill in your name, email, and reservation schedule.";
    } elseif (nameContainsNumbers($name)) {
        $error = "Your name cannot contain numbers.";
    } elseif (!isValidMobileNumber($userPhone, true)) {
        $error = "Enter an 11-digit mobile number using numbers only.";
    } elseif (!$termsAccepted) {
        $error = "Please read and accept the reservation Terms & Conditions before submitting.";
    } elseif (!in_array($preorderOption, ["preorder_now", "order_later"], true)) {
        $error = "Please choose either 'Reserve now, order later' or 'Reserve and pre-order now'.";
    } elseif (!in_array($reservationPaymentChoice, ["downpayment", "full"], true)) {
        $error = "Please choose a reservation fee payment amount.";
    } elseif ($submittedGuests === false || $submittedGuests < 1) {
        $error = "Enter a valid guest count of at least 1.";
    } elseif ($submittedGuests > 20) {
        $error = "The maximum party size for one reservation is 20 guests. Please contact the restaurant for larger groups.";
    } elseif (!in_array($selectedTableCategory, ["auto", "standard", "family", "vip"], true)) {
        $error = "Choose a valid table or room preference.";
    } elseif (!$validDate || $validDate->format('Y-m-d') !== $resDate) {
        $error = "Please select a valid reservation date.";
    } elseif ($weekday === 1) {
        $error = "The restaurant is closed on Mondays.";
    } elseif (!in_array($resTime, ["10:00:00", "12:00:00", "14:00:00", "16:00:00", "18:00:00", "20:00:00"], true) || $slotTime < $opening || $slotTime > $closing) {
        $error = "Choose a two-hour reservation starting between 10:00 AM and 8:00 PM.";
    } elseif (strtotime($dateTimeStr) < time()) {
        $error = "Reservation time must be in the future.";
    } else {
        try {
            $pdo->beginTransaction();

            // 1. Resolve User
            $userId = $customerId;
            if (!$userId) {
                $chkUser = $pdo->prepare("SELECT user_id FROM users WHERE email = ?");
                $chkUser->execute([$userEmail]);
                $existing = $chkUser->fetch(PDO::FETCH_ASSOC);

                if ($existing) {
                    $userId = $existing["user_id"];
                } else {
                    $randPass = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
                    $insUser = $pdo->prepare("
                        INSERT INTO users (full_name, email, password, phone, role, account_status)
                        VALUES (?, ?, ?, ?, 'customer', 'active')
                    ");
                    $insUser->execute([$name, $userEmail, $randPass, $userPhone]);
                    $userId = $pdo->lastInsertId();
                }
            }

            // Serialize reservations per account, then prevent a second active upcoming booking.
            $pdo->prepare("SELECT user_id FROM users WHERE user_id = ? FOR UPDATE")->execute([(int)$userId]);
            $activeCheck = $pdo->prepare("SELECT reservation_id FROM reservations WHERE customer_id = ? AND reservation_status IN ('pending', 'confirmed') AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW() LIMIT 1 FOR UPDATE");
            $activeCheck->execute([(int)$userId]);
            if ($activeCheck->fetchColumn()) {
                throw new Exception("You already have an upcoming reservation. You can make another reservation after it has been completed or cancelled.");
            }

            // 1. Check max capacity across any available table
            $maxCapStmt = $pdo->query("SELECT MAX(capacity) AS max_cap FROM restaurant_tables WHERE table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'");
            $maxTableCapacity = (int)($maxCapStmt->fetchColumn() ?: 20);

            if ($guests > $maxTableCapacity) {
                throw new Exception("Our largest single table seats up to $maxTableCapacity guests. For a group of $guests, we cannot accommodate this party. Please contact management.");
            }

            // Honor an optional category preference while assigning the exact available table automatically.
            $categoryWhere = match ($selectedTableCategory) {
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
                FOR UPDATE
            ");
            $tableQuery->execute([$guests, $dateTimeStr, $dateTimeStr]);
            $assignedTable = $tableQuery->fetch(PDO::FETCH_ASSOC);

            if (!$assignedTable) {
                if ($selectedTableCategory !== "auto") {
                    $requestedCategoryName = ["standard" => "Standard Table", "family" => "Family Table", "vip" => "VIP Function Room"][$selectedTableCategory];
                    throw new Exception("No available $requestedCategoryName can fit $guests guests at this time. Choose automatic assignment, another category, or a different time.");
                }
                // Find if tables of this capacity even exist or are all occupied
                $existCheck = $pdo->prepare("
                    SELECT MAX(capacity) as max_avail 
                    FROM restaurant_tables 
                    WHERE table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
                      AND LOWER(table_status) IN ('available', 'reserved')
                      AND table_id NOT IN (
                          SELECT table_id 
                          FROM reservations 
                          WHERE table_id IS NOT NULL 
                            AND reservation_status IN ('confirmed', 'pending')
                            AND reservation_datetime < DATE_ADD(?, INTERVAL 120 MINUTE)
                            AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > ?
                      )
                ");
                $existCheck->execute([$dateTimeStr, $dateTimeStr]);
                $maxRemaining = (int)$existCheck->fetchColumn();

                if ($maxRemaining === 0) {
                    throw new Exception("All tables are fully occupied for this schedule ($resDate at " . date("g:i A", strtotime($resTime)) . "). Please select a different time or date.");
                } else {
                    throw new Exception("All tables that can accommodate $guests guests are fully occupied for this time slot (the largest available table currently seats only $maxRemaining guests). You cannot reserve for $guests guests at this time.");
                }
            }

            $tableId = $assignedTable["table_id"];
            $assignedNumber = $assignedTable["table_number"];
            $reservationFee = str_starts_with($assignedNumber, "VIP Room")
                ? 2500 + (max(0, $guests - 15) * 300)
                : (str_starts_with($assignedNumber, "F") ? 500 : 0);

            // 3. Create Reservation Record
            $resStmt = $pdo->prepare("
                INSERT INTO reservations 
                (customer_id, table_id, reservation_datetime, duration_minutes, number_of_guests, reservation_fee, occasion, occasion_message, dietary_tags, reservation_status, staff_preparation_notes)
                VALUES (?, ?, ?, 120, ?, ?, ?, ?, ?, 'pending', ?)
            ");
            $resStmt->execute([
                $userId,
                $tableId,
                $dateTimeStr,
                $guests,
                $reservationFee,
                $occasion,
                $specialRequests,
                $dietaryTags !== "" ? $dietaryTags : null,
                "Table Assigned: " . $assignedTable["table_number"]
            ]);
            $reservationId = $pdo->lastInsertId();

            $feePaymentId = 0;
            if ($reservationFee > 0) {
                $reservationDownpayment = $reservationPaymentChoice === "full" ? $reservationFee : round($reservationFee * 0.50, 2);
                $feePayment = $pdo->prepare("
                    INSERT INTO payments (reservation_id, amount, payment_method, payment_status, reference_number)
                    VALUES (?, ?, 'other', 'pending', ?)
                ");
                $paymentReference = $reservationPaymentChoice === "full" ? "BV-RES-FULL-" : "BV-RES-DOWNPAYMENT-";
                $feePayment->execute([$reservationId, $reservationDownpayment, $paymentReference . $reservationId]);
                $feePaymentId = (int)$pdo->lastInsertId();
            }

            // Hold the assigned table while the pending reservation awaits review.
            $pdo->prepare("UPDATE restaurant_tables SET table_status = 'reserved' WHERE table_id = ? AND LOWER(table_status) = 'available'")
                ->execute([$tableId]);

            $pdo->commit();

            $reservationLabel = "#RSV-" . str_pad((string)$reservationId, 4, "0", STR_PAD_LEFT);
            $reservationAdminMessage = "New reservation $reservationLabel from $name for $guests guest(s) on "
                . date("M j, Y · g:i A", strtotime($dateTimeStr))
                . " is waiting for admin confirmation. Assigned: " . $assignedTable["table_number"] . ".";
            notifyActiveAdmins($pdo, "New reservation request", $reservationAdminMessage, "new_reservation");

            // Set customer session if guest
            if (!isLoggedIn()) {
                $_SESSION["user_id"] = $userId;
                $_SESSION["full_name"] = $name;
                $_SESSION["email"] = $userEmail;
                $_SESSION["role"] = "customer";
            }

            $_SESSION["res_success_id"] = $reservationId;

            // Determine next step based on required pre-order choice
            if ($preorderOption === "preorder_now") {
                $nextRedirect = "menu.php?reservation_id=$reservationId";
            } else {
                $token = bin2hex(random_bytes(16));
                $expires = date('Y-m-d H:i:s', strtotime('+7 days'));
                $stmt = $pdo->prepare('INSERT INTO reservation_tokens (token, reservation_id, expires_at) VALUES (?, ?, ?)');
                $stmt->execute([$token, $reservationId, $expires]);
                $pdo->prepare('UPDATE reservations SET preorder_pending = 1, preorder_token = ? WHERE reservation_id = ?')->execute([$token, $reservationId]);
                if (function_exists('sendPreorderEmail')) {
                    sendPreorderEmail($userEmail, $reservationId, $token);
                }
                $nextRedirect = "receipt.php?reservation_id=$reservationId";
            }

            // Collect the selected reservation payment before continuing to menu or receipt.
            if ($feePaymentId > 0 && $preorderOption === "order_later") {
                $_SESSION["after_res_payment_redirect"] = $nextRedirect;
                header("Location: sample_payment.php?payment_id=" . $feePaymentId);
            } else {
                header("Location: " . $nextRedirect);
            }
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
    $pdo->rollBack();
}
            $error = $e->getMessage();
        }
    }
    }
}

include "../includes/header.php";
?>

<!-- ==========================================
     HERO HEADER (Design Reference #5)
     ========================================== -->
<div class="page-hero-banner text-center reservation-hero">
    <div class="container">
        <span class="hero-subtitle-tag mb-1">PLAN YOUR VISIT</span>
        <h1 class="page-hero-title mb-2">Reserve a table</h1>
        <p class="page-hero-desc mx-auto mb-0">Choose your date, time, and party size. We’ll confirm your request soon.</p>
    </div>
</div>

<div class="container reservation-page py-3 pb-4">

    <?php if ($activeReservation): ?>
        <div class="card border-0 shadow-sm mx-auto overflow-hidden" style="max-width: 760px; border-radius: 18px;">
            <div class="p-4 text-white d-flex align-items-center gap-3" style="background: linear-gradient(135deg, var(--primary-dark), var(--primary));">
                <span class="d-inline-flex align-items-center justify-content-center rounded-circle flex-shrink-0" style="width: 44px; height: 44px; background: rgba(230, 220, 184, 0.18); color: var(--tan-accent);">
                    <i class="bi bi-calendar-check fs-5" aria-hidden="true"></i>
                </span>
                <div>
                    <span class="text-uppercase d-block fw-bold" style="font-size: 10px; letter-spacing: 1.8px; color: var(--tan-accent);">Your Upcoming Reservation</span>
                    <h2 class="h4 font-serif fw-bold mb-0 text-white">You already have a reservation booked</h2>
                </div>
            </div>
            <div class="p-4 p-md-5 bg-white">
                <p class="text-muted mb-3">To keep one active reservation per customer account, finish or cancel this reservation before booking another.</p>
                <div class="rounded-4 border p-3 p-md-4 mb-3" style="background: #f8f6f1;">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                        <div>
                            <div class="fw-bold fs-5 text-dark"><?= e($activeReservation["table_number"] ?? "Table assignment pending") ?></div>
                            <div class="text-dark mt-1"><i class="bi bi-calendar-event me-2 text-success"></i><?= e(date("l, F j, Y", strtotime($activeReservation["reservation_datetime"]))) ?> at <?= e(date("g:i A", strtotime($activeReservation["reservation_datetime"]))) ?></div>
                        </div>
                        <span class="badge rounded-pill px-3 py-2 bg-success-subtle text-success-emphasis border border-success-subtle"><?= e(ucfirst($activeReservation["reservation_status"])) ?></span>
                    </div>
                    <div class="small text-muted mt-2"><i class="bi bi-people me-1"></i><?= (int)$activeReservation["number_of_guests"] ?> guests</div>
                </div>
                <?php if ($error): ?><div class="alert alert-warning rounded-3 mb-3"><?= e($error) ?></div><?php endif; ?>
                <a href="my_reservations.php" class="btn btn-bella-primary rounded-pill px-4 py-2 fw-semibold">
                    <i class="bi bi-calendar3 me-1"></i>View my reservations
                </a>
            </div>
        </div>
    <?php else: ?>

    <!-- MAIN RESERVATION FORM CARD (Design Reference #5) -->
    <div class="res-card-container reservation-card shadow-sm border" style="border-radius: 20px;">
        <form method="POST" action="reservation.php" id="resForm"
              data-confirm="Send this table reservation request?"
              data-confirm-title="Confirm Reservation?"
              data-confirm-text="Send Request"
              data-confirm-variant="primary">
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="reservation_time" id="inputResTime" value="<?= e($selectedTime) ?>">

            <?php if ($error): ?>
                <div id="reservationFormError" class="alert alert-danger rounded-4 mb-4" role="alert" aria-live="assertive" tabindex="-1">
                    <i class="bi bi-exclamation-triangle-fill me-2" aria-hidden="true"></i><?= e($error) ?>
                </div>
            <?php endif; ?>

            <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 rounded-4 border px-3 py-2 mb-4" style="background: #f8f6f1;" role="note">
                <div class="d-flex align-items-center gap-2 small text-dark">
                    <i class="bi bi-info-circle-fill text-success" aria-hidden="true"></i>
                    <span><strong>Required details:</strong> Complete all fields marked <span class="text-danger fw-bold">*</span> before sending your request.</span>
                </div>
                <button type="button" class="btn btn-sm btn-light border rounded-pill px-3 fw-semibold" data-bs-toggle="modal" data-bs-target="#reservationTermsModal">
                    <i class="bi bi-file-text me-1" aria-hidden="true"></i>Fees &amp; Terms
                </button>
            </div>

            <div class="row g-4 reservation-columns">
            <div class="col-lg-6">

            <!-- GUEST COUNT AND AUTOMATIC TABLE CATEGORY -->
            <div class="d-flex align-items-center justify-content-between mb-3 pb-2 border-bottom">
                <h3 class="font-serif mb-0 fs-4"><span class="reservation-step">1</span> Choose your visit</h3>
                <span class="small text-muted">Tue–Sun</span>
            </div>

            <!-- GUESTS & DATE PICKER -->
            <div class="row g-3 mb-3">
                <div class="col-sm-5">
                    <label for="guestCount" class="form-label fw-semibold text-dark small">Number of guests <span class="text-danger" aria-hidden="true">*</span></label>
                    <input type="number" id="guestCount" name="number_of_guests" class="form-control form-control-bella fw-bold" min="1" max="20" step="1" value="<?= (int)$guests ?>" required>
                    <small class="text-muted d-block mt-1">1–20 guests per booking</small>
                </div>
                <div class="col-sm-7">
                    <label for="datePicker" class="form-label fw-semibold text-dark small">Reservation date <span class="text-danger" aria-hidden="true">*</span></label>
                    <input type="date" name="reservation_date" id="datePicker" class="form-control form-control-bella" 
                           value="<?= e($selectedDate) ?>" min="<?= date('Y-m-d') ?>" required>
                    <small class="text-muted d-block mt-1">
                        <i class="bi bi-calendar3 me-1"></i>Open Tuesday to Sunday
                    </small>
                </div>
            </div>

            <div class="mb-3">
                <label for="tableCategory" class="form-label fw-semibold text-dark small">Table or room preference <span class="text-muted fw-normal">(optional)</span></label>
                <select id="tableCategory" name="table_category" class="form-select form-control-bella">
                    <option value="auto" <?= $selectedTableCategory === "auto" ? "selected" : "" ?>>Auto-assign the smallest suitable option (recommended)</option>
                    <option value="standard" <?= $selectedTableCategory === "standard" ? "selected" : "" ?>>Standard Table, up to 4 guests · No fee</option>
                    <option value="family" <?= $selectedTableCategory === "family" ? "selected" : "" ?>>Family Table, up to 8 guests · ₱500</option>
                    <option value="vip" <?= $selectedTableCategory === "vip" ? "selected" : "" ?>>VIP Function Room, up to 20 guests · ₱2,500 + ₱300 each guest over 15</option>
                </select>
            </div>

            <!-- TIME SLOTS -->
            <div>
                <span class="form-label fw-semibold text-dark small d-block mb-1">Choose a time <span class="text-danger" aria-hidden="true">*</span></span>
                <small class="text-muted d-block mb-3">Pick a two-hour dining block. Your selected time is highlighted.</small>
                <div class="row g-2 reservation-time-grid">
                    <?php 
                    $timeSlots = [
                        "10:00:00" => ["start" => "10 AM", "end" => "12 PM", "period" => "Lunch"],
                        "12:00:00" => ["start" => "12 PM", "end" => "2 PM", "period" => "Lunch"],
                        "14:00:00" => ["start" => "2 PM", "end" => "4 PM", "period" => "Afternoon"],
                        "16:00:00" => ["start" => "4 PM", "end" => "6 PM", "period" => "Afternoon"],
                        "18:00:00" => ["start" => "6 PM", "end" => "8 PM", "period" => "Dinner"],
                        "20:00:00" => ["start" => "8 PM", "end" => "10 PM", "period" => "Dinner"]
                    ];
                    foreach ($timeSlots as $val => $slot): 
                        $isActive = ($selectedTime === $val);
                    ?>
                        <div class="col-6 col-sm-4">
                            <button type="button" class="time-slot-pill <?= $isActive ? 'active' : '' ?>" aria-label="<?= e($slot["start"] . ' to ' . $slot["end"] . ', two-hour ' . strtolower($slot["period"]) . ' dining block') ?>" aria-pressed="<?= $isActive ? 'true' : 'false' ?>" onclick="selectTimeSlot('<?= $val ?>', this)">
                                <span class="time-slot-period"><?= e($slot["period"]) ?></span>
                                <span class="time-slot-range"><span><?= e($slot["start"]) ?></span><i class="bi bi-arrow-right" aria-hidden="true"></i><span><?= e($slot["end"]) ?></span></span>
                                <span class="time-slot-duration"><i class="bi bi-clock me-1" aria-hidden="true"></i>2-hour dining block</span>
                                <span class="time-slot-selected"><i class="bi bi-check-circle-fill" aria-hidden="true"></i><span class="visually-hidden">Selected</span></span>
                            </button>
                        </div>
                    <?php endforeach; ?>
                </div>
                <small class="text-muted d-block mt-3">
                    <i class="bi bi-info-circle me-1"></i>Open Tuesday to Sunday, 10:00 AM–10:00 PM.
                </small>
            </div>

            </div>
            <div class="col-lg-6">

            <!-- CONTACT & OCCASION FIELDS -->
            <div class="d-flex align-items-center mb-3 pb-2 border-bottom">
                <h3 class="font-serif mb-0 fs-4"><span class="reservation-step">2</span> Your details</h3>
            </div>
            <div class="row g-3 reservation-contact-fields">
                <div class="col-md-6">
                    <label for="reservationFullName" class="form-label fw-semibold text-dark small">Full name <span class="text-danger" aria-hidden="true">*</span></label>
                    <input type="text" id="reservationFullName" name="full_name" class="form-control form-control-bella" 
                           placeholder="Alex Morgan" value="<?= e($fullName) ?>" required>
                </div>
                <div class="col-md-6">
                    <label for="reservationEmail" class="form-label fw-semibold text-dark small">Email address <span class="text-danger" aria-hidden="true">*</span></label>
                    <input type="email" id="reservationEmail" name="email" class="form-control form-control-bella" 
                           placeholder="alex.morgan@email.com" value="<?= e($email) ?>" required>
                </div>

                <div class="col-md-6">
                    <label for="reservationPhone" class="form-label fw-semibold text-dark small">Phone number <span class="text-danger" aria-hidden="true">*</span> <span class="text-muted">(11 digits)</span></label>
                    <input type="text" id="reservationPhone" name="phone" class="form-control form-control-bella" 
                           placeholder="09171234567" value="<?= e($phone) ?>" required>
                </div>
                <div class="col-md-6">
                    <label class="form-label fw-semibold text-dark small">Celebrating? (optional)</label>
                    <select name="occasion" class="form-select form-control-bella">
                        <option value="none">Casual Dining</option>
                        <option value="birthday">Birthday Celebration</option>
                        <option value="anniversary">Anniversary</option>
                        <option value="date_night">Romantic Date Night</option>
                        <option value="other">Business / Other</option>
                    </select>
                </div>

                <div class="col-12">
                    <label class="form-label fw-semibold text-dark small d-block mb-2">Dietary preferences &amp; allergens <span class="text-muted fw-normal">(optional)</span></label>
                    <div class="d-flex flex-wrap gap-2">
                        <?php foreach (['Shellfish-Free', 'Nut-Free', 'Vegetarian', 'Dairy-Free', 'Gluten-Free', 'No Pork'] as $dTag): ?>
                            <label class="res-dietary-chip">
                                <input type="checkbox" name="dietary_tags[]" value="<?= e($dTag) ?>" class="form-check-input mt-0">
                                <span><?= e($dTag) ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="col-12">
                    <label class="form-label fw-semibold text-dark small">Notes for our team (optional)</label>
                    <textarea name="special_requests" class="form-control form-control-bella" rows="3" 
                              placeholder="A quiet table by the window, if possible."></textarea>
                </div>
            </div>

            </div>

            <!-- CONFIRM BUTTON & LIVE STATUS BANNER -->
            <div class="col-12 pt-2 border-top">
                <div id="availabilityAlert" class="alert d-none mb-3 py-2 px-3 rounded-3" role="alert">
                    <div class="d-flex align-items-center">
                        <i id="availabilityIcon" class="bi bi-info-circle-fill me-2 fs-5"></i>
                        <span id="availabilityText" class="small fw-semibold"></span>
                    </div>
                </div>

                <div class="reservation-summary d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
                    <div>
                        <span class="reservation-summary-label">Estimated table or room fee due upfront</span>
                        <strong id="tableEstimate"></strong>
                        <small class="d-block text-muted">Your request is pending until the restaurant confirms it.</small>
                    </div>
                    <i class="bi bi-check2-circle" aria-hidden="true"></i>
                </div>

                <div class="mb-3">
                    <span class="form-label fw-semibold text-dark small d-block mb-2">Ordering option <span class="text-danger">*</span></span>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="res-preorder-card" for="preorderNow">
                                <input class="form-check-input mt-0" type="radio" name="preorder_option" value="preorder_now" id="preorderNow" <?= $selectedPreorderOption === 'preorder_now' ? 'checked' : '' ?> required>
                                <span class="res-card-icon"><i class="bi bi-bag-heart" aria-hidden="true"></i></span>
                                <span>
                                    <strong class="d-block">Reserve &amp; pre-order now</strong>
                                    <small class="text-muted">Pay the food in full at checkout; choose downpayment or full payment for the reservation fee</small>
                                </span>
                            </label>
                        </div>
                        <div class="col-md-6">
                            <label class="res-preorder-card" for="orderLater">
                                <input class="form-check-input mt-0" type="radio" name="preorder_option" value="order_later" id="orderLater" <?= $selectedPreorderOption === 'order_later' ? 'checked' : '' ?> required>
                                <span class="res-card-icon"><i class="bi bi-clock-history" aria-hidden="true"></i></span>
                                <span>
                                    <strong class="d-block">Reserve now, order later</strong>
                                    <small class="text-muted">Pay 50% downpayment or full reservation fee</small>
                                </span>
                            </label>
                        </div>
                    </div>
                </div>
                <div id="reservationPaymentChoice" class="mb-3 d-none" hidden>
                    <span class="form-label fw-semibold text-dark small d-block mb-2">Reservation fee payment</span>
                    <div class="row g-2">
                        <div class="col-md-6">
                            <label class="res-preorder-card" for="payDownpayment">
                                <input class="form-check-input mt-0" type="radio" name="reservation_payment_choice" value="downpayment" id="payDownpayment" <?= $selectedReservationPaymentChoice === 'downpayment' ? 'checked' : '' ?>>
                                <span class="res-card-icon"><i class="bi bi-cash-coin" aria-hidden="true"></i></span>
                                <span>
                                    <strong class="d-block">Pay 50% downpayment</strong>
                                    <small class="text-muted">Settle the remaining balance on-site</small>
                                </span>
                            </label>
                        </div>
                        <div class="col-md-6">
                            <label class="res-preorder-card" for="payFull">
                                <input class="form-check-input mt-0" type="radio" name="reservation_payment_choice" value="full" id="payFull" <?= $selectedReservationPaymentChoice === 'full' ? 'checked' : '' ?>>
                                <span class="res-card-icon"><i class="bi bi-wallet2" aria-hidden="true"></i></span>
                                <span>
                                    <strong class="d-block">Pay full reservation fee</strong>
                                    <small class="text-muted">Settle the complete fee upfront</small>
                                </span>
                            </label>
                        </div>
                    </div>
                </div>

                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 rounded-3 border px-3 py-2 mb-3" style="background: #faf8f3;">
                    <div class="form-check mb-0">
                        <input class="form-check-input" type="checkbox" name="terms_accepted" value="1" id="reservationTerms" required>
                        <label class="form-check-label small text-dark" for="reservationTerms">I have read and agree to the reservation <button type="button" class="btn btn-link btn-sm p-0 align-baseline fw-semibold text-success text-decoration-none" data-bs-toggle="modal" data-bs-target="#reservationTermsModal">Terms &amp; Conditions</button>.</label>
                    </div>
                </div>

                <button type="submit" id="submitResBtn" class="btn btn-bella-primary w-100 rounded-pill fw-bold shadow-sm py-3">
                    <i class="bi bi-calendar-check me-1"></i>
                    <span>Send reservation request</span>
                </button>
            </div>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<div class="modal fade" id="reservationTermsModal" tabindex="-1" aria-labelledby="reservationTermsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content border-0 shadow-lg overflow-hidden" style="border-radius: 18px;">
            <div class="modal-header border-0 text-white px-4 py-3" style="background: linear-gradient(135deg, var(--primary-dark), var(--primary));">
                <div class="d-flex align-items-center gap-3">
                    <span class="d-inline-flex align-items-center justify-content-center rounded-circle" style="width: 40px; height: 40px; background: rgba(230, 220, 184, 0.18); color: var(--tan-accent);">
                        <i class="bi bi-calendar2-check fs-5" aria-hidden="true"></i>
                    </span>
                    <div>
                        <span class="text-uppercase d-block fw-bold" style="font-size: 10px; letter-spacing: 1.8px; color: var(--tan-accent);">Booking Policy &amp; Guidelines</span>
                        <h2 class="modal-title fs-5 font-serif fw-bold mb-0" id="reservationTermsModalLabel">Reservation Terms &amp; Conditions</h2>
                    </div>
                </div>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4" style="background: var(--cream-bg);">
                <div id="reservationTermsScroll" class="bg-white border rounded-4 p-3 p-md-4 shadow-sm" style="max-height: 48vh; overflow-y: auto;">
                    <h3 class="h6 fw-bold">Table assignment, categories, and fees</h3>
                    <p class="small">Auto-assignment chooses the smallest suitable available option. You can also request a category below, including the VIP Function Room for a smaller group; the exact numbered table or room is still assigned based on availability. Standard Tables have no reservation fee. Family Tables have a ₱500 reservation fee and require a ₱1,000 minimum food order. The VIP Function Room has a ₱2,500 base fee plus ₱300 per guest above 15 (maximum 20). Choose a 50% downpayment or full reservation-fee payment with either booking option. Pre-order food is paid in full at checkout; the reservation payment choice applies only to the table or room fee.</p>
                    <h3 class="h6 fw-bold mt-4">Other reservation terms</h3>
                    <ul class="list-unstyled mb-0 d-flex flex-column gap-3 small">
                        <li class="d-flex gap-3 align-items-start">
                            <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">1</span>
                            <span class="text-dark">Reservations are for one room or table. You may request a category; the exact numbered room or table is assigned based on availability.</span>
                        </li>
                        <li class="d-flex gap-3 align-items-start">
                            <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">2</span>
                            <span class="text-dark">Family Tables require a <strong>₱1,000 minimum food order</strong> upon seating and have a <strong>₱500 reservation fee</strong>. The VIP Function Room has a <strong>₱2,500 base fee</strong> plus <strong>₱300 per guest</strong> above 15, up to 20 guests.</span>
                        </li>
                        <li class="d-flex gap-3 align-items-start">
                            <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">3</span>
                            <span class="text-dark"><strong>“Reserve now, order later”</strong> requires the selected reservation payment before the receipt is shown; any unpaid reservation balance is due at the restaurant. <strong>“Reserve and pre-order now”</strong> sends you to checkout, where the food order is paid in full and your selected reservation-fee amount is included in the total.</span>
                        </li>
                        <li class="d-flex gap-3 align-items-start">
                            <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">4</span>
                            <span class="text-dark">Tables are held for up to <strong>15 minutes</strong> after the reservation time. After the grace period, the table may be released to walk-in guests.</span>
                        </li>
                        <li class="d-flex gap-3 align-items-start">
                            <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">5</span>
                            <span class="text-dark">Cancellation requests must be submitted at least <strong>2 hours before</strong> the reservation time and are subject to staff review.</span>
                        </li>
                        <li class="d-flex gap-3 align-items-start">
                            <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">6</span>
                            <span class="text-dark">VIP and Family reservation fees are <strong>non-refundable</strong> for same-day cancellations.</span>
                        </li>
                        <li class="d-flex gap-3 align-items-start">
                            <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">7</span>
                            <span class="text-dark">Outside food and beverages are not permitted inside the dining premises.</span>
                        </li>
                        <li class="d-flex gap-3 align-items-start">
                            <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">8</span>
                            <span class="text-dark">Card, GCash, and Maya checkout options are <strong>demo-only</strong> and do not process real payments. Settle real on-site payments directly with restaurant staff.</span>
                        </li>
                    </ul>
                </div>
            </div>
            <div class="modal-footer border-0 bg-white px-4 py-3 d-flex justify-content-between">
                <small id="reservationTermsScrollHint" class="text-muted">Scroll through the information to continue.</small>
                <button type="button" id="reservationTermsAccept" class="btn btn-bella-primary rounded-pill px-4" disabled>I have read and agree</button>
            </div>
        </div>
    </div>
</div>

<script>
const reservationFormError = document.getElementById('reservationFormError');
if (reservationFormError) {
    // Clear the shared form scroll restore so it cannot leave this error above the viewport.
    sessionStorage.removeItem('samePageScrollY:' + location.pathname);
    window.addEventListener('load', () => requestAnimationFrame(() => {
        reservationFormError.scrollIntoView({ behavior: 'smooth', block: 'center' });
        reservationFormError.focus({ preventScroll: true });
    }), { once: true });
}

const reservationTermsModalElement = document.getElementById('reservationTermsModal');
const getReservationTermsModal = () => bootstrap.Modal.getOrCreateInstance(reservationTermsModalElement);
const reservationTermsScroll = document.getElementById('reservationTermsScroll');
const reservationTermsAccept = document.getElementById('reservationTermsAccept');
const reservationTermsHint = document.getElementById('reservationTermsScrollHint');
const reservationTermsCheckbox = document.getElementById('reservationTerms');
let reservationTermsReadAndAccepted = false;

function updateReservationTermsReadiness() {
    const reachedEnd = reservationTermsScroll.scrollTop + reservationTermsScroll.clientHeight >= reservationTermsScroll.scrollHeight - 4;
    reservationTermsAccept.disabled = !reachedEnd;
    reservationTermsHint.textContent = reachedEnd ? 'You can now confirm your agreement.' : 'Scroll through the information to continue.';
}

reservationTermsModalElement.addEventListener('shown.bs.modal', () => {
    reservationTermsScroll.scrollTop = 0;
    updateReservationTermsReadiness();
});
reservationTermsScroll.addEventListener('scroll', updateReservationTermsReadiness);
reservationTermsCheckbox.addEventListener('click', event => {
    if (!reservationTermsReadAndAccepted) {
        event.preventDefault();
        getReservationTermsModal().show();
    }
});
reservationTermsAccept.addEventListener('click', () => {
    reservationTermsReadAndAccepted = true;
    reservationTermsCheckbox.checked = true;
    getReservationTermsModal().hide();
});

const guestCountInput = document.getElementById('guestCount');
const datePickerInput = document.getElementById('datePicker');
const tableCategoryInput = document.getElementById('tableCategory');
const tableEstimate = document.getElementById('tableEstimate');
const availabilityAlert = document.getElementById('availabilityAlert');
const availabilityIcon = document.getElementById('availabilityIcon');
const availabilityText = document.getElementById('availabilityText');
const submitResBtn = document.getElementById('submitResBtn');

let checkDebounceTimer = null;

function updateTableEstimate() {
    const guests = Math.max(1, parseInt(guestCountInput.value || '1', 10));
    let preference = tableCategoryInput.value;
    const categoryLimits = { standard: 4, family: 8, vip: 20 };
    Object.entries(categoryLimits).forEach(([key, capacity]) => {
        const option = tableCategoryInput.querySelector(`option[value="${key}"]`);
        const canFitParty = guests <= capacity;
        option.hidden = !canFitParty;
        option.disabled = !canFitParty;
    });
    if (tableCategoryInput.selectedOptions[0]?.disabled) tableCategoryInput.value = 'auto';
    preference = tableCategoryInput.value;

    let category = 'Standard table';
    let fee = 0;
    if (preference === 'vip' || (preference === 'auto' && guests > 8 && guests <= 20)) {
        category = 'VIP Function Room';
        fee = 2500 + Math.max(0, guests - 15) * 300;
    } else if (preference === 'family' || (preference === 'auto' && guests > 4 && guests <= 8)) {
        category = 'Family table';
        fee = 500;
    } else if (guests > 20) {
        category = 'Contact us for large groups';
    }
    tableEstimate.textContent = fee > 0
        ? `${category} · Reservation fee: ₱${fee.toLocaleString('en-PH', {minimumFractionDigits: 2})}`
        : (category === 'Family table'
            ? `${category} · ₱500 reservation fee; ₱1,000 minimum food order upon seating`
            : `${category} · No reservation fee`);

    clearTimeout(checkDebounceTimer);
    checkDebounceTimer = setTimeout(checkLiveTableAvailability, 300);
}

function checkLiveTableAvailability() {
    const guests = parseInt(guestCountInput.value || '1', 10);
    const date = datePickerInput.value;
    const time = document.getElementById('inputResTime').value;

    if (!date || !time) return;

    const category = tableCategoryInput.value;
    fetch(`check_availability.php?guests=${encodeURIComponent(guests)}&date=${encodeURIComponent(date)}&time=${encodeURIComponent(time)}&category=${encodeURIComponent(category)}`)
        .then(res => res.json())
        .then(data => {
            availabilityAlert.classList.remove('d-none', 'alert-success', 'alert-danger', 'alert-warning');
            if (data.available) {
                availabilityAlert.classList.add('alert-success');
                availabilityIcon.className = 'bi bi-check-circle-fill me-2 fs-5 text-success';
                availabilityText.textContent = data.message || `Table assigned: ${data.table_number} (Seats up to ${data.capacity} guests).`;
                submitResBtn.disabled = false;
                submitResBtn.classList.remove('opacity-50');
            } else {
                availabilityAlert.classList.add('alert-danger');
                availabilityIcon.className = 'bi bi-exclamation-triangle-fill me-2 fs-5 text-danger';
                availabilityText.textContent = data.message || "No table available.";
                submitResBtn.disabled = true;
                submitResBtn.classList.add('opacity-50');
            }
        })
        .catch(() => {
            // In case of network check failure, let form submit validate server-side
            availabilityAlert.classList.add('d-none');
            submitResBtn.disabled = false;
        });
}

guestCountInput.addEventListener('input', updateTableEstimate);
tableCategoryInput.addEventListener('change', updateTableEstimate);
datePickerInput.addEventListener('change', () => {
    clearTimeout(checkDebounceTimer);
    checkDebounceTimer = setTimeout(checkLiveTableAvailability, 200);
});
updateTableEstimate();

function selectTimeSlot(val, elem) {
    document.getElementById('inputResTime').value = val;
    document.querySelectorAll('.time-slot-pill').forEach(el => el.classList.remove('active'));
    document.querySelectorAll('.time-slot-pill').forEach(el => el.setAttribute('aria-pressed', 'false'));
    elem.classList.add('active');
    elem.setAttribute('aria-pressed', 'true');
    checkLiveTableAvailability();
}

// Ordering option: update submit button label dynamically
const orderingRadios = document.querySelectorAll('input[name="preorder_option"]');
const reservationPaymentChoice = document.getElementById('reservationPaymentChoice');
const submitBtnLabel = submitResBtn ? submitResBtn.querySelector('span') : null;

function updateReservationPaymentChoice() {
    const hasOrderingChoice = Array.from(orderingRadios).some(radio => radio.checked);
    reservationPaymentChoice.hidden = !hasOrderingChoice;
    reservationPaymentChoice.classList.toggle('d-none', !hasOrderingChoice);
    reservationPaymentChoice.querySelectorAll('input').forEach(input => {
        input.disabled = !hasOrderingChoice;
        input.required = hasOrderingChoice;
    });
}

function updateSubmitLabel() {
    const chosen = document.querySelector('input[name="preorder_option"]:checked');
    if (!chosen || !submitBtnLabel) return;
    if (chosen.value === 'preorder_now') {
        submitBtnLabel.textContent = 'Choose payment & go to menu';
    } else {
        submitBtnLabel.textContent = 'Choose payment & continue';
    }
}

orderingRadios.forEach(r => r.addEventListener('change', () => { updateSubmitLabel(); updateReservationPaymentChoice(); }));
updateReservationPaymentChoice();

// Prevent submit if no ordering option selected
document.getElementById('resForm').addEventListener('submit', function(e) {
    const chosen = document.querySelector('input[name="preorder_option"]:checked');
    if (!chosen) {
        e.preventDefault();
        // Highlight the ordering option section
        const section = document.querySelector('input[name="preorder_option"]').closest('.mb-3');
        section.scrollIntoView({ behavior: 'smooth', block: 'center' });
        const cards = section.querySelectorAll('.res-preorder-card');
        cards.forEach(c => {
            c.style.borderColor = 'var(--bs-danger, #dc3545)';
            setTimeout(() => c.style.borderColor = '', 2000);
        });
        // Show a small inline warning
        let warn = section.querySelector('.order-required-warn');
        if (!warn) {
            warn = document.createElement('small');
            warn.className = 'text-danger d-block mt-1 order-required-warn';
            warn.textContent = 'Please choose an ordering option to continue.';
            section.appendChild(warn);
        }
        setTimeout(() => warn && warn.remove(), 3000);
    }
});
</script>

<?php include "../includes/footer.php"; ?>
