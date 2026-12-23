<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../partials/staff_ui.php';
$me = require_role('sales_staff');

if (!uuid_ok($_GET['id'] ?? null)) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }
$rid = $_GET['id'];

// ---------- POST actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $db = db();

    // ---- APPROVE: create the linked order + transaction, deduct stock ----
    if ($action === 'approve') {
        $fm = $_POST['fulfillment'] ?? '';
        if (!in_array($fm, ['pickup', 'delivery'], true)) {
            flash_set('error', 'Choose pickup or delivery.'); redirect('/sales/reservation.php?id=' . urlencode($rid));
        }
        try {
            $db->beginTransaction();

            $stmt = $db->prepare('SELECT * FROM reservations WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $rid]);
            $r = $stmt->fetch();
            if (!$r || $r['status'] !== 'pending') throw new RuntimeException('Only pending reservations can be approved.');

            $days = days_between($r['start_date'], $r['end_date']);
            $lines = $db->prepare(
                'SELECT ri.*, i.name FROM reservation_items ri
                  JOIN items i ON i.id = ri.item_id WHERE ri.reservation_id = :rid'
            );
            $lines->execute(['rid' => $rid]);
            $lines = $lines->fetchAll();

            // Deduct stock atomically (fails if another approval took the units first).
            foreach ($lines as $l) {
                $upd = $db->prepare(
                    'UPDATE items SET stock_quantity = stock_quantity - :q, updated_at = now()
                      WHERE id = :id AND stock_quantity >= :q2'
                );
                $upd->execute(['q' => $l['quantity'], 'id' => $l['item_id'], 'q2' => $l['quantity']]);
                if (!$upd->rowCount()) throw new RuntimeException('Not enough stock for "' . $l['name'] . '" anymore.');
                $db->prepare(
                    "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
                     VALUES (:i, :me, 'rental_out', :qc, :note)"
                )->execute([
                    'i' => $l['item_id'], 'me' => $me['id'],
                    'qc' => -$l['quantity'],
                    'note' => 'Reservation ' . substr($rid, 0, 8),
                ]);
            }

            // The order and its bill already exist (created when the customer
            // submitted the reservation) - approval just flips statuses and
            // records who handled it and how it will be fulfilled.
            $updOrder = $db->prepare(
                "UPDATE orders SET status = 'approved', fulfillment_method = :fm, handled_by = :me, updated_at = now()
                  WHERE reservation_id = :rid RETURNING id"
            );
            $updOrder->execute(['fm' => $fm, 'me' => $me['id'], 'rid' => $rid]);
            $orderId = $updOrder->fetchColumn();
            if (!$orderId) throw new RuntimeException('The linked order is missing for this reservation.');

            $db->prepare("UPDATE reservations SET status = 'approved', handled_by = :me, updated_at = now() WHERE id = :id")
               ->execute(['me' => $me['id'], 'id' => $rid]);

            $cust = $db->prepare('SELECT customer_id, total_cost FROM reservations WHERE id = :id');
            $cust->execute(['id' => $rid]);
            $resInfo = $cust->fetch();

            queue_notification(
                $resInfo['customer_id'], 'reservation_approved',
                sprintf('DARA - Aria Aeshia Rentals: Your rental reservation (%s to %s) is APPROVED. Total %s. Pay at the shop or online.',
                    $r['start_date'], $r['end_date'], number_format((float) $resInfo['total_cost'], 2)),
                ['reservation_id' => $rid, 'order_id' => $orderId]
            );

            $db->commit();
            security_log('reservation_approve', 'reservation ' . staff_code($rid));
            flash_set('ok', 'Reservation approved. You can record the payment here.');
            redirect('/sales/order.php?id=' . urlencode($orderId));
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'Not approved. ' . user_error_message($ex, 'Please try again.'));
            redirect('/sales/reservation.php?id=' . urlencode($rid));
        }
    }

    // ---- REJECT ----
    if ($action === 'reject') {
        $db->beginTransaction();
        try {
            $chk = $db->prepare(
                "SELECT r.customer_id, o.id AS order_id, COALESCE(t.amount_paid, 0) AS amount_paid
                   FROM reservations r
                   LEFT JOIN orders o ON o.reservation_id = r.id
                   LEFT JOIN transactions t ON t.order_id = o.id
                  WHERE r.id = :id AND r.status = 'pending'
                  FOR UPDATE OF r"
            );
            $chk->execute(['id' => $rid]);
            $resRow = $chk->fetch();
            if (!$resRow) {
                $db->rollBack();
                flash_set('error', 'Only pending reservations can be rejected.');
            } else {
                $db->prepare(
                    "UPDATE reservations SET status = 'cancelled', handled_by = :me, updated_at = now()
                      WHERE id = :id"
                )->execute(['me' => $me['id'], 'id' => $rid]);
                $db->prepare(
                    "UPDATE orders SET status = 'cancelled', updated_at = now() WHERE reservation_id = :rid AND status = 'pending'"
                )->execute(['rid' => $rid]);

                $paidAmt = (float) $resRow['amount_paid'];
                if ($paidAmt > 0.005) {
                    queue_notification(
                        $resRow['customer_id'], 'order_status_updated',
                        sprintf('DARA - Aria Aeshia Rentals: Your rental reservation could not be accommodated and was cancelled. Our staff will contact you to refund PHP %s.',
                            number_format($paidAmt, 2)),
                        ['reservation_id' => $rid, 'order_id' => $resRow['order_id']]
                    );
                }
                $db->commit();
                security_log('reservation_reject', 'reservation ' . staff_code($rid));
                flash_set($paidAmt > 0.005 ? 'keep' : 'ok', $paidAmt > 0.005
                    ? 'Reservation rejected. The customer already paid ' . html_entity_decode(money($paidAmt)) . ', so please refund it.'
                    : 'Reservation rejected.');
            }
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'Could not reject reservation: ' . user_error_message($ex, 'Please try again.'));
        }
        redirect('/sales/reservations.php');
    }

    // ---- COMPLETE: record returns/damage, restock good units, charge penalty ----
    if ($action === 'complete') {
        try {
            $db->beginTransaction();

            $stmt = $db->prepare('SELECT * FROM reservations WHERE id = :id FOR UPDATE');
            $stmt->execute(['id' => $rid]);
            $r = $stmt->fetch();
            if (!$r || $r['status'] !== 'approved') throw new RuntimeException('Only approved reservations can be completed.');

            $lines = $db->prepare(
                'SELECT ri.*, i.name FROM reservation_items ri
                  JOIN items i ON i.id = ri.item_id WHERE ri.reservation_id = :rid'
            );
            $lines->execute(['rid' => $rid]);
            $lines = $lines->fetchAll();

            $returned = $_POST['returned'] ?? [];
            $damaged  = $_POST['damaged'] ?? [];
            $note     = trim($_POST['note'] ?? '');
            $penalty  = round((float) ($_POST['penalty'] ?? 0), 2);
            if ($penalty < 0) throw new RuntimeException('Damage penalty cannot be negative.');

            foreach ($lines as $l) {
                $ret = (int) ($returned[$l['id']] ?? 0);
                $dmg = (int) ($damaged[$l['id']] ?? 0);
                if ($ret < 0 || $dmg < 0 || $ret + $dmg > (int) $l['quantity']) {
                    throw new RuntimeException('Returned + damaged cannot exceed quantity for "' . $l['name'] . '".');
                }
                $db->prepare('UPDATE reservation_items SET quantity_returned = :r, quantity_damaged = :d WHERE id = :id')
                   ->execute(['r' => $ret, 'd' => $dmg, 'id' => $l['id']]);
                if ($ret > 0) {
                    $db->prepare('UPDATE items SET stock_quantity = stock_quantity + :q, updated_at = now() WHERE id = :id')
                       ->execute(['q' => $ret, 'id' => $l['item_id']]);
                    $db->prepare(
                        "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
                         VALUES (:i, :me, 'return', :qc, :note)"
                    )->execute(['i' => $l['item_id'], 'me' => $me['id'], 'qc' => $ret, 'note' => 'Return, reservation ' . substr($rid, 0, 8)]);
                }
            }

            $db->prepare('UPDATE reservations SET status = :st, damage_notes = :dn, updated_at = now() WHERE id = :id')
               ->execute(['st' => 'completed', 'dn' => $note !== '' ? $note : null, 'id' => $rid]);

            $order = $db->prepare('SELECT id FROM orders WHERE reservation_id = :rid');
            $order->execute(['rid' => $rid]);
            $orderId = $order->fetchColumn();
            if ($orderId) {
                $db->prepare("UPDATE orders SET status = 'returned', updated_at = now() WHERE id = :id")
                   ->execute(['id' => $orderId]);
            }

            if ($penalty > 0 && $orderId) {
                $t = $db->prepare('SELECT * FROM transactions WHERE order_id = :o FOR UPDATE');
                $t->execute(['o' => $orderId]);
                $t = $t->fetch();
                if (!$t) throw new RuntimeException('Transaction row missing for this order.');
                $newPenalty = round((float) $t['damage_penalty'] + $penalty, 2);
                $newBalance = round((float) $t['total_due'] + $newPenalty - (float) $t['amount_paid'], 2);
                if ($newBalance < 0) throw new RuntimeException('The charge does not match the payments. Check the order first.');
                $newPayStatus = $newBalance <= 0.005
                    ? 'paid'
                    : ((float) $t['amount_paid'] > 0.005 ? 'partial' : 'unpaid');
                $db->prepare('UPDATE transactions SET damage_penalty = :p, balance_due = :b, payment_status = :s, updated_at = now() WHERE id = :id')
                   ->execute([
                       'p' => number_format($newPenalty, 2, '.', ''),
                       'b' => number_format($newBalance, 2, '.', ''),
                       's' => $newPayStatus,
                       'id' => $t['id'],
                   ]);
            }

            $db->commit();
            flash_set('ok', $penalty > 0
                ? 'Rental finished. ' . html_entity_decode(money($penalty)) . ' was added to the bill.'
                : 'Rental finished. The good pieces are back in stock.');
            redirect($orderId ? '/sales/order.php?id=' . urlencode($orderId) : '/sales/reservations.php');
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'Not saved. ' . user_error_message($ex, 'Please try again.'));
            redirect('/sales/reservation.php?id=' . urlencode($rid));
        }
    }

    flash_set('error', 'Unknown action.');
    redirect('/sales/reservation.php?id=' . urlencode($rid));
}

