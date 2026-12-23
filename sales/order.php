<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../partials/staff_ui.php';
$me = require_role('sales_staff');

if (!uuid_ok($_GET['id'] ?? null)) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }
$oid = $_GET['id'];

// ---------- POST actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $db = db();

    // ---- RECORD PAYMENT (cash at the store; online gateways come later) ----
    if ($action === 'pay') {
        try {
            $amount = round((float) ($_POST['amount'] ?? 0), 2);
            $method = $_POST['method'] ?? 'cash';
            $kind   = $_POST['payment_type'] ?? 'full';
            $note   = trim($_POST['note'] ?? '');
            if (!in_array($method, ['cash', 'gcash', 'maya', 'card'], true)) $method = 'cash';
            if (!in_array($kind, ['full', 'down_payment', 'balance', 'penalty'], true)) $kind = 'full';
            if ($amount <= 0) throw new RuntimeException('Amount must be greater than zero.');

            $db->beginTransaction();
            $ordChk = $db->prepare('SELECT status FROM orders WHERE id = :o FOR UPDATE');
            $ordChk->execute(['o' => $oid]);
            $ordStatus = $ordChk->fetchColumn();
            if ($ordStatus === false) throw new RuntimeException('Order not found.');
            if (in_array($ordStatus, ['cancelled', 'failed'], true)) {
                throw new RuntimeException('Cannot record payment on a ' . $ordStatus . ' order.');
            }

            $t = $db->prepare('SELECT * FROM transactions WHERE order_id = :o FOR UPDATE');
            $t->execute(['o' => $oid]);
            $txn = $t->fetch();
            if (!$txn) throw new RuntimeException('Transaction not found for this order.');

            $owed = round((float) $txn['total_due'] + (float) $txn['damage_penalty'], 2);
            if ($amount > round((float) $txn['balance_due'], 2) + 0.004) {
                throw new RuntimeException('Only ' . html_entity_decode(money($txn['balance_due'])) . ' is left to pay.');
            }

            $receipt = receipt_number();
            $db->prepare(
                "INSERT INTO payments (transaction_id, payment_type, payment_method, amount, gateway, status, processed_by, receipt_number, note)
                 VALUES (:t, :k, :m, :a, 'none', 'succeeded', :me, :r, :n)"
            )->execute([
                't' => $txn['id'], 'k' => $kind, 'm' => $method,
                'a' => number_format($amount, 2, '.', ''), 'me' => $me['id'],
                'r' => $receipt, 'n' => $note !== '' ? $note : null,
            ]);

            $newPaid = round((float) $txn['amount_paid'] + $amount, 2);
            $newBal  = round($owed - $newPaid, 2);
            if ($newBal < 0) $newBal = 0.0;
            $newStatus = $newPaid >= $owed - 0.005 ? 'paid' : ($newPaid > 0 ? 'partial' : 'unpaid');

            $db->prepare('UPDATE transactions SET amount_paid = :p, balance_due = :b, payment_status = :s, updated_at = now() WHERE id = :id')
               ->execute([
                   'p' => number_format($newPaid, 2, '.', ''),
                   'b' => number_format($newBal, 2, '.', ''),
                   's' => $newStatus, 'id' => $txn['id'],
               ]);

            if ($newStatus === 'paid') {
                $cust = $db->prepare('SELECT customer_id, business, order_type, fulfillment_method, status FROM orders WHERE id = :o');
                $cust->execute(['o' => $oid]);
                $ord = $cust->fetch();
                // A pickup purchase is handed over when paid for - only once the
                // workshop has marked it ready for pickup (never while still in progress).
                if ($ord && $ord['order_type'] === 'purchase' && $ord['fulfillment_method'] === 'pickup'
                    && $ord['status'] === 'ready_for_pickup') {
                    $db->prepare("UPDATE orders SET status = 'complete', updated_at = now() WHERE id = :o")
                       ->execute(['o' => $oid]);
                }
                $bizPrefix = ($ord['business'] ?? '') === 'rental' ? 'DARA - Aria Aeshia Rentals' : "DARA - Dahab's Upholstery";
                queue_notification(
                    $ord['customer_id'], 'transaction_completed',
                    sprintf('%s: Payment complete. Receipt %s. Thank you!', $bizPrefix, $receipt),
                    ['order_id' => $oid, 'transaction_id' => $txn['id']]
                );
            }

            $db->commit();
            flash_set('ok', 'Payment saved. Receipt ' . $receipt . ($newStatus === 'paid' ? '. Fully paid.' : '.'));
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'Not saved. ' . user_error_message($ex, 'Please try again.'));
        }
        redirect('/sales/order.php?id=' . urlencode($oid));
    }

    // ---- PICKED UP: a finished and fully paid pickup order is closed ----
    if ($action === 'picked_up') {
        $upd = $db->prepare(
            "UPDATE orders SET status = 'complete', handled_by = COALESCE(handled_by, :me), updated_at = now()
              WHERE id = :o AND order_type = 'purchase' AND fulfillment_method = 'pickup' AND status = 'ready_for_pickup'
                AND EXISTS (SELECT 1 FROM transactions t WHERE t.order_id = orders.id AND t.balance_due <= 0.005)"
        );
        $upd->execute(['me' => $me['id'], 'o' => $oid]);
        if ($upd->rowCount()) {
            flash_set('ok', 'Order completed.');
        } else {
            flash_set('error', 'Only a ready and fully paid pickup order can be closed.');
        }
        redirect('/sales/order.php?id=' . urlencode($oid));
    }

    // ---- SCHEDULE DELIVERY (creates the trip, adds this order + its items) ----
    if ($action === 'deliver') {
        try {
            $name  = trim($_POST['recipient_name'] ?? '');
            $addr  = trim($_POST['address'] ?? '');
            $land  = trim($_POST['nearest_landmark'] ?? '');
            $cont  = trim($_POST['contact_number'] ?? '');
            $pers  = trim($_POST['contact_person'] ?? '');
            $date  = $_POST['scheduled_date'] ?? '';
            $staff = $_POST['delivered_by'] ?? '';
            $note  = trim($_POST['note'] ?? '');

            if ($name === '' || $addr === '') throw new RuntimeException('Recipient name and address are required.');
            if (!preg_match('/^0\d{10}$/', $cont)) throw new RuntimeException('Contact number must be 11 digits starting with 0.');
            if ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) throw new RuntimeException('Invalid schedule date.');
            if ($date !== '' && $date < date('Y-m-d')) throw new RuntimeException('Scheduled delivery date cannot be in the past.');
            if (!uuid_ok($staff)) throw new RuntimeException('Pick a delivery staff member.');
            $drv = $db->prepare("SELECT 1 FROM users WHERE id = :id AND role = 'delivery_staff' AND is_active = TRUE");
            $drv->execute(['id' => $staff]);
            if (!$drv->fetch()) throw new RuntimeException('Pick a delivery staff member.');

            $db->beginTransaction();
            $ordChk = $db->prepare('SELECT status, fulfillment_method FROM orders WHERE id = :o FOR UPDATE');
            $ordChk->execute(['o' => $oid]);
            $ordMeta = $ordChk->fetch();
            if (!$ordMeta) throw new RuntimeException('Order not found.');
            if (in_array($ordMeta['status'], ['cancelled', 'failed', 'complete', 'returned'], true)) {
                throw new RuntimeException('Cannot schedule delivery for a ' . $ordMeta['status'] . ' order.');
            }
            if ($ordMeta['fulfillment_method'] !== 'delivery') {
                throw new RuntimeException('This order is marked for store pickup, not delivery.');
            }
            $chk = $db->prepare(
                'SELECT dor.id AS do_id, dor.delivery_id, d.delivered_by
                   FROM delivery_orders dor
                   JOIN deliveries d ON d.id = dor.delivery_id
                  WHERE dor.order_id = :o
                  ORDER BY dor.created_at DESC LIMIT 1 FOR UPDATE'
            );
            $chk->execute(['o' => $oid]);
            $existingDel = $chk->fetch();

            if ($existingDel && !empty($existingDel['delivered_by'])) {
                throw new RuntimeException('This order already has an assigned delivery.');
            }

            if ($existingDel) {
                // Customer already initiated delivery details - update details and assign driver/date.
                $db->prepare(
                    'UPDATE deliveries
                        SET delivered_by = :s, scheduled_date = :d, status = :st, note = :n, updated_at = now()
                      WHERE id = :tid'
                )->execute([
                    's'   => $staff,
                    'd'   => $date !== '' ? $date : null,
                    'st'  => $date !== '' ? 'scheduled' : 'pending',
                    'n'   => $note !== '' ? $note : null,
                    'tid' => $existingDel['delivery_id'],
                ]);
                $db->prepare(
                    'UPDATE delivery_orders
                        SET recipient_name = :rn, address = :a, nearest_landmark = :l,
                            contact_number = :c, contact_person = :p, status = :st, updated_at = now()
                      WHERE id = :doid'
                )->execute([
                    'rn'   => mb_substr($name, 0, 50),
                    'a'    => $addr,
                    'l'    => $land !== '' ? mb_substr($land, 0, 100) : null,
                    'c'    => $cont,
                    'p'    => $pers !== '' ? mb_substr($pers, 0, 100) : null,
                    'st'   => $date !== '' ? 'scheduled' : 'pending',
                    'doid' => $existingDel['do_id'],
                ]);
            } else {
                $trip = $db->prepare(
                    "INSERT INTO deliveries (delivered_by, scheduled_date, status, note)
                     VALUES (:s, :d, :st, :n) RETURNING id"
                );
                $trip->execute([
                    's' => $staff,
                    'd' => $date !== '' ? $date : null,
                    'st' => $date !== '' ? 'scheduled' : 'pending',
                    'n' => $note !== '' ? $note : null,
                ]);
                $tripId = $trip->fetchColumn();

                $do = $db->prepare(
                    'INSERT INTO delivery_orders (delivery_id, order_id, recipient_name, address, nearest_landmark, contact_number, contact_person, status)
                     VALUES (:t, :o, :rn, :a, :l, :c, :p, :st) RETURNING id'
                );
                $do->execute([
                    't' => $tripId, 'o' => $oid,
                    'rn' => mb_substr($name, 0, 50), 'a' => $addr,
                    'l' => $land !== '' ? mb_substr($land, 0, 100) : null,
                    'c' => $cont, 'p' => $pers !== '' ? mb_substr($pers, 0, 100) : null,
                    'st' => $date !== '' ? 'scheduled' : 'pending',
                ]);
                $doId = $do->fetchColumn();

                $db->prepare(
                    'INSERT INTO delivery_items (delivery_order_id, order_item_id, quantity)
                     SELECT :d, oi.id, oi.quantity FROM order_items oi WHERE oi.order_id = :o'
                )->execute(['d' => $doId, 'o' => $oid]);
            }

            $db->commit();
            flash_set('ok', 'Delivery saved. The driver can see it now.');
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'Not saved. ' . user_error_message($ex, 'Please try again.'));
        }
        redirect('/sales/order.php?id=' . urlencode($oid));
    }

    flash_set('error', 'Unknown action.');
    redirect('/sales/order.php?id=' . urlencode($oid));
}

