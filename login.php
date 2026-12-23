<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';

header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Simple file-backed per-IP+email throttle: max 5 failed attempts in 10 minutes, then 2-minute cooldown.
function login_throttle_file(string $email): string
{
    $ip = client_ip();
    return rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR
        . 'dara_login_' . hash('sha256', $ip . '|' . strtolower(trim($email))) . '.json';
}

function login_throttle_remaining(string $email): int
{
    $path = login_throttle_file($email);
    if (!is_file($path)) return 0;
    $data = json_decode((string) @file_get_contents($path), true);
    if (!is_array($data)) return 0;
    $lockedUntil = (int) ($data['locked_until'] ?? 0);
    return $lockedUntil > time() ? ($lockedUntil - time()) : 0;
}

function login_throttle_record(string $email, bool $ok): void
{
    $path = login_throttle_file($email);
    if ($ok) {
        @unlink($path);
        return;
    }
    $now = time();
    $data = is_file($path) ? json_decode((string) @file_get_contents($path), true) : null;
    $attempts = is_array($data['attempts'] ?? null)
        ? array_values(array_filter($data['attempts'], fn($ts) => is_int($ts) && ($now - $ts) < 600))
        : [];
    $attempts[] = $now;
    $lockedUntil = count($attempts) >= 5 ? ($now + 120) : 0;
    @file_put_contents($path, json_encode(['attempts' => $attempts, 'locked_until' => $lockedUntil]), LOCK_EX);
}

$error = '';
$isAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    // Only strings are accepted: anything else in place of a field counts as empty.
    $postedLoginEmail = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';
    $postedPassword   = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $waitSecs = login_throttle_remaining($postedLoginEmail);
    // Also slow down guessing from many devices (one account) and trying many accounts (one address).
    $accountKey = 'login-account:' . strtolower(trim($postedLoginEmail));
    $addressKey = 'login-address:' . client_ip();
    $find = db()->prepare('SELECT id FROM users WHERE email = :e');
    $find->execute(['e' => mb_substr(strtolower(trim($postedLoginEmail)), 0, 255)]);
    $triedId = $find->fetchColumn() ?: null;
    if (!rate_limit_check($accountKey, 20, 900, false) || !rate_limit_check($addressKey, 40, 900, false)) {
        security_log(rate_limit_check($accountKey, 20, 900, false) ? 'login_lockout_ip' : 'login_lockout_account', '', $triedId);
        $error = 'Too many failed login attempts. Please wait 15 minutes and try again.';
    } elseif ($waitSecs > 0) {
        security_log('login_lockout', '', $triedId);
        $error = "Too many failed login attempts. Please wait {$waitSecs} seconds and try again.";
    } elseif (attempt_login($postedLoginEmail, $postedPassword)) {
        login_throttle_record($postedLoginEmail, true);
        $u = current_user();
        security_log('login_ok');
        // Return to a local page the user was sent away from (e.g. back from GCash).
        // Only same-site paths starting with "/" are honored - never an external URL.
        $after = $_SESSION['after_login'] ?? null;
        unset($_SESSION['after_login']);
        // Don't overwrite a flash that is already waiting (e.g. a payment confirmation).
        if (empty($_SESSION['flash'])) {
            flash_set('ok', 'Welcome back, ' . $u['first_name'] . '!');
        }
        $dest = ($after && str_starts_with($after, '/') && !str_starts_with($after, '//'))
            ? $after
            : home_for($u['role']);
        if ($isAjax) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true, 'redirect' => url($dest)]);
            exit;
        }
        redirect($dest);
    } else {
        login_throttle_record($postedLoginEmail, false);
        rate_limit_check($accountKey, 20, 900);
        rate_limit_check($addressKey, 40, 900);
        security_log('login_fail', $triedId ? '' : 'unknown email', $triedId);
        $error = 'Wrong email or password, or the account is deactivated.';
    }

    if ($isAjax) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => $error]);
        exit;
    }
}

