<?php
// My Orders: furniture the customer bought, where it is now, and what is left to pay.
// Rentals are on My Rentals.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/paymongo.php';
require_once __DIR__ . '/../lib/expiry.php';
$u = require_role('customer');
expire_stale_pending();
$title = 'My Orders';

// Cancel own unpaid pending purchase order (restores stock immediately).
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'cancel_order') {
    verify_csrf();
    $oid = $_POST['order_id'] ?? '';
    if (uuid_ok($oid)) {
        $db = db();
        $db->beginTransaction();
        try {
            $chk = $db->prepare(
                "SELECT o.id, o.fulfillment_method, t.id AS txn_id, COALESCE(t.amount_paid, 0) AS amount_paid
                   FROM orders o
                   LEFT JOIN transactions t ON t.order_id = o.id
                  WHERE o.id = :id AND o.customer_id = :cid
                    AND o.order_type = 'purchase' AND o.status = 'pending'
                  FOR UPDATE OF o"
            );
            $chk->execute(['id' => $oid, 'cid' => $u['id']]);
            $row = $chk->fetch();
            if (!$row) {
                $db->rollBack();
                flash_set('error', 'Only orders that have not started can be cancelled.');
            } elseif ((float) $row['amount_paid'] > 0.005) {
                $db->rollBack();
                flash_set('error', 'You already paid for this order. Please contact the shop to cancel it and get a refund.');
            } else {
                $linesStmt = $db->prepare('SELECT item_id, quantity FROM order_items WHERE order_id = :oid');
                $linesStmt->execute(['oid' => $oid]);
                $restock = $db->prepare('UPDATE items SET stock_quantity = stock_quantity + :q, updated_at = now() WHERE id = :iid');
                $log = $db->prepare(
                    "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
                     VALUES (:iid, NULL, 'adjustment', :qc, 'Cancelled by customer before workshop start')"
                );
                foreach ($linesStmt->fetchAll(PDO::FETCH_ASSOC) as $ln) {
                    $qty = (int) $ln['quantity'];
                    if ($qty > 0) {
                        $restock->execute(['q' => $qty, 'iid' => $ln['item_id']]);
                        $log->execute(['iid' => $ln['item_id'], 'qc' => $qty]);
                    }
                }
                $db->prepare("UPDATE orders SET status = 'cancelled', updated_at = now() WHERE id = :oid")
                   ->execute(['oid' => $oid]);
                if (!empty($row['txn_id'])) {
                    $db->prepare("UPDATE payments SET status = 'failed' WHERE transaction_id = :tid AND status = 'pending'")
                       ->execute(['tid' => $row['txn_id']]);
                }
                if ($row['fulfillment_method'] === 'delivery') {
                    $db->prepare(
                        "UPDATE deliveries d
                            SET status = 'failed',
                                note = COALESCE(NULLIF(d.note, '') || ' | ', '') || 'Cancelled by customer',
                                updated_at = now()
                           FROM delivery_orders dox
                          WHERE dox.delivery_id = d.id AND dox.order_id = :oid AND d.status = 'pending'"
                    )->execute(['oid' => $oid]);
                }
                $db->commit();
                flash_set('ok', 'Order cancelled.');
            }
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'The order was not cancelled. Please try again.');
        }
    }
    redirect('/customer/orders.php');
}

$stmt = db()->prepare(
    "SELECT o.id, o.status, o.fulfillment_method, o.failure_reason, o.created_at,
            t.total_due + t.damage_penalty AS total, COALESCE(t.amount_paid, 0) AS amount_paid, COALESCE(t.balance_due, 0) AS balance_due,
            (SELECT string_agg(oi.quantity || ' ' || i.name, ', ' ORDER BY i.name)
               FROM order_items oi JOIN items i ON i.id = oi.item_id WHERE oi.order_id = o.id) AS items,
            (SELECT x.image_path FROM order_items oi JOIN item_images x ON x.item_id = oi.item_id
              WHERE oi.order_id = o.id ORDER BY oi.subtotal DESC, x.is_primary DESC, x.sort_order LIMIT 1) AS photo,
            d.status AS delivery_status, d.failure_reason AS delivery_failure, d.scheduled_date, d.delivered_at,
            (SELECT p.checkout_url FROM payments p
              WHERE p.transaction_id = t.id AND p.gateway = 'paymongo' AND p.status = 'pending'
              ORDER BY p.created_at DESC LIMIT 1) AS checkout
       FROM orders o
       LEFT JOIN transactions t ON t.order_id = o.id
       LEFT JOIN LATERAL (
            SELECT x.status::text AS status, x.failure_reason, x.delivered_at, tr.scheduled_date
              FROM delivery_orders x JOIN deliveries tr ON tr.id = x.delivery_id
             WHERE x.order_id = o.id ORDER BY x.created_at DESC LIMIT 1) d ON TRUE
      WHERE o.customer_id = :cid AND o.order_type = 'purchase'
      ORDER BY o.created_at DESC"
);
$stmt->execute(['cid' => $u['id']]);
$groups = ['Now' => [], 'Before' => []];
foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $o) {
    $groups[in_array($o['status'], ['complete', 'cancelled', 'failed'], true) && (float) ($o['status'] === 'complete' ? $o['balance_due'] : 0) <= 0.005 ? 'Before' : 'Now'][] = $o;
}

