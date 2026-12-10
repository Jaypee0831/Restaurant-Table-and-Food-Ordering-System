
<?php

require_once "../config/database.php";
require_once "../includes/functions.php";

if (isLoggedIn()) {
    header("Location: /Restaurant Management System/");
    exit;
}

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    verifyCsrfToken();

    $email = trim($_POST["email"] ?? "");
    $password = $_POST["password"] ?? "";

    if ($email === "" || $password === "") {

        $error = "Please enter your email and password.";

    } else {

        $stmt = $pdo->prepare(
            "SELECT user_id, full_name, email, password,
                    role, account_status
             FROM users
             WHERE email = ?
             LIMIT 1"
        );

        $stmt->execute([$email]);

        $user = $stmt->fetch();

        if (
            $user &&
            password_verify($password, $user["password"])
        ) {

            if ($user["account_status"] !== "active") {

                $error = "Your account is inactive. Please contact the administrator.";

            } else {

                session_regenerate_id(true);

                $_SESSION["user_id"] = $user["user_id"];
                $_SESSION["full_name"] = $user["full_name"];
                $_SESSION["email"] = $user["email"];
                $_SESSION["role"] = $user["role"];

                unset($_SESSION["csrf_token"]);

                if ($user["role"] === "admin") {

                    header("Location: ../admin/dashboard.php");

                } elseif ($user["role"] === "staff") {

                    header("Location: ../staff/dashboard.php");

                } else {

                    header("Location: ../customer/dashboard.php");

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

    <title>Restaurant Login</title>

    <link rel="stylesheet"
    href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css">

</head>

<body class="bg-light">

<div class="container mt-5">

    <div class="card shadow mx-auto" style="max-width: 400px;">

        <div class="card-body p-4">

            <h3 class="text-center mb-4">
                Restaurant Login
            </h3>

            <?php if ($error): ?>

                <div class="alert alert-danger">
                    <?= e($error) ?>
                </div>

            <?php endif; ?>

            <form method="POST">

                <input type="hidden"
                name="csrf_token"
                value="<?= e(csrfToken()) ?>">

                <div class="mb-3">

                    <label class="form-label">Email</label>

                    <input type="email"
                    name="email"
                    class="form-control"
                    maxlength="150"
                    required>

                </div>

                <div class="mb-3">

                    <label class="form-label">Password</label>

                    <input type="password"
                    name="password"
                    class="form-control"
                    required>

                </div>

                <button type="submit"
                class="btn btn-primary w-100">
                    Login
                </button>

            </form>

            <p class="text-center mt-3">

                Don't have an account?

                <a href="register.php">Register</a>

            </p>

        </div>

    </div>

</div>

</body>
</html>
