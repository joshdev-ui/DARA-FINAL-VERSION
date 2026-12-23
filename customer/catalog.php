<?php
// Storefront catalog - visually separates Dahab's Upholstery (Furniture for Sale)
// and Aria Aeshia Rental Service (Event Rentals per Day) via visual switcher cards,
// dual-identity item badges, and sectioned browsing when viewing All Offerings.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../partials/icons.php';
require_once __DIR__ . '/../partials/storefront_card.php';

expire_stale_pending();
$d = db();

// Lightweight public JSON endpoint for live Search Modal previews.
if (($_GET['ajax'] ?? '') === 'search') {
    header('Content-Type: application/json; charset=utf-8');
    $sq = trim($_GET['q'] ?? '');
    $st = in_array($_GET['type'] ?? '', ['product', 'rental'], true) ? $_GET['type'] : '';
    $w = ['i.is_available = TRUE'];
    $p = [];
    if ($st !== '') {
        $w[] = 'i.item_type = :t';
        $p['t'] = $st;
    }
    if ($sq !== '') {
        $w[] = '(i.name ILIKE :q OR c.name ILIKE :q OR COALESCE(i.description, \'\') ILIKE :q)';
        $p['q'] = '%' . addcslashes($sq, '%_\\') . '%';
    }
    $sStmt = $d->prepare(
        "SELECT i.id, i.name, i.item_type, i.price, i.rental_cost, i.stock_quantity,
                c.name AS category,
                COALESCE((SELECT x.image_path FROM item_images x WHERE x.item_id = i.id
                           ORDER BY x.is_primary DESC, x.sort_order ASC LIMIT 1),
                         'assets/images/7561276.jpg') AS image
           FROM items i JOIN categories c ON c.id = i.category_id
          WHERE " . implode(' AND ', $w) . "
          ORDER BY i.item_type ASC, i.name ASC
          LIMIT 6"
    );
    $sStmt->execute($p);
    $found = [];
    foreach ($sStmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $isRent = $r['item_type'] === 'rental';
        $found[] = [
            'id'       => $r['id'],
            'href'     => url('/customer/item.php?id=' . urlencode($r['id'])),
            'name'     => $r['name'],
            'category' => $r['category'],
            'rental'   => $isRent,
            'business' => $isRent ? 'Aria Aeshia Rentals' : "Dahab's Upholstery",
            'price'    => html_entity_decode(money($isRent ? $r['rental_cost'] : $r['price'])),
            'unit'     => $isRent ? 'per day' : '',
            'stock'    => (int) $r['stock_quantity'],
            'image'    => url('/' . $r['image']),
        ];
    }
    echo json_encode(['items' => $found]);
    exit;
}

// ---- read + validate filters (all GET, no JS required) ----
$type = in_array($_GET['type'] ?? '', ['product', 'rental'], true) ? $_GET['type'] : '';
$q = trim($_GET['q'] ?? '');
$sort = $_GET['sort'] ?? 'Featured';
if (!in_array($sort, ['Featured', 'Newest', 'Price: low to high', 'Price: high to low', 'Name'], true)) {
    $sort = 'Featured';
}
$availability = $_GET['availability'] ?? 'All availability';
if (!in_array($availability, ['All availability', 'Available', 'Low stock', 'Unavailable'], true)) {
    $availability = 'All availability';
}
$price = in_array($_GET['price'] ?? '', ['under', 'mid', 'over'], true) ? $_GET['price'] : '';

// Live counts per mode for the 3-card visual switcher.
$modeCounts = $d->query(
    "SELECT COUNT(*)::int AS all_n,
            COUNT(*) FILTER (WHERE item_type = 'product')::int AS prod_n,
            COUNT(*) FILTER (WHERE item_type = 'rental')::int AS rent_n
       FROM items
      WHERE is_available = TRUE"
)->fetch(PDO::FETCH_ASSOC) ?: ['all_n' => 0, 'prod_n' => 0, 'rent_n' => 0];

// Category filter list (scoped to active type when selected so rental categories don't clutter furniture & vice versa).
if ($type !== '') {
    $catStmt = $d->prepare('SELECT DISTINCT c.name FROM categories c JOIN items i ON i.category_id = c.id WHERE i.is_available = TRUE AND i.item_type = :t ORDER BY c.name');
    $catStmt->execute(['t' => $type]);
    $cats = $catStmt->fetchAll(PDO::FETCH_COLUMN);
} else {
    $cats = $d->query('SELECT DISTINCT c.name FROM categories c JOIN items i ON i.category_id = c.id WHERE i.is_available = TRUE ORDER BY c.name')->fetchAll(PDO::FETCH_COLUMN);
}
$category = in_array($_GET['category'] ?? '', $cats, true) ? $_GET['category'] : '';

