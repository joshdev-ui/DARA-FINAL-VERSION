<?php
// Customers no longer have a separate dashboard; redirect directly to the storefront landing page.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
redirect('/');
