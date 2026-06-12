<?php
/**
 * modules/auth/logout.php
 * --------------------------
 * Destroys the session and redirects to login page.
 */
require_once __DIR__ . '/../../includes/functions.php';
startSession();

$_SESSION = [];
session_destroy();

header("Location: ../../index.php");
exit;
