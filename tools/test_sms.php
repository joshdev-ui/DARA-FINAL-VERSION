<?php
// tools/test_sms.php - sends one real SMS through the app's Semaphore sender
// to prove the key (and sender name) work. Reports Semaphore's exact response.
//
//   php tools/test_sms.php <09XXXXXXXXX> [optional message]
// Command line only: never reachable as a web page on servers that ignore .htaccess.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';

// reuse the exact sending code the app uses (semaphore_send + sms_clean)
$src = file_get_contents(__DIR__ . '/send_notifications.php');
$funcs = substr($src, strpos($src, '// Keep messages GSM-safe'), strpos($src, '// ---- load the queue') - strpos($src, '// Keep messages GSM-safe'));
eval($funcs);

$to = $argv[1] ?? '';
if (!preg_match('/^0\d{10}$/', $to)) {
    echo "Usage: php tools/test_sms.php <09XXXXXXXXX> [message]\n";
    exit(1);
}
if (!defined('SEMAPHORE_API_KEY') || SEMAPHORE_API_KEY === '') {
    echo "NOT SENT - no SEMAPHORE_API_KEY in config.php.\n";
    exit(1);
}
$msg = $argv[2] ?? ('DARA: Test message at ' . date('H:i') . '. SMS sending works!');

[$ok, $info] = semaphore_send($to, $msg);
if ($ok) {
    echo "SENT - Semaphore accepted the message. Watch $to for: \"$msg\"\n";
    echo "Details: $info\n";
    exit(0);
}
echo "NOT SENT - $info\n";
if (str_contains($info, 'sender')) {
    echo "Note: the sender name '" . SEMAPHORE_SENDER_NAME . "' may not be approved yet.\n";
    echo "Quick fix: set SEMAPHORE_SENDER_NAME to '' in config.php and retest -\n";
    echo "messages will arrive from a system number instead of 'DARA'.\n";
}
if (str_contains($info, 'insufficient') || str_contains($info, 'credit')) {
    echo "Note: your Semaphore account is out of credits (free ones may be used up).\n";
}
exit(1);
