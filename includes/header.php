<?php
require_once __DIR__ . "/functions.php";

$base = "/Restaurant%20Management%20%26%20Table%20Reservation";

// Calculate bag item count
$bagCount = 0;
if (!empty($_SESSION["cart"]) && is_array($_SESSION["cart"])) {
    foreach ($_SESSION["cart"] as $item) {
        $bagCount += (int)($item["quantity"] ?? 1);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="theme-color" content="#2b3930">
    <title><?= isset($pageTitle) ? e($pageTitle) . " - " : "" ?>Bella Vista Dining</title>
    
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,600;0,700;1,400;1,600&family=Plus+Jakarta+Sans:wght@300;400;500;600;700&display=swap" rel="stylesheet">
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    
    <!-- Bella Vista Dining Custom CSS -->
    <link rel="stylesheet" href="<?= $base ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
    <?php if (!empty($pageStylesheet)): ?>
        <link rel="stylesheet" href="<?= e($pageStylesheet) ?>">
    <?php endif; ?>
    
    <!-- Bootstrap Bundle JS -->
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js" defer></script>
    <!-- Global UX Scripts -->
    <script src="<?= $base ?>/assets/js/script.js?v=<?= @filemtime(__DIR__ . '/../assets/js/script.js') ?: 1 ?>" defer></script>
</head>
<body class="bella-site<?= (($_SESSION["role"] ?? "") === "customer") ? ' role-customer' : '' ?>">
<?php include __DIR__ . "/navbar.php"; ?>
