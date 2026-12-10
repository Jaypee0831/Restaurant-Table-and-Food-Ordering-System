<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");
ensureUniqueFeaturesSchema($pdo);

$message = "";
$messageType = "success";
$notifyReservationConfirmed = static function (array $reservation, int $reservationId) use ($pdo): void {
    if (($reservation["reservation_status"] ?? "") === "confirmed" || empty($reservation["customer_id"])) {
        return;
    }
    $when = date("M j, Y \\a\\t g:i A", strtotime($reservation["reservation_datetime"]));
    $notice = "Your reservation #$reservationId for " . (int)$reservation["number_of_guests"] . " guests on $when has been confirmed and marked complete.";
    $pdo->prepare("INSERT INTO notifications (user_id, title, message, notification_type) VALUES (?, 'Reservation confirmed', ?, 'reservation_confirmation')")
        ->execute([(int)$reservation["customer_id"], $notice]);
};

// Allowed statuses
$allowedStatuses = [
    "pending",
    "confirmed",
    "rejected",
    "cancelled",
    "completed"
];

// Handle form submissions
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals((string) csrfToken(), (string) $_POST["csrf_token"])
    ) {
        $message = "Invalid security token. Please refresh the page.";
        $messageType = "danger";
    } else {
        $action = $_POST["action"] ?? "";

        // Review a customer's cancellation request.
        if ($action === "handle_cancellation_request") {
            $requestId = filter_var($_POST["request_id"] ?? 0, FILTER_VALIDATE_INT);
            $decision = $_POST["decision"] ?? "";
            if (!$requestId || !in_array($decision, ["approved", "declined"], true)) {
                $message = "Invalid cancellation request.";
                $messageType = "danger";
            } else {
                try {
                    $pdo->beginTransaction();
                    $requestStmt = $pdo->prepare("SELECT request_id, target_id, customer_id FROM cancellation_requests WHERE request_id = ? AND request_type = 'reservation' AND request_status = 'pending' FOR UPDATE");
                    $requestStmt->execute([$requestId]);
                    $cancelRequest = $requestStmt->fetch(PDO::FETCH_ASSOC);
                    if (!$cancelRequest) throw new Exception("This cancellation request was already handled.");

                    if ($decision === "approved") {
                        $resStmt = $pdo->prepare("SELECT table_id, reservation_status FROM reservations WHERE reservation_id = ? AND customer_id = ? FOR UPDATE");
                        $resStmt->execute([(int)$cancelRequest["target_id"], (int)$cancelRequest["customer_id"]]);
                        $cancelRes = $resStmt->fetch(PDO::FETCH_ASSOC);
                        if (!$cancelRes || !in_array($cancelRes["reservation_status"], ["pending", "confirmed"], true)) throw new Exception("The reservation is no longer eligible for cancellation.");
                        $pdo->prepare("UPDATE reservations SET reservation_status = 'cancelled' WHERE reservation_id = ?")->execute([(int)$cancelRequest["target_id"]]);
                        if ($cancelRes["table_id"]) {
                            $pdo->prepare("UPDATE restaurant_tables SET table_status = CASE WHEN EXISTS (SELECT 1 FROM reservations other_res WHERE other_res.table_id = restaurant_tables.table_id AND other_res.reservation_id <> ? AND other_res.reservation_status IN ('pending','confirmed') AND DATE_ADD(other_res.reservation_datetime, INTERVAL other_res.duration_minutes MINUTE) > NOW()) THEN 'reserved' ELSE 'available' END WHERE table_id = ? AND LOWER(table_status) IN ('reserved','occupied')")
                                ->execute([(int)$cancelRequest["target_id"], (int)$cancelRes["table_id"]]);
                        }
                    }
                    $pdo->prepare("UPDATE cancellation_requests SET request_status = ?, handled_by = ?, handled_at = NOW() WHERE request_id = ?")
                        ->execute([$decision, (int)$_SESSION["user_id"], $requestId]);
                    $title = $decision === "approved" ? "Cancellation request approved" : "Cancellation request declined";
                    $notice = "Your cancellation request for Reservation #" . (int)$cancelRequest["target_id"] . " was " . $decision . ".";
                    $pdo->prepare("INSERT INTO notifications (user_id, title, message, notification_type) VALUES (?, ?, ?, 'reservation_cancellation')")
                        ->execute([(int)$cancelRequest["customer_id"], $title, $notice]);
                    logAudit($pdo, 'reservation_cancellation_' . $decision, 'reservation', (int)$cancelRequest["target_id"], "Cancellation request #$requestId $decision");
                    $pdo->commit();
                    $message = "Cancellation request " . ucfirst($decision) . ".";
                    $messageType = "success";
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    $message = "Unable to process cancellation request: " . $e->getMessage();
                    $messageType = "danger";
                }
            }
        }

        // Update reservation details & table assignment
        elseif ($action === "update_reservation") {
            $reservationId = filter_var($_POST["reservation_id"] ?? "", FILTER_VALIDATE_INT);
            $newStatus = trim($_POST["reservation_status"] ?? "");
            $confirmingReservation = $newStatus === "confirmed";
            if ($confirmingReservation) $newStatus = "completed";
            $tableId = !empty($_POST["table_id"]) ? filter_var($_POST["table_id"], FILTER_VALIDATE_INT) : null;

            if ($reservationId === false || $reservationId < 1) {
                $message = "Invalid reservation selected.";
                $messageType = "danger";
            } elseif (!in_array($newStatus, $allowedStatuses, true)) {
                $message = "Invalid reservation status selected.";
                $messageType = "danger";
            } else {
                try {
                    $stmtOld = $pdo->prepare("
                        SELECT reservation_id, customer_id, table_id, reservation_status, reservation_datetime, duration_minutes, number_of_guests, reservation_fee
                        FROM reservations 
                        WHERE reservation_id = ?
                    ");
                    $stmtOld->execute([$reservationId]);
                    $oldReservation = $stmtOld->fetch(PDO::FETCH_ASSOC);

                    if (!$oldReservation) {
                        $message = "Reservation record not found.";
                        $messageType = "danger";
                    } else {
                        $previousTableId = $oldReservation["table_id"];

                        // Verify the assigned table belongs to the Bella Vista inventory.
                        if ($tableId !== null) {
                            $checkTable = $pdo->prepare("
                                SELECT table_id, table_number, capacity, table_status 
                                FROM restaurant_tables 
                                WHERE table_id = ?
                                  AND table_number REGEXP '^(T(0[1-9]|1[0-9]|20)|S[1-4]|F[1-3]|VIP Room [12])$'
                            ");
                            $checkTable->execute([$tableId]);
                            $tableRow = $checkTable->fetch(PDO::FETCH_ASSOC);

                            if (!$tableRow) {
                                throw new Exception("The selected table is not in the restaurant inventory.");
                            }
                            if ((int)$tableRow["capacity"] < (int)$oldReservation["number_of_guests"]) {
                                throw new Exception("That table cannot seat the reserved party size.");
                            }
                            if ((int)$tableId !== (int)$oldReservation["table_id"] && !in_array(strtolower($tableRow["table_status"]), ["available", "reserved"], true)) {
                                throw new Exception("That table is not available for reassignment.");
                            }
                            if ($confirmingReservation || in_array($newStatus, ["pending", "confirmed"], true)) {
                                $conflictCheck = $pdo->prepare("
                                    SELECT COUNT(*)
                                    FROM reservations r
                                    WHERE r.table_id = ?
                                      AND r.reservation_id <> ?
                                      AND r.reservation_status IN ('pending', 'confirmed')
                                      AND r.reservation_datetime < DATE_ADD(?, INTERVAL ? MINUTE)
                                      AND DATE_ADD(r.reservation_datetime, INTERVAL r.duration_minutes MINUTE) > ?
                                ");
                                $conflictCheck->execute([
                                    $tableId,
                                    $reservationId,
                                    $oldReservation["reservation_datetime"],
                                    (int)$oldReservation["duration_minutes"],
                                    $oldReservation["reservation_datetime"]
                                ]);
                                if ((int)$conflictCheck->fetchColumn() > 0) {
                                    throw new Exception("That table is already booked during this reservation time.");
                                }
                            }
                        }

                        // Update reservation
                        $updateStmt = $pdo->prepare("
                            UPDATE reservations
                            SET table_id = ?,
                                reservation_status = ?
                            WHERE reservation_id = ?
                        ");
                        $updateStmt->execute([
                            $tableId,
                            $newStatus,
                            $reservationId
                        ]);
                        if ($confirmingReservation) {
                            $notifyReservationConfirmed($oldReservation, (int)$reservationId);
                        }
                        logAudit($pdo, 'reservation_updated', 'reservation', (int)$reservationId, "Status: $newStatus" . ($tableId ? ", Table ID: $tableId" : ""));

                        // Table status synchronization
                        if ($tableId !== null && ($confirmingReservation || in_array($newStatus, ["pending", "confirmed"], true))) {
                            $pdo->prepare("
                                UPDATE restaurant_tables
                                SET table_status = 'reserved'
                                WHERE table_id = ? AND table_status = 'Available'
                            ")->execute([$tableId]);
                        }

                        // Release old table if changed or cancelled/completed
                        if ($previousTableId && ($previousTableId != $tableId || in_array($newStatus, ["cancelled", "rejected", "completed"], true))) {
                            $activeCheck = $pdo->prepare("
                                SELECT COUNT(*) 
                                FROM reservations 
                                WHERE table_id = ? 
                                  AND reservation_id != ? 
                                  AND reservation_status IN ('pending', 'confirmed')
                                  AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW()
                            ");
                            $activeCheck->execute([$previousTableId, $reservationId]);
                            if ($activeCheck->fetchColumn() == 0) {
                                $releaseStatus = $newStatus === "completed" ? "clean_up" : "available";
                                $pdo->prepare("
                                    UPDATE restaurant_tables
                                    SET table_status = ?
                                    WHERE table_id = ? AND LOWER(table_status) IN ('reserved', 'occupied')
                                ")->execute([$releaseStatus, $previousTableId]);
                            }
                        }

                        $message = "Reservation #$reservationId updated successfully.";
                        $messageType = "success";
                    }
                } catch (Exception $e) {
                    $message = "Error updating reservation: " . $e->getMessage();
                    $messageType = "danger";
                }
            }
        }

        // Quick status update button
        elseif ($action === "quick_status") {
            $reservationId = filter_var($_POST["reservation_id"] ?? "", FILTER_VALIDATE_INT);
            $newStatus = trim($_POST["reservation_status"] ?? "");
            $confirmingReservation = $newStatus === "confirmed";
            if ($confirmingReservation) $newStatus = "completed";

            if ($reservationId && in_array($newStatus, $allowedStatuses, true)) {
                try {
                    $isAjaxRequest = !empty($_SERVER["HTTP_X_REQUESTED_WITH"]) && strtolower($_SERVER["HTTP_X_REQUESTED_WITH"]) === "xmlhttprequest";
                    $stmt = $pdo->prepare("
                        SELECT customer_id, table_id, reservation_status, reservation_datetime, duration_minutes, number_of_guests, reservation_fee
                        FROM reservations 
                        WHERE reservation_id = ?
                    ");
                    $stmt->execute([$reservationId]);
                    $res = $stmt->fetch(PDO::FETCH_ASSOC);

                    if (!$res) {
                        throw new Exception("Reservation not found.");
                    }
                    if ($confirmingReservation && $res["reservation_status"] === "completed") {
                        $message = "This reservation is already completed.";
                    } else {
                        if ($res["table_id"] && ($confirmingReservation || in_array($newStatus, ["pending", "confirmed"], true))) {
                            $capacityStmt = $pdo->prepare("SELECT capacity FROM restaurant_tables WHERE table_id = ?");
                            $capacityStmt->execute([$res["table_id"]]);
                            if ((int)$capacityStmt->fetchColumn() < (int)$res["number_of_guests"]) {
                                throw new Exception("The assigned table cannot seat the reserved party size.");
                            }
                            $conflictCheck = $pdo->prepare("
                                SELECT COUNT(*)
                                FROM reservations r
                                WHERE r.table_id = ?
                                  AND r.reservation_id <> ?
                                  AND r.reservation_status IN ('pending', 'confirmed')
                                  AND r.reservation_datetime < DATE_ADD(?, INTERVAL ? MINUTE)
                                  AND DATE_ADD(r.reservation_datetime, INTERVAL r.duration_minutes MINUTE) > ?
                            ");
                            $conflictCheck->execute([
                                $res["table_id"],
                                $reservationId,
                                $res["reservation_datetime"],
                                (int)$res["duration_minutes"],
                                $res["reservation_datetime"]
                            ]);
                            if ((int)$conflictCheck->fetchColumn() > 0) {
                                throw new Exception("That table is already booked during this reservation time.");
                            }
                        }
                        $updateStmt = $pdo->prepare("
                            UPDATE reservations 
                            SET reservation_status = ? 
                            WHERE reservation_id = ?
                        ");
                        $updateStmt->execute([$newStatus, $reservationId]);
                        if ($confirmingReservation) {
                            $notifyReservationConfirmed($res, (int)$reservationId);
                        }
                        logAudit($pdo, 'reservation_status_updated', 'reservation', (int)$reservationId, "Status changed to $newStatus");

                        if ($res["table_id"]) {
                            if (in_array($newStatus, ["pending", "confirmed"], true)) {
                                $pdo->prepare("
                                    UPDATE restaurant_tables 
                                    SET table_status = 'reserved' 
                                    WHERE table_id = ? AND table_status = 'Available'
                                ")->execute([$res["table_id"]]);
                            } elseif (in_array($newStatus, ["completed", "cancelled", "rejected"], true)) {
                                $checkActive = $pdo->prepare("
                                    SELECT COUNT(*) 
                                    FROM reservations 
                                    WHERE table_id = ? AND reservation_id != ?
                                      AND reservation_status IN ('pending', 'confirmed')
                                      AND DATE_ADD(reservation_datetime, INTERVAL duration_minutes MINUTE) > NOW()
                                ");
                                $checkActive->execute([$res["table_id"], $reservationId]);
                                if ($checkActive->fetchColumn() == 0) {
                                    $releaseStatus = $newStatus === "completed" ? "clean_up" : "available";
                                    $pdo->prepare("
                                        UPDATE restaurant_tables
                                        SET table_status = ?
                                        WHERE table_id = ? AND LOWER(table_status) IN ('reserved', 'occupied')
                                    ")->execute([$releaseStatus, $res["table_id"]]);
                                }
                            }
                        }

                        $statusVerb = $confirmingReservation ? "confirmed and marked complete" : ($newStatus === "completed" ? "completed" : "updated to " . $newStatus);
                        $message = "Reservation #$reservationId " . $statusVerb . ".";
                        $messageType = "success";
                    }

                        if ($isAjaxRequest) {
                            header("Content-Type: application/json");
                            echo json_encode(["success" => true, "message" => $message, "status" => $newStatus]);
                            exit;
                        }
                } catch (Exception $e) {
                    $message = "Unable to update status: " . $e->getMessage();
                    $messageType = "danger";

                    if (!empty($_SERVER["HTTP_X_REQUESTED_WITH"]) && strtolower($_SERVER["HTTP_X_REQUESTED_WITH"]) === "xmlhttprequest") {
                        http_response_code(400);
                        header("Content-Type: application/json");
                        echo json_encode(["success" => false, "message" => $message]);
                        exit;
                    }
                }
            }
        }
    }
}

// Search and filters
$search = trim($_GET["search"] ?? "");
$statusFilter = trim($_GET["status"] ?? "");
$dateFilter = trim($_GET["date"] ?? "");

$sql = "
    SELECT 
        r.reservation_id,
        r.customer_id,
        r.table_id,
        r.reservation_datetime,
        r.reservation_fee,
        r.duration_minutes,
        r.number_of_guests,
        r.occasion,
        r.occasion_message,
        r.dietary_tags,
        r.reservation_status,
        r.staff_preparation_notes,
        r.preparation_completed,
        r.created_at,
        (SELECT p.amount FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_amount,
        (SELECT p.payment_status FROM payments p WHERE p.reservation_id = r.reservation_id AND p.order_id IS NULL ORDER BY p.payment_id DESC LIMIT 1) AS fee_payment_status,
        (SELECT p.payment_status FROM payments p JOIN orders o ON o.order_id = p.order_id WHERE o.reservation_id = r.reservation_id ORDER BY p.payment_id DESC LIMIT 1) AS linked_order_payment_status,
        u.full_name AS customer_name,
        u.email AS customer_email,
        u.phone AS customer_phone,
        t.table_number,
        t.capacity AS table_capacity,
        rr.system_rating,
        rr.reservation_rating,
        rr.comment AS rating_comment
    FROM reservations r
    INNER JOIN users u ON r.customer_id = u.user_id
    LEFT JOIN restaurant_tables t ON r.table_id = t.table_id
    LEFT JOIN reservation_ratings rr ON r.reservation_id = rr.reservation_id
    WHERE 1=1
";

$params = [];

if ($search !== "") {
    $sql .= " AND (u.full_name LIKE ? OR u.email LIKE ? OR u.phone LIKE ? OR r.reservation_id = ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = is_numeric($search) ? (int)$search : 0;
}

if ($statusFilter !== "" && in_array($statusFilter, $allowedStatuses, true)) {
    $sql .= " AND r.reservation_status = ?";
    $params[] = $statusFilter;
}

if ($dateFilter !== "") {
    $sql .= " AND DATE(r.reservation_datetime) = ?";
    $params[] = $dateFilter;
}

$sql .= " ORDER BY r.reservation_id DESC LIMIT 200";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$reservations = $stmt->fetchAll(PDO::FETCH_ASSOC);

function reservationPaymentSummary(array $reservation): array {
    $fee = (float)($reservation["reservation_fee"] ?? 0);
    if ($fee <= 0) return ["No reservation fee", "Not required"];

    $paymentStatus = strtolower((string)($reservation["fee_payment_status"] ?? ""));
    $paymentAmount = (float)($reservation["fee_payment_amount"] ?? 0);
    if ($paymentStatus !== "") {
        $isFull = $paymentAmount >= $fee;
        $label = $isFull ? "Full Payment" : "Downpayment";
        $status = $paymentStatus === "paid"
            ? ($isFull ? "Paid" : "Half Paid")
            : ucfirst($paymentStatus);
        return [$label, $status];
    }

    if (!empty($reservation["linked_order_payment_status"])) {
        $status = strtolower((string)$reservation["linked_order_payment_status"]);
        return ["Full Payment (pre-order)", $status === "paid" ? "Paid" : ucfirst($status)];
    }
    return ["Not selected", "Not paid"];
}

$pendingCancellationRequests = $pdo->query("SELECT cr.request_id, cr.target_id, cr.customer_id, cr.request_comment, cr.requested_at, u.full_name, r.reservation_datetime, t.table_number FROM cancellation_requests cr JOIN users u ON u.user_id = cr.customer_id JOIN reservations r ON r.reservation_id = cr.target_id AND r.customer_id = cr.customer_id LEFT JOIN restaurant_tables t ON t.table_id = r.table_id WHERE cr.request_type = 'reservation' AND cr.request_status = 'pending' ORDER BY cr.requested_at ASC")->fetchAll(PDO::FETCH_ASSOC);

// Reservation Statistics
$stats = $pdo->query("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(CASE WHEN reservation_status = 'pending' THEN 1 ELSE 0 END), 0) AS pending,
        COALESCE(SUM(CASE WHEN reservation_status = 'confirmed' THEN 1 ELSE 0 END), 0) AS confirmed,
        COALESCE(SUM(CASE WHEN reservation_status = 'completed' THEN 1 ELSE 0 END), 0) AS completed,
        COALESCE(SUM(CASE WHEN reservation_status IN ('cancelled', 'rejected') THEN 1 ELSE 0 END), 0) AS cancelled
    FROM reservations
")->fetch(PDO::FETCH_ASSOC);

$pageTitle = "Reservations";
include "../includes/admin_header.php";
?>

<div class="container-fluid py-3">

    <div class="admin-page-header d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <span class="dashboard-eyebrow">BOOKINGS &amp; SEATING</span>
            <h2 class="font-serif mb-1">Reservations</h2>
            <p class="text-muted mb-0 small">Review requests, assign tables, and track dining schedules.</p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2">
            <a href="tables.php" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-grid-3x3"></i> Table Layout
            </a>
            <div class="btn-group btn-group-sm shadow-sm" role="group" aria-label="Reservation view switcher">
                <button type="button" class="btn btn-outline-secondary active" id="btnCardsView" onclick="switchReservationView('cards')">
                    <i class="bi bi-grid-fill"></i> Cards
                </button>
                <button type="button" class="btn btn-outline-secondary" id="btnKanbanView" onclick="switchReservationView('kanban')">
                    <i class="bi bi-kanban"></i> Kanban
                </button>
                <button type="button" class="btn btn-outline-secondary" id="btnTableView" onclick="switchReservationView('table')">
                    <i class="bi bi-table"></i> Table
                </button>
            </div>
        </div>
    </div>

    <?php if ($message): ?>
        <div class="alert alert-<?= e($messageType) ?> alert-dismissible fade show mb-4" role="alert">
            <?= e($message) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($pendingCancellationRequests): ?>
        <div class="card shadow-sm border-0 mb-4">
            <div class="card-header bg-white py-3"><h5 class="mb-0 font-serif">Cancellation requests <span class="badge bg-warning text-dark"><?= count($pendingCancellationRequests) ?></span></h5></div>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th>Customer</th><th>Reservation</th><th>Requested</th><th>Reason</th><th>Decision</th></tr></thead>
                    <tbody>
                    <?php foreach ($pendingCancellationRequests as $cancelReq): ?>
                        <tr>
                            <td><?= e($cancelReq["full_name"]) ?></td>
                            <td>#<?= (int)$cancelReq["target_id"] ?> · <?= e($cancelReq["table_number"] ?? "Unassigned") ?><br><small class="text-muted"><?= date("M j, Y · g:i A", strtotime($cancelReq["reservation_datetime"])) ?></small></td>
                            <td><?= date("M j, g:i A", strtotime($cancelReq["requested_at"])) ?></td>
                            <td><?= e($cancelReq["request_comment"] ?: "No reason provided") ?></td>
                            <td>
                                <form method="POST" class="d-flex gap-2">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                    <input type="hidden" name="action" value="handle_cancellation_request">
                                    <input type="hidden" name="request_id" value="<?= (int)$cancelReq["request_id"] ?>">
                                    <button class="btn btn-sm btn-success" name="decision" value="approved">Approve</button>
                                    <button class="btn btn-sm btn-outline-danger" name="decision" value="declined">Decline</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    <?php endif; ?>

    <!-- UNIFIED STATUS TABS & SEARCH TOOLBAR -->
    <div class="card shadow-sm border-0 mb-4 admin-control-panel">
        <div class="card-body p-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 pb-3 border-bottom">
                <div class="d-flex flex-wrap gap-2">
                    <?php
                    $quickTabs = [
                        ""          => ["All", (int)$stats["total"]],
                        "pending"   => ["Pending", (int)$stats["pending"]],
                        "confirmed" => ["Confirmed", (int)$stats["confirmed"]],
                        "completed" => ["Completed", (int)$stats["completed"]],
                        "cancelled" => ["Cancelled", (int)$stats["cancelled"]],
                    ];
                    foreach ($quickTabs as $tabVal => [$tabLabel, $tabCount]):
                        $isTabActive = ($statusFilter === $tabVal);
                        $tabParams = array_filter(["search" => $search, "date" => $dateFilter, "status" => $tabVal], fn($v) => $v !== "");
                        $tabHref = "reservations.php" . (!empty($tabParams) ? "?" . http_build_query($tabParams) : "");
                    ?>
                        <a href="<?= e($tabHref) ?>" class="btn btn-sm rounded-pill px-3 <?= $isTabActive ? 'btn-primary' : 'btn-outline-secondary' ?>">
                            <?= e($tabLabel) ?>
                            <span class="badge ms-1 <?= $isTabActive ? 'bg-white text-dark' : 'bg-light text-dark' ?>"><?= $tabCount ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <span class="small text-muted fw-semibold">Showing <?= count($reservations) ?> booking<?= count($reservations) === 1 ? '' : 's' ?></span>
            </div>

            <form method="GET" action="reservations.php" class="row g-2 align-items-center">
                <?php if ($statusFilter !== ""): ?>
                    <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
                <?php endif; ?>
                <div class="col-md-6">
                    <input type="text" name="search" class="form-control" 
                           placeholder="Search customer name, email, phone, or #ID..."
                           value="<?= e($search) ?>">
                </div>

                <div class="col-md-3">
                    <input type="date" name="date" class="form-control" value="<?= e($dateFilter) ?>" aria-label="Filter by date">
                </div>

                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary flex-grow-1">
                        <i class="bi bi-search"></i> Search
                    </button>
                    <?php if ($search !== "" || $dateFilter !== "" || $statusFilter !== ""): ?>
                        <a href="reservations.php" class="btn btn-outline-secondary">
                            Reset
                        </a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- MODERN INTERACTIVE CARDS GRID -->
    <div id="cardsViewContainer" class="mb-4">
        <div class="row g-3">
            <?php if (count($reservations) > 0): ?>
                <?php foreach ($reservations as $row): ?>
                    <?php
                    $st = $row["reservation_status"];
                    $barColor = "bg-secondary";
                    $statusClass = "bg-secondary text-white";
                    if ($st === "pending") {
                        $barColor = "bg-warning";
                        $statusClass = "status-badge-pending";
                    } elseif ($st === "confirmed") {
                        $barColor = "bg-success";
                        $statusClass = "status-badge-confirmed";
                    } elseif ($st === "completed") {
                        $barColor = "bg-primary";
                        $statusClass = "status-badge-completed";
                    } elseif (in_array($st, ["rejected", "cancelled"], true)) {
                        $barColor = "bg-danger";
                        $statusClass = "status-badge-cancelled";
                    }
                    ?>
                    <div class="col-md-6 col-xxl-4">
                        <div class="reservation-interactive-card h-100 d-flex flex-column overflow-hidden">
                            <div class="reservation-card-bar <?= $barColor ?>"></div>
                            <div class="p-3 p-lg-4 d-flex flex-column flex-grow-1">
                                <!-- Header: Customer + Status -->
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-3">
                                    <div class="min-w-0">
                                        <div class="d-flex align-items-center gap-2 mb-1">
                                            <span class="badge bg-light text-dark border fw-bold">#<?= (int)$row["reservation_id"] ?></span>
                                            <h6 class="fw-bold text-dark mb-0 text-truncate" title="<?= e($row["customer_name"]) ?>">
                                                <?= e($row["customer_name"]) ?>
                                            </h6>
                                        </div>
                                        <small class="text-muted text-truncate d-block">
                                            <i class="bi bi-telephone me-1"></i><?= e($row["customer_phone"] ?: $row["customer_email"]) ?>
                                        </small>
                                    </div>
                                    <span class="badge px-2 py-1 fw-semibold flex-shrink-0 <?= $statusClass ?>">
                                        <?= ucfirst(e($st)) ?>
                                    </span>
                                </div>

                                <!-- Compact 3-Metric Strip -->
                                <div class="res-meta-grid mb-3">
                                    <div class="res-meta-cell">
                                        <span class="res-meta-label">Schedule</span>
                                        <strong class="res-meta-val"><?= date("M d · g:i A", strtotime($row["reservation_datetime"])) ?></strong>
                                    </div>
                                    <div class="res-meta-cell">
                                        <span class="res-meta-label">Party</span>
                                        <strong class="res-meta-val"><?= (int)$row["number_of_guests"] ?> Guests</strong>
                                    </div>
                                    <div class="res-meta-cell">
                                        <span class="res-meta-label">Table</span>
                                        <strong class="res-meta-val <?= !empty($row["table_number"]) ? 'text-success' : 'text-warning' ?>">
                                            <?= !empty($row["table_number"]) ? e($row["table_number"]) : 'Unassigned' ?>
                                        </strong>
                                    </div>
                                </div>

                                <?php [$reservationPaymentLabel, $reservationPaymentStatus] = reservationPaymentSummary($row); ?>
                                <div class="bg-light rounded-3 px-3 py-2 mb-3 small">
                                    <div class="d-flex justify-content-between align-items-center gap-2">
                                        <span class="text-muted"><i class="bi bi-credit-card me-1" aria-hidden="true"></i>Payment</span>
                                        <strong class="text-dark text-end"><?= e($reservationPaymentLabel) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between align-items-center gap-2 mt-1">
                                        <span class="text-muted">Status</span>
                                        <strong class="<?= $reservationPaymentStatus === 'Paid' ? 'text-success' : ($reservationPaymentStatus === 'Half Paid' ? 'text-warning-emphasis' : 'text-secondary') ?> text-end"><?= e($reservationPaymentStatus) ?></strong>
                                    </div>
                                </div>

                                <!-- Optional Occasion / Notes -->
                                <?php if ($row["occasion"] !== "none" || !empty($row["dietary_tags"]) || !empty($row["staff_preparation_notes"])): ?>
                                    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
                                        <?php if ($row["occasion"] !== "none"): ?>
                                            <span class="badge bg-info-subtle text-info border border-info">
                                                <i class="bi bi-balloon me-1"></i><?= ucfirst(str_replace('_', ' ', e($row["occasion"]))) ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if (!empty($row["dietary_tags"])): ?>
                                            <span class="badge bg-danger-subtle text-danger border border-danger">
                                                <i class="bi bi-exclamation-triangle-fill me-1"></i><?= e($row["dietary_tags"]) ?>
                                            </span>
                                        <?php endif; ?>
                                        <?php if (!empty($row["staff_preparation_notes"])): ?>
                                            <small class="text-secondary fst-italic text-truncate" style="max-width: 100%;" title="<?= e($row["staff_preparation_notes"]) ?>">
                                                <i class="bi bi-chat-left-text me-1"></i><?= e($row["staff_preparation_notes"]) ?>
                                            </small>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <?php if (!empty($row["system_rating"]) && !empty($row["reservation_rating"])): ?>
                                    <div class="mb-3 p-2 rounded bg-light small" title="<?= e($row["rating_comment"] ?? '') ?>">
                                        <span class="fw-semibold text-dark"><i class="bi bi-star-fill text-warning me-1"></i>Customer Rating:</span>
                                        <span class="ms-1">System <?= (int)$row["system_rating"] ?>/5</span> &bull;
                                        <span>Reservation <?= (int)$row["reservation_rating"] ?>/5</span>
                                    </div>
                                <?php endif; ?>

                                <!-- Quick Actions Footer -->
                                <div class="mt-auto pt-3 border-top d-flex justify-content-between align-items-center gap-2">

                                    <div class="d-flex gap-2">
                                        <?php if ($st === "pending"): ?>
                                            <button type="button" class="btn btn-sm btn-success" onclick="updateStatusQuick(<?= (int)$row['reservation_id'] ?>, 'confirmed')">
                                                <i class="bi bi-check2"></i> Confirm
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="col-12">
                    <div class="card p-5 text-center text-muted border-0 shadow-sm">
                        <i class="bi bi-inbox fs-1 mb-2"></i>
                        <h6>No reservations found matching your criteria.</h6>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- KANBAN BOARD CONTAINER -->
    <div id="kanbanViewContainer" class="mb-4">
        <?php
        // Organize reservations into statuses
        $columns = [
            "pending" => [
                "title" => "Pending Review",
                "badge" => "bg-warning text-dark",
                "border" => "border-warning",
                "items" => []
            ],
            "confirmed" => [
                "title" => "Confirmed",
                "badge" => "bg-success text-white",
                "border" => "border-success",
                "items" => []
            ],
            "completed" => [
                "title" => "Completed",
                "badge" => "bg-primary text-white",
                "border" => "border-primary",
                "items" => []
            ],
            "cancelled" => [
                "title" => "Cancelled / Rejected",
                "badge" => "bg-danger text-white",
                "border" => "border-danger",
                "items" => []
            ]
        ];

        foreach ($reservations as $r) {
            $st = $r["reservation_status"];
            if (in_array($st, ["rejected", "cancelled"], true)) {
                $columns["cancelled"]["items"][] = $r;
            } elseif (isset($columns[$st])) {
                $columns[$st]["items"][] = $r;
            } else {
                $columns["pending"]["items"][] = $r;
            }
        }
        ?>

        <div class="kanban-board">
            <?php foreach ($columns as $colKey => $col): ?>
                <div class="kanban-column" data-status="<?= e($colKey) ?>">
                    <div class="kanban-header border-top border-4 <?= $col['border'] ?>">
                        <div class="d-flex align-items-center gap-2">
                            <h6 class="mb-0 fw-bold"><?= $col["title"] ?></h6>
                        </div>
                        <span class="badge rounded-pill <?= $col['badge'] ?> px-2 py-1 count-badge">
                            <?= count($col["items"]) ?>
                        </span>
                    </div>

                    <div class="kanban-cards" ondragover="handleDragOver(event)" ondragleave="handleDragLeave(event)" ondrop="handleDrop(event, '<?= e($colKey) ?>')">
                        <?php if (empty($col["items"])): ?>
                            <div class="text-center py-4 text-muted small empty-placeholder">
                                No reservations
                            </div>
                        <?php endif; ?>

                        <?php foreach ($col["items"] as $res): ?>
                            <div class="kanban-card" 
                                 id="res-card-<?= (int)$res["reservation_id"] ?>" 
                                 draggable="true" 
                                 ondragstart="handleDragStart(event, <?= (int)$res['reservation_id'] ?>, '<?= e($res['reservation_status']) ?>')">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <span class="badge bg-light text-dark border fw-bold">#<?= (int)$res["reservation_id"] ?></span>
                                    <?php if (!empty($res["table_number"])): ?>
                                        <span class="badge bg-success-subtle text-success border border-success">
                                            Table <?= e($res["table_number"]) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-warning-subtle text-warning border border-warning">
                                            Unassigned
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <div class="fw-bold text-dark fs-6 mb-1"><?= e($res["customer_name"]) ?></div>
                                <div class="small text-muted mb-2">
                                    <i class="bi bi-telephone me-1"></i><?= e($res["customer_phone"] ?: $res["customer_email"]) ?>
                                </div>

                                <div class="bg-light p-2 rounded small mb-2">
                                    <div class="d-flex justify-content-between mb-1">
                                        <span class="text-muted"><i class="bi bi-calendar-event me-1"></i>Schedule:</span>
                                        <strong class="text-dark"><?= date("M d", strtotime($res["reservation_datetime"])) ?> &bull; <?= date("h:i A", strtotime($res["reservation_datetime"])) ?></strong>
                                    </div>
                                    <div class="d-flex justify-content-between">
                                        <span class="text-muted"><i class="bi bi-people me-1"></i>Guests:</span>
                                        <strong><?= (int)$res["number_of_guests"] ?> Person(s)</strong>
                                    </div>
                                </div>

                                <?php if ($res["occasion"] !== "none"): ?>
                                    <div class="mb-2">
                                        <span class="badge bg-info-subtle text-info border border-info small">
                                            <i class="bi bi-balloon me-1"></i><?= ucfirst(e($res["occasion"])) ?>
                                        </span>
                                    </div>
                                <?php endif; ?>

                                <?php if (!empty($res["staff_preparation_notes"])): ?>
                                    <div class="small text-secondary fst-italic mb-2 text-truncate" title="<?= e($res["staff_preparation_notes"]) ?>">
                                        <i class="bi bi-card-text me-1"></i><?= e($res["staff_preparation_notes"]) ?>
                                    </div>
                                <?php endif; ?>

                                <div class="d-flex justify-content-between align-items-center pt-2 border-top mt-2">
                                    <div class="btn-group btn-group-sm">
                                        <?php if ($res["reservation_status"] === "pending"): ?>
                                            <button type="button" class="btn btn-sm btn-outline-success" onclick="updateStatusQuick(<?= (int)$res['reservation_id'] ?>, 'confirmed')">
                                                Confirm
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- LIST TABLE (Hidden by default or toggled) -->
    <div id="tableViewContainer" class="card shadow-sm border-0 d-none">
        <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
            <h5 class="mb-0">
                Reservation Records (<?= count($reservations) ?>)
            </h5>
            <span class="badge bg-secondary">
                20 Predefined Tables Capacity
            </span>
        </div>

        <div class="table-responsive">
            <table class="table admin-table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th>ID</th>
                        <th>Customer</th>
                        <th>Schedule</th>
                        <th>Guests</th>
                        <th>Assigned Table</th>
                        <th>Occasion</th>
                        <th>Status</th>
                        <th>Preparation</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (count($reservations) > 0): ?>
                        <?php foreach ($reservations as $row): ?>
                            <tr>
                                <td>
                                    <strong>#<?= (int)$row["reservation_id"] ?></strong>
                                </td>

                                <td>
                                    <div><strong><?= e($row["customer_name"]) ?></strong></div>
                                    <small class="text-muted"><?= e($row["customer_phone"] ?: $row["customer_email"]) ?></small>
                                </td>

                                <td>
                                    <div><?= date("M d, Y", strtotime($row["reservation_datetime"])) ?></div>
                                    <small class="text-muted"><?= date("h:i A", strtotime($row["reservation_datetime"])) ?> (<?= (int)$row["duration_minutes"] ?>m)</small>
                                </td>

                                <td>
                                    <span class="badge bg-light text-dark border">
                                        <?= (int)$row["number_of_guests"] ?> Guests
                                    </span>
                                </td>

                                <td>
                                    <?php if (!empty($row["table_number"])): ?>
                                        <span class="badge bg-success-subtle text-success border border-success fw-bold px-2 py-1">
                                            Table <?= e($row["table_number"]) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="badge bg-warning-subtle text-warning border border-warning fw-normal">
                                            Unassigned
                                        </span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php if ($row["occasion"] !== "none"): ?>
                                        <span class="badge bg-info-subtle text-info border border-info">
                                            <?= ucfirst(e($row["occasion"])) ?>
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted small">&mdash;</span>
                                    <?php endif; ?>
                                </td>

                                <td>
                                    <?php
                                    $statusBadge = "bg-secondary";
                                    if ($row["reservation_status"] === "pending") {
                                        $statusBadge = "bg-warning text-dark";
                                    } elseif ($row["reservation_status"] === "confirmed") {
                                        $statusBadge = "bg-success text-white";
                                    } elseif ($row["reservation_status"] === "completed") {
                                        $statusBadge = "bg-primary text-white";
                                    } elseif (in_array($row["reservation_status"], ["rejected", "cancelled"], true)) {
                                        $statusBadge = "bg-danger text-white";
                                    }
                                    ?>
                                    <span class="badge <?= $statusBadge ?> px-2 py-1">
                                        <?= ucfirst(e($row["reservation_status"])) ?>
                                    </span>
                                </td>

                                <td>
                                    <?php if ($row["preparation_completed"]): ?>
                                        <span class="badge bg-success text-white">
                                            Ready
                                        </span>
                                    <?php elseif (!empty($row["staff_preparation_notes"])): ?>
                                        <span class="badge bg-light text-dark border">
                                            Notes added
                                        </span>
                                    <?php else: ?>
                                        <span class="text-muted small">&mdash;</span>
                                    <?php endif; ?>
                                </td>

                                <td class="text-end">
                                    <div class="btn-group btn-group-sm">

                                        <?php if ($row["reservation_status"] === "pending"): ?>
                                            <form method="POST" action="reservations.php" class="d-inline" data-confirm="Confirm this reservation?" data-confirm-title="Confirm reservation?" data-confirm-text="Confirm" data-confirm-variant="success">
                                                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                                                <input type="hidden" name="action" value="quick_status">
                                                <input type="hidden" name="reservation_id" value="<?= (int)$row["reservation_id"] ?>">
                                                <input type="hidden" name="reservation_status" value="confirmed">
                                                <button type="submit" class="btn btn-outline-primary">
                                                    Confirm
                                                </button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php else: ?>
                        <tr>
                            <td colspan="9" class="text-center text-muted py-4">
                                No reservation records found matching your filters.
                            </td>
                        </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>

</div>

<!-- TOAST NOTIFICATION CONTAINER -->
<div class="position-fixed bottom-0 end-0 p-3" style="z-index: 1080">
    <div id="liveToast" class="toast align-items-center text-white border-0" role="alert" aria-live="assertive" aria-atomic="true">
        <div class="d-flex">
            <div class="toast-body" id="toastMessage">Action completed successfully.</div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
        </div>
    </div>
</div>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;

function switchReservationView(view) {
    const views = {
        cards:  { el: document.getElementById('cardsViewContainer'),  btn: document.getElementById('btnCardsView') },
        kanban: { el: document.getElementById('kanbanViewContainer'), btn: document.getElementById('btnKanbanView') },
        table:  { el: document.getElementById('tableViewContainer'),  btn: document.getElementById('btnTableView') }
    };
    const activeView = views[view] ? view : 'cards';
    Object.entries(views).forEach(([key, item]) => {
        if (!item.el || !item.btn) return;
        const isCurrent = key === activeView;
        item.el.classList.toggle('d-none', !isCurrent);
        item.btn.classList.toggle('active', isCurrent);
    });
    localStorage.setItem('admin_reservation_view', activeView);
}

// Restore saved preference
document.addEventListener('DOMContentLoaded', () => {
    const saved = localStorage.getItem('admin_reservation_view');
    switchReservationView(['cards', 'kanban', 'table'].includes(saved) ? saved : 'cards');
});

let draggedReservationId = null;
let sourceStatus = null;

function handleDragStart(e, reservationId, currentStatus) {
    draggedReservationId = reservationId;
    sourceStatus = currentStatus;
    e.dataTransfer.setData('text/plain', reservationId);
    e.target.classList.add('dragging');
}

document.addEventListener('dragend', (e) => {
    if (e.target && e.target.classList) {
        e.target.classList.remove('dragging');
    }
    document.querySelectorAll('.kanban-cards').forEach(el => el.classList.remove('drag-over'));
});

function handleDragOver(e) {
    e.preventDefault();
    e.currentTarget.classList.add('drag-over');
}

function handleDragLeave(e) {
    e.currentTarget.classList.remove('drag-over');
}

function handleDrop(e, targetStatus) {
    e.preventDefault();
    e.currentTarget.classList.remove('drag-over');
    if (!draggedReservationId || targetStatus === sourceStatus) return;

    updateStatusQuick(draggedReservationId, targetStatus);
}

function showToast(message, isSuccess = true) {
    const toastEl = document.getElementById('liveToast');
    const msgEl = document.getElementById('toastMessage');
    toastEl.className = `toast align-items-center text-white border-0 ${isSuccess ? 'bg-success' : 'bg-danger'}`;
    msgEl.textContent = message;
    const toast = new bootstrap.Toast(toastEl, { delay: 3500 });
    toast.show();
}

async function updateStatusQuick(reservationId, newStatus) {
    const labelMap = {
        confirmed: 'Confirm this reservation and mark it complete?',
        completed: 'Mark this reservation as completed?',
        cancelled: 'Cancel this reservation?',
        pending: 'Set this reservation back to pending?'
    };
    const ok = await window.BellaConfirm.show({
        title: 'Update reservation status?',
        message: labelMap[newStatus] || `Change reservation status to ${newStatus}?`,
        confirmText: 'Confirm',
        variant: newStatus === 'cancelled' ? 'danger' : (newStatus === 'confirmed' ? 'success' : 'primary')
    });
    if (!ok) return;

    const formData = new FormData();
    formData.append('csrf_token', CSRF_TOKEN);
    formData.append('action', 'quick_status');
    formData.append('reservation_id', reservationId);
    formData.append('reservation_status', newStatus);

    fetch('reservations.php', {
        method: 'POST',
        headers: {
            'X-Requested-With': 'XMLHttpRequest'
        },
        body: formData
    })
    .then(async response => {
        const data = await response.json();
        if (!response.ok || !data.success) {
            throw new Error(data.message || 'Status update failed.');
        }
        showToast(data.message || 'Status updated successfully.', true);
        // Refresh after short delay to sync state and stats smoothly
        setTimeout(() => {
            window.location.reload();
        }, 700);
    })
    .catch(err => {
        showToast(err.message || 'Failed to update reservation status.', false);
    });
}
</script>

</div> <!-- main-content end -->
</div> <!-- admin-layout end -->

</body>
</html>
