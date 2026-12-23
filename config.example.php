<?php
// DARA configuration - reads cloud environment variables first (Railway, Render,
// Docker, etc.) and falls back to local defaults for dev.
// DO NOT COMMIT a config.php containing real local secrets (config.php is gitignored).

$_daraEnv = static function (string $key, string $default = ''): string {
    $val = getenv($key);
    return ($val !== false && $val !== '') ? $val : $default;
};

// Parse DATABASE_URL (postgres://user:pass@host:port/dbname?sslmode=require) when provided.
$_dbUrl = $_daraEnv('DATABASE_URL', '');
$_dbParts = $_dbUrl !== '' ? (parse_url($_dbUrl) ?: []) : [];
$_dbQuery = [];
if (!empty($_dbParts['query'])) {
    parse_str($_dbParts['query'], $_dbQuery);
}

define('DB_HOST', $_daraEnv('DB_HOST', $_dbParts['host'] ?? '127.0.0.1'));
define('DB_PORT', $_daraEnv('DB_PORT', isset($_dbParts['port']) ? (string) $_dbParts['port'] : '5432'));
define('DB_NAME', $_daraEnv('DB_NAME', isset($_dbParts['path']) ? ltrim($_dbParts['path'], '/') : 'dara'));
define('DB_USER', $_daraEnv('DB_USER', isset($_dbParts['user']) ? rawurldecode($_dbParts['user']) : 'dara'));
define('DB_PASS', $_daraEnv('DB_PASS', isset($_dbParts['pass']) ? rawurldecode($_dbParts['pass']) : 'dara_secret'));
// Set DB_SSLMODE=require on managed Postgres hosts that mandate TLS (empty locally).
define('DB_SSLMODE', $_daraEnv('DB_SSLMODE', $_dbQuery['sslmode'] ?? ''));

// '' when served from the app root (php -S localhost:8000 or cloud container)
// '/dara-app' when served from XAMPP htdocs (http://localhost/dara-app)
define('BASE_URL', $_daraEnv('BASE_URL', ''));

// Trusted public origin used for payment return/cancel URLs (e.g. 'https://dara.example.com').
// Leave empty locally to allow localhost/127.0.0.1 dev hosts only.
define('APP_ORIGIN', $_daraEnv('APP_ORIGIN', ''));

// Python binary for ai/forecast.py ('python' on Windows, '/opt/venv/bin/python' in Docker).
define('PYTHON_BIN', $_daraEnv('PYTHON_BIN', 'python'));

// Semaphore SMS (https://semaphore.co) - set SEMAPHORE_API_KEY to enable real sending.
// Until then, send_notifications.php stays in safe preview mode.
define('SEMAPHORE_API_KEY', $_daraEnv('SEMAPHORE_API_KEY', ''));
// Optional: your approved sender name (e.g. 'DARA'). Leave empty until Semaphore approves it.
define('SEMAPHORE_SENDER_NAME', $_daraEnv('SEMAPHORE_SENDER_NAME', ''));

// Brevo email (https://brevo.com) - set BREVO_API_KEY and a verified BREVO_SENDER_EMAIL.
// Until then, account credentials are shown to the admin instead of emailed.
define('BREVO_API_KEY', $_daraEnv('BREVO_API_KEY', ''));
define('BREVO_SENDER_EMAIL', $_daraEnv('BREVO_SENDER_EMAIL', ''));
define('BREVO_SENDER_NAME', $_daraEnv('BREVO_SENDER_NAME', 'DARA'));

// PayMongo (https://developers.paymongo.com) - online GCash/card payments.
// Secret key (sk_test_... or sk_live_...) and webhook signing secret (whsec_...).
define('PAYMONGO_SECRET_KEY', $_daraEnv('PAYMONGO_SECRET_KEY', ''));
define('PAYMONGO_WEBHOOK_SECRET', $_daraEnv('PAYMONGO_WEBHOOK_SECRET', ''));

// Google Gemini (https://aistudio.google.com) - "Ask your dashboard" analytics assistant.
define('GEMINI_API_KEY', $_daraEnv('GEMINI_API_KEY', ''));

// Errors on screen only when the hosting platform sets APP_DEBUG=1 (local dev
// sets DARA_DEBUG to true in config.php instead).
define('DARA_DEBUG', $_daraEnv('APP_DEBUG', '') === '1');

// Set DARA_TESTING_MODE=1 during ERB evaluation sessions to suppress outbound
// SMS/email and show a "Testing Mode - Synthetic Data Only" notice.
define('DARA_TESTING_MODE', $_daraEnv('DARA_TESTING_MODE', '') === '1');

unset($_daraEnv, $_dbUrl, $_dbParts, $_dbQuery);

date_default_timezone_set('Asia/Manila');

// Show errors on screen only in local development. On the hosted site the real
// error goes to the server log and the visitor sees one plain line, never a
// stack trace with file paths or SQL.
ini_set('log_errors', '1');
ini_set('display_errors', DARA_DEBUG ? '1' : '0');
if (!DARA_DEBUG) {
    if (DB_PASS === '' || DB_PASS === 'dara_secret') {
        error_log('DARA-FATAL: DB_PASS must be configured to a non-default secret when APP_DEBUG is off.');
        if (!headers_sent()) {
            http_response_code(500);
        }
        exit('Server configuration error. Please contact the administrator.');
    }
    // Page errors are handled in lib/security.php.
}
