<?php
// PayMongo client (API v1) - checkout sessions for GCash/card payments.
// Uses BASIC auth with the SECRET key (server-side only; never exposed to browsers).
//
//   create_checkout_session($amountPeso, $description, $orderId, $returnUrl)
//       -> ['url' => checkout page, 'session_id' => cs_...]
//   get_checkout_session($sessionId) -> session array (status: pending|paid|expired)

function paymongo_configured(): bool
{
    return defined('PAYMONGO_SECRET_KEY') && PAYMONGO_SECRET_KEY !== '';
}

/**
 * True when a PayMongo-Signature header proves the call came from PayMongo.
 * Header: "t=<unix_ts>,te=<test signature>,li=<live signature>", where each
 * signature is HMAC-SHA256 of "<t>.<raw body>" keyed with the webhook secret.
 * A header older than 5 minutes is refused so a captured call cannot be replayed.
 */
function paymongo_signature_valid(string $header, string $raw, ?int $now = null): bool
{
    $t = $te = $li = '';
    foreach (explode(',', $header) as $part) {
        $kv = explode('=', trim($part), 2);
        $val = $kv[1] ?? '';
        if ($kv[0] === 't')  $t  = $val;
        if ($kv[0] === 'te') $te = $val;
        if ($kv[0] === 'li') $li = $val;
    }
    if ($t === '' || !ctype_digit($t) || ($te === '' && $li === '')) {
        return false;
    }
    if (abs(($now ?? time()) - (int) $t) > 300) {
        return false;
    }

    $expected = hash_hmac('sha256', $t . '.' . $raw, PAYMONGO_WEBHOOK_SECRET);
    return ($te !== '' && hash_equals($expected, $te))
        || ($li !== '' && hash_equals($expected, $li));
}

function paymongo_request(string $method, string $path, ?array $body = null): array
{
    if (!paymongo_configured()) {
        return [0, ['message' => 'PayMongo not configured (no PAYMONGO_SECRET_KEY)']];
    }
    $ch = curl_init('https://api.paymongo.com/v1' . $path);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_HTTPHEADER     => ['authorization: Basic ' . base64_encode(PAYMONGO_SECRET_KEY . ':'),
                                   'content-type: application/json'],
        CURLOPT_TIMEOUT        => 20,
    ];
    if ($body !== null) {
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    // note: curl_close() is a deprecated no-op since PHP 8 - not needed.
    if ($body === false) {
        return [0, ['message' => 'network error']];
    }
    $data = json_decode($body, true);
    return [$code, $data];
}

/** Creates a GCash checkout session for an order. Returns ['ok', 'url', 'session_id'] or ['ok'=false, 'error'].
 *  $origin is the full origin the customer is browsing on (e.g. http://localhost:8080). */
function paymongo_create_checkout(float $amountPeso, string $description, string $orderId, string $origin): array
{
    $centavos = (int) round($amountPeso * 100);
    $returnPath = '/customer/checkout_return.php';

    [$code, $data] = paymongo_request('POST', '/checkout_sessions', [
        'data' => [
            'attributes' => [
                'send_email_receipt' => true,
                'show_description'   => true,
                'show_line_items'    => true,
                'line_items'         => [[
                    'currency'    => 'PHP',
                    'amount'      => $centavos,
                    'name'        => mb_substr($description, 0, 120),
                    'description' => mb_substr($description, 0, 120),
                    'quantity'    => 1,
                ]],
                'payment_method_types' => ['gcash'],
                'success_url' => $origin . $returnPath . '?order=' . urlencode($orderId) . '&session={CHECKOUT_SESSION_ID}',
                'cancel_url'  => $origin . '/customer/orders.php',
                'metadata'    => ['order_id' => $orderId],
            ],
        ],
    ]);
    if ($code === 401 || $code === 403) {
        return ['ok' => false, 'error' => 'PayMongo rejected the API key (HTTP ' . $code . '). Check PAYMONGO_SECRET_KEY in config.php.'];
    }
    if ($code < 200 || $code >= 300) {
        $msg = $data['errors'][0]['detail'] ?? ($data['errors'][0]['code'] ?? "HTTP $code");
        return ['ok' => false, 'error' => $msg];
    }
    $attrs = $data['data']['attributes'] ?? [];
    return ['ok' => true,
            'url' => $attrs['checkout_url'] ?? '',
            'session_id' => $data['data']['id'] ?? ''];
}

/** Fetches a checkout session's current state. Payments MUST be expanded -
 *  without ?expand[]=payments PayMongo returns an empty list and a paid
 *  session looks unpaid. */
