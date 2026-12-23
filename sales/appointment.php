<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../partials/staff_ui.php';
$me = require_role('sales_staff', 'admin');

if (!uuid_ok($_GET['id'] ?? null)) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }
$aid = $_GET['id'];

// ---------- POST actions ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $action = $_POST['action'] ?? '';

    $notifyEvent = null;
    $notifyDetails = '';

    if ($action === 'approve') {
        $stmt = db()->prepare(
            "UPDATE appointments SET status = 'approved', handled_by = :me, updated_at = now()
              WHERE id = :id AND status = 'pending'"
        );
        $stmt->execute(['me' => $me['id'], 'id' => $aid]);
        if ($stmt->rowCount()) {
            $notifyEvent = 'approved';
            flash_set('ok', 'Appointment approved.');
        } else {
            flash_set('error', 'Only pending appointments can be approved.');
        }
    }

    if ($action === 'complete') {
        $details = trim($_POST['service_details'] ?? '');
        if (mb_strlen($details) < 5) {
            flash_set('error', 'Write what was done (at least 5 letters).');
            redirect('/sales/appointment.php?id=' . urlencode($aid));
        }
        $stmt = db()->prepare(
            "UPDATE appointments SET status = 'completed', service_details = :d, handled_by = :me, updated_at = now()
              WHERE id = :id AND status = 'approved'"
        );
        $stmt->execute(['d' => $details, 'me' => $me['id'], 'id' => $aid]);
        if ($stmt->rowCount()) {
            $notifyEvent = 'completed';
            $notifyDetails = $details;
            flash_set('ok', 'Appointment completed.');
        } else {
            flash_set('error', 'Only approved appointments can be completed.');
        }
    }

    if ($action === 'cancel') {
        $stmt = db()->prepare(
            "UPDATE appointments SET status = 'cancelled', handled_by = :me, updated_at = now()
              WHERE id = :id AND status IN ('pending','approved')"
        );
        $stmt->execute(['me' => $me['id'], 'id' => $aid]);
        if ($stmt->rowCount()) {
            $notifyEvent = 'cancelled';
            flash_set('ok', 'Appointment cancelled.');
        } else {
            flash_set('error', 'This appointment can no longer be cancelled.');
        }
    }

    if ($notifyEvent !== null) {
        $cStmt = db()->prepare(
            'SELECT a.appointment_date, a.customer_request,
                    c.id, c.first_name, c.last_name, c.email
               FROM appointments a
               JOIN users c ON c.id = a.customer_id
              WHERE a.id = :id'
        );
        $cStmt->execute(['id' => $aid]);
        if ($row = $cStmt->fetch(PDO::FETCH_ASSOC)) {
            notify_appointment($row, $aid, $notifyEvent, (string) $row['appointment_date'], (string) $row['customer_request'], $notifyDetails);
        }
    }

    redirect('/sales/appointment.php?id=' . urlencode($aid));
}

// ---------- GET ----------
$stmt = db()->prepare(
    'SELECT a.*, c.first_name, c.last_name, c.email, c.phone,
            h.first_name AS h_first, h.last_name AS h_last
       FROM appointments a
       JOIN users c ON c.id = a.customer_id
       LEFT JOIN users h ON h.id = a.handled_by
      WHERE a.id = :id'
);
$stmt->execute(['id' => $aid]);
$a = $stmt->fetch();
if (!$a) { stop_page(404, 'Not found', 'It may have been removed, or the link is wrong.'); }

$name = trim($a['first_name'] . ' ' . $a['last_name']);
$ts = strtotime($a['appointment_date']);
$cancelForm = static function (): void { ?>
    <form method="post" class="cancel-form" data-confirm="Cancel this appointment? The customer will be told.">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="cancel">
        <button class="text-link is-bad" type="submit">Cancel appointment</button>
    </form>
<?php };

$title = 'Appointment';
require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <a class="back-link" href="<?= url('/sales/appointments.php') ?>"><?= icon_arrow_right(18) ?><span>Appointments</span></a>
    <div class="page-top">
        <h1><?= e($name) ?></h1>
        <?= staff_state($a['status']) ?>
    </div>

    <div class="with-side">
        <div>
            <dl class="facts">
                <div><?= icon_calendar_days(22) ?><dt>When</dt><dd><?= date('l, F j, Y, g:i A', $ts) ?></dd></div>
                <div><?= icon_phone(22) ?><dt>Phone</dt><dd><?= $a['phone'] ? '<a href="tel:' . e($a['phone']) . '">' . e($a['phone']) . '</a>' : '-' ?></dd></div>
                <div><?= icon_mail(22) ?><dt>Email</dt><dd><?php if (real_email($a['email']) !== ''): ?><a href="mailto:<?= e($a['email']) ?>"><?= e($a['email']) ?></a><?php else: ?>-<?php endif; ?></dd></div>
                <?php if ($a['h_first']): ?>
                    <div><?= icon_user_round(22) ?><dt>Handled by</dt><dd><?= e($a['h_first'] . ' ' . $a['h_last']) ?></dd></div>
                <?php endif; ?>
            </dl>
            <section class="long-text">
                <h2><?= icon_hammer(22) ?>Request</h2>
                <p><?= nl2br(e($a['customer_request'])) ?></p>
            </section>
            <?php if ($a['service_details']): ?>
                <section class="long-text">
                    <h2><?= icon_check(22) ?>Work done</h2>
                    <p><?= nl2br(e($a['service_details'])) ?></p>
                </section>
            <?php endif; ?>
        </div>

        <?php if ($a['status'] === 'pending'): ?>
            <aside>
                <form method="post" class="plain-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="approve">
                    <h2>Approve this time?</h2>
                    <p>The customer is told by email and text.</p>
                    <button class="btn dash-solid" type="submit">Approve</button>
                </form>
                <?php $cancelForm(); ?>
            </aside>
        <?php elseif ($a['status'] === 'approved'): ?>
            <aside>
                <form method="post" class="plain-form">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="complete">
                    <h2>Finish</h2>
                    <label>What was done?<textarea name="service_details" rows="5" required minlength="5" placeholder="New linen fabric and foam on 4 seats"></textarea></label>
                    <p>The customer gets this by email and text.</p>
                    <button class="btn dash-solid" type="submit">Mark as done</button>
                </form>
                <?php $cancelForm(); ?>
            </aside>
        <?php endif; ?>
    </div>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
