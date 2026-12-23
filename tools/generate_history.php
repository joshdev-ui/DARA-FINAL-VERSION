<?php
// generate_history.php - creates ~2 years of realistic past sales for the AI.
//
// Why: XGBoost demand forecasting needs history; a brand-new system has none.
// This script writes a plausible past: seasonal demand (fiestas, graduation,
// Christmas), a gently growing business, weekend-heavy events, the occasional
// damaged chair - all through the REAL v8 tables, respecting every rule
// (subtotal = qty x price, paid + balance = due + penalty, unique receipts).
//
//   php generate_history.php           generate (refuses if history exists)
//   php generate_history.php --force   generate anyway (may duplicate!)
//
// Deterministic: seeded RNG, so every run produces the same "past".
// Simplification (documented for the paper): item prices are today's prices.

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/db.php';

mt_srand(20261018); // same seed = same history on every machine

// ---- guard: never generate twice (unless --redo wipes it first) --------------
$existing = (int) db()->query("SELECT COUNT(*) FROM orders WHERE created_at < '2026-09-01'")->fetchColumn();
if ($existing > 0 && in_array('--redo', $argv ?? [], true)) {
    // delete in FK-safe order: payments -> transactions -> orders (cascades
    // order_items) -> reservations (cascades reservation_items) -> customers
    $db = db();
    $db->exec("DELETE FROM payments WHERE transaction_id IN (
                 SELECT t.id FROM transactions t JOIN orders o ON o.id = t.order_id
                  WHERE o.customer_id IN (SELECT id FROM users WHERE email LIKE '%@history.dara.test'))");
    $db->exec("DELETE FROM transactions WHERE order_id IN (
                 SELECT o.id FROM orders o
                  WHERE o.customer_id IN (SELECT id FROM users WHERE email LIKE '%@history.dara.test'))");
    $db->exec("DELETE FROM orders WHERE customer_id IN (SELECT id FROM users WHERE email LIKE '%@history.dara.test')");
    $db->exec("DELETE FROM reservations WHERE customer_id IN (SELECT id FROM users WHERE email LIKE '%@history.dara.test')");
    $db->exec("DELETE FROM users WHERE email LIKE '%@history.dara.test'");
    echo "Wiped previous generated history ($existing orders).\n";
} elseif ($existing > 0 && !in_array('--force', $argv ?? [], true)) {
    echo "History already exists ($existing orders before 2026-09-01).\n";
    echo "Use --redo to wipe and regenerate, or --force to append anyway.\n";
    exit(1);
}

function pick(array $a) { return $a[mt_rand(0, count($a) - 1)]; }

// ---- load staff + catalog ---------------------------------------------------
$salesId = db()->query("SELECT id FROM users WHERE email = 'sales@dara.test'")->fetchColumn();
if (!$salesId) { echo "Seed users missing (run db/seed.sql first).\n"; exit(1); }

$rentalItems = db()->query(
    "SELECT id, name, rental_cost FROM items
      WHERE item_type = 'rental' AND is_available = TRUE ORDER BY name"
)->fetchAll();
$productItems = db()->query(
    "SELECT id, name, price FROM items
      WHERE item_type = 'product' AND is_available = TRUE ORDER BY name"
)->fetchAll();
if (!$rentalItems || !$productItems) { echo "Seed items missing.\n"; exit(1); }

// ---- history customers (so orders are spread across many people) ------------
$FIRST = ['Maria','Jose','Ana','Juan','Grace','Pedro','Liza','Marco','Rosa','Ana Mae',
          'Carlo','Jocelyn','Ramon','Teresa','Dennis','Marilou','Ferdie','Chona','Rico','Elena',
          'Bong','Katrina','Alvin','Divina','Nonoy'];
$LAST  = ['Santos','Reyes','Cruz','Bautista','Ocampo','Garcia','Mendoza','Torres','Tomas','Lim',
          'Uy','Balderas','Galarpe','Maglasang','Inting','Olivar','Balila','Imboy','Sarigumba','Chiuten'];

