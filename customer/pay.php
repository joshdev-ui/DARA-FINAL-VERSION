<?php
// POST from customer/orders.php / customer/reservations.php - starts a PayMongo
// GCash checkout for the outstanding balance of one of the customer's own orders.
// amount_kind=down charges 50% of the balance (the paper's rental down payment).
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/paymongo.php';
require_once __DIR__ . '/../lib/expiry.php';
$u = require_role('customer');
expire_stale_pending();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('/customer/orders.php');
verify_csrf();
if (!rate_limit_check('pay:' . $u['id'], 10, 600)) {
    security_log('rate_limit_pay');
    flash_set('error', 'Too many payment attempts in a short time. Please wait a few minutes and try again.');
    redirect('/customer/orders.php');
}

$oid = $_POST['order_id'] ?? '';
if (!uuid_ok($oid)) { flash_set('error', 'Invalid order.'); redirect('/customer/orders.php'); }
$kind = ($_POST['amount_kind'] ?? '') === 'down' ? 'down' : 'full';

$stmt = db()->prepare(
    'SELECT o.id, o.status, t.balance_due, t.total_due, t.damage_penalty, t.id AS txn_id
       FROM orders o JOIN transactions t ON t.order_id = o.id
      WHERE o.id = :id AND o.customer_id = :cid'
);
$stmt->execute(['id' => $oid, 'cid' => $u['id']]);
$tx = $stmt->fetch();
if (!$tx) { flash_set('error', 'Order not found.'); redirect('/customer/orders.php'); }
if (in_array($tx['status'], ['cancelled', 'failed'], true)) {
    flash_set('error', 'This order is ' . $tx['status'] . ' and can no longer be paid.');
    redirect('/customer/orders.php');
}

$balance = round((float) $tx['balance_due'], 2);
if ($balance <= 0.005) { flash_set('ok', 'This order is already fully paid.'); redirect('/customer/orders.php'); }

// 50% down payment (the rental flow in Ch. 3) or the full remaining balance.
$amount = $kind === 'down' ? max(1.0, round($balance * 0.5, 2)) : $balance;
$paymentType = $amount >= $balance - 0.005 ? 'full' : 'down_payment';

// Expire stale pending PayMongo checkouts (> 55 min) or ones for a different amount
// (e.g. customer switched between 50% down payment and full balance), and reuse a fresh match.
$pend = db()->prepare(
    "SELECT id, amount, checkout_url, (created_at >= now() - interval '55 minutes') AS is_fresh
       FROM payments
      WHERE transaction_id = :t AND gateway = 'paymongo' AND status = 'pending'
      ORDER BY created_at DESC"
);
$pend->execute(['t' => $tx['txn_id']]);
$reuseUrl = null;
$expireIds = [];
foreach ($pend->fetchAll() as $pRow) {
    $sameAmount = abs((float) $pRow['amount'] - $amount) < 0.01;
    if ($reuseUrl === null && $pRow['is_fresh'] && $sameAmount && !empty($pRow['checkout_url'])) {
        $reuseUrl = $pRow['checkout_url'];
    } else {
        $expireIds[] = $pRow['id'];
    }
}
if ($expireIds) {
    $ph = implode(',', array_fill(0, count($expireIds), '?'));
    db()->prepare("UPDATE payments SET status = 'failed', updated_at = now() WHERE id IN ($ph) AND status = 'pending'")
        ->execute($expireIds);
}
if ($reuseUrl !== null) {
    header('Location: ' . $reuseUrl);
    exit;
}

// Build the payment return/cancel origin from the trusted APP_ORIGIN config.
// Only local dev hosts (localhost / 127.0.0.1) are accepted from HTTP_HOST when APP_ORIGIN is empty.
$configuredOrigin = (defined('APP_ORIGIN') && is_string(APP_ORIGIN)) ? rtrim(trim(APP_ORIGIN), '/') : '';
if ($configuredOrigin !== '') {
    $origin = $configuredOrigin;
} else {
    $rawHost = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost:8000');
    if (!preg_match('/^(localhost|127\.0\.0\.1)(:\d{1,5})?$/i', $rawHost)) {
        flash_set('error', 'Online payment is not configured for this host yet. Please contact the shop.');
        redirect('/customer/orders.php');
    }
    $isHttps = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $origin = ($isHttps ? 'https' : 'http') . '://' . $rawHost;
}
$itemDesc = 'DARA order ' . substr($oid, 0, 8) . ($paymentType === 'down_payment' ? ' down payment' : ' payment');
$result = paymongo_create_checkout($amount, $itemDesc, $oid, $origin);
if (!$result['ok']) {
    flash_set('error', 'Could not start the GCash payment: ' . $result['error']);
    redirect('/customer/orders.php');
}

// A pending payment row reserves the bill against this checkout (v8 design:
// gateway payments start 'pending' and are confirmed later).
db()->prepare(
    "INSERT INTO payments (transaction_id, payment_type, payment_method, amount, gateway,
                           gateway_intent_id, checkout_url, status)
     VALUES (:t, :k, 'gcash', :a, 'paymongo', :sess, :url, 'pending')"
)->execute([
    't' => $tx['txn_id'],
    'k' => $paymentType,
    'a' => number_format($amount, 2, '.', ''),
    'sess' => $result['session_id'],
    'url' => $result['url'],
]);

header('Location: ' . $result['url']);
exit;
