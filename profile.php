<?php
// My Account - every logged-in user can update their phone number and
// change their password, and deactivate (archive) their own account.
// Email is read-only here: only the Admin changes a user's email (admin/users.php).
// Names are limited the same way: only Admin edits another user's name.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';
$me = require_login();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $db = db();

    if ($action === 'profile') {
        // Only the phone number is editable. Changing it requires the current
        // password, so someone using an open session cannot swap the number
        // that receives SMS notifications.
        $phone = trim($_POST['phone'] ?? '');
        $cur   = $_POST['current_password'] ?? '';
        $wrong = wrong_password_message($me['id'], $cur);

        if ($wrong) {
            flash_set('error', $wrong . ' The phone number was not changed.');
        } elseif ($phone !== '' && !preg_match('/^0\d{10}$/', $phone)) {
            flash_set('error', 'Phone must be 11 digits starting with 0 (e.g. 09171234567).');
        } else {
            $db->prepare('UPDATE users SET phone = :p, updated_at = now() WHERE id = :id')
               ->execute(['p' => $phone !== '' ? $phone : null, 'id' => $me['id']]);
            security_log('phone_change');
            flash_set('ok', 'Profile updated.');
        }
        redirect('/profile.php');
    }

    if ($action === 'password') {
        $cur = $_POST['current_password'] ?? '';
        $new = $_POST['new_password'] ?? '';
        $new2 = $_POST['new_password2'] ?? '';
        $wrong = wrong_password_message($me['id'], $cur);

        if ($wrong) {
            flash_set('error', $wrong);
        } elseif (!is_string($new) || ($weak = password_problem($new, $me['first_name'], $me['last_name'], $me['email']))) {
            flash_set('error', $weak ?? 'Type a new password.');
        } elseif ($new !== $new2) {
            flash_set('error', 'The new passwords do not match.');
        } else {
            $db->prepare('UPDATE users SET password_hash = :h, updated_at = now() WHERE id = :id')
               ->execute(['h' => $hash = hash_password($new), 'id' => $me['id']]);
            start_user_session($me['id'], $me['role'], $hash); // stays logged in here, all other devices are logged out
            security_log('password_change');
            flash_set('ok', 'Password changed. Other devices were logged out.');
        }
        redirect('/profile.php');
    }

    if ($action === 'deactivate') {
        $admins = (int) $db->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = TRUE")->fetchColumn();
        if ($me['role'] === 'admin' && $admins <= 1) {
            flash_set('error', 'You are the only active admin - appoint another admin before deactivating yourself.');
        } else {
            $db->prepare('UPDATE users SET is_active = FALSE, updated_at = now() WHERE id = :id')
               ->execute(['id' => $me['id']]);
            security_log('account_deactivate');
            logout();
            session_start();
            flash_set('ok', 'Your account has been deactivated and archived. Contact the owner to reactivate it.');
            redirect('/login.php');
        }
        redirect('/profile.php');
    }

    if ($action === 'withdraw') {
        $cur = $_POST['current_password'] ?? '';
        $wrong = wrong_password_message($me['id'], $cur);

        $admins = (int) $db->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = TRUE")->fetchColumn();
        if ($me['role'] === 'admin' && $admins <= 1) {
            flash_set('error', 'You are the only active admin - appoint another admin before withdrawing your account.');
            redirect('/profile.php');
        }
        if ($wrong) {
            flash_set('error', $wrong . ' Your account was not changed.');
            redirect('/profile.php');
        }

        $hasAnonCol = (bool) $db->query(
            "SELECT 1 FROM information_schema.columns
              WHERE table_schema = 'public' AND table_name = 'users' AND column_name = 'anonymized_at'"
        )->fetchColumn();

        $anonEmail = 'withdrawn-' . substr(str_replace('-', '', (string) $me['id']), 0, 12) . '@anonymized.local';
        $randomHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT);

        $db->beginTransaction();
        try {
            $sql = $hasAnonCol
                ? "UPDATE users
                      SET first_name = 'Withdrawn', last_name = 'User', email = :email,
                          phone = NULL, password_hash = :hash, is_active = FALSE,
                          anonymized_at = now(), updated_at = now()
                    WHERE id = :id"
                : "UPDATE users
                      SET first_name = 'Withdrawn', last_name = 'User', email = :email,
                          phone = NULL, password_hash = :hash, is_active = FALSE,
                          updated_at = now()
                    WHERE id = :id";

            $db->prepare($sql)->execute([
                'email' => $anonEmail,
                'hash'  => $randomHash,
                'id'    => $me['id'],
            ]);

            // Remove notification copies that may contain personal details.
            $db->prepare('DELETE FROM notifications WHERE user_id = :id')
               ->execute(['id' => $me['id']]);

            // The security log keeps what happened, but not from which address.
            if ($db->query("SELECT to_regclass('security_events')")->fetchColumn()) {
                $db->prepare('UPDATE security_events SET ip = NULL WHERE user_id = :id')->execute(['id' => $me['id']]);
            }

            // Scrub recipient PII on any delivery records linked to this user's orders.
            $db->prepare(
                "UPDATE delivery_orders
                    SET recipient_name = 'Withdrawn User',
                        address = '[Anonymized]',
                        nearest_landmark = NULL,
                        contact_number = '00000000000',
                        contact_person = NULL,
                        updated_at = now()
                  WHERE order_id IN (SELECT id FROM orders WHERE customer_id = :id)"
            )->execute(['id' => $me['id']]);

            $db->commit();
        } catch (Throwable $ex) {
            $db->rollBack();
            throw $ex;
        }

        security_log('account_withdrawn');
        logout();
        session_start();
        flash_set('ok', 'Your account has been withdrawn and your personal information has been permanently anonymized.');
        redirect('/login.php');
    }

    flash_set('error', 'Unknown action.');
    redirect('/profile.php');
}

