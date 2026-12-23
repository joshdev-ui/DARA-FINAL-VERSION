<?php
// Public & customer landing page - clearly introduces DARA's two sister businesses:
//   1. Dahab's Upholstery Shop (Furniture for Sale + Custom Upholstery Service)
//   2. Aria Aeshia Rental Service (Chairs, Tables & Event Tents for Rent per Day)
// Staff go straight to their own pages, unless they open the shop view (/?view=shop).
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/auth.php';
require_once __DIR__ . '/partials/icons.php';
require_once __DIR__ . '/partials/storefront_card.php';

$cu = current_user();
if ($cu && $cu['role'] !== 'customer' && ($_GET['view'] ?? '') !== 'shop') {
    redirect(home_for($cu['role']));
}

function home_cards(PDO $pdo, string $type, int $limit): array
{
    $stmt = $pdo->prepare(
        "SELECT i.id, i.name, i.item_type, i.business, i.price, i.rental_cost, i.stock_quantity, i.is_preview,
                c.name AS category,
                COALESCE((SELECT x.image_path FROM item_images x WHERE x.item_id = i.id
                           ORDER BY x.is_primary DESC, x.sort_order ASC LIMIT 1),
                         'assets/images/7561276.jpg') AS image
           FROM items i JOIN categories c ON c.id = i.category_id
          WHERE i.is_available = TRUE AND i.item_type = :t
          ORDER BY i.name LIMIT :n"
    );
    $stmt->execute(['t' => $type, 'n' => $limit]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$d = db();
$products = home_cards($d, 'product', 4);
$rentals  = home_cards($d, 'rental', 8);

// Hero video: a saved copy (assets/motion/hero.mp4) is used when it exists, so the
// site works offline. Otherwise the same clip plays from Mixkit (free license):
// https://mixkit.co/free-stock-video/carpenter-marking-a-piece-of-wood-778/
$heroVideo = is_file(__DIR__ . '/assets/motion/hero.mp4')
    ? url('/assets/motion/hero.mp4')
    : 'https://assets.mixkit.co/videos/778/778-720.mp4';

require __DIR__ . '/partials/head.php';
?>
<div class="landing">
    <!-- Hero -->
    <section class="film" aria-labelledby="home-title" data-film>
        <div class="film-frame">
            <video src="<?= e($heroVideo) ?>" poster="<?= url('/assets/motion/hero-poster.jpg') ?>"
                   muted loop playsinline preload="auto" aria-hidden="true" tabindex="-1"></video>
        </div>
        <div class="film-copy">
            <h1 id="home-title">Furniture, rentals and upholstery in Tagbilaran City</h1>
        </div>
    </section>

    <!-- Where to go next -->
    <nav class="photo-links" aria-label="What we offer">
        <?php foreach ([
            ['/customer/catalog.php?type=product', 'link-furniture.jpg', 'Shop furniture'],
            ['/customer/catalog.php?type=rental', 'link-rentals.jpg', 'Rent for an event'],
            ['/customer/book.php', 'link-upholstery.jpg', 'Book upholstery'],
        ] as [$linkHref, $linkPhoto, $linkText]): ?>
        <a href="<?= url($linkHref) ?>">
            <img src="<?= url('/assets/motion/' . $linkPhoto) ?>" alt="" width="1100" height="682">
            <span><?= $linkText ?></span>
        </a>
        <?php endforeach; ?>
    </nav>

    <!-- The two businesses -->
    <section class="section pillars-section">
        <div class="business-pillars">
            <article class="pillar-card pillar-dahab">
                <div class="pillar-media">
                    <img loading="lazy" src="<?= url('/assets/images/7561276.jpg') ?>" alt="White sofa in a bright living room">
                </div>
                <div class="pillar-body">
                    <h2>Dahab&rsquo;s Upholstery Shop</h2>
                    <p class="pillar-desc">Ready-made furniture, and new fabric and foam for pieces you already own.</p>
                    <div class="pillar-actions">
                        <a class="button" href="<?= url('/customer/catalog.php?type=product') ?>">Shop furniture</a>
                        <a class="button secondary" href="<?= url('/customer/book.php') ?>">Book upholstery</a>
                    </div>
                </div>
            </article>
            <article class="pillar-card pillar-aria">
                <div class="pillar-media">
                    <img loading="lazy" src="<?= url('/assets/images/12303272.jpg') ?>" alt="Chairs and tables set for a celebration">
                </div>
                <div class="pillar-body">
                    <h2>Aria Aeshia Rental Service</h2>
                    <p class="pillar-desc">Chairs, tables and tents for events, rented by the day.</p>
                    <div class="pillar-actions">
                        <a class="button sage" href="<?= url('/customer/catalog.php?type=rental') ?>">See rentals</a>
                    </div>
                </div>
            </article>
        </div>
    </section>

    <!-- Furniture for sale -->
    <?php if ($products): ?>
    <section class="section sale-showcase-section">
        <div class="section-heading">
            <h2>Furniture for sale</h2>
        </div>
        <div class="product-grid <?= count($products) >= 4 ? 'four' : 'three' ?>">
            <?php foreach ($products as $i) render_storefront_card($i); ?>
        </div>
        <p class="section-more"><a class="button secondary" href="<?= url('/customer/catalog.php?type=product') ?>">All products</a></p>
    </section>
    <?php endif; ?>

    <!-- Event rentals: slides sideways while you scroll -->
    <?php if ($rentals): ?>
    <section class="rental-showcase-band" data-rail>
        <div class="rental-band-inner">
            <div class="section-heading">
                <h2>Event rentals</h2>
            </div>
            <div class="rail-view">
                <button type="button" class="rail-arrow is-back" data-rail-go="-1" aria-label="Previous rental"><?= icon_arrow_right(22) ?></button>
                <div class="rail-track">
                    <?php foreach ($rentals as $i) render_storefront_card($i); ?>
                </div>
                <button type="button" class="rail-arrow" data-rail-go="1" aria-label="Next rental"><?= icon_arrow_right(22) ?></button>
            </div>
            <p class="section-more"><a class="button sage" href="<?= url('/customer/catalog.php?type=rental') ?>">All rentals</a></p>
        </div>
    </section>
    <?php endif; ?>

    <!-- Upholstery service -->
    <section class="editorial-band" data-band>
        <div class="editorial-image">
            <img loading="lazy" src="<?= url('/assets/images/37889620.jpg') ?>" alt="Cream armchair beside a round wooden table">
        </div>
        <div class="editorial-copy">
            <h2>Give your old furniture new fabric</h2>
            <a class="button light" href="<?= url('/customer/book.php') ?>">Book an assessment</a>
        </div>
    </section>

    <!-- How each offering works -->
    <section class="section how-section">
        <div class="section-heading">
            <h2>How it works</h2>
        </div>
        <?php
        $flows = [
            ['Buy furniture', ['Choose a piece', 'Order online', 'Pay at the shop or by GCash', 'Pick up or get it delivered'], '/customer/catalog.php?type=product'],
            ['Rent for an event', ['Pick items and dates', 'We confirm', 'Pay a down payment', 'Use and return'], '/customer/catalog.php?type=rental'],
            ['Upholstery', ['Book a date', 'We inspect it and give a price', 'You choose the fabric', 'Pick it up when it is ready'], '/customer/book.php'],
        ];
        foreach ($flows as [$flowTitle, $steps, $href]): ?>
        <div class="how-row">
            <h3 class="how-title"><a href="<?= url($href) ?>"><?= e($flowTitle) ?></a></h3>
            <div class="how-steps">
                <?php foreach ($steps as $n => $s): ?>
                    <span><?= e($s) ?><?= $n < count($steps) - 1 ? ' ' . icon_arrow_right(15) : '' ?></span>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endforeach; ?>
    </section>
</div>
<?php require __DIR__ . '/partials/foot.php'; ?>
