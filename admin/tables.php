
<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");

$success = "";
$error = "";

// Ensure the current named table inventory exists.
try {
    $categoryTables = [
        "S1" => 4, "S2" => 4, "S3" => 4, "S4" => 4,
        "F1" => 8, "F2" => 8, "F3" => 8,
        "VIP Room 1" => 20, "VIP Room 2" => 20,
    ];
    $categoryInsert = $pdo->prepare("INSERT IGNORE INTO restaurant_tables (table_number, capacity, table_status) VALUES (?, ?, 'available')");
    foreach ($categoryTables as $tableNumber => $capacity) {
        $categoryInsert->execute([$tableNumber, $capacity]);
    }
} catch (PDOException $e) {
    $error = "Unable to initialize restaurant tables.";
}

// Repair legacy rows left with an empty ENUM value so each table has a usable status.
$pdo->exec("UPDATE restaurant_tables SET table_status = 'available' WHERE table_status IS NULL OR table_status = ''");

// Get messages
if (isset($_SESSION["table_success"])) {
    $success = $_SESSION["table_success"];
    unset($_SESSION["table_success"]);
}

if (isset($_SESSION["table_error"])) {
    $error = $_SESSION["table_error"];
    unset($_SESSION["table_error"]);
}


// Update table capacity and status
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (!hash_equals(
        (string) csrfToken(),
        (string) ($_POST["csrf_token"] ?? "")
    )) {
        $error = "Invalid request. Please refresh the page.";

    } else {

        $action = $_POST["action"] ?? "";

        if ($action === "edit") {

            $tableId = filter_var(
                $_POST["table_id"] ?? "",
                FILTER_VALIDATE_INT
            );

            $capacity = filter_var(
                $_POST["capacity"] ?? "",
                FILTER_VALIDATE_INT
            );

            $tableStatus = $_POST["table_status"] ?? "";
            $tableLookup = $pdo->prepare("SELECT table_number, table_status FROM restaurant_tables WHERE table_id = ?");
            $tableLookup->execute([$tableId]);
            $currentTable = $tableLookup->fetch(PDO::FETCH_ASSOC) ?: [];
            $tableNumber = (string)($currentTable["table_number"] ?? "");
            $currentTableStatus = strtolower((string)($currentTable["table_status"] ?? ""));
            $requiredCapacity = preg_match('/^S[1-4]$/', $tableNumber) ? 4 : (preg_match('/^F[1-3]$/', $tableNumber) ? 8 : (preg_match('/^VIP Room [12]$/', $tableNumber) ? 20 : 0));

            $allowedStatuses = [
                "available",
                "reserved",
                "occupied",
                "unavailable"
            ];
            $staffManagedCleanupUnchanged = $currentTableStatus === "clean_up" && $tableStatus === "clean_up";

            if ($tableId === false || $tableId < 1) {
                $error = "Invalid table selected.";

            } elseif ($requiredCapacity === 0 || $capacity !== $requiredCapacity) {
                $error = "Table capacity is fixed by its Standard, Family, or VIP category.";

            } elseif (!in_array($tableStatus, $allowedStatuses, true) && !$staffManagedCleanupUnchanged) {
                $error = "Invalid table status.";

            } else {

                $stmt = $pdo->prepare("
                    UPDATE restaurant_tables
                    SET capacity = ?,
                        table_status = ?
                    WHERE table_id = ?
                    AND table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
                ");

                $stmt->execute([
                    $capacity,
                    $tableStatus,
                    $tableId
                ]);

                if ($stmt->rowCount() > 0) {
                    $_SESSION["table_success"] =
                        "Table information updated successfully.";
                } else {
                    $_SESSION["table_success"] =
                        "No changes made.";
                }

                header("Location: tables.php");
                exit;
            }
        }

        // Quick status update (Drag and Drop / button action)
        if ($action === "update_status") {
            $tableId = filter_var($_POST["table_id"] ?? "", FILTER_VALIDATE_INT);
            $newStatus = trim($_POST["table_status"] ?? "");
            $allowedStatuses = [
                "available",
                "reserved",
                "occupied",
                "unavailable"
            ];

            if ($tableId && in_array($newStatus, $allowedStatuses, true)) {
                $stmt = $pdo->prepare("UPDATE restaurant_tables SET table_status = ? WHERE table_id = ?");
                $stmt->execute([$newStatus, $tableId]);

                if (!empty($_SERVER["HTTP_X_REQUESTED_WITH"]) && strtolower($_SERVER["HTTP_X_REQUESTED_WITH"]) === "xmlhttprequest") {
                    header("Content-Type: application/json");
                    echo json_encode(["success" => true, "message" => "Table status updated to " . ucfirst(str_replace("_", " ", $newStatus))]);
                    exit;
                }

                $_SESSION["table_success"] = "Table status updated to " . ucfirst(str_replace("_", " ", $newStatus));
                header("Location: tables.php");
                exit;
            } else {
                if (!empty($_SERVER["HTTP_X_REQUESTED_WITH"]) && strtolower($_SERVER["HTTP_X_REQUESTED_WITH"]) === "xmlhttprequest") {
                    http_response_code(400);
                    header("Content-Type: application/json");
                    echo json_encode(["success" => false, "message" => "Invalid table status."]);
                    exit;
                }
            }
        }
    }
}