// ---------- GET ----------
$stmt = db()->prepare(
    'SELECT o.*, c.first_name, c.last_name, c.phone,
            (SELECT r.id FROM reservations r WHERE r.id = o.reservation_id) AS reservation_id
       FROM orders o JOIN users c ON c.id = o.customer_id WHERE o.id = :id'
);
$stmt->execute(['id' => $oid]);
$o = $stmt->fetch();
if (!$o) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }

$items = db()->prepare(
    'SELECT oi.*, i.name FROM order_items oi JOIN items i ON i.id = oi.item_id WHERE oi.order_id = :o'
);
$items->execute(['o' => $oid]);
$items = $items->fetchAll();

$txn = db()->prepare('SELECT * FROM transactions WHERE order_id = :o');
$txn->execute(['o' => $oid]);
$txn = $txn->fetch();

$pays = db()->prepare(
    'SELECT p.*, u.first_name, u.last_name FROM payments p
      LEFT JOIN users u ON u.id = p.processed_by
     WHERE p.transaction_id = :t ORDER BY p.paid_at DESC'
);
$pays->execute(['t' => $txn['id'] ?? null]);
$pays = $pays->fetchAll();

$delStmt = db()->prepare(
    'SELECT dor.*, d.delivered_by, d.scheduled_date, d.status AS trip_status, d.note AS trip_note,
            u.first_name AS d_first, u.last_name AS d_last
       FROM delivery_orders dor
       JOIN deliveries d ON d.id = dor.delivery_id
       LEFT JOIN users u ON u.id = d.delivered_by
      WHERE dor.order_id = :o
      ORDER BY dor.created_at DESC
      LIMIT 1'
);
$delStmt->execute(['o' => $oid]);
$delivery = $delStmt->fetch() ?: null;
$deliveryAssigned = $delivery && !empty($delivery['delivered_by']);

