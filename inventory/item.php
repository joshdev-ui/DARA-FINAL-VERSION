<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../partials/icons.php';
$me = require_role('inventory_staff', 'admin');

if (!uuid_ok($_GET['id'] ?? null)) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }
$iid = $_GET['id'];

// ---------- POST: stock adjustment or reorder level ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';
    $db = db();

    if ($action === 'adjust') {
        $type = $_POST['change_type'] ?? '';
        $qty  = (int) ($_POST['quantity'] ?? 0);
        $note = trim($_POST['note'] ?? '');
        if (!in_array($type, ['restock', 'sale', 'adjustment'], true)) {
            flash_set('error', 'Invalid change type.'); redirect('/inventory/item.php?id=' . urlencode($iid));
        }
        // Convert the form input into a signed stock delta.
        $delta = match ($type) {
            'restock'    => abs($qty),
            'sale'       => -abs($qty),
            'adjustment' => $qty, // may be negative (e.g. corrected count)
        };
        if ($delta === 0) { flash_set('error', 'Quantity cannot be zero.'); redirect('/inventory/item.php?id=' . urlencode($iid)); }

        try {
            $db->beginTransaction();
            $cur = $db->prepare('SELECT stock_quantity FROM items WHERE id = :id FOR UPDATE');
            $cur->execute(['id' => $iid]);
            $stock = (int) $cur->fetchColumn();
            if ($stock === false) throw new RuntimeException('Item not found.');
            if ($stock + $delta < 0) throw new RuntimeException('There are only ' . $stock . ' in stock.');

            $db->prepare('UPDATE items SET stock_quantity = stock_quantity + :d, updated_at = now() WHERE id = :id')
               ->execute(['d' => $delta, 'id' => $iid]);
            $db->prepare(
                'INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
                 VALUES (:i, :me, :t, :q, :n)'
            )->execute(['i' => $iid, 'me' => $me['id'], 't' => $type, 'q' => $delta, 'n' => $note !== '' ? $note : null]);
            $db->commit();
            flash_set('ok', 'Stock saved: ' . ($delta > 0 ? '+' : '') . $delta . '.');
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            flash_set('error', 'Not saved. ' . user_error_message($ex, 'Please try again.'));
        }
        redirect('/inventory/item.php?id=' . urlencode($iid));
    }

    if ($action === 'reorder') {
        $lvl = (int) ($_POST['reorder_level'] ?? -1);
        if ($lvl < 0) { flash_set('error', 'The minimum cannot be negative.'); }
        else {
            db()->prepare('UPDATE items SET reorder_level = :l, updated_at = now() WHERE id = :id')
               ->execute(['l' => $lvl, 'id' => $iid]);
            flash_set('ok', 'Minimum saved.');
        }
        redirect('/inventory/item.php?id=' . urlencode($iid));
    }

    flash_set('error', 'Unknown action.');
    redirect('/inventory/item.php?id=' . urlencode($iid));
}

// ---------- GET ----------
$stmt = db()->prepare(
    'SELECT i.*, c.name AS category FROM items i
      JOIN categories c ON c.id = i.category_id WHERE i.id = :id'
);
$stmt->execute(['id' => $iid]);
$item = $stmt->fetch();
if (!$item) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }

$logs = db()->prepare(
    'SELECT l.*, u.first_name, u.last_name FROM inventory_logs l
      LEFT JOIN users u ON u.id = l.changed_by
     WHERE l.item_id = :id ORDER BY l.created_at DESC LIMIT 40'
);
$logs->execute(['id' => $iid]);
$logs = $logs->fetchAll();

$sample = !empty($item['is_preview']); // shown in the shop, never sold
$isLow = !$sample && !empty($item['is_available']) && (int) $item['stock_quantity'] <= (int) $item['reorder_level'];
$rental = $item['item_type'] === 'rental';

$title = $item['name'];
require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <a class="back-link" href="<?= url('/inventory/items.php') ?>"><?= icon_arrow_right(18) ?><span>Catalog</span></a>
    <div class="page-top">
        <h1><?= e($item['name']) ?></h1>
        <?php if ($me['role'] === 'admin'): ?>
            <div class="page-actions"><a class="text-link" href="<?= url('/inventory/item_edit.php?id=' . urlencode($iid)) ?>">Edit item</a></div>
        <?php endif; ?>
    </div>

    <section class="dash-figures figures-auto" aria-label="Summary">
        <div><?= icon_package(24) ?><strong><?= number_format((int) $item['stock_quantity']) ?></strong><span>In stock</span></div>
        <div><?= icon_alert_circle(24) ?><strong><?= number_format((int) $item['reorder_level']) ?></strong><span>Minimum</span></div>
        <div><?= icon_wallet(24) ?><strong><?= $sample ? 'Sample' : money($rental ? $item['rental_cost'] : $item['price']) ?></strong><span><?= $sample ? 'Not for sale' : ($rental ? 'A day' : 'Price') ?></span></div>
        <div><?= icon_layers(24) ?><strong><?= $rental ? 'Rentals' : 'Upholstery' ?></strong><span><?= e($item['category']) ?></span></div>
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
                    <thead><tr><th>When</th><th>What</th><th class="num">Pieces</th><th>By</th><th>Note</th></tr></thead>
                    <tbody>
                    <?php foreach ($logs as $l): $chg = (int) $l['quantity_change']; ?>
                        <tr data-so-row>
                            <td class="nowrap"><?= date('M j, Y', strtotime($l['created_at'])) ?><small><?= date('g:i A', strtotime($l['created_at'])) ?></small></td>
                            <td><?= staff_change($l['change_type']) ?></td>
                            <td class="num" data-label="Pieces"><b class="<?= $chg > 0 ? 'is-plus' : 'is-minus' ?>"><?= ($chg > 0 ? '+' : '') . number_format($chg) ?></b></td>
                            <td data-label="By"><?= e(trim(($l['first_name'] ?? 'System') . ' ' . ($l['last_name'] ?? ''))) ?></td>
                            <td class="wide"><?= $l['note'] ? e($l['note']) : '' ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            <?php endif; ?>
        </section>

        <aside>
            <form method="post" class="plain-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="adjust">
                <h2>Change stock</h2>
                <label>What happened?
                    <select name="change_type" id="it-type">
                        <option value="restock">New pieces arrived</option>
                        <option value="sale">Pieces were sold</option>
                        <option value="adjustment">The count was wrong</option>
                    </select>
                </label>
                <label>Pieces<input type="number" name="quantity" required value="1">
                    <small id="it-hint" hidden>Use a minus to take away, like -3.</small></label>
                <label>Note (optional)<input type="text" name="note"></label>
                <button class="btn dash-solid" type="submit">Save</button>
            </form>
            <form method="post" class="plain-form">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="reorder">
                <h2>Minimum</h2>
                <label>Warn me when stock reaches<input type="number" name="reorder_level" min="0" value="<?= (int) $item['reorder_level'] ?>" required></label>
                <button class="btn dash-solid" type="submit">Save</button>
            </form>
        </aside>
    </div>
</div>
<script nonce="<?= csp_nonce() ?>">
(function () {
    var type = document.getElementById('it-type'), hint = document.getElementById('it-hint');
    var sync = function () { hint.hidden = type.value !== 'adjustment'; };
    type.addEventListener('change', sync);
    sync();
})();
</script>
<?php require __DIR__ . '/../partials/foot.php'; ?>
