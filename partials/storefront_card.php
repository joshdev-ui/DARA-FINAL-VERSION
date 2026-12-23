<?php
// Shared storefront product & rental card component.
// Clearly distinguishes Dahab's Upholstery (For Sale / to own, Walnut theme)
// from Aria Aeshia Rental Service (For Rent / per day, Sage theme).
require_once __DIR__ . '/icons.php';

if (!function_exists('storefront_status_label')) {
    function storefront_status_label(int $stock): string
    {
        return $stock === 0 ? 'Unavailable' : ($stock <= 2 ? 'Low stock' : 'Available');
    }
}

function render_storefront_card(array $i): void
{
    $href    = url('/customer/item.php?id=' . urlencode($i['id']));
    $rental  = ($i['item_type'] ?? '') === 'rental';
    $preview = !$rental && !empty($i['is_preview']);
    $stock   = (int) ($i['stock_quantity'] ?? 0);
    $cost    = $rental ? $i['rental_cost'] : $i['price'];
    ?>
    <article class="product-card dual-card <?= $rental ? 'is-rental' : 'is-product' ?>" data-flip-id="<?= e($i['id']) ?>">
        <a href="<?= $href ?>" class="card-image">
            <img loading="lazy" src="<?= url('/' . e($i['image'])) ?>" alt="<?= e($i['name']) ?>">
            <?php if (!$preview && $stock <= 2): ?>
                <span class="stock-alert-badge <?= $stock === 0 ? 'is-out' : '' ?>">
                    <?= e(storefront_status_label($stock)) ?>
                </span>
            <?php endif; ?>
        </a>
        <div class="card-title dual-card-title">
            <h3><a href="<?= $href ?>"><?= e($i['name']) ?></a></h3>
            <span class="price-main <?= $rental ? 'price-rent' : 'price-sale' ?>">
                <?php if ($preview && (float) $cost <= 0): ?>
                    Made to order
                <?php else: ?>
                    <strong><?= money($cost) ?></strong><?= $rental ? ' per day' : '' ?>
                <?php endif; ?>
            </span>
        </div>
    </article>
    <?php
}