$title = 'Log in';
$loggedInUser = current_user();
if ($loggedInUser && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect(home_for($loggedInUser['role']));
}
// Refill the email box after a failed attempt; only plain text is ever echoed back.
$postedEmail = is_string($_POST['email'] ?? null) ? $_POST['email'] : '';

require __DIR__ . '/partials/head.php';
?>
<section class="auth-stage" aria-labelledby="login-title">
    <div class="auth-shell">
        <div class="auth-visual">
            <img class="auth-visual-photo"
                 src="<?= url('/assets/images/5974344.jpg') ?>"
                 alt="Craftsman sanding a wooden frame in the workshop"
                 loading="eager">
        </div>

        <div class="auth-panel">
            <div class="auth-panel-head">
                <h1 id="login-title">Log in</h1>
            </div>

            <?php if ($loggedInUser): ?>
            <div class="auth-session-banner" role="status">
                <div class="auth-session-text">
                    <strong>Signed in as <?= e($loggedInUser['first_name'] . ' ' . $loggedInUser['last_name']) ?></strong>
                    <span><?= e($loggedInUser['email']) ?></span>
                </div>
                <div class="auth-session-actions">
                    <a class="auth-session-link" href="<?= url(home_for($loggedInUser['role'])) ?>">Go to workspace</a>
                    <form method="post" action="<?= url('/logout.php') ?>" class="inline-logout">
                        <?= csrf_field() ?>
                        <button type="submit" class="auth-session-logout">Log out</button>
                    </form>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($error): ?>
            <div class="auth-alert" id="login-error" role="alert" aria-live="assertive">
                <span class="auth-alert-icon"><?= icon_alert_circle(18) ?></span>
                <span><?= e($error) ?></span>
            </div>
            <?php endif; ?>

            <form method="post" class="auth-form" data-auth-form data-login-form>
                <?= csrf_field() ?>

                <div class="auth-field">
                    <label class="auth-label" for="login-email">Email address</label>
                    <div class="auth-input-wrap<?= $error ? ' is-invalid' : '' ?>">
                        <input
                            id="login-email"
                            type="email"
                            name="email"
                            required
                            autocomplete="email"
                            inputmode="email"
                            autocapitalize="none"
                            spellcheck="false"
                            placeholder="you@example.com"
                            value="<?= e($postedEmail) ?>"
                            <?= $error ? 'aria-invalid="true" aria-describedby="login-error"' : '' ?>
                            <?= $postedEmail === '' ? 'autofocus' : '' ?>>
                    </div>
                </div>

                <div class="auth-field">
                    <div class="auth-label-row">
                        <label class="auth-label" for="login-password">Password</label>
                        <span class="auth-capslock" data-capslock-hint role="status" hidden>Caps Lock is on</span>
                    </div>
                    <div class="auth-input-wrap<?= $error ? ' is-invalid' : '' ?>">
                        <input
                            id="login-password"
                            type="password"
                            name="password"
                            required
                            autocomplete="current-password"
                            placeholder="Your password"
                            <?= $error ? 'aria-invalid="true" aria-describedby="login-error"' : '' ?>
                            <?= $postedEmail !== '' ? 'autofocus' : '' ?>>
                        <button
                            type="button"
                            class="auth-pass-toggle"
                            data-pass-toggle="login-password"
                            aria-label="Show password"
                            aria-pressed="false">
                            <span class="auth-eye-show"><?= icon_eye(18) ?></span>
                            <span class="auth-eye-hide" hidden><?= icon_eye_off(18) ?></span>
                        </button>
                    </div>
                </div>

                <button type="submit" class="auth-submit" data-submit-btn>
                    <span class="auth-submit-label">Log in</span>
                </button>
            </form>

            <div class="auth-footer">
                <?php if (!$loggedInUser): ?>
                <p class="auth-switch">
                    <a href="<?= url('/register.php') ?>">Create an account</a>
                </p>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>
<?php require __DIR__ . '/partials/foot.php'; ?>
