<?php
// Security layer used by every page (loaded by lib/helpers.php). OWASP Top 10:2025.
// Browser rules (headers), limits against password guessing, password rules,
// the security log that the admin can read, and safe error pages.

/** True when the visitor uses HTTPS, also behind a hosting proxy. */
function is_https(): bool
{
    $forwarded = strtolower(trim(explode(',', $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')[0]));
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $forwarded === 'https';
}

/**
 * The visitor's address. X-Forwarded-For can be faked, so it is used only when the
 * hosting really has a proxy in front (set TRUST_PROXY=1). The last entry is the one
 * the proxy itself added.
 */
function client_ip(): string
{
    $ip = $_SERVER['REMOTE_ADDR'] ?? 'cli';
    if (getenv('TRUST_PROXY') === '1' && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $list = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        $last = trim(end($list));
        if (filter_var($last, FILTER_VALIDATE_IP)) $ip = $last;
    }
    return $ip;
}

/** One random word per page. Only scripts that carry it are allowed to run. */
function csp_nonce(): string
{
    static $nonce = null;
    return $nonce ??= base64_encode(random_bytes(16));
}

/** Rules for the browser: what may run, load, frame the site or receive a form. */
function send_security_headers(): void
{
    if (PHP_SAPI === 'cli' || headers_sent()) return;
    header_remove('X-Powered-By');
    header('Content-Security-Policy: ' . implode('; ', [
        "default-src 'self'",
        "script-src 'self' 'nonce-" . csp_nonce() . "'",
        "script-src-attr 'none'",
        "style-src 'self' 'unsafe-inline'",
        "img-src 'self' data: blob:",
        "font-src 'self' data:",
        "media-src 'self' https://assets.mixkit.co",
        "connect-src 'self' blob:",
        "object-src 'none'",
        "base-uri 'self'",
        "form-action 'self' https://*.paymongo.com",
        "frame-ancestors 'self'",
    ]));
    header('Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    if (is_https()) header('Strict-Transport-Security: max-age=31536000');
    // Apache already sends these three from .htaccess, for pictures and scripts too.
    if (PHP_SAPI !== 'apache2handler') {
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
    }
}

// ---- Passwords ----

const PASSWORD_COST = 12; // bcrypt work: higher is slower to guess

function hash_password(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => PASSWORD_COST]);
}

/** Why a new password is not good enough, or null when it is fine. */
function password_problem(string $password, string ...$personal): ?string
{
    if (strlen($password) < 8) return 'Password must be at least 8 characters.';
    if (strlen($password) > 72) return 'Password can be up to 72 characters.'; // bcrypt ignores the rest
    $plain = strtolower($password);
    // "P@ssw0rd123!" and "password" are the same word to someone who is guessing.
    $letters = static fn(string $w): string => preg_replace('/[^a-z]/', '', strtr($w, ['0' => 'o', '1' => 'i', '3' => 'e', '4' => 'a', '5' => 's', '@' => 'a', '$' => 's', '!' => 'i']));
    $forms = [$letters($plain), $letters(preg_replace('/^[^a-z]+|[^a-z]+$/', '', $plain)), preg_replace('/[^a-z]/', '', $plain)];
    $common = ['password', 'passwort', 'qwerty', 'qwertyui', 'qwertyuiop', 'asdfgh', 'asdfghjk', 'asdfghjkl', 'zxcvbnm', 'abc', 'abcd',
        'abcdefgh', 'abcabc', 'iloveyou', 'welcome', 'admin', 'administrator', 'letmein', 'sunshine', 'princess', 'football',
        'basketball', 'dragon', 'monkey', 'superman', 'batman', 'mahalkita', 'mahalko', 'pilipinas', 'philippines', 'tagbilaran',
        'bohol', 'dara', 'daraapp', 'dahab', 'upholstery', 'ariaaeshia'];
    if (array_intersect($forms, $common) || preg_match('/^(.)\1+$/', $password) || preg_match('/^\d+$/', $password)
        || str_contains('01234567890123456789', $plain) || str_contains('abcdefghijklmnopqrstuvwxyz', $plain)) {
        return 'That password is too easy to guess. Mix words and numbers that others will not think of.';
    }
    foreach ($personal as $p) {
        $p = strtolower(trim(explode('@', $p)[0]));
        if (strlen($p) >= 4 && str_contains($plain, $p)) return 'Do not use your name or email in the password.';
    }
    return null;
}

/** Short mark of the saved password. Sessions made before a password change stop working. */
function password_mark(string $hash): string
{
    return substr(hash('sha256', 'dara-session|' . $hash), 0, 24);
}

// ---- Limits (server side, one small file per limit) ----

/**
 * Allows $maxAttempts per $windowSeconds. Returns false when the limit is reached.
 * With $record = false it only looks and does not count this call.
 */
function rate_limit_check(string $bucket, int $maxAttempts, int $windowSeconds, bool $record = true): bool
{
    $file = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR
        . 'dara_rl_' . hash('sha256', $bucket) . '.json';
    $now = time();
    $fh = @fopen($file, 'c+');
    if (!$fh) {
        error_log('DARA-ERROR limits are not working: cannot write to ' . sys_get_temp_dir());
        return true;
    }
    $allowed = true;
    if (flock($fh, LOCK_EX)) {
        $raw = stream_get_contents($fh);
        $hits = is_string($raw) ? json_decode($raw, true) : null;
        $hits = is_array($hits)
            ? array_values(array_filter($hits, static fn($ts) => is_int($ts) && ($now - $ts) < $windowSeconds))
            : [];
        if (count($hits) >= $maxAttempts) {
            $allowed = false;
        } elseif ($record) {
            $hits[] = $now;
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($hits));
        }
        flock($fh, LOCK_UN);
    }
    fclose($fh);
    return $allowed;
}

// ---- Security log ----

/** Events that need attention. The admin menu shows how many there were in the last 24 hours. */
const SECURITY_ALERTS = ['login_lockout', 'login_lockout_account', 'login_lockout_ip', 'password_lockout', 'access_denied',
    'form_blocked', 'rate_limit_signup', 'rate_limit_book', 'rate_limit_order', 'rate_limit_pay', 'rate_limit_reserve', 'webhook_bad_signature'];

/**
 * Saves one event: in the server log, and in the database for the admin's Security page.
 * Never put a password or a message here. $userId is the account it is about.
 */
function security_log(string $event, string $detail = '', ?string $userId = null): void
{
    $detail = mb_substr(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $detail), 0, 200); // no fake extra lines
    $userId ??= $_SESSION['user_id'] ?? null;
    error_log('DARA-SEC ' . $event . ($detail !== '' ? ' ' . $detail : '') . ' ip=' . client_ip());

    // Its own connection, so the event stays even when the page's own work is rolled back.
    static $db = null, $off = false;
    if ($off || !function_exists('db_connect')) return;
    $save = static function () use (&$db, $event, $detail, $userId): void {
        $db->prepare('INSERT INTO security_events (event, detail, user_id, ip) VALUES (:e, :d, :u, :ip)')
           ->execute(['e' => mb_substr($event, 0, 40), 'd' => $detail !== '' ? $detail : null,
                      'u' => uuid_ok($userId) ? $userId : null, 'ip' => mb_substr(client_ip(), 0, 45)]);
    };
    try {
        $db ??= db_connect();
        try {
            $save();
        } catch (PDOException $ex) {
            if ($ex->getCode() !== '42P01') throw $ex; // the table is not there yet: older database
            $db->exec((string) file_get_contents(__DIR__ . '/../db/schema_v13.sql'));
            $save();
        }
        if (random_int(1, 200) === 1) $db->exec("DELETE FROM security_events WHERE created_at < now() - interval '90 days'");
    } catch (Throwable $ex) {
        $off = true;
        error_log('DARA-ERROR security log: ' . $ex->getMessage());
    }
}

