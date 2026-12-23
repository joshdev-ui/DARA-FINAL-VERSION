<?php
// Console sidebar - vertical navigation for staff workspaces.
// Rendered by partials/head.php whenever $useSidebar is true.
require_once __DIR__ . '/icons.php';

/** Maps each navigation label to its Lucide SVG icon. */
function sidebar_icon_for(string $label): string
{
    return match ($label) {
        'Dashboard'        => icon_layout_dashboard(20),
        'Users'            => icon_users(20),
        'Reports'          => icon_bar_chart_3(20),
        'Security'         => icon_shield(20),
        'Catalog',
        'Browse Catalog'   => icon_package(20),
        'Materials'        => icon_layers(20),
        'Production',
        'Jobs',
        'Book Upholstery'  => icon_hammer(20),
        'Reservations',
        'My Rentals'       => icon_calendar_days(20),
        'Appointments',
        'My Appointments'  => icon_clock_3(20),
        'Orders',
        'My Orders'        => icon_shopping_bag(20),
        'Walk-in sale'     => icon_plus_circle(20),
        'Trips'            => icon_truck(20),
        'My Account'       => icon_user_round(20),
        default            => icon_chevron_right(20),
    };
}

/** Optional live attention counts for staff nav items (fail-safe). */
function sidebar_badges_for(array $user): array
{
    try {
        $d = db();
        $role = $user['role'] ?? '';
        $badges = [];

        if (in_array($role, ['admin', 'inventory_staff'], true)) {
            $lowItems = (int) $d->query('SELECT COUNT(*) FROM items WHERE stock_quantity <= reorder_level AND is_available = TRUE AND is_preview = FALSE')->fetchColumn();
            if ($lowItems > 0) {
                $badges['Catalog'] = ['count' => $lowItems, 'tone' => 'warn', 'title' => $lowItems . ' low-stock items'];
            }
        }
        if ($role === 'inventory_staff') {
            $lowMats = (int) $d->query('SELECT COUNT(*) FROM materials WHERE stock_quantity <= reorder_level AND is_active = TRUE')->fetchColumn();
            if ($lowMats > 0) {
                $badges['Materials'] = ['count' => $lowMats, 'tone' => 'warn', 'title' => $lowMats . ' low-stock materials'];
            }
        }
        if ($role === 'admin' && $d->query("SELECT to_regclass('security_events')")->fetchColumn()) {
            $marks = implode(',', array_fill(0, count(SECURITY_ALERTS), '?'));
            $st = $d->prepare("SELECT COUNT(*) FROM security_events WHERE created_at > now() - interval '24 hours' AND event IN ($marks)");
            $st->execute(SECURITY_ALERTS);
            $alerts = (int) $st->fetchColumn();
            if ($alerts > 0) $badges['Security'] = ['count' => $alerts, 'tone' => 'warn', 'title' => $alerts . ' warnings in the last 24 hours'];
        }
        if (in_array($role, ['admin', 'upholstery_worker'], true)) {
            $activeJobs = (int) $d->query("SELECT COUNT(*) FROM orders WHERE business = 'upholstery' AND status IN ('pending','approved','in_progress','failed')")->fetchColumn();
            if ($activeJobs > 0) {
                $badges['Production'] = ['count' => $activeJobs, 'tone' => 'neutral', 'title' => $activeJobs . ' active jobs'];
                $badges['Jobs']       = ['count' => $activeJobs, 'tone' => 'neutral', 'title' => $activeJobs . ' active jobs'];
            }
        }
        if (in_array($role, ['admin', 'sales_staff'], true)) {
            $pApp = (int) $d->query("SELECT COUNT(*) FROM appointments WHERE status = 'pending'")->fetchColumn();
            if ($pApp > 0) $badges['Appointments'] = ['count' => $pApp, 'tone' => 'warn', 'title' => $pApp . ' pending'];
        }
        if ($role === 'sales_staff') {
            $pRes = (int) $d->query("SELECT COUNT(*) FROM reservations WHERE status = 'pending'")->fetchColumn();
            if ($pRes > 0) $badges['Reservations'] = ['count' => $pRes, 'tone' => 'warn', 'title' => $pRes . ' pending'];
        }
        if ($role === 'delivery_staff') {
            $own = $d->prepare("SELECT COUNT(*) FROM deliveries WHERE delivered_by = :me AND status IN ('pending','scheduled','out_for_delivery')");
            $own->execute(['me' => $user['id'] ?? null]);
            $trips = (int) $own->fetchColumn();
            if ($trips > 0) $badges['Trips'] = ['count' => $trips, 'tone' => 'neutral', 'title' => $trips . ' active trips'];
        }
        return $badges;
    } catch (Throwable) {
        return [];
    }
}

