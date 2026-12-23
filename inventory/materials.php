<?php
// Workshop materials: the list, and a form to add a new one.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
$me = require_role('inventory_staff');
$title = 'Materials';
$units = ['yard' => 'Yards', 'meter' => 'Meters', 'roll' => 'Rolls', 'piece' => 'Pieces'];
$MAX = 99999999.0; // the most the database column can hold

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $text  = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    $name  = $text('name');
    $unit  = $text('unit');
    $stock = $text('stock_quantity') === '' ? '0' : $text('stock_quantity');
    $min   = $text('reorder_level') === '' ? '0' : $text('reorder_level');
    $db = db();
    try {
        if ($name === '') throw new RuntimeException('Type the name of the material.');
        if (mb_strlen($name) > 100) throw new RuntimeException('The name is too long. Use up to 100 letters.');
        if (!isset($units[$unit])) throw new RuntimeException('Choose how it is measured.');
        foreach ([$stock, $min] as $n) {
            if (!is_numeric($n) || (float) $n < 0 || (float) $n > $MAX) throw new RuntimeException('Stock and minimum must be 0 or more.');
        }
        $same = $db->prepare('SELECT 1 FROM materials WHERE lower(name) = lower(:n) AND is_active = TRUE');
        $same->execute(['n' => $name]);
        if ($same->fetch()) throw new RuntimeException('"' . $name . '" is already on the list.');

        $db->beginTransaction();
        $add = $db->prepare(
            'INSERT INTO materials (name, unit, stock_quantity, reorder_level) VALUES (:n, :u, :s, :r) RETURNING id'
        );
        $add->execute(['n' => $name, 'u' => $unit,
                       's' => number_format((float) $stock, 2, '.', ''), 'r' => number_format((float) $min, 2, '.', '')]);
        $id = $add->fetchColumn();
        if (round((float) $stock, 2) > 0) {
            $db->prepare(
                "INSERT INTO material_logs (material_id, changed_by, change_type, quantity_change, note)
                 VALUES (:m, :me, 'restock', :q, 'First count')"
            )->execute(['m' => $id, 'me' => $me['id'], 'q' => number_format((float) $stock, 2, '.', '')]);
        }
        $db->commit();
        flash_set('ok', $name . ' added.');
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        $_SESSION['material_form'] = compact('name', 'unit', 'stock', 'min'); // keep what was typed
        flash_set('error', 'Not saved. ' . user_error_message($ex, 'Please try again.'));
    }
    redirect('/inventory/materials.php');
}

$old = is_array($_SESSION['material_form'] ?? null) ? $_SESSION['material_form'] : null;
unset($_SESSION['material_form']);

$rows = db()->query('SELECT * FROM materials WHERE is_active = TRUE ORDER BY name')->fetchAll();
$isLow = static fn(array $m): bool => (float) $m['stock_quantity'] <= (float) $m['reorder_level'];
$lowCount = count(array_filter($rows, $isLow));
$start = ($_GET['show'] ?? '') === 'low' ? 'low' : 'all';

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash" data-so-table-scope data-so-page-size="12" data-so-pay-start="<?= $start ?>">
    <div class="page-top">
        <h1>Materials</h1>
        <div class="page-actions">
            <button type="button" class="btn dash-solid" data-toggle-panel="addMaterial" aria-expanded="<?= $old ? 'true' : 'false' ?>" aria-controls="addMaterial"><?= icon_plus_circle(18) ?>Add material</button>
        </div>
    </div>

    <form method="post" class="add-panel" id="addMaterial"<?= $old ? '' : ' hidden' ?>>
        <?= csrf_field() ?>
        <h2>Add material</h2>
        <div class="field-row">
            <label>Name<input type="text" name="name" required maxlength="100" value="<?= e($old['name'] ?? '') ?>"></label>
            <label>Measured in
                <select name="unit" required>
                    <?php foreach ($units as $key => $word): ?>
                        <option value="<?= $key ?>"<?= ($old['unit'] ?? '') === $key ? ' selected' : '' ?>><?= $word ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <label>In stock now<input type="number" name="stock_quantity" required min="0" step="0.01" value="<?= e($old['stock'] ?? '0') ?>"></label>
            <label>Warn me when stock reaches<input type="number" name="reorder_level" required min="0" step="0.01" value="<?= e($old['min'] ?? '0') ?>"></label>
        </div>
        <div class="page-actions">
            <button type="submit" class="btn dash-solid">Save material</button>
            <button type="button" class="text-link" data-toggle-panel="addMaterial">Cancel</button>
        </div>
    </form>

    <div class="page-filters">
        <div class="dash-tabs" role="group" aria-label="Show only">
            <button type="button" class="<?= $start === 'all' ? 'active' : '' ?>" data-so-pay-filter="all">All <span class="n"><?= count($rows) ?></span></button>
            <button type="button" class="<?= $start === 'low' ? 'active' : '' ?>" data-so-pay-filter="low">Low stock <span class="n<?= $lowCount > 0 ? ' is-bad' : '' ?>"><?= $lowCount ?></span></button>
        </div>
        <div class="page-tools"><?= staff_search('Search', 'data-so-search') ?></div>
    </div>

    <?php if (!$rows): ?>
        <p class="page-empty">No materials yet.</p>
    <?php else: ?>
        <div class="table-wrap">
        <table class="plain-table">
            <thead><tr><th>Material</th><th class="num">Stock</th><th class="num">Minimum</th><th></th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $m): $low = $isLow($m); ?>
                <tr data-so-row data-so-pay="<?= $low ? 'low' : 'ok' ?>" data-so-haystack="<?= e(mb_strtolower($m['name'] . ' ' . $m['unit'])) ?>">
                    <td><b><?= e($m['name']) ?></b></td>
                    <td class="num" data-label="Stock"><b><?= e(staff_amount($m['stock_quantity'], $m['unit'])) ?></b></td>
                    <td class="num" data-label="Minimum"><?= e(staff_amount($m['reorder_level'], $m['unit'])) ?></td>
                    <td class="state-cell"><?= !$low ? '' : ((float) $m['stock_quantity'] <= 0 ? staff_state('out', 'Out of stock') : staff_state('low', 'Low stock')) ?></td>
                    <td class="row-links"><a href="<?= url('/inventory/material.php?id=' . urlencode($m['id'])) ?>">Stock</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p class="page-empty" data-so-empty hidden>Nothing found.</p>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
