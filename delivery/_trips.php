<?php
// Shared by the driver's Dashboard and Trips pages: the list of trips and its table.
require_once __DIR__ . '/../partials/staff_ui.php';

/** The trips of one driver. The ones still to do come first, the nearest date on top. */
function driver_trips(string $driverId): array
{
    $stmt = db()->prepare(
        "SELECT d.id, d.scheduled_date, d.status::text AS status, d.failure_reason, d.updated_at,
                s.stops, s.recipient, s.address, s.phone, s.items, s.due
           FROM deliveries d
           LEFT JOIN LATERAL (
                SELECT COUNT(*)::int AS stops,
                       (array_agg(x.recipient_name ORDER BY x.created_at))[1] AS recipient,
                       (array_agg(x.address ORDER BY x.created_at))[1] AS address,
                       (array_agg(x.contact_number ORDER BY x.created_at))[1] AS phone,
                       string_agg((SELECT string_agg(di.quantity || ' ' || i.name, ', ' ORDER BY i.name)
                                     FROM delivery_items di
                                     JOIN order_items oi ON oi.id = di.order_item_id
                                     JOIN items i ON i.id = oi.item_id
                                    WHERE di.delivery_order_id = x.id), ', ' ORDER BY x.created_at) AS items,
                       COALESCE(SUM(t.balance_due) FILTER (WHERE x.status <> 'delivered' AND o.status NOT IN ('cancelled', 'failed')), 0)::float AS due
                  FROM delivery_orders x
                  JOIN orders o ON o.id = x.order_id
                  LEFT JOIN transactions t ON t.order_id = o.id
                 WHERE x.delivery_id = d.id
           ) s ON TRUE
          WHERE d.delivered_by = :me
          ORDER BY CASE d.status WHEN 'out_for_delivery' THEN 0 WHEN 'scheduled' THEN 1 WHEN 'pending' THEN 1 WHEN 'failed' THEN 2 ELSE 3 END,
                   CASE WHEN d.status IN ('out_for_delivery', 'scheduled', 'pending') THEN d.scheduled_date END ASC NULLS LAST,
                   d.scheduled_date DESC NULLS LAST, d.updated_at DESC"
    );
    $stmt->execute(['me' => $driverId]);
    return $stmt->fetchAll();
}

/** Today, Tomorrow, or the date. */
function trip_day(?string $date): string
{
    if (!$date) return 'No date yet';
    return match (substr($date, 0, 10)) {
        date('Y-m-d')                       => 'Today',
        date('Y-m-d', strtotime('+1 day'))  => 'Tomorrow',
        default                             => date('D, M j, Y', strtotime($date)),
    };
}

function trip_is_late(array $t): bool
{
    return in_array($t['status'], ['pending', 'scheduled', 'out_for_delivery'], true)
        && !empty($t['scheduled_date']) && substr($t['scheduled_date'], 0, 10) < date('Y-m-d');
}

function trip_state(string $status): string
{
    return $status === 'pending' ? staff_state('pending', 'No date yet') : staff_state($status);
}

function trip_table(array $trips): void
{
    ?>
    <div class="table-wrap">
    <table class="plain-table">
        <thead><tr><th>Customer</th><th>Address</th><th>Items</th><th>Date</th><th>Status</th><th class="num">To collect</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($trips as $t): $more = (int) $t['stops'] - 1; ?>
            <tr data-so-row data-so-haystack="<?= e(mb_strtolower($t['recipient'] . ' ' . $t['address'] . ' ' . $t['phone'] . ' ' . $t['items'])) ?>">
                <td><b><?= e($t['recipient'] ?? 'No customer') ?></b><small><?= $more > 0 ? 'and ' . $more . ' more' : e($t['phone'] ?? '') ?></small></td>
                <td class="wide"><?= e($t['address'] ?? '') ?></td>
                <td class="wide"><?= e($t['items'] ?? '') ?></td>
                <td class="nowrap"><?= trip_day($t['scheduled_date']) ?><?php if (trip_is_late($t)): ?><small class="is-bad">Late</small><?php endif; ?></td>
                <td class="state-cell"><?= trip_state($t['status']) ?><?php if ($t['status'] === 'failed' && $t['failure_reason']): ?><small class="is-bad"><?= e($t['failure_reason']) ?></small><?php endif; ?></td>
                <td class="num" data-label="To collect"><?= $t['due'] > 0.005 ? '<b>' . money($t['due']) . '</b>' : '-' ?></td>
                <td class="row-links"><a href="<?= url('/delivery/delivery.php?id=' . urlencode($t['id'])) ?>">Open</a></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php
}