(static function (array $navItems): void {
$u = current_user();
$badges = sidebar_badges_for($u ?: []);
?>
<aside class="sidebar" id="sidebar" aria-label="Staff navigation">
    <div class="sidebar-brand">
        <a class="sidebar-brand-link" href="<?= url(home_for($u['role'] ?? '')) ?>" aria-label="DARA home">
            <img src="<?= url('/assets/brand/dara-logo.png') ?>" alt="DARA" width="500" height="500">
        </a>
        <button class="sidebar-collapse desktop-only" type="button" id="sidebarCollapseBtn" aria-label="Collapse menu">
            <span class="collapse-icon-close"><?= icon_panel_left_close(18) ?></span>
            <span class="collapse-icon-open"><?= icon_panel_left_open(18) ?></span>
        </button>
        <button class="sidebar-close mobile-only" type="button" aria-label="Close menu"><?= icon_x(20) ?></button>
    </div>

    <nav class="sidebar-nav" aria-label="Main menu">
        <?php foreach ($navItems as [$href, $label, $active]):
            if ($label === 'Log out' || $label === 'My Account') continue;
            $badge = $badges[$label] ?? null;
        ?>
            <a class="sidebar-link<?= $active ? ' active' : '' ?>" href="<?= url($href) ?>" data-tooltip="<?= e($label) ?>"<?= $active ? ' aria-current="page"' : '' ?>>
                <span class="sidebar-link-icon"><?= sidebar_icon_for($label) ?></span>
                <span class="sidebar-link-text"><?= e($label) ?></span>
                <?php if ($badge): ?><b class="sidebar-count" title="<?= e($badge['title']) ?>"><?= (int) $badge['count'] ?></b><?php endif; ?>
            </a>
        <?php endforeach; ?>
    </nav>

    <div class="sidebar-footer">
        <button type="button" class="sidebar-link desktop-only" data-open-search data-tooltip="Search">
            <span class="sidebar-link-icon"><?= icon_search(20) ?></span><span class="sidebar-link-text">Search</span>
        </button>
        <a class="sidebar-link" href="<?= url('/?view=shop') ?>" data-tooltip="View shop">
            <span class="sidebar-link-icon"><?= icon_store(20) ?></span><span class="sidebar-link-text">View shop</span>
        </a>
        <?php $onAccount = basename($_SERVER['SCRIPT_NAME'] ?? '') === 'profile.php'; ?>
        <a class="sidebar-link<?= $onAccount ? ' active' : '' ?>" href="<?= url('/profile.php') ?>" data-tooltip="My account"<?= $onAccount ? ' aria-current="page"' : '' ?>>
            <span class="sidebar-link-icon"><?= icon_user_round(20) ?></span><span class="sidebar-link-text"><?= e($u['first_name'] . ' ' . $u['last_name']) ?></span>
        </a>
        <form method="post" action="<?= url('/logout.php') ?>">
            <?= csrf_field() ?>
            <button type="submit" class="sidebar-link" data-tooltip="Log out">
                <span class="sidebar-link-icon"><?= icon_log_out(20) ?></span><span class="sidebar-link-text">Log out</span>
            </button>
        </form>
    </div>
</aside>
<div class="sidebar-backdrop" id="sidebarBackdrop"></div>
<?php
})($navItems);
