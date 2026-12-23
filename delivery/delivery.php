<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../lib/cleanup_damage_photos.php';
require_once __DIR__ . '/_trips.php';
$me = require_role('delivery_staff');

if (!uuid_ok($_GET['id'] ?? null)) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }
$tid = $_GET['id'];

// Verify the trip exists and belongs to the signed-in driver.
$ownStmt = db()->prepare('SELECT delivered_by FROM deliveries WHERE id = :id');
$ownStmt->execute(['id' => $tid]);
$tripDriver = $ownStmt->fetchColumn();
if ($tripDriver === false) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }
if ($tripDriver !== $me['id']) { security_log('access_denied', 'trip of another driver'); stop_page(403, 'No access', 'This trip belongs to another driver.'); }

const DAMAGE_PHOTO_MAX_BYTES = 5 * 1024 * 1024; // 5 MB
const DAMAGE_PHOTO_MIMES = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
];

// ---------- POST: start, delivered, failed, try again, or report damage ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $db = db();

    if ($action === 'report_damage') {
        $riId = $_POST['reservation_item_id'] ?? '';
        $note = is_string($_POST['damage_note'] ?? null) ? trim($_POST['damage_note']) : '';
        $savedAbs = null;
        try {
            if (!uuid_ok($riId)) throw new RuntimeException('Choose the damaged item.');
            if (mb_strlen($note) < 3) throw new RuntimeException('Write what is damaged.');

            // Confirm this reservation_item belongs to a rental order on this driver's trip.
            $chk = $db->prepare(
                'SELECT ri.id, ri.reservation_id, i.name AS item_name
                   FROM reservation_items ri
                   JOIN items i ON i.id = ri.item_id
                   JOIN orders o ON o.reservation_id = ri.reservation_id
                   JOIN delivery_orders dor ON dor.order_id = o.id
                  WHERE ri.id = :ri AND dor.delivery_id = :t
                  LIMIT 1'
            );
            $chk->execute(['ri' => $riId, 't' => $tid]);
            $riRow = $chk->fetch();
            if (!$riRow) throw new RuntimeException('That item is not on this trip.');

            if (!isset($_FILES['damage_photo']) || $_FILES['damage_photo']['error'] === UPLOAD_ERR_NO_FILE) {
                throw new RuntimeException('Add a photo of the damage.');
            }
            $f = $_FILES['damage_photo'];
            if ($f['error'] === UPLOAD_ERR_INI_SIZE || $f['error'] === UPLOAD_ERR_FORM_SIZE || $f['size'] > DAMAGE_PHOTO_MAX_BYTES) {
                throw new RuntimeException('The photo must be 5 MB or smaller.');
            }
            if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                throw new RuntimeException('The photo was not received. Try again.');
            }
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            $mime = $finfo ? finfo_file($finfo, $f['tmp_name']) : false;
            if ($finfo) finfo_close($finfo);
            if (!$mime || !isset(DAMAGE_PHOTO_MIMES[$mime])) {
                throw new RuntimeException('The photo must be JPG, PNG or WebP.');
            }

            $uploadDir = __DIR__ . '/../storage/damage_photos';
            if (!is_dir($uploadDir) && !mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
                throw new RuntimeException('The photo could not be saved.');
            }
            $filename = 'damage_' . bin2hex(random_bytes(8)) . '.' . DAMAGE_PHOTO_MIMES[$mime];
            $savedAbs = $uploadDir . '/' . $filename;
            $savedRel = 'storage/damage_photos/' . $filename;
            if (!move_uploaded_file($f['tmp_name'], $savedAbs)) {
                throw new RuntimeException('The photo could not be saved.');
            }

            $db->beginTransaction();
            $db->prepare(
                'INSERT INTO damage_images (reservation_item_id, image_path, note)
                 VALUES (:ri, :path, :note)'
            )->execute(['ri' => $riId, 'path' => $savedRel, 'note' => $note]);

            $lineNote = '[' . date('M j, Y g:i A') . ', ' . $riRow['item_name'] . '] ' . $note;
            $db->prepare(
                "UPDATE reservations
                    SET damage_notes = CASE WHEN COALESCE(damage_notes, '') = '' THEN :ln ELSE damage_notes || E'\\n' || :ln END,
                        updated_at = now()
                  WHERE id = :rid"
            )->execute(['ln' => $lineNote, 'rid' => $riRow['reservation_id']]);

            $db->commit();
            maybe_purge_old_damage_photos(365);
            flash_set('ok', 'Damage on ' . $riRow['item_name'] . ' saved. The sales staff can see it.');
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            if ($savedAbs && is_file($savedAbs)) @unlink($savedAbs);
            flash_set('error', 'Not saved. ' . user_error_message($ex, 'Please try again.'));
        }
        redirect('/delivery/delivery.php?id=' . urlencode($tid));
    }

    $doid   = $_POST['delivery_order_id'] ?? '';
    $reason = is_string($_POST['failure_reason'] ?? null) ? trim($_POST['failure_reason']) : '';
    try {
        $db->beginTransaction();
        $tripStmt = $db->prepare('SELECT status::text FROM deliveries WHERE id = :id FOR UPDATE');
        $tripStmt->execute(['id' => $tid]);
        $tripStatus = (string) $tripStmt->fetchColumn();

        // ---- START: the driver leaves the shop with everything on this trip ----
        if ($action === 'start') {
            if (!in_array($tripStatus, ['pending', 'scheduled'], true)) throw new RuntimeException('This delivery was already started.');
            $go = $db->prepare(
                "UPDATE delivery_orders SET status = 'out_for_delivery', failure_reason = NULL, updated_at = now()
                  WHERE delivery_id = :t AND status IN ('pending', 'scheduled')
                    AND order_id IN (SELECT id FROM orders WHERE status NOT IN ('cancelled', 'failed', 'returned', 'complete'))"
            );
            $go->execute(['t' => $tid]);
            if (!$go->rowCount()) throw new RuntimeException('There is nothing left to deliver. The order was cancelled or closed.');
            $db->prepare("UPDATE deliveries SET status = 'out_for_delivery', failure_reason = NULL, updated_at = now() WHERE id = :t")
               ->execute(['t' => $tid]);
            $done = 'Delivery started.';

        } elseif (in_array($action, ['delivered', 'failed', 'again'], true)) {
            if (!uuid_ok(is_string($doid) ? $doid : null)) throw new RuntimeException('Order not found on this trip.');
            $stmt = $db->prepare('SELECT * FROM delivery_orders WHERE id = :id AND delivery_id = :t FOR UPDATE');
            $stmt->execute(['id' => $doid, 't' => $tid]);
            $do = $stmt->fetch();
            if (!$do) throw new RuntimeException('Order not found on this trip.');
            if ($do['status'] === 'delivered') throw new RuntimeException('This was already delivered.');

            $ordStmt = $db->prepare('SELECT id, order_type, business, customer_id, status FROM orders WHERE id = :o FOR UPDATE');
            $ordStmt->execute(['o' => $do['order_id']]);
            $ord = $ordStmt->fetch();
            if (in_array($ord['status'], ['complete', 'returned', 'cancelled', 'failed'], true)) {
                throw new RuntimeException('This order is already ' . $ord['status'] . '.');
            }
            $shop = $ord['business'] === 'rental' ? 'DARA - Aria Aeshia Rentals' : "DARA - Dahab's Upholstery";

            // ---- DELIVERED: also saves the cash the driver received ----
            if ($action === 'delivered') {
                if ($tripStatus !== 'out_for_delivery') throw new RuntimeException('Start the delivery first.');
                $txnStmt = $db->prepare('SELECT * FROM transactions WHERE order_id = :o FOR UPDATE');
                $txnStmt->execute(['o' => $ord['id']]);
                $txn = $txnStmt->fetch();
                $due = $txn ? round((float) $txn['balance_due'], 2) : 0.0;
                $paid = $_POST['paid'] ?? '';
                if ($due > 0.005 && !in_array($paid, ['cash', 'later'], true)) {
                    throw new RuntimeException('Choose if the customer paid the ' . html_entity_decode(money($due)) . '.');
                }

                $db->prepare("UPDATE delivery_orders SET status = 'delivered', failure_reason = NULL, delivered_at = now(), updated_at = now() WHERE id = :id")
                   ->execute(['id' => $doid]);
                // A purchase is finished on delivery. A rental is finished when the items come back.
                if ($ord['order_type'] === 'purchase') {
                    $db->prepare("UPDATE orders SET status = 'complete', updated_at = now() WHERE id = :o")->execute(['o' => $ord['id']]);
                }

                $done = 'Delivered.';
                $msg  = 'Your order has been delivered. Enjoy!';
                if ($due > 0.005 && $paid === 'cash') {
                    $receipt = receipt_number();
                    $db->prepare(
                        "INSERT INTO payments (transaction_id, payment_type, payment_method, amount, gateway, status, processed_by, receipt_number, note)
                         VALUES (:t, :k, 'cash', :a, 'none', 'succeeded', :me, :r, 'Paid on delivery')"
                    )->execute([
                        't' => $txn['id'], 'k' => (float) $txn['amount_paid'] > 0.005 ? 'balance' : 'full',
                        'a' => number_format($due, 2, '.', ''), 'me' => $me['id'], 'r' => $receipt,
                    ]);
                    $db->prepare("UPDATE transactions SET amount_paid = amount_paid + balance_due, balance_due = 0, payment_status = 'paid', updated_at = now() WHERE id = :t")
                       ->execute(['t' => $txn['id']]);
                    $done = 'Delivered. ' . html_entity_decode(money($due)) . ' cash saved, receipt ' . $receipt . '. Give the cash to the shop.';
                    $msg  = 'Your order has been delivered and fully paid. Receipt ' . $receipt . '. Thank you!';
                }
                queue_notification($ord['customer_id'], 'order_status_updated', $shop . ': ' . $msg, ['order_id' => $ord['id']]);

            // ---- FAILED: could not be handed over ----
            } elseif ($action === 'failed') {
                if ($do['status'] === 'failed') throw new RuntimeException('This was already marked as not delivered.');
                if (mb_strlen($reason) < 5) throw new RuntimeException('Write why it could not be delivered.');
                $db->prepare("UPDATE delivery_orders SET status = 'failed', failure_reason = :r, updated_at = now() WHERE id = :id")
                   ->execute(['r' => $reason, 'id' => $doid]);
                queue_notification($ord['customer_id'], 'order_status_updated',
                    $shop . ': Your delivery could not be completed. Reason: ' . $reason . '. We will contact you to reschedule.', ['order_id' => $ord['id']]);
                $done = 'Saved. The customer is told the reason.';

            // ---- TRY AGAIN: a new date for a failed delivery ----
            } else {
                if ($do['status'] !== 'failed') throw new RuntimeException('Only a failed delivery can be tried again.');
                $date = is_string($_POST['scheduled_date'] ?? null) ? $_POST['scheduled_date'] : '';
                $ok = DateTime::createFromFormat('!Y-m-d', $date);
                if (!$ok || $ok->format('Y-m-d') !== $date) throw new RuntimeException('Choose the new date.');
                if ($date < date('Y-m-d')) throw new RuntimeException('The new date cannot be in the past.');
                $db->prepare("UPDATE delivery_orders SET status = 'scheduled', failure_reason = NULL, updated_at = now() WHERE id = :id")
                   ->execute(['id' => $doid]);
                $db->prepare('UPDATE deliveries SET scheduled_date = :d WHERE id = :t')->execute(['d' => $date, 't' => $tid]);
                $done = 'New date saved: ' . date('l, F j', strtotime($date)) . '.';
            }

            // The trip follows its orders: still on the road, planned again, or finished.
            $left = $db->prepare(
                "SELECT COUNT(*) FILTER (WHERE status = 'out_for_delivery') AS road,
                        COUNT(*) FILTER (WHERE status IN ('pending', 'scheduled')) AS waiting,
                        COUNT(*) FILTER (WHERE status = 'failed') AS failed,
                        MAX(failure_reason) FILTER (WHERE status = 'failed') AS reason
                   FROM delivery_orders WHERE delivery_id = :t"
            );
            $left->execute(['t' => $tid]);
            $left = $left->fetch();
            $new = match (true) {
                (int) $left['road'] > 0    => 'out_for_delivery',
                (int) $left['waiting'] > 0 => 'scheduled',
                (int) $left['failed'] > 0  => 'failed',
                default                    => 'delivered',
            };
            $db->prepare('UPDATE deliveries SET status = :s, failure_reason = :r, updated_at = now() WHERE id = :t')
               ->execute(['s' => $new, 'r' => $new === 'failed' ? $left['reason'] : null, 't' => $tid]);
        } else {
            throw new RuntimeException('Unknown action.');
        }

        $db->commit();
        flash_set($action === 'delivered' && isset($receipt) ? 'keep' : 'ok', $done);
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        flash_set('error', 'Not saved. ' . user_error_message($ex, 'Please try again.'));
    }
    redirect('/delivery/delivery.php?id=' . urlencode($tid));
}

