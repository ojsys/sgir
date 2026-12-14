<?php
/**
 * Ends a Super Administrator's "Sign in as" session and returns them to their own account.
 * (Starting one is done from Users & Access.)
 */
require_once __DIR__ . '/includes/bootstrap.php';

mat_session();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !mat_check_csrf() || !mat_impersonator()) {
    mat_redirect(MAT_URL . '/index.php');
}
mat_stop_impersonating();
mat_redirect(MAT_URL . '/admin/users.php');
