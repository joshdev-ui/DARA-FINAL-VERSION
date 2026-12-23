<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/mailer.php';
require_once __DIR__ . '/../partials/icons.php';
$me = require_role('admin');
$title = 'Users';

// ---------- POST: create user or toggle active ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $db = db();

    if ($action === 'create') {
        $first = trim($_POST['first_name'] ?? '');
        $last  = trim($_POST['last_name'] ?? '');
        $email = strtolower(trim($_POST['email'] ?? ''));
        $phone = trim($_POST['phone'] ?? '');
        $role  = $_POST['role'] ?? '';
        $ROLES = ['admin', 'inventory_staff', 'sales_staff', 'delivery_staff', 'upholstery_worker', 'customer'];

        if ($first === '' || $last === '') flash_set('error', 'First and last name are required.');
        elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) flash_set('error', 'Enter a valid email.');
        elseif (!in_array($role, $ROLES, true)) flash_set('error', 'Pick a valid role.');
        elseif ($phone !== '' && !preg_match('/^0\d{10}$/', $phone)) flash_set('error', 'Phone must be 11 digits starting with 0.');
        else {
            $exists = $db->prepare('SELECT 1 FROM users WHERE email = :e');
            $exists->execute(['e' => $email]);
            if ($exists->fetch()) {
                flash_set('error', 'That email is already registered.');
            } else {
                // The system generates the password and emails it to the user
                // (Ch.1/Ch.2). Without an email key configured, the details are
                // shown to the admin once so the account is still usable.
                $pass = bin2hex(random_bytes(5));
                $db->prepare(
                    'INSERT INTO users (role, first_name, last_name, email, phone, password_hash)
                     VALUES (:r, :f, :l, :e, :p, :h)'
                )->execute([
                    'r' => $role, 'f' => $first, 'l' => $last, 'e' => $email,
                    'p' => $phone !== '' ? $phone : null,
                    'h' => hash_password($pass),
                ]);
                security_log('account_create', 'role ' . $role);
                [$subject, $html] = credentials_email($first, $last, $role, $email, $pass);
                [$sent, $info] = send_email($email, $first . ' ' . $last, $subject, $html);
                if ($sent) {
                    flash_set('ok', 'Account created. The password was sent to ' . $email . '.');
                } else {
                    // Email is off or failed: the admin sees the password once and passes it on.
                    flash_set('keep', 'Account created, but the email was not sent. Give these to ' . $first . ' now, they are shown only once. Email: ' . $email . '  Password: ' . $pass);
                }
            }
        }
    }

    if ($action === 'toggle') {
        $uid = $_POST['user_id'] ?? '';
        if (!uuid_ok($uid)) flash_set('error', 'Invalid user.');
        elseif ($uid === $me['id']) flash_set('error', 'You cannot deactivate your own account.');
        else {
            $stmt = $db->prepare('UPDATE users SET is_active = NOT is_active, updated_at = now() WHERE id = :id');
            $stmt->execute(['id' => $uid]);
            if ($stmt->rowCount()) security_log('account_toggle', '', $uid);
            flash_set('ok', $stmt->rowCount() ? 'Account updated.' : 'User not found.');
        }
    }

    redirect('/admin/users.php');
}

$roleFilter = $_GET['role'] ?? '';
$allowedRoles = ['admin', 'sales_staff', 'inventory_staff', 'delivery_staff', 'upholstery_worker', 'customer'];
if (!in_array($roleFilter, $allowedRoles, true)) $roleFilter = '';

$allRows = db()->query(
    'SELECT u.id, u.role, u.first_name, u.last_name, u.email, u.phone, u.is_active, u.created_at,
            (SELECT COUNT(*) FROM orders o WHERE o.customer_id = u.id) AS order_count
       FROM users u ORDER BY u.role, u.created_at'
)->fetchAll();

$totalUsers = count($allRows);
$roleCounts = array_count_values(array_column($allRows, 'role'));

$rows = $roleFilter === ''
    ? $allRows
    : array_values(array_filter($allRows, static fn($r) => $r['role'] === $roleFilter));

