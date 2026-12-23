<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../partials/icons.php';
$me = require_role('admin');

if (!uuid_ok($_GET['id'] ?? null)) {
    stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.');
}
$uid = $_GET['id'];
$db = db();

// ---------- POST: toggle active status ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'toggle') {
        if ($uid === $me['id']) {
            flash_set('error', 'You cannot deactivate your own account.');
        } else {
            $st = $db->prepare('UPDATE users SET is_active = NOT is_active, updated_at = now() WHERE id = :id');
            $st->execute(['id' => $uid]);
            if ($st->rowCount()) security_log('account_toggle', '', $uid);
            flash_set('ok', $st->rowCount() ? 'Account updated.' : 'User not found.');
        }
    }
    redirect('/admin/user.php?id=' . urlencode($uid));
}

// ---------- GET: load user ----------
$uStmt = $db->prepare(
    'SELECT id, role, first_name, last_name, email, phone, is_active, created_at, updated_at
       FROM users
      WHERE id = :id'
);
$uStmt->execute(['id' => $uid]);
$user = $uStmt->fetch(PDO::FETCH_ASSOC);
if (!$user) {
    stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.');
}

$fullName = trim($user['first_name'] . ' ' . $user['last_name']);
$isCustomer = $user['role'] === 'customer';

// ---------- Customer financial summary, orders, payments, reservations, appointments ----------
$finStmt = $db->prepare(
    'SELECT COUNT(o.id)::int AS order_count,
            COALESCE(SUM(t.total_due + t.damage_penalty), 0)::float AS total_billed,
            COALESCE(SUM(t.damage_penalty), 0)::float AS total_penalty,
            COALESCE(SUM(t.amount_paid), 0)::float AS total_paid,
            COALESCE(SUM(t.balance_due) FILTER (WHERE o.status NOT IN (\'cancelled\', \'failed\')), 0)::float AS total_balance,
            COUNT(*) FILTER (WHERE t.payment_status IN (\'unpaid\', \'partial\'))::int AS open_bills
       FROM orders o
       LEFT JOIN transactions t ON t.order_id = o.id
      WHERE o.customer_id = :uid'
);
$finStmt->execute(['uid' => $uid]);
$fin = $finStmt->fetch(PDO::FETCH_ASSOC) ?: [
    'order_count' => 0, 'total_billed' => 0.0, 'total_penalty' => 0.0,
    'total_paid' => 0.0, 'total_balance' => 0.0, 'open_bills' => 0,
];

$ordersStmt = $db->prepare(
    "SELECT o.id, o.business, o.order_type, o.fulfillment_method, o.status, o.failure_reason, o.created_at,
            COALESCE(t.total_due, 0)::float AS total_due,
            COALESCE(t.damage_penalty, 0)::float AS damage_penalty,
            COALESCE(t.amount_paid, 0)::float AS amount_paid,
            COALESCE(t.balance_due, 0)::float AS balance_due,
            COALESCE(t.payment_status::text, 'unpaid') AS payment_status,
            (SELECT string_agg(oi.quantity || ' ' || i.name, ', ' ORDER BY i.name)
               FROM order_items oi JOIN items i ON i.id = oi.item_id
              WHERE oi.order_id = o.id) AS items_summary
       FROM orders o
       LEFT JOIN transactions t ON t.order_id = o.id
      WHERE o.customer_id = :uid
      ORDER BY o.created_at DESC"
);
$ordersStmt->execute(['uid' => $uid]);
$orders = $ordersStmt->fetchAll(PDO::FETCH_ASSOC);

$payStmt = $db->prepare(
    'SELECT p.id, p.paid_at, p.payment_type, p.payment_method, p.amount::float AS amount,
            p.receipt_number, p.gateway, p.status, o.id AS order_id
       FROM payments p
       JOIN transactions t ON t.id = p.transaction_id
       JOIN orders o ON o.id = t.order_id
      WHERE o.customer_id = :uid
      ORDER BY p.paid_at DESC'
);
$payStmt->execute(['uid' => $uid]);
$payments = $payStmt->fetchAll(PDO::FETCH_ASSOC);

$resStmt = $db->prepare(
    "SELECT r.id, r.start_date, r.end_date, r.status, r.total_cost::float AS total_cost, r.created_at,
            (SELECT string_agg(ri.quantity || ' ' || i.name, ', ' ORDER BY i.name)
               FROM reservation_items ri JOIN items i ON i.id = ri.item_id
              WHERE ri.reservation_id = r.id) AS items_summary
       FROM reservations r
      WHERE r.customer_id = :uid
      ORDER BY r.created_at DESC"
);
$resStmt->execute(['uid' => $uid]);
$reservations = $resStmt->fetchAll(PDO::FETCH_ASSOC);

$apptStmt = $db->prepare(
    'SELECT a.id, a.appointment_date, a.status, a.customer_request,
            h.first_name AS h_first, h.last_name AS h_last
       FROM appointments a
       LEFT JOIN users h ON h.id = a.handled_by
      WHERE a.customer_id = :uid
      ORDER BY a.appointment_date DESC'
);
$apptStmt->execute(['uid' => $uid]);
$appointments = $apptStmt->fetchAll(PDO::FETCH_ASSOC);

// ---------- Staff activity counts (when viewing a staff account) ----------
$staffStats = null;
$handledOrders = [];
$handledAppts = [];
if (!$isCustomer) {
    $stOrders = $db->prepare('SELECT COUNT(*)::int FROM orders WHERE handled_by = :uid');
    $stOrders->execute(['uid' => $uid]);
    $stAppts = $db->prepare('SELECT COUNT(*)::int FROM appointments WHERE handled_by = :uid');
    $stAppts->execute(['uid' => $uid]);
    $stRes = $db->prepare('SELECT COUNT(*)::int FROM reservations WHERE handled_by = :uid');
    $stRes->execute(['uid' => $uid]);
    $stLogs = $db->prepare('SELECT COUNT(*)::int FROM inventory_logs WHERE changed_by = :uid');
    $stLogs->execute(['uid' => $uid]);
    $stTrips = $db->prepare('SELECT COUNT(*)::int FROM deliveries WHERE delivered_by = :uid');
    $stTrips->execute(['uid' => $uid]);

    $staffStats = [
        'orders' => (int) $stOrders->fetchColumn(),
        'appointments' => (int) $stAppts->fetchColumn(),
        'reservations' => (int) $stRes->fetchColumn(),
        'inv_logs' => (int) $stLogs->fetchColumn(),
        'trips' => (int) $stTrips->fetchColumn(),
    ];

    $hoStmt = $db->prepare(
        "SELECT o.id, o.business, o.order_type, o.status, o.created_at,
                c.first_name || ' ' || c.last_name AS customer_name,
                COALESCE(t.total_due + t.damage_penalty, 0)::float AS total_owed
           FROM orders o
           JOIN users c ON c.id = o.customer_id
           LEFT JOIN transactions t ON t.order_id = o.id
          WHERE o.handled_by = :uid
          ORDER BY o.created_at DESC LIMIT 15"
    );
    $hoStmt->execute(['uid' => $uid]);
    $handledOrders = $hoStmt->fetchAll(PDO::FETCH_ASSOC);

    $haStmt = $db->prepare(
        "SELECT a.id, a.appointment_date, a.status, a.customer_request,
                c.first_name || ' ' || c.last_name AS customer_name
           FROM appointments a
           JOIN users c ON c.id = a.customer_id
          WHERE a.handled_by = :uid
          ORDER BY a.appointment_date DESC LIMIT 15"
    );
    $haStmt->execute(['uid' => $uid]);
    $handledAppts = $haStmt->fetchAll(PDO::FETCH_ASSOC);
}

require_once __DIR__ . '/../partials/staff_ui.php';

$day  = static fn(?string $t): string => $t ? date('M j, Y', strtotime($t)) : '-';
$time = static fn(?string $t): string => $t ? date('M j, Y', strtotime($t)) . '<small>' . date('g:i A', strtotime($t)) . '</small>' : '-';
$code = static fn(string $id): string => '#' . strtoupper(substr($id, 0, 8));
$shop = static fn(string $b): string => $b === 'rental' ? 'Rentals' : 'Upholstery';

$title = $fullName;
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <a class="back-link" href="<?= url('/admin/users.php') ?>"><?= icon_arrow_right(18) ?><span>Users</span></a>
    <div class="page-top">
        <h1><?= e($fullName) ?></h1>
        <div class="page-actions">
            <?= staff_state($user['is_active'] ? 'active' : 'inactive') ?>
            <?php if ($user['id'] === $me['id']): ?>
                <a class="text-link" href="<?= url('/profile.php') ?>">My account</a>
            <?php else: ?>
                <form method="post"<?= $user['is_active'] ? ' data-confirm="' . e('Deactivate ' . $fullName . (real_email($user['email']) !== '' ? ' (' . $user['email'] . ')' : '') . '? They will not be able to log in until you activate them again.') . '"' : '' ?>>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="toggle">
                    <button class="text-link<?= $user['is_active'] ? ' is-bad' : '' ?>" type="submit"><?= $user['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <dl class="facts facts-row">
        <div><?= icon_user_round(22) ?><dt>Role</dt><dd><?= label($user['role']) ?></dd></div>
        <div><?= icon_mail(22) ?><dt>Email</dt><dd><?= e(real_email($user['email']) ?: 'Walk-in, no email') ?></dd></div>
        <?php if (!empty($user['phone'])): ?><div><?= icon_phone(22) ?><dt>Phone</dt><dd><?= e($user['phone']) ?></dd></div><?php endif; ?>
        <div><?= icon_calendar_days(22) ?><dt>Joined</dt><dd><?= $day($user['created_at']) ?></dd></div>
    </dl>

    <?php if ($isCustomer || $fin['order_count'] > 0 || $reservations || $appointments): ?>
        <section class="dash-figures figures-auto" aria-label="Summary">
            <div><?= icon_shopping_bag(24) ?><strong><?= (int) $fin['order_count'] ?></strong><span>Orders</span></div>
            <div><?= icon_wallet(24) ?><strong><?= money($fin['total_paid']) ?></strong><span>Paid</span></div>
            <div><?= icon_alert_circle(24) ?><strong<?= (float) $fin['total_balance'] > 0 ? ' class="is-bad"' : '' ?>><?= money($fin['total_balance']) ?></strong><span>Unpaid</span></div>
            <?php if ((float) $fin['total_penalty'] > 0): ?>
                <div><?= icon_hammer(24) ?><strong><?= money($fin['total_penalty']) ?></strong><span>Damage charges</span></div>
            <?php endif; ?>
        </section>

        <section class="report-part" data-so-table-scope data-so-page-size="8" data-so-page-resize="false">
            <h2><?= icon_shopping_bag(22) ?>Orders</h2>
            <?php if (!$orders): ?><p class="page-empty">No orders yet.</p><?php else: ?>
            <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Date</th><th>Items</th><th>Shop</th><th>Status</th><th class="num">Total</th><th class="num">Unpaid</th></tr></thead>
                <tbody>
                <?php foreach ($orders as $o): $bal = in_array($o['status'], ['cancelled', 'failed'], true) ? 0.0 : (float) $o['balance_due']; ?>
                    <tr data-so-row>
                        <td class="nowrap"><?= $day($o['created_at']) ?><small><?= $code($o['id']) ?></small></td>
                        <td class="wide"><?= $o['items_summary'] ? e($o['items_summary']) : '-' ?>
                            <?php if ((float) $o['damage_penalty'] > 0): ?><small>Includes <?= money($o['damage_penalty']) ?> for damage</small><?php endif; ?>
                            <?php if (!empty($o['failure_reason'])): ?><small class="is-bad"><?= e($o['failure_reason']) ?></small><?php endif; ?></td>
                        <td data-label="Shop"><?= $shop($o['business']) ?></td>
                        <td class="state-cell"><?= staff_state($o['status']) ?></td>
                        <td class="num" data-label="Total"><b><?= money((float) $o['total_due'] + (float) $o['damage_penalty']) ?></b></td>
                        <td class="num" data-label="Unpaid"><?= $bal > 0 ? '<b class="is-bad">' . money($bal) . '</b>' : '-' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>

        <?php if ($payments): ?>
        <section class="report-part" data-so-table-scope data-so-page-size="8" data-so-page-resize="false">
            <h2><?= icon_wallet(22) ?>Payments</h2>
            <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Date</th><th>Receipt</th><th>Order</th><th>For</th><th>Paid by</th><th>Status</th><th class="num">Amount</th></tr></thead>
                <tbody>
                <?php foreach ($payments as $p): ?>
                    <tr data-so-row>
                        <td class="nowrap"><?= $time($p['paid_at']) ?></td>
                        <td data-label="Receipt"><?= e($p['receipt_number'] ?: '-') ?></td>
                        <td data-label="Order"><?= $code($p['order_id']) ?></td>
                        <td data-label="For"><?= label($p['payment_type']) ?></td>
                        <td data-label="Paid by"><?= strtolower($p['payment_method']) === 'gcash' ? 'GCash' : label($p['payment_method']) ?></td>
                        <td class="state-cell"><?= staff_state($p['status'], $p['status'] === 'succeeded' ? 'Paid' : null) ?></td>
                        <td class="num" data-label="Amount"><b><?= money($p['amount']) ?></b></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($reservations): ?>
        <section class="report-part" data-so-table-scope data-so-page-size="8" data-so-page-resize="false">
            <h2><?= icon_calendar_days(22) ?>Rentals</h2>
            <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Dates</th><th>Items</th><th>Status</th><th class="num">Total</th></tr></thead>
                <tbody>
                <?php foreach ($reservations as $res): ?>
                    <tr data-so-row>
                        <td class="nowrap"><?= $res['start_date'] === $res['end_date'] ? $day($res['start_date']) : $day($res['start_date']) . ' to ' . $day($res['end_date']) ?></td>
                        <td class="wide"><?= $res['items_summary'] ? e($res['items_summary']) : '-' ?></td>
                        <td class="state-cell"><?= staff_state($res['status']) ?></td>
                        <td class="num" data-label="Total"><b><?= money($res['total_cost']) ?></b></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </section>
        <?php endif; ?>

        <?php if ($appointments): ?>
        <section class="report-part">
            <h2><?= icon_clock_3(22) ?>Appointments</h2>
            <table class="plain-table" data-no-paginate>
                <thead><tr><th>When</th><th>Request</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($appointments as $ap): ?>
                    <tr>
                        <td class="nowrap"><?= $time($ap['appointment_date']) ?></td>
                        <td class="wide"><?= e(mb_strimwidth($ap['customer_request'], 0, 110, '...')) ?></td>
                        <td class="state-cell"><?= staff_state($ap['status']) ?></td>
                        <td class="row-links"><a href="<?= url('/sales/appointment.php?id=' . urlencode($ap['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
        <?php endif; ?>
    <?php endif; ?>

    <?php if (!$isCustomer && $staffStats): ?>
        <section class="dash-figures figures-auto" aria-label="Work done">
            <div><?= icon_shopping_bag(24) ?><strong><?= $staffStats['orders'] ?></strong><span>Orders handled</span></div>
            <div><?= icon_clock_3(24) ?><strong><?= $staffStats['appointments'] ?></strong><span>Appointments handled</span></div>
            <div><?= icon_calendar_days(24) ?><strong><?= $staffStats['reservations'] ?></strong><span>Rentals handled</span></div>
            <div><?= icon_package(24) ?><strong><?= $staffStats['inv_logs'] ?></strong><span>Stock changes</span></div>
            <div><?= icon_truck(24) ?><strong><?= $staffStats['trips'] ?></strong><span>Deliveries</span></div>
        </section>

        <?php if ($handledOrders): ?>
        <section class="report-part">
            <h2><?= icon_shopping_bag(22) ?>Latest orders handled</h2>
            <table class="plain-table" data-no-paginate>
                <thead><tr><th>Date</th><th>Customer</th><th>Shop</th><th>Status</th><th class="num">Total</th></tr></thead>
                <tbody>
                <?php foreach ($handledOrders as $ho): ?>
                    <tr>
                        <td class="nowrap"><?= $day($ho['created_at']) ?><small><?= $code($ho['id']) ?></small></td>
                        <td><b><?= e($ho['customer_name']) ?></b></td>
                        <td data-label="Shop"><?= $shop($ho['business']) ?></td>
                        <td class="state-cell"><?= staff_state($ho['status']) ?></td>
                        <td class="num" data-label="Total"><b><?= money($ho['total_owed']) ?></b></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
        <?php endif; ?>

        <?php if ($handledAppts): ?>
        <section class="report-part">
            <h2><?= icon_clock_3(22) ?>Latest appointments handled</h2>
            <table class="plain-table" data-no-paginate>
                <thead><tr><th>When</th><th>Customer</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($handledAppts as $ha): ?>
                    <tr>
                        <td class="nowrap"><?= $time($ha['appointment_date']) ?></td>
                        <td><b><?= e($ha['customer_name']) ?></b></td>
                        <td class="state-cell"><?= staff_state($ha['status']) ?></td>
                        <td class="row-links"><a href="<?= url('/sales/appointment.php?id=' . urlencode($ha['id'])) ?>">Open</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </section>
        <?php endif; ?>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
