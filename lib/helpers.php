<?php
// Small shared helpers: escaping, redirects, CSRF, flash messages, money, dates.
require_once __DIR__ . '/security.php';

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

function url(string $path): string
{
    return BASE_URL . $path;
}

function redirect(string $path): never
{
    header('Location: ' . url($path));
    exit;
}

/** Shows a short message on a normal page (with the menu) and stops. */
function stop_page(int $code, string $heading, string $text): never
{
    http_response_code($code);
    $title = $heading;
    require __DIR__ . '/../partials/head.php';
    echo '<div class="stop-page"><h1>' . e($heading) . '</h1><p>' . e($text) . '</p>'
        . '<a class="' . ($useSidebar ? 'btn dash-solid' : 'button') . '" href="' . url($role !== '' ? home_for($role) : '/') . '">'
        . ($role !== '' && $role !== 'customer' ? 'Go to dashboard' : 'Go to home') . '</a></div>';
    require __DIR__ . '/../partials/foot.php';
    exit;
}

// ---- CSRF (one token per session; checked on every POST) ----
function csrf_token(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(16));
    }
    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(csrf_token()) . '">';
}

function verify_csrf(): void
{
    // A token that is not plain text counts as missing, like on every other failure.
    $token = $_POST['csrf_token'] ?? '';
    // Browsers say when a form was sent from another website. That is never one of ours.
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        security_log('form_blocked', 'sent from another website to ' . ($_SERVER['SCRIPT_NAME'] ?? ''));
        stop_page(403, 'Blocked', 'This form was not sent from this website. Nothing was saved.');
    }
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        stop_page(403, 'This page is too old', 'Go back, refresh the page and try again. Nothing was saved.');
    }
}

// Message to show after a failed action. Validation messages (RuntimeException)
// are written for the user; anything else, such as a database error, is logged
// and replaced by a plain line so SQL and constraint names never reach the page.
function user_error_message(Throwable $ex, string $fallback): string
{
    if ($ex instanceof RuntimeException) {
        return $ex->getMessage();
    }
    error_log('DARA-ERROR ' . $ex->getMessage());
    return $fallback;
}

// ---- Flash messages (survive one redirect) ----
function flash_set(string $type, string $msg): void
{
    $_SESSION['flash'][] = ['type' => $type, 'msg' => str_replace('&#8369;', '₱', $msg)]; // money() is written for HTML
}

function flash_render(): string
{
    if (empty($_SESSION['flash'])) {
        return '';
    }
    require_once __DIR__ . '/../partials/icons.php';
    $html = '<div class="flash-stack" role="status" aria-live="polite">';
    foreach ($_SESSION['flash'] as $f) {
        $isErr = $f['type'] === 'error';
        $cls = $isErr ? 'flash flash-error' : 'flash flash-ok';
        // 'keep' stays until it is closed, for details that are shown only once.
        $ttl = $f['type'] === 'keep' ? 0 : ($isErr ? 6500 : 4000);
        $html .= '<div class="' . $cls . '" data-flash-ttl="' . $ttl . '">'
               . ($isErr ? icon_alert_circle(20) : icon_check(20))
               . '<span class="flash-msg">' . e($f['msg']) . '</span>'
               . '<button type="button" class="flash-close" aria-label="Close message">' . icon_x(17) . '</button>'
               . '</div>';
    }
    $html .= '</div>';
    unset($_SESSION['flash']);
    return $html;
}

// ---- Formatting / small utilities ----
function money($n): string
{
    return '&#8369;' . number_format((float) $n, 2);
}

// Inclusive day count between two Y-m-d dates.
function days_between(string $start, string $end): int
{
    return intdiv(strtotime($end) - strtotime($start), 86400) + 1;
}

// Walk-in customers have no email. The database needs one for every person, so
// they get a made-up address that can never receive mail or be used to log in.
const WALKIN_EMAIL_END = '@walkin.invalid';

function walkin_email(): string
{
    return 'walkin-' . bin2hex(random_bytes(8)) . WALKIN_EMAIL_END;
}

// The email to show or send to: empty for a walk-in customer.
function real_email(?string $email): string
{
    $email = trim((string) $email);
    return str_ends_with($email, WALKIN_EMAIL_END) ? '' : $email;
}

function uuid_ok(?string $u): bool
{
    return (bool) preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', (string) $u);
}

// Human label for any enum-ish status value.
function label(string $s): string
{
    return e(ucwords(str_replace('_', ' ', $s)));
}

function receipt_number(): string
{
    return 'RCP-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
}
