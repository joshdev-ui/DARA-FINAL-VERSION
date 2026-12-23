<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../partials/staff_ui.php';
$me = require_role('inventory_staff');

if (!uuid_ok($_GET['id'] ?? null)) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }
$mid = $_GET['id'];

// ---------- POST: material stock adjustment ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $db = db();

    if (($_POST['action'] ?? '') === 'minimum') {
        $lvl = $_POST['reorder_level'] ?? '';
        if (!is_string($lvl) || !is_numeric($lvl) || (float) $lvl < 0 || (float) $lvl > 99999999) {
            flash_set('error', 'The minimum must be 0 or more.');
        } else {
            $db->prepare('UPDATE materials SET reorder_level = :l, updated_at = now() WHERE id = :id')
               ->execute(['l' => number_format((float) $lvl, 2, '.', ''), 'id' => $mid]);
            flash_set('ok', 'Minimum saved.');
        }
        redirect('/inventory/material.php?id=' . urlencode($mid));
    }

    try {
        $type = $_POST['change_type'] ?? '';
        $qty  = round((float) ($_POST['quantity'] ?? 0), 2);
        $note = trim($_POST['note'] ?? '');
        $useItem = $_POST['usage_item_id'] ?? '';
        $useAppt = $_POST['usage_appointment_id'] ?? '';

        if (!in_array($type, ['restock', 'used_in_service', 'adjustment', 'waste'], true))
            throw new RuntimeException('Choose what happened.');
        if ($qty == 0.0) throw new RuntimeException('The amount cannot be zero.');
        if ($qty < 0 && $type !== 'adjustment') throw new RuntimeException('Type the amount without a minus.');

        $delta = in_array($type, ['restock'], true) ? $qty : -$qty;
        if ($type === 'adjustment') {
            $delta = round((float) ($_POST['quantity'] ?? 0), 2);
            if ($delta == 0.0) throw new RuntimeException('The amount cannot be zero.');
        }

        if ($type === 'used_in_service' && !uuid_ok($useItem) && !uuid_ok($useAppt))
            throw new RuntimeException('Choose the booking or the item it was used for.');

        $db->beginTransaction();
        $cur = $db->prepare('SELECT stock_quantity, unit FROM materials WHERE id = :id FOR UPDATE');
        $cur->execute(['id' => $mid]);
        $row = $cur->fetch();
        $stock = $row ? $row['stock_quantity'] : false;
        if ($stock === false) throw new RuntimeException('Material not found.');
        if ((float) $stock + $delta < 0) throw new RuntimeException('There is only ' . staff_number($stock) . ' in stock.');

        $db->prepare('UPDATE materials SET stock_quantity = stock_quantity + :d, updated_at = now() WHERE id = :id')
           ->execute(['d' => number_format($delta, 2, '.', ''), 'id' => $mid]);

        $log = $db->prepare(
            'INSERT INTO material_logs (material_id, changed_by, change_type, quantity_change, note)
             VALUES (:m, :me, :t, :q, :n) RETURNING id'
        );
        $log->execute(['m' => $mid, 'me' => $me['id'], 't' => $type,
                       'q' => number_format($delta, 2, '.', ''), 'n' => $note !== '' ? $note : null]);
        $logId = $log->fetchColumn();

        if ($type === 'used_in_service') {
            $db->prepare(
                'INSERT INTO material_usages (material_log_id, item_id, appointment_id, quantity_used, note)
                 VALUES (:l, :i, :a, :q, :n)'
            )->execute([
                'l' => $logId,
                'i' => uuid_ok($useItem) ? $useItem : null,
                'a' => uuid_ok($useAppt) ? $useAppt : null,
                'q' => number_format($qty, 2, '.', ''),
                'n' => $note !== '' ? $note : null,
            ]);
        }

        $db->commit();
        flash_set('ok', 'Stock saved: ' . ($delta > 0 ? '+' : '') . staff_amount($delta, $row['unit']) . '.');
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        flash_set('error', 'Not saved. ' . user_error_message($ex, 'Please try again.'));
    }
    redirect('/inventory/material.php?id=' . urlencode($mid));
}

// ---------- GET ----------
$stmt = db()->prepare('SELECT * FROM materials WHERE id = :id');
$stmt->execute(['id' => $mid]);
$mat = $stmt->fetch();
if (!$mat) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }

$logs = db()->prepare(
    'SELECT l.*, u.first_name, u.last_name, i.name AS item_name,
            c.first_name AS cust_first, c.last_name AS cust_last, a.appointment_date
       FROM material_logs l
       LEFT JOIN users u ON u.id = l.changed_by
       LEFT JOIN material_usages mu ON mu.material_log_id = l.id
       LEFT JOIN items i ON i.id = mu.item_id
       LEFT JOIN appointments a ON a.id = mu.appointment_id
       LEFT JOIN users c ON c.id = a.customer_id
      WHERE l.material_id = :id ORDER BY l.created_at DESC LIMIT 40'
);
$logs->execute(['id' => $mid]);
$logs = $logs->fetchAll();

$items = db()->query('SELECT id, name FROM items ORDER BY name')->fetchAll();
// Finished bookings stay on the list for a month, since the count is often done after the job.
$appts = db()->query(
    "SELECT a.id, a.appointment_date, u.first_name, u.last_name
       FROM appointments a JOIN users u ON u.id = a.customer_id
      WHERE a.status IN ('pending', 'approved')
         OR (a.status = 'completed' AND a.appointment_date >= now() - interval '30 days')
      ORDER BY a.appointment_date DESC LIMIT 60"
)->fetchAll();