// ---- texts & realistic price brackets per view ----
if ($type === 'rental') {
    $pageHeading = 'Rentals';
    $desc = 'Rates are per item, per day. The start and end dates both count.';
    $placeholder = 'Search rentals';
    [$low, $high] = [100, 300];
    $priceUnitSuffix = ' / day';
} elseif ($type === 'product') {
    $pageHeading = 'Products';
    $desc = 'Pick up at the shop or have it delivered.';
    $placeholder = 'Search products';
    [$low, $high] = [1000, 2500];
    $priceUnitSuffix = '';
} else {
    $pageHeading = 'All items';
    $desc = 'Furniture to buy and event items to rent.';
    $placeholder = 'Search all items';
    [$low, $high] = [0, 0];
    $priceUnitSuffix = '';
}

$title = $pageHeading;

// ---- build the query ----
$where = ['i.is_available = TRUE'];
$params = [];
if ($type)     { $where[] = 'i.item_type = :type'; $params['type'] = $type; }
if ($q !== '') { $where[] = '(i.name ILIKE :qw OR c.name ILIKE :qw)'; $params['qw'] = '%' . addcslashes($q, '%_\\') . '%'; }
if ($category) { $where[] = 'c.name = :cat'; $params['cat'] = $category; }
if ($availability === 'Available')   { $where[] = 'i.stock_quantity > 0'; }
if ($availability === 'Low stock')   { $where[] = 'i.stock_quantity > 0 AND i.stock_quantity <= 2'; }
if ($availability === 'Unavailable') { $where[] = 'i.stock_quantity = 0'; }
if ($price && $type) {
    $field = $type === 'rental' ? 'i.rental_cost' : 'i.price';
    if ($price === 'under') { $where[] = "$field < :pl"; $params['pl'] = $low; }
    if ($price === 'mid')   { $where[] = "$field BETWEEN :pl AND :ph"; $params['pl'] = $low; $params['ph'] = $high; }
    if ($price === 'over')  { $where[] = "$field > :ph"; $params['ph'] = $high; }
}

$orderBy = match ($sort) {
    'Newest'             => 'i.created_at DESC',
    'Price: low to high' => 'COALESCE(i.price, i.rental_cost) ASC',
    'Price: high to low' => 'COALESCE(i.price, i.rental_cost) DESC',
    default              => 'i.name ASC',
};

$sql = "SELECT i.id, i.name, i.item_type, i.business, i.price, i.rental_cost, i.stock_quantity, i.is_preview,
               c.name AS category,
               COALESCE((SELECT x.image_path FROM item_images x WHERE x.item_id = i.id
                          ORDER BY x.is_primary DESC, x.sort_order ASC LIMIT 1),
                        'assets/images/7561276.jpg') AS image
          FROM items i JOIN categories c ON c.id = i.category_id
         WHERE " . implode(' AND ', $where) . '
         ORDER BY ' . $orderBy;
$stmt = $d->prepare($sql);
$stmt->execute($params);
$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

$isPriceSort = in_array($sort, ['Price: low to high', 'Price: high to low'], true);
$splitSections = ($type === '' && !$isPriceSort);
$saleItems = [];
$rentalItems = [];
if ($splitSections) {
    foreach ($items as $it) {
        if ($it['item_type'] === 'rental') {
            $rentalItems[] = $it;
        } else {
            $saleItems[] = $it;
        }
    }
}

