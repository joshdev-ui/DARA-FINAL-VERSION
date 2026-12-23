<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/paymongo.php';
require_once __DIR__ . '/../lib/expiry.php';
$u = require_role('customer');
expire_stale_pending();
$title = 'My Rentals';

// Cancel own pending reservation (and its linked pending order).
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $rid = $_POST['reservation_id'] ?? '';
    if (uuid_ok($rid)) {
        $db = db();
        $db->beginTransaction();
        try {
            $paidStmt = $db->prepare(
                "SELECT COALESCE(t.amount_paid, 0) AS amount_paid
                   FROM reservations r
                   LEFT JOIN orders o ON o.reservation_id = r.id
                   LEFT JOIN transactions t ON t.order_id = o.id
                  WHERE r.id = :id AND r.customer_id = :cid AND r.status = 'pending'
                  FOR UPDATE OF r"
            );
            $paidStmt->execute(['id' => $rid, 'cid' => $u['id']]);
            $paidRow = $paidStmt->fetch();
            if (!$paidRow) {
                $db->rollBack();
                flash_set('error', 'Only reservations that are not approved yet can be cancelled.');
            } elseif ((float) $paidRow['amount_paid'] > 0.005) {
                $db->rollBack();
                flash_set('error', 'You already paid for this reservation. Please contact the shop to cancel it and get a refund.');
            } else {
                $db->prepare(
                    "UPDATE reservations SET status = 'cancelled', updated_at = now()
                      WHERE id = :id AND customer_id = :cid AND status = 'pending'"
                )->execute(['id' => $rid, 'cid' => $u['id']]);
                $db->prepare(
                    "UPDATE orders SET status = 'cancelled', updated_at = now()
                      WHERE reservation_id = :id AND customer_id = :cid AND status = 'pending'"
                )->execute(['id' => $rid, 'cid' => $u['id']]);
                $db->commit();
                flash_set('ok', 'Reservation cancelled.');
            }
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'The reservation was not cancelled. Please try again.');
        }
    }
    redirect('/customer/reservations.php');
}

$stmt = db()->prepare(
    "SELECT r.id, r.start_date, r.end_date, r.status, r.damage_notes, r.created_at,
            o.id AS order_id, o.fulfillment_method, COALESCE(t.total_due, r.total_cost) + COALESCE(t.damage_penalty, 0) AS total,
            COALESCE(t.damage_penalty, 0) AS charge, COALESCE(t.amount_paid, 0) AS amount_paid, COALESCE(t.balance_due, 0) AS balance_due,
            (SELECT p.checkout_url FROM payments p
              WHERE p.transaction_id = t.id AND p.gateway = 'paymongo' AND p.status = 'pending'
              ORDER BY p.created_at DESC LIMIT 1) AS checkout
       FROM reservations r
       LEFT JOIN orders o ON o.reservation_id = r.id
       LEFT JOIN transactions t ON t.order_id = o.id
      WHERE r.customer_id = :cid
      ORDER BY r.start_date, r.created_at"
);
$stmt->execute(['cid' => $u['id']]);
$rentals = $stmt->fetchAll(PDO::FETCH_ASSOC);

$lineStmt = db()->prepare(
    "SELECT ri.reservation_id, ri.quantity, ri.unit_cost, ri.quantity_damaged, i.name,
            (SELECT x.image_path FROM item_images x WHERE x.item_id = i.id ORDER BY x.is_primary DESC, x.sort_order LIMIT 1) AS photo
       FROM reservation_items ri
       JOIN reservations r ON r.id = ri.reservation_id
       JOIN items i ON i.id = ri.item_id
      WHERE r.customer_id = :cid ORDER BY i.name"
);
$lineStmt->execute(['cid' => $u['id']]);
$lines = [];
foreach ($lineStmt->fetchAll(PDO::FETCH_ASSOC) as $l) $lines[$l['reservation_id']][] = $l;

