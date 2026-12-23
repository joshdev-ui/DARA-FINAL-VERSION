<?php
// The customer comes back here from the PayMongo checkout (success_url).
// The webhook is the *authoritative* confirmation, but this page also
// re-checks the session directly - so a local demo (no public webhook URL)
// still records the payment the moment the customer returns.
//
// Recording the payment must NOT depend on the customer's login: the return
// trip can land on a different host (localhost vs 127.0.0.1) or an expired
// session. The session id in the URL is unguessable and is itself proof that
// this browser completed the checkout, so we finalize on it alone.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/paymongo.php';
require_once __DIR__ . '/../lib/notify.php';

$orderId = $_GET['order'] ?? '';
$sessionId = $_GET['session'] ?? '';
if ($sessionId === '') {
    flash_set('error', 'Missing payment reference.');
    redirect('/customer/orders.php');
}

$session = paymongo_get_checkout($sessionId);
if (!$session) {
    flash_set('error', 'Could not verify the payment with PayMongo. If you already paid, our staff can confirm it shortly.');
    redirect('/customer/orders.php');
}

$find = db()->prepare(
    "SELECT id, transaction_id, status FROM payments WHERE gateway = 'paymongo' AND gateway_intent_id = :s"
);
$find->execute(['s' => $sessionId]);
$payment = $find->fetch();

if (!$payment) {
    flash_set('error', 'We could not match this payment to an order. Please contact us with reference ' . substr($sessionId, 0, 12) . '.');
    redirect('/customer/orders.php');
}

if ($payment['status'] !== 'pending') {
    flash_set('ok', 'Payment already recorded. Thank you!');
} elseif (paymongo_session_is_paid($session)) {
    paymongo_finalize_pending($payment['id'], $session);
    flash_set('ok', 'GCash payment received - thank you!');
} else {
    flash_set('error', 'The payment is not confirmed yet. If you completed it in GCash, give us a moment - the confirmation lands automatically.');
}

// Send the customer back to their orders; if they are not logged in on this
// host, the login page returns them there afterwards.
if (!current_user()) {
    $_SESSION['after_login'] = '/customer/orders.php';
    redirect('/login.php');
}
redirect('/customer/orders.php');
