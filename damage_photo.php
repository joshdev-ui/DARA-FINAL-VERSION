<?php
// Authenticated staff-only proxy for private rental damage evidence photos.
// Keeps damage photos out of public web URLs while supporting both new files in
// storage/damage_photos/ and legacy files in assets/images/uploads/.
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';
require_role('admin', 'sales_staff', 'delivery_staff', 'inventory_staff');

$id = $_GET['id'] ?? '';
if (!uuid_ok($id)) {
    http_response_code(400);
    exit('Invalid photo id.');
}

$stmt = db()->prepare('SELECT image_path FROM damage_images WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $id]);
$relPath = $stmt->fetchColumn();
if (!is_string($relPath) || $relPath === '') {
    http_response_code(404);
    exit('Photo not found.');
}

$allowedPrefixes = ['storage/damage_photos/', 'assets/images/uploads/'];
$okPrefix = false;
foreach ($allowedPrefixes as $prefix) {
    if (str_starts_with($relPath, $prefix)) {
        $okPrefix = true;
        break;
    }
}
if (!$okPrefix) {
    http_response_code(403);
    exit('Access denied.');
}

$rootDir = realpath(__DIR__);
$absPath = realpath($rootDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath));
if ($absPath === false || !is_file($absPath) || !str_starts_with($absPath, $rootDir . DIRECTORY_SEPARATOR)) {
    http_response_code(404);
    exit('Photo file missing.');
}

$finfo = finfo_open(FILEINFO_MIME_TYPE);
$mime = $finfo ? finfo_file($finfo, $absPath) : false;
if ($finfo) finfo_close($finfo);
if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
    http_response_code(415);
    exit('Unsupported media type.');
}

header('Content-Type: ' . $mime);
header('Content-Length: ' . (string) filesize($absPath));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=3600');
readfile($absPath);
exit;
