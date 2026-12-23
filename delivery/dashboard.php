<?php
// Driver home: what to deliver, and how much cash to collect.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/_trips.php';
$me = require_role('delivery_staff');
$title = 'Dashboard';

$trips = driver_trips($me['id']);
$with = static fn(string ...$s): array => array_values(array_filter($trips, static fn($t) => in_array($t['status'], $s, true)));
$open   = $with('out_for_delivery', 'scheduled', 'pending');
$failed = $with('failed');

$cash = db()->prepare(
    "SELECT COALESCE(SUM(amount), 0)::float FROM payments
      WHERE processed_by = :me AND payment_method = 'cash' AND status = 'succeeded' AND paid_at::date = CURRENT_DATE"
);
$cash->execute(['me' => $me['id']]);

require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <h1>Dashboard</h1>

    <section class="dash-figures figures-auto" aria-label="Summary">
        <a href="<?= url('/delivery/deliveries.php?status=open') ?>"><?= icon_package(24) ?><strong><?= count($with('scheduled', 'pending')) ?></strong><span>To deliver</span></a>
        <a href="<?= url('/delivery/deliveries.php?status=out_for_delivery') ?>"><?= icon_truck(24) ?><strong><?= count($with('out_for_delivery')) ?></strong><span>Out for delivery</span></a>
        <div><?= icon_wallet(24) ?><strong><?= money(array_sum(array_column($open, 'due'))) ?></strong><span>To collect</span></div>
        <div><?= icon_check(24) ?><strong><?= money((float) $cash->fetchColumn()) ?></strong><span>Cash received today</span></div>
    </section>

    <section class="report-part" data-so-table-scope data-so-page-size="10" data-so-page-resize="false">
        <h2><?= icon_truck(22) ?>To deliver</h2>
        <?php if ($open) { trip_table($open); } else { ?><p class="page-empty">Nothing to deliver right now.</p><?php } ?>
    </section>

    <?php if ($failed): ?>
    <section class="report-part" data-so-table-scope data-so-page-size="6" data-so-page-resize="false">
        <h2><?= icon_alert_circle(22) ?>Not delivered</h2>
        <?php trip_table($failed); ?>
    </section>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