// ---------- GET ----------
$stmt = db()->prepare(
    'SELECT d.*, u.first_name, u.last_name FROM deliveries d
      LEFT JOIN users u ON u.id = d.delivered_by WHERE d.id = :id'
);
$stmt->execute(['id' => $tid]);
$trip = $stmt->fetch();
if (!$trip) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }

$orders = db()->prepare(
    'SELECT dor.*, o.order_type, o.business, o.reservation_id, o.status AS order_status,
            COALESCE(t.balance_due, 0) AS balance_due, t.payment_status,
            c.first_name, c.last_name AS cust_last
       FROM delivery_orders dor
       JOIN orders o ON o.id = dor.order_id
       LEFT JOIN transactions t ON t.order_id = o.id
       JOIN users c ON c.id = o.customer_id
      WHERE dor.delivery_id = :t ORDER BY dor.created_at'
);
$orders->execute(['t' => $tid]);
$orders = $orders->fetchAll();

// Load reservation items and any logged damage evidence for rental stops on this trip.
$resIds = array_values(array_unique(array_filter(array_column($orders, 'reservation_id'))));
$resItemsByRes = [];
$damageImgsByRes = [];
if ($resIds) {
    $riStmt = db()->prepare(
        'SELECT ri.id, ri.reservation_id, ri.quantity, i.name
           FROM reservation_items ri
           JOIN items i ON i.id = ri.item_id
          WHERE ri.reservation_id = ANY(string_to_array(:rids, \',\')::uuid[])
          ORDER BY i.name'
    );
    $riStmt->execute(['rids' => implode(',', $resIds)]);
    foreach ($riStmt->fetchAll() as $riRow) {
        $resItemsByRes[$riRow['reservation_id']][] = $riRow;
    }

    $diStmt = db()->prepare(
        'SELECT di.id, di.image_path, di.note, di.created_at, ri.reservation_id, i.name AS item_name
           FROM damage_images di
           JOIN reservation_items ri ON ri.id = di.reservation_item_id
           JOIN items i ON i.id = ri.item_id
          WHERE ri.reservation_id = ANY(string_to_array(:rids, \',\')::uuid[])
          ORDER BY di.created_at DESC'
    );
    $diStmt->execute(['rids' => implode(',', $resIds)]);
    foreach ($diStmt->fetchAll() as $diRow) {
        $damageImgsByRes[$diRow['reservation_id']][] = $diRow;
    }
}

$itemsFor = db()->prepare(
    'SELECT di.delivery_order_id, i.name, di.quantity
       FROM delivery_items di
       JOIN order_items oi ON oi.id = di.order_item_id
      JOIN items i ON i.id = oi.item_id
      WHERE di.delivery_order_id = ANY(string_to_array(:ids, \',\')::uuid[])'
);
// PDO cannot bind a PHP array to ANY(); pass a comma-joined string instead.
$ids = array_column($orders, 'id');
$itemsFor->execute(['ids' => implode(',', $ids) ?: '00000000-0000-0000-0000-000000000000']);
$itemsBy = [];
foreach ($itemsFor->fetchAll() as $row) { $itemsBy[$row['delivery_order_id']][] = $row; }


$single = count($orders) === 1;
$title = $single ? $orders[0]['recipient_name'] : 'Trip';
$today = date('Y-m-d');
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <a class="back-link" href="<?= url('/delivery/deliveries.php') ?>"><?= icon_arrow_right(18) ?><span>Trips</span></a>
    <div class="page-top">
        <h1><?= $single ? e($orders[0]['recipient_name']) : count($orders) . ' deliveries' ?></h1>
        <div class="page-actions"><?= trip_state($trip['status']) ?></div>
    </div>

    <?php if (!$orders): ?><p class="page-empty">There is nothing on this trip.</p><?php endif; ?>
    <?php
    $startShown = false;
    foreach ($orders as $o):
        $due      = (float) $o['balance_due'];
        $closed   = in_array($o['order_status'], ['cancelled', 'failed'], true); // do not bring it
        $finished = in_array($o['order_status'], ['complete', 'returned'], true);
        $inShop   = $o['order_type'] === 'purchase' && $o['business'] === 'upholstery' && in_array($o['order_status'], ['pending', 'approved', 'in_progress'], true);
        $canStart = !$startShown && !$closed && !$finished && in_array($trip['status'], ['pending', 'scheduled'], true) && in_array($o['status'], ['pending', 'scheduled'], true);
        if ($canStart) $startShown = true;
        $onRoad   = !$closed && !$finished && $trip['status'] === 'out_for_delivery' && $o['status'] === 'out_for_delivery';
        $canFail  = !$closed && !$finished && in_array($o['status'], ['pending', 'scheduled', 'out_for_delivery'], true);
        $canAgain = !$closed && !$finished && $o['status'] === 'failed';
        $resItems = $resItemsByRes[$o['reservation_id'] ?? ''] ?? [];
        $photos   = $damageImgsByRes[$o['reservation_id'] ?? ''] ?? [];
        $canDamage = $resItems && in_array($o['status'], ['out_for_delivery', 'delivered'], true);
        $oid = e($o['id']);
    ?>
    <div class="with-side trip-stop">
        <div>
            <?php if (!$single): ?><h2><?= e($o['recipient_name']) ?></h2><?php endif; ?>
            <?php if ($closed): ?><p class="low-note is-tight"><?= staff_state('failed', 'This order was cancelled. Do not deliver it.') ?></p>
            <?php elseif ($o['status'] === 'failed'): ?><p class="low-note is-tight"><?= staff_state('failed', 'Not delivered: ' . $o['failure_reason']) ?></p><?php endif; ?>

            <dl class="facts">
                <div><?= icon_map_pin(22) ?><dt>Address</dt><dd><?= e($o['address']) ?><?php if ($o['nearest_landmark']): ?><small> Near <?= e($o['nearest_landmark']) ?></small><?php endif; ?>
                    <a class="map-link" href="https://www.google.com/maps/search/?api=1&amp;query=<?= e(rawurlencode($o['address'])) ?>" target="_blank" rel="noopener noreferrer">Open map</a></dd></div>
                <div><?= icon_phone(22) ?><dt>Phone</dt><dd><a href="tel:<?= e($o['contact_number']) ?>"><?= e($o['contact_number']) ?></a><?php if ($o['contact_person']): ?><small> Ask for <?= e($o['contact_person']) ?></small><?php endif; ?></dd></div>
                <div><?= icon_calendar_days(22) ?><dt>Date</dt><dd><?= trip_day($trip['scheduled_date']) ?><?php if (trip_is_late($trip)): ?> <span class="is-bad">Late</span><?php endif; ?></dd></div>
                <?php if ($o['delivered_at']): ?><div><?= icon_check(22) ?><dt>Delivered</dt><dd><?= date('M j, Y, g:i A', strtotime($o['delivered_at'])) ?></dd></div><?php endif; ?>
                <?php if (!$closed): ?><div><?= icon_wallet(22) ?><dt><?= $o['status'] === 'delivered' ? 'Unpaid' : 'To collect' ?></dt><dd><?= $due > 0.005 ? '<span class="is-bad">' . money($due) . '</span>' : ($o['status'] === 'delivered' ? 'Nothing, fully paid' : 'Nothing, already paid') ?></dd></div><?php endif; ?>
                <div><?= icon_shopping_bag(22) ?><dt>Order</dt><dd><?= staff_code($o['order_id']) ?>, <?= $o['business'] === 'rental' ? 'Rentals' : 'Upholstery' ?></dd></div>
                <?php if (!empty($trip['note'])): ?><div><?= icon_message_circle(22) ?><dt>Note</dt><dd><?= nl2br(e($trip['note'])) ?></dd></div><?php endif; ?>
            </dl>

            <section class="report-part">
                <h2><?= icon_package(22) ?>Items</h2>
                <table class="plain-table num-table" data-no-paginate>
                    <thead><tr><th>Item</th><th class="num">Pieces</th></tr></thead>
                    <tbody>
                    <?php foreach ($itemsBy[$o['id']] ?? [] as $it): ?>
                        <tr><td><b><?= e($it['name']) ?></b></td><td class="num"><b><?= number_format((int) $it['quantity']) ?></b></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>

            <?php if ($photos || $canDamage): ?>
            <section class="report-part">
                <div class="page-top">
                    <h2><?= icon_image(22) ?>Damage photos</h2>
                    <?php if ($canDamage): ?><button type="button" class="text-link" data-toggle-panel="dmg-<?= $oid ?>" aria-expanded="false" aria-controls="dmg-<?= $oid ?>"><?= icon_plus_circle(18) ?><span>Report damage</span></button><?php endif; ?>
                </div>
                <?php if ($canDamage): ?>
                <form method="post" enctype="multipart/form-data" class="add-panel plain-form" id="dmg-<?= $oid ?>" hidden>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="report_damage">
                    <label>Damaged item
                        <select name="reservation_item_id" required>
                            <?php foreach ($resItems as $ri): ?><option value="<?= e($ri['id']) ?>"><?= e($ri['name']) ?>, <?= (int) $ri['quantity'] ?> rented</option><?php endforeach; ?>
                        </select>
                    </label>
                    <label>What is damaged?<textarea name="damage_note" rows="2" required minlength="3"></textarea></label>
                    <label>Photo (JPG, PNG or WebP, up to 5 MB)<input type="file" name="damage_photo" accept="image/jpeg,image/png,image/webp" required></label>
                    <div class="page-actions">
                        <button class="btn dash-solid" type="submit">Save</button>
                        <button type="button" class="text-link" data-toggle-panel="dmg-<?= $oid ?>">Cancel</button>
                    </div>
                </form>
                <?php endif; ?>
                <?php if (!$photos): ?><p class="page-empty">No damage reported.</p><?php else: ?>
                <div class="photo-grid">
                    <?php foreach ($photos as $dp): $src = url('/damage_photo.php?id=' . urlencode($dp['id'])); ?>
                        <article>
                            <a href="<?= $src ?>" target="_blank" rel="noopener"><img src="<?= $src ?>" alt="Damage on <?= e($dp['item_name']) ?>"></a>
                            <h2><?= e($dp['item_name']) ?></h2>
                            <?php if ($dp['note']): ?><p><?= e($dp['note']) ?></p><?php endif; ?>
                        </article>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </section>
            <?php endif; ?>
        </div>

        <?php if ($canStart || $onRoad || $canFail || $canAgain): ?>
        <aside>
            <?php if ($canStart): ?>
            <form method="post" class="plain-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="start">
                <h2>Ready to go?</h2>
                <?php if ($inShop): ?><p class="is-bad">The workshop has not finished this order yet.</p><?php endif; ?>
                <p>Click this when the items are loaded.</p>
                <button class="btn dash-solid" type="submit">Start delivery</button>
            </form>
            <?php elseif ($onRoad): ?>
            <form method="post" class="plain-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delivered">
                <input type="hidden" name="delivery_order_id" value="<?= $oid ?>">
                <h2>Handed over?</h2>
                <?php if ($due > 0.005): ?>
                <p>The customer still has to pay <b><?= money($due) ?></b>.</p>
                <div class="choices" role="radiogroup" aria-label="Payment">
                    <label><input type="radio" name="paid" value="cash" required><span>I received the cash</span></label>
                    <label><input type="radio" name="paid" value="later" required><span>Not paid yet</span></label>
                </div>
                <?php endif; ?>
                <button class="btn dash-solid" type="submit">Delivered</button>
            </form>
            <?php elseif ($canAgain): ?>
            <form method="post" class="plain-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="again">
                <input type="hidden" name="delivery_order_id" value="<?= $oid ?>">
                <h2>Try again</h2>
                <label>New date<input type="date" name="scheduled_date" min="<?= $today ?>" required></label>
                <button class="btn dash-solid" type="submit">Save new date</button>
            </form>
            <?php endif; ?>
            <?php if ($canFail): ?>
            <div class="cancel-form"><button type="button" class="text-link is-bad" data-fail-open="<?= $oid ?>" data-customer="<?= e($o['recipient_name']) ?>">Can't deliver</button></div>
            <?php endif; ?>
        </aside>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>

<dialog id="failDialog" class="staff-dialog" aria-labelledby="failTitle">
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="failed">
        <input type="hidden" name="delivery_order_id" value="">
        <h2 id="failTitle">Why can't this be delivered?</h2>
        <p>The reason is sent to <strong></strong> by text.</p>
        <label>Reason<textarea name="failure_reason" rows="3" minlength="5" required></textarea></label>
        <div class="dialog-ideas">
            <?php foreach (['Nobody was home', 'The address could not be found', 'The customer asked for another day'] as $idea): ?>
                <button type="button" class="text-link" data-idea><?= $idea ?></button>
            <?php endforeach; ?>
        </div>
        <div class="page-actions">
            <button type="submit" class="btn dash-solid is-danger">Save</button>
            <button type="button" class="text-link" data-fail-close>Cancel</button>
        </div>
    </form>
</dialog>
<script nonce="<?= csp_nonce() ?>">
(function () {
    var box = document.getElementById('failDialog'), form = box.querySelector('form'), reason = form.elements.failure_reason;
    document.querySelectorAll('[data-fail-open]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            form.elements.delivery_order_id.value = btn.dataset.failOpen;
            box.querySelector('strong').textContent = btn.dataset.customer;
            reason.value = '';
            box.showModal();
            reason.focus();
        });
    });
    box.querySelectorAll('[data-idea]').forEach(function (btn) {
        btn.addEventListener('click', function () { reason.value = btn.textContent; reason.focus(); });
    });
    box.querySelector('[data-fail-close]').addEventListener('click', function () { box.close(); });
    box.addEventListener('click', function (e) { if (e.target === box) box.close(); });
})();
</script>
<?php require __DIR__ . '/../partials/foot.php'; ?>
