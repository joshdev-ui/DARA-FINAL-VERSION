<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../partials/staff_ui.php';
require_role('sales_staff');
expire_stale_pending();
$title = 'Orders';

// Business tabs: the two shops are reported separately (Ch. 3 use cases).
$biz = $_GET['business'] ?? '';
if (!in_array($biz, ['upholstery', 'rental'], true)) $biz = '';

$bizCountsRaw = db()->query('SELECT business, COUNT(*)::int AS n FROM orders GROUP BY business')->fetchAll();
$bizCounts = [];
$bizTotal = 0;
foreach ($bizCountsRaw as $bc) {
    $bizCounts[$bc['business']] = (int) $bc['n'];
    $bizTotal += (int) $bc['n'];
}

$sql = 'SELECT o.id, o.business, o.order_type, o.fulfillment_method, o.status, o.failure_reason, o.created_at,
            c.first_name, c.last_name,
            t.total_due, t.damage_penalty, t.amount_paid, t.balance_due, t.payment_status,
            (SELECT COUNT(*) FROM delivery_orders d WHERE d.order_id = o.id) AS delivery_count,
            (SELECT d.failure_reason FROM delivery_orders d WHERE d.order_id = o.id ORDER BY d.created_at DESC LIMIT 1) AS delivery_failure_reason
       FROM orders o
       JOIN users c ON c.id = o.customer_id
       LEFT JOIN transactions t ON t.order_id = o.id';
$params = [];
if ($biz !== '') {
    $sql .= ' WHERE o.business = :biz';
    $params['biz'] = $biz;
}
$sql .= ' ORDER BY o.created_at DESC';
$stmt = db()->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$openCount = 0;
$openBalSum = 0.0;
$paidSum = 0.0;
foreach ($rows as &$row) {
    // Nobody pays for a cancelled or failed order, so it is not counted as unpaid.
    if (in_array($row['status'], ['cancelled', 'failed'], true)) {
        $row['balance_due'] = 0;
        if ($row['payment_status'] !== 'paid') $row['payment_status'] = '';
    }
    $ps = $row['payment_status'] ?? '';
    if ($ps === 'unpaid' || $ps === 'partial') {
        $openCount++;
        $openBalSum += (float) $row['balance_due'];
    }
    $paidSum += (float) $row['amount_paid'];
}
unset($row);

$payFirst = in_array($_GET['pay'] ?? '', ['open', 'paid'], true) ? $_GET['pay'] : 'all';
require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash" data-so-table-scope data-so-pay-start="<?= $payFirst ?>">
    <div class="page-top">
        <h1>Orders</h1>
        <div class="page-actions">
            <a class="btn dash-solid" href="<?= url('/sales/pos.php') ?>"><?= icon_plus_circle(18) ?>Walk-in sale</a>
        </div>
    </div>

    <section class="dash-figures figures-auto" aria-label="Summary">
        <div><?= icon_shopping_bag(24) ?><strong><?= number_format(count($rows)) ?></strong><span>Orders</span></div>
        <div><?= icon_wallet(24) ?><strong><?= money($paidSum) ?></strong><span>Collected</span></div>
        <div><?= icon_alert_circle(24) ?><strong><?= money($openBalSum) ?></strong><span><?= $openCount ?> not fully paid</span></div>
    </section>

    <div class="page-filters">
        <nav class="dash-tabs" aria-label="Shop">
            <?php foreach (['' => ['All', $bizTotal], 'upholstery' => ['Upholstery', $bizCounts['upholstery'] ?? 0], 'rental' => ['Rentals', $bizCounts['rental'] ?? 0]] as $key => [$word, $n]): ?>
                <a href="<?= url('/sales/orders.php' . ($key !== '' ? '?business=' . $key : '')) ?>"<?= $biz === $key ? ' class="active" aria-current="page"' : '' ?>><?= $word ?> <span class="n"><?= $n ?></span></a>
            <?php endforeach; ?>
        </nav>
        <div class="dash-tabs" role="group" aria-label="Payment">
            <?php foreach (['all' => 'Any payment', 'open' => 'Not fully paid', 'paid' => 'Paid'] as $key => $word): ?>
                <button type="button" class="seg-btn<?= $payFirst === $key ? ' active' : '' ?>" data-so-pay-filter="<?= $key ?>"><?= $word ?></button>
            <?php endforeach; ?>
        </div>
        <div class="page-tools"><?= staff_search('Name or order number', 'data-so-search') ?></div>
    </div>

    <?php if (!$rows): ?>
        <p class="page-empty">No orders yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Customer</th><th>Date</th><th>Shop</th><th>Status</th><th>Handoff</th><th class="num">Total</th><th class="num">Unpaid</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $o):
                    $bal = (float) $o['balance_due'];
                    $paySt = $o['payment_status'] ?? '';
                    $reason = $o['failure_reason'] ?: ($o['delivery_failure_reason'] ?: '');
                    $hay = strtolower($o['first_name'] . ' ' . $o['last_name'] . ' ' . substr($o['id'], 0, 8) . ' ' . $o['order_type'] . ' ' . $o['business'] . ' ' . str_replace('_', ' ', $o['status']) . ' ' . $paySt . ' ' . $o['fulfillment_method']);
                ?>
                    <tr data-so-row data-so-pay="<?= e($paySt) ?>" data-so-haystack="<?= e($hay) ?>">
                        <td><b><?= e($o['first_name'] . ' ' . $o['last_name']) ?></b><small><?= staff_code($o['id']) ?></small></td>
                        <td class="nowrap"><?= date('M j, Y', strtotime($o['created_at'])) ?></td>
                        <td data-label="Shop"><?= $o['business'] === 'rental' ? 'Rentals' : 'Upholstery' ?></td>
                        <td class="state-cell"><?= staff_state($o['status']) ?><?php if ($reason !== ''): ?><small class="is-bad"><?= e($reason) ?></small><?php endif; ?></td>
                        <td data-label="Handoff"><?= $o['fulfillment_method'] === 'delivery' ? 'Delivery' : 'Pickup' ?><?php if (!empty($o['delivery_failure_reason'])): ?><small class="is-bad">Delivery failed</small><?php endif; ?></td>
                        <td class="num" data-label="Total"><b><?= money((float) $o['total_due'] + (float) $o['damage_penalty']) ?></b><?php if ((float) $o['damage_penalty'] > 0): ?><small>With <?= money($o['damage_penalty']) ?> charge</small><?php endif; ?></td>
                        <td class="num" data-label="Unpaid"><?= $bal > 0.005 ? '<b class="is-bad">' . money($bal) . '</b>' : '-' ?></td>
                        <td class="row-links"><a href="<?= url('/sales/order.php?id=' . urlencode($o['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="page-empty" data-so-empty hidden>No orders match.</p>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
