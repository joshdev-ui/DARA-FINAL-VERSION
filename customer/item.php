<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../lib/paymongo.php';
require_once __DIR__ . '/../partials/icons.php';

if (!uuid_ok($_GET['id'] ?? null)) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }
expire_stale_pending();

$stmt = db()->prepare(
    "SELECT i.*, c.name AS category,
            COALESCE((SELECT x.image_path FROM item_images x WHERE x.item_id = i.id
                       ORDER BY x.is_primary DESC, x.sort_order ASC LIMIT 1),
                     'assets/images/7561276.jpg') AS image
       FROM items i
       JOIN categories c ON c.id = i.category_id
      WHERE i.id = :id AND i.is_available = TRUE"
);
$stmt->execute(['id' => $_GET['id']]);
$item = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$item) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }

$u = current_user();
$old = is_array($_SESSION['order_form'] ?? null) ? $_SESSION['order_form'] : []; // typed before an error
unset($_SESSION['order_form']);
$val = static fn(string $k, string $else = ''): string => is_string($old[$k] ?? null) ? $old[$k] : $else;
$rental  = $item['item_type'] === 'rental';
$preview = !$rental && !empty($item['is_preview']);
$stock   = (int) $item['stock_quantity'];
$cost    = $rental ? $item['rental_cost'] : $item['price'];
$status  = $stock === 0 ? 'Unavailable' : ($stock <= 2 ? 'Low stock' : 'Available');
$title   = $item['name'];

