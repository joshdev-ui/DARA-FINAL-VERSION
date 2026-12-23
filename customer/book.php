<?php
// Customer books an upholstery service appointment (Dahab's Upholstery Shop).
// Preserves exact POST contract fields: customer_request, appointment_date (+ csrf_token).
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../partials/icons.php';
// Signed-out visitors can read this page; sending a request still needs a customer account.
$u = current_user();
// Staff can read it too, to see what customers see.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $u = require_role('customer');
}
$isCustomer = $u && $u['role'] === 'customer';
$title = 'Upholstery';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!rate_limit_check('book:' . $u['id'], 5, 600)) {
        security_log('rate_limit_book');
        flash_set('error', 'Too many booking requests in a short time. Please wait a few minutes and try again.');
        redirect('/customer/book.php');
    }
    expire_stale_pending();
    $request = trim($_POST['customer_request'] ?? '');
    $when    = trim($_POST['appointment_date'] ?? '');

    if (mb_strlen($request) < 5) {
        flash_set('error', 'Please describe what you need (at least 5 characters).');
        redirect('/customer/book.php');
    }
    if (!preg_match('/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})$/', $when, $m)) {
        flash_set('error', 'Pick a valid date and time.');
        redirect('/customer/book.php');
    }
    $whenSql = $m[1] . ' ' . $m[2] . ':00';
    $whenTs = strtotime($whenSql);
    if ($whenTs === false || $whenTs <= time()) {
        flash_set('error', 'Appointment date must be in the future.');
        redirect('/customer/book.php');
    }
    if ((int) date('N', $whenTs) === 7) {
        flash_set('error', 'Online assessment bookings are available Monday to Saturday. Please choose another day.');
        redirect('/customer/book.php');
    }
    $minsOfDay = ((int) date('G', $whenTs) * 60) + (int) date('i', $whenTs);
    if ($minsOfDay < 8 * 60 || $minsOfDay > (17 * 60 + 15)) {
        flash_set('error', 'Please choose a time between 8:00 AM and 5:15 PM (shop closes at 6:00 PM; assessments take ~45 minutes).');
        redirect('/customer/book.php');
    }

    // Prevent double-booking within a 45-minute assessment window.
    $conflictStmt = db()->prepare(
        "SELECT appointment_date
           FROM appointments
          WHERE status IN ('pending', 'approved')
            AND ABS(EXTRACT(EPOCH FROM (appointment_date - :when::timestamptz))) < 2700
          LIMIT 1"
    );
    $conflictStmt->execute(['when' => $whenSql]);
    if ($conflictStmt->fetch()) {
        flash_set('error', 'That time slot is already booked (assessments take 45 minutes). Please pick another time.');
        redirect('/customer/book.php');
    }

    $stmt = db()->prepare(
        "INSERT INTO appointments (customer_id, customer_request, appointment_date, status)
         VALUES (:cid, :req, :when, 'pending') RETURNING id"
    );
    $stmt->execute(['cid' => $u['id'], 'req' => $request, 'when' => $whenSql]);
    $aid = $stmt->fetchColumn();

    notify_appointment($u, (string) $aid, 'requested', $whenSql, $request);

    flash_set('ok', 'Appointment request sent - the shop will confirm it. Watch your email and SMS.');
    redirect('/customer/appointments.php');
}

