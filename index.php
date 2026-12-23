<?php
declare(strict_types=1);
require_once __DIR__ . '/includes/auth.php';

$user = require_login();
ensure_permissions();
header('Location: ' . home_page());
exit;
