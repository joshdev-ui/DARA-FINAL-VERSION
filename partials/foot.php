<?php // DARA site footer - lean status bar inside sidebar workspaces, full showcase footer on storefront. ?>
</main>
<?php if (!empty($useSidebar)): ?>
<footer class="site-footer staff-footer no-print">
    <div class="staff-footer-inner">
        <span>&copy; <?= date('Y') ?> Dahab&rsquo;s Upholstery Shop and Aria Aeshia Rental Service</span>
        <a href="<?= url('/privacy.php') ?>">Data privacy</a>
    </div>
</footer>
<?php else: ?>
<footer class="site-footer">
    <div class="footer-grid">
        <div class="footer-brand">
            <a class="brand-logo brand-logo-footer" href="<?= url($home ?? '/') ?>" aria-label="DARA home">
                <img src="<?= url('/assets/brand/dara-logo.png') ?>" alt="DARA" width="500" height="500">
            </a>
        </div>
        <nav class="footer-column" aria-label="Shop">
            <h2>Shop</h2>
            <a href="<?= url('/customer/catalog.php?type=product') ?>">Products</a>
            <a href="<?= url('/customer/catalog.php?type=rental') ?>">Rentals</a>
            <a href="<?= url('/customer/book.php') ?>">Upholstery</a>
        </nav>
        <nav class="footer-column" aria-label="Account">
            <h2>Account</h2>
            <?php if (($u['role'] ?? '') === 'customer'): ?>
                <a href="<?= url('/customer/orders.php') ?>">My orders</a>
                <a href="<?= url('/customer/reservations.php') ?>">My rentals</a>
                <a href="<?= url('/customer/appointments.php') ?>">Appointments</a>
                <a href="<?= url('/profile.php') ?>">Account settings</a>
            <?php elseif (!empty($isStaff)): ?>
                <a href="<?= url(home_for($role)) ?>">Dashboard</a>
            <?php else: ?>
                <a href="<?= url('/login.php') ?>">Log in</a>
                <a href="<?= url('/register.php') ?>">Sign up</a>
            <?php endif; ?>
            <a href="<?= url('/privacy.php') ?>">Data privacy</a>
        </nav>
        <div class="footer-column footer-contact">
            <h2>Contact</h2>
            <p>Tagbilaran City, Bohol</p>
            <p>+63 917 123 4567</p>
            <p>dara.business@gmail.com</p>
            <p>Monday to Saturday, 8 AM to 6 PM</p>
        </div>
    </div>
    <div class="footer-bottom">
        <p>&copy; <?= date('Y') ?> Dahab&rsquo;s Upholstery Shop and Aria Aeshia Rental Service</p>
    </div>
</footer>
<?php endif; ?>
</body>
</html>
