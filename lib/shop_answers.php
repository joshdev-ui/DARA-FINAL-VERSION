<?php
// Answers for the admin chatbot that come straight from the database, without an AI service.
// Used when GEMINI_API_KEY is empty, or when the AI service cannot be reached.
// Returns null when the question is not about something listed here.

const SHOP_ANSWER_HELP = "I can answer questions about:\n"
    . "- Sales and orders, like \"How much did we earn in July?\"\n"
    . "- Stock, like \"How many tents do we have?\"\n"
    . "- The forecast, like \"What will be busy next month?\"\n"
    . "- Payments, bookings, jobs and accounts";

function shop_peso(float $n): string
{
    return '₱' . number_format($n, fmod($n, 1.0) == 0.0 ? 0 : 2);
}

function shop_count(int $n, string $one, ?string $many = null): string
{
    return number_format($n) . ' ' . ($n === 1 ? $one : ($many ?? $one . 's'));
}

/** Finds the period named in the question: [from, to, words for the reply], or null. */
function shop_period(string $q): ?array
{
    $today = date('Y-m-d');
    $year  = (int) date('Y');
    if (preg_match('/\byesterday\b/', $q)) {
        $y = date('Y-m-d', strtotime('-1 day'));
        return [$y, $y, 'yesterday'];
    }
    if (preg_match('/\b(this|past|last) (week|7 days)\b/', $q)) return [date('Y-m-d', strtotime('-6 days')), $today, 'in the last 7 days'];
    if (preg_match('/\b(past|last) (30 days)\b/', $q)) return [date('Y-m-d', strtotime('-29 days')), $today, 'in the last 30 days'];
    if (preg_match('/\blast month\b/', $q)) {
        $t = strtotime('first day of last month');
        return [date('Y-m-01', $t), date('Y-m-t', $t), 'in ' . date('F Y', $t)];
    }
    if (preg_match('/\b(this|current) month\b/', $q)) return [date('Y-m-01'), $today, 'so far in ' . date('F')];
    if (preg_match('/\blast year\b/', $q)) return [($year - 1) . '-01-01', ($year - 1) . '-12-31', 'in ' . ($year - 1)];
    if (preg_match('/\b(12 months|past year)\b/', $q)) return [date('Y-m-01', strtotime('first day of -11 month')), $today, 'in the last 12 months'];

    // A month by name, with or without a year. "may" also means "might", so it needs "in" or a year.
    $months = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];
    foreach ($months as $i => $name) {
        $word = $name === 'may' ? '(?:(?<=\bin |\bfor |\blast |\bof )may|\bmay(?= \d{4}| (?:sales|revenue|orders|income|earnings|rentals)\b))' : '\b(?:' . $name . '|' . substr($name, 0, 3) . ')';
        if (preg_match('/(?:' . $word . ')\b(?: (\d{4}))?/', $q, $m)) {
            $y = isset($m[1]) ? (int) $m[1] : ($i + 1 > (int) date('n') ? $year - 1 : $year);
            $t = mktime(0, 0, 0, $i + 1, 1, $y);
            return [date('Y-m-01', $t), date('Y-m-t', $t), 'in ' . date('F Y', $t)];
        }
    }
    if (preg_match('/\b(20\d{2})\b/', $q, $m)) return [$m[1] . '-01-01', $m[1] . '-12-31', 'in ' . $m[1]];
    if (preg_match('/\bthis year\b/', $q)) return [$year . '-01-01', $today, 'this year'];
    if (preg_match('/\btoday\b/', $q)) return [$today, $today, 'today'];
    return null;
}

/** Items named in the question, best match first. "tables" matches both tables. */
function shop_items(PDO $d, string $q): array
{
    $stem  = static fn(string $w): string => strlen($w) > 3 ? rtrim($w, 's') : $w;
    $asked = array_map($stem, preg_split('/[^a-z0-9]+/', $q, -1, PREG_SPLIT_NO_EMPTY));
    $best = 0;
    $hits = [];
    foreach ($d->query('SELECT id, name, item_type::text AS item_type, stock_quantity, reorder_level, price, rental_cost FROM items WHERE is_available = TRUE ORDER BY name')->fetchAll(PDO::FETCH_ASSOC) as $item) {
        $words = array_diff(array_map($stem, preg_split('/[^a-z0-9]+/', strtolower($item['name']), -1, PREG_SPLIT_NO_EMPTY)), ['w', 'with', 'seat', 'custom', 'the', 'and', 'for', 'm', '10']);
        $score = count(array_intersect($words, $asked));
        if ($score > 0) $hits[] = [$score, $item];
        $best = max($best, $score);
    }
    return array_slice(array_column(array_filter($hits, static fn($h) => $h[0] === $best), 1), 0, 5);
}

