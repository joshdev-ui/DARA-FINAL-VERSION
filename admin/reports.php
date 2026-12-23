<?php
// Reports for management: monthly sales, rentals, payments, appointments, inventory, damage penalties.
// Access: admin + sales staff + inventory staff (inventory-scoped).
// Print button uses the browser's print dialog (print CSS hides site chrome and expands all sections).
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_role('admin', 'sales_staff', 'inventory_staff');
$me = current_user();
$isInventory = $me['role'] === 'inventory_staff';
$title = 'Reports';

// ---- Optional date range filter (?from=YYYY-MM-DD&to=YYYY-MM-DD) ------------
$todayStr = date('Y-m-d');
$rawFrom = trim((string) ($_GET['from'] ?? ''));
$rawTo   = trim((string) ($_GET['to'] ?? ''));
$dateOk  = static fn(string $s): bool => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $s) && strtotime($s) !== false;

$fromDate = $dateOk($rawFrom) ? $rawFrom : '';
$toDate   = $dateOk($rawTo)   ? $rawTo   : '';
if ($fromDate !== '' && $toDate === '') {
    $toDate = $todayStr;
} elseif ($toDate !== '' && $fromDate === '') {
    $fromDate = date('Y-m-d', strtotime($toDate . ' -30 days'));
}
if ($fromDate !== '' && $toDate !== '' && $fromDate > $toDate) {
    [$fromDate, $toDate] = [$toDate, $fromDate];
}
$hasRange = ($fromDate !== '' && $toDate !== '');
$rangeParams = $hasRange ? ['from_d' => $fromDate, 'to_d' => $toDate] : [];
$rangeQuerySuffix = $hasRange ? '&from=' . urlencode($fromDate) . '&to=' . urlencode($toDate) : '';
$rangeLabel = $hasRange
    ? date('M j, Y', strtotime($fromDate)) . ' - ' . date('M j, Y', strtotime($toDate))
    : 'All time (sales: last 12 months)';
$rangeFileTag = $hasRange
    ? str_replace('-', '', $fromDate) . '_to_' . str_replace('-', '', $toDate)
    : date('Ymd');