require __DIR__ . '/../partials/head.php';
?>
<div class="page-container detail-page <?= $rental ? 'detail-is-rental' : 'detail-is-product' ?>">
    <div class="breadcrumbs">
        <a href="<?= url('/') ?>">Home</a> <?= icon_chevron_right(12) ?>
        <a href="<?= url($rental ? '/customer/catalog.php?type=rental' : '/customer/catalog.php?type=product') ?>">
            <?= $rental ? 'Rentals' : 'Products' ?>
        </a> <?= icon_chevron_right(12) ?>
        <span><?= e($item['name']) ?></span>
    </div>

    <div class="detail-grid">
        <div class="gallery">
            <?php // Photo / 3D switch - only offered when the item has a model. The model
                  // file is fetched only when the customer opens the 3D tab, so the page
                  // stays light for everyone else. ?>
            <?php $hasModel = !empty($item['model_path']) && is_file(__DIR__ . '/../' . $item['model_path']); ?>
            <?php if ($hasModel): ?>
            <link rel="stylesheet" href="<?= url('/assets/model-viewer.css') ?>">
            <?php // Tells the browser where the bare name "three" lives. Three.js's own loader
                  // imports it that way, so this map must come before any module script. ?>
            <script nonce="<?= csp_nonce() ?>" type="importmap">
            { "imports": {
                "three": "<?= url('/assets/motion/vendor/three.module.min.js') ?>",
                "three/addons/": "<?= url('/assets/motion/vendor/three/') ?>"
            } }
            </script>
            <div class="media-tabs" role="tablist" aria-label="Product views">
                <button type="button" class="media-tab is-active" role="tab" aria-selected="true" data-media="photo"><?= icon_image(14) ?> Photo</button>
                <button type="button" class="media-tab" role="tab" aria-selected="false" data-media="model" tabindex="-1"><?= icon_rotate_3d(14) ?> View in 3D</button>
            </div>
            <?php endif; ?>

            <div class="gallery-main" data-media-panel="photo">
                <img src="<?= url('/' . e($item['image'])) ?>" alt="<?= e($item['name']) ?>">
            </div>

            <?php if ($hasModel): ?>
            <div class="gallery-main model-viewer" data-media-panel="model" data-lenis-prevent data-model="<?= url('/' . e($item['model_path'])) ?>" hidden>
                <div class="model-hint">Drag to turn, scroll or pinch to zoom</div>
                <div class="model-progress" aria-hidden="true"><span></span></div>
                <div class="model-status" role="status">Loading 3D view&hellip;</div>
            </div>
            <script nonce="<?= csp_nonce() ?>" type="module" src="<?= url('/assets/model-viewer-tabs.js') ?>"></script>
            <?php endif; ?>
        </div>

        <div class="detail-info">

            <h1><?= e($item['name']) ?></h1>

            <div class="detail-price-box <?= $rental ? 'is-rent' : 'is-sale' ?>">
                <div class="detail-price">
                    <?php if ($preview && (float) $cost <= 0): ?>
                        Made to order
                    <?php else: ?>
                        <?= money($cost) ?><?php if ($rental): ?> <span class="rate-unit">per day</span><?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php if ($preview): ?>
                    <span class="badge">Sample of our work</span>
                <?php else: ?>
                    <span class="badge <?= $stock === 0 ? 'unavailable' : '' ?>">
                        <?= $stock > 0 ? number_format($stock) . ($rental ? ' available' : ' in stock') : e($status) ?>
                    </span>
                <?php endif; ?>
            </div>

            <?php if ($item['description']): ?>
                <p class="detail-description"><?= e($item['description']) ?></p>
            <?php endif; ?>

            <div class="detail-action-box <?= $rental ? 'is-rent' : 'is-sale' ?>">
                <?php if ($rental): ?>
                    <?php if ($u && $u['role'] === 'customer'): ?>
                        <?php if ($stock > 0): ?>
                            <form method="post" action="<?= url('/customer/reserve.php') ?>" class="stack"
                                  data-rental-avail-form
                                  data-avail-endpoint="<?= e(url('/customer/availability.php')) ?>"
                                  data-item-id="<?= e($item['id']) ?>"
                                  data-rate="<?= e(number_format((float) $cost, 2, '.', '')) ?>">
                                <?= csrf_field() ?>
                                <input type="hidden" name="item_id" value="<?= e($item['id']) ?>">
                                <div class="detail-date-grid">
                                    <label>Start date <input type="date" name="start_date" required min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d') ?>"></label>
                                    <label>End date <input type="date" name="end_date" required min="<?= date('Y-m-d') ?>" value="<?= date('Y-m-d', strtotime('+1 day')) ?>"></label>
                                </div>
                                <div class="so-avail-banner" data-avail-status role="status" aria-live="polite" hidden></div>
                                <label>Pieces
                                    <input type="number" name="quantity" required min="1" max="<?= $stock ?>" value="1">
                                </label>
                                <p class="detail-submit">
                                    <button class="sage" type="submit" data-avail-submit>Send request</button>
                                    <a class="button gray" href="<?= url('/customer/reserve.php?add=' . urlencode($item['id'])) ?>">
                                        Add other items
                                    </a>
                                </p>
                            </form>
                        <?php else: ?>
                            <p><button disabled>Currently unavailable for rental</button></p>
                        <?php endif; ?>
                    <?php elseif (!$u): ?>
                        <p class="muted" style="margin-bottom:12px">Log in to pick your dates.</p>
                        <p><a class="button sage" href="<?= url('/login.php') ?>">Log in to reserve</a></p>
                    <?php else: ?>
                        <?php if (in_array($u['role'], ['admin', 'sales_staff'], true)): ?>
                            <p><a class="button" href="<?= url('/inventory/item_edit.php?id=' . urlencode($item['id'])) ?>">Edit item</a></p>
                        <?php else: ?>
                            <p>Customers order here.</p>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php elseif ($preview): ?>
                    <p class="muted" style="margin-bottom:14px">
                        Book an assessment to have something similar made.
                    </p>
                    <p><a class="button" href="<?= url('/customer/book.php') ?>">Book an upholstery assessment</a></p>
                <?php else: ?>
                    <?php if ($u && $u['role'] === 'customer'): ?>
                        <?php if ($stock > 0): ?>
                            <form method="post" action="<?= url('/customer/place_order.php') ?>" class="stack">
                                <?= csrf_field() ?>
                                <input type="hidden" name="item_id" value="<?= e($item['id']) ?>">
                                <label>Pieces
                                    <input type="number" name="quantity" required min="1" max="<?= $stock ?>" value="1">
                                </label>
                                <label>How will you get it?
                                    <select name="fulfillment" id="cust-fulfillment-select">
                                        <option value="pickup">I will pick it up at the shop</option>
                                        <option value="delivery"<?= $val('fulfillment') === 'delivery' ? ' selected' : '' ?>>Deliver to my address</option>
                                    </select>
                                </label>
                                <div id="cust-delivery-fields" class="stack" hidden>
                                    <label>Recipient name
                                        <input type="text" name="recipient_name" maxlength="50" value="<?= e($val('recipient_name', trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? '')))) ?>" data-del-req>
                                    </label>
                                    <label>Delivery address
                                        <textarea name="address" rows="2" placeholder="House/street, barangay, city/town" data-del-req><?= e($val('address')) ?></textarea>
                                    </label>
                                    <label>Nearest landmark (optional)
                                        <input type="text" name="nearest_landmark" value="<?= e($val('nearest_landmark')) ?>" maxlength="100">
                                    </label>
                                    <label>Contact number
                                        <input type="tel" name="contact_number" maxlength="11" pattern="0[0-9]{10}" placeholder="09171234567" value="<?= e($val('contact_number', $u['phone'] ?? '')) ?>" data-del-req>
                                    </label>
                                    <label>Ask for another person (optional)
                                        <input type="text" name="contact_person" value="<?= e($val('contact_person')) ?>" maxlength="100">
                                    </label>
                                    <label>Note for the driver (optional)
                                        <input type="text" name="delivery_note" value="<?= e($val('delivery_note')) ?>">
                                    </label>
                                </div>
                                <script nonce="<?= csp_nonce() ?>">
                                (function () {
                                    var sel = document.getElementById('cust-fulfillment-select');
                                    var box = document.getElementById('cust-delivery-fields');
                                    if (!sel || !box) return;
                                    function sync() {
                                        var isDel = sel.value === 'delivery';
                                        box.hidden = !isDel;
                                        box.querySelectorAll('[data-del-req]').forEach(function (el) {
                                            el.required = isDel;
                                        });
                                    }
                                    sel.addEventListener('change', sync);
                                    sync();
                                })();
                                </script>
                                <p class="detail-submit"><button type="submit">Place order</button></p>
                            </form>
                            <p class="muted"><?= paymongo_configured() ? 'Pay with GCash after ordering, or in cash.' : 'Pay in cash when you get it.' ?></p>
                        <?php else: ?>
                            <p><button disabled>Out of stock</button></p>
                        <?php endif; ?>
                    <?php elseif (!$u): ?>
                        <p class="muted" style="margin-bottom:12px">Log in to order for pickup or delivery.</p>
                        <p><a class="button" href="<?= url('/login.php') ?>">Log in to buy</a></p>
                    <?php else: ?>
                        <?php if (in_array($u['role'], ['admin', 'sales_staff'], true)): ?>
                            <p><a class="button" href="<?= url('/inventory/item_edit.php?id=' . urlencode($item['id'])) ?>">Edit item</a></p>
                        <?php else: ?>
                            <p>Customers order here.</p>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