$fabrics = ['Walnut' => '#8b7155', 'Sage' => '#66795c', 'Cream' => '#ddd2bf', 'Espresso' => '#4a3428'];
$pageScripts = ['chair.js'];
require __DIR__ . '/../partials/head.php';
?>
<div class="page-container booking-page">
    <div class="page-title booking-hero-head">
        <h1>Upholstery</h1>
        <p>New fabric and foam for furniture you already own.</p>
    </div>

    <div class="booking-layout booking-dual-layout">
        <aside class="booking-aside booking-aside-enhanced">
            <div class="booking-aside-media">
                <img src="<?= url('/assets/images/5974344.jpg') ?>" alt="Craftsman sanding a wooden frame in the workshop">
            </div>
            <div class="booking-aside-body">
                <h2>Dahab&rsquo;s Upholstery Shop</h2>
                <p>Tagbilaran City, Bohol</p>
                <p>Monday to Saturday, 8:00 AM to 6:00 PM</p>
            </div>
        </aside>

        <div class="booking-form-card">
            <h2>Book an assessment</h2>
            <p>It is free and takes about 45 minutes.</p>
            <?php if (!$u): ?>
                <p class="booking-login">
                    <a class="button" href="<?= url('/login.php') ?>">Log in to book</a>
                    <a class="button secondary" href="<?= url('/register.php') ?>">Create an account</a>
                </p>
            <?php elseif (!$isCustomer): ?>
                <p>Customers fill in the booking form here.</p>
                <?php if (in_array($u['role'], ['admin', 'sales_staff'], true)): ?>
                    <p class="booking-login"><a class="button" href="<?= url('/sales/appointments.php') ?>">See appointments</a></p>
                <?php endif; ?>
            <?php else: ?>
            <div class="service-prompt-strip">
                <div class="prompt-chips" id="bookingPromptChips">
                    <button type="button" class="prompt-chip" data-prompt="Re-upholster 4 dining chairs with new fabric and fresh seat foam">Dining chairs</button>
                    <button type="button" class="prompt-chip" data-prompt="Full fabric replacement and cushion foam refresh for a 3-seater living room sofa">Sofa</button>
                    <button type="button" class="prompt-chip" data-prompt="Custom-made foam cushions and removable fabric covers (measurements ready)">Cushions</button>
                    <button type="button" class="prompt-chip" data-prompt="Repair torn upholstery seam, sagging springs, and worn armrest padding">Repairs</button>
                </div>
            </div>
            <form method="post" class="booking-form booking-form-clean stack">
                <?= csrf_field() ?>
                <label>What do you need done?
                    <textarea name="customer_request" id="bookingRequestInput" rows="5" required minlength="5"
                              placeholder="Type of furniture, how many, and the fabric or color you want"><?= e($_POST['customer_request'] ?? '') ?></textarea>
                </label>
                <label>Date and time
                    <span class="field-hint">Monday to Saturday, 8:00 AM to 5:15 PM</span>
                    <input type="datetime-local" name="appointment_date" required
                           min="<?= date('Y-m-d\TH:i', time() + 3600) ?>"
                           value="<?= e($_POST['appointment_date'] ?? date('Y-m-d\T10:00', strtotime('+1 day'))) ?>">
                </label>
                <div class="booking-submit-row">
                    <button type="submit">Send request</button>
                    <a class="text-link" href="<?= url('/customer/appointments.php') ?>">My appointments</a>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php // A 3D armchair that comes apart and is rebuilt as you scroll (assets/motion/chair.js). ?>
<section class="rebuild" data-rebuild>
    <div class="rebuild-pin">
        <h2>How it works</h2>
        <div class="rebuild-view" aria-hidden="true"><canvas></canvas></div>
        <div class="rebuild-steps">
            <div class="step"><h3>We take off the old cover</h3></div>
            <div class="step"><h3>We check the frame and give you a price</h3></div>
            <div class="step"><h3>We put in new foam</h3></div>
            <div class="step">
                <h3>We cover it in the fabric you pick</h3>
                <fieldset class="swatches" data-swatches>
                    <legend class="visually-hidden">Try a fabric color</legend>
                    <?php foreach ($fabrics as $name => $hex): ?>
                    <label><input type="radio" name="fabric" value="<?= $hex ?>"<?= $name === 'Walnut' ? ' checked' : '' ?>><span style="background:<?= $hex ?>"></span><b><?= $name ?></b></label>
                    <?php endforeach; ?>
                </fieldset>
            </div>
        </div>
    </div>
</section>
<?php require __DIR__ . '/../partials/foot.php'; ?>
