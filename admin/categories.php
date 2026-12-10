<?php
require_once "../config/database.php";
require_once "../includes/functions.php";

requireRole("admin");

// Keep old bookmarks working while category management now lives on Menu Management.
header("Location: menu.php#categories", true, 303);
exit;
