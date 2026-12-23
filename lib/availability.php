<?php
// How many pieces of rental items are free on the chosen dates.

/** A real calendar date written as YYYY-MM-DD. */
function valid_date(mixed $d): bool
{
    return is_string($d) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
}

/**
 * Item id => pieces that can still be reserved from $start to $end.
 * Approved rentals are already out of stock_quantity, pending ones are not yet. So pieces of
 * approved rentals on other dates are added back, and pending rentals on these dates are taken off.
 */
function rental_availability(PDO $db, array $ids, string $start, string $end): array
{
    if (!$ids) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare(
        "SELECT i.id,
                GREATEST(0, i.stock_quantity
                  + COALESCE(SUM(ri.quantity) FILTER (WHERE r.status = 'approved'
                        AND (r.start_date > ? OR (r.end_date < ? AND r.end_date >= CURRENT_DATE))), 0)
                  - COALESCE(SUM(ri.quantity) FILTER (WHERE r.status = 'pending'
                        AND r.start_date <= ? AND r.end_date >= ?), 0))::int AS free
           FROM items i
           LEFT JOIN reservation_items ri ON ri.item_id = i.id
           LEFT JOIN reservations r ON r.id = ri.reservation_id AND r.status IN ('approved', 'pending')
          WHERE i.id IN ($marks)
          GROUP BY i.id, i.stock_quantity"
    );
    $stmt->execute(array_merge([$end, $start, $end, $start], array_values($ids)));
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}