// ---------- GET: show the reservation ----------
$stmt = db()->prepare(
    'SELECT r.*, c.first_name, c.last_name, c.email, c.phone
       FROM reservations r JOIN users c ON c.id = r.customer_id WHERE r.id = :id'
);
$stmt->execute(['id' => $rid]);
$r = $stmt->fetch();
if (!$r) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }

$lines = db()->prepare(
    'SELECT ri.*, i.name, i.stock_quantity FROM reservation_items ri
      JOIN items i ON i.id = ri.item_id WHERE ri.reservation_id = :rid'
);
$lines->execute(['rid' => $rid]);
$lines = $lines->fetchAll();

$damagePhotos = db()->prepare(
    'SELECT di.id, di.image_path, di.note, di.created_at, i.name AS item_name
       FROM damage_images di
       JOIN reservation_items ri ON ri.id = di.reservation_item_id
       JOIN items i ON i.id = ri.item_id
      WHERE ri.reservation_id = :rid
      ORDER BY di.created_at DESC'
);
$damagePhotos->execute(['rid' => $rid]);
$damagePhotos = $damagePhotos->fetchAll();

$order = db()->prepare('SELECT id FROM orders WHERE reservation_id = :rid');
$order->execute(['rid' => $rid]);
$orderId = $order->fetchColumn();

