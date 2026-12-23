<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../partials/staff_ui.php';
require_role('sales_staff');
expire_stale_pending();
$title = 'Reservations';

$filter = $_GET['status'] ?? '';
$allowed = ['pending', 'approved', 'completed', 'cancelled'];
if (!in_array($filter, $allowed, true)) $filter = '';

$countsRaw = db()->query('SELECT status, COUNT(*)::int AS n FROM reservations GROUP BY status')->fetchAll();
$counts = [];
$totalAll = 0;
foreach ($countsRaw as $c) {
    $counts[$c['status']] = (int) $c['n'];
    $totalAll += (int) $c['n'];
}

$sql =
    'SELECT r.*, c.first_name, c.last_name
       FROM reservations r JOIN users c ON c.id = r.customer_id ';
$params = [];
if ($filter) {
    $sql .= 'WHERE r.status = :st ';
    $params['st'] = $filter;
}
$sql .= 'ORDER BY r.created_at DESC';
$stmt = db()->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash" data-so-table-scope>
    <h1>Reservations</h1>

    <div class="page-filters">
        <nav class="dash-tabs" aria-label="Status">
            <?php foreach (['' => 'All'] + array_combine($allowed, array_map('ucfirst', $allowed)) as $key => $word): ?>
                <a href="<?= url('/sales/reservations.php' . ($key !== '' ? '?status=' . $key : '')) ?>"<?= $filter === $key ? ' class="active" aria-current="page"' : '' ?>><?= $word ?> <span class="n"><?= $key === '' ? $totalAll : ($counts[$key] ?? 0) ?></span></a>
            <?php endforeach; ?>
        </nav>
        <div class="page-tools"><?= staff_search('Search', 'data-so-search') ?></div>
    </div>

    <?php if (!$rows): ?>
        <p class="page-empty"><?= $filter ? 'No ' . e($filter) . ' reservations.' : 'No reservations yet.' ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Customer</th><th>Rental dates</th><th>Requested</th><th>Status</th><th class="num">Total</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $dates = staff_dates($r['start_date'], $r['end_date']);
                    $hay = strtolower($r['first_name'] . ' ' . $r['last_name'] . ' ' . $dates . ' ' . $r['start_date'] . ' ' . $r['end_date'] . ' ' . $r['status'] . ' ' . substr($r['id'], 0, 8));
                ?>
                    <tr data-so-row data-so-haystack="<?= e($hay) ?>">
                        <td><b><?= e($r['first_name'] . ' ' . $r['last_name']) ?></b><small><?= staff_code($r['id']) ?></small></td>
                        <td class="nowrap"><?= $dates ?><small><?= staff_days($r['start_date'], $r['end_date']) ?></small></td>
                        <td class="nowrap" data-label="Requested"><?= date('M j, Y', strtotime($r['created_at'])) ?></td>
                        <td class="state-cell"><?= staff_state($r['status']) ?></td>
                        <td class="num" data-label="Total"><b><?= money($r['total_cost']) ?></b></td>
                        <td class="row-links"><a href="<?= url('/sales/reservation.php?id=' . urlencode($r['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="page-empty" data-so-empty hidden>No reservations match your search.</p>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
