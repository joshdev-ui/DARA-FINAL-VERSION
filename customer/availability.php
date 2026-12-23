<?php
// JSON: how many pieces are free on the chosen dates.
// ?item_id=<uuid>&start=YYYY-MM-DD&end=YYYY-MM-DD   one item (product page)
// ?start=YYYY-MM-DD&end=YYYY-MM-DD                  every rental item (reserve page)
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';
require_once __DIR__ . '/../lib/helpers.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../lib/availability.php';

header('Content-Type: application/json; charset=utf-8');
expire_stale_pending();

$fail = static function (int $code, string $error): never {
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $error]);
    exit;
};

$itemId = $_GET['item_id'] ?? null;
$start  = $_GET['start'] ?? '';
$end    = $_GET['end'] ?? '';
if (!valid_date($start) || !valid_date($end) || $end < $start) $fail(400, 'End date must be on or after start date.');

$db = db();
if ($itemId === null) {
    $ids = $db->query("SELECT id FROM items WHERE item_type = 'rental' AND is_available = TRUE")->fetchAll(PDO::FETCH_COLUMN);
    echo json_encode(['ok' => true, 'days' => days_between($start, $end), 'items' => (object) rental_availability($db, $ids, $start, $end)]);
    exit;
}

if (!is_string($itemId) || !uuid_ok($itemId)) $fail(400, 'Invalid item.');
$stmt = $db->prepare("SELECT rental_cost, stock_quantity FROM items WHERE id = :id AND item_type = 'rental' AND is_available = TRUE");
$stmt->execute(['id' => $itemId]);
$item = $stmt->fetch();
if (!$item) $fail(404, 'Rental item not found.');

echo json_encode([
    'ok'        => true,
    'available' => rental_availability($db, [$itemId], $start, $end)[$itemId] ?? 0,
    'stock'     => (int) $item['stock_quantity'],
    'days'      => days_between($start, $end),
    'rate'      => (float) $item['rental_cost'],
]);