require __DIR__ . '/../partials/head.php';
$hasFilters = $q !== '' || $category !== '' || $availability !== 'All availability' || $price !== '';
$baseUrl = '/customer/catalog.php' . ($type ? '?type=' . urlencode($type) : '');
?>
<div class="page-container catalog-page <?= $type === 'rental' ? 'catalog-mode-rent' : ($type === 'product' ? 'catalog-mode-sale' : 'catalog-mode-all') ?>">
    <div class="page-title catalog-hero-head">
        <h1><?= e($pageHeading) ?></h1>
        <p><?= e($desc) ?></p>
        <?php if ($type === 'rental' && in_array(current_user()['role'] ?? 'customer', ['customer'], true)): ?>
            <p>
                <a class="button sage" href="<?= url(current_user() && current_user()['role'] === 'customer' ? '/customer/reserve.php' : '/login.php') ?>">Reserve several items</a>
            </p>
        <?php endif; ?>
    </div>

    <nav class="mode-switcher" aria-label="Choose what to browse">
        <?php foreach ([['', 'All items', 'all_n', 'all'], ['product', 'Products', 'prod_n', 'sale'], ['rental', 'Rentals', 'rent_n', 'rent']] as [$modeType, $modeLabel, $modeCount, $modeClass]): ?>
        <a class="mode-card mode-card-<?= $modeClass ?> <?= $type === $modeType ? 'active' : '' ?>"
           <?= $type === $modeType ? 'aria-current="page"' : '' ?>
           href="<?= url('/customer/catalog.php' . ($modeType !== '' ? '?type=' . $modeType : '')) ?>">
            <strong><?= $modeLabel ?></strong> <span class="mode-card-count"><?= (int) $modeCounts[$modeCount] ?></span>
        </a>
        <?php endforeach; ?>
    </nav>

    <?php // One plain GET form. assets/motion/storefront.js updates the results without a page load. ?>
    <form class="catalog-toolbar" method="get" action="<?= url('/customer/catalog.php') ?>" data-catalog>
        <?php if ($type !== ''): ?><input type="hidden" name="type" value="<?= e($type) ?>"><?php endif; ?>
        <div class="search-input">
            <?= icon_search(18) ?>
            <input type="search" name="q" aria-label="Search the catalog" placeholder="<?= e($placeholder) ?>" value="<?= e($q) ?>">
        </div>
        <select name="category" aria-label="Category">
            <option value="">All categories</option>
            <?php foreach ($cats as $cn): ?>
                <option value="<?= e($cn) ?>" <?= $category === $cn ? 'selected' : '' ?>><?= e($cn) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="availability" aria-label="Availability">
            <?php foreach (['All availability', 'Available', 'Low stock', 'Unavailable'] as $a): ?>
                <option value="<?= e($a) ?>" <?= $availability === $a ? 'selected' : '' ?>><?= $a === 'All availability' ? 'Any availability' : e($a) ?></option>
            <?php endforeach; ?>
        </select>
        <?php if ($type): ?>
        <select name="price" aria-label="Price">
            <option value="">Any price</option>
            <option value="under" <?= $price === 'under' ? 'selected' : '' ?>>Under &#8369;<?= number_format($low) ?></option>
            <option value="mid" <?= $price === 'mid' ? 'selected' : '' ?>>&#8369;<?= number_format($low) ?> to &#8369;<?= number_format($high) ?></option>
            <option value="over" <?= $price === 'over' ? 'selected' : '' ?>>Over &#8369;<?= number_format($high) ?></option>
        </select>
        <?php endif; ?>
        <select name="sort" aria-label="Sort">
            <?php foreach (['Featured', 'Newest', 'Price: low to high', 'Price: high to low', 'Name'] as $s): ?>
                <option value="<?= e($s) ?>" <?= $sort === $s ? 'selected' : '' ?>><?= e($s) ?></option>
            <?php endforeach; ?>
        </select>
        <button class="button catalog-apply" type="submit">Apply</button>
    </form>

    <div class="catalog-results" data-results>
        <p class="visually-hidden" role="status"><?= count($items) ?> <?= count($items) === 1 ? 'item' : 'items' ?></p>
        <?php if (!$items): ?>
            <div class="empty-state">
                <h3>Nothing matches your search</h3>
                <?php if ($hasFilters): ?><p><a class="button secondary" href="<?= url($baseUrl) ?>">Clear filters</a></p><?php endif; ?>
            </div>
        <?php elseif ($splitSections): ?>
            <?php foreach ([['Products', $saleItems], ['Rentals', $rentalItems]] as [$groupTitle, $groupItems]): if (!$groupItems) continue; ?>
                <section class="catalog-group-section">
                    <h2><?= $groupTitle ?></h2>
                    <div class="product-grid">
                        <?php foreach ($groupItems as $i) render_storefront_card($i); ?>
                    </div>
                </section>
            <?php endforeach; ?>
        <?php else: ?>
            <div class="product-grid">
                <?php foreach ($items as $i) render_storefront_card($i); ?>
            </div>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
