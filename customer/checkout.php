<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

if (!isLoggedIn()) {
    header("Location: ../auth/register.php?msg=account_required&redirect=checkout");
    exit;
}
requireRole("customer");
ensureUniqueFeaturesSchema($pdo);

$pageTitle = "Checkout";
$restaurantToday = new DateTimeImmutable("now", new DateTimeZone("Asia/Manila"));
$isRestaurantMonday = $restaurantToday->format("N") === "1";

// Ensure bag has items
if (empty($_SESSION["cart"])) {
    header("Location: menu.php");
    exit;
}
$error = "";
$success = "";
$cartNotice = "";

// Refresh prices and availability so the submitted order always uses current menu data.
$cartItemQuery = $pdo->prepare("SELECT m.food_id, m.food_name, m.price, m.image, m.availability, c.category_name FROM menu_items m LEFT JOIN food_categories c ON c.category_id = m.category_id WHERE m.food_id = ? LIMIT 1");
foreach ($_SESSION["cart"] as $cartKey => $cartItem) {
    $foodId = filter_var($cartItem["food_id"] ?? $cartKey, FILTER_VALIDATE_INT);
    if (!$foodId) {
        unset($_SESSION["cart"][$cartKey]);
        $cartNotice = "An invalid item was removed from your bag.";
        continue;
    }
    $cartItemQuery->execute([$foodId]);
    $currentItem = $cartItemQuery->fetch(PDO::FETCH_ASSOC);
    if (!$currentItem || !(int)$currentItem["availability"]) {
        unset($_SESSION["cart"][$cartKey]);
        $cartNotice = "Unavailable dishes were removed from your bag. Please review your updated order.";
        continue;
    }
    $addonDelta = isset($cartItem["base_price"]) ? max(0, (float)$cartItem["price"] - (float)$cartItem["base_price"]) : 0;
    $_SESSION["cart"][$cartKey]["food_id"] = (int)$currentItem["food_id"];
    $_SESSION["cart"][$cartKey]["food_name"] = $currentItem["food_name"];
    $_SESSION["cart"][$cartKey]["base_price"] = (float)$currentItem["price"];
    $_SESSION["cart"][$cartKey]["price"] = (float)$currentItem["price"] + $addonDelta;
    $_SESSION["cart"][$cartKey]["image"] = $currentItem["image"];
    $_SESSION["cart"][$cartKey]["category_name"] = $currentItem["category_name"];
}
if (empty($_SESSION["cart"])) {
    $_SESSION["checkout_cart_notice"] = $cartNotice ?: "Your dishes are no longer available. Please choose another item.";
    header("Location: menu.php");
    exit;
}
$hasRequiredMainOrMerienda = false;
foreach ($_SESSION["cart"] as $cartItem) {
    $categoryName = strtolower((string)($cartItem["category_name"] ?? ""));
    if (str_contains($categoryName, "main") || str_contains($categoryName, "merienda")) {
        $hasRequiredMainOrMerienda = true;
        break;
    }
}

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

// Load the customer's upcoming bookings so a preorder can be tied to its table.
$selectedReservationId = filter_var(
    $_POST["reservation_id"] ?? $_GET["reservation_id"] ?? ($_SESSION["preorder_reservation_id"] ?? 0),
    FILTER_VALIDATE_INT
);

// If order is linked to a reservation, it is automatically and strictly a Dine-in order
if (!empty($selectedReservationId)) {
    $orderType = "dine_in";
    $_SESSION["order_type"] = "dine_in";
} else {
    $orderType = $_POST["order_type"] ?? ($_SESSION["order_type"] ?? "pickup");
}

// Walk-in dine-in checkout creates a same-day reservation, so on Mondays keep
// ordering available through pickup while preventing that reservation path.
if ($isRestaurantMonday && empty($selectedReservationId)) {
    $orderType = "pickup";
    $_SESSION["order_type"] = "pickup";
}

$paymentMethodChoice = $_POST["payment_method"] ?? "card";
$walkInGuests = filter_var($_POST["number_of_guests"] ?? 2, FILTER_VALIDATE_INT);
if ($walkInGuests === false || $walkInGuests < 1) $walkInGuests = 2;

