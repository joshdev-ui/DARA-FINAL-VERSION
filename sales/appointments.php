<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../partials/staff_ui.php';
$me = require_role('sales_staff', 'admin');
expire_stale_pending();
$title = 'Appointments';

$filter = $_GET['status'] ?? '';
$allowed = ['pending', 'approved', 'completed', 'cancelled'];
if (!in_array($filter, $allowed, true)) $filter = '';

$countsRaw = db()->query('SELECT status, COUNT(*)::int AS n FROM appointments GROUP BY status')->fetchAll();
$counts = [];
$totalAll = 0;
foreach ($countsRaw as $c) {
    $counts[$c['status']] = (int) $c['n'];
    $totalAll += (int) $c['n'];
}

$sql =
    'SELECT a.*, c.first_name, c.last_name, c.phone,
            h.first_name AS h_first, h.last_name AS h_last
       FROM appointments a
       JOIN users c ON c.id = a.customer_id
       LEFT JOIN users h ON h.id = a.handled_by ';
$params = [];
if ($filter) {
    $sql .= 'WHERE a.status = :st ';
    $params['st'] = $filter;
}
$sql .= 'ORDER BY a.appointment_date DESC';
$stmt = db()->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

// Open appointments first, the soonest on top. The rest follow, the latest on top.
usort($rows, static function (array $a, array $b): int {
    $open = static fn(array $r): bool => in_array($r['status'], ['pending', 'approved'], true);
    return $open($b) <=> $open($a)
        ?: ($open($a) ? strcmp($a['appointment_date'], $b['appointment_date']) : strcmp($b['appointment_date'], $a['appointment_date']));
});
$dayName = static function (int $ts): string {
    $days = (int) round((strtotime(date('Y-m-d', $ts)) - strtotime(date('Y-m-d'))) / 86400);
    return match (true) {
        $days === 0  => 'Today',
        $days === 1  => 'Tomorrow',
        $days === -1 => 'Yesterday',
        default      => date(date('Y', $ts) === date('Y') ? 'D, M j' : 'M j, Y', $ts),
    };
};

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash" data-so-table-scope>
    <h1>Appointments</h1>

    <div class="page-filters">
        <nav class="dash-tabs" aria-label="Status">
            <?php foreach (['' => 'All'] + array_combine($allowed, array_map('ucfirst', $allowed)) as $key => $word): ?>
                <a href="<?= url('/sales/appointments.php' . ($key !== '' ? '?status=' . $key : '')) ?>"<?= $filter === $key ? ' class="active" aria-current="page"' : '' ?>><?= $word ?> <span class="n"><?= $key === '' ? $totalAll : ($counts[$key] ?? 0) ?></span></a>
            <?php endforeach; ?>
        </nav>
        <div class="page-tools"><?= staff_search('Search', 'data-so-search') ?></div>
    </div>

    <?php if (!$rows): ?>
        <p class="page-empty"><?= $filter ? 'No ' . e($filter) . ' appointments.' : 'No appointments yet.' ?></p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>When</th><th>Customer</th><th>Request</th><th>Handled by</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $a):
                    $ts = strtotime($a['appointment_date']);
                    $handler = trim(($a['h_first'] ?? '') . ' ' . ($a['h_last'] ?? ''));
                    $hay = strtolower($a['first_name'] . ' ' . $a['last_name'] . ' ' . ($a['phone'] ?? '') . ' ' . $a['customer_request'] . ' ' . $handler . ' ' . $a['status']);
                ?>
                    <tr data-so-row data-so-haystack="<?= e($hay) ?>">
                        <td class="nowrap"><b><?= $dayName($ts) ?></b><small><?= date('g:i A', $ts) ?></small></td>
                        <td class="nowrap"><b><?= e($a['first_name'] . ' ' . $a['last_name']) ?></b><small><?= e($a['phone'] ?? '') ?></small></td>
                        <td class="wide"><?= e(mb_strimwidth($a['customer_request'], 0, 110, '...')) ?></td>
                        <td data-label="Handled by"><?= $handler !== '' ? e($handler) : '-' ?></td>
                        <td class="state-cell"><?= staff_state($a['status']) ?></td>
                        <td class="row-links"><a href="<?= url('/sales/appointment.php?id=' . urlencode($a['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="page-empty" data-so-empty hidden>No appointments match your search.</p>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
