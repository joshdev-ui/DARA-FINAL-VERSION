<?php
// PayMongo webhook - the production confirmation path.
// Create it in the PayMongo dashboard pointing at this URL, then paste the
// webhook's signing secret (whsec_...) into config.php. The endpoint refuses
// unsigned or tampered calls (HMAC-SHA256 over "{t}.{body}").
//
// Handles: checkout_session.payment.paid
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/db.php';
require_once __DIR__ . '/lib/helpers.php';
require_once __DIR__ . '/lib/paymongo.php';
require_once __DIR__ . '/lib/notify.php';

http_response_code(200); // answer fast; PayMongo retries non-200s

$raw = file_get_contents('php://input');
$sig = $_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? '';

if (PAYMONGO_WEBHOOK_SECRET === '') {
    exit('webhook secret not configured');
}
// header format: "t=<unix_ts>,te=<test signature>,li=<live signature>"
if (!paymongo_signature_valid($sig, $raw)) {
    security_log('webhook_bad_signature');
    exit('bad signature');
}

$event = json_decode($raw, true);
$type = $event['data']['attributes']['type'] ?? '';
if ($type !== 'checkout_session.payment.paid') {
    exit('ignored ' . $type);
}
// The event body may omit the payments list - re-fetch the session with
// payments expanded so the charge id is available for the receipt.
$sessionId = $event['data']['attributes']['data']['id'] ?? '';
if ($sessionId === '') {
    exit('no session id');
}
$session = paymongo_get_checkout($sessionId);
if (!$session || !paymongo_session_is_paid($session)) {
    exit('session not confirmed paid');
}

$stmt = db()->prepare(
    "SELECT id FROM payments WHERE gateway = 'paymongo' AND status = 'pending' AND gateway_intent_id = :s"
);
$stmt->execute(['s' => $sessionId]);
$paymentRow = $stmt->fetchColumn();
if (!$paymentRow) {
    exit('no pending payment for ' . $sessionId); // unknown or already handled
}
paymongo_finalize_pending($paymentRow, $session);
security_log('payment_webhook', 'payment_id=' . $paymentRow);
exit('paid & finalized');