$groups = ['Now' => [], 'Before' => []];
foreach ($rentals as $r) {
    $over = $r['status'] === 'cancelled' || ($r['status'] === 'completed' && (float) $r['balance_due'] <= 0.005);
    $groups[$over ? 'Before' : 'Now'][] = $r;
}
$groups['Before'] = array_reverse($groups['Before']); // latest first

require_once __DIR__ . '/../partials/customer_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="page-container my-page">
    <header class="page-title">
        <h1>My Rentals</h1>
        <p><a class="button" href="<?= url('/customer/reserve.php') ?>">Reserve for an event</a></p>
    </header>

    <?php if (!$rentals): ?>
        <p class="my-empty">You have no rentals yet.</p>
    <?php endif; ?>

    <?php foreach ($groups as $heading => $list): if (!$list) continue; ?>
    <section class="my-list">
        <?php if ($groups['Now'] && $groups['Before']): ?><h2><?= $heading ?></h2><?php endif; ?>
        <?php foreach ($list as $r):
            $mine      = $lines[$r['id']] ?? [];
            $cancelled = $r['status'] === 'cancelled';
            $due       = $cancelled ? 0.0 : (float) $r['balance_due'];
            $started   = $r['start_date'] <= date('Y-m-d');
            $now       = match ($r['status']) { 'completed' => 3, 'approved' => $started ? 2 : 1, default => 0 };
            $unpaid    = $r['status'] === 'pending' && (float) $r['amount_paid'] <= 0.005;
            $broken    = array_filter($mine, static fn($l) => (int) $l['quantity_damaged'] > 0);
        ?>
        <article class="my-row">
            <img src="<?= url('/' . e($mine[0]['photo'] ?? 'assets/images/7561276.jpg')) ?>" alt="" loading="lazy">
            <div class="my-main">
                <h3><?= staff_dates($r['start_date'], $r['end_date']) ?></h3>
                <p><?= staff_days($r['start_date'], $r['end_date']) ?>, <?= $r['fulfillment_method'] === 'delivery' ? 'delivery' : 'pickup' ?>, <?= staff_code($r['id']) ?></p>
                <ul>
                    <?php foreach ($mine as $l): ?><li><b><?= number_format((int) $l['quantity']) ?> <?= e($l['name']) ?></b>, <?= money($l['unit_cost']) ?> a day</li><?php endforeach; ?>
                </ul>
                <?php if ($cancelled): ?>
                    <?= staff_state('cancelled') ?>
                <?php else: ?>
                    <?= my_steps(['Requested', 'Approved', 'With you', 'Returned'], $now) ?>
                    <?php if ($unpaid): $limit = pending_deadline_info(pending_rental_deadline((string) $r['created_at'], (string) $r['start_date'])); ?>
                        <p>Pay the 50% down payment before <b><?= e($limit['until']) ?></b>. After that, the dates are given to others.</p>
                    <?php elseif ($r['status'] === 'approved' && $r['end_date'] < date('Y-m-d')): ?>
                        <p class="is-bad">Please return the items. They were due on <?= date('F j', strtotime($r['end_date'])) ?>.</p>
                    <?php endif; ?>
                    <?php foreach ($broken as $l): ?><p class="is-bad"><?= (int) $l['quantity_damaged'] ?> <?= e($l['name']) ?> damaged</p><?php endforeach; ?>
                    <?php if ($r['damage_notes']): ?><p><?= nl2br(e($r['damage_notes'])) ?></p><?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="my-side"><?= my_bill((float) $r['total'], $due, $cancelled) ?><?php if ((float) $r['charge'] > 0): ?><p>With <?= money($r['charge']) ?> charge</p><?php endif; ?></div>
            <?php if ($due > 0.005 || $unpaid): ?>
            <div class="my-actions">
                <?php if ($r['order_id']) my_pay($r['order_id'], $due, (float) $r['amount_paid'], $r['checkout'], 'Pay at the shop.', $r['status'] !== 'completed'); ?>
                <?php if ($unpaid): ?>
                <form method="post" data-confirm="Cancel this reservation?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="reservation_id" value="<?= e($r['id']) ?>">
                    <button class="text-link is-bad" type="submit">Cancel reservation</button>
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
