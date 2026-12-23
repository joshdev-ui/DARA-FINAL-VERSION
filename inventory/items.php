<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
$me = require_role('inventory_staff', 'admin', 'sales_staff');
$canEdit = in_array($me['role'], ['admin', 'sales_staff'], true);
$title = 'Catalog';

// Business tabs: All, Dahab's Upholstery, Aria Aeshia Rentals.
$biz = $_GET['business'] ?? '';
if (!in_array($biz, ['rental', 'upholstery'], true)) {
    $biz = '';
}

$db = db();

// Counts per business for tab badges.
$bizCounts = ['all' => 0, 'upholstery' => 0, 'rental' => 0];
foreach ($db->query('SELECT business::text AS b, COUNT(*)::int AS n FROM items GROUP BY business')->fetchAll(PDO::FETCH_ASSOC) as $bc) {
    $bizCounts[$bc['b']] = (int) $bc['n'];
    $bizCounts['all'] += (int) $bc['n'];
}

$sql = 'SELECT i.*, c.name AS category,
               (SELECT x.image_path FROM item_images x WHERE x.item_id = i.id
                 ORDER BY x.is_primary DESC, x.sort_order ASC, x.created_at DESC LIMIT 1) AS image
          FROM items i
          JOIN categories c ON c.id = i.category_id';
$params = [];
if ($biz !== '') {
    $sql .= ' WHERE i.business = :biz';
    $params['biz'] = $biz;
}
$sql .= ' ORDER BY i.business, i.name';
$stmt = $db->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Summary metrics & distinct categories for the current view.
$totalItems = count($rows);
$lowCount = 0;
$hiddenCount = 0;
$categories = [];
foreach ($rows as $r) {
    $st = (int) $r['stock_quantity'];
    $re = (int) $r['reorder_level'];
    if ($st <= $re && !empty($r['is_available']) && empty($r['is_preview'])) $lowCount++;
    if (empty($r['is_available'])) $hiddenCount++;
    $cat = (string) $r['category'];
    $categories[$cat] = true;
}
$categoryList = array_keys($categories);
sort($categoryList);

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>

