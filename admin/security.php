<?php
// Security log for the admin: log ins, wrong passwords, blocked attempts and account changes.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_role('admin');
$title = 'Security';

$db = db();
if (!$db->query("SELECT to_regclass('security_events')")->fetchColumn()) {
    $db->exec((string) file_get_contents(__DIR__ . '/../db/schema_v13.sql')); // older database
}

/** Event => plain words. */
$words = [
    'login_ok'              => 'Logged in',
    'login_fail'            => 'Wrong password',
    'login_lockout'         => 'Log in stopped, too many wrong passwords',
    'login_lockout_account' => 'Log in stopped, many tries on one account',
    'login_lockout_ip'      => 'Log in stopped, many tries from one address',
    'password_lockout'      => 'Password check stopped, too many wrong tries',
    'access_denied'         => 'Tried to open a page without access',
    'form_blocked'          => 'Form from another website blocked',
    'rate_limit_signup'     => 'Too many sign ups',
    'rate_limit_book'       => 'Too many bookings',
    'rate_limit_order'      => 'Too many orders',
    'rate_limit_pay'        => 'Too many payment tries',
    'rate_limit_reserve'    => 'Too many reservations',
    'webhook_bad_signature' => 'Fake payment message blocked',
    'payment_webhook'       => 'Online payment confirmed',
    'signup'                => 'New customer account',
    'password_change'       => 'Password changed',
    'phone_change'          => 'Phone number changed',
    'account_create'        => 'Account created',
    'account_toggle'        => 'Account activated or deactivated',
    'account_deactivate'    => 'Deactivated own account',
    'account_withdrawn'     => 'Deleted own data',
    'reservation_approve'   => 'Reservation approved',
    'reservation_reject'    => 'Reservation rejected',
    'ai_ask'                => 'Asked the AI',
];

$tabs = [
    ''       => 'All',
    'alerts' => 'Warnings',
    'logins' => 'Log ins',
];
$groups = [
    ''       => null,
    'alerts' => SECURITY_ALERTS,
    'logins' => ['login_ok', 'login_fail'],
];
$tab = is_string($_GET['show'] ?? null) && isset($tabs[$_GET['show']]) ? $_GET['show'] : '';

$sql = "SELECT s.event, s.detail, s.ip, s.created_at, u.first_name, u.last_name, u.role::text AS role
          FROM security_events s LEFT JOIN users u ON u.id = s.user_id";
$list = $groups[$tab] ?? [];
if ($list) $sql .= ' WHERE s.event IN (' . implode(',', array_fill(0, count($list), '?')) . ')';
$stmt = $db->prepare($sql . ' ORDER BY s.created_at DESC, s.id DESC LIMIT 500');
$stmt->execute($list);
$rows = $stmt->fetchAll();

$day = $db->query("SELECT event, COUNT(*)::int AS n FROM security_events WHERE created_at > now() - interval '24 hours' GROUP BY event")->fetchAll(PDO::FETCH_KEY_PAIR);
$sum = static fn(array $events): int => array_sum(array_intersect_key($day, array_flip($events)));
$alerts = $sum(SECURITY_ALERTS);

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash" data-so-table-scope data-so-page-size="12">
    <h1>Security</h1>

    <section class="dash-figures figures-auto" aria-label="Last 24 hours">
        <a href="<?= url('/admin/security.php?show=alerts') ?>"><?= icon_alert_circle(24) ?><strong<?= $alerts > 0 ? ' class="is-bad"' : '' ?>><?= $alerts ?></strong><span>Warnings, last 24 hours</span></a>
        <div><?= icon_x(24) ?><strong><?= $sum(['login_fail']) ?></strong><span>Wrong passwords</span></div>
        <div><?= icon_check(24) ?><strong><?= $sum(['login_ok']) ?></strong><span>Log ins</span></div>
    </section>

    <div class="page-filters">
        <nav class="dash-tabs" aria-label="Show">
            <?php foreach ($tabs as $key => $word): ?>
                <a href="<?= url('/admin/security.php' . ($key !== '' ? '?show=' . $key : '')) ?>"<?= $tab === $key ? ' class="active" aria-current="page"' : '' ?>><?= $word ?></a>
            <?php endforeach; ?>
        </nav>
        <div class="page-tools"><?= staff_search('Name, event or address', 'data-so-search') ?></div>
    </div>

    <?php if (!$rows): ?>
        <p class="page-empty">Nothing here yet.</p>
    <?php else: ?>
        <div class="table-wrap">
        <table class="plain-table">
            <thead><tr><th>When</th><th>What</th><th>Account</th><th>Internet address</th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r):
                $what = $words[$r['event']] ?? ucfirst(str_replace('_', ' ', $r['event']));
                $bad  = in_array($r['event'], SECURITY_ALERTS, true);
            ?>
                <tr data-so-row>
                    <td class="nowrap"><?= date('M j, Y', strtotime($r['created_at'])) ?><small><?= date('g:i:s A', strtotime($r['created_at'])) ?></small></td>
                    <td><?= $bad ? staff_state('failed', $what) : e($what) ?><?php if ($r['detail']): ?><small><?= e($r['detail']) ?></small><?php endif; ?></td>
                    <td><?php if ($r['first_name'] !== null): ?><b><?= e($r['first_name'] . ' ' . $r['last_name']) ?></b><small><?= label($r['role']) ?></small><?php else: ?>-<?php endif; ?></td>
                    <td data-label="Address"><?= e($r['ip'] ?? '-') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p class="page-empty" data-so-empty hidden>Nothing found.</p>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
