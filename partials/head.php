<?php
// DARA site header - role- and context-aware.
// Guests and customers always use the unified top navbar (storefront + personal activity).
// Staff roles use the collapsible vertical sidebar console layout.
require_once __DIR__ . '/icons.php';

$u = current_user();
$role = $u['role'] ?? '';
$current = basename($_SERVER['SCRIPT_NAME'] ?? '');

$isStaff = in_array($role, ['admin', 'sales_staff', 'inventory_staff', 'delivery_staff', 'upholstery_worker'], true);
// Staff who open the shop see it exactly as customers do, with a link back to their pages.
$inShop = (bool) preg_match('~/(index|customer/(catalog|item|book))\.php$~', $_SERVER['SCRIPT_NAME'] ?? '') && http_response_code() < 400;
$useSidebar = $isStaff && !$inShop;
$home = $isStaff ? '/?view=shop' : '/';

$customerActivityNav = [];
$nav = match ($useSidebar ? $role : '') {
    'sales_staff' => [
        ['/sales/dashboard.php', 'Dashboard'],
        ['/sales/reservations.php', 'Reservations'],
        ['/sales/appointments.php', 'Appointments'],
        ['/sales/orders.php', 'Orders'],
        ['/sales/pos.php', 'Walk-in sale'],
        ['/inventory/items.php', 'Catalog'],
        ['/admin/reports.php', 'Reports'],
        ['/profile.php', 'My Account'],
        ['/logout.php', 'Log out'],
    ],
    'inventory_staff' => [
        ['/inventory/dashboard.php', 'Dashboard'],
        ['/inventory/items.php', 'Catalog'],
        ['/inventory/materials.php', 'Materials'],
        ['/admin/reports.php', 'Reports'],
        ['/profile.php', 'My Account'],
        ['/logout.php', 'Log out'],
    ],
    'delivery_staff' => [
        ['/delivery/dashboard.php', 'Dashboard'],
        ['/delivery/deliveries.php', 'Trips'],
        ['/profile.php', 'My Account'],
        ['/logout.php', 'Log out'],
    ],
    'admin' => [
        ['/admin/dashboard.php', 'Dashboard'],
        ['/inventory/items.php', 'Catalog'],
        ['/sales/appointments.php', 'Appointments'],
        ['/worker/dashboard.php', 'Production'],
        ['/admin/reports.php', 'Reports'],
        ['/admin/users.php', 'Users'],
        ['/admin/security.php', 'Security'],
        ['/profile.php', 'My Account'],
        ['/logout.php', 'Log out'],
    ],
    'upholstery_worker' => [
        ['/worker/dashboard.php', 'Jobs'],
        ['/profile.php', 'My Account'],
        ['/logout.php', 'Log out'],
    ],
    // Guests and logged-in customers share the storefront top navigation
    default => [
        [$home, 'Home'],
        ['/customer/catalog.php?type=product', 'Products'],
        ['/customer/catalog.php?type=rental', 'Rentals'],
        ['/customer/book.php', 'Upholstery'],
    ],
};

if ($role === 'customer') {
    $customerActivityNav = [
        ['/customer/orders.php', 'My Orders'],
        ['/customer/reservations.php', 'My Rentals'],
        ['/customer/appointments.php', 'Appointments'],
    ];
}

// Work out which nav entry is "current" (path + type filter aware).
$buildNavItems = static function (array $entries) use ($current): array {
    $out = [];
    foreach ($entries as [$href, $label]) {
        $p = parse_url($href);
        parse_str($p['query'] ?? '', $hq);
        $active = (($p['path'] ?? '') === '/' && $current === 'index.php')
            || (($p['path'] ?? '') !== '/' && str_ends_with($_SERVER['SCRIPT_NAME'] ?? '', $p['path'] ?? '-')
                && ($hq['type'] ?? '') === ($_GET['type'] ?? ''));
        $out[] = [$href, $label, $active];
    }
    return $out;
};

