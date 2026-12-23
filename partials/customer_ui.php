<?php
// Pieces shared by My Orders, My Rentals and Appointments.
require_once __DIR__ . '/staff_ui.php';

/** Where the order is now: finished steps are bold with a check, the rest is gray. */
function my_steps(array $steps, int $now): string
{
    $html = '<ol class="my-steps" aria-label="Progress">';
    foreach (array_values($steps) as $i => $word) {
        $html .= '<li' . ($i <= $now ? ' class="is-done"' : '') . ($i === $now ? ' aria-current="step"' : '') . '>'
            . ($i <= $now ? icon_check(17) : '') . e($word) . '</li>';
    }
    return $html . '</ol>';
}

/** Total and what is left to pay. */
function my_bill(float $total, float $due, bool $closed): string
{
    return '<p class="my-total">' . money($total) . '</p>'
        . ($closed ? '' : ($due > 0.005
            ? '<p class="is-bad">' . (abs($due - $total) < 0.005 ? 'Not paid yet' : money($due) . ' left to pay') . '</p>'
            : '<p class="is-good">Paid</p>'));
}

/** GCash buttons, or where to pay when online payment is off. */
function my_pay(string $orderId, float $due, float $paid, ?string $checkout, string $elsewhere, bool $offerHalf = false): void
{
    if ($due <= 0.005) return;
    if ($checkout) { ?>
        <a class="button" href="<?= e($checkout) ?>">Continue GCash payment</a>
    <?php return; }
    if (!paymongo_configured()) { if ($elsewhere !== '') { ?>
        <span class="my-note"><?= e($elsewhere) ?></span>
    <?php } return; }
    $form = static function (string $word, bool $solid, bool $half) use ($orderId): void { ?>
        <form method="post" action="<?= url('/customer/pay.php') ?>">
            <?= csrf_field() ?>
            <input type="hidden" name="order_id" value="<?= e($orderId) ?>">
            <?php if ($half): ?><input type="hidden" name="amount_kind" value="down"><?php endif; ?>
            <button type="submit" class="<?= $solid ? 'button' : 'text-link' ?>"><?= $word ?></button>
        </form>
    <?php };
    if ($offerHalf && $paid <= 0.005) {
        $form('Pay ' . money(max(1.0, round($due * 0.5, 2))) . ' down payment with GCash', true, true);
        $form('Pay ' . money($due) . ' in full', false, false);
    } else {
        $form('Pay ' . money($due) . ' with GCash', true, false);
    }
}
