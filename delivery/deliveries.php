<?php
// All trips of the signed-in driver.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/_trips.php';
$me = require_role('delivery_staff');
$title = 'Trips';

$tabs = [
    ''                 => ['All', ['pending', 'scheduled', 'out_for_delivery', 'delivered', 'failed']],
    'open'             => ['To deliver', ['pending', 'scheduled']],
    'out_for_delivery' => ['Out for delivery', ['out_for_delivery']],
    'delivered'        => ['Delivered', ['delivered']],
    'failed'           => ['Failed', ['failed']],
];
$tab = is_string($_GET['status'] ?? null) && isset($tabs[$_GET['status']]) ? $_GET['status'] : '';

$all  = driver_trips($me['id']);
$in   = static fn(string $key): array => array_values(array_filter($all, static fn($t) => in_array($t['status'], $tabs[$key][1], true)));
$rows = $in($tab);

require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash" data-so-table-scope data-so-page-size="12">
    <h1>Trips</h1>

    <div class="page-filters">
        <nav class="dash-tabs" aria-label="Status">
            <?php foreach ($tabs as $key => [$word, $_]): ?>
                <a href="<?= url('/delivery/deliveries.php' . ($key !== '' ? '?status=' . $key : '')) ?>"<?= $tab === (string) $key ? ' class="active" aria-current="page"' : '' ?>><?= $word ?> <span class="n"><?= count($in((string) $key)) ?></span></a>
            <?php endforeach; ?>
        </nav>
        <div class="page-tools"><?= staff_search('Name, address or item', 'data-so-search') ?></div>
    </div>

    <?php if (!$rows): ?>
        <p class="page-empty">No trips here.</p>
    <?php else: trip_table($rows); ?>
        <p class="page-empty" data-so-empty hidden>Nothing found.</p>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