$navItems = $buildNavItems($nav);
$customerActivityItems = $buildNavItems($customerActivityNav);

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= isset($title) ? e($title) : 'DARA' ?></title>
    <link rel="icon" href="<?= url('/assets/favicon.svg') ?>">
    <link rel="stylesheet" href="<?= url('/assets/dara.css') . '?v=' . @filemtime(__DIR__ . '/../assets/dara.css') ?>">
    <link rel="stylesheet" href="<?= url('/assets/style.css') . '?v=' . @filemtime(__DIR__ . '/../assets/style.css') ?>">
    <?php $motionAsset = static fn(string $f): string => url('/assets/motion/' . $f) . '?v=' . @filemtime(__DIR__ . '/../assets/motion/' . $f); ?>
    <link rel="stylesheet" href="<?= $motionAsset('storefront.css') ?>">
    <?php if ($useSidebar || $current === 'profile.php'): ?>
    <link rel="stylesheet" href="<?= $motionAsset('staff.css') ?>">
    <?php endif; ?>
    <?php if (!$useSidebar && in_array($current, ['index.php', 'catalog.php', 'item.php', 'book.php'], true)): ?>
    <script nonce="<?= csp_nonce() ?>">if(!matchMedia('(prefers-reduced-motion: reduce)').matches)document.documentElement.classList.add('motion');</script>
    <?php foreach (['vendor/gsap.min.js', 'vendor/ScrollTrigger.min.js', 'vendor/SplitText.min.js', 'vendor/Flip.min.js', 'vendor/lenis.min.js', 'storefront.js'] as $src): ?>
    <script nonce="<?= csp_nonce() ?>" src="<?= $motionAsset($src) ?>" defer></script>
    <?php endforeach; ?>
    <?php foreach ($pageScripts ?? [] as $src): ?>
    <script nonce="<?= csp_nonce() ?>" type="module" src="<?= $motionAsset($src) ?>"></script>
    <?php endforeach; ?>
    <?php endif; ?>
    <?php if ($useSidebar): ?>
    <script nonce="<?= csp_nonce() ?>">try{if(localStorage.getItem('dara.sidebarCollapsed')==='1')document.documentElement.classList.add('sidebar-collapsed');}catch(e){}</script>
    <?php endif; ?>
    <script nonce="<?= csp_nonce() ?>" src="<?= url('/assets/app.js') . '?v=' . @filemtime(__DIR__ . '/../assets/app.js') ?>" defer></script>
</head>
<body class="<?= $useSidebar ? 'staff-layout' : 'shop' ?>">
<a class="skip-link" href="#main">Skip to content</a>
<header class="site-header">
    <?php if ($useSidebar): ?>
        <button class="mobile-only menu-toggle" aria-label="Open menu" aria-expanded="false" aria-controls="sidebar">
            <?= icon_menu(21) ?>
        </button>
    <?php endif; ?>
    <a class="brand-logo" href="<?= url($useSidebar ? home_for($role) : $home) ?>" aria-label="DARA home">
        <img src="<?= url('/assets/brand/dara-logo.png') ?>" alt="DARA" width="500" height="500">
    </a>
    <?php if (!$useSidebar): ?>
    <nav aria-label="Main navigation">
        <?php foreach ($navItems as [$href, $label, $active]): ?>
            <a <?= $active ? 'aria-current="page"' : '' ?> href="<?= url($href) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
        <?php if ($customerActivityItems): ?>
            <span class="nav-divider" aria-hidden="true"></span>
            <?php foreach ($customerActivityItems as [$href, $label, $active]): ?>
                <a <?= $active ? 'aria-current="page"' : '' ?> href="<?= url($href) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
    <div class="header-actions">
        <button class="search-opener" aria-label="Search DARA" aria-haspopup="dialog" aria-controls="searchOverlay" title="Search catalog">
            <?= icon_search(18) ?>
                    </button>
        <?php if (!$useSidebar && $role === 'customer'): ?>
            <a class="storefront-account-btn<?= $current === 'profile.php' ? ' is-active' : '' ?>"
               href="<?= url('/profile.php') ?>"
               <?= $current === 'profile.php' ? 'aria-current="page"' : '' ?>
               title="Account Settings">
                <?= icon_user_round(16) ?>
                <span><?= e($u['first_name']) ?></span>
            </a>
            <form method="post" action="<?= url('/logout.php') ?>" class="inline-logout desktop-only-action">
                <?= csrf_field() ?>
                <button type="submit" class="storefront-logout-btn" aria-label="Log out" title="Log out">
                    <?= icon_log_out(16) ?>
                </button>
            </form>
        <?php elseif (!$useSidebar && !$u): ?>
            <a class="storefront-login-link" href="<?= url('/login.php') ?>" aria-label="Log in">
                <?= icon_user_round(18) ?>
                <span class="desktop-inline">Log in</span>
            </a>
        <?php elseif (!$useSidebar): ?>
            <a class="storefront-login-link" href="<?= url(home_for($role)) ?>">
                <?= icon_layout_dashboard(18) ?>
                <span class="desktop-inline">Back to dashboard</span>
            </a>
        <?php else: ?>
            <a class="account-icon" href="<?= url($u ? ($useSidebar ? '/profile.php' : home_for($role)) : '/login.php') ?>" aria-label="<?= $u ? 'My account' : 'Log in' ?>" title="<?= $u ? 'Account Settings' : 'Log in' ?>">
                <?= icon_user_round(18) ?>
            </a>
        <?php endif; ?>
        <?php if (!$useSidebar): ?>
        <button class="mobile-only menu-toggle" aria-label="Open menu" aria-expanded="false" aria-controls="mobileMenu">
            <span class="menu-icon-open"><?= icon_menu(20) ?></span>
            <span class="menu-icon-close"><?= icon_x(20) ?></span>
        </button>
        <?php endif; ?>
    </div>
