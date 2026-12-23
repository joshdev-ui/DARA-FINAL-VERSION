<?php
// send_notifications.php - the DARA SMS sender (Semaphore API v4).
//
// Modes:
//   php send_notifications.php          send for real (needs API key in config.php)
//   php send_notifications.php --dry    preview only: print what would be sent, change nothing
//
// If no API key is configured yet, the script ALWAYS behaves like --dry and says so.
// Messages with no phone number on file are skipped and stay pending.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/cleanup_damage_photos.php';

maybe_purge_old_damage_photos(365);

$testingMode = defined('DARA_TESTING_MODE') && DARA_TESTING_MODE;
$dry = in_array('--dry', $argv ?? [], true)
    || $testingMode
    || !defined('SEMAPHORE_API_KEY') || SEMAPHORE_API_KEY === '';

if ($testingMode) {
    fwrite(STDOUT, "[DARA_TESTING_MODE] Outbound SMS is suppressed (forced dry-run).\n");
}

// Keep messages GSM-safe: the peso sign and curly punctuation silently switch
// SMS to Unicode encoding, which cuts 160-char messages into 70-char pieces
// and multiplies the cost. Plain text only.
function sms_clean(string $m): string
{
    return strtr($m, [
        "\u{20B1}" => 'PHP ',  // peso sign
        "\u{2013}" => '-',      // en dash
        "\u{2014}" => '-',      // em dash
        "\u{2018}" => "'", "\u{2019}" => "'",
        "\u{201C}" => '"', "\u{201D}" => '"',
        "\u{2026}" => '...',
    ]);
}

// Sends one message via Semaphore. Returns [ok bool, info string].
function semaphore_send(string $number, string $message): array
{
    $params = [
        'apikey'  => SEMAPHORE_API_KEY,
        'number'  => $number,            // PH format 09XXXXXXXXX
        'message' => sms_clean($message),
    ];
    if (defined('SEMAPHORE_SENDER_NAME') && SEMAPHORE_SENDER_NAME !== '') {
        $params['sendername'] = SEMAPHORE_SENDER_NAME; // only use after approval
    }

    $ch = curl_init('https://api.semaphore.co/api/v4/messages');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => http_build_query($params),
        CURLOPT_TIMEOUT        => 15,
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);

    if ($body === false) {
        return [false, 'network error: ' . $err];
    }
    $data = json_decode($body, true);
    if ($code !== 200) {
        $msg = is_array($data) ? ($data['message'] ?? ($data[0]['message'] ?? '')) : '';
        return [false, "HTTP $code $msg"];
    }
    $first  = is_array($data) ? ($data[0] ?? $data) : [];
    $status = $first['status'] ?? '';
    if (in_array($status, ['queued', 'sent'], true)) {
        return [true, $status . (isset($first['network']) ? ' via ' . $first['network'] : '')];
    }
    return [false, $first['message'] ?? ('unexpected response: ' . substr($body, 0, 120))];
}

// ---- load the queue --------------------------------------------------------

$rows = db()->query(
    "SELECT n.id, n.notification_type, n.message, n.created_at,
            u.first_name, u.last_name, u.phone
       FROM notifications n
       JOIN users u ON u.id = n.user_id
      WHERE n.status = 'pending' AND n.channel = 'sms'
      ORDER BY n.created_at"
)->fetchAll();

if (!$rows) {
    echo "No messages waiting. Nothing to do.\n";
    exit;
}

$sendable = [];
$skipped = 0;
foreach ($rows as $r) {
    if (empty($r['phone'])) {
        $skipped++;
        continue; // staff accounts etc. - stays pending, never blocks the queue
    }
    $sendable[] = $r;
}

echo count($sendable) . ' message(s) to ' . ($dry ? 'PREVIEW' : 'SEND')
    . ", {$skipped} skipped (no phone on file).\n";
if ($dry && (!defined('SEMAPHORE_API_KEY') || SEMAPHORE_API_KEY === '')) {
    echo "(No API key in config.php yet - preview mode.)\n";
}
echo "\n";

// ---- process ---------------------------------------------------------------

$sent = 0;
$failed = 0;
foreach ($sendable as $r) {
    echo "To:   {$r['first_name']} {$r['last_name']} ({$r['phone']})\n";
    echo "Type: {$r['notification_type']}\n";
    echo "Msg:  " . sms_clean($r['message']) . "\n";

    if ($dry) {
        echo str_repeat('-', 50) . "\n";
        continue;
    }

    [$ok, $info] = semaphore_send($r['phone'], $r['message']);
    if ($ok) {
        db()->prepare("UPDATE notifications SET status = 'sent', sent_at = now() WHERE id = :id")
            ->execute(['id' => $r['id']]);
        $sent++;
        echo "   -> SENT ($info)\n";
    } else {
        db()->prepare("UPDATE notifications SET status = 'failed' WHERE id = :id")
            ->execute(['id' => $r['id']]);
        $failed++;
        echo "   -> FAILED ($info)\n";
    }
    usleep(300000); // small pause between sends - be gentle with the API
    echo str_repeat('-', 50) . "\n";
}

if ($dry) {
    echo "\nPreview only - nothing was sent or changed.\n"
        . "Set SEMAPHORE_API_KEY in config.php (and drop --dry) to send for real.\n";
} else {
    echo "\nDone: {$sent} sent, {$failed} failed"
        . ($failed ? " (failed ones are kept in the table with status 'failed')\n" : "\n");
}
