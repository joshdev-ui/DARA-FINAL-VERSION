<?php
// dispose_test_data.php - ERB post-study data retention & secure disposal utility.
//
// Safely anonymizes synthetic evaluation accounts (default: *@dara.test),
// deletes their notification logs, scrubs delivery recipient PII, and
// optionally purges expired damage photos while preserving referential
// integrity on financial/audit tables.
//
// Usage:
//   php tools/dispose_test_data.php                          (dry-run preview, default)
//   php tools/dispose_test_data.php --execute                (apply disposal to *@dara.test)
//   php tools/dispose_test_data.php --domain=example.test --execute
//   php tools/dispose_test_data.php --include-admins --execute
//   php tools/dispose_test_data.php --purge-photos --execute (also purge damage photos > 365 days)

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/cleanup_damage_photos.php';

$args = $argv ?? [];
$execute       = in_array('--execute', $args, true);
$includeAdmins = in_array('--include-admins', $args, true);
$purgePhotos   = in_array('--purge-photos', $args, true);
$domain        = 'dara.test';

foreach ($args as $arg) {
    if (str_starts_with($arg, '--domain=')) {
        $val = strtolower(trim(substr($arg, strlen('--domain='))));
        if ($val !== '' && preg_match('/^[a-z0-9.-]+$/', $val)) {
            $domain = $val;
        } else {
            fwrite(STDERR, "Invalid --domain value.\n");
            exit(1);
        }
    }
}

$db = db();
$pattern = '%@' . $domain;

$where = "email ILIKE :pattern AND email NOT LIKE '%@anonymized.local'";
if (!$includeAdmins) {
    $where .= " AND role <> 'admin'";
}

$stmt = $db->prepare(
    "SELECT id, role, first_name, last_name, email, is_active
       FROM users
      WHERE {$where}
      ORDER BY created_at ASC"
);
$stmt->execute(['pattern' => $pattern]);
$targets = $stmt->fetchAll(PDO::FETCH_ASSOC);

$userIds = array_column($targets, 'id');
$notifCount = 0;
$deliveryCount = 0;

if ($userIds) {
    $placeholders = implode(',', array_fill(0, count($userIds), '?'));
    $nStmt = $db->prepare("SELECT COUNT(*) FROM notifications WHERE user_id IN ({$placeholders})");
    $nStmt->execute($userIds);
    $notifCount = (int) $nStmt->fetchColumn();

    $dStmt = $db->prepare(
        "SELECT COUNT(*) FROM delivery_orders
          WHERE order_id IN (SELECT id FROM orders WHERE customer_id IN ({$placeholders}))"
    );
    $dStmt->execute($userIds);
    $deliveryCount = (int) $dStmt->fetchColumn();
}

fwrite(STDOUT, "=== DARA Data Disposal Utility (ERB-2026-205) ===\n");
fwrite(STDOUT, "Mode:             " . ($execute ? "EXECUTE (changes will be committed)" : "DRY-RUN (preview only; pass --execute to apply)") . "\n");
fwrite(STDOUT, "Target domain:    *@{$domain}" . ($includeAdmins ? " (including admins)" : " (excluding admins)") . "\n");
fwrite(STDOUT, "Matched users:    " . count($targets) . "\n");
fwrite(STDOUT, "Notifications:    {$notifCount} row(s) to delete\n");
fwrite(STDOUT, "Delivery records: {$deliveryCount} row(s) to anonymize\n");

foreach ($targets as $u) {
    fwrite(STDOUT, sprintf("  - [%s] %s %s <%s>\n", $u['role'], $u['first_name'], $u['last_name'], $u['email']));
}

if (!$execute) {
    if ($purgePhotos) {
        fwrite(STDOUT, "Damage photos:    would purge photos older than 365 days.\n");
    }
    fwrite(STDOUT, "\nNo changes made. Re-run with --execute to permanently dispose of these records.\n");
    exit(0);
}

$hasAnonCol = (bool) $db->query(
    "SELECT 1 FROM information_schema.columns
      WHERE table_schema = 'public' AND table_name = 'users' AND column_name = 'anonymized_at'"
)->fetchColumn();

$updateSql = $hasAnonCol
    ? "UPDATE users
          SET first_name = 'Disposed', last_name = 'TestUser', email = :email,
              phone = NULL, password_hash = :hash, is_active = FALSE,
              anonymized_at = now(), updated_at = now()
        WHERE id = :id"
    : "UPDATE users
          SET first_name = 'Disposed', last_name = 'TestUser', email = :email,
              phone = NULL, password_hash = :hash, is_active = FALSE,
              updated_at = now()
        WHERE id = :id";

$updUser = $db->prepare($updateSql);
$delNotif = $db->prepare('DELETE FROM notifications WHERE user_id = :id');
$anonDelivery = $db->prepare(
    "UPDATE delivery_orders
        SET recipient_name = 'Disposed TestUser',
            address = '[Disposed]',
            nearest_landmark = NULL,
            contact_number = '00000000000',
            contact_person = NULL,
            updated_at = now()
      WHERE order_id IN (SELECT id FROM orders WHERE customer_id = :id)"
);

$db->beginTransaction();
try {
    foreach ($targets as $u) {
        $uid = (string) $u['id'];
        $anonEmail = 'disposed-' . substr(str_replace('-', '', $uid), 0, 12) . '@anonymized.local';
        $randomHash = password_hash(bin2hex(random_bytes(32)), PASSWORD_BCRYPT);

        $delNotif->execute(['id' => $uid]);
        $anonDelivery->execute(['id' => $uid]);
        $updUser->execute([
            'email' => $anonEmail,
            'hash'  => $randomHash,
            'id'    => $uid,
        ]);
    }
    $db->commit();
} catch (Throwable $ex) {
    $db->rollBack();
    fwrite(STDERR, "Disposal failed and was rolled back: " . $ex->getMessage() . "\n");
    exit(1);
}

$purgedPhotos = 0;
if ($purgePhotos) {
    $res = purge_old_damage_photos(365);
    $purgedPhotos = (int) ($res['deleted'] ?? 0);
}

security_log(
    'data_disposal',
    sprintf('domain=%s users=%d notifications=%d deliveries=%d photos=%d', $domain, count($targets), $notifCount, $deliveryCount, $purgedPhotos)
);

fwrite(STDOUT, "\nDisposal complete: anonymized " . count($targets) . " user(s), deleted {$notifCount} notification(s), scrubbed {$deliveryCount} delivery record(s)");
if ($purgePhotos) {
    fwrite(STDOUT, ", purged {$purgedPhotos} expired damage photo(s)");
}
fwrite(STDOUT, ".\n");