</header>
<?php if (!$useSidebar): ?>
<div class="mobile-menu-backdrop" id="mobileMenuBackdrop" aria-hidden="true"></div>
<nav class="mobile-menu" id="mobileMenu" aria-label="Mobile navigation">
    <div class="mobile-menu-group">
        <p class="mobile-menu-label">Browse</p>
        <?php foreach ($navItems as [$href, $label, $active]): ?>
            <a <?= $active ? 'aria-current="page"' : '' ?> href="<?= url($href) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </div>
    <?php if ($customerActivityItems): ?>
        <div class="mobile-menu-group">
            <p class="mobile-menu-label">My activity</p>
            <?php foreach ($customerActivityItems as [$href, $label, $active]): ?>
                <a <?= $active ? 'aria-current="page"' : '' ?> href="<?= url($href) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </div>
        <div class="mobile-menu-group">
            <p class="mobile-menu-label">Account</p>
            <a <?= $current === 'profile.php' ? 'aria-current="page"' : '' ?> href="<?= url('/profile.php') ?>">Account settings</a>
            <form method="post" action="<?= url('/logout.php') ?>" class="mobile-menu-logout">
                <?= csrf_field() ?>
                <button type="submit">Log out</button>
            </form>
        </div>
    <?php elseif ($isStaff): ?>
        <div class="mobile-menu-group"><a href="<?= url(home_for($role)) ?>">Back to dashboard</a></div>
    <?php elseif (!$u): ?>
        <div class="mobile-menu-group mobile-menu-auth">
            <a class="mobile-menu-btn-secondary" href="<?= url('/login.php') ?>">Log in</a>
            <a class="mobile-menu-btn-primary" href="<?= url('/register.php') ?>">Sign up</a>
        </div>
    <?php endif; ?>
</nav>
<?php endif; ?>
<?php if ($useSidebar) require __DIR__ . '/sidebar.php'; ?>

<div class="search-overlay" id="searchOverlay" hidden data-search-endpoint="<?= e(url('/customer/catalog.php')) ?>">
    <div class="search-backdrop" data-search-close></div>
    <div class="search-panel search-panel-dual" role="dialog" aria-modal="true" aria-label="Search DARA">
        <button class="search-close" type="button" aria-label="Close search"><?= icon_x(18) ?></button>
        <h2>Search</h2>

        <form class="search-modal-form" method="get" action="<?= url('/customer/catalog.php') ?>">
            <input type="hidden" name="type" id="searchModalType" value="">

            <div class="search-mode-pills" role="group" aria-label="Filter search by business">
                <button type="button" class="search-mode-pill active" data-search-type="">All</button>
                <button type="button" class="search-mode-pill is-sale" data-search-type="product">Products</button>
                <button type="button" class="search-mode-pill is-rent" data-search-type="rental">Rentals</button>
            </div>

            <div class="search-input">
                <?= icon_search(20) ?>
                <input type="search" name="q" id="searchModalInput" autocomplete="off"
                       aria-label="Search products, rentals and services"
                       placeholder="Chair, table, tent">
                <button class="search-go" type="submit" aria-label="Search"><?= icon_arrow_right(21) ?></button>
            </div>
        </form>

        <!-- Default quick destinations (shown before typing) -->
        <div class="search-quick-paths" id="searchQuickPaths">
            <a class="search-path-card is-sale" href="<?= url('/customer/catalog.php?type=product') ?>"><strong>Products</strong></a>
            <a class="search-path-card is-rent" href="<?= url('/customer/catalog.php?type=rental') ?>"><strong>Rentals</strong></a>
            <a class="search-path-card is-service" href="<?= url('/customer/book.php') ?>"><strong>Upholstery</strong></a>
        </div>

        <!-- Live instant search matches -->
        <div class="search-live-wrap" id="searchLiveWrap" hidden>
            <div class="search-live-grid" id="searchLiveGrid"></div>
        </div>
    </div>
</div>

<main id="main">
<?php if (defined('DARA_TESTING_MODE') && DARA_TESTING_MODE): ?>
<div class="testing-mode-banner no-print" role="status" style="background:#fef3c7;color:#78350f;border-bottom:1px solid #f59e0b;padding:10px 16px;font-size:13px;line-height:1.45;text-align:center;">
    <strong>Testing Mode - Synthetic Data Only:</strong> Outbound SMS and emails are disabled. Please do not enter real customer, personal, or payment information during system evaluation.
    <a href="<?= url('/privacy.php') ?>" style="color:#78350f;text-decoration:underline;margin-left:6px;">Data Privacy Notice</a>
</div>
<?php endif; ?>
<?= flash_render() ?>
