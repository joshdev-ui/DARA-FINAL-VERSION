<?php
// CLI helper to sweep expired pending orders, rental reservations, and appointments.
// Usage: php tools/expire_pending.php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/expiry.php';

$res = expire_stale_pending(null, true);
echo sprintf(
    "Expired pending sweep complete (hold=%dh): %d purchase order(s), %d rental reservation(s), %d appointment(s) cancelled.\n",
    PENDING_HOLD_HOURS,
    $res['orders'],
    $res['reservations'],
    $res['appointments']
);