<div class="admin-shell dash" id="catalogConsole" data-cat-start="<?= ($_GET['show'] ?? '') === 'low' ? 'low' : 'all' ?>">
    <div class="page-top">
        <h1>Catalog</h1>
        <div class="page-actions">
            <?php if ($canEdit): ?>
                <a class="btn dash-solid" href="<?= url('/inventory/item_edit.php') ?>"><?= icon_plus_circle(18) ?>Add item</a>
            <?php endif; ?>
        </div>
    </div>

    <div class="page-filters">
        <nav class="dash-tabs" aria-label="Shop">
            <?php foreach (['' => ['All', 'all'], 'upholstery' => ['Upholstery', 'upholstery'], 'rental' => ['Rentals', 'rental']] as $key => [$word, $countKey]): ?>
                <a href="<?= url('/inventory/items.php' . ($key !== '' ? '?business=' . $key : '')) ?>"<?= $biz === $key ? ' class="active" aria-current="page"' : '' ?>><?= $word ?> <span class="n"><?= $bizCounts[$countKey] ?></span></a>
            <?php endforeach; ?>
        </nav>
        <div class="dash-tabs" role="group" aria-label="Show only">
            <button type="button" data-cat-status="low" aria-pressed="false">Low stock <span class="n<?= $lowCount > 0 ? ' is-bad' : '' ?>"><?= $lowCount ?></span></button>
            <button type="button" data-cat-status="hidden" aria-pressed="false">Hidden <span class="n"><?= $hiddenCount ?></span></button>
        </div>
        <div class="page-tools">
            <?= staff_search('Search', 'id="catSearchInput"') ?>
            <?php if (count($categoryList) > 1): ?>
                <select id="catCategoryFilter" class="staff-select" aria-label="Category">
                    <option value="">All categories</option>
                    <?php foreach ($categoryList as $cat): ?>
                        <option value="<?= e(strtolower($cat)) ?>"><?= e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            <?php endif; ?>
            <select id="catSortSelect" class="staff-select" aria-label="Sort">
                <option value="name-asc">Name A to Z</option>
                <option value="stock-asc">Lowest stock</option>
                <option value="stock-desc">Highest stock</option>
                <option value="price-asc">Lowest price</option>
                <option value="price-desc">Highest price</option>
            </select>
            <div class="view-icons" role="group" aria-label="Layout">
                <button type="button" data-cat-view="table" aria-label="List" title="List"><?= icon_menu(20) ?></button>
                <button type="button" data-cat-view="grid" aria-label="Photos" title="Photos"><?= icon_layout_dashboard(20) ?></button>
            </div>
        </div>
    </div>

    <?php if (!$rows): ?>
        <p class="page-empty">No items here yet.</p>
    <?php else: ?>
        <?php
        // The same numbers for both layouts.
        foreach ($rows as &$i) {
            $i['rental']  = ($i['item_type'] ?? '') === 'rental';
            $i['preview'] = !$i['rental'] && !empty($i['is_preview']);
            $i['unit']    = (float) ($i['rental'] ? $i['rental_cost'] : $i['price']);
            $st = (int) $i['stock_quantity'];
            $i['state'] = match (true) {
                empty($i['is_available'])         => staff_state('hidden'),
                $i['preview']                     => staff_state('hidden', 'Preview only'),
                $st <= 0                          => staff_state('out', 'Out of stock'),
                $st <= (int) $i['reorder_level']  => staff_state('low', 'Low stock'),
                default                           => '',
            };
            $i['data'] = 'data-name="' . e(strtolower($i['name'])) . '"'
                . ' data-search="' . e(strtolower($i['name'] . ' ' . $i['category'] . ' ' . $i['business'] . ' ' . $i['item_type'])) . '"'
                . ' data-category="' . e(strtolower($i['category'])) . '" data-stock="' . $st . '" data-price="' . $i['unit'] . '"'
                . ' data-low="' . (!$i['preview'] && !empty($i['is_available']) && $st <= (int) $i['reorder_level'] ? 1 : 0) . '" data-hidden="' . (empty($i['is_available']) ? 1 : 0) . '"';
        }
        unset($i);
        $photo = static fn(array $i): string => !empty($i['image'])
            ? '<img src="' . url('/' . e($i['image'])) . '" alt="" loading="lazy">'
            : '<span class="no-photo">' . icon_image(24) . '</span>';
        $links = static function (array $i) use ($canEdit, $me): string {
            $id = urlencode($i['id']);
            return ($me['role'] !== 'sales_staff' ? '<a href="' . url('/inventory/item.php?id=' . $id) . '">Stock</a>' : '')
                . ($canEdit ? '<a href="' . url('/inventory/item_edit.php?id=' . $id) . '">Edit</a>' : '');
        };
        ?>
        <table class="plain-table" data-no-paginate id="catTableView">
            <thead><tr><th>Item</th><th>Shop</th><th class="num">Price</th><th class="num">Stock</th><th class="num">Minimum</th><th></th><th></th></tr></thead>
            <tbody id="catTableBody">
                <?php foreach ($rows as $i): ?>
                <tr data-cat-item <?= $i['data'] ?>>
                    <td><div class="with-photo"><?= $photo($i) ?><span><b><?= e($i['name']) ?></b><small><?= e($i['category']) ?><?= !empty($i['model_path']) ? ', 3D' : '' ?></small></span></div></td>
                    <td data-label="Shop"><?= $i['rental'] ? 'Rentals' : 'Upholstery' ?></td>
                    <td class="num" data-label="Price"><?= $i['preview'] ? '-' : money($i['unit']) . ($i['rental'] ? ' a day' : '') ?></td>
                    <td class="num" data-label="Stock"><b><?= $i['preview'] ? '-' : number_format((int) $i['stock_quantity']) ?></b></td>
                    <td class="num" data-label="Minimum"><?= $i['preview'] ? '-' : number_format((int) $i['reorder_level']) ?></td>
                    <td class="state-cell"><?= $i['state'] ?></td>
                    <td class="row-links"><?= $links($i) ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>

        <div class="photo-grid" id="catGridView" hidden>
            <?php foreach ($rows as $i): ?>
            <article data-cat-card <?= $i['data'] ?>>
                <?= $photo($i) ?>
                <h2><?= e($i['name']) ?></h2>
                <p><?= $i['preview'] ? 'Preview only' : money($i['unit']) . ($i['rental'] ? ' a day' : '') . ', ' . number_format((int) $i['stock_quantity']) . ' in stock' ?></p>
                <?= $i['preview'] ? '' : $i['state'] ?>
                <div class="row-links"><?= $links($i) ?></div>
            </article>
            <?php endforeach; ?>
        </div>

        <p class="page-empty" id="catNoMatch" hidden><span id="catEmptyText"></span> <button type="button" class="text-link" id="catNoMatchReset">Show all</button></p>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../partials/foot.php'; ?>
