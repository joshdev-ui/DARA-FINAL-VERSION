<?php
// Inventory staff home: what to restock and the latest stock changes.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_role('inventory_staff');
$title = 'Dashboard';

$db = db();
$lowItems = $db->query(
    'SELECT id, name, stock_quantity, reorder_level, business FROM items
      WHERE stock_quantity <= reorder_level AND is_available = TRUE AND is_preview = FALSE
      ORDER BY stock_quantity::float / GREATEST(reorder_level, 1), name'
)->fetchAll();
$lowMats = $db->query(
    'SELECT id, name, stock_quantity, reorder_level, unit FROM materials
      WHERE stock_quantity <= reorder_level AND is_active = TRUE
      ORDER BY stock_quantity / GREATEST(reorder_level, 1), name'
)->fetchAll();
$itemCount = (int) $db->query('SELECT COUNT(*) FROM items')->fetchColumn();
$matCount  = (int) $db->query('SELECT COUNT(*) FROM materials WHERE is_active = TRUE')->fetchColumn();

$changes = $db->query(
    "SELECT * FROM (
        (SELECT 'item' AS kind, i.id, i.name, 'piece' AS unit, l.change_type::text AS change_type,
                l.quantity_change::numeric AS qty, l.note, l.created_at, u.first_name, u.last_name
           FROM inventory_logs l JOIN items i ON i.id = l.item_id LEFT JOIN users u ON u.id = l.changed_by
          ORDER BY l.created_at DESC LIMIT 8)
        UNION ALL
        (SELECT 'material', m.id, m.name, m.unit::text, l.change_type::text,
                l.quantity_change, l.note, l.created_at, u.first_name, u.last_name
           FROM material_logs l JOIN materials m ON m.id = l.material_id LEFT JOIN users u ON u.id = l.changed_by
          ORDER BY l.created_at DESC LIMIT 8)
     ) c ORDER BY created_at DESC LIMIT 8"
)->fetchAll();

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <h1>Dashboard</h1>

    <section class="dash-figures figures-auto" aria-label="Summary">
        <a href="<?= url('/inventory/items.php?show=low') ?>"><?= icon_alert_circle(24) ?><strong<?= $lowItems ? ' class="is-bad"' : '' ?>><?= count($lowItems) ?></strong><span>Items low on stock</span></a>
        <a href="<?= url('/inventory/materials.php?show=low') ?>"><?= icon_alert_circle(24) ?><strong<?= $lowMats ? ' class="is-bad"' : '' ?>><?= count($lowMats) ?></strong><span>Materials low on stock</span></a>
        <a href="<?= url('/inventory/items.php') ?>"><?= icon_package(24) ?><strong><?= $itemCount ?></strong><span>Items</span></a>
        <a href="<?= url('/inventory/materials.php') ?>"><?= icon_layers(24) ?><strong><?= $matCount ?></strong><span>Materials</span></a>
    </section>

    <div class="report-two">
        <section data-so-table-scope data-so-page-size="6" data-so-page-resize="false">
            <h2><?= icon_package(22) ?>Items to restock</h2>
            <?php if (!$lowItems): ?><p class="page-empty">All items have enough stock.</p><?php else: ?>
            <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Item</th><th class="num">Stock</th><th class="num">Minimum</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($lowItems as $i): ?>
                    <tr data-so-row>
                        <td><b><?= e($i['name']) ?></b><small><?= $i['business'] === 'rental' ? 'Rentals' : 'Upholstery' ?></small></td>
                        <td class="num" data-label="Stock"><b class="is-bad"><?= number_format((int) $i['stock_quantity']) ?></b></td>
                        <td class="num" data-label="Minimum"><?= number_format((int) $i['reorder_level']) ?></td>
                        <td class="row-links"><a href="<?= url('/inventory/item.php?id=' . urlencode($i['id'])) ?>">Stock</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>

        <section data-so-table-scope data-so-page-size="6" data-so-page-resize="false">
            <h2><?= icon_layers(22) ?>Materials to restock</h2>
            <?php if (!$lowMats): ?><p class="page-empty">All materials have enough stock.</p><?php else: ?>
            <div class="table-wrap">
            <table class="plain-table">
                <thead><tr><th>Material</th><th class="num">Stock</th><th class="num">Minimum</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($lowMats as $m): ?>
                    <tr data-so-row>
                        <td><b><?= e($m['name']) ?></b></td>
                        <td class="num" data-label="Stock"><b class="is-bad"><?= e(staff_amount($m['stock_quantity'], $m['unit'])) ?></b></td>
                        <td class="num" data-label="Minimum"><?= e(staff_amount($m['reorder_level'], $m['unit'])) ?></td>
                        <td class="row-links"><a href="<?= url('/inventory/material.php?id=' . urlencode($m['id'])) ?>">Stock</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>
    </div>

    <section class="report-part">
        <h2><?= icon_clock_3(22) ?>Latest stock changes</h2>
        <?php if (!$changes): ?><p class="page-empty">No changes yet.</p><?php else: ?>
        <div class="table-wrap">
        <table class="plain-table" data-no-paginate>
            <thead><tr><th>When</th><th>Name</th><th>What</th><th class="num">Change</th><th>By</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($changes as $c): $qty = (float) $c['qty']; ?>
                <tr>
                    <td class="nowrap"><?= date('M j, Y', strtotime($c['created_at'])) ?><small><?= date('g:i A', strtotime($c['created_at'])) ?></small></td>
                    <td><b><?= e($c['name']) ?></b><small><?= $c['kind'] === 'item' ? 'Item' : 'Material' ?></small></td>
                    <td><?= e(staff_change($c['change_type'])) ?></td>
                    <td class="num" data-label="Change"><b class="<?= $qty > 0 ? 'is-plus' : 'is-minus' ?>"><?= ($qty > 0 ? '+' : '') . e(staff_amount($qty, $c['unit'])) ?></b></td>
                    <td data-label="By"><?= e($c['first_name'] !== null ? $c['first_name'] . ' ' . $c['last_name'] : 'System') ?></td>
                    <td class="row-links"><a href="<?= url(($c['kind'] === 'item' ? '/inventory/item.php?id=' : '/inventory/material.php?id=') . urlencode($c['id'])) ?>">Open</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