function shop_sales(PDO $d, string $from, string $to): array
{
    $st = $d->prepare(
        "SELECT COALESCE(SUM(oi.subtotal), 0)::float AS total,
                COALESCE(SUM(oi.subtotal) FILTER (WHERE o.business = 'rental'), 0)::float AS rental,
                COALESCE(SUM(oi.subtotal) FILTER (WHERE o.business = 'upholstery'), 0)::float AS upholstery,
                COUNT(DISTINCT o.id)::int AS orders
           FROM orders o JOIN order_items oi ON oi.order_id = o.id
          WHERE o.status IN ('complete', 'returned')
            AND o.created_at >= (:f::date) AND o.created_at < (:t::date + interval '1 day')"
    );
    $st->execute(['f' => $from, 't' => $to]);
    return $st->fetch(PDO::FETCH_ASSOC);
}

/** One line per item in the forecast. Rentals come back, so they are counted by use, not by shortage. */
function shop_forecast_line(array $f): string
{
    $qty   = (int) ceil((float) $f['qty']);
    $stock = (int) $f['stock'];
    if ($f['item_type'] === 'rental') {
        $uses = $qty / max(1, $stock);
        return '- **' . $f['name'] . '**: ' . number_format($qty) . ' rentals, you own ' . number_format($stock)
            . ' (' . ($uses < 1 ? 'fewer than you own' : ($uses < 10 ? number_format($uses, 1) : round($uses)) . ' times each') . ')';
    }
    return '- **' . $f['name'] . '**: ' . number_format($qty) . ' sales, ' . number_format($stock) . ' in stock ('
        . ($qty > $stock ? 'make ' . ($qty - $stock) . ' more' : 'enough') . ')';
}

