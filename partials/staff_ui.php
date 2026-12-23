<?php
// Small pieces shared by the staff pages: status text, search box.
require_once __DIR__ . '/icons.php';

/** A status as an icon and a word. The color only repeats what the word says. */
function staff_state(string $status, ?string $word = null): string
{
    [$tone, $icon] = match ($status) {
        'pending', 'partial'                            => ['wait', icon_clock_3(18)],
        'low', 'out', 'unpaid', 'failed'                => ['bad', icon_alert_circle(18)],
        'cancelled', 'inactive'                         => ['off', icon_x(18)],
        'hidden'                                        => ['off', icon_eye_off(18)],
        'in_progress'                                   => ['now', icon_hammer(18)],
        'out_for_delivery', 'scheduled'                 => ['now', icon_truck(18)],
        default                                         => ['ok', icon_check(18)],
    };
    return '<span class="state is-' . $tone . '">' . $icon . e($word ?? ucfirst(str_replace('_', ' ', $status))) . '</span>';
}

/** Search box with an icon and a line under it. $attrs goes on the input as is. */
function staff_search(string $placeholder, string $attrs): string
{
    return '<label class="staff-search">' . icon_search(18)
        . '<input type="search" placeholder="' . e($placeholder) . '" aria-label="' . e($placeholder) . '" autocomplete="off" ' . $attrs . '></label>';
}

/** Two dates in short form: "Nov 27 to 29, 2026", or one date when they are the same day. */
function staff_dates(string $from, string $to): string
{
    $a = strtotime($from);
    $b = strtotime($to);
    if (date('Y-m-d', $a) === date('Y-m-d', $b)) return date('M j, Y', $a);
    if (date('Y-m', $a) === date('Y-m', $b)) return date('M j', $a) . ' to ' . date('j, Y', $b);
    return date(date('Y', $a) === date('Y', $b) ? 'M j' : 'M j, Y', $a) . ' to ' . date('M j, Y', $b);
}

function staff_days(string $from, string $to): string
{
    $n = days_between($from, $to);
    return $n . ($n === 1 ? ' day' : ' days');
}

/** Short order or reservation number, like #1E580E0F. */
function staff_code(string $id): string
{
    return '#' . strtoupper(substr($id, 0, 8));
}

/** A number without needless zeros: 120.5, 45, 8. */
function staff_number($n): string
{
    return rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
}

/** An amount of material with its unit: "1 roll", "120.5 yards". */
function staff_amount($n, string $unit): string
{
    return staff_number($n) . ' ' . $unit . (abs((float) $n) === 1.0 ? '' : 's');
}

/** What a stock change was, in plain words. */
function staff_change(string $type): string
{
    return match ($type) {
        'restock'         => 'Added',
        'sale'            => 'Sold',
        'rental_out'      => 'Rented out',
        'return'          => 'Returned',
        'adjustment'      => 'Corrected',
        'damage'          => 'Damaged',
        'used_in_service' => 'Used for a job',
        'waste'           => 'Thrown away',
        default           => label($type),
    };
}
