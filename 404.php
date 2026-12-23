<?php
// Shown by Apache for addresses that do not exist or are blocked (ErrorDocument in .htaccess), and linkable directly.
require_once __DIR__ . '/includes/auth.php';
start_session();
not_found();