$d = db();
$queryAll = static function (string $sql, array $params = []) use ($d): array {
    if (!$params) {
        return $d->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
    $st = $d->prepare($sql);
    $st->execute($params);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$queryOne = static function (string $sql, array $params = []) use ($d): array {
    if (!$params) {
        return $d->query($sql)->fetch(PDO::FETCH_ASSOC) ?: [];
    }
    $st = $d->prepare($sql);
    $st->execute($params);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
};

// ---- CSV export: ?export=sales|inventory|appointments|payments|rentals|damage -------
$export = $_GET['export'] ?? '';
// Inventory staff may only export inventory-related reports.
if ($isInventory && !in_array($export, ['inventory', 'damage'], true)) {
    $export = '';
}
if (in_array($export, ['sales', 'inventory', 'appointments', 'payments', 'rentals', 'damage'], true)) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="dara_' . $export . '_' . $rangeFileTag . '.csv"');
    $out = fopen('php://output', 'w');
    $emit = function (array $header, array $rows) use ($out) {
        // A text cell starting with = + - @ would run as a formula in Excel or
        // LibreOffice, so those get a leading apostrophe. Numbers stay numbers.
        $cell = static fn($v) => $v === null || is_numeric($v)
            ? (string) ($v ?? '')
            : preg_replace('/^(\s*[=+\-@])/', "'$1", (string) $v);
        fputcsv($out, $header, ',', '"', '\\');
        foreach ($rows as $r) {
            fputcsv($out, array_map($cell, array_values($r)), ',', '"', '\\');
        }
    };
    switch ($export) {
        case 'sales':
            $where = "o.status IN ('complete','returned')" . ($hasRange ? " AND o.created_at >= :from_d::date AND o.created_at < (:to_d::date + interval '1 day')" : '');
            $emit(['Month', 'Business', 'Orders', 'Pieces', 'Revenue'],
                $queryAll("SELECT to_char(date_trunc('month', o.created_at), 'YYYY-MM') AS m, o.business, COUNT(DISTINCT o.id)::int AS orders, SUM(oi.quantity)::int AS pieces, SUM(oi.subtotal) AS revenue FROM orders o JOIN order_items oi ON oi.order_id = o.id WHERE {$where} GROUP BY 1, 2 ORDER BY 1 DESC", $rangeParams));
            break;
        case 'inventory':
            $emit(['Item', 'Business', 'Type', 'Stock', 'Reorder level', 'Status'],
                $queryAll("SELECT name, business, item_type, stock_quantity, reorder_level, CASE WHEN stock_quantity <= reorder_level THEN 'RESTOCK' ELSE 'OK' END AS status FROM items WHERE is_available = TRUE ORDER BY stock_quantity"));
            break;
        case 'appointments':
            $where = $hasRange ? "WHERE a.appointment_date >= :from_d::date AND a.appointment_date < (:to_d::date + interval '1 day')" : '';
            $emit(['Date', 'Customer', 'Request', 'Status', 'Handled by'],
                $queryAll("SELECT to_char(a.appointment_date, 'YYYY-MM-DD HH24:MI') AS d, c.first_name || ' ' || c.last_name AS customer, a.customer_request, a.status, COALESCE(h.first_name || ' ' || h.last_name, '') AS handled FROM appointments a JOIN users c ON c.id = a.customer_id LEFT JOIN users h ON h.id = a.handled_by {$where} ORDER BY a.appointment_date DESC", $rangeParams));
            break;
        case 'payments':
            $where = $hasRange ? "WHERE p.paid_at >= :from_d::date AND p.paid_at < (:to_d::date + interval '1 day')" : '';
            $emit(['Paid at', 'Customer', 'Type', 'Method', 'Amount', 'Receipt', 'Gateway'],
                $queryAll("SELECT to_char(p.paid_at, 'YYYY-MM-DD HH24:MI') AS paid, c.first_name || ' ' || c.last_name AS customer, p.payment_type, p.payment_method, p.amount, p.receipt_number, p.gateway FROM payments p JOIN transactions t ON t.id = p.transaction_id JOIN orders o ON o.id = t.order_id JOIN users c ON c.id = o.customer_id {$where} ORDER BY p.paid_at DESC", $rangeParams));
            break;
        case 'rentals':
            $where = $hasRange ? "WHERE r.created_at >= :from_d::date AND r.created_at < (:to_d::date + interval '1 day')" : '';
            $emit(['Start', 'End', 'Customer', 'Items', 'Status', 'Total'],
                $queryAll("SELECT r.start_date, r.end_date, c.first_name || ' ' || c.last_name AS customer, (SELECT string_agg(ri.quantity || 'x ' || i.name, ', ') FROM reservation_items ri JOIN items i ON i.id = ri.item_id WHERE ri.reservation_id = r.id) AS items, r.status, r.total_cost FROM reservations r JOIN users c ON c.id = r.customer_id {$where} ORDER BY r.created_at DESC", $rangeParams));
            break;
        case 'damage':
            if ($hasRange) {
                $emit(['Item', 'Damaged units', 'Penalty (selected period)'],
                    $queryAll("SELECT i.name, SUM(ri.quantity_damaged)::int AS damaged, (SELECT COALESCE(SUM(t.damage_penalty), 0) FROM transactions t WHERE t.created_at >= :from_d::date AND t.created_at < (:to_d::date + interval '1 day')) AS penalty FROM reservation_items ri JOIN reservations r ON r.id = ri.reservation_id JOIN items i ON i.id = ri.item_id WHERE ri.quantity_damaged > 0 AND r.created_at >= :from_d::date AND r.created_at < (:to_d::date + interval '1 day') GROUP BY i.name ORDER BY damaged DESC", $rangeParams));
            } else {
                $emit(['Item', 'Damaged units', 'Penalty (all time)'],
                    $queryAll("SELECT i.name, SUM(ri.quantity_damaged)::int AS damaged, (SELECT COALESCE(SUM(damage_penalty), 0) FROM transactions) AS penalty FROM reservation_items ri JOIN items i ON i.id = ri.item_id WHERE ri.quantity_damaged > 0 GROUP BY i.name ORDER BY damaged DESC"));
            }
            break;
    }
    fclose($out);
    exit;
}

// Monthly sales: selected date range or default last 12 complete months,
// split by business so Dahab's Upholstery and Aria Aeshia Rentals report apart.
$salesDateWhere = $hasRange
    ? "o.created_at >= :from_d::date AND o.created_at < (:to_d::date + interval '1 day')"
    : "o.created_at < date_trunc('month', now()) AND o.created_at >= date_trunc('month', now()) - interval '12 months'";

$monthlyByBiz = $queryAll(
    "SELECT to_char(date_trunc('month', o.created_at), 'YYYY-MM') AS m,
            o.business,
            COUNT(DISTINCT o.id)::int AS orders,
            SUM(oi.quantity)::int AS pieces,
            COALESCE(SUM(oi.subtotal), 0)::float AS revenue
       FROM orders o JOIN order_items oi ON oi.order_id = o.id
      WHERE o.status IN ('complete', 'returned')
        AND {$salesDateWhere}
      GROUP BY 1, 2 ORDER BY 1 DESC",
    $rangeParams
);

// One row per month, with the two shops side by side.
$none = ['orders' => 0, 'pieces' => 0, 'revenue' => 0.0];
$monthly = [];
$sum = ['rental' => $none, 'upholstery' => $none];
foreach ($monthlyByBiz as $r) {
    $monthly[$r['m']] ??= ['rental' => $none, 'upholstery' => $none];
    foreach ($none as $key => $_) {
        $monthly[$r['m']][$r['business']][$key] = $r[$key];
        $sum[$r['business']][$key] += $r[$key];
    }
}
$salesTotal  = $sum['rental']['revenue'] + $sum['upholstery']['revenue'];
$salesOrders = $sum['rental']['orders'] + $sum['upholstery']['orders'];

$allItems = $d->query(
    'SELECT name, business, item_type, stock_quantity, reorder_level
       FROM items
      WHERE is_available = TRUE
      ORDER BY (stock_quantity::float / GREATEST(reorder_level, 1)) ASC, stock_quantity ASC'
)->fetchAll(PDO::FETCH_ASSOC);

$lowItems = $d->query(
    'SELECT name, stock_quantity, reorder_level FROM items
      WHERE stock_quantity <= reorder_level AND is_available = TRUE AND is_preview = FALSE
      ORDER BY stock_quantity'
)->fetchAll(PDO::FETCH_ASSOC);

$lowMats = $d->query(
    'SELECT name, unit, stock_quantity, reorder_level FROM materials
      WHERE stock_quantity <= reorder_level AND is_active = TRUE
      ORDER BY stock_quantity'
)->fetchAll(PDO::FETCH_ASSOC);

$damage = $queryOne(
    'SELECT COALESCE(SUM(t.damage_penalty), 0)::float AS total,
            COUNT(*) FILTER (WHERE t.damage_penalty > 0)::int AS charged_bills
       FROM transactions t'
    . ($hasRange ? " WHERE t.created_at >= :from_d::date AND t.created_at < (:to_d::date + interval '1 day')" : ''),
    $rangeParams
);

$topDamaged = $queryAll(
    'SELECT i.name, SUM(ri.quantity_damaged)::int AS damaged
       FROM reservation_items ri
       JOIN reservations r ON r.id = ri.reservation_id
       JOIN items i ON i.id = ri.item_id
      WHERE ri.quantity_damaged > 0'
    . ($hasRange ? " AND r.created_at >= :from_d::date AND r.created_at < (:to_d::date + interval '1 day')" : '')
    . ' GROUP BY i.name HAVING SUM(ri.quantity_damaged) > 0
      ORDER BY damaged DESC LIMIT 5',
    $rangeParams
);
// Inventory movement (selected date range or this year)
$movDateWhere = $hasRange
    ? "l.created_at >= :from_d::date AND l.created_at < (:to_d::date + interval '1 day')"
    : "l.created_at >= date_trunc('year', now())";
$movements = $queryAll(
    "SELECT i.name,
            COALESCE(SUM(l.quantity_change) FILTER (WHERE l.change_type = 'restock'), 0)::int AS restocked,
            COALESCE(SUM(l.quantity_change) FILTER (WHERE l.change_type = 'sale'), 0)::int AS sold,
            COALESCE(SUM(l.quantity_change) FILTER (WHERE l.change_type = 'rental_out'), 0)::int AS rented_out,
            COALESCE(SUM(l.quantity_change) FILTER (WHERE l.change_type = 'return'), 0)::int AS returned,
            COALESCE(SUM(l.quantity_change) FILTER (WHERE l.change_type = 'adjustment'), 0)::int AS adjusted
       FROM inventory_logs l JOIN items i ON i.id = l.item_id
      WHERE {$movDateWhere}
      GROUP BY i.name ORDER BY i.name",
    $rangeParams
);

// Material usage
$matJoinDate = $hasRange
    ? " AND l.created_at >= :from_d::date AND l.created_at < (:to_d::date + interval '1 day')"
    : '';
$matUse = $queryAll(
    "SELECT m.name, m.unit,
            COALESCE(SUM(l.quantity_change) FILTER (WHERE l.change_type = 'used_in_service'), 0)::float AS used,
            COALESCE(SUM(l.quantity_change) FILTER (WHERE l.change_type = 'restock'), 0)::float AS restocked,
            COALESCE(SUM(l.quantity_change) FILTER (WHERE l.change_type = 'waste'), 0)::float AS wasted
       FROM materials m LEFT JOIN material_logs l ON l.material_id = m.id{$matJoinDate}
      WHERE m.is_active = TRUE GROUP BY m.id, m.name, m.unit ORDER BY m.name",
    $rangeParams
);

// Appointment report
$apptDateWhere = $hasRange
    ? "WHERE appointment_date >= :from_d::date AND appointment_date < (:to_d::date + interval '1 day')"
    : '';
$apptStats = $queryAll("SELECT status, COUNT(*)::int AS n FROM appointments {$apptDateWhere} GROUP BY status", $rangeParams);
$apptBy = [];
$apptTotal = 0;
foreach ($apptStats as $a) {
    $apptBy[$a['status']] = (int) $a['n'];
    $apptTotal += (int) $a['n'];
}
$recentApptWhere = $hasRange
    ? "WHERE a.appointment_date >= :from_d::date AND a.appointment_date < (:to_d::date + interval '1 day')"
    : '';
$recentAppts = $queryAll(
    "SELECT a.appointment_date, a.status, a.customer_request,
            c.first_name || ' ' || c.last_name AS customer
       FROM appointments a JOIN users c ON c.id = a.customer_id
      {$recentApptWhere}
      ORDER BY a.appointment_date DESC LIMIT 25",
    $rangeParams
);

// Payment report (sales + admin)
$payDateWhere = $hasRange
    ? "AND paid_at >= :from_d::date AND paid_at < (:to_d::date + interval '1 day')"
    : '';
$payTotals = $queryAll(
    "SELECT payment_method, COUNT(*)::int AS n, COALESCE(SUM(amount), 0)::float AS total
       FROM payments WHERE status = 'succeeded' {$payDateWhere}
      GROUP BY payment_method ORDER BY total DESC",
    $rangeParams
);
$payGrand = 0.0;
$payCount = 0;
foreach ($payTotals as $pt) {
    $payGrand += (float) $pt['total'];
    $payCount += (int) $pt['n'];
}

// Rental report (sales + admin)
$rentalDateWhere = $hasRange
    ? "WHERE created_at >= :from_d::date AND created_at < (:to_d::date + interval '1 day')"
    : '';
$rentalStats = $queryAll(
    "SELECT status, COUNT(*)::int AS n, COALESCE(SUM(total_cost), 0)::float AS total
       FROM reservations {$rentalDateWhere} GROUP BY status ORDER BY total DESC",
    $rangeParams
);
$rentalGrand = 0.0;
$rentalCount = 0;
foreach ($rentalStats as $rs) {
    $rentalGrand += (float) $rs['total'];
    $rentalCount += (int) $rs['n'];
}

// Peso amount without ".00".
$peso = static fn($n): string => '₱' . number_format((float) $n, fmod((float) $n, 1.0) == 0.0 ? 0 : 2);
$short = static fn(float $v): string => $v >= 1000000 ? '₱' . number_format($v / 1000000, 2) . 'M' : ($v >= 100000 ? '₱' . number_format($v / 1000) . 'k' : '₱' . number_format($v));
$num = static fn($n): string => rtrim(rtrim(number_format((float) $n, 2), '0'), '.');

// Print and download links beside a section title. Each section can be printed alone.
$tools = static function (string $section, ?string $export, string $range): string {
    return '<div class="page-actions no-print"><button type="button" class="text-link report-print-btn" data-print-section="' . $section . '">' . icon_printer(17) . '<span>Print</span></button>'
        . ($export ? '<a class="text-link" href="' . url('/admin/reports.php?export=' . $export . $range) . '">' . icon_download(17) . '<span>Excel</span></a>' : '') . '</div>';
};
$inPeriod = $hasRange ? ', ' . $rangeLabel : '';

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>

<div class="admin-shell dash reports">
    <div class="print-only print-masthead">
        <div class="print-masthead-brand">
            <img class="print-masthead-logo" src="<?= url('/assets/brand/dara-logo.png') ?>" alt="DARA" width="500" height="500">
            <div>
                <h1 id="printTitle">Full report</h1>
                <p class="print-masthead-sub">Dahab&rsquo;s Upholstery Shop and Aria Aeshia Rental Service</p>
            </div>
        </div>
        <dl class="print-masthead-meta">
            <div><dt>Made on</dt><dd><?= date('F j, Y, g:i A') ?></dd></div>
            <div><dt>Period</dt><dd id="printPeriod"<?= $hasRange ? '' : ' data-sales="Last 12 months" data-inventory="Today" data-other="All time"' ?>><?= e($rangeLabel) ?></dd></div>
            <div><dt>Prepared by</dt><dd><?= e(trim(($me['first_name'] ?? '') . ' ' . ($me['last_name'] ?? '')) ?: 'Staff') ?></dd></div>
        </dl>
    </div>

    <div class="page-top no-print">
        <h1>Reports</h1>
        <div class="page-actions">
            <button class="btn dash-solid" type="button" data-print><?= icon_printer(18) ?><span id="reportPrintLabel">Print full report</span></button>
        </div>
    </div>

    <?php
        $presets = [
            'All time'       => null,
            'This month'     => date('Y-m-01'),
            'Last 30 days'   => date('Y-m-d', strtotime('-29 days')),
            'This year'      => date('Y-01-01'),
            'Last 12 months' => date('Y-m-d', strtotime('-1 year +1 day')),
        ];
    ?>
    <div class="page-filters no-print">
        <nav class="dash-tabs" aria-label="Period">
            <?php foreach ($presets as $word => $from):
                $on = $from === null ? !$hasRange : ($hasRange && $fromDate === $from && $toDate === $todayStr);
            ?>
                <a href="<?= url('/admin/reports.php' . ($from ? '?from=' . $from . '&to=' . $todayStr : '')) ?>"<?= $on ? ' class="active" aria-current="page"' : '' ?>><?= $word ?></a>
            <?php endforeach; ?>
        </nav>
        <form method="get" action="<?= url('/admin/reports.php') ?>" class="page-tools date-range" aria-label="Other period">
            <label>From <input type="date" name="from" value="<?= e($fromDate) ?>" max="<?= e($todayStr) ?>"></label>
            <label>To <input type="date" name="to" value="<?= e($toDate) ?>" max="<?= e($todayStr) ?>"></label>
            <button type="submit" class="text-link">Show</button>
        </form>
    </div>

    <?php
        $lowTotal = count($lowItems) + count($lowMats);
        $figures = $isInventory
            ? [
                [icon_package(24), count($allItems), 'Items'],
                [icon_alert_circle(24), count($lowItems), 'Items low on stock'],
                [icon_layers(24), count($matUse), 'Materials'],
                [icon_alert_circle(24), count($lowMats), 'Materials low on stock'],
            ]
            : [
                [icon_trending_up(24), $short($salesTotal), $hasRange ? 'Sales' : 'Sales, last 12 months'],
                [icon_wallet(24), $short($payGrand), 'Payments'],
                [icon_calendar_days(24), number_format($rentalCount), 'Rental bookings'],
                [icon_package(24), $lowTotal, 'Low stock'],
                [icon_alert_circle(24), $short((float) $damage['total']), 'Damage charges'],
            ];
    ?>
    <section class="dash-figures" aria-label="Summary">
        <?php foreach ($figures as [$icon, $value, $word]): ?>
            <div><?= $icon ?><strong><?= $value ?></strong><span><?= $word ?></span></div>
        <?php endforeach; ?>
    </section>

    <div class="page-filters no-print">
        <div class="dash-tabs" id="reportSectionTabs" role="tablist" aria-label="Section">
            <?php foreach (['all' => 'All'] + ($isInventory ? ['inventory' => 'Stock'] : ['sales' => 'Sales', 'finance' => 'Rentals and payments', 'appointments' => 'Appointments', 'inventory' => 'Stock', 'damage' => 'Damage']) as $key => $word): ?>
                <button type="button" class="report-tab<?= $key === 'all' ? ' active' : '' ?>" data-report-tab="<?= $key ?>" role="tab" aria-selected="<?= $key === 'all' ? 'true' : 'false' ?>"><?= $word ?></button>
            <?php endforeach; ?>
        </div>
        <div class="page-tools"><?= staff_search('Search the tables', 'id="reportRowFilter"') ?></div>
    </div>

    <?php if (!$isInventory): ?>
        <section class="report-part" data-report-section="sales">
            <div class="dash-head">
                <h2><?= icon_bar_chart_3(22) ?>Sales<?= $hasRange ? e($inPeriod) : ', last 12 months' ?></h2>
                <?= $tools('sales', 'sales', $rangeQuerySuffix) ?>
            </div>
            <?php if (!$monthly): ?>
                <p class="page-empty">No finished orders in this period.</p>
            <?php else:
                $top = max(array_map(static fn($m) => $m['rental']['revenue'] + $m['upholstery']['revenue'], $monthly)) ?: 1;
                $mag = 10 ** floor(log10($top));
                foreach ([1, 2, 4, 6, 8, 10] as $k) { if ($k * $mag >= $top) { $axis = $k * $mag; break; } }
            ?>
                <div class="dash-legend">
                    <span><i class="swatch swatch-rental"></i>Rentals <b><?= $peso($sum['rental']['revenue']) ?></b></span>
                    <span><i class="swatch swatch-uph"></i>Upholstery <b><?= $peso($sum['upholstery']['revenue']) ?></b></span>
                </div>
                <div class="col-chart" aria-hidden="true">
                    <div class="col-axis"><?php for ($g = 4; $g >= 0; $g--): ?><span><?= $axis * $g / 4 >= 1000 ? '₱' . $num($axis * $g / 4000) . 'k' : '₱' . $num($axis * $g / 4) ?></span><?php endfor; ?></div>
                    <div class="col-bars">
                        <?php foreach (array_reverse($monthly, true) as $m => $row): $tot = $row['rental']['revenue'] + $row['upholstery']['revenue']; ?>
                            <div class="col">
                                <div class="col-stack">
                                    <i class="is-uph" style="height:<?= round($row['upholstery']['revenue'] / $axis * 100, 2) ?>%"></i>
                                    <i class="is-rental" style="height:<?= round($row['rental']['revenue'] / $axis * 100, 2) ?>%"></i>
                                    <span class="col-tip"><b><?= date('F Y', strtotime($m . '-01')) ?></b>Rentals <?= $peso($row['rental']['revenue']) ?><br>Upholstery <?= $peso($row['upholstery']['revenue']) ?><br>Total <?= $peso($tot) ?></span>
                                </div>
                                <span class="col-name"><?= date('M', strtotime($m . '-01')) ?></span>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>

                <div class="wide-table is-sales">
                <table class="plain-table num-table filterable-table">
                    <thead>
                        <tr class="group-row"><th></th><th colspan="3"><span>Rentals</span></th><th colspan="3"><span>Upholstery</span></th><th></th></tr>
                        <tr><th>Month</th><th class="num">Orders</th><th class="num">Pieces</th><th class="num">Sales</th><th class="num">Orders</th><th class="num">Pieces</th><th class="num">Sales</th><th class="num">Total sales</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($monthly as $m => $row): ?>
                        <tr>
                            <td><b><?= date('F Y', strtotime($m . '-01')) ?></b></td>
                            <?php foreach (['rental', 'upholstery'] as $biz): ?>
                                <td class="num"><?= number_format($row[$biz]['orders']) ?></td><td class="num"><?= number_format($row[$biz]['pieces']) ?></td><td class="num"><?= $peso($row[$biz]['revenue']) ?></td>
                            <?php endforeach; ?>
                            <td class="num"><b><?= $peso($row['rental']['revenue'] + $row['upholstery']['revenue']) ?></b></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <th>Total</th>
                            <?php foreach (['rental', 'upholstery'] as $biz): ?>
                                <th class="num"><?= number_format($sum[$biz]['orders']) ?></th><th class="num"><?= number_format($sum[$biz]['pieces']) ?></th><th class="num"><?= $peso($sum[$biz]['revenue']) ?></th>
                            <?php endforeach; ?>
                            <th class="num"><?= $peso($salesTotal) ?></th>
                        </tr>
                    </tfoot>
                </table>
                </div>
            <?php endif; ?>
        </section>

        <div class="report-two" data-report-section="finance">
            <section>
                <div class="dash-head"><h2><?= icon_calendar_days(22) ?>Rentals</h2><?= $tools('finance', 'rentals', $rangeQuerySuffix) ?></div>
                <table class="plain-table num-table filterable-table">
                    <thead><tr><th>Status</th><th class="num">Bookings</th><th class="num">Value</th></tr></thead>
                    <tbody>
                        <?php foreach ($rentalStats as $rs): ?>
                        <tr><td><?= staff_state($rs['status']) ?></td><td class="num"><?= number_format((int) $rs['n']) ?></td><td class="num"><b><?= $peso($rs['total']) ?></b></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th>Total</th><th class="num"><?= number_format($rentalCount) ?></th><th class="num"><?= $peso($rentalGrand) ?></th></tr></tfoot>
                </table>
            </section>
            <section>
                <div class="dash-head"><h2><?= icon_wallet(22) ?>Payments</h2><?= $tools('finance', 'payments', $rangeQuerySuffix) ?></div>
                <table class="plain-table num-table filterable-table">
                    <thead><tr><th>Paid by</th><th class="num">Payments</th><th class="num">Share</th><th class="num">Amount</th></tr></thead>
                    <tbody>
                        <?php foreach ($payTotals as $pt): ?>
                        <tr>
                            <td><b><?= strtolower($pt['payment_method']) === 'gcash' ? 'GCash' : label($pt['payment_method']) ?></b></td>
                            <td class="num"><?= number_format((int) $pt['n']) ?></td>
                            <td class="num"><?= $payGrand > 0 ? round((float) $pt['total'] / $payGrand * 100, 1) : 0 ?>%</td>
                            <td class="num"><b><?= $peso($pt['total']) ?></b></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot><tr><th>Total</th><th class="num"><?= number_format($payCount) ?></th><th class="num">100%</th><th class="num"><?= $peso($payGrand) ?></th></tr></tfoot>
                </table>
            </section>
        </div>

        <section class="report-part" data-report-section="appointments">
            <div class="dash-head"><h2><?= icon_clock_3(22) ?>Appointments</h2><?= $tools('appointments', 'appointments', $rangeQuerySuffix) ?></div>
            <?php if (!$recentAppts): ?>
                <p class="page-empty">No appointments in this period.</p>
            <?php else: ?>
                <p class="report-line"><?php foreach (['pending', 'approved', 'completed', 'cancelled'] as $st): ?><span><?= staff_state($st) ?> <b><?= $apptBy[$st] ?? 0 ?></b></span><?php endforeach; ?></p>
                <table class="plain-table filterable-table">
                    <thead><tr><th>When</th><th>Customer</th><th>Request</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php foreach ($recentAppts as $a): ?>
                        <tr>
                            <td class="nowrap"><?= date('M j, Y, g:i A', strtotime($a['appointment_date'])) ?></td>
                            <td><b><?= e($a['customer']) ?></b></td>
                            <td class="wide"><?= e(mb_strimwidth($a['customer_request'], 0, 110, '...')) ?></td>
                            <td class="state-cell"><?= staff_state($a['status']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <section class="report-part" data-report-section="inventory">
        <div class="dash-head"><h2><?= icon_package(22) ?>Stock today</h2><?= $tools('inventory', 'inventory', '') ?></div>
        <table class="plain-table num-table filterable-table">
            <thead><tr><th>Item</th><th class="num">In stock</th><th class="num">Minimum</th><th></th></tr></thead>
            <tbody>
                <?php foreach ($allItems as $i): $low = (int) $i['stock_quantity'] <= (int) $i['reorder_level']; ?>
                <tr>
                    <td><b><?= e($i['name']) ?></b></td>
                    <td class="num"><?= number_format((int) $i['stock_quantity']) ?></td>
                    <td class="num"><?= number_format((int) $i['reorder_level']) ?></td>
                    <td class="state-cell"><?= $low ? staff_state('low', 'Restock') : staff_state('ok', 'Enough') ?></td>
                </tr>
                <?php endforeach; ?>
                <?php foreach ($lowMats as $lm): ?>
                <tr>
                    <td><b><?= e($lm['name']) ?></b> (material)</td>
                    <td class="num"><?= e(staff_amount($lm['stock_quantity'], $lm['unit'])) ?></td>
                    <td class="num"><?= e(staff_amount($lm['reorder_level'], $lm['unit'])) ?></td>
                    <td class="state-cell"><?= staff_state('low', 'Restock') ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </section>

    <div class="report-two" data-report-section="inventory">
        <section>
            <div class="dash-head"><h2><?= icon_refresh_cw(22) ?>Items in and out<?= $hasRange ? '' : ' this year' ?></h2></div>
            <?php if (!$movements): ?>
                <p class="page-empty">Nothing moved in this period.</p>
            <?php else: ?>
            <div class="wide-table">
            <table class="plain-table num-table filterable-table">
                <thead><tr><th>Item</th><th class="num">Added</th><th class="num">Sold</th><th class="num">Rented</th><th class="num">Returned</th><th class="num">Corrected</th></tr></thead>
                <tbody>
                    <?php foreach ($movements as $m): ?>
                    <tr><td><b><?= e($m['name']) ?></b></td><?php foreach (['restocked', 'sold', 'rented_out', 'returned', 'adjusted'] as $k): ?><td class="num"><?= number_format($k === 'adjusted' ? (int) $m[$k] : abs((int) $m[$k])) ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </section>
        <section>
            <div class="dash-head"><h2><?= icon_layers(22) ?>Materials used</h2></div>
            <div class="wide-table">
            <table class="plain-table num-table filterable-table">
                <thead><tr><th>Material</th><th class="num">Used</th><th class="num">Added</th><th class="num">Wasted</th></tr></thead>
                <tbody>
                    <?php foreach ($matUse as $mu): ?>
                    <tr><td><b><?= e($mu['name']) ?></b></td><?php foreach (['used', 'restocked', 'wasted'] as $k): ?><td class="num"><?= e(staff_amount(abs((float) $mu[$k]), $mu['unit'])) ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        </section>
    </div>

    <?php if (!$isInventory): ?>
        <section class="report-part" data-report-section="damage">
            <div class="dash-head"><h2><?= icon_alert_circle(22) ?>Damage</h2><?= $tools('damage', 'damage', $rangeQuerySuffix) ?></div>
            <p class="report-line"><span>Charged <b><?= $peso($damage['total']) ?></b></span><span>Bills with a charge <b><?= number_format((int) $damage['charged_bills']) ?></b></span></p>
            <?php if (!$topDamaged): ?>
                <p class="page-empty">No damaged items in this period.</p>
            <?php else: ?>
                <table class="plain-table num-table filterable-table">
                    <thead><tr><th>Most damaged</th><th class="num">Pieces</th></tr></thead>
                    <tbody>
                        <?php foreach ($topDamaged as $td): ?>
                        <tr><td><b><?= e($td['name']) ?></b></td><td class="num"><?= number_format((int) $td['damaged']) ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>
    <?php endif; ?>
</div>

<?php require __DIR__ . '/../partials/foot.php'; ?>
