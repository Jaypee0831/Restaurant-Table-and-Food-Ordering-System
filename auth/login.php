<?php
require_once "../config/database.php";
require_once "../includes/functions.php";
ensureUniqueFeaturesSchema($pdo);

$base = "/Restaurant%20Management%20%26%20Table%20Reservation";

$redirect = $_GET["redirect"] ?? $_POST["redirect"] ?? "";

if (isLoggedIn()) {
    if ($_SESSION["role"] === "admin") {
        header("Location: $base/admin/dashboard.php");
    } elseif ($_SESSION["role"] === "staff") {
        header("Location: $base/staff/dashboard.php");
    } else {
        if ($redirect === "menu") {
            header("Location: $base/customer/menu.php");
        } elseif ($redirect === "reservation" || $redirect === "reservations") {
            header("Location: $base/customer/reservation.php");
        } elseif ($redirect === "checkout") {
            header("Location: $base/customer/checkout.php");
        } else {
            header("Location: $base/customer/dashboard.php");
        }
    }
    exit;
}

$error = "";
$accountActionNotice = !empty($_GET["account_deleted"])
    ? "Your account was deleted."
    : (!empty($_GET["account_deactivated"]) ? "Your account was deactivated." : "");

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();

    $email = trim($_POST["email"] ?? "");
    $password = $_POST["password"] ?? "";

    if ($email === "" || $password === "") {
        $error = "Please enter your email and password.";
    } else {
        $stmt = $pdo->prepare("
            SELECT user_id, full_name, email, password, role, account_status
            FROM users
            WHERE email = ?
            LIMIT 1
        ");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user["password"])) {
            if ($user["account_status"] !== "active") {
                $error = "Your account is inactive. Please contact management.";
            } elseif ($user["role"] === "admin") {
                $error = "Admin accounts must sign in through the Admin Login.";
            } else {
                session_regenerate_id(true);

                $_SESSION["user_id"] = $user["user_id"];
                $_SESSION["full_name"] = $user["full_name"];
                $_SESSION["email"] = $user["email"];
                $_SESSION["role"] = $user["role"];

                if ($user["role"] === "staff") {
                    $pdo->prepare("UPDATE users SET staff_on_duty = 1, staff_on_duty_since = NOW() WHERE user_id = ? AND role = 'staff'")
                        ->execute([(int)$user["user_id"]]);
                }

                unset($_SESSION["csrf_token"]);

                if ($user["role"] === "staff") {
                    header("Location: ../staff/dashboard.php");
                } else {
                    if ($redirect === "menu") {
                        header("Location: ../customer/menu.php");
                    } elseif ($redirect === "reservation" || $redirect === "reservations") {
                        header("Location: ../customer/reservation.php");
                    } elseif ($redirect === "checkout") {
                        header("Location: ../customer/checkout.php");
                    } else {
                        header("Location: ../customer/dashboard.php");
                    }
                }
                exit;
            }
        } else {
            $error = "Invalid email or password.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In - Bella Vista Dining</title>
    
    <!-- Google Fonts -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,600;1,400&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
    
    <!-- Bootstrap 5 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="<?= $base ?>/assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: 1 ?>">
    <script src="<?= $base ?>/assets/js/script.js?v=<?= @filemtime(__DIR__ . '/../assets/js/script.js') ?: 1 ?>" defer></script>
    
    <style>
        body {
            background: radial-gradient(ellipse at 50% 0%, rgba(194,166,107,.20), transparent 48%), linear-gradient(135deg, #F9F7F2 0%, #EEE9DE 100%);
            height: 100vh;
            height: 100dvh;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: clamp(12px, 2.5vh, 24px) 16px;
        }
        body > .container { width: 100%; padding: 0 !important; }
        .auth-card {
            background: #FFFFFF;
            border-radius: var(--radius-lg);
            border: 1px solid rgba(230,220,184,.55);
            box-shadow: 0 24px 70px rgba(0,0,0,.3);
            max-width: 420px;
            width: 100%;
            overflow: hidden;
        }
        .auth-header {
            background: linear-gradient(145deg, var(--primary-dark), #26342b);
            color: #FFFFFF;
            padding: 24px 24px 20px;
            text-align: center;
            position: relative;
        }
        .auth-header::after { content: ""; display: block; width: 44px; height: 2px; background: var(--gold); margin: 14px auto 0; border-radius: 2px; }
        .auth-header .bella-brand-logo { stroke: var(--tan-accent); }
        .auth-card > .p-4 { padding: 2rem !important; }
        .auth-card h3 { color: var(--text-dark); }
        .auth-card .form-label { display: block; margin-bottom: 6px; color: var(--text-dark) !important; }
        .auth-card .form-control-bella { background: #F7F5F0; border: 1px solid #E7E0D4; border-radius: 10px; }
        .auth-card .form-control-bella:focus { background: #fff; border-color: var(--primary); }
        .auth-card .btn-bella-primary { box-shadow: 0 6px 16px rgba(55,70,60,.18); }
        .auth-card .border-top { border-color: #EAE5DC !important; }
        .auth-card > .p-4 { padding: 1.25rem !important; }
        .auth-card .mb-4 { margin-bottom: 1rem !important; }
        .auth-card .mb-3 { margin-bottom: .75rem !important; }
        .auth-card .form-control-bella { min-height: 42px; }
        .auth-card .btn { padding-block: .65rem !important; }
        @media (max-height: 700px) {
            .auth-header { padding-block: 12px; }
            .auth-header::after { margin-top: 8px; }
            .auth-card > .p-4 { padding: .9rem 1.25rem !important; }
            .auth-card p { margin-bottom: .75rem !important; }
            .auth-card .text-center.mt-4 { margin-top: .85rem !important; }
        }
        @media (max-height: 560px) {
            .auth-card { zoom: .82; }
        }
        @media (max-width: 575.98px) {
            body { padding: 12px; }
            .auth-card > .p-4 { padding: 1.4rem !important; }
        }
    </style>
</head>
<body>

<div class="container">
    <div class="auth-card mx-auto">
        <div class="auth-header">
            <svg class="bella-brand-logo mx-auto mb-2" style="width: 44px; height: 44px;" viewBox="0 0 100 100" stroke-width="3" stroke-linecap="round" stroke-linejoin="round">
                <circle cx="50" cy="22" r="8" fill="none" stroke="currentColor"/>
                <path d="M10 80 L35 42 L60 75 L80 50 L95 80 Z" fill="none" stroke="currentColor"/>
                <path d="M25 78 L50 48 L75 78" fill="none" stroke="currentColor"/>
            </svg>
            <h2 class="font-serif mb-1" style="font-size: 26px;">Bella Vista</h2>
            <small class="text-uppercase" style="letter-spacing: 2px; color: var(--tan-accent); font-size: 10px; font-weight: 700;">
                Dining Experience
            </small>
        </div>

        <div class="p-4 p-md-5">
            <h3 class="font-serif fs-4 text-center mb-1">Welcome Back</h3>
            <p class="text-muted small text-center mb-4">Please sign in to access your table and orders</p>

            <?php if ($error): ?>
                <div class="alert alert-danger small py-2">
                    <i class="bi bi-exclamation-triangle me-1"></i><?= e($error) ?>
                </div>
            <?php endif; ?>
            <?php if ($accountActionNotice): ?>
                <div class="alert alert-success small py-2"><i class="bi bi-check-circle me-1"></i><?= e($accountActionNotice) ?></div>
            <?php endif; ?>

            <form method="POST" action="login.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="redirect" value="<?= e($redirect) ?>">

                <div class="mb-3">
                    <label class="form-label small text-muted fw-semibold">Email address</label>
                    <input type="email" name="email" class="form-control form-control-bella" placeholder="name@email.com" required autofocus>
                </div>

                <div class="mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label class="form-label small text-muted fw-semibold mb-0">Password</label>
                    </div>
                    <div class="bella-pass-wrap">
                        <input type="password" id="loginPassword" name="password" class="form-control form-control-bella" placeholder="Enter your password" required>
                        <button type="button" class="bella-pass-toggle" data-password-toggle="#loginPassword" aria-label="Show password" aria-pressed="false">
                            <i class="bi bi-eye-slash" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <button type="submit" class="btn btn-bella-primary w-100 py-3 rounded-pill fw-bold">
                    Sign In &rarr;
                </button>
            </form>

            <div class="text-center mt-4 pt-2 border-top">
                <small class="text-muted">
                    Don't have an account? 
                    <a href="register.php<?= $redirect ? '?redirect=' . urlencode($redirect) : '' ?>" class="text-dark fw-bold text-decoration-none">Create an Account</a>
                </small>
                <div class="mt-2">
                    <a href="<?= $base ?>/index.php" class="text-muted small text-decoration-none">
                        &larr; Return to Home
                    </a>
                </div>
                <div class="mt-2">
                    <a href="<?= $base ?>/admin/login.php" class="text-muted small text-decoration-none">Admin Login</a>
                </div>
            </div>
        </div>
    </div>
</div>

</body>
</html>
