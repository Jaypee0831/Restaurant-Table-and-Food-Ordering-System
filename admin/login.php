<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

$base = "/Restaurant%20Management%20%26%20Table%20Reservation";

if (isLoggedIn()) {
    if (($_SESSION["role"] ?? "") === "admin") {
        header("Location: $base/admin/dashboard.php");
    } else {
        header("Location: $base/auth/login.php");
    }
    exit;
}

$error = "";
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();
    $email = trim($_POST["email"] ?? "");
    $password = $_POST["password"] ?? "";

    if ($email === "" || $password === "") {
        $error = "Please enter your admin email and password.";
    } else {
        $stmt = $pdo->prepare("SELECT user_id, full_name, email, password, role, account_status FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$user || $user["role"] !== "admin" || !password_verify($password, $user["password"])) {
            $error = "Invalid admin email or password.";
        } elseif ($user["account_status"] !== "active") {
            $error = "This admin account is inactive. Contact the system owner.";
        } else {
            session_regenerate_id(true);
            $_SESSION["user_id"] = (int)$user["user_id"];
            $_SESSION["full_name"] = $user["full_name"];
            $_SESSION["email"] = $user["email"];
            $_SESSION["role"] = "admin";
            unset($_SESSION["csrf_token"]);
            header("Location: $base/admin/dashboard.php");
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Login - Bella Vista Dining</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= $base ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
    <style>
        body { height: 100vh; height: 100dvh; overflow: hidden; display: grid; place-items: center; padding: clamp(10px, 2vh, 20px) 16px; background: linear-gradient(135deg, #26342b, #f3efe5); font-family: 'Plus Jakarta Sans', sans-serif; }
        .admin-login-card { width: 100%; max-width: 440px; background: #fff; border: 1px solid #e6dcb8; border-radius: 18px; box-shadow: 0 24px 70px #0003; overflow: hidden; }
        .admin-login-head { padding: 28px 24px; color: #fff; text-align: center; background: #26342b; }
        .admin-login-body { padding: 28px; }
        .admin-login-body .form-control { min-height: 46px; }
        @media (max-height: 650px) {
            .admin-login-head { padding: 16px 20px; }
            .admin-login-body { padding: 18px 22px; }
            .admin-login-body .mb-4 { margin-bottom: .9rem !important; }
            .admin-login-body .text-center.mt-4 { margin-top: 1rem !important; }
        }
        @media (max-height: 520px) { .admin-login-card { zoom: .82; } }
    </style>
</head>
<body>
    <main class="admin-login-card">
        <header class="admin-login-head">
            <h1 class="h3 mb-1" style="font-family:'Playfair Display',serif">Bella Vista</h1>
            <div class="small text-uppercase" style="letter-spacing:2px">Administration Portal</div>
        </header>
        <div class="admin-login-body">
            <h2 class="h4 text-center mb-1">Admin Sign In</h2>
            <p class="text-muted small text-center mb-4">Use your administrator account to continue.</p>
            <?php if ($error): ?>
                <div class="alert alert-danger small py-2" role="alert"><?= e($error) ?></div>
            <?php endif; ?>
            <form method="POST" action="login.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <div class="mb-3">
                    <label class="form-label small fw-semibold" for="adminEmail">Admin email</label>
                    <input class="form-control" type="email" id="adminEmail" name="email" autocomplete="username" required autofocus>
                </div>
                <div class="mb-4">
                    <label class="form-label small fw-semibold" for="adminPassword">Password</label>
                    <input class="form-control" type="password" id="adminPassword" name="password" autocomplete="current-password" required>
                </div>
                <button class="btn btn-bella-primary w-100 rounded-pill py-3 fw-bold" type="submit">Sign in to Admin</button>
            </form>
            <div class="text-center mt-4">
                <a class="small text-muted text-decoration-none" href="<?= $base ?>/auth/login.php">Customer and Staff Login</a>
            </div>
        </div>
    </main>
</body>
</html>
