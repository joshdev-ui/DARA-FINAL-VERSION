<?php
// tools/cleanup_damage_photos.php - purges damage_images older than 1 year (365 days).
//
// Usage:
//   php tools/cleanup_damage_photos.php          delete photos older than 365 days
//   php tools/cleanup_damage_photos.php --dry    preview what would be deleted

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/cleanup_damage_photos.php';

$dry = in_array('--dry', $argv ?? [], true);
$res = purge_old_damage_photos(365, $dry);

if ($dry) {
    $n = count($res['candidates']);
    echo "Dry run: {$n} damage photo(s) older than 365 days would be deleted.\n";
    foreach ($res['candidates'] as $c) {
        echo "  - {$c['created_at']}  {$c['image_path']}\n";
    }
    exit(0);
}

echo "Purged {$res['rows_deleted']} damage_images row(s) and {$res['files_deleted']} local file(s) older than 365 days.\n";
