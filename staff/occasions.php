<?php
require_once "../includes/functions.php";
requireRole("staff");

// Occasions page - Staff can view special occasion reservations
$base = "/Restaurant%20Management%20%26%20Table%20Reservation";
header("Location: {$base}/staff/dashboard.php");
exit;