$name = trim($r['first_name'] . ' ' . $r['last_name']);
$done = $r['status'] === 'completed';
$title = 'Reservation';
require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <a class="back-link" href="<?= url('/sales/reservations.php') ?>"><?= icon_arrow_right(18) ?><span>Reservations</span></a>
    <div class="page-top">
        <h1><?= e($name) ?></h1>
        <div class="page-actions">
            <?= staff_state($r['status']) ?>
            <?php if ($orderId): ?><a class="text-link" href="<?= url('/sales/order.php?id=' . urlencode($orderId)) ?>">Order and payments</a><?php endif; ?>
        </div>
    </div>

    <div class="with-side">
        <div>
            <dl class="facts">
                <div><?= icon_calendar_days(22) ?><dt>Dates</dt><dd><?= staff_dates($r['start_date'], $r['end_date']) ?>, <?= staff_days($r['start_date'], $r['end_date']) ?></dd></div>
                <div><?= icon_wallet(22) ?><dt>Total</dt><dd><?= money($r['total_cost']) ?></dd></div>
                <div><?= icon_phone(22) ?><dt>Phone</dt><dd><?= $r['phone'] ? '<a href="tel:' . e($r['phone']) . '">' . e($r['phone']) . '</a>' : '-' ?></dd></div>
                <div><?= icon_mail(22) ?><dt>Email</dt><dd><?php if (real_email($r['email']) !== ''): ?><a href="mailto:<?= e($r['email']) ?>"><?= e($r['email']) ?></a><?php else: ?>-<?php endif; ?></dd></div>
            </dl>

            <section class="report-part">
                <h2><?= icon_package(22) ?>Items</h2>
                <table class="plain-table num-table" data-no-paginate>
                    <thead><tr><th>Item</th><th class="num">Pieces</th><th class="num">Price a day</th>
                        <?php if ($done): ?><th class="num">Returned</th><th class="num">Damaged</th><?php elseif ($r['status'] === 'pending'): ?><th class="num">In stock</th><?php endif; ?></tr></thead>
                    <tbody>
                    <?php foreach ($lines as $l): $short = (int) $l['stock_quantity'] < (int) $l['quantity']; ?>
                        <tr>
                            <td><b><?= e($l['name']) ?></b></td>
                            <td class="num"><b><?= number_format((int) $l['quantity']) ?></b></td>
                            <td class="num"><?= money($l['unit_cost']) ?></td>
                            <?php if ($done): ?>
                                <td class="num"><?= number_format((int) $l['quantity_returned']) ?></td>
                                <td class="num"><?= (int) $l['quantity_damaged'] > 0 ? '<b class="is-bad">' . (int) $l['quantity_damaged'] . '</b>' : '0' ?></td>
                            <?php elseif ($r['status'] === 'pending'): ?>
                                <td class="num"><?= $short ? '<b class="is-bad">Only ' . number_format((int) $l['stock_quantity']) . '</b>' : number_format((int) $l['stock_quantity']) ?></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>

            <?php if (!empty($r['damage_notes'])): ?>
                <section class="long-text">
                    <h2><?= icon_alert_circle(22) ?>Return note</h2>
                    <p><?= nl2br(e($r['damage_notes'])) ?></p>
                </section>
            <?php endif; ?>

            <?php if ($damagePhotos): ?>
                <section class="report-part">
                    <h2><?= icon_image(22) ?>Damage photos</h2>
                    <div class="photo-grid">
                        <?php foreach ($damagePhotos as $dp): $src = url('/damage_photo.php?id=' . urlencode($dp['id'])); ?>
                            <article>
                                <a href="<?= $src ?>" target="_blank" rel="noopener"><img src="<?= $src ?>" alt="Damage on <?= e($dp['item_name']) ?>"></a>
                                <h2><?= e($dp['item_name']) ?></h2>
                                <?php if ($dp['note']): ?><p><?= e($dp['note']) ?></p><?php endif; ?>
                            </article>
                        <?php endforeach; ?>
                    </div>
                </section>
            <?php endif; ?>
        </div>

        <?php if ($r['status'] === 'pending'): ?>
        <aside>
            <form method="post" class="plain-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="approve">
                <h2>Approve this rental?</h2>
                <div class="choices" role="radiogroup" aria-label="How will they get it?">
                    <label><input type="radio" name="fulfillment" value="pickup" checked><span>Pickup</span></label>
                    <label><input type="radio" name="fulfillment" value="delivery"><span>Delivery</span></label>
                </div>
                <p>The pieces are taken out of stock.</p>
                <button class="btn dash-solid" type="submit">Approve</button>
            </form>
            <form method="post" class="cancel-form" data-confirm="Reject this reservation?">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reject">
                <button class="text-link is-bad" type="submit">Reject</button>
            </form>
        </aside>

        <?php elseif ($r['status'] === 'approved'):
            $today = date('Y-m-d');
            $late = $today > $r['end_date'] ? max(1, (int) round((strtotime($today) - strtotime($r['end_date'])) / 86400)) : 0;
            $lateFee = round($late * array_sum(array_map(static fn($l) => (int) $l['quantity'] * (float) $l['unit_cost'], $lines)), 2);
            $lateWords = $late . ($late === 1 ? ' day' : ' days') . ' late';
        ?>
        <aside>
            <form method="post" class="plain-form" id="returnForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="complete">
                <h2>Items returned</h2>
                <?php foreach ($lines as $l): $q = (int) $l['quantity']; ?>
                    <fieldset class="return-line" data-out="<?= $q ?>">
                        <legend><?= e($l['name']) ?>, <?= $q ?> out</legend>
                        <label>Good<input type="number" name="returned[<?= e($l['id']) ?>]" min="0" max="<?= $q ?>" value="<?= $q ?>" required data-good></label>
                        <label>Damaged<input type="number" name="damaged[<?= e($l['id']) ?>]" min="0" max="<?= $q ?>" value="0" required data-damaged></label>
                        <small hidden></small>
                    </fieldset>
                <?php endforeach; ?>
                <label>Damage or late charge (₱)<input type="number" id="res-penalty" step="0.01" min="0" name="penalty" value="0" required></label>
                <?php if ($late > 0): ?>
                    <p><b class="is-bad"><?= ucfirst($lateWords) ?>.</b> Suggested fee: <?= money($lateFee) ?>
                        <button type="button" class="text-link" id="addLateFee" data-fee="<?= number_format($lateFee, 2, '.', '') ?>" data-note="Returned <?= $lateWords ?>">Use this fee</button></p>
                <?php endif; ?>
                <label>Note (optional)<input type="text" id="res-note" name="note" placeholder="1 chair leg cracked"></label>
                <button class="btn dash-solid" type="submit">Finish rental</button>
            </form>
        </aside>
        <script nonce="<?= csp_nonce() ?>">
        (function () {
            document.querySelectorAll('.return-line').forEach(function (line) {
                var out = +line.dataset.out, good = line.querySelector('[data-good]'), bad = line.querySelector('[data-damaged]'), left = line.querySelector('small');
                var sync = function () {
                    var missing = out - (+good.value || 0) - (+bad.value || 0);
                    good.setCustomValidity(missing < 0 ? 'Good and damaged together cannot be more than ' + out + '.' : '');
                    left.hidden = missing <= 0;
                    left.textContent = missing + ' missing';
                };
                // Damaged pieces come out of the good ones.
                bad.addEventListener('input', function () { good.value = Math.max(0, out - (+bad.value || 0)); sync(); });
                good.addEventListener('input', sync);
                sync();
            });
            var fee = document.getElementById('addLateFee');
            if (fee) fee.addEventListener('click', function () {
                document.getElementById('res-penalty').value = fee.dataset.fee;
                var note = document.getElementById('res-note');
                if (!note.value.trim()) note.value = fee.dataset.note;
            });
        })();
        </script>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
