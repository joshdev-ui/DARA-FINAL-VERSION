<?php
// tools/test_email.php - sends one real email through the app's mailer to
// prove the Brevo key + sender are working. Also reports Brevo's exact
// response so problems (unverified sender, unapproved IP) are visible.
//
//   php tools/test_email.php <to-address> [optional message]
// Command line only: never reachable as a web page on servers that ignore .htaccess.
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/mailer.php';

$to = $argv[1] ?? '';
if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
    echo "Usage: php tools/test_email.php <to-address> [message]\n";
    exit(1);
}
$text = $argv[2] ?? ('Brevo test from DARA at ' . date('Y-m-d H:i') . '. If you can read this, email sending works.');

[$ok, $info] = send_email($to, 'DARA test recipient', 'DARA email test', '<p>' . htmlspecialchars($text) . '</p>', $text);

if ($ok) {
    echo "SENT - Brevo accepted the message. Check the inbox of $to (and its spam folder).\n";
    echo "Details: $info\n";
    exit(0);
}
echo "NOT SENT - $info\n";
if (str_contains($info, 'not configured')) {
    echo "Fix: paste your API key into BREVO_API_KEY in config.php.\n";
}
if (str_contains($info, 'unrecognised IP')) {
    echo "Fix: add this computer's IP address in Brevo (Profile > Security > Authorised IPs).\n";
}
if (str_contains($info, 'sender')) {
    echo "Fix: verify the sender address in Brevo (Senders & IP).\n";
}
exit(1);