$staff = db()->query(
    "SELECT id, first_name, last_name FROM users WHERE role = 'delivery_staff' AND is_active = TRUE ORDER BY first_name"
)->fetchAll();

$name = trim($o['first_name'] . ' ' . $o['last_name']);
$closed = in_array($o['status'], ['cancelled', 'failed', 'complete', 'returned'], true);
$isDelivery = $o['fulfillment_method'] === 'delivery';
$due = $txn && !in_array($o['status'], ['cancelled', 'failed'], true) ? (float) $txn['balance_due'] : 0.0;
$canPay = $txn && $due > 0.005 && !in_array($o['status'], ['cancelled', 'failed'], true);
$canPlanDelivery = $isDelivery && !$deliveryAssigned && !$closed;
$canHandOver = $txn && $due <= 0.005 && (float) $txn['balance_due'] <= 0.005 && $o['status'] === 'ready_for_pickup' && $o['order_type'] === 'purchase' && !$isDelivery;
$payWord = static fn(string $m): string => strtolower($m) === 'gcash' ? 'GCash' : label($m);

$title = 'Order';
require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <a class="back-link" href="<?= url('/sales/orders.php') ?>"><?= icon_arrow_right(18) ?><span>Orders</span></a>
    <div class="page-top">
        <h1><?= e($name) ?></h1>
        <div class="page-actions">
            <?= staff_state($o['status']) ?>
            <?php if ($o['reservation_id']): ?><a class="text-link" href="<?= url('/sales/reservation.php?id=' . urlencode($o['reservation_id'])) ?>">Reservation</a><?php endif; ?>
        </div>
    </div>

    <dl class="facts facts-row">
        <div><?= icon_shopping_bag(22) ?><dt>Order</dt><dd><?= staff_code($oid) ?></dd></div>
        <div><?= icon_calendar_days(22) ?><dt>Date</dt><dd><?= date('M j, Y', strtotime($o['created_at'])) ?></dd></div>
        <div><?= icon_store(22) ?><dt>Shop</dt><dd><?= $o['business'] === 'rental' ? 'Rentals' : 'Upholstery' ?></dd></div>
        <div><?= $isDelivery ? icon_truck(22) : icon_package(22) ?><dt>Handoff</dt><dd><?= $isDelivery ? 'Delivery' : 'Pickup' ?></dd></div>
        <?php if ($o['phone']): ?><div><?= icon_phone(22) ?><dt>Phone</dt><dd><a href="tel:<?= e($o['phone']) ?>"><?= e($o['phone']) ?></a></dd></div><?php endif; ?>
    </dl>

    <?php if ($txn): ?>
    <section class="dash-figures figures-auto" aria-label="Bill">
        <div><?= icon_wallet(24) ?><strong><?= money((float) $txn['total_due'] + (float) $txn['damage_penalty']) ?></strong><span><?= (float) $txn['damage_penalty'] > 0 ? 'Total, with ' . money($txn['damage_penalty']) . ' charge' : 'Total' ?></span></div>
        <div><?= icon_check(24) ?><strong><?= money($txn['amount_paid']) ?></strong><span>Paid</span></div>
        <div><?= icon_alert_circle(24) ?><strong<?= $due > 0.005 ? ' class="is-bad"' : '' ?>><?= money($due) ?></strong><span>Unpaid</span></div>
    </section>
    <?php endif; ?>
    <?php if (!empty($o['failure_reason'])): ?><p class="low-note"><?= staff_state('failed', 'Failed: ' . $o['failure_reason']) ?></p><?php endif; ?>

    <div class="with-side">
        <div>
            <section class="report-part">
                <h2><?= icon_package(22) ?>Items</h2>
                <table class="plain-table num-table" data-no-paginate>
                    <thead><tr><th>Item</th><th class="num">Pieces</th><th class="num">Price</th><th class="num">Total</th></tr></thead>
                    <tbody>
                    <?php foreach ($items as $i): ?>
                        <tr><td><b><?= e($i['name']) ?></b></td><td class="num"><?= number_format((int) $i['quantity']) ?></td><td class="num"><?= money($i['unit_price']) ?></td><td class="num"><b><?= money($i['subtotal']) ?></b></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>

            <?php if ($delivery && !$canPlanDelivery): ?>
            <section class="report-part">
                <h2><?= icon_truck(22) ?>Delivery</h2>
                <?php if (!empty($delivery['failure_reason'])): ?><p><?= staff_state('failed', 'Failed: ' . $delivery['failure_reason']) ?></p><?php endif; ?>
                <dl class="facts">
                    <?php if ($deliveryAssigned): ?>
                        <div><?= icon_user_round(22) ?><dt>Driver</dt><dd><?= e(trim(($delivery['d_first'] ?? '') . ' ' . ($delivery['d_last'] ?? ''))) ?></dd></div>
                        <div><?= icon_calendar_days(22) ?><dt>When</dt><dd><?= !empty($delivery['scheduled_date']) ? date('D, M j, Y', strtotime($delivery['scheduled_date'])) : 'No date yet' ?>, <?= strtolower(label($delivery['trip_status'])) ?></dd></div>
                    <?php endif; ?>
                    <div><?= icon_phone(22) ?><dt>Recipient</dt><dd><?= e($delivery['recipient_name']) ?>, <?= e($delivery['contact_number']) ?></dd></div>
                    <div><?= icon_map_pin(22) ?><dt>Address</dt><dd><?= e($delivery['address']) ?><?= !empty($delivery['nearest_landmark']) ? '<small> Near ' . e($delivery['nearest_landmark']) . '</small>' : '' ?></dd></div>
                </dl>
            </section>
            <?php endif; ?>

            <section class="report-part">
                <h2><?= icon_wallet(22) ?>Payments</h2>
                <?php if (!$pays): ?><p class="page-empty">No payments yet.</p><?php else: ?>
                <table class="plain-table" data-no-paginate>
                    <thead><tr><th>Date</th><th>Paid by</th><th>Receipt</th><th>Taken by</th><th class="num">Amount</th></tr></thead>
                    <tbody>
                    <?php foreach ($pays as $p): ?>
                        <tr>
                            <td class="nowrap"><?= date('M j, Y', strtotime($p['paid_at'])) ?><small><?= date('g:i A', strtotime($p['paid_at'])) ?></small></td>
                            <td><?= $payWord($p['payment_method']) ?><small><?= match ($p['payment_type']) { 'full' => 'Full payment', 'down_payment' => 'Down payment', 'penalty' => 'Charge', default => 'Balance' } ?><?= $p['note'] ? ', ' . e($p['note']) : '' ?></small></td>
                            <td data-label="Receipt"><?= e($p['receipt_number'] ?: '-') ?><?php if ($p['status'] !== 'succeeded'): ?><small class="is-bad"><?= label($p['status']) ?></small><?php endif; ?></td>
                            <td data-label="Taken by"><?= e(trim(($p['first_name'] ?? 'Online') . ' ' . ($p['last_name'] ?? ''))) ?></td>
                            <td class="num" data-label="Amount"><b><?= money($p['amount']) ?></b></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php endif; ?>
            </section>
        </div>

        <?php if ($canPay || $canPlanDelivery || $canHandOver): ?>
        <aside>
            <?php if ($canHandOver): ?>
            <form method="post" class="plain-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="picked_up">
                <h2>Ready and paid</h2>
                <p>Click this when the customer has the items.</p>
                <button class="btn dash-solid" type="submit">Picked up</button>
            </form>
            <?php endif; ?>

            <?php if ($canPay): $hasPaid = (float) $txn['amount_paid'] > 0.005; ?>
            <form method="post" class="plain-form" id="payForm" data-due="<?= number_format($due, 2, '.', '') ?>" data-paid="<?= $hasPaid ? 1 : 0 ?>">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="pay">
                <h2>Add payment</h2>
                <label>Amount (₱)<input type="number" step="0.01" min="0.01" max="<?= number_format($due, 2, '.', '') ?>" name="amount" value="<?= number_format($due, 2, '.', '') ?>" required></label>
                <label>Paid by
                    <select name="method"><option value="cash">Cash</option><option value="gcash">GCash</option><option value="maya">Maya</option><option value="card">Card</option></select>
                </label>
                <label>For
                    <select name="payment_type">
                        <option value="full"<?= $hasPaid ? '' : ' selected' ?>>Full payment</option>
                        <option value="down_payment">Down payment</option>
                        <option value="balance"<?= $hasPaid ? ' selected' : '' ?>>Balance</option>
                        <option value="penalty">Damage or late charge</option>
                    </select>
                </label>
                <label>Note (optional)<input type="text" name="note"></label>
                <button class="btn dash-solid" type="submit">Save payment</button>
            </form>
            <?php endif; ?>

            <?php if ($canPlanDelivery): ?>
            <form method="post" class="plain-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="deliver">
                <h2><?= $delivery ? 'Choose a driver' : 'Plan the delivery' ?></h2>
                <?php if (!$staff): ?><p class="is-bad">There is no active delivery staff. Ask the admin to add one.</p><?php endif; ?>
                <label>Driver
                    <select name="delivered_by" required>
                        <?php foreach ($staff as $s): ?><option value="<?= e($s['id']) ?>"><?= e($s['first_name'] . ' ' . $s['last_name']) ?></option><?php endforeach; ?>
                    </select>
                </label>
                <label>Date<input type="date" name="scheduled_date" min="<?= date('Y-m-d') ?>" value="<?= e($delivery['scheduled_date'] ?? '') ?>"></label>
                <label>Recipient<input type="text" name="recipient_name" maxlength="50" required value="<?= e($delivery['recipient_name'] ?? $name) ?>"></label>
                <label>Contact number<input type="tel" name="contact_number" required pattern="0\d{10}" title="11 digits, starting with 0" value="<?= e($delivery['contact_number'] ?? ($o['phone'] ?? '')) ?>"></label>
                <label>Address<textarea name="address" required rows="2"><?= e($delivery['address'] ?? '') ?></textarea></label>
                <label>Landmark (optional)<input type="text" name="nearest_landmark" maxlength="100" value="<?= e($delivery['nearest_landmark'] ?? '') ?>"></label>
                <label>Other contact person (optional)<input type="text" name="contact_person" maxlength="100" value="<?= e($delivery['contact_person'] ?? '') ?>"></label>
                <label>Note for the driver (optional)<input type="text" name="note" value="<?= e($delivery['trip_note'] ?? '') ?>"></label>
                <button class="btn dash-solid" type="submit">Save delivery</button>
            </form>
            <?php endif; ?>
        </aside>
        <?php endif; ?>
    </div>
</div>
<script nonce="<?= csp_nonce() ?>">
// A smaller first payment is a down payment.
(function () {
    var form = document.getElementById('payForm');
    if (!form || form.dataset.paid === '1') return;
    form.amount.addEventListener('input', function () {
        if (form.payment_type.value === 'penalty') return;
        form.payment_type.value = parseFloat(form.amount.value) < parseFloat(form.dataset.due) ? 'down_payment' : 'full';
    });
})();
</script>
<?php require __DIR__ . '/../partials/foot.php'; ?>
