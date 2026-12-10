
<?php

require_once "../config/database.php";
require_once "../includes/functions.php";

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit("Method not allowed.");
}

verifyCsrfToken();

if (($_SESSION["role"] ?? "") === "staff" && !empty($_SESSION["user_id"])) {
    ensureUniqueFeaturesSchema($pdo);
    $pdo->prepare("UPDATE users SET staff_on_duty = 0, staff_on_duty_since = NULL WHERE user_id = ? AND role = 'staff'")
        ->execute([(int)$_SESSION["user_id"]]);
}

$_SESSION = [];

if (ini_get("session.use_cookies")) {

    $params = session_get_cookie_params();

    setcookie(
        session_name(),
        "",
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );

}

session_destroy();

header("Location: login.php");
exit;

?>
