<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';

start_session();
// Sign-out is a POST with the CSRF token, so other sites cannot sign you out
if ($_SERVER['REQUEST_METHOD'] === 'POST' && csrf_valid($_POST['csrf_token'] ?? null)) {
    $user = current_user();
    if ($user) {
        audit(null, $user['id'], 'users', $user['id'], 'logout');
    }
    logout_user('signed_out');
    header('Location: login.php?signed_out=1');
    exit;
}
header('Location: dashboard.php');
exit;
