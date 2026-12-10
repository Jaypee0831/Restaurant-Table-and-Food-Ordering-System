<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

if (!isLoggedIn()) {
    header("Location: ../auth/register.php?msg=account_required&redirect=menu");
    exit;
}
requireRole("customer");
ensureUniqueFeaturesSchema($pdo);

if (!isset($_SESSION["cart"])) {
    $_SESSION["cart"] = [];
}

if (!isset($_SESSION["order_type"])) {
    $_SESSION["order_type"] = "pickup";
}

$action = $_POST["action"] ?? "";
$isAjax = !empty($_SERVER["HTTP_X_REQUESTED_WITH"]) && strtolower($_SERVER["HTTP_X_REQUESTED_WITH"]) === "xmlhttprequest";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();

    // 1. ADD ITEM (with optional Dish Modifiers & Add-ons)
    if ($action === "add") {
        $foodId = filter_var($_POST["food_id"] ?? $_GET["food_id"] ?? 0, FILTER_VALIDATE_INT);
        $qty = filter_var($_POST["quantity"] ?? $_GET["quantity"] ?? 1, FILTER_VALIDATE_INT);
        if ($qty < 1) $qty = 1;

        $spice = trim((string)($_POST["spice_level"] ?? ""));
        $rawAddons = (array)($_POST["addons"] ?? []);
        $dishNote = trim((string)($_POST["dish_note"] ?? ""));

        if ($foodId) {
            $stmt = $pdo->prepare("
                SELECT m.food_id, m.food_name, m.price, m.image, c.category_name 
                FROM menu_items m
                LEFT JOIN food_categories c ON m.category_id = c.category_id
                WHERE m.food_id = ? AND m.availability = 1
            ");
            $stmt->execute([$foodId]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($item) {
                $catName = (string)($item["category_name"] ?? "");
                $dishAddons = getAddonsForDish((string)$item["food_name"], $catName);
                $selectedAddons = array_filter($rawAddons, fn($a) => isset($dishAddons[$a]));

                $modParts = [];
                if (dishSupportsSpiceLevel($catName) && $spice !== "" && $spice !== "Regular") {
                    $modParts[] = "Spice: " . $spice;
                }
                $addonTotal = 0.00;
                if (!empty($selectedAddons)) {
                    $addonLabels = [];
                    foreach ($selectedAddons as $aName) {
                        $aPrice = (float)$dishAddons[$aName];
                        $addonTotal += $aPrice;
                        $addonLabels[] = $aPrice > 0
                            ? ($aName . " (+₱" . number_format($aPrice, 0) . ")")
                            : ($aName . " (Free)");
                    }
                    $modParts[] = "Add-ons: " . implode(", ", $addonLabels);
                }
                if ($dishNote !== "") {
                    $modParts[] = "Note: " . mb_substr($dishNote, 0, 120);
                }
                $instructions = implode(" | ", $modParts);

                $cartKey = $instructions !== "" ? ($foodId . "_" . substr(md5($instructions), 0, 6)) : (string)$foodId;
                $unitPrice = (float)$item["price"] + $addonTotal;

                if (isset($_SESSION["cart"][$cartKey])) {
                    $_SESSION["cart"][$cartKey]["quantity"] += $qty;
                } else {
                    $_SESSION["cart"][$cartKey] = [
                        "cart_key" => $cartKey,
                        "food_id" => (int)$item["food_id"],
                        "food_name" => $item["food_name"],
                        "price" => $unitPrice,
                        "base_price" => (float)$item["price"],
                        "image" => $item["image"],
                        "category_name" => $item["category_name"],
                        "special_instructions" => $instructions,
                        "quantity" => $qty
                    ];
                }
            }
        }
    }

    // 1B. TOGGLE FAVORITE
    elseif ($action === "toggle_favorite") {
        $foodId = filter_var($_POST["food_id"] ?? 0, FILTER_VALIDATE_INT);
        $isFav = false;
        if ($foodId) {
            $chk = $pdo->prepare("SELECT 1 FROM customer_favorites WHERE user_id = ? AND food_id = ?");
            $chk->execute([$_SESSION["user_id"], $foodId]);
            if ($chk->fetchColumn()) {
                $pdo->prepare("DELETE FROM customer_favorites WHERE user_id = ? AND food_id = ?")
                    ->execute([$_SESSION["user_id"], $foodId]);
                $isFav = false;
            } else {
                $pdo->prepare("INSERT IGNORE INTO customer_favorites (user_id, food_id) VALUES (?, ?)")
                    ->execute([$_SESSION["user_id"], $foodId]);
                $isFav = true;
            }
        }
        if ($isAjax) {
            header("Content-Type: application/json");
            echo json_encode(["success" => true, "favorited" => $isFav]);
            exit;
        }
    }

    // 1C. 1-CLICK REORDER FROM PAST ORDER
    elseif ($action === "reorder") {
        $orderId = filter_var($_POST["order_id"] ?? 0, FILTER_VALIDATE_INT);
        if ($orderId) {
            $itemsStmt = $pdo->prepare("
                SELECT oi.food_id, oi.quantity, oi.unit_price, oi.special_instructions, m.food_name, m.price, m.image, c.category_name
                FROM order_items oi
                INNER JOIN orders o ON o.order_id = oi.order_id
                INNER JOIN menu_items m ON m.food_id = oi.food_id
                LEFT JOIN food_categories c ON c.category_id = m.category_id
                WHERE oi.order_id = ? AND o.customer_id = ? AND m.availability = 1
            ");
            $itemsStmt->execute([$orderId, $_SESSION["user_id"]]);
            $pastItems = $itemsStmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($pastItems as $pi) {
                $fId = (int)$pi["food_id"];
                $instr = trim((string)($pi["special_instructions"] ?? ""));
                $cartKey = $instr !== "" ? ($fId . "_" . substr(md5($instr), 0, 6)) : (string)$fId;
                $basePrice = (float)$pi["price"];
                $unitPrice = $instr !== "" ? max($basePrice, (float)$pi["unit_price"]) : $basePrice;
                if (isset($_SESSION["cart"][$cartKey])) {
                    $_SESSION["cart"][$cartKey]["quantity"] += (int)$pi["quantity"];
                } else {
                    $_SESSION["cart"][$cartKey] = [
                        "cart_key" => $cartKey,
                        "food_id" => $fId,
                        "food_name" => $pi["food_name"],
                        "price" => $unitPrice,
                        "base_price" => $basePrice,
                        "image" => $pi["image"],
                        "category_name" => $pi["category_name"],
                        "special_instructions" => $instr,
                        "quantity" => (int)$pi["quantity"]
                    ];
                }
            }
            $_SESSION["checkout_cart_notice"] = count($pastItems) > 0
                ? "Loaded " . count($pastItems) . " dish(es) from Order #ORD-" . str_pad((string)$orderId, 4, "0", STR_PAD_LEFT) . " into your bag."
                : "Items from that order are currently unavailable.";
        }
        header("Location: menu.php?open_bag=1");
        exit;
    }

    // 2. CUSTOMIZE NOTE
    elseif ($action === "customize") {
        $cartKey = trim((string)($_POST["cart_key"] ?? $_POST["food_id"] ?? ""));
        $instructions = trim($_POST["special_instructions"] ?? "");
        if ($cartKey !== "" && isset($_SESSION["cart"][$cartKey])) {
            $_SESSION["cart"][$cartKey]["special_instructions"] = mb_substr($instructions, 0, 250);
        }
    }

    // 3. INCREASE QTY
    elseif ($action === "increase") {
        $cartKey = trim((string)($_POST["cart_key"] ?? $_POST["food_id"] ?? ""));
        if ($cartKey !== "" && isset($_SESSION["cart"][$cartKey])) {
            $_SESSION["cart"][$cartKey]["quantity"]++;
        }
    }

    // 4. DECREASE QTY
    elseif ($action === "decrease") {
        $cartKey = trim((string)($_POST["cart_key"] ?? $_POST["food_id"] ?? ""));
        if ($cartKey !== "" && isset($_SESSION["cart"][$cartKey])) {
            $_SESSION["cart"][$cartKey]["quantity"]--;
            if ($_SESSION["cart"][$cartKey]["quantity"] <= 0) {
                unset($_SESSION["cart"][$cartKey]);
            }
        }
    }

    // 5. REMOVE ITEM
    elseif ($action === "remove") {
        $cartKey = trim((string)($_POST["cart_key"] ?? $_POST["food_id"] ?? ""));
        if ($cartKey !== "" && isset($_SESSION["cart"][$cartKey])) {
            unset($_SESSION["cart"][$cartKey]);
        }
    }

    // 5. TOGGLE ORDER TYPE (PICKUP VS DINE-IN)
    elseif ($action === "set_order_type") {
        $type = $_POST["order_type"] ?? $_GET["order_type"] ?? "pickup";
        if (in_array($type, ["pickup", "dine_in"], true)) {
            $_SESSION["order_type"] = $type;
        }
    }

    // 6. CLEAR
    elseif ($action === "clear") {
        $_SESSION["cart"] = [];
    }
}

// Calculate totals
$subtotal = 0;
$itemCount = 0;
$cartItemsList = [];
foreach ($_SESSION["cart"] as $it) {
    $subtotal += ($it["price"] * $it["quantity"]);
    $itemCount += $it["quantity"];
    $cCopy = $it;
    $cCopy["image_url"] = getFoodImageUrl($it["image"] ?? null);
    $cCopy["formatted_price"] = number_format((float)$it["price"], 2);
    $cCopy["formatted_subtotal"] = number_format((float)($it["price"] * $it["quantity"]), 2);
    $cartItemsList[] = $cCopy;
}
$serviceFee = ($subtotal > 0) ? round($subtotal * 0.005, 2) : 0.00;
$tax = ($subtotal > 0) ? round($subtotal * 0.012, 2) : 0.00;
$total = $subtotal;

if ($isAjax || isset($_GET["json"])) {
    header("Content-Type: application/json");
    echo json_encode([
        "success" => true,
        "itemCount" => $itemCount,
        "subtotal" => number_format($subtotal, 2),
        "serviceFee" => number_format($serviceFee, 2),
        "tax" => number_format($tax, 2),
        "total" => number_format($total, 2),
        "orderType" => $_SESSION["order_type"],
        "cart" => $cartItemsList
    ]);
    exit;
}

// Otherwise redirect back
header("Location: menu.php");
exit;