$roleNames = [
    'admin'             => 'Admin',
    'sales_staff'       => 'Sales',
    'inventory_staff'   => 'Inventory',
    'delivery_staff'    => 'Delivery',
    'upholstery_worker' => 'Workshop',
    'customer'          => 'Customers',
];

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash" data-so-table-scope data-so-page-size="12">
    <div class="page-top">
        <h1>Users</h1>
        <div class="page-actions">
            <button type="button" class="btn dash-solid" data-toggle-panel="addUser" aria-expanded="false" aria-controls="addUser"><?= icon_plus_circle(18) ?>Add user</button>
        </div>
    </div>

    <form method="post" class="add-panel" id="addUser" hidden>
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="create">
        <h2>Add user</h2>
        <div class="field-row">
            <label>First name<input type="text" name="first_name" required></label>
            <label>Last name<input type="text" name="last_name" required></label>
            <label>Role
                <select name="role" required>
                    <option value="sales_staff">Sales staff</option>
                    <option value="inventory_staff">Inventory staff</option>
                    <option value="delivery_staff">Delivery staff</option>
                    <option value="upholstery_worker">Upholstery worker</option>
                    <option value="admin">Admin</option>
                    <option value="customer">Customer</option>
                </select>
            </label>
            <label>Email<input type="email" name="email" required></label>
            <label>Mobile number (optional)<input type="tel" name="phone" placeholder="09171234567" pattern="0\d{10}" title="11 digits, starting with 0"></label>
        </div>
        <p>The password is made for them and sent by email. If email is not set up, it is shown here once. The email cannot be changed later.</p>
        <div class="page-actions">
            <button type="submit" class="btn dash-solid">Create account</button>
            <button type="button" class="text-link" data-toggle-panel="addUser">Cancel</button>
        </div>
    </form>

    <div class="page-filters">
        <nav class="dash-tabs" aria-label="Role">
            <?php foreach (['' => 'All'] + $roleNames as $key => $word): ?>
                <a href="<?= url('/admin/users.php' . ($key !== '' ? '?role=' . $key : '')) ?>"<?= $roleFilter === $key ? ' class="active" aria-current="page"' : '' ?>><?= $word ?> <span class="n"><?= $key === '' ? $totalUsers : ($roleCounts[$key] ?? 0) ?></span></a>
            <?php endforeach; ?>
        </nav>
        <div class="page-tools"><?= staff_search('Search', 'data-so-search') ?></div>
    </div>

    <?php if (!$rows): ?>
        <p class="page-empty">No accounts with this role.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Name</th><th>Email</th><th>Phone</th><th class="num">Orders</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($rows as $r):
                    $full = $r['first_name'] . ' ' . $r['last_name'];
                    $hay = strtolower($full . ' ' . (real_email($r['email']) ?: 'walk-in') . ' ' . ($r['phone'] ?? '') . ' ' . $r['role'] . ' ' . ($r['is_active'] ? 'active' : 'inactive'));
                ?>
                    <tr data-so-row data-so-haystack="<?= e($hay) ?>">
                        <td><b><?= e($full) ?></b><small><?= label($r['role']) ?></small></td>
                        <td class="wide"><?= e(real_email($r['email']) ?: 'Walk-in, no email') ?></td>
                        <td data-label="Phone"><?= e($r['phone'] ?? '-') ?></td>
                        <td class="num" data-label="Orders"><?= (int) $r['order_count'] ?></td>
                        <td class="state-cell"><?= $r['is_active'] ? staff_state('active') : staff_state('inactive') ?></td>
                        <td class="row-links">
                            <a href="<?= url('/admin/user.php?id=' . urlencode($r['id'])) ?>">View</a>
                            <?php if ($r['id'] === $me['id']): ?>
                                <span class="you">You</span>
                            <?php else: ?>
                                <form method="post"<?= $r['is_active'] ? ' data-confirm="' . e('Deactivate ' . $full . (real_email($r['email']) !== '' ? ' (' . $r['email'] . ')' : '') . '? They will not be able to log in until you activate them again.') . '"' : '' ?>>
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="action" value="toggle">
                                    <input type="hidden" name="user_id" value="<?= e($r['id']) ?>">
                                    <button type="submit"<?= $r['is_active'] ? ' class="is-bad"' : '' ?>><?= $r['is_active'] ? 'Deactivate' : 'Activate' ?></button>
                                </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <p class="page-empty" data-so-empty hidden>No accounts match your search.</p>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
