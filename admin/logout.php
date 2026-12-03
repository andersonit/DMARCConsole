<?php
/**
 * Admin Logout
 */

require_once __DIR__ . '/inc/bootstrap.php';

// Perform logout
adminLogout();

// Redirect to login page
header('Location: /login.php');
exit();