// ---- Errors: the visitor sees one plain line, the details go to the server log ----

function show_error_page(Throwable $ex): void
{
    error_log('DARA-ERROR ' . $ex->getMessage() . ' (' . basename($ex->getFile()) . ':' . $ex->getLine() . ')');
    while (ob_get_level() > 0) ob_end_clean();
    if (!headers_sent()) http_response_code(500);
    if (str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
        if (!headers_sent()) header('Content-Type: application/json; charset=utf-8');
        echo '{"ok":false,"error":"Something went wrong. Please try again."}';
        return;
    }
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Error</title>'
        . '<style>body{margin:0;min-height:100vh;display:grid;place-content:center;text-align:center;padding:24px;background:#fdfcf8;color:#2b2923;font:17px/1.5 system-ui,sans-serif}h1{margin:0 0 8px;font-size:30px}p{margin:0 0 20px}a{color:inherit;font-weight:700}</style></head>'
        . '<body><h1>Something went wrong</h1><p>Please go back and try again.</p><a href="' . (defined('BASE_URL') ? BASE_URL : '') . '/">Go to home</a></body></html>';
}

send_security_headers();
if (PHP_SAPI !== 'cli' && defined('DARA_DEBUG') && !DARA_DEBUG) {
    ob_start(); // lets the error page replace a half finished page
    set_exception_handler('show_error_page');
}