$hash = password_hash('password', PASSWORD_BCRYPT);
$custIns = db()->prepare(
    'INSERT INTO users (role, first_name, last_name, email, phone, password_hash, is_active, created_at, updated_at)
     VALUES (\'customer\', :f, :l, :e, :p, :h, FALSE, :c, :c) RETURNING id'
);
$customers = [];
$nCust = 25;
for ($i = 0; $i < $nCust; $i++) {
    $email = strtolower('hist' . str_pad((string) $i, 2, '0', STR_PAD_LEFT) . '@history.dara.test');
    $created = (new DateTime('2024-08-15'))->modify('+' . mt_rand(0, 240) . ' days')->format('Y-m-d H:i:s');
    $custIns->execute([
        'f' => pick($FIRST), 'l' => pick($LAST), 'e' => $email,
        'p' => '09' . str_pad((string) mt_rand(0, 999999999), 9, '0', STR_PAD_LEFT),
        'h' => $hash, 'c' => $created,
    ]);
    $customers[] = ['id' => $custIns->fetchColumn(), 'since' => $created];
}
echo "Created $nCust history customers (inactive, @history.dara.test).\n";

// ---- helpers -----------------------------------------------------------------
function receipt(string $when): string
{
    return 'RCP-' . date('ymd', strtotime($when)) . '-' . strtoupper(bin2hex(random_bytes(3)));
}

/** Inserts one fully-paid historical RENTAL order. Returns totals added. */
function rental_order(array $cust, string $orderDate, array $items, string $salesId): array
{
    $days   = mt_rand(1, 3);
    $start  = (new DateTime($orderDate))->modify('+' . mt_rand(2, 5) . ' days');
    // events lean to weekends: nudge start toward Thu-Sat
    if (!in_array((int) $start->format('N'), [4, 5, 6], true) && mt_rand(0, 9) < 6) {
        $start->modify('+' . mt_rand(1, 3) . ' days');
    }
    $end    = (clone $start)->modify('+' . ($days - 1) . ' days');
    $startS = $start->format('Y-m-d');
    $endS   = $end->format('Y-m-d');
    $paidAt = (clone $end)->modify('+' . mt_rand(0, 2) . ' days')->format('Y-m-d 14:' . sprintf('%02d', mt_rand(0, 59)) . ':00');

    $db = db();
    $db->beginTransaction();
    try {
        $ins = $db->prepare(
            "INSERT INTO reservations (customer_id, handled_by, start_date, end_date, status, total_cost, damage_notes, created_at, updated_at)
             VALUES (:cid, :hid, :s, :e, 'completed', :t, NULL, :c, :u) RETURNING id"
        );
        // first pass: compute total
        $lines = [];
        $total = 0.0; $penalty = 0.0;
        $nLines = mt_rand(1, min(3, count($items)));
        $chosen = (array) array_rand($items, $nLines);
        foreach ($chosen as $idx) {
            $it = $items[$idx];
            $qty  = mt_rand(10, 60);
            $rate = (float) $it['rental_cost'];
            $damaged = (mt_rand(1, 100) <= 8) ? mt_rand(1, max(1, (int) floor($qty / 10))) : 0;
            $lineTotal = round($qty * $rate * $days, 2);
            $total    += $lineTotal;
            $penalty  += round($damaged * $rate * $days * 0.5, 2);
            $lines[]  = ['item' => $it, 'qty' => $qty, 'rate' => $rate, 'damaged' => $damaged, 'days' => $days];
        }
        $total = round($total, 2); $penalty = round($penalty, 2);

        $ins->execute([
            'cid' => $cust['id'], 'hid' => $salesId, 's' => $startS, 'e' => $endS,
            't' => number_format($total, 2, '.', ''), 'c' => $orderDate . ' 10:' . sprintf('%02d', mt_rand(0, 59)) . ':00',
            'u' => $paidAt,
        ]);
        $resId = $ins->fetchColumn();

        $ri = $db->prepare(
            'INSERT INTO reservation_items (reservation_id, item_id, quantity, quantity_returned, quantity_damaged, unit_cost)
             VALUES (:r, :i, :q, :qr, :qd, :c)'
        );
        $oi = $db->prepare(
            'INSERT INTO order_items (order_id, item_id, quantity, unit_price, subtotal)
             VALUES (:o, :i, :q, :up, :st)'
        );
        // order first (needs reservation id)
        $ord = $db->prepare(
            "INSERT INTO orders (customer_id, handled_by, reservation_id, business, order_type, fulfillment_method, status, created_at, updated_at)
             VALUES (:cid, :hid, :rid, 'rental', 'rental', :fm, 'returned', :c, :u) RETURNING id"
        );
        $fm = mt_rand(0, 9) < 7 ? 'pickup' : 'delivery';
        $ord->execute(['cid' => $cust['id'], 'hid' => $salesId, 'rid' => $resId, 'fm' => $fm,
                       'c' => $orderDate . ' 10:00:00', 'u' => $paidAt]);
        $orderId = $ord->fetchColumn();

        foreach ($lines as $l) {
            $ri->execute(['r' => $resId, 'i' => $l['item']['id'], 'q' => $l['qty'],
                          'qr' => $l['qty'] - $l['damaged'], 'qd' => $l['damaged'],
                          'c' => number_format($l['rate'], 2, '.', '')]);
            $unit = round($l['rate'] * $l['days'], 2);
            $oi->execute(['o' => $orderId, 'i' => $l['item']['id'], 'q' => $l['qty'],
                          'up' => number_format($unit, 2, '.', ''),
                          'st' => number_format($l['qty'] * $unit, 2, '.', '')]);
        }

        // bill: fully paid (down + balance 30% of the time)
        $owed = round($total + $penalty, 2);
        $txn = $db->prepare(
            "INSERT INTO transactions (order_id, total_due, damage_penalty, amount_paid, balance_due, payment_status, created_at, updated_at)
             VALUES (:o, :td, :dp, :ap, 0, 'paid', :c, :u) RETURNING id"
        );
        $txn->execute(['o' => $orderId, 'td' => number_format($total, 2, '.', ''),
                    'dp' => number_format($penalty, 2, '.', ''),
                    'ap' => number_format($owed, 2, '.', ''), 'c' => $orderDate . ' 10:05:00', 'u' => $paidAt]);
        $txnId = $txn->fetchColumn();

        $pay = $db->prepare(
            "INSERT INTO payments (transaction_id, payment_type, payment_method, amount, gateway, status, processed_by, receipt_number, paid_at, created_at, updated_at)
             VALUES (:t, :k, 'cash', :a, 'none', 'succeeded', :me, :r, :p, :p, :p)"
        );
        $addPayment = function (string $kind, float $amount, string $when) use ($pay, $txnId, $salesId) {
            for ($try = 0; ; $try++) {
                try {
                    $pay->execute(['t' => $txnId, 'k' => $kind, 'a' => number_format($amount, 2, '.', ''),
                                   'me' => $salesId, 'r' => receipt($when), 'p' => $when]);
                    return;
                } catch (Throwable $e) {
                    if ($try >= 3) throw $e; // receipt collision - retry with a new one
                }
            }
        };
        if ($penalty > 0 || mt_rand(0, 9) < 3) {
            $down = round($owed * 0.5, 2);
            $addPayment('down_payment', $down, $startS . ' 11:00:00');
            $addPayment('balance', round($owed - $down, 2), $paidAt);
        } else {
            $addPayment('full', $owed, $startS . ' 11:00:00');
        }

        $db->commit();
        return ['total' => $owed, 'penalty' => $penalty];
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

/** One fully-paid historical PRODUCT (upholstery) order. */
function product_order(array $cust, string $orderDate, array $items, string $salesId): float
{
    $db = db();
    $db->beginTransaction();
    try {
        $it = pick($items);
        $qty = mt_rand(1, 2);
        $price = (float) $it['price'];
        $sub = round($qty * $price, 2);
        $paidAt = $orderDate . ' 15:' . sprintf('%02d', mt_rand(0, 59)) . ':00';

        $ord = $db->prepare(
            "INSERT INTO orders (customer_id, handled_by, business, order_type, fulfillment_method, status, created_at, updated_at)
             VALUES (:cid, :hid, 'upholstery', 'purchase', 'pickup', 'complete', :c, :u) RETURNING id"
        );
        $ord->execute(['cid' => $cust['id'], 'hid' => $salesId,
                       'c' => $orderDate . ' 15:00:00', 'u' => $paidAt]);
        $orderId = $ord->fetchColumn();

        $db->prepare(
            'INSERT INTO order_items (order_id, item_id, quantity, unit_price, subtotal)
             VALUES (:o, :i, :q, :p, :s)'
        )->execute(['o' => $orderId, 'i' => $it['id'], 'q' => $qty,
                    'p' => number_format($price, 2, '.', ''), 's' => number_format($sub, 2, '.', '')]);

        $txn = $db->prepare(
            "INSERT INTO transactions (order_id, total_due, damage_penalty, amount_paid, balance_due, payment_status, created_at, updated_at)
             VALUES (:o, :td, 0, :td, 0, 'paid', :c, :u) RETURNING id"
        );
        $txn->execute(['o' => $orderId, 'td' => number_format($sub, 2, '.', ''),
                    'c' => $orderDate . ' 15:05:00', 'u' => $paidAt]);
        $txnId = $txn->fetchColumn();

        $db->prepare(
            "INSERT INTO payments (transaction_id, payment_type, payment_method, amount, gateway, status, processed_by, receipt_number, paid_at, created_at, updated_at)
             VALUES (:t, 'full', 'cash', :a, 'none', 'succeeded', :me, :r, :p, :p, :p)"
        )->execute(['t' => $txnId, 'a' => number_format($sub, 2, '.', ''), 'me' => $salesId,
                    'r' => receipt($paidAt), 'p' => $paidAt]);

        $db->commit();
        return $sub;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}

// ---- the seasons: Bohol & Tagbilaran City demand multipliers (Jan..Dec) -----
// Mirrors BOHOL_SEASON_CALENDAR in ai/forecast.py (May Fiesta Month 1.55,
// July Sandugo Festival & Bohol Day 1.25, December Christmas & Parties 1.90).
$MONTH_MULT = [0.75, 1.05, 1.05, 1.30, 1.55, 1.15, 1.25, 0.80, 0.80, 0.90, 1.05, 1.90];

$months = [];
$cursor = new DateTime('2024-10-01');
// history ends at the LAST COMPLETED month, so real orders in the current
// month never look like a business collapse next to generated volume
$end    = (new DateTime('first day of this month'))->modify('-1 day');
while ($cursor <= $end) {
    $months[] = $cursor->format('Y-m');
    $cursor->modify('+1 month');
}
$nMonths = count($months);

$rentalCount = 0; $productCount = 0; $revenue = 0.0; $penalties = 0.0;
foreach ($months as $mi => $ym) {
    $growth = 0.6 + 0.7 * ($mi / max(1, $nMonths - 1));          // business grows
    $mult   = $MONTH_MULT[(int) substr($ym, 5, 2) - 1];           // season
    $nRent  = max(1, (int) round(9 * $mult * $growth * (0.8 + mt_rand(0, 40) / 100)));
    $nProd  = max(0, (int) round(3 * $growth * (0.5 + mt_rand(0, 100) / 100)));

    for ($i = 0; $i < $nRent; $i++) {
        // customers only order after they "exist"
        $pool = array_filter($customers, fn ($c) => $c['since'] < $ym . '-28');
        if (!$pool) break;
        $day = (new DateTime($ym . '-01'))->modify('+' . mt_rand(0, 26) . ' days')->format('Y-m-d');
        $r = rental_order(pick(array_values($pool)), $day, $rentalItems, $salesId);
        $rentalCount++; $revenue += $r['total']; $penalties += $r['penalty'];
    }
    for ($i = 0; $i < $nProd; $i++) {
        $pool = array_filter($customers, fn ($c) => $c['since'] < $ym . '-28');
        if (!$pool) break;
        $day = (new DateTime($ym . '-01'))->modify('+' . mt_rand(0, 27) . ' days')->format('Y-m-d');
        $revenue += product_order(pick(array_values($pool)), $day, $productItems, $salesId);
        $productCount++;
    }
    echo "$ym: $nRent rentals, $nProd purchases\n";
}

// ---- the AI-ready view --------------------------------------------------------
db()->exec(
    "CREATE OR REPLACE VIEW monthly_item_demand AS
     SELECT i.id AS item_id,
            i.name AS item_name,
            i.business,
            date_trunc('month', o.created_at) AS month,
            COUNT(DISTINCT o.id) AS orders_count,
            SUM(oi.quantity) AS total_quantity,
            SUM(oi.subtotal) AS total_revenue
       FROM order_items oi
       JOIN orders o ON o.id = oi.order_id
       JOIN items i ON i.id = oi.item_id
      WHERE o.status IN ('complete', 'returned')
      GROUP BY i.id, i.name, i.business, date_trunc('month', o.created_at)"
);

echo "\nDone.\n";
echo "History: $rentalCount rental orders + $productCount purchases across " . count($months) . " months.\n";
echo "Revenue recorded: " . number_format($revenue, 2) . " (incl. damage penalties " . number_format($penalties, 2) . ")\n";
echo "View monthly_item_demand created/refreshed for the AI module.\n";
