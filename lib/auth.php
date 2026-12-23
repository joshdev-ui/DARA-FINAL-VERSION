<?php
// Session-based authentication against the v8 users table.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

// Signed-in users are logged out after this long without activity (OWASP A07).
const SESSION_IDLE_SECONDS = 1800;
// And after this long in any case, even when the page is used all the time.
const SESSION_MAX_SECONDS = 43200;

if (session_status() === PHP_SESSION_NONE) {
    // Reject session ids the server did not issue, and keep session data long
    // enough that SESSION_IDLE_SECONDS, not garbage collection, decides expiry.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', (string) (SESSION_IDLE_SECONDS + 600));
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => is_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function attempt_login(string $email, string $password): bool
{
    $stmt = db()->prepare('SELECT * FROM users WHERE email = :email AND is_active = TRUE');
    $stmt->execute(['email' => strtolower(trim($email))]);
    $user = $stmt->fetch();

    // An unknown email takes as long as a wrong password, so the time does not tell which emails exist.
    $ok = password_verify($password, $user['password_hash'] ?? '$2y$12$jbPRr6jDtCzF6uHzzV2dCOjCbgQnJU2Se6T7H0sJ2RDJalYEbkkYm');
    if (!$user || !$ok) return false;

    $hash = $user['password_hash'];
    if (password_needs_rehash($hash, PASSWORD_BCRYPT, ['cost' => PASSWORD_COST])) {
        $hash = hash_password($password); // older accounts get the stronger setting
        db()->prepare('UPDATE users SET password_hash = :h WHERE id = :id')->execute(['h' => $hash, 'id' => $user['id']]);
    }
    start_user_session($user['id'], $user['role'], $hash);
    return true;
}

/** Starts a fresh session for this account. */
function start_user_session(string $userId, string $role, string $passwordHash): void
{
    session_regenerate_id(true); // prevents session fixation
    $_SESSION['user_id']       = $userId;
    $_SESSION['role']          = $role;
    $_SESSION['last_activity'] = time();
    $_SESSION['started_at']    = time();
    $_SESSION['pw_mark']       = password_mark($passwordHash);
    unset($_SESSION['csrf_token']);
}

/**
 * Checks the current password before a sensitive change.
 * Returns null when it is right, or the message to show. Stops guessing after 5 wrong tries.
 */
function wrong_password_message(string $userId, mixed $password): ?string
{
    $bucket = 'pwcheck:' . $userId;
    if (!rate_limit_check($bucket, 5, 600, false)) {
        security_log('password_lockout');
        return 'Too many wrong passwords. Please wait 10 minutes.';
    }
    $row = db()->prepare('SELECT password_hash FROM users WHERE id = :id');
    $row->execute(['id' => $userId]);
    if (is_string($password) && password_verify($password, (string) $row->fetchColumn())) return null;
    rate_limit_check($bucket, 5, 600);
    return 'Your current password is not correct.';
}

function logout(): void
{
    $_SESSION = [];
    session_destroy();
}

// Returns the logged-in user row (fresh from DB) or null for guests.
function current_user(): ?array
{
    static $user = false;
    if ($user === false) {
        $user = null;
        if (!empty($_SESSION['user_id'])) {
            // End the session after too long without activity.
            $last = (int) ($_SESSION['last_activity'] ?? 0);
            $idle = $last > 0 && time() - $last > SESSION_IDLE_SECONDS;
            $_SESSION['started_at'] ??= time();
            if ($idle || time() - (int) $_SESSION['started_at'] > SESSION_MAX_SECONDS) {
                logout();
                session_start(); // fresh, empty session so the notice survives the redirect
                flash_set('ok', $idle ? 'You were signed out after 30 minutes of inactivity.' : 'Please log in again.');
                return null;
            }
            $_SESSION['last_activity'] = time();
            $stmt = db()->prepare(
                'SELECT id, role, first_name, last_name, email, phone, password_hash
                   FROM users WHERE id = :id AND is_active = TRUE'
            );
            $stmt->execute(['id' => $_SESSION['user_id']]);
            $user = $stmt->fetch() ?: null;
            if ($user) {
                // The password was changed somewhere else: this older session ends.
                $mark = password_mark($user['password_hash']);
                unset($user['password_hash']);
                if (!hash_equals($_SESSION['pw_mark'] ??= $mark, $mark)) {
                    logout();
                    session_start();
                    flash_set('ok', 'Your password was changed. Please log in again.');
                    $user = null;
                }
            }
        }
    }
    return $user;
}

function require_login(): array
{
    if (!headers_sent()) {
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
    }
    $u = current_user();
    if (!$u) {
        redirect('/login.php');
    }
    return $u;
}

function require_role(string ...$roles): array
{
    $u = require_login();
    if (!in_array($u['role'], $roles, true)) {
        security_log('access_denied', $_SERVER['SCRIPT_NAME'] ?? '');
        stop_page(403, 'No access', 'Your account cannot open this page.');
    }
    return $u;
}

function home_for(string $role): string
{
    return match ($role) {
        'admin'             => '/admin/dashboard.php',
        'inventory_staff'   => '/inventory/dashboard.php',
        'sales_staff'       => '/sales/dashboard.php',
        'delivery_staff'    => '/delivery/dashboard.php',
        'upholstery_worker' => '/worker/dashboard.php',
        default             => '/',
    };
}
