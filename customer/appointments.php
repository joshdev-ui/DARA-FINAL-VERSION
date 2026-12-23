<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/expiry.php';
$u = require_role('customer');
expire_stale_pending();
$title = 'Appointments';

// Cancel own pending appointment.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $aid = $_POST['appointment_id'] ?? '';
    if (uuid_ok($aid)) {
        $stmt = db()->prepare(
            "UPDATE appointments SET status = 'cancelled', updated_at = now()
              WHERE id = :id AND customer_id = :cid AND status = 'pending'"
        );
        $stmt->execute(['id' => $aid, 'cid' => $u['id']]);
        flash_set($stmt->rowCount() ? 'ok' : 'error',
            $stmt->rowCount() ? 'Appointment cancelled.' : 'Only appointments that are not approved yet can be cancelled.');
    }
    redirect('/customer/appointments.php');
}

$stmt = db()->prepare(
    "SELECT id, customer_request, service_details, appointment_date, status::text AS status
       FROM appointments WHERE customer_id = :cid
      ORDER BY (status IN ('pending', 'approved')) DESC,
               CASE WHEN status IN ('pending', 'approved') THEN appointment_date END,
               appointment_date DESC"
);
$stmt->execute(['cid' => $u['id']]);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

require_once __DIR__ . '/../partials/customer_ui.php';
require __DIR__ . '/../partials/head.php';
?>
<div class="page-container my-page">
    <header class="page-title">
        <h1>Appointments</h1>
        <p><a class="button" href="<?= url('/customer/book.php') ?>">Book an assessment</a></p>
    </header>

    <?php if (!$rows): ?>
        <p class="my-empty">You have no appointments yet.</p>
    <?php else: ?>
    <section class="my-list">
        <?php foreach ($rows as $a): $ts = strtotime($a['appointment_date']); ?>
        <article class="my-row is-plain">
            <div class="my-main">
                <h3><?= date('l, F j, Y', $ts) ?></h3>
                <p><?= date('g:i A', $ts) ?></p>
                <p class="my-text"><?= nl2br(e($a['customer_request'])) ?></p>
                <?php if ($a['service_details']): ?><p class="my-text"><b>From the shop:</b> <?= nl2br(e($a['service_details'])) ?></p><?php endif; ?>
            </div>
            <div class="my-side">
                <?= staff_state($a['status'], match ($a['status']) { 'pending' => 'Waiting for approval', 'completed' => 'Done', default => null }) ?>
                <?php if ($a['status'] === 'pending'): ?>
                <form method="post" data-confirm="Cancel this appointment?">
                    <?= csrf_field() ?>
                    <input type="hidden" name="appointment_id" value="<?= e($a['id']) ?>">
                    <button class="text-link is-bad" type="submit">Cancel</button>
                </form>
                <?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>
    </section>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
