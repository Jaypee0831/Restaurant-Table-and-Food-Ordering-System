<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

$base = "/Restaurant%20Management%20%26%20Table%20Reservation";

$redirect = $_GET["redirect"] ?? $_POST["redirect"] ?? "";
$msg = $_GET["msg"] ?? "";

if (isLoggedIn()) {
    if ($_SESSION["role"] === "admin") {
        header("Location: $base/admin/dashboard.php");
    } elseif ($_SESSION["role"] === "staff") {
        header("Location: $base/staff/dashboard.php");
    } elseif ($redirect === "menu") {
        header("Location: $base/customer/menu.php");
    } elseif ($redirect === "reservation" || $redirect === "reservations") {
        header("Location: $base/customer/reservation.php");
    } elseif ($redirect === "checkout") {
        header("Location: $base/customer/checkout.php");
    } else {
        header("Location: $base/customer/dashboard.php");
    }
    exit;
}

$error = "";
$success = "";
$firstName = "";
$lastName = "";
$middleInitial = "";
$suffix = "";
$email = "";
$phone = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    verifyCsrfToken();

    $firstName = trim($_POST["first_name"] ?? "");
    $lastName = trim($_POST["last_name"] ?? "");
    $middleInitial = trim($_POST["middle_initial"] ?? "");
    $suffix = trim($_POST["suffix"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $phone = trim($_POST["phone"] ?? "");
    $password = $_POST["password"] ?? "";
    $confirm = $_POST["confirm_password"] ?? "";

    $miClean = rtrim($middleInitial, ". ");
    $miFormatted = $miClean !== "" ? $miClean . "." : "";
    $name = implode(" ", array_filter([$firstName, $miFormatted, $lastName, $suffix], fn($part) => $part !== ""));

    if ($firstName === "" || $lastName === "" || $email === "" || $password === "" || $confirm === "") {
        $error = "Please complete all required fields.";
    } elseif (nameContainsNumbers($firstName) || nameContainsNumbers($lastName) || nameContainsNumbers($middleInitial) || nameContainsNumbers($suffix)) {
        $error = "Names cannot contain numbers.";
    } elseif (!isValidMobileNumber($phone)) {
        $error = "Enter an 11-digit mobile number using numbers only, or leave it blank.";
    } elseif (mb_strlen($name) > 100) {
        $error = "Combined name must be 100 characters or fewer.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Please enter a valid email address.";
    } elseif (!isStrongPassword($password)) {
        $error = "Password must be at least 8 characters and include an uppercase letter, a number, and a special character.";
    } elseif ($password !== $confirm) {
        $error = "Passwords do not match.";
    } else {
        try {
            $check = $pdo->prepare("SELECT user_id FROM users WHERE email = ?");
            $check->execute([$email]);

            if ($check->fetch()) {
                $error = "That email is already registered.";
            } else {
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("
                    INSERT INTO users (full_name, email, password, phone, role)
                    VALUES (?, ?, ?, ?, 'customer')
                ");
                $stmt->execute([$name, $email, $hashedPassword, $phone]);
                $newUserId = $pdo->lastInsertId();

                // Automatically log the new user in
                session_regenerate_id(true);
                $_SESSION["user_id"] = $newUserId;
                $_SESSION["full_name"] = $name;
                $_SESSION["email"] = $email;
                $_SESSION["role"] = "customer";
                unset($_SESSION["csrf_token"]);

                if ($redirect === "menu") {
                    header("Location: ../customer/menu.php");
                } elseif ($redirect === "reservation" || $redirect === "reservations") {
                    header("Location: ../customer/reservation.php");
                } elseif ($redirect === "checkout") {
                    header("Location: ../customer/checkout.php");
                } else {
                    header("Location: ../customer/dashboard.php");
                }
                exit;
            }
        } catch (PDOException $e) {
            $error = "Something went wrong. Please try again.";
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Create Account - Bella Vista Dining</title>
    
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
            background: linear-gradient(135deg, #2D3D33 0%, #1e2922 100%);
            height: 100vh;
            height: 100dvh;
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 12px;
        }
        body > .container { width: 100%; padding: 0 !important; }
        .auth-card {
            background: #FFFFFF;
            border-radius: var(--radius-lg);
            box-shadow: 0 15px 40px rgba(0,0,0,0.3);
            max-width: 600px;
            width: 100%;
            overflow: hidden;
        }
        .auth-header {
            background-color: var(--primary-dark);
            color: #FFFFFF;
            padding: 14px 24px 12px;
            text-align: center;
        }
        .auth-header .bella-brand-logo { width: 34px !important; height: 34px !important; margin-bottom: .25rem !important; }
        .auth-card > .p-4 { padding: 1.1rem 1.5rem !important; }
        .auth-card .mb-3 { margin-bottom: .55rem !important; }
        .auth-card .mb-4 { margin-bottom: .7rem !important; }
        .auth-card .form-label { margin-bottom: .35rem; }
        .auth-card .form-control-bella { min-height: 38px; padding-block: .35rem; }
        .auth-card .btn { padding-block: .6rem !important; }
        @media (max-width: 575.98px) {
            .auth-card > .p-4 { padding: 1.1rem !important; }
            body { padding: 8px; }
        }
        @media (max-height: 650px) {
            .auth-card { zoom: .86; }
            .auth-header { padding-block: 8px; }
            .auth-header .bella-brand-logo { display: none; }
            .auth-card > .p-4 { padding-block: .75rem !important; }
            .auth-card .mb-3 { margin-bottom: .35rem !important; }
            .auth-card .mb-4 { margin-bottom: .45rem !important; }
        }
        @media (max-height: 520px) {
            .auth-card { zoom: .72; }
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
            <?php if ($msg === "account_required"): ?>
                <div class="alert alert-warning small py-2 d-flex align-items-center mb-3" style="border-radius: 8px;">
                    <i class="bi bi-shield-lock-fill me-2 fs-5"></i>
                    <div>
                        <strong>Account Required:</strong> Please create an account or sign in to browse our menu, reserve tables, and place orders.
                    </div>
                </div>
            <?php endif; ?>

            <h3 class="font-serif fs-4 text-center mb-1">Create an Account</h3>
            <p class="text-muted small text-center mb-4">Join us to book tables, save orders, and explore our menu</p>

            <?php if ($error): ?>
                <div class="alert alert-danger small py-2">
                    <i class="bi bi-exclamation-triangle me-1"></i><?= e($error) ?>
                </div>
            <?php endif; ?>

            <form method="POST" action="register.php">
                <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
                <input type="hidden" name="redirect" value="<?= e($redirect) ?>">

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label for="regFirstName" class="form-label small text-muted fw-semibold">First name <span class="text-danger">*</span></label>
                        <input type="text" id="regFirstName" name="first_name" class="form-control form-control-bella" placeholder="Maria" maxlength="40" value="<?= e($firstName) ?>" required>
                    </div>
                    <div class="col-6">
                        <label for="regLastName" class="form-label small text-muted fw-semibold">Last name <span class="text-danger">*</span></label>
                        <input type="text" id="regLastName" name="last_name" class="form-control form-control-bella" placeholder="Santos" maxlength="40" value="<?= e($lastName) ?>" required>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label for="regMiddleInitial" class="form-label small text-muted fw-semibold">Middle initial <span class="fw-normal">(optional)</span></label>
                        <input type="text" id="regMiddleInitial" name="middle_initial" class="form-control form-control-bella" placeholder="e.g. A" maxlength="5" value="<?= e($middleInitial) ?>">
                    </div>
                    <div class="col-6">
                        <label for="regSuffix" class="form-label small text-muted fw-semibold">Suffix <span class="fw-normal">(optional)</span></label>
                        <input type="text" id="regSuffix" name="suffix" class="form-control form-control-bella" placeholder="e.g. Jr., III" maxlength="15" value="<?= e($suffix) ?>">
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small text-muted fw-semibold">Email address</label>
                        <input type="email" name="email" class="form-control form-control-bella" placeholder="maria@email.com" value="<?= e($email) ?>" required>
                    </div>
                    <div class="col-6">
                        <label class="form-label small text-muted fw-semibold">Phone number</label>
                        <input type="text" name="phone" class="form-control form-control-bella" placeholder="09171234567" value="<?= e($phone) ?>">
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label small text-muted fw-semibold">Password</label>
                        <div class="bella-pass-wrap">
                            <input type="password" id="regPassword" name="password" class="form-control form-control-bella" minlength="8" pattern="(?=.*[A-Z])(?=.*[0-9])(?=.*[^A-Za-z0-9\s]).{8,}" title="At least 8 characters, including an uppercase letter, a number, and a special character." required>
                            <button type="button" class="bella-pass-toggle" data-password-toggle="#regPassword" aria-label="Show password" aria-pressed="false">
                                <i class="bi bi-eye-slash" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>
                    <div class="col-6">
                        <label class="form-label small text-muted fw-semibold">Confirm password</label>
                        <div class="bella-pass-wrap">
                            <input type="password" id="regConfirm" name="confirm_password" class="form-control form-control-bella" minlength="8" pattern="(?=.*[A-Z])(?=.*[0-9])(?=.*[^A-Za-z0-9\s]).{8,}" title="Use the same password requirements as above." required>
                            <button type="button" class="bella-pass-toggle" data-password-toggle="#regConfirm" aria-label="Show password" aria-pressed="false">
                                <i class="bi bi-eye-slash" aria-hidden="true"></i>
                            </button>
                        </div>
                        <small id="regPassMatchHint" class="d-block mt-1" style="font-size: 11.5px;"></small>
                    </div>
                </div>
                <small class="d-block text-muted mb-3">Use at least 8 characters, including an uppercase letter, a number, and a special character.</small>

                <button type="submit" class="btn btn-bella-primary w-100 py-3 rounded-pill fw-bold">
                    Create Account &rarr;
                </button>
            </form>

            <div class="text-center mt-4 pt-2 border-top">
                <small class="text-muted">
                    Already have an account? 
                    <a href="login.php<?= $redirect ? '?redirect=' . urlencode($redirect) : '' ?>" class="text-dark fw-bold text-decoration-none">Sign In</a>
                </small>
                <div class="mt-2">
                    <a href="<?= $base ?>/index.php" class="text-muted small text-decoration-none">
                        &larr; Return to Home
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const pass = document.getElementById('regPassword');
    const confirm = document.getElementById('regConfirm');
    const hint = document.getElementById('regPassMatchHint');
    if (!pass || !confirm || !hint) return;

    const updateMatch = () => {
        if (!confirm.value) {
            hint.textContent = '';
            confirm.setCustomValidity('');
            return;
        }
        if (pass.value === confirm.value) {
            hint.textContent = 'Passwords match.';
            hint.className = 'd-block mt-1 text-success';
            confirm.setCustomValidity('');
        } else {
            hint.textContent = 'Passwords do not match.';
            hint.className = 'd-block mt-1 text-danger';
            confirm.setCustomValidity('Passwords do not match.');
        }
    };
    pass.addEventListener('input', updateMatch);
    confirm.addEventListener('input', updateMatch);
});
</script>
</body>
</html>