$reservationOptions = [];
$reservationQuery = $pdo->prepare("
    SELECT r.reservation_id, r.table_id, r.reservation_datetime, r.number_of_guests, r.reservation_fee, r.reservation_status,
           (SELECT p.payment_status FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_status,
           (SELECT p.amount FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_amount,
           COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL AND p.payment_status = 'paid'), 0) AS fee_paid_amount,
           t.table_number, t.capacity
    FROM reservations r
    LEFT JOIN restaurant_tables t ON t.table_id = r.table_id
    WHERE r.customer_id = ?
      AND r.reservation_status IN ('pending', 'confirmed')
      AND DATE_ADD(r.reservation_datetime, INTERVAL r.duration_minutes MINUTE) > NOW()
    ORDER BY r.reservation_datetime ASC
");
$reservationQuery->execute([$customerId]);
$reservationOptions = $reservationQuery->fetchAll(PDO::FETCH_ASSOC);
$selectedReservation = null;
foreach ($reservationOptions as $reservationOption) {
    if ((int)$reservationOption["reservation_id"] === (int)$selectedReservationId) {
        $selectedReservation = $reservationOption;
        break;
    }
}

// Calculate the food subtotal; any already-paid consumable reservation fee is credited below.
$subtotal = 0;
$itemCount = 0;
foreach ($_SESSION["cart"] as $it) {
    $subtotal += ($it["price"] * $it["quantity"]);
    $itemCount += $it["quantity"];
}
$serviceFee = round($subtotal * 0.005, 2);
$taxAmount = round($subtotal * 0.012, 2);
$grossTotal = $subtotal + $serviceFee + $taxAmount;
$expectedReservationFee = 0.00;
$grandTotal = $grossTotal;

// Preview an available table if dine-in is selected
$previewTable = null;
$previewReservationFee = 0.00;
$dineInRestrictedMessage = "";
$isDineInAllowed = true;

if ($isRestaurantMonday && !$selectedReservation) {
    $dineInRestrictedMessage = "The restaurant is closed for dine-in reservations on Mondays. Takeout / Pickup orders are still available.";
    $isDineInAllowed = false;
}

if ($orderType === "dine_in" && !$selectedReservation && !$isRestaurantMonday) {
    // Check if any tables match
    $maxCapStmt = $pdo->query("SELECT MAX(capacity) AS max_cap FROM restaurant_tables WHERE table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'");
    $maxTableCapacity = (int)($maxCapStmt->fetchColumn() ?: 20);

    if ($walkInGuests > $maxTableCapacity) {
        $dineInRestrictedMessage = "Our largest table seats up to $maxTableCapacity guests. A party of $walkInGuests cannot be seated at one table.";
        $isDineInAllowed = false;
    } else {
        $tblStmt = $pdo->prepare("
            SELECT table_id, table_number, capacity 
            FROM restaurant_tables 
            WHERE LOWER(table_status) = 'available'
              AND table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
              AND capacity >= ?
              AND table_id NOT IN (
                  SELECT table_id FROM reservations
                  WHERE table_id IS NOT NULL AND reservation_status IN ('confirmed','pending')
                    AND reservation_datetime < DATE_ADD(NOW(), INTERVAL 120 MINUTE)
                    AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW()
              )
            ORDER BY capacity ASC, table_number ASC 
            LIMIT 1
        ");
        $tblStmt->execute([$walkInGuests]);
        $previewTable = $tblStmt->fetch(PDO::FETCH_ASSOC);
        if ($previewTable) {
            $previewReservationFee = str_starts_with($previewTable["table_number"], "VIP Room")
                ? 2500 + max(0, $walkInGuests - 15) * 300
                : (str_starts_with($previewTable["table_number"], "F") ? 500 : 0);
        } else {
            $isDineInAllowed = false;
            $checkAny = $pdo->query("
                SELECT MAX(capacity) as max_avail, COUNT(*) as free_cnt
                FROM restaurant_tables
                WHERE LOWER(table_status) = 'available'
                  AND table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
                  AND table_id NOT IN (
                      SELECT table_id FROM reservations
                      WHERE table_id IS NOT NULL AND reservation_status IN ('confirmed','pending')
                        AND reservation_datetime < DATE_ADD(NOW(), INTERVAL 120 MINUTE)
                        AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW()
                  )
            ")->fetch(PDO::FETCH_ASSOC);

            $freeCnt = (int)($checkAny["free_cnt"] ?? 0);
            $maxAvail = (int)($checkAny["max_avail"] ?? 0);

            if ($freeCnt === 0) {
                $dineInRestrictedMessage = "All dine-in tables are fully occupied right now. Please choose Takeout / Pickup or book a future reservation.";
            } else {
                $dineInRestrictedMessage = "No available table can accommodate $walkInGuests guests (largest available seats $maxAvail). Please choose Takeout / Pickup or reduce guests.";
            }
        }
    }
}

if ($orderType === "dine_in") {
    if ($selectedReservation) {
        $fullFee = (float)$selectedReservation["reservation_fee"];
        $feeStatus = strtolower((string)($selectedReservation["fee_payment_status"] ?? ""));
        $expectedReservationFee = $feeStatus === "pending"
            ? min($fullFee, (float)($selectedReservation["fee_payment_amount"] ?? $fullFee))
            : ($feeStatus === "paid" ? 0.00 : max(0.0, round($fullFee - (float)($selectedReservation["fee_paid_amount"] ?? 0), 2)));
    } else {
        $expectedReservationFee = (float)$previewReservationFee;
    }
    $grandTotal = $grossTotal + $expectedReservationFee;
}

// HANDLE ORDER PLACEMENT
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();

    $name = trim($_POST["full_name"] ?? "");
    $userEmail = trim($_POST["email"] ?? "");
    $userPhone = trim($_POST["phone"] ?? "");
    $selectedType = $_POST["order_type"] ?? $orderType;
    $paymentMethod = $_POST["payment_method"] ?? "card";
    $walletName = trim($_POST["wallet_name"] ?? "");
    $walletPhone = trim($_POST["wallet_phone"] ?? "");
    $walletEmail = trim($_POST["wallet_email"] ?? "");
    $cardName = trim($_POST["card_name"] ?? "");
    $cardNumber = preg_replace('/\D+/', '', $_POST["card_number"] ?? "");
    $cardExpiry = trim($_POST["card_expiry"] ?? "");
    $cardCvv = trim($_POST["card_cvv"] ?? "");
    $orderNote = trim($_POST["order_note"] ?? "");
    $selectedReservationId = filter_var($_POST["reservation_id"] ?? 0, FILTER_VALIDATE_INT);
    $walkInGuests = filter_var($_POST["number_of_guests"] ?? 2, FILTER_VALIDATE_INT);

    if (!$hasRequiredMainOrMerienda) {
        $error = "Please add at least one main dish or merienda item. Beverages and desserts can be ordered with it.";
    } elseif (($_POST["terms_accepted"] ?? "") !== "1") {
        $error = "Please accept the restaurant terms before placing your order.";
    } elseif ($name === "" || $userEmail === "") {
        $error = "Please provide your full name and email address.";
    } elseif (nameContainsNumbers($name)) {
        $error = "Your name cannot contain numbers.";
    } elseif (!isValidMobileNumber($userPhone, true)) {
        $error = "Enter an 11-digit mobile number using numbers only.";
    } elseif ($paymentMethod !== "card" && (nameContainsNumbers($walletName) || !isValidMobileNumber($walletPhone, true))) {
        $error = "Enter a name without numbers and an 11-digit mobile number for your e-wallet payment.";
    } elseif (!filter_var($userEmail, FILTER_VALIDATE_EMAIL)) {
        $error = "Please provide a valid email address.";
    } elseif (!in_array($selectedType, ["pickup", "dine_in"], true)) {
        $error = "Please select a valid order type.";
    } elseif ($isRestaurantMonday && $selectedType === "dine_in" && !$selectedReservationId) {
        $error = "The restaurant is closed for dine-in reservations on Mondays. You can still place a Takeout / Pickup order.";
    } elseif (!in_array($paymentMethod, ["card", "gcash", "maya"], true)) {
        $error = "Please choose a valid payment method.";
    } elseif ($paymentMethod === "card" && ($cardName === "" || nameContainsNumbers($cardName) || strlen($cardNumber) < 12 || strlen($cardNumber) > 19 || !preg_match('/^(0[1-9]|1[0-2])\/[0-9]{2}$/', $cardExpiry) || !preg_match('/^[0-9]{3,4}$/', $cardCvv))) {
        $error = "Enter valid sample card details to continue.";
    } elseif ($selectedType === "dine_in" && !$selectedReservationId && ($walkInGuests === false || $walkInGuests < 1 || $walkInGuests > 20)) {
        $error = "Dine-in parties must have between 1 and 20 guests.";
    } elseif ($selectedType === "dine_in" && $selectedReservationId && !$selectedReservation) {
        $error = "That reservation is no longer available to attach to this order.";
    } elseif ($selectedType === "dine_in" && $subtotal < 1000 && (($selectedReservation && str_starts_with((string)$selectedReservation["table_number"], "F")) || (!$selectedReservationId && $previewTable && str_starts_with((string)$previewTable["table_number"], "F")))) {
        $error = "Family Tables require a minimum food order of ₱1,000 upon seating. Please add ₱" . number_format(1000 - $subtotal, 2) . " more to your food order.";
    } else {
        try {
            $pdo->beginTransaction();

            // 1. Resolve customer account (guest or existing)
            $userId = $customerId;
            if (!$userId) {
                // Check if user exists by email
                $chkUser = $pdo->prepare("SELECT user_id FROM users WHERE email = ?");
                $chkUser->execute([$userEmail]);
                $existing = $chkUser->fetch(PDO::FETCH_ASSOC);

                if ($existing) {
                    $userId = $existing["user_id"];
                } else {
                    // Create guest customer account
                    $randPass = password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
                    $insUser = $pdo->prepare("
                        INSERT INTO users (full_name, email, password, phone, role, account_status)
                        VALUES (?, ?, ?, ?, 'customer', 'active')
                    ");
                    $insUser->execute([$name, $userEmail, $randPass, $userPhone]);
                    $userId = $pdo->lastInsertId();
                }
            }

            // 2. Attach an existing booking or assign a table for a walk-in.
            $assignedTableId = null;
            $reservationId = null;
            $reservationFee = 0.00;

            if ($selectedType === "dine_in") {
                if ($selectedReservationId) {
                    $linkedStmt = $pdo->prepare("
                        SELECT r.reservation_id, r.table_id, r.reservation_datetime, r.duration_minutes, r.number_of_guests, r.reservation_fee,
                               (SELECT p.payment_status FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_status,
                               (SELECT p.amount FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_amount,
                               COALESCE((SELECT SUM(p.amount) FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL AND p.payment_status = 'paid'), 0) AS fee_paid_amount,
                               r.reservation_status, t.table_number, t.capacity
                        FROM reservations r
                        LEFT JOIN restaurant_tables t ON t.table_id = r.table_id
                        WHERE r.reservation_id = ? AND r.customer_id = ?
                          AND r.reservation_status IN ('pending', 'confirmed')
                        FOR UPDATE
                    ");
                    $linkedStmt->execute([$selectedReservationId, $userId]);
                    $reservation = $linkedStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$reservation || !$reservation["table_id"]) {
                        throw new Exception("That reservation can no longer be attached to this order.");
                    }
                    $reservationId = (int)$reservation["reservation_id"];
                    $assignedTableId = (int)$reservation["table_id"];
                    $fullReservationFee = (float)$reservation["reservation_fee"];
                    $feeStatus = strtolower((string)($reservation["fee_payment_status"] ?? ""));
                    $reservationFee = $feeStatus === "pending"
                        ? min($fullReservationFee, (float)($reservation["fee_payment_amount"] ?? $fullReservationFee))
                        : ($feeStatus === "paid" ? 0.00 : max(0.0, round($fullReservationFee - (float)($reservation["fee_paid_amount"] ?? 0), 2)));
                    $isSeatingNow = strtotime($reservation["reservation_datetime"]) <= time() + 900;
                    $nextTableStatus = $isSeatingNow ? "occupied" : "reserved";
                    $pdo->prepare("UPDATE restaurant_tables SET table_status = ? WHERE table_id = ? AND LOWER(table_status) IN ('available','reserved')")
                        ->execute([$nextTableStatus, $assignedTableId]);
                } else {
                    // Check overall table capacity and availability
                    $maxCapStmt = $pdo->query("SELECT MAX(capacity) AS max_cap FROM restaurant_tables WHERE table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'");
                    $maxTableCapacity = (int)($maxCapStmt->fetchColumn() ?: 20);
                    if ($walkInGuests > $maxTableCapacity) {
                        throw new Exception("Our largest table seats up to $maxTableCapacity guests. We cannot accommodate a party of $walkInGuests at one table. Please select Takeout / Pickup or reduce guests.");
                    }

                    $tableQuery = $pdo->prepare("
                        SELECT table_id, table_number, capacity
                        FROM restaurant_tables
                        WHERE LOWER(table_status) = 'available'
                          AND table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
                          AND capacity >= ?
                          AND table_id NOT IN (
                              SELECT table_id FROM reservations
                              WHERE table_id IS NOT NULL AND reservation_status IN ('confirmed','pending')
                                AND reservation_datetime < DATE_ADD(NOW(), INTERVAL 120 MINUTE)
                                AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW()
                          )
                        ORDER BY capacity ASC, table_number ASC
                        LIMIT 1 FOR UPDATE
                    ");
                    $tableQuery->execute([$walkInGuests]);
                    $availTable = $tableQuery->fetch(PDO::FETCH_ASSOC);
                    if (!$availTable) {
                        $checkAny = $pdo->query("
                            SELECT MAX(capacity) as max_avail, COUNT(*) as free_cnt
                            FROM restaurant_tables
                            WHERE LOWER(table_status) = 'available'
                              AND table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
                              AND table_id NOT IN (
                                  SELECT table_id FROM reservations
                                  WHERE table_id IS NOT NULL AND reservation_status IN ('confirmed','pending')
                                    AND reservation_datetime < DATE_ADD(NOW(), INTERVAL 120 MINUTE)
                                    AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW()
                              )
                        ")->fetch(PDO::FETCH_ASSOC);

                        $freeCnt = (int)($checkAny["free_cnt"] ?? 0);
                        $maxAvail = (int)($checkAny["max_avail"] ?? 0);

                        if ($freeCnt === 0) {
                            throw new Exception("All dine-in tables are currently fully occupied. You cannot dine-in right now. Please choose Takeout / Pickup or reserve for a future time.");
                        } else {
                            throw new Exception("No table can fit $walkInGuests guests right now (the largest available table currently seats only $maxAvail guests). Please choose Takeout / Pickup or reduce party size.");
                        }
                    }
                    $assignedTableId = (int)$availTable["table_id"];
                    $tableNumber = $availTable["table_number"];
                    $reservationFee = str_starts_with($tableNumber, "VIP Room")
                        ? 2500 + (max(0, $walkInGuests - 15) * 300)
                        : (str_starts_with($tableNumber, "F") ? 500 : 0);
                    $resStmt = $pdo->prepare("
                        INSERT INTO reservations
                        (customer_id, table_id, reservation_datetime, duration_minutes, number_of_guests, reservation_fee, occasion, occasion_message, reservation_status, staff_preparation_notes)
                        VALUES (?, ?, NOW(), 120, ?, ?, 'none', ?, 'confirmed', 'Dine-in Order Attached')
                    ");
                    $resStmt->execute([$userId, $assignedTableId, $walkInGuests, $reservationFee, $orderNote]);
                    $reservationId = (int)$pdo->lastInsertId();
                    if ($reservationFee > 0) {
                        $pdo->prepare("INSERT INTO payments (reservation_id, amount, payment_method, payment_status, reference_number) VALUES (?, ?, 'other', 'pending', ?)")
                            ->execute([$reservationId, $reservationFee, "BV-RES-" . $reservationId]);
                    }
                    $pdo->prepare("UPDATE restaurant_tables SET table_status = 'occupied' WHERE table_id = ?")
                        ->execute([$assignedTableId]);
                }
            }

            // Keep a pending fee record for reservation tracking; collect the fee with this order.
            if ($reservationId && $reservationFee > 0) {
                $feeRowCheck = $pdo->prepare("SELECT COUNT(*) FROM payments WHERE reservation_id = ? AND order_id IS NULL AND payment_status = 'pending' AND amount = ?");
                $feeRowCheck->execute([$reservationId, $reservationFee]);
                if (!(int)$feeRowCheck->fetchColumn()) {
                    $pdo->prepare("INSERT INTO payments (reservation_id, amount, payment_method, payment_status, reference_number) VALUES (?, ?, 'other', 'pending', ?)")
                        ->execute([$reservationId, $reservationFee, "BV-RES-BALANCE-" . $reservationId]);
                }
            }
            $grandTotal = $grossTotal + $reservationFee;

            if ($reservationId && $reservationFee > 0) {
                $pdo->prepare("UPDATE payments SET payment_method = ? WHERE reservation_id = ? AND order_id IS NULL AND payment_status = 'pending'")
                    ->execute([$paymentMethod, $reservationId]);
            }

            // 3. Insert the order with food, fees, and any reservation fee due.
            $dietaryArr = array_filter(array_map('trim', (array)($_POST["dietary_tags"] ?? [])));
            $orderDietaryTags = implode(", ", array_slice($dietaryArr, 0, 8));
            $dbOrderType = ($selectedType === "dine_in") ? "dine_in" : "takeaway";
            $orderStmt = $pdo->prepare("
                INSERT INTO orders (customer_id, reservation_id, order_type, total_amount, reservation_credit, order_status, dietary_tags, order_notes, order_date)
                VALUES (?, ?, ?, ?, ?, 'pending', ?, ?, NOW())
            ");
            $orderStmt->execute([
                $userId,
                $reservationId,
                $dbOrderType,
                $grandTotal,
                0.00,
                $orderDietaryTags !== "" ? $orderDietaryTags : null,
                $orderNote !== "" ? $orderNote : null
            ]);
            $orderId = $pdo->lastInsertId();

            // 4. Insert order items
            $itemStmt = $pdo->prepare("
                INSERT INTO order_items (order_id, food_id, quantity, unit_price, subtotal, special_instructions)
                VALUES (?, ?, ?, ?, ?, ?)
            ");
            foreach ($_SESSION["cart"] as $cItem) {
                $itemSubtotal = $cItem["price"] * $cItem["quantity"];
                $itemStmt->execute([
                    $orderId,
                    $cItem["food_id"],
                    $cItem["quantity"],
                    $cItem["price"],
                    $itemSubtotal,
                    trim((string)($cItem["special_instructions"] ?? ""))
                ]);
            }

            // Checkout payment methods are demo-only, so record the selected method as paid here.
            $dbPayMethod = $paymentMethod === "maya" ? "bank_transfer" : $paymentMethod;
            $refNum = "DEMO-ORDER-" . $orderId . "-" . strtoupper(bin2hex(random_bytes(3)));

            if ($grandTotal > 0) {
                $payStmt = $pdo->prepare("
                    INSERT INTO payments (order_id, reservation_id, amount, payment_method, payment_status, reference_number, payment_date)
                    VALUES (?, ?, ?, ?, 'paid', ?, NOW())
                ");
                $payStmt->execute([$orderId, $reservationId, $grandTotal, $dbPayMethod, $refNum]);
                if ($reservationId && $reservationFee > 0) {
                    $pdo->prepare("UPDATE payments SET payment_method = ?, payment_status = 'paid', payment_date = NOW() WHERE reservation_id = ? AND order_id IS NULL AND payment_status = 'pending' AND amount = ?")
                        ->execute([$dbPayMethod, $reservationId, $reservationFee]);
                }
            }

            $pdo->commit();

            $orderLabel = "#ORD-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT);
            $orderAdminMessage = "New order $orderLabel from $name is waiting for admin confirmation.";
            if ($reservationId) {
                $orderAdminMessage .= " It is linked to reservation #RSV-" . str_pad((string)$reservationId, 4, "0", STR_PAD_LEFT) . ".";
            }
            notifyActiveAdmins($pdo, "New order received", $orderAdminMessage, "new_order");

            // Clear Cart Bag
            $_SESSION["cart"] = [];
            unset($_SESSION["order_type"]);
            unset($_SESSION["preorder_reservation_id"]);

            // Set logged-in session for customer if not logged in
            if (!isLoggedIn()) {
                $_SESSION["user_id"] = $userId;
                $_SESSION["full_name"] = $name;
                $_SESSION["email"] = $userEmail;
                $_SESSION["role"] = "customer";
            }

            $_SESSION["order_success_id"] = $orderId;
            header("Location: receipt.php?order_id=" . (int)$orderId);
            exit;

        } catch (Exception $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            $error = $e->getMessage();
        }
    }
}

include "../includes/header.php";
?>

<div class="container py-4">
    <?php if ($cartNotice): ?>
        <div class="alert alert-warning" role="alert"><?= e($cartNotice) ?></div>
    <?php endif; ?>

    <!-- BREADCRUMBS & STEPS (Design Reference #3) -->
    <div class="d-flex justify-content-between align-items-center mb-2">
        <a href="menu.php" class="text-decoration-none text-muted small fw-semibold">
            &larr; Back to menu
        </a>
    </div>

    <h1 class="page-hero-title mb-1">A good meal is on its way.</h1>

    <!-- 3-STEP FLOW TRACKER -->
    <div class="checkout-step-nav">
        <span class="checkout-step">01 Your bag</span>
        <span>&mdash;&mdash;</span>
        <span class="checkout-step active fw-bold text-dark">02 Checkout</span>
        <span>&mdash;&mdash;</span>
        <span class="checkout-step">03 Enjoy</span>
    </div>

    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle me-2"></i><?= e($error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    <?php endif; ?>

    <form method="POST" action="checkout.php"
          data-confirm="Place this order now? Your selected demo payment will be recorded without contacting a payment provider."
          data-confirm-title="Confirm Order?"
          data-confirm-text="Place Order"
          data-confirm-variant="primary">
        <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">

        <div class="row g-4">
            <!-- LEFT FORM SECTIONS (8 Columns) -->
            <div class="col-lg-8">

                <!-- 01 / CONTACT DETAILS -->
                <div class="checkout-section-box">
                    <h2 class="section-num-title">01 / Contact details</h2>
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label small text-muted fw-semibold">Full name</label>
                            <input type="text" name="full_name" class="form-control form-control-bella" 
                                   placeholder="Annie Batumbakal" value="<?= e($fullName) ?>" required>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small text-muted fw-semibold">Phone number (11 digits)</label>
                            <input type="text" name="phone" class="form-control form-control-bella" 
                                   placeholder="09171234567" value="<?= e($phone) ?>" required>
                        </div>
                        <div class="col-12">
                            <label class="form-label small text-muted fw-semibold">Email address</label>
                            <input type="email" name="email" class="form-control form-control-bella" 
                                   placeholder="anniebatumbakal09@email.com" value="<?= e($email) ?>" required>
                        </div>
                    </div>
                </div>

                <?php if ($selectedReservation): ?>
                    <!-- When user has a table reservation, Dining method is strictly Dine-in (no choices needed) -->
                    <input type="hidden" name="order_type" value="dine_in">
                    <input type="hidden" name="reservation_id" value="<?= (int)$selectedReservation['reservation_id'] ?>">
                    
                    <div class="checkout-section-box p-3 bg-light border-0 mb-3 d-flex align-items-center justify-content-between">
                        <div class="d-flex align-items-center gap-3">
                            <div class="bg-success text-white rounded-circle d-flex align-items-center justify-content-center" style="width: 40px; height: 40px;">
                                <i class="bi bi-calendar-check fs-5"></i>
                            </div>
                            <div>
                                <div class="fw-bold text-dark small">Dine-in Reservation &bull; Table <?= e($selectedReservation['table_number'] ?? 'Assigned') ?></div>
                                <small class="text-muted" style="font-size: 11px;">
                                    <?= date('M j, Y · g:i A', strtotime($selectedReservation['reservation_datetime'])) ?> &bull; <?= (int)$selectedReservation['number_of_guests'] ?> Guests
                                </small>
                            </div>
                        </div>
                        <span class="badge bg-success-subtle text-success border border-success px-2 py-1 rounded-pill small">
                            Table Reserved
                        </span>
                    </div>
                <?php else: ?>
                    <!-- When ordering food directly, offer clear choice: Takeout (Pickup) or Dine-in -->
                    <div class="checkout-section-box">
                        <h2 class="section-num-title">02 / Order option</h2>
                        <div class="row g-3">
                            <div class="col-md-6">
                                <label class="w-100 radio-card-option <?= ($orderType === 'pickup') ? 'selected' : '' ?>" id="optPickup">
                                    <input type="radio" name="order_type" value="pickup" class="form-check-input d-none" 
                                           <?= ($orderType === 'pickup') ? 'checked' : '' ?> onchange="updateFulfillment('pickup')">
                                    <i class="bi bi-bag-check fs-4"></i>
                                    <div>
                                        <div class="fw-bold">Takeout / Pickup</div>
                                        <small class="opacity-75">Packaged for pickup at restaurant counter</small>
                                    </div>
                                </label>
                            </div>

                            <div class="col-md-6">
                                <label class="w-100 radio-card-option <?= ($orderType === 'dine_in') ? 'selected' : '' ?> <?= ($isRestaurantMonday && !$selectedReservation) ? 'opacity-50' : '' ?>" id="optDineIn">
                                    <input type="radio" name="order_type" value="dine_in" class="form-check-input d-none" 
                                           <?= ($orderType === 'dine_in') ? 'checked' : '' ?> <?= ($isRestaurantMonday && !$selectedReservation) ? 'disabled' : '' ?> onchange="updateFulfillment('dine_in')">
                                    <i class="bi bi-shop fs-4"></i>
                                    <div>
                                        <div class="fw-bold">Dine-in</div>
                                        <small class="opacity-75"><?= ($isRestaurantMonday && !$selectedReservation) ? 'Dine-in reservations are unavailable on Mondays' : 'Enjoy a meal seated at the restaurant' ?></small>
                                    </div>
                                </label>
                            </div>

                            <?php if ($isRestaurantMonday && !$selectedReservation): ?>
                                <div class="col-12"><div class="alert alert-info py-2 small mb-0"><i class="bi bi-info-circle me-1"></i><?= e($dineInRestrictedMessage) ?></div></div>
                            <?php endif; ?>

                            <div id="dineInOptions" class="col-12 <?= $orderType === 'dine_in' ? '' : 'd-none' ?>">
                                <div class="p-3 bg-light rounded-3 border">
                                    <label class="form-label small fw-semibold" for="walkInGuests">Dine-in party size (guests)</label>
                                    <input type="number" class="form-control" id="walkInGuests" name="number_of_guests" min="1" max="20" value="<?= (int)$walkInGuests ?>">
                                    <?php if ($previewTable): ?>
                                        <div id="dineInStatusBox" class="small text-success mt-2">
                                            <i class="bi bi-check-circle me-1"></i>Available table: <?= e($previewTable['table_number']) ?> (Seats up to <?= (int)$previewTable['capacity'] ?> guests)
                                        </div>
                                    <?php elseif ($dineInRestrictedMessage): ?>
                                        <div id="dineInStatusBox" class="alert alert-danger py-2 px-3 small mt-2 mb-0">
                                            <i class="bi bi-exclamation-triangle-fill me-1"></i><?= e($dineInRestrictedMessage) ?>
                                        </div>
                                    <?php else: ?>
                                        <div id="dineInStatusBox" class="small text-muted mt-2">
                                            <i class="bi bi-info-circle me-1"></i>Table availability will be checked upon entering guest count.
                                        </div>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endif; ?>

                <!-- 03 / PAYMENT -->
                <div class="checkout-section-box">
                    <h2 class="section-num-title"><?= $selectedReservation ? '02' : '03' ?> / Payment method</h2>
                    <div class="row g-3">
                        <div class="col-6 col-md-3">
                            <label class="w-100 radio-card-option <?= $paymentMethodChoice === 'card' ? 'selected' : '' ?>" id="optPayCard">
                                <input type="radio" name="payment_method" value="card" class="form-check-input d-none" <?= $paymentMethodChoice === 'card' ? 'checked' : '' ?> onchange="updatePaymentUI('card')">
                                <i class="bi bi-credit-card fs-4 mb-1"></i>
                                <span class="fw-bold small d-block">Card (Demo)</span>
                            </label>
                        </div>

                        <div class="col-6 col-md-3">
                            <label class="w-100 radio-card-option <?= $paymentMethodChoice === 'gcash' ? 'selected' : '' ?>" id="optPayGcash">
                                <input type="radio" name="payment_method" value="gcash" class="form-check-input d-none" <?= $paymentMethodChoice === 'gcash' ? 'checked' : '' ?> onchange="updatePaymentUI('gcash')">
                                <i class="bi bi-phone fs-4 mb-1"></i>
                                <span class="fw-bold small d-block">GCash (Demo)</span>
                            </label>
                        </div>

                        <div class="col-6 col-md-3">
                            <label class="w-100 radio-card-option <?= $paymentMethodChoice === 'maya' ? 'selected' : '' ?>" id="optPayMaya">
                                <input type="radio" name="payment_method" value="maya" class="form-check-input d-none" <?= $paymentMethodChoice === 'maya' ? 'checked' : '' ?> onchange="updatePaymentUI('maya')">
                                <i class="bi bi-wallet2 fs-4 mb-1"></i>
                                <span class="fw-bold small d-block">Maya (Demo)</span>
                            </label>
                        </div>

                        <!-- DIETARY & ALLERGEN TAGS -->
                        <div class="col-12 mt-2">
                            <label class="form-label small text-muted fw-semibold d-block mb-2">Dietary &amp; allergen flags for the kitchen (optional)</label>
                            <div class="d-flex flex-wrap gap-2">
                                <?php foreach (['Shellfish-Free', 'Nut-Free', 'Vegetarian', 'Dairy-Free', 'Gluten-Free', 'No Pork'] as $dTag): ?>
                                    <label class="btn btn-sm btn-outline-secondary rounded-pill px-3 py-1 d-inline-flex align-items-center gap-1" style="font-size: 12px;">
                                        <input type="checkbox" name="dietary_tags[]" value="<?= e($dTag) ?>" class="form-check-input mt-0" style="width: 14px; height: 14px;">
                                        <span><?= e($dTag) ?></span>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </div>

                        <!-- ORDER NOTE -->
                        <div class="col-12 mt-2">
                            <label class="form-label small text-muted fw-semibold">Kitchen note (optional)</label>
                            <input type="text" name="order_note" class="form-control form-control-bella" 
                                   placeholder="Dietary requests or cooking instructions...">
                        </div>
                    </div>
                </div>

            </div>

            <!-- RIGHT SUMMARY SIDEBAR (Pinned, Clean, Natural Flow) -->
            <div class="col-lg-4">
                <style>
                    .checkout-sidebar-pinned {
                        position: sticky;
                        top: 85px;
                        background: #FFFFFF;
                        border-radius: 18px;
                        border: 1px solid rgba(0, 0, 0, 0.08);
                        box-shadow: 0 4px 20px rgba(0, 0, 0, 0.05);
                        overflow: hidden;
                    }
                    .checkout-items-scroll {
                        max-height: 220px;
                        overflow-y: auto;
                        scrollbar-width: thin;
                    }
                </style>
                <div class="checkout-sidebar-pinned">
                    <div class="p-3 bg-dark text-white d-flex justify-content-between align-items-center" style="background-color: var(--primary-dark) !important;">
                        <div>
                            <h5 class="mb-0 fw-bold">Order Summary</h5>
                            <small class="text-white-50"><?= $itemCount ?> <?= $itemCount === 1 ? 'item' : 'items' ?></small>
                        </div>
                        <i class="bi bi-receipt fs-4 text-warning"></i>
                    </div>

                    <!-- ITEMS LIST (Smooth inner scroll) -->
                    <div class="checkout-items-scroll px-3 py-2">
                        <?php foreach ($_SESSION["cart"] as $item): ?>
                            <div class="d-flex align-items-center justify-content-between py-2 border-bottom">
                                <div class="d-flex align-items-center gap-2 overflow-hidden">
                                    <img src="<?= e(getFoodImageUrl($item["image"] ?? null)) ?>" alt="<?= e($item["food_name"]) ?>" class="rounded" style="width: 42px; height: 42px; object-fit: cover;">
                                    <div class="overflow-hidden">
                                        <div class="text-truncate small fw-bold text-dark" style="max-width: 140px;"><?= e($item["food_name"]) ?></div>
                                        <small class="text-muted"><?= (int)$item["quantity"] ?> &times; ₱<?= number_format((float)$item["price"], 2) ?></small>
                                        <?php if (!empty($item["special_instructions"])): ?>
                                            <div class="text-muted" style="font-size: 11px;"><?= e($item["special_instructions"]) ?></div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="fw-semibold text-dark small text-nowrap ms-2">
                                    ₱<?= number_format((float)($item["price"] * $item["quantity"]), 2) ?>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <!-- TOTALS CALCULATION -->
                    <div class="p-3 bg-white">
                        <div class="d-flex justify-content-between mb-1 small">
                            <span class="text-muted">Subtotal</span>
                            <span class="fw-semibold text-dark">₱<?= number_format((float)$subtotal, 2) ?></span>
                        </div>
                        <div class="d-flex justify-content-between mb-1 small">
                            <span class="text-muted">Service fee</span>
                            <span class="fw-semibold text-dark">₱<?= number_format((float)$serviceFee, 2) ?></span>
                        </div>
                        <div class="d-flex justify-content-between mb-2 small">
                            <span class="text-muted">Tax</span>
                            <span class="fw-semibold text-dark">₱<?= number_format((float)$taxAmount, 2) ?></span>
                        </div>
                        <?php if ($expectedReservationFee > 0): ?>
                            <div class="d-flex justify-content-between mb-2 small">
                                <span class="text-muted">Reservation fee due now</span>
                                <span class="fw-semibold text-dark">₱<?= number_format((float)$expectedReservationFee, 2) ?></span>
                            </div>
                        <?php endif; ?>

                        <div class="d-flex justify-content-between align-items-center pt-2 border-top mt-2">
                            <span class="fs-5 fw-bold text-dark">Total</span>
                            <span class="fs-5 fw-bold text-success">₱<?= number_format((float)$grandTotal, 2) ?></span>
                        </div>

                        <?php if (($selectedReservation && str_starts_with((string)($selectedReservation["table_number"] ?? ""), "F")) || (!$selectedReservation && $orderType === "dine_in" && $previewTable && str_starts_with((string)$previewTable["table_number"], "F"))): ?>
                            <div class="alert alert-info py-2 mt-3 mb-0 small">Family Table dine-in: minimum food order is ₱1,000. Current food subtotal: ₱<?= number_format((float)$subtotal, 2) ?>.</div>
                        <?php endif; ?>
                        <div class="form-check mt-3">
                            <input class="form-check-input" type="checkbox" name="terms_accepted" value="1" id="termsAccepted" required>
                            <label class="form-check-label text-muted" for="termsAccepted" style="font-size: 11px;">I have read and agree to the dining Terms &amp; Conditions.</label>
                        </div>
                        <button type="button" class="btn btn-outline-secondary btn-sm mt-2" data-bs-toggle="modal" data-bs-target="#checkoutTermsModal">
                            <i class="bi bi-file-text me-1" aria-hidden="true"></i>Terms &amp; Conditions
                        </button>
                        <button type="submit" id="btnPlaceOrder" class="btn btn-bella-primary w-100 mt-3 py-3 rounded-pill fw-bold fs-6">
                            Place order &bull; ₱<?= number_format((float)$grandTotal, 2) ?>
                        </button>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal fade" id="checkoutTermsModal" tabindex="-1" aria-labelledby="checkoutTermsTitle" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
            <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content border-0 shadow-lg overflow-hidden" style="border-radius: 18px;">
                    <div class="modal-header border-0 text-white px-4 py-3" style="background: linear-gradient(135deg, var(--primary-dark), var(--primary));">
                        <div class="d-flex align-items-center gap-3">
                            <span class="d-inline-flex align-items-center justify-content-center rounded-circle" style="width: 40px; height: 40px; background: rgba(230, 220, 184, 0.18); color: var(--tan-accent);">
                                <i class="bi bi-file-earmark-text fs-5" aria-hidden="true"></i>
                            </span>
                            <div>
                                <span class="text-uppercase d-block fw-bold" style="font-size: 10px; letter-spacing: 1.8px; color: var(--tan-accent);">Please Review Before Ordering</span>
                                <h2 class="modal-title fs-5 font-serif fw-bold mb-0" id="checkoutTermsTitle">Dining Terms &amp; Conditions</h2>
                            </div>
                        </div>
                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body p-4" style="background: var(--cream-bg);">
                        <p class="small text-muted mb-3">Please read all terms below and scroll to the end to enable the agreement button.</p>
                        <div id="checkoutTermsScroll" class="bg-white border rounded-4 p-3 shadow-sm" style="max-height: 42vh; overflow-y: auto;">
                            <ol class="list-unstyled mb-0 d-flex flex-column gap-3 small">
                                <li class="d-flex gap-3 align-items-start">
                                    <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">1</span>
                                    <span class="text-dark">Reserved tables are held for up to <strong>15 minutes</strong> after the scheduled time. After that, the table may be released to walk-in guests.</span>
                                </li>
                                <li class="d-flex gap-3 align-items-start">
                                    <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">2</span>
                                    <span class="text-dark">Reservation cancellation requests must be made at least <strong>2 hours in advance</strong> and are subject to staff review.</span>
                                </li>
                                <li class="d-flex gap-3 align-items-start">
                                    <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">3</span>
                                    <span class="text-dark">Food is paid in full at checkout. Only the selected unpaid reservation fee amount is added to this order total; any reservation amount already paid is not charged again. Same-day reservation fees are <strong>non-refundable</strong>.</span>
                                </li>
                                <li class="d-flex gap-3 align-items-start">
                                    <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">4</span>
                                    <span class="text-dark">Outside food and beverages are not permitted inside the dining premises.</span>
                                </li>
                                <li class="d-flex gap-3 align-items-start">
                                    <span class="badge rounded-circle d-inline-flex align-items-center justify-content-center flex-shrink-0" style="width: 24px; height: 24px; background: var(--primary-soft, #e8efe9); color: var(--primary-dark);">5</span>
                                    <span class="text-dark">Card, GCash, and Maya checkout options are <strong>demo-only</strong> and do not process real payments. Settle real on-site payments directly with restaurant staff.</span>
                                </li>
                            </ol>
                        </div>
                    </div>
                    <div class="modal-footer border-0 bg-white px-4 py-3 d-flex justify-content-between align-items-center gap-2 flex-wrap">
                        <small id="checkoutTermsScrollHint" class="text-muted"><i class="bi bi-arrow-down-circle me-1" aria-hidden="true"></i>Scroll through the terms to continue.</small>
                        <button type="button" id="checkoutTermsAccept" class="btn btn-bella-primary rounded-pill px-4" disabled>I have read and agree</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="modal fade" id="walletDetailsModal" tabindex="-1" aria-labelledby="walletDetailsTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered">
                <div class="modal-content border-0 shadow">
                    <div class="modal-header">
                        <div><span class="text-uppercase small fw-bold text-muted">DEMO PAYMENT</span><h2 class="modal-title fs-4 font-serif" id="walletDetailsTitle">Payment details</h2></div>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="small text-muted">Demo only. Do not enter real payment details; no payment provider is connected.</p>
                        <div id="walletFields">
                            <label class="form-label" for="walletName">Name</label><input class="form-control mb-3" id="walletName" name="wallet_name" value="<?= e($fullName) ?>" autocomplete="name">
                            <label class="form-label" for="walletPhone">Mobile number</label><input class="form-control mb-3" id="walletPhone" name="wallet_phone" value="<?= e($phone) ?>" placeholder="09171234567" inputmode="numeric" autocomplete="tel">
                            <label class="form-label" for="walletEmail">Email address</label><input type="email" class="form-control" id="walletEmail" name="wallet_email" value="<?= e($email) ?>" autocomplete="email">
                        </div>
                        <div id="cardFields" class="d-none">
                            <label class="form-label" for="cardName">Cardholder name</label><input class="form-control mb-3" id="cardName" name="card_name" autocomplete="cc-name">
                            <label class="form-label" for="cardNumber">Demo card number</label><input class="form-control mb-3" id="cardNumber" name="card_number" inputmode="numeric" autocomplete="off" placeholder="4111 1111 1111 1111">
                            <div class="row g-3"><div class="col-6"><label class="form-label" for="cardExpiry">Expiry (MM/YY)</label><input class="form-control" id="cardExpiry" name="card_expiry" placeholder="12/30" autocomplete="off"></div><div class="col-6"><label class="form-label" for="cardCvv">CVV</label><input class="form-control" id="cardCvv" name="card_cvv" inputmode="numeric" autocomplete="off" placeholder="123"></div></div>
                        </div>
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-bella-primary" data-bs-dismiss="modal">Continue</button></div>
                </div>
            </div>
        </div>
    </form>
</div>

<script>
const checkoutTermsModalElement = document.getElementById('checkoutTermsModal');
const getCheckoutTermsModal = () => bootstrap.Modal.getOrCreateInstance(checkoutTermsModalElement);
const checkoutTermsScroll = document.getElementById('checkoutTermsScroll');
const checkoutTermsAccept = document.getElementById('checkoutTermsAccept');
const checkoutTermsHint = document.getElementById('checkoutTermsScrollHint');
const termsAcceptedCheckbox = document.getElementById('termsAccepted');
let checkoutTermsReadAndAccepted = false;
let orderConfirmedBeforeTerms = false;

function updateCheckoutTermsReadiness() {
    const reachedEnd = checkoutTermsScroll.scrollTop + checkoutTermsScroll.clientHeight >= checkoutTermsScroll.scrollHeight - 4;
    checkoutTermsAccept.disabled = !reachedEnd;
    checkoutTermsHint.textContent = reachedEnd ? 'You can now confirm your agreement.' : 'Scroll through the terms to continue.';
}

checkoutTermsModalElement.addEventListener('shown.bs.modal', () => {
    checkoutTermsScroll.scrollTop = 0;
    updateCheckoutTermsReadiness();
});
checkoutTermsScroll.addEventListener('scroll', updateCheckoutTermsReadiness);
termsAcceptedCheckbox.addEventListener('click', event => {
    if (!checkoutTermsReadAndAccepted) {
        event.preventDefault();
        getCheckoutTermsModal().show();
    }
});
checkoutTermsAccept.addEventListener('click', () => {
    checkoutTermsReadAndAccepted = true;
    termsAcceptedCheckbox.checked = true;
    getCheckoutTermsModal().hide();
    if (orderConfirmedBeforeTerms) {
        orderConfirmedBeforeTerms = false;
        submitConfirmedCheckoutOrder();
    }
});

let currentFulfillmentType = '<?= e($orderType) ?>';
const walkInGuestsInput = document.getElementById('walkInGuests');
const dineInStatusBox = document.getElementById('dineInStatusBox');
const btnPlaceOrder = document.getElementById('btnPlaceOrder');
const checkoutOrderForm = btnPlaceOrder.closest('form');
function submitConfirmedCheckoutOrder() {
    checkoutOrderForm.dataset.confirmed = '1';
    checkoutOrderForm.requestSubmit(btnPlaceOrder);
    setTimeout(() => delete checkoutOrderForm.dataset.confirmed, 0);
}
btnPlaceOrder.addEventListener('click', async event => {
    event.preventDefault();
    termsAcceptedCheckbox.required = false;
    const otherFieldsAreValid = checkoutOrderForm.checkValidity();
    termsAcceptedCheckbox.required = true;
    if (!otherFieldsAreValid) {
        checkoutOrderForm.reportValidity();
        return;
    }
    const confirmed = await window.BellaConfirm.show({
        title: 'Confirm Order?',
        message: 'Place this order now? Your selected demo payment will be recorded without contacting a payment provider.',
        confirmText: 'Place Order',
        variant: 'primary'
    });
    if (!confirmed) return;
    if (termsAcceptedCheckbox.checked && checkoutTermsReadAndAccepted) {
        submitConfirmedCheckoutOrder();
    } else {
        orderConfirmedBeforeTerms = true;
        getCheckoutTermsModal().show();
    }
});
let walkInCheckTimer = null;

function updateFulfillment(type) {
    currentFulfillmentType = type;
    const optP = document.getElementById('optPickup');
    const optD = document.getElementById('optDineIn');
    const dineInOptions = document.getElementById('dineInOptions');
    if (type === 'pickup') {
        optP.classList.add('selected');
        optD.classList.remove('selected');
        dineInOptions.classList.add('d-none');
        if (btnPlaceOrder) {
            btnPlaceOrder.disabled = false;
            btnPlaceOrder.classList.remove('opacity-50');
        }
    } else {
        optD.classList.add('selected');
        optP.classList.remove('selected');
        dineInOptions.classList.remove('d-none');
        checkDineInAvailability();
    }
}

function checkDineInAvailability() {
    if (currentFulfillmentType !== 'dine_in' || !walkInGuestsInput || !dineInStatusBox) return;

    const guests = parseInt(walkInGuestsInput.value || '1', 10);
    const now = new Date();
    // format as YYYY-MM-DD
    const dateStr = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila' }).format(now);
    
    // Nearest future slot
    const slots = ["10:00:00", "12:00:00", "14:00:00", "16:00:00", "18:00:00", "20:00:00"];
    let chosenSlot = slots[0];
    const currentH = now.getHours();
    for (let s of slots) {
        let sh = parseInt(s.split(':')[0], 10);
        if (sh > currentH) {
            chosenSlot = s;
            break;
        }
    }

    fetch(`check_availability.php?guests=${encodeURIComponent(guests)}&date=${encodeURIComponent(dateStr)}&time=${encodeURIComponent(chosenSlot)}`)
        .then(res => res.json())
        .then(data => {
            if (data.available) {
                dineInStatusBox.className = 'small text-success mt-2';
                dineInStatusBox.innerHTML = `<i class="bi bi-check-circle me-1"></i>Available table: <strong>${data.table_number}</strong> (Seats up to ${data.capacity} guests)`;
                if (btnPlaceOrder) {
                    btnPlaceOrder.disabled = false;
                    btnPlaceOrder.classList.remove('opacity-50');
                }
            } else {
                dineInStatusBox.className = 'alert alert-danger py-2 px-3 small mt-2 mb-0';
                dineInStatusBox.innerHTML = `<i class="bi bi-exclamation-triangle-fill me-1"></i><strong>Restriction:</strong> ${data.message || 'No table available for this party size.'}`;
                if (btnPlaceOrder) {
                    btnPlaceOrder.disabled = true;
                    btnPlaceOrder.classList.add('opacity-50');
                }
            }
        })
        .catch(() => {
            if (btnPlaceOrder) btnPlaceOrder.disabled = false;
        });
}

if (walkInGuestsInput) {
    walkInGuestsInput.addEventListener('input', () => {
        clearTimeout(walkInCheckTimer);
        walkInCheckTimer = setTimeout(checkDineInAvailability, 300);
    });
}

function updateDineInReservation() {
    const hasReservation = document.getElementById('reservationSelect').value !== '';
    document.getElementById('walkInGuestField').classList.toggle('d-none', hasReservation);
}

function updatePaymentUI(method) {
    document.getElementById('optPayCard').classList.toggle('selected', method === 'card');
    document.getElementById('optPayGcash').classList.toggle('selected', method === 'gcash');
    document.getElementById('optPayMaya').classList.toggle('selected', method === 'maya');
    if (method === 'gcash' || method === 'maya' || method === 'card') {
        const isCard = method === 'card';
        document.getElementById('walletFields').classList.toggle('d-none', isCard);
        document.getElementById('cardFields').classList.toggle('d-none', !isCard);
        bootstrap.Modal.getOrCreateInstance(document.getElementById('walletDetailsModal')).show();
    }
}
</script>

<?php include "../includes/footer.php"; ?>