function paymongo_get_checkout(string $sessionId): ?array
{
    [$code, $data] = paymongo_request('GET', '/checkout_sessions/' . urlencode($sessionId) . '?expand[]=payments'
    );
    return $code >= 200 && $code < 300 ? ($data['data'] ?? null) : null;
}

/**
 * True when the session is paid. NOTE: a paid checkout session keeps
 * status 'active' - only its payments flip to 'paid' - so the session
 * status alone must never be trusted as "unpaid".
 */
function paymongo_session_is_paid(array $session): bool
{
    if (($session['attributes']['status'] ?? '') === 'paid') return true;
    foreach ($session['attributes']['payments'] ?? [] as $p) {
        $attrs = $p['data']['attributes'] ?? $p['attributes'] ?? [];
        if (($attrs['status'] ?? '') === 'paid') return true;
    }
    return false;
}

/**
 * Finalizes a pending PayMongo payment row after confirmation:
 * marks it succeeded with a receipt, updates the transaction balance,
 * completes pickup purchases that just became fully paid, and queues
 * the transaction_completed SMS. Idempotent: returns quietly if the row
 * is no longer pending (e.g. the webhook got here first).
 * Requires db() to be available (caller loads lib/db.php).
 */
function paymongo_finalize_pending(string $paymentRowId, array $session): void
{
    $db = db();
    $db->beginTransaction();
    try {
        $p = $db->prepare('SELECT * FROM payments WHERE id = :id FOR UPDATE');
        $p->execute(['id' => $paymentRowId]);
        $payment = $p->fetch();
        if (!$payment || $payment['status'] !== 'pending') {
            $db->rollBack(); // already finalized
            return;
        }
        $txn = $db->prepare('SELECT * FROM transactions WHERE id = :id FOR UPDATE');
        $txn->execute(['id' => $payment['transaction_id']]);
        $t = $txn->fetch();

        // PayMongo returns expanded payments FLAT: {id, type, attributes}.
        $chargeId = null;
        foreach ($session['attributes']['payments'] ?? [] as $pmt) {
            $pa = $pmt['data']['attributes'] ?? $pmt['attributes'] ?? [];
            if (($pa['status'] ?? '') === 'paid') {
                $chargeId = $pmt['data']['id'] ?? ($pmt['id'] ?? null);
                break;
            }
        }
        if ($chargeId === null) $chargeId = $session['id'] ?? null; // fall back to the session id

        $receipt = 'RCP-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
        $db->prepare(
            "UPDATE payments SET status = 'succeeded', gateway_charge_id = :c,
                    receipt_number = :r, paid_at = now(), updated_at = now()
              WHERE id = :id"
        )->execute(['c' => $chargeId, 'r' => $receipt, 'id' => $paymentRowId]);

        if ($t) {
            $owed     = round((float) $t['total_due'] + (float) $t['damage_penalty'], 2);
            $newPaid  = round((float) $t['amount_paid'] + (float) $payment['amount'], 2);
            $newBal   = max(0, round($owed - $newPaid, 2));
            $newStat  = $newPaid >= $owed - 0.005 ? 'paid' : 'partial';
            $db->prepare('UPDATE transactions SET amount_paid = :p, balance_due = :b, payment_status = :s, updated_at = now() WHERE id = :id')
               ->execute(['p' => number_format($newPaid, 2, '.', ''),
                          'b' => number_format($newBal, 2, '.', ''), 's' => $newStat, 'id' => $t['id']]);

            $cust = $db->prepare('SELECT customer_id, business, order_type, fulfillment_method, status FROM orders WHERE id = :o');
            $cust->execute(['o' => $t['order_id']]);
            $ord = $cust->fetch();
            if ($ord && $newStat === 'paid' && $ord['order_type'] === 'purchase'
                && $ord['fulfillment_method'] === 'pickup' && $ord['status'] === 'ready_for_pickup') {
                $db->prepare("UPDATE orders SET status = 'complete', updated_at = now() WHERE id = :o")
                   ->execute(['o' => $t['order_id']]);
            }
            $bizPrefix = ($ord['business'] ?? '') === 'rental' ? 'DARA - Aria Aeshia Rentals' : "DARA - Dahab's Upholstery";
            $smsMsg = $newStat === 'paid'
                ? sprintf('%s: Payment complete. Receipt %s. Thank you!', $bizPrefix, $receipt)
                : sprintf('%s: Payment of PHP %s received (Receipt %s). Remaining balance: PHP %s.',
                    $bizPrefix, number_format((float) $payment['amount'], 2), $receipt, number_format($newBal, 2));
            queue_notification(
                $ord['customer_id'], 'transaction_completed',
                $smsMsg,
                ['order_id' => $t['order_id'], 'transaction_id' => $t['id']]
            );
        }
        $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        throw $ex;
    }
}
