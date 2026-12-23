<?php
// POST target from customer/item.php - a customer orders a product online.
// Mirrors the rental flow: stock is taken when the order is placed (with a
// 'sale' log), an unpaid bill is created, and the job appears in the
// Upholstery Worker's production queue. Payment happens at the shop.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../lib/expiry.php';
$u = require_role('customer');
expire_stale_pending();

function back_with(string $msg): never
{
    flash_set('error', $msg);
    $id = $_POST['item_id'] ?? '';
    if (!is_string($id) || !uuid_ok($id)) redirect('/customer/catalog.php?type=product');
    $_SESSION['order_form'] = array_filter($_POST, 'is_string'); // keep what was typed
    redirect('/customer/item.php?id=' . urlencode($id));
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') redirect('/customer/catalog.php?type=product');
verify_csrf();
if (!rate_limit_check('order:' . $u['id'], 10, 600)) {
    security_log('rate_limit_order');
    back_with('Too many orders placed in a short time. Please wait a few minutes and try again.');
}

$itemId = $_POST['item_id'] ?? '';
if (!uuid_ok($itemId)) back_with('Invalid item.');
$qty = (int) ($_POST['quantity'] ?? 0);
$fm  = $_POST['fulfillment'] ?? '';
if (!in_array($fm, ['pickup', 'delivery'], true)) back_with('Choose pickup or delivery.');

$delRecipient = is_string($_POST['recipient_name'] ?? null) ? trim($_POST['recipient_name']) : '';
$delAddress   = is_string($_POST['address'] ?? null) ? trim($_POST['address']) : '';
$delLandmark  = is_string($_POST['nearest_landmark'] ?? null) ? trim($_POST['nearest_landmark']) : '';
$delContact   = is_string($_POST['contact_number'] ?? null) ? trim($_POST['contact_number']) : '';
$delPerson    = is_string($_POST['contact_person'] ?? null) ? trim($_POST['contact_person']) : '';
$delNote      = is_string($_POST['delivery_note'] ?? null) ? trim($_POST['delivery_note']) : '';

if ($fm === 'delivery') {
    if ($delRecipient === '' || $delAddress === '') {
        back_with('Type the name and address for the delivery.');
    }
    if (!preg_match('/^0\d{10}$/', $delContact)) {
        back_with('The contact number must be 11 digits starting with 0.');
    }
}

$db = db();
$db->beginTransaction();
try {
    $item = $db->prepare('SELECT * FROM items WHERE id = :id AND is_available = TRUE FOR UPDATE');
    $item->execute(['id' => $itemId]);
    $item = $item->fetch();
    if (!$item) throw new RuntimeException('Item not found.');
    if ($item['item_type'] !== 'product') throw new RuntimeException('Only products can be ordered online.');
    if (!empty($item['is_preview'])) throw new RuntimeException('This piece is for showcase preview only - book an upholstery assessment to request a custom order.');
    if ($qty < 1 || $qty > (int) $item['stock_quantity']) {
        throw new RuntimeException('There are only ' . (int) $item['stock_quantity'] . ' in stock.');
    }

    // Reserve the piece(s): stock leaves the shelf with the order, logged as a sale.
    $upd = $db->prepare('UPDATE items SET stock_quantity = stock_quantity - :q, updated_at = now()
                          WHERE id = :id AND stock_quantity >= :q2');
    $upd->execute(['q' => $qty, 'id' => $item['id'], 'q2' => $qty]);
    if (!$upd->rowCount()) throw new RuntimeException('Someone just bought the last one - please retry.');
    $db->prepare(
        "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
         VALUES (:i, NULL, 'sale', :qc, :note)"
    )->execute(['i' => $item['id'], 'qc' => -$qty, 'note' => 'Online order']);

    $price = (float) $item['price'];
    $total = round($qty * $price, 2);

    $order = $db->prepare(
        "INSERT INTO orders (customer_id, business, order_type, fulfillment_method, status)
         VALUES (:cid, :biz, 'purchase', :fm, 'pending') RETURNING id"
    );
    $order->execute(['cid' => $u['id'], 'biz' => $item['business'], 'fm' => $fm]);
    $orderId = $order->fetchColumn();

    $db->prepare(
        'INSERT INTO order_items (order_id, item_id, quantity, unit_price, subtotal)
         VALUES (:o, :i, :q, :p, :s)'
    )->execute(['o' => $orderId, 'i' => $item['id'], 'q' => $qty,
                'p' => number_format($price, 2, '.', ''), 's' => number_format($total, 2, '.', '')]);

    $db->prepare(
        "INSERT INTO transactions (order_id, total_due, damage_penalty, amount_paid, balance_due, payment_status)
         VALUES (:o, :td, 0, 0, :td, 'unpaid')"
    )->execute(['o' => $orderId, 'td' => number_format($total, 2, '.', '')]);

    // If customer chose doorstep delivery, create the pending delivery record with their details
    // so Sales Staff only needs to review and assign a driver & schedule date.
    if ($fm === 'delivery') {
        $trip = $db->prepare(
            "INSERT INTO deliveries (delivered_by, scheduled_date, status, note)
             VALUES (NULL, NULL, 'pending', :n) RETURNING id"
        );
        $trip->execute(['n' => $delNote !== '' ? $delNote : null]);
        $tripId = $trip->fetchColumn();

        $do = $db->prepare(
            'INSERT INTO delivery_orders (delivery_id, order_id, recipient_name, address, nearest_landmark, contact_number, contact_person)
             VALUES (:t, :o, :rn, :a, :l, :c, :p) RETURNING id'
        );
        $do->execute([
            't'  => $tripId,
            'o'  => $orderId,
            'rn' => mb_substr($delRecipient, 0, 50),
            'a'  => $delAddress,
            'l'  => $delLandmark !== '' ? mb_substr($delLandmark, 0, 100) : null,
            'c'  => $delContact,
            'p'  => $delPerson !== '' ? mb_substr($delPerson, 0, 100) : null,
        ]);
        $doId = $do->fetchColumn();

        $db->prepare(
            'INSERT INTO delivery_items (delivery_order_id, order_item_id, quantity)
             SELECT :d, oi.id, oi.quantity FROM order_items oi WHERE oi.order_id = :o'
        )->execute(['d' => $doId, 'o' => $orderId]);
    }

    queue_notification(
        $u['id'], 'booking_confirmed',
        sprintf("DARA - Dahab's Upholstery: We received your order for %dx %s. %s. Total %s. We will update you as it progresses.",
            $qty, $item['name'], $fm === 'pickup' ? 'Pick up at the shop' : 'Delivery', number_format($total, 2)),
        ['order_id' => $orderId]
    );

    $db->commit();
    flash_set('ok', sprintf('Order placed: %d %s, %s.',
        $qty, $item['name'], money($total)));
    redirect('/customer/orders.php');
} catch (Throwable $ex) {
    $db->rollBack();
    back_with('Not ordered. ' . user_error_message($ex, 'Please try again.'));
}