function shop_answer(PDO $d, string $question): ?string
{
    $q = trim(preg_replace('/\s+/', ' ', mb_strtolower($question)));
    $has = static fn(string $re): bool => (bool) preg_match('/' . $re . '/', $q);
    $one = static fn(string $sql): int => (int) $d->query($sql)->fetchColumn();

    if ($has('^(hi+|hello|hey|good (morning|afternoon|evening)|kumusta|help|what can you do)\b[ !.?]*$')) return SHOP_ANSWER_HELP;

    // ---- Forecast -----------------------------------------------------------
    $asksForecast = $has('\b(forecast|expect|predict|demand|next month|will be|upcoming month)');
    if ($asksForecast) {
        $rows = $d->query(
            "SELECT f.item_id, to_char(f.month, 'YYYY-MM') AS ym, f.predicted_quantity AS qty, f.model_info,
                    i.name, i.item_type::text AS item_type, i.stock_quantity AS stock
               FROM demand_forecasts f JOIN items i ON i.id = f.item_id
              WHERE f.month >= date_trunc('month', now())::date
              ORDER BY f.month, f.predicted_quantity DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return 'There is no forecast yet. Click Update in the forecast section to make one.';

        $meta = json_decode((string) $rows[0]['model_info'], true) ?: [];
        if ($has('\b(accura|reliab|trust|wape|mae|error|based|how does|how do you)')) {
            $text = 'The forecast learns from past orders and rentals, the season, weekends, and Bohol fiestas and holidays.';
            if (isset($meta['eval_mae'], $meta['eval_wape_pct'])) {
                $text .= ' Tested on ' . shop_count((int) ($meta['eval_holdout_months'] ?? 3), 'past month') . ', it was off by about '
                    . round((float) $meta['eval_mae']) . ' pieces per item on average (WAPE ' . number_format((float) $meta['eval_wape_pct'], 1) . '%). Use it as a guide, not an exact number.';
            }
            return $text;
        }

        $months = array_values(array_unique(array_column($rows, 'ym')));
        $want = $months[0];
        if ($has('\bnext month\b')) {
            $want = date('Y-m', strtotime('first day of next month'));
        } else {
            foreach ($months as $ym) {
                if (preg_match('/\b(' . strtolower(date('F', strtotime($ym . '-01'))) . '|' . strtolower(date('M', strtotime($ym . '-01'))) . ')\b/', $q)) $want = $ym;
            }
        }
        $rows = array_values(array_filter($rows, static fn($r) => $r['ym'] === $want));
        if (!$rows) return 'The forecast covers ' . implode(', ', array_map(static fn($m) => date('F', strtotime($m . '-01')), $months)) . ' only.';
        $ids = array_column(shop_items($d, $q), 'id');
        $named = array_values(array_filter($rows, static fn($r) => in_array($r['item_id'], $ids, true)));
        $season = json_decode((string) $rows[0]['model_info'], true)['seasonal_context']['label'] ?? '';
        return date('F', strtotime($want . '-01')) . ' forecast' . ($season !== '' ? ' (' . $season . ')' : '') . ":\n"
            . implode("\n", array_map('shop_forecast_line', $named ?: array_slice($rows, 0, 5)));
    }

    // ---- What is waiting ------------------------------------------------------
    if ($has('\b(priorit|to do|todo|attention|pending|waiting|approve|bookings?\b|requests?\b|appointments?\b|reservations?\b)')) {
        $lines = [];
        $add = static function (int $n, string $one, string $many) use (&$lines): void {
            if ($n > 0) $lines[] = '- ' . shop_count($n, $one, $many);
        };
        $add($one("SELECT COUNT(*) FROM reservations WHERE status = 'pending'"), 'rental request to approve', 'rental requests to approve');
        $add($one("SELECT COUNT(*) FROM appointments WHERE status = 'pending'"), 'upholstery booking to confirm', 'upholstery bookings to confirm');
        $add($one("SELECT COUNT(*) FROM transactions WHERE payment_status IN ('unpaid', 'partial') AND order_id NOT IN (SELECT id FROM orders WHERE status IN ('cancelled', 'failed'))"), 'order not fully paid', 'orders not fully paid');
        $add($one('SELECT COUNT(*) FROM items WHERE is_available = TRUE AND is_preview = FALSE AND stock_quantity <= reorder_level')
            + $one('SELECT COUNT(*) FROM materials WHERE is_active = TRUE AND stock_quantity <= reorder_level'), 'item low on stock', 'items low on stock');
        $add($one("SELECT COUNT(*) FROM orders WHERE business = 'upholstery' AND status = 'failed'"), 'workshop job that failed checking', 'workshop jobs that failed checking');
        return $lines ? "Waiting now:\n" . implode("\n", $lines) : 'Nothing is waiting. No rental requests, bookings, unpaid orders or low stock.';
    }

    // ---- Low stock --------------------------------------------------------------
    if ($has('\b(restock|reorder|low (on )?stock|low stock|run(ning)? (out|low)|materials?\b)')) {
        $low = $d->query(
            "SELECT * FROM (
                SELECT name, stock_quantity::float AS stock, reorder_level::float AS min, 'pcs' AS unit FROM items WHERE is_available = TRUE AND is_preview = FALSE
                UNION ALL
                SELECT name, stock_quantity::float, reorder_level::float, unit::text FROM materials WHERE is_active = TRUE
             ) s ORDER BY stock / GREATEST(min, 1), name LIMIT 8"
        )->fetchAll(PDO::FETCH_ASSOC);
        $num  = static fn($n): string => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');
        $line = static fn(array $r): string => '- **' . $r['name'] . '**: ' . $num($r['stock']) . ' ' . $r['unit'] . ($r['unit'] !== 'pcs' && (float) $r['stock'] !== 1.0 ? 's' : '') . ' left, minimum ' . $num($r['min']);
        $need = array_filter($low, static fn($r) => $r['stock'] <= $r['min']);
        return $need
            ? "Restock these:\n" . implode("\n", array_map($line, $need))
            : "Nothing needs restocking. Closest to the minimum:\n" . implode("\n", array_map($line, array_slice($low, 0, 3)));
    }

    // ---- Payments -----------------------------------------------------------------
    if ($has('\b(unpaid|balances?|owe|collect|payments?|paid|gcash|cash|utang|bayad)')) {
        $t = $d->query(
            "SELECT COALESCE(SUM(amount_paid), 0)::float AS paid,
                    COALESCE(SUM(balance_due) FILTER (WHERE payment_status IN ('unpaid', 'partial') AND order_id NOT IN (SELECT id FROM orders WHERE status IN ('cancelled', 'failed'))), 0)::float AS due,
                    COUNT(*) FILTER (WHERE payment_status IN ('unpaid', 'partial') AND order_id NOT IN (SELECT id FROM orders WHERE status IN ('cancelled', 'failed')))::int AS n
               FROM transactions"
        )->fetch(PDO::FETCH_ASSOC);
        $text = ($t['n'] > 0 ? shop_peso($t['due']) . ' is unpaid, from ' . shop_count((int) $t['n'], 'order') . '.' : 'Everything is paid.')
            . ' Collected so far: ' . shop_peso($t['paid']) . '.';
        $mix = $d->query("SELECT payment_method::text AS m, SUM(amount)::float AS s FROM payments WHERE status = 'succeeded' GROUP BY 1 ORDER BY 2 DESC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($mix as $m) {
            $name = strtolower($m['m']) === 'gcash' ? 'GCash' : ucfirst(str_replace('_', ' ', $m['m']));
            $text .= "\n- " . $name . ': ' . shop_peso($m['s']);
        }
        return $text;
    }

    // ---- Best month, best items -------------------------------------------------------
    if ($has('\b(best|highest|busiest|strongest|lowest|slowest|weakest|worst)\b.*\bmonth\b')) {
        $dir = $has('\b(lowest|slowest|weakest|worst)\b') ? 'ASC' : 'DESC';
        $m = $d->query(
            "SELECT date_trunc('month', o.created_at)::date::text AS m, SUM(oi.subtotal)::float AS s
               FROM orders o JOIN order_items oi ON oi.order_id = o.id
              WHERE o.status IN ('complete', 'returned')
                AND o.created_at >= date_trunc('month', now()) - interval '12 months' AND o.created_at < date_trunc('month', now())
              GROUP BY 1 ORDER BY 2 $dir LIMIT 1"
        )->fetch(PDO::FETCH_ASSOC);
        if (!$m) return 'There are no finished months with sales yet.';
        return 'In the last 12 finished months, ' . date('F Y', strtotime($m['m'])) . ' was the ' . ($dir === 'ASC' ? 'lowest' : 'highest') . ', with ' . shop_peso($m['s']) . '.';
    }
    $period = shop_period($q);
    if ($has('\b(top|best|popular|most (rented|sold|ordered)|favou?rite)')) {
        [$from, $to, $when] = $period ?? [date('Y-m-d', strtotime('-89 days')), date('Y-m-d'), 'in the last 90 days'];
        $st = $d->prepare(
            "SELECT i.name, SUM(oi.quantity)::int AS n, SUM(oi.subtotal)::float AS s
               FROM order_items oi JOIN orders o ON o.id = oi.order_id JOIN items i ON i.id = oi.item_id
              WHERE o.status IN ('complete', 'returned') AND o.created_at >= (:f::date) AND o.created_at < (:t::date + interval '1 day')
              GROUP BY i.name ORDER BY s DESC LIMIT 5"
        );
        $st->execute(['f' => $from, 't' => $to]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return 'There were no finished orders ' . $when . '.';
        return 'Earned the most ' . $when . ":\n" . implode("\n", array_map(static fn($r) => '- **' . $r['name'] . '**: ' . shop_peso($r['s']) . ', ' . shop_count((int) $r['n'], 'piece'), $rows));
    }

    // ---- One item, or a kind of item ----------------------------------------------------
    $items = shop_items($d, $q);
    if ($items) {
        [$from, $to, $when] = $period ?? [date('Y-m-d', strtotime('-29 days')), date('Y-m-d'), 'in the last 30 days'];
        $st = $d->prepare(
            "SELECT COALESCE(SUM(oi.quantity), 0)::int AS n, COALESCE(SUM(oi.subtotal), 0)::float AS s
               FROM order_items oi JOIN orders o ON o.id = oi.order_id
              WHERE oi.item_id = :id AND o.status IN ('complete', 'returned')
                AND o.created_at >= (:f::date) AND o.created_at < (:t::date + interval '1 day')"
        );
        return implode("\n", array_map(static function (array $i) use ($st, $from, $to, $when): string {
            $st->execute(['id' => $i['id'], 'f' => $from, 't' => $to]);
            $r = $st->fetch(PDO::FETCH_ASSOC);
            $rental = $i['item_type'] === 'rental';
            return '- **' . $i['name'] . '**: ' . number_format((int) $i['stock_quantity']) . ($rental ? ' owned, ' : ' in stock, ')
                . shop_peso((float) ($rental ? $i['rental_cost'] : $i['price'])) . ($rental ? ' a day. Rented ' : ' each. Sold ')
                . number_format((int) $r['n']) . ' ' . $when . ($r['n'] > 0 ? ' (' . shop_peso($r['s']) . ')' : '');
        }, $items));
    }
    if ($has('\b(stocks?|inventory|catalog|items?|products?)\b')) {
        $rows = $d->query('SELECT name, stock_quantity FROM items WHERE is_available = TRUE ORDER BY item_type, name LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
        return "In the catalog:\n" . implode("\n", array_map(static fn($r) => '- ' . $r['name'] . ': ' . number_format((int) $r['stock_quantity']), $rows));
    }

    // ---- People and jobs ---------------------------------------------------------------------
    if ($has('\b(customers?|accounts?|users?|staff|employees?|workers?)\b')) {
        if ($has('\bcustomers?\b')) {
            $active = $one("SELECT COUNT(*) FROM users WHERE role = 'customer' AND is_active");
            return shop_count($one("SELECT COUNT(*) FROM users WHERE role = 'customer'"), 'customer account') . ', ' . number_format($active) . ' of them active.';
        }
        $rows = $d->query("SELECT role::text AS role, COUNT(*)::int AS n FROM users WHERE is_active GROUP BY role ORDER BY n DESC")->fetchAll(PDO::FETCH_ASSOC);
        return shop_count(array_sum(array_column($rows, 'n')), 'active account') . ":\n"
            . implode("\n", array_map(static fn($r) => '- ' . ucfirst(str_replace('_', ' ', $r['role'])) . ': ' . $r['n'], $rows));
    }
    if ($has('\b(jobs?|production|workshop|repairs?)\b')) {
        $rows = $d->query("SELECT status::text AS status, COUNT(*)::int AS n FROM orders WHERE business = 'upholstery' AND status IN ('pending', 'approved', 'in_progress', 'failed') GROUP BY status")->fetchAll(PDO::FETCH_ASSOC);
        return $rows
            ? "Workshop jobs not finished:\n" . implode("\n", array_map(static fn($r) => '- ' . ucfirst(str_replace('_', ' ', $r['status'])) . ': ' . $r['n'], $rows))
            : 'There are no unfinished workshop jobs.';
    }
    if ($has('\b(deliver\w*|trips?)\b')) {
        $n = $one("SELECT COUNT(*) FROM deliveries WHERE status IN ('pending', 'scheduled', 'out_for_delivery')");
        return $n > 0 ? shop_count($n, 'delivery is', 'deliveries are') . ' not finished yet.' : 'There are no open deliveries.';
    }

    // ---- Sales -----------------------------------------------------------------------------------
    if ($period || $has('\b(revenue|sales|sold|sell|earn\w*|income|orders?|rentals?|upholstery|dahab|aria|benta|kita|halin|money)\b')) {
        [$from, $to, $when] = $period ?? [date('Y-m-01', strtotime('first day of -11 month')), date('Y-m-d'), 'in the last 12 months'];
        $s = shop_sales($d, $from, $to);
        if ((int) $s['orders'] === 0) {
            $last = $d->query("SELECT MAX(created_at)::date::text FROM orders WHERE status IN ('complete', 'returned')")->fetchColumn();
            return 'No finished orders ' . $when . '.' . ($last ? ' The latest one was on ' . date('F j, Y', strtotime($last)) . '.' : '');
        }
        return '**' . shop_peso($s['total']) . '** ' . $when . ', from ' . shop_count((int) $s['orders'], 'finished order') . ".\n"
            . '- Rentals: ' . shop_peso($s['rental']) . "\n- Upholstery: " . shop_peso($s['upholstery']);
    }
    return null;
}