require_once __DIR__ . '/../partials/customer_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="page-container my-page">
    <header class="page-title">
        <h1>My Orders</h1>
        <p><a class="button" href="<?= url('/customer/catalog.php?type=product') ?>">See products</a></p>
    </header>

    <?php if (!$groups['Now'] && !$groups['Before']): ?>
        <p class="my-empty">You have not ordered anything yet.</p>
    <?php endif; ?>

    <?php foreach ($groups as $heading => $orders): if (!$orders) continue; ?>
    <section class="my-list">
        <?php if ($groups['Now'] && $groups['Before']): ?><h2><?= $heading ?></h2><?php endif; ?>
        <?php foreach ($orders as $o):
            $delivery = $o['fulfillment_method'] === 'delivery';
            $closed   = in_array($o['status'], ['cancelled', 'failed'], true);
            $onRoad   = $o['delivery_status'] === 'out_for_delivery';
            $due      = $closed ? 0.0 : (float) $o['balance_due'];
            $steps    = $delivery
                ? ['Ordered', 'In the workshop', 'Ready', 'Out for delivery', 'Delivered']
                : ['Ordered', 'In the workshop', 'Ready for pickup', 'Picked up'];
            $now = match (true) {
                $o['status'] === 'complete'                                               => count($steps) - 1,
                $delivery && $onRoad                                                      => 3,
                in_array($o['status'], ['ready_for_pickup', 'ready_for_delivery'], true)  => 2,
                $o['status'] === 'in_progress'                                            => 1,
                default                                                                   => 0,
            };
            $unstarted = $o['status'] === 'pending' && (float) $o['amount_paid'] <= 0.005;
        ?>
        <article class="my-row">
            <img src="<?= url('/' . e($o['photo'] ?: 'assets/images/7561276.jpg')) ?>" alt="" loading="lazy">
            <div class="my-main">
                <h3><?= e($o['items'] ?: 'Order') ?></h3>
                <p><?= date('M j, Y', strtotime($o['created_at'])) ?>, <?= $delivery ? 'delivery' : 'pickup' ?>, <?= staff_code($o['id']) ?></p>
                <?php if ($closed): ?>
                    <?= staff_state($o['status'], $o['status'] === 'failed' ? 'Could not be made' : 'Cancelled') ?>
                    <?php if ($o['failure_reason']): ?><p><?= e($o['failure_reason']) ?></p><?php endif; ?>
                <?php else: ?>
                    <?= my_steps($steps, $now) ?>
                    <?php if ($o['delivery_failure']): ?>
                        <p class="is-bad">Not delivered: <?= e($o['delivery_failure']) ?>. The shop will contact you with a new date.</p>
                    <?php elseif ($o['delivered_at'] && $o['status'] === 'complete'): ?>
                        <p>Delivered on <?= date('M j, Y, g:i A', strtotime($o['delivered_at'])) ?></p>
                    <?php elseif ($delivery && !$onRoad && $o['delivery_status'] === 'scheduled' && $o['scheduled_date']): ?>
                        <p>Delivery on <b><?= date('l, F j', strtotime($o['scheduled_date'])) ?></b></p>
                    <?php elseif ($unstarted): $limit = pending_deadline_info(pending_order_deadline((string) $o['created_at'])); ?>
                        <p>Pay or call the shop before <b><?= e($limit['until']) ?></b>. After that, the order is cancelled.</p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="my-side"><?= my_bill((float) $o['total'], $due, $closed) ?></div>
            <?php if ($due > 0.005 || $unstarted): ?>
            <div class="my-actions">
                <?php my_pay($o['id'], $due, (float) $o['amount_paid'], $o['checkout'], $unstarted ? '' : ($delivery ? 'Pay the driver in cash, or pay at the shop.' : 'Pay when you pick it up.')); ?>
                <?php if ($unstarted): ?>
                <form method="post" data-confirm="Cancel this order?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel_order">
                    <input type="hidden" name="order_id" value="<?= e($o['id']) ?>">
                    <button class="text-link is-bad" type="submit">Cancel order</button>
                </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </article>
        <?php endforeach; ?>
    </section>
    <?php endforeach; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