// Get table statistics
$countQuery = $pdo->query("
    SELECT
        COUNT(*) AS total,
        COALESCE(SUM(
            CASE WHEN LOWER(table_status) = 'available'
            THEN 1 ELSE 0 END
        ), 0) AS available,

        COALESCE(SUM(
            CASE WHEN LOWER(table_status) = 'reserved'
            THEN 1 ELSE 0 END
        ), 0) AS reserved,

        COALESCE(SUM(
            CASE WHEN LOWER(table_status) = 'occupied'
            THEN 1 ELSE 0 END
        ), 0) AS occupied,

        COALESCE(SUM(
            CASE WHEN LOWER(table_status) = 'clean_up'
            THEN 1 ELSE 0 END
        ), 0) AS clean_up

    FROM restaurant_tables
    WHERE table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
");

$counts = $countQuery->fetch(PDO::FETCH_ASSOC);

// Search and filter
$search = trim($_GET["search"] ?? "");
$status = $_GET["status"] ?? "";

$sql = "
    SELECT rt.*,
           (SELECT r.reservation_datetime
            FROM reservations r
            WHERE r.table_id = rt.table_id
              AND r.reservation_status IN ('pending', 'confirmed')
              AND r.reservation_datetime >= NOW()
            ORDER BY r.reservation_datetime ASC
            LIMIT 1) AS reserved_datetime
    FROM restaurant_tables rt
    WHERE rt.table_number REGEXP '^(S[1-4]|F[1-3]|VIP Room [12])$'
";

$params = [];

if ($search !== "") {
    $sql .= " AND rt.table_number LIKE ?";
    $params[] = "%" . $search . "%";
}

if (in_array($status, [
    "available",
    "reserved",
    "occupied",
    "clean_up"
], true)) {
    $sql .= " AND rt.table_status = ?";
    $params[] = $status;
}

$sql .= " ORDER BY rt.table_number ASC";

$stmt = $pdo->prepare($sql);
$stmt->execute($params);

$tables = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Load admin layout
$pageTitle = "Tables";
include "../includes/admin_header.php";
?>

<div class="container-fluid py-3">

    <div class="admin-page-header d-flex flex-wrap justify-content-between align-items-end gap-3 mb-4">
        <div>
            <span class="dashboard-eyebrow">DINING FLOOR</span>
            <h2 class="font-serif mb-1">Table Management</h2>
            <p class="text-muted mb-0 small">Monitor Standard, Family, and VIP tables across the dining floor.</p>
        </div>
        <div class="btn-group btn-group-sm shadow-sm" role="group" aria-label="Table view switcher">
            <button type="button" class="btn btn-outline-secondary active" id="btnKanbanView" onclick="switchTableView('kanban')">
                <i class="bi bi-kanban"></i> Kanban
            </button>
            <button type="button" class="btn btn-outline-secondary" id="btnCardsView" onclick="switchTableView('cards')">
                <i class="bi bi-grid-fill"></i> Floor Grid
            </button>
        </div>
    </div>

    <?php if ($success): ?>
        <div class="alert alert-success alert-dismissible fade show mb-4" role="alert">
            <?= htmlspecialchars($success) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert alert-danger alert-dismissible fade show mb-4" role="alert">
            <?= htmlspecialchars($error) ?>
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    <?php endif; ?>

   
    <!-- UNIFIED STATUS TABS & SEARCH TOOLBAR -->
    <div class="card shadow-sm border-0 mb-4 admin-control-panel">
        <div class="card-body p-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3 pb-3 border-bottom">
                <div class="d-flex flex-wrap gap-2">
                    <?php
                    $tableTabs = [
                        ""          => ["All", count($tables)],
                        "available" => ["Available", (int)$counts["available"]],
                        "reserved"  => ["Reserved", (int)$counts["reserved"]],
                        "occupied"  => ["Occupied", (int)$counts["occupied"]],
                        "clean_up"  => ["Staff Cleaning", (int)$counts["clean_up"]],
                    ];
                    foreach ($tableTabs as $tVal => [$tLabel, $tCount]):
                        $isTActive = ($status === $tVal);
                        $tParams = array_filter(["search" => $search, "status" => $tVal], fn($v) => $v !== "");
                        $tHref = "tables.php" . (!empty($tParams) ? "?" . http_build_query($tParams) : "");
                    ?>
                        <a href="<?= htmlspecialchars($tHref) ?>" class="btn btn-sm rounded-pill px-3 <?= $isTActive ? 'btn-primary' : 'btn-outline-secondary' ?>">
                            <?= htmlspecialchars($tLabel) ?>
                            <span class="badge ms-1 <?= $isTActive ? 'bg-white text-dark' : 'bg-light text-dark' ?>"><?= $tCount ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
                <span class="small text-muted fw-semibold">Showing <?= count($tables) ?> table<?= count($tables) === 1 ? '' : 's' ?></span>
            </div>

            <form method="GET" action="tables.php" class="row g-2 align-items-center">
                <?php if ($status !== ""): ?>
                    <input type="hidden" name="status" value="<?= htmlspecialchars($status) ?>">
                <?php endif; ?>
                <div class="col-md-9">
                    <input type="text" name="search" class="form-control" placeholder="Search table number (e.g. S1, F2, VIP Room 1)..." value="<?= htmlspecialchars($search) ?>">
                </div>
                <div class="col-md-3 d-flex gap-2">
                    <button type="submit" class="btn btn-primary flex-grow-1">
                        <i class="bi bi-search"></i> Search
                    </button>
                    <?php if ($search !== "" || $status !== ""): ?>
                        <a href="tables.php" class="btn btn-outline-secondary">Reset</a>
                    <?php endif; ?>
                </div>
            </form>
        </div>
    </div>

    <!-- KANBAN BOARD CONTAINER -->
    <div id="tableKanbanViewContainer" class="mb-4">
        <?php
        // Organize tables into Kanban columns
        $kanbanColumns = [
            "available" => [
                "title" => "Available",
                "badge" => "bg-success text-white",
                "border" => "border-success",
                "icon" => "bi-check-circle-fill",
                "items" => []
            ],
            "reserved" => [
                "title" => "Reserved",
                "badge" => "bg-warning text-dark",
                "border" => "border-warning",
                "icon" => "bi-clock-fill",
                "items" => []
            ],
            "occupied" => [
                "title" => "Occupied",
                "badge" => "bg-danger text-white",
                "border" => "border-danger",
                "icon" => "bi-person-fill",
                "items" => []
            ],
            "clean_up" => [
                "title" => "Staff Cleaning",
                "badge" => "bg-info text-white",
                "border" => "border-info",
                "icon" => "bi-stars",
                "items" => []
            ]
        ];

        foreach ($tables as $t) {
            $st = strtolower(trim((string)$t["table_status"]));
            if ($st === "" || !isset($kanbanColumns[$st])) {
                $st = "available";
            }
            $kanbanColumns[$st]["items"][] = $t;
        }
        ?>

        <style>
            .table-kanban-board {
                display: grid;
                grid-template-columns: repeat(4, 1fr);
                gap: 1rem;
                width: 100%;
                align-items: stretch;
            }
            @media (max-width: 1399.98px) {
                .table-kanban-board {
                    grid-template-columns: repeat(2, 1fr);
                }
            }
            @media (max-width: 768px) {
                .table-kanban-board {
                    grid-template-columns: 1fr;
                }
            }
            .table-kanban-col {
                background-color: #f8fafc;
                border-radius: 14px;
                border: 1px solid #e2e8f0;
                display: flex;
                flex-direction: column;
                min-height: 480px;
                height: 100%;
            }
            .table-kanban-header {
                padding: 0.85rem 1rem;
                border-bottom: 1px solid #e2e8f0;
                background: #ffffff;
                border-top-left-radius: 14px;
                border-top-right-radius: 14px;
                display: flex;
                justify-content: space-between;
                align-items: center;
            }
            .table-kanban-cards {
                padding: 0.85rem;
                overflow-y: auto;
                max-height: 65vh;
                display: flex;
                flex-direction: column;
                gap: 0.75rem;
                flex-grow: 1;
                transition: background-color 0.2s ease;
            }
            .table-kanban-cards.drag-over {
                background-color: #e2e8f0;
                border-radius: 10px;
            }
            .table-kanban-card {
                background: #ffffff;
                border-radius: 12px;
                padding: 1rem;
                box-shadow: 0 1px 3px rgba(0,0,0,0.06);
                border: 1px solid #e2e8f0;
                cursor: grab;
                transition: transform 0.15s ease, box-shadow 0.15s ease;
            }
            .table-kanban-card:hover {
                transform: translateY(-2px);
                box-shadow: 0 6px 16px rgba(0,0,0,0.08);
            }
            .table-kanban-card.dragging {
                opacity: 0.45;
                transform: scale(0.98);
            }
        </style>

        <div class="table-kanban-board">
            <?php foreach ($kanbanColumns as $colKey => $col): ?>
                <div class="table-kanban-col" data-status="<?= e($colKey) ?>">
                    <div class="table-kanban-header border-top border-4 <?= $col['border'] ?>">
                        <div class="d-flex align-items-center gap-2">
                            <i class="bi <?= $col['icon'] ?>"></i>
                            <h6 class="mb-0 fw-bold"><?= $col["title"] ?></h6>
                        </div>
                        <span class="badge rounded-pill <?= $col['badge'] ?> px-2 py-1 count-badge">
                            <?= count($col["items"]) ?>
                        </span>
                    </div>

                    <div class="table-kanban-cards" ondragover="handleTableDragOver(event)" ondragleave="handleTableDragLeave(event)" ondrop="handleTableDrop(event, '<?= e($colKey) ?>')">
                        <?php if (empty($col["items"])): ?>
                            <div class="text-center py-4 text-muted small empty-placeholder">
                                <?= $colKey === "clean_up" ? "Staff cleaning queue is clear" : "No tables in this status" ?>
                            </div>
                        <?php endif; ?>

                        <?php foreach ($col["items"] as $tbl): ?>
                            <?php
                            $tNum = $tbl["table_number"];
                            $categoryName = "Standard Table";
                            if (str_starts_with($tNum, "F")) {
                                $categoryName = "Family Table";
                            } elseif (str_starts_with($tNum, "VIP")) {
                                $categoryName = "VIP Room";
                            }
                            ?>
    <div class="table-kanban-card" 
                                 id="table-card-<?= (int)$tbl["table_id"] ?>" 
                                 draggable="<?= $colKey === "clean_up" ? "false" : "true" ?>" 
                                 ondragstart="handleTableDragStart(event, <?= (int)$tbl['table_id'] ?>, '<?= e($colKey) ?>')">
                                <div class="d-flex justify-content-between align-items-start mb-2">
                                    <h6 class="fw-bold mb-0 text-dark"><?= htmlspecialchars($tbl["table_number"]) ?></h6>
                                    <span class="badge bg-light text-dark border">#<?= (int)$tbl["table_id"] ?></span>
                                </div>

                                <div class="small text-muted mb-2 fw-medium">
                                    <i class="bi bi-tag me-1"></i><?= $categoryName ?>
                                </div>

                                <div class="bg-light p-2 rounded small mb-2 d-flex justify-content-between align-items-center">
                                    <span class="text-muted"><i class="bi bi-people me-1"></i>Capacity:</span>
                                    <strong class="text-dark"><?= (int)$tbl["capacity"] ?> Persons</strong>
                                </div>
                                <?php if (strtolower($tbl["table_status"]) === "reserved" && !empty($tbl["reserved_datetime"])): ?>
                                    <div class="small text-primary-emphasis mb-2"><i class="bi bi-calendar-event me-1"></i>Reserved for <?= e(date("M j, Y · g:i A", strtotime($tbl["reserved_datetime"]))) ?></div>
                                <?php endif; ?>

                                <div class="pt-2 border-top d-flex justify-content-between align-items-center">
                                    <button type="button" class="btn btn-sm btn-outline-secondary"
                                        data-bs-toggle="modal" data-bs-target="#manageTableModal"
                                        data-table-id="<?= (int)$tbl["table_id"] ?>"
                                        data-table-number="<?= e($tbl["table_number"]) ?>"
                                        data-capacity="<?= (int)$tbl["capacity"] ?>"
                                        data-table-status="<?= e(strtolower($tbl["table_status"])) ?>">
                                        <i class="bi bi-eye me-1"></i>View Table
                                    </button>
                                    <div class="dropdown">
                                        <button class="btn btn-sm btn-outline-primary dropdown-toggle" type="button" data-bs-toggle="dropdown">
                                            Status
                                        </button>
                                        <ul class="dropdown-menu dropdown-menu-end shadow-sm border-0">
                                            <li><a class="dropdown-item" href="#" onclick="updateTableStatusQuick(<?= (int)$tbl['table_id'] ?>, 'available'); return false;"><i class="bi bi-check-circle text-success me-2"></i>Set Available</a></li>
                                            <li><a class="dropdown-item" href="#" onclick="updateTableStatusQuick(<?= (int)$tbl['table_id'] ?>, 'reserved'); return false;"><i class="bi bi-clock text-warning me-2"></i>Set Reserved</a></li>
                                            <li><a class="dropdown-item" href="#" onclick="updateTableStatusQuick(<?= (int)$tbl['table_id'] ?>, 'occupied'); return false;"><i class="bi bi-person text-danger me-2"></i>Set Occupied</a></li>
                                        </ul>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- FLOOR GRID CONTAINER (Can be toggled) -->
    <div id="tableCardsViewContainer" class="card border-0 shadow-sm p-4 d-none">

        <div class="d-flex justify-content-between align-items-center mb-4">
            <div>
                <h5 class="mb-0 fw-bold">Floor Grid</h5>
                <small class="text-muted">Interactive floor status and capacity monitoring</small>
            </div>
            <span class="badge bg-success-subtle text-success border border-success px-3 py-2 rounded-pill fw-semibold">
                <i class="bi bi-grid-fill me-1"></i> <?= count($tables) ?> Dining Tables
            </span>
        </div>

        <style>
            .table-interactive-card {
                border-radius: 14px;
                border: 1px solid #e2e8f0;
                background: #ffffff;
                transition: all 0.25s ease;
                box-shadow: 0 2px 6px rgba(0,0,0,0.04);
                overflow: hidden;
            }
            .table-interactive-card:hover {
                transform: translateY(-3px);
                box-shadow: 0 8px 20px rgba(0,0,0,0.08);
                border-color: #cbd5e1;
            }
            .table-status-bar {
                height: 5px;
                width: 100%;
            }
            .table-icon-circle {
                width: 48px;
                height: 48px;
                border-radius: 12px;
                display: flex;
                align-items: center;
                justify-content: center;
                font-size: 1.35rem;
            }
        </style>

        <div class="row g-3">
            <?php if (count($tables) > 0): ?>
                <?php foreach ($tables as $table): ?>
                    <?php
                    $tableStatus = strtolower(trim((string) $table["table_status"]));
                    if ($tableStatus === "") {
                        $tableStatus = "available";
                    }

                    $barColor = "bg-secondary";
                    $statusBadge = "bg-secondary text-white";
                    $iconBg = "bg-light text-secondary";

                    if ($tableStatus === "available") {
                        $barColor = "bg-success";
                        $statusBadge = "bg-success-subtle text-success border border-success";
                        $iconBg = "bg-success-subtle text-success";
                    } elseif ($tableStatus === "reserved") {
                        $barColor = "bg-warning";
                        $statusBadge = "bg-warning-subtle text-warning-emphasis border border-warning";
                        $iconBg = "bg-warning-subtle text-warning-emphasis";
                    } elseif ($tableStatus === "occupied") {
                        $barColor = "bg-danger";
                        $statusBadge = "bg-danger-subtle text-danger border border-danger";
                        $iconBg = "bg-danger-subtle text-danger";
                    } elseif ($tableStatus === "clean_up") {
                        $barColor = "bg-info";
                        $statusBadge = "bg-info-subtle text-info border border-info";
                        $iconBg = "bg-info-subtle text-info";
                    }

                    // Table category helper
                    $tNum = $table["table_number"];
                    $categoryName = "Standard Table";
                    if (str_starts_with($tNum, "F")) {
                        $categoryName = "Family Table";
                    } elseif (str_starts_with($tNum, "VIP")) {
                        $categoryName = "VIP Private Room";
                    }
                    ?>
                    <div class="col-md-6 col-lg-4 col-xxl-3">
                        <div class="table-interactive-card h-100 d-flex flex-column overflow-hidden">
                            <div class="table-status-bar <?= $barColor ?>"></div>
                            <div class="p-3 d-flex flex-column flex-grow-1">
                                <div class="d-flex justify-content-between align-items-start mb-3">
                                    <div class="table-icon-circle <?= $iconBg ?>">
                                        <i class="bi bi-square-half"></i>
                                    </div>
                                    <span class="badge px-2 py-1 rounded-pill fw-semibold <?= $statusBadge ?>">
                                        <?= $tableStatus === "clean_up" ? "Staff Cleaning" : ucfirst(htmlspecialchars($tableStatus)) ?>
                                    </span>
                                </div>

                                <div class="mb-2">
                                    <h5 class="fw-bold mb-0 text-dark">
                                        <?= htmlspecialchars($table["table_number"]) ?>
                                    </h5>
                                    <small class="text-muted fw-medium"><?= $categoryName ?></small>
                                </div>

                                <div class="bg-light p-2 rounded-3 small mb-3 mt-auto">
                                    <div class="d-flex justify-content-between mb-1">
                                        <span class="text-muted"><i class="bi bi-people me-1"></i>Capacity:</span>
                                        <strong class="text-dark"><?= (int)$table["capacity"] ?> Persons</strong>
                                    </div>
                                    <div class="d-flex justify-content-between">
                                        <span class="text-muted"><i class="bi bi-hash me-1"></i>Table ID:</span>
                                        <span class="text-muted">#<?= (int)$table["table_id"] ?></span>
                                    </div>
                                    <?php if ($tableStatus === "reserved" && !empty($table["reserved_datetime"])): ?>
                                        <div class="d-flex justify-content-between mt-1 pt-1 border-top">
                                            <span class="text-muted"><i class="bi bi-calendar-event me-1"></i>Reserved for:</span>
                                            <strong class="text-primary-emphasis"><?= e(date("M j, Y · g:i A", strtotime($table["reserved_datetime"]))) ?></strong>
                                        </div>
                                    <?php endif; ?>
                                </div>

                                <div class="pt-2 border-top">
                                    <button type="button" class="btn btn-sm btn-outline-primary w-100 fw-semibold"
                                       data-bs-toggle="modal" data-bs-target="#manageTableModal"
                                       data-table-id="<?= (int)$table["table_id"] ?>"
                                       data-table-number="<?= e($table["table_number"]) ?>"
                                       data-capacity="<?= (int)$table["capacity"] ?>"
                                       data-table-status="<?= e(strtolower($table["table_status"])) ?>">
                                        <i class="bi bi-eye me-1"></i>View Table
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            <?php else: ?>
                <div class="col-12">
                    <div class="p-5 text-center text-muted border-0">
                        <i class="bi bi-inbox fs-1 mb-2"></i>
                        <h6>No restaurant tables found.</h6>
                    </div>
                </div>
            <?php endif; ?>
        </div>

    </div>

</div>

<!-- LIVE TOAST NOTIFICATION CONTAINER -->
<div class="position-fixed bottom-0 end-0 p-3" style="z-index: 1080">
    <div class="modal fade" id="manageTableModal" tabindex="-1" aria-labelledby="manageTableTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
            <form method="POST" action="tables.php">
                <div class="modal-header"><h2 class="modal-title fs-5" id="manageTableTitle">Manage Table</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body">
                    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                    <input type="hidden" name="action" value="edit">
                    <input type="hidden" name="table_id" id="manageTableId">
                    <div class="mb-3"><label class="form-label" for="manageTableNumber">Table or room</label><input class="form-control" id="manageTableNumber" readonly></div>
                    <div class="mb-3"><label class="form-label" for="manageTableCapacity">Capacity</label><input class="form-control" type="number" name="capacity" id="manageTableCapacity" readonly required></div>
                    <div><label class="form-label" for="manageTableStatus">Status</label>
                        <select class="form-select" name="table_status" id="manageTableStatus" required>
                            <option value="available">Available</option><option value="reserved">Reserved</option><option value="occupied">Occupied</option><option value="unavailable">Unavailable</option>
                        </select>
                        <input type="hidden" name="table_status" id="manageTableCleanupStatus" value="clean_up" disabled>
                        <div id="manageTableCleanupHelp" class="form-text" hidden>Only staff can complete the cleaning status.</div>
                    </div>
                </div>
                <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button><button type="submit" class="btn btn-primary">Save Changes</button></div>
            </form>
        </div></div>
    </div>

    <div id="tableToast" class="toast align-items-center text-white border-0" role="alert" aria-live="assertive" aria-atomic="true">
        <div class="d-flex">
            <div class="toast-body" id="tableToastMessage">Action completed successfully.</div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
        </div>
    </div>
</div>

<script>
const CSRF_TOKEN = <?= json_encode(csrfToken()) ?>;

document.getElementById('manageTableModal').addEventListener('show.bs.modal', event => {
    const data = event.relatedTarget?.dataset;
    if (!data) return;
    document.getElementById('manageTableTitle').textContent = `Manage ${data.tableNumber}`;
    document.getElementById('manageTableId').value = data.tableId;
    document.getElementById('manageTableNumber').value = data.tableNumber;
    document.getElementById('manageTableCapacity').value = data.capacity;
    const statusSelect = document.getElementById('manageTableStatus');
    const cleanupStatus = document.getElementById('manageTableCleanupStatus');
    const cleanupHelp = document.getElementById('manageTableCleanupHelp');
    const isCleaning = data.tableStatus === 'clean_up';
    statusSelect.disabled = isCleaning;
    statusSelect.required = !isCleaning;
    cleanupStatus.disabled = !isCleaning;
    cleanupHelp.hidden = !isCleaning;
    if (!isCleaning) statusSelect.value = data.tableStatus;
});

function switchTableView(view) {
    const kanban = document.getElementById('tableKanbanViewContainer');
    const cards = document.getElementById('tableCardsViewContainer');
    const btnKanban = document.getElementById('btnKanbanView');
    const btnCards = document.getElementById('btnCardsView');

    if (view === 'kanban') {
        kanban.classList.remove('d-none');
        cards.classList.add('d-none');
        btnKanban.classList.add('active');
        btnCards.classList.remove('active');
        localStorage.setItem('admin_tables_view', 'kanban');
    } else {
        kanban.classList.add('d-none');
        cards.classList.remove('d-none');
        btnCards.classList.add('active');
        btnKanban.classList.remove('active');
        localStorage.setItem('admin_tables_view', 'cards');
    }
}

// Restore saved preference
document.addEventListener('DOMContentLoaded', () => {
    const saved = localStorage.getItem('admin_tables_view');
    if (saved === 'cards') {
        switchTableView('cards');
    } else {
        switchTableView('kanban');
    }
});

let draggedTableId = null;
let sourceTableStatus = null;

function handleTableDragStart(e, tableId, currentStatus) {
    draggedTableId = tableId;
    sourceTableStatus = currentStatus;
    e.dataTransfer.setData('text/plain', tableId);
    e.target.classList.add('dragging');
}

document.addEventListener('dragend', (e) => {
    if (e.target && e.target.classList) {
        e.target.classList.remove('dragging');
    }
    document.querySelectorAll('.table-kanban-cards').forEach(el => el.classList.remove('drag-over'));
});

function handleTableDragOver(e) {
    e.preventDefault();
    e.currentTarget.classList.add('drag-over');
}

function handleTableDragLeave(e) {
    e.currentTarget.classList.remove('drag-over');
}

function handleTableDrop(e, targetStatus) {
    e.preventDefault();
    e.currentTarget.classList.remove('drag-over');
    if (targetStatus === 'clean_up' || sourceTableStatus === 'clean_up') return;
    if (!draggedTableId || targetStatus === sourceTableStatus) return;

    updateTableStatusQuick(draggedTableId, targetStatus);
}

function showTableToast(message, isSuccess = true) {
    const toastEl = document.getElementById('tableToast');
    const msgEl = document.getElementById('tableToastMessage');
    toastEl.className = `toast align-items-center text-white border-0 ${isSuccess ? 'bg-success' : 'bg-danger'}`;
    msgEl.textContent = message;
    const toast = new bootstrap.Toast(toastEl, { delay: 3500 });
    toast.show();
}

async function updateTableStatusQuick(tableId, newStatus) {
    const ok = await window.BellaConfirm.show({
        title: 'Update table status?',
        message: `Change this table's status to "${newStatus}"?`,
        confirmText: 'Update Status',
        variant: newStatus === 'occupied' ? 'danger' : (newStatus === 'reserved' ? 'warning' : 'success')
    });
    if (!ok) return;

    const formData = new FormData();
    formData.append('csrf_token', CSRF_TOKEN);
    formData.append('action', 'update_status');
    formData.append('table_id', tableId);
    formData.append('table_status', newStatus);

    fetch('tables.php', {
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
        showTableToast(data.message || 'Table status updated successfully.', true);
        setTimeout(() => {
            window.location.reload();
        }, 600);
    })
    .catch(err => {
        showTableToast(err.message || 'Failed to update table status.', false);
    });
}
</script>

</div>
</body>
</html>