$isLow = !empty($mat['is_active']) && (float) $mat['stock_quantity'] <= (float) $mat['reorder_level'];
$title = $mat['name'];

require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <a class="back-link" href="<?= url('/inventory/materials.php') ?>"><?= icon_arrow_right(18) ?><span>Materials</span></a>
    <h1><?= e($mat['name']) ?></h1>

    <section class="dash-figures figures-auto" aria-label="Summary">
        <div><?= icon_layers(24) ?><strong><?= e(staff_amount($mat['stock_quantity'], $mat['unit'])) ?></strong><span>In stock</span></div>
        <div><?= icon_alert_circle(24) ?><strong><?= e(staff_amount($mat['reorder_level'], $mat['unit'])) ?></strong><span>Minimum</span></div>
    </section>
    <?php if ($isLow): ?><p class="low-note"><?= staff_state('low', 'Low stock, time to add more') ?></p><?php endif; ?>

    <div class="with-side">
        <section data-so-table-scope data-so-page-size="10" data-so-page-resize="false">
            <h2><?= icon_clock_3(22) ?>Stock history</h2>
            <?php if (!$logs): ?>
                <p class="page-empty">No changes yet.</p>
            <?php else: ?>
                <div class="table-wrap">
                <table class="plain-table">
                    <thead><tr><th>When</th><th>What</th><th class="num">Change</th><th>By</th><th>Note</th></tr></thead>
                    <tbody>
                    <?php foreach ($logs as $l):
                        $chg = (float) $l['quantity_change'];
                        $for = implode(', ', array_filter([
                            $l['cust_first'] !== null ? $l['cust_first'] . ' ' . $l['cust_last'] . ', ' . date('M j', strtotime($l['appointment_date'])) : '',
                            (string) $l['item_name'],
                        ]));
                    ?>
                        <tr data-so-row>
                            <td class="nowrap"><?= date('M j, Y', strtotime($l['created_at'])) ?><small><?= date('g:i A', strtotime($l['created_at'])) ?></small></td>
                            <td><?= e(staff_change($l['change_type'])) ?><?php if ($for !== ''): ?><small><?= e($for) ?></small><?php endif; ?></td>
                            <td class="num" data-label="Change"><b class="<?= $chg > 0 ? 'is-plus' : 'is-minus' ?>"><?= ($chg > 0 ? '+' : '') . staff_number($chg) ?></b></td>
                            <td data-label="By"><?= e($l['first_name'] !== null ? $l['first_name'] . ' ' . $l['last_name'] : 'System') ?></td>
                            <td class="wide"><?= $l['note'] ? e($l['note']) : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </section>

        <aside>
            <form method="post" class="plain-form" id="matForm">
                <?= csrf_field() ?>
                <h2>Change stock</h2>
                <label>What happened?
                    <select name="change_type" id="mat-type">
                        <option value="restock">New stock arrived</option>
                        <option value="used_in_service">Used for a job</option>
                        <option value="waste">Damaged or thrown away</option>
                        <option value="adjustment">The count was wrong</option>
                    </select>
                </label>
                <label><?= ucfirst(e($mat['unit'])) ?>s<input type="number" step="0.01" name="quantity" id="mat-qty" required value="1">
                    <small id="mat-hint" hidden>Use a minus to take away, like -3.</small></label>
                <div class="mat-use" id="mat-use" hidden>
                    <label>Booking
                        <select name="usage_appointment_id" id="mat-appt">
                            <option value="">None</option>
                            <?php foreach ($appts as $a): ?>
                                <option value="<?= e($a['id']) ?>"><?= e($a['first_name'] . ' ' . $a['last_name'] . ', ' . date('M j', strtotime($a['appointment_date']))) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Item
                        <select name="usage_item_id" id="mat-item">
                            <option value="">None</option>
                            <?php foreach ($items as $i): ?>
                                <option value="<?= e($i['id']) ?>"><?= e($i['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <small>Choose a booking, an item or both.</small>
                    </label>
                </div>
                <label>Note (optional)<input type="text" name="note"></label>
                <button class="btn dash-solid" type="submit">Save</button>
            </form>
            <form method="post" class="plain-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="minimum">
                <h2>Minimum</h2>
                <label>Warn me when stock reaches<input type="number" name="reorder_level" min="0" step="0.01" value="<?= e((string) (float) $mat['reorder_level']) ?>" required></label>
                <button class="btn dash-solid" type="submit">Save</button>
            </form>
        </aside>
    </div>
</div>
<script nonce="<?= csp_nonce() ?>">
(function () {
    var by = function (id) { return document.getElementById(id); };
    var type = by('mat-type'), qty = by('mat-qty'), appt = by('mat-appt'), item = by('mat-item');
    var sync = function () {
        var used = type.value === 'used_in_service', count = type.value === 'adjustment';
        by('mat-hint').hidden = !count;
        by('mat-use').hidden = !used;
        if (count) qty.removeAttribute('min'); else qty.min = '0.01';
        appt.setCustomValidity(used && !appt.value && !item.value ? 'Choose the booking or the item it was used for.' : '');
    };
    [type, appt, item].forEach(function (el) { el.addEventListener('change', sync); });
    sync();
})();
</script>
<?php require __DIR__ . '/../partials/foot.php'; ?>