$title = 'My account';
require __DIR__ . '/partials/head.php';
?>
<div class="admin-shell dash account-page">
    <h1>My account</h1>
    <dl class="facts facts-row">
        <div><?= icon_user_round(22) ?><dt>Name</dt><dd><?= e($me['first_name'] . ' ' . $me['last_name']) ?></dd></div>
        <div><?= icon_mail(22) ?><dt>Email</dt><dd><?= e($me['email']) ?></dd></div>
        <div><?= icon_phone(22) ?><dt>Mobile number</dt><dd><?= e($me['phone'] ?? '') ?: '-' ?></dd></div>
    </dl>
    <p class="account-note">Your name and email cannot be changed.</p>

    <div class="account-forms">
        <form method="post" class="plain-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="profile">
            <h2><?= icon_phone(22) ?>Mobile number</h2>
            <label>Mobile number<input type="tel" name="phone" placeholder="09171234567" pattern="0\d{10}" title="11 digits, starting with 0" value="<?= e($me['phone'] ?? '') ?>"></label>
            <label>Current password<input type="password" name="current_password" required autocomplete="current-password"></label>
            <button class="btn dash-solid" type="submit">Save number</button>
        </form>

        <form method="post" class="plain-form">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="password">
            <h2><?= icon_lock(22) ?>Password</h2>
            <label>Current password<input type="password" name="current_password" required autocomplete="current-password"></label>
            <label>New password<input type="password" name="new_password" required minlength="8" autocomplete="new-password"><small>At least 8 characters</small></label>
            <label>New password again<input type="password" name="new_password2" required minlength="8" autocomplete="new-password"></label>
            <button class="btn dash-solid" type="submit">Change password</button>
        </form>

        <form method="post" class="plain-form" data-confirm="Deactivate your account? You will be logged out.">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="deactivate">
            <h2><?= icon_log_out(22) ?>Deactivate account</h2>
            <p>You will not be able to log in. Your orders and rentals are kept. The shop owner can open your account again.</p>
            <button class="text-link is-bad" type="submit">Deactivate my account</button>
        </form>

        <form method="post" class="plain-form" data-confirm="Delete your personal data for good? This cannot be undone.">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="withdraw">
            <h2><?= icon_x(22) ?>Delete my data</h2>
            <p>You can withdraw at any time, with no penalty and no loss of benefits. This removes your name, email, mobile number, delivery details and messages for good. Order records stay, without your name. <a href="<?= url('/privacy.php') ?>">Data privacy</a></p>
            <label>Current password<input type="password" name="current_password" required autocomplete="current-password"></label>
            <button class="text-link is-bad" type="submit">Delete my data</button>
        </form>
    </div>
    <?php if ($me['role'] === 'customer'): ?>
        <form method="post" action="<?= url('/logout.php') ?>" class="account-logout">
            <?= csrf_field() ?>
            <button type="submit" class="text-link"><?= icon_log_out(18) ?><span>Log out</span></button>
        </form>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/partials/foot.php'; ?>
