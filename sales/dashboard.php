<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../partials/staff_ui.php';
$u = require_role('sales_staff');
expire_stale_pending();
$title = 'Dashboard';

$pending = db()->query(
    "SELECT r.id, r.start_date, r.end_date, r.total_cost,
            c.first_name, c.last_name
       FROM reservations r JOIN users c ON c.id = r.customer_id
      WHERE r.status = 'pending' ORDER BY r.created_at"
)->fetchAll();

$pendingAppts = db()->query(
    "SELECT a.id, a.appointment_date, a.customer_request, c.first_name, c.last_name
       FROM appointments a JOIN users c ON c.id = a.customer_id
      WHERE a.status = 'pending' ORDER BY a.appointment_date"
)->fetchAll();

$txn = db()->query(
    'SELECT payment_status, COUNT(*)::int AS n, COALESCE(SUM(balance_due),0) AS bal
       FROM transactions
      WHERE order_id NOT IN (SELECT id FROM orders WHERE status IN (\'cancelled\', \'failed\'))
      GROUP BY payment_status'
)->fetchAll();
$txnBy = [];
foreach ($txn as $t) { $txnBy[$t['payment_status']] = $t; }

$todayPay = (float) db()->query(
    "SELECT COALESCE(SUM(amount),0) FROM payments WHERE paid_at::date = CURRENT_DATE AND status = 'succeeded'"
)->fetchColumn();

$orders = db()->query(
    'SELECT status, COUNT(*)::int AS n FROM orders GROUP BY status'
)->fetchAll();
$ordersBy = [];
foreach ($orders as $o) { $ordersBy[$o['status']] = (int) $o['n']; }

$openBalanceCount = (int) ($txnBy['unpaid']['n'] ?? 0) + (int) ($txnBy['partial']['n'] ?? 0);
$openBalanceTotal = (float) ($txnBy['unpaid']['bal'] ?? 0) + (float) ($txnBy['partial']['bal'] ?? 0);

// Finished by the workshop and waiting for the customer to come.
$ready = db()->query(
    "SELECT o.id, c.first_name, c.last_name, c.phone, COALESCE(t.balance_due, 0)::float AS balance_due,
            (SELECT string_agg(oi.quantity || ' ' || i.name, ', ' ORDER BY i.name)
               FROM order_items oi JOIN items i ON i.id = oi.item_id WHERE oi.order_id = o.id) AS items
       FROM orders o
       JOIN users c ON c.id = o.customer_id
       LEFT JOIN transactions t ON t.order_id = o.id
      WHERE o.status = 'ready_for_pickup' ORDER BY o.created_at"
)->fetchAll();

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <div class="page-top">
        <h1>Dashboard</h1>
        <div class="page-actions">
            <a class="btn dash-solid" href="<?= url('/sales/pos.php') ?>"><?= icon_plus_circle(18) ?>Walk-in sale</a>
        </div>
    </div>

    <section class="dash-figures figures-five" aria-label="Summary">
        <a href="<?= url('/sales/reservations.php?status=pending') ?>"><?= icon_calendar_days(24) ?><strong><?= count($pending) ?></strong><span>Rental requests</span></a>
        <a href="<?= url('/sales/appointments.php?status=pending') ?>"><?= icon_hammer(24) ?><strong><?= count($pendingAppts) ?></strong><span>Upholstery bookings</span></a>
        <a href="<?= url('/sales/orders.php') ?>"><?= icon_shopping_bag(24) ?><strong><?= $ordersBy['approved'] ?? 0 ?></strong><span>Approved orders</span></a>
        <a href="<?= url('/sales/orders.php?pay=open') ?>"><?= icon_alert_circle(24) ?><strong><?= money($openBalanceTotal) ?></strong><span><?= $openBalanceCount ?> not fully paid</span></a>
        <div><?= icon_wallet(24) ?><strong><?= money($todayPay) ?></strong><span>Received today</span></div>
    </section>

    <div class="report-two">
        <section data-so-table-scope data-so-page-size="6" data-so-page-resize="false">
            <h2><?= icon_calendar_days(22) ?>Rental requests</h2>
            <?php if (!$pending): ?><p class="page-empty">No requests waiting.</p><?php else: ?>
            <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Customer</th><th>Dates</th><th class="num">Total</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($pending as $p): ?>
                    <tr data-so-row>
                        <td><b><?= e($p['first_name'] . ' ' . $p['last_name']) ?></b></td>
                        <td><?= staff_dates($p['start_date'], $p['end_date']) ?><small><?= staff_days($p['start_date'], $p['end_date']) ?></small></td>
                        <td class="num" data-label="Total"><b><?= money($p['total_cost']) ?></b></td>
                        <td class="row-links"><a href="<?= url('/sales/reservation.php?id=' . urlencode($p['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>

        <section data-so-table-scope data-so-page-size="6" data-so-page-resize="false">
            <h2><?= icon_hammer(22) ?>Upholstery bookings</h2>
            <?php if (!$pendingAppts): ?><p class="page-empty">No bookings waiting.</p><?php else: ?>
            <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Customer</th><th>When</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($pendingAppts as $p): $ts = strtotime($p['appointment_date']); ?>
                    <tr data-so-row>
                        <td><b><?= e($p['first_name'] . ' ' . $p['last_name']) ?></b><small><?= e(mb_strimwidth($p['customer_request'], 0, 60, '...')) ?></small></td>
                        <td class="nowrap"><?= date('D, M j', $ts) ?><small><?= date('g:i A', $ts) ?></small></td>
                        <td class="row-links"><a href="<?= url('/sales/appointment.php?id=' . urlencode($p['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>

        <section>
            <h2><?= icon_package_check(22) ?>Ready for pickup</h2>
            <?php if (!$ready): ?><p class="page-empty">Nothing to hand over.</p><?php else: ?>
            <table class="plain-table" data-paginate="6">
                <thead><tr><th>Customer</th><th>Items</th><th class="num">Unpaid</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($ready as $r): ?>
                    <tr>
                        <td><b><?= e($r['first_name'] . ' ' . $r['last_name']) ?></b><small><?= e($r['phone'] ?? '') ?></small></td>
                        <td><?= e($r['items'] ?? '-') ?></td>
                        <td class="num" data-label="Unpaid"><?= $r['balance_due'] > 0.005 ? '<b class="is-bad">' . money($r['balance_due']) . '</b>' : '-' ?></td>
                        <td class="row-links"><a href="<?= url('/sales/order.php?id=' . urlencode($r['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </section>

        <section>
            <h2><?= icon_wallet(22) ?>Order payments</h2>
            <table class="plain-table num-table">
                <thead><tr><th>Status</th><th class="num">Orders</th><th class="num">Still to collect</th></tr></thead>
                <tbody>
                <?php foreach (['unpaid' => 'Not paid', 'partial' => 'Partly paid', 'paid' => 'Paid'] as $st => $word): ?>
                    <tr>
                        <td><?= staff_state($st, $word) ?></td>
                        <td class="num"><?= number_format((int) ($txnBy[$st]['n'] ?? 0)) ?></td>
                        <td class="num"><b><?= $st === 'paid' ? '-' : money((float) ($txnBy[$st]['bal'] ?? 0)) ?></b></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    </div>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
