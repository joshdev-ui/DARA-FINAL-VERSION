<?php
// CSRF-protected POST logout - prevents third-party sites from force-logging out users via GET.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('/');
}
verify_csrf();
logout();
redirect('/login.php');
