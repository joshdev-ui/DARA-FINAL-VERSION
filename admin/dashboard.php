<?php
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
$me = require_role('admin');
$title = 'Dashboard';

// Update demand forecast on demand.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (($_POST['action'] ?? '') === 'run_forecast') {
        $py = (defined('PYTHON_BIN') && PYTHON_BIN !== '') ? PYTHON_BIN : 'python';
        $cmd = escapeshellcmd($py) . ' ' . escapeshellarg(dirname(__DIR__) . '/ai/forecast.py') . ' 2>&1';
        exec($cmd, $out, $code);
        if ($code === 0) {
            flash_set('ok', 'Demand forecast updated using your latest sales and rental history.');
        } else {
            flash_set('error', 'Could not update the forecast right now. Please try again in a moment.');
        }
    }
    redirect('/admin/dashboard.php');
}

$d = db();

// Lightweight JSON endpoint for arbitrary Custom Calendar ranges.
if (($_GET['ajax'] ?? '') === 'financial') {
    header('Content-Type: application/json; charset=utf-8');
    $from = $_GET['from'] ?? '';
    $to   = $_GET['to'] ?? '';
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid date range.']);
        exit;
    }
    $stmt = $d->prepare(
        "SELECT o.created_at::date::text AS d,
                COALESCE(SUM(oi.subtotal) FILTER (WHERE o.business = 'rental'), 0)::float AS rental_rev,
                COALESCE(SUM(oi.subtotal) FILTER (WHERE o.business = 'upholstery'), 0)::float AS uph_rev,
                COALESCE(SUM(oi.subtotal), 0)::float AS total_rev,
                COUNT(DISTINCT o.id) FILTER (WHERE o.business = 'rental')::int AS rental_orders,
                COUNT(DISTINCT o.id) FILTER (WHERE o.business = 'upholstery')::int AS uph_orders,
                COUNT(DISTINCT o.id)::int AS total_orders
           FROM orders o
           JOIN order_items oi ON oi.order_id = o.id
          WHERE o.status IN ('complete', 'returned')
            AND o.created_at >= (:from_d::date)
            AND o.created_at <  (:to_d::date + interval '1 day')
          GROUP BY 1
          ORDER BY 1 ASC"
    );
    $stmt->execute(['from_d' => $from, 'to_d' => $to]);
    echo json_encode([
        'from' => $from,
        'to'   => $to,
        'days' => $stmt->fetchAll(PDO::FETCH_ASSOC),
    ]);
    exit;
}

// ---- Counters -----------------------------------------------------------------
$pendingRes   = (int) $d->query("SELECT COUNT(*) FROM reservations WHERE status = 'pending'")->fetchColumn();
$pendingAppts = (int) $d->query("SELECT COUNT(*) FROM appointments WHERE status = 'pending'")->fetchColumn();
$lowStock     = (int) $d->query('SELECT COUNT(*) FROM items WHERE stock_quantity <= reorder_level AND is_available = TRUE AND is_preview = FALSE')->fetchColumn()
              + (int) $d->query('SELECT COUNT(*) FROM materials WHERE stock_quantity <= reorder_level AND is_active = TRUE')->fetchColumn();

$paid = $d->query(
    "SELECT COALESCE(SUM(amount_paid), 0)::float AS collected,
            COALESCE(SUM(balance_due) FILTER (WHERE payment_status IN ('unpaid', 'partial') AND order_id NOT IN (SELECT id FROM orders WHERE status IN ('cancelled', 'failed'))), 0)::float AS unpaid
       FROM transactions"
)->fetch(PDO::FETCH_ASSOC);

$orderStatusRows = $d->query('SELECT status, COUNT(*)::int AS n FROM orders GROUP BY status ORDER BY n DESC')->fetchAll(PDO::FETCH_ASSOC);
$totalOrders = array_sum(array_column($orderStatusRows, 'n'));

// ---- Revenue & order trend by business (daily + 1Y monthly baseline) --------
$dailySeries = $d->query(
    "SELECT o.created_at::date::text AS d,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE o.business = 'rental'), 0)::float AS rental_rev,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE o.business = 'upholstery'), 0)::float AS uph_rev,
            COALESCE(SUM(oi.subtotal), 0)::float AS total_rev,
            COUNT(DISTINCT o.id) FILTER (WHERE o.business = 'rental')::int AS rental_orders,
            COUNT(DISTINCT o.id) FILTER (WHERE o.business = 'upholstery')::int AS uph_orders,
            COUNT(DISTINCT o.id)::int AS total_orders
       FROM orders o
       JOIN order_items oi ON oi.order_id = o.id
      WHERE o.status IN ('complete', 'returned')
      GROUP BY 1
      ORDER BY 1 ASC"
)->fetchAll(PDO::FETCH_ASSOC);

$todayStr = date('Y-m-d');
$minHistoryDate = $dailySeries ? $dailySeries[0]['d'] : date('Y-m-d', strtotime('-11 months'));

// Same 12 months as the chart: this month and the 11 before it.
$yearStart = date('Y-m-01', strtotime('first day of -11 month'));
$yearRows  = array_filter($dailySeries, static fn($r) => $r['d'] >= $yearStart && $r['d'] <= $todayStr);
$yearRental = array_sum(array_column($yearRows, 'rental_rev'));
$yearUph    = array_sum(array_column($yearRows, 'uph_rev'));
$yearTotal  = $yearRental + $yearUph;

// ---- Latest AI demand forecast (multi-month horizon) + historical curve -----
$allForecastRows = $d->query(
    "SELECT f.item_id, f.month::text AS month, f.predicted_quantity, f.actual_quantity, f.model_info,
            i.name AS item_name, i.stock_quantity, i.reorder_level, i.business, i.item_type
       FROM demand_forecasts f
       JOIN items i ON i.id = f.item_id
      WHERE f.month >= date_trunc('month', now())::date
      ORDER BY f.month ASC, f.predicted_quantity DESC"
)->fetchAll(PDO::FETCH_ASSOC);

if (!$allForecastRows) {
    $allForecastRows = $d->query(
        "SELECT f.item_id, f.month::text AS month, f.predicted_quantity, f.actual_quantity, f.model_info,
                i.name AS item_name, i.stock_quantity, i.reorder_level, i.business, i.item_type
           FROM demand_forecasts f
           JOIN items i ON i.id = f.item_id
          WHERE f.month = (SELECT MAX(month) FROM demand_forecasts)
          ORDER BY f.predicted_quantity DESC"
    )->fetchAll(PDO::FETCH_ASSOC);
}

$forecastByMonth = [];
foreach ($allForecastRows as $fr) {
    $mKey = substr((string) $fr['month'], 0, 7); // YYYY-MM
    $forecastByMonth[$mKey][] = $fr;
}
$forecastMonthKeys = array_keys($forecastByMonth);
$requestedFMonth = trim((string) ($_GET['fmonth'] ?? ''));
$activeFMonth = ($requestedFMonth !== '' && isset($forecastByMonth[$requestedFMonth]))
    ? $requestedFMonth
    : ($forecastMonthKeys[0] ?? '');
$forecast = $activeFMonth !== '' ? $forecastByMonth[$activeFMonth] : [];

$bookedByItem = [];
if ($forecast) {
    $fMonthStart = (string) $forecast[0]['month'];
    $bookedStmt = $d->prepare(
        "SELECT ri.item_id, COALESCE(SUM(ri.quantity), 0)::int AS booked_qty
           FROM reservation_items ri
           JOIN reservations r ON r.id = ri.reservation_id
          WHERE r.status IN ('pending', 'approved', 'completed')
            AND r.start_date >= (:m_start::date)
            AND r.start_date <  (:m_start::date + interval '1 month')
          GROUP BY ri.item_id"
    );
    $bookedStmt->execute(['m_start' => $fMonthStart]);
    foreach ($bookedStmt->fetchAll(PDO::FETCH_ASSOC) as $br) {
        $bookedByItem[(string) $br['item_id']] = (int) $br['booked_qty'];
    }
}

$fMeta = $forecast ? json_decode((string) $forecast[0]['model_info'], true) : null;
$fSeason = is_array($fMeta['seasonal_context'] ?? null) ? $fMeta['seasonal_context'] : null;
$forecastTs = $forecast ? strtotime((string) $forecast[0]['month']) : false;

// A rental comes back and goes out again, so it is compared by how many times each piece is used.
// An item for sale is gone once sold, so it is compared with the stock left.
$rentalRows = [];
$saleRows = [];
foreach ($forecast as $f) {
    $row = [
        'name'     => $f['item_name'],
        'expected' => (int) ceil((float) $f['predicted_quantity']),
        'booked'   => $bookedByItem[(string) $f['item_id']] ?? 0,
        'stock'    => (int) $f['stock_quantity'],
    ];
    if ($f['item_type'] === 'rental') {
        $row['uses'] = $row['expected'] / max(1, $row['stock']);
        $rentalRows[] = $row;
    } else {
        $saleRows[] = $row;
    }
}
usort($rentalRows, static fn($a, $b) => $b['uses'] <=> $a['uses']);
$maxUses = max([1.0, ...array_column($rentalRows, 'uses')]);

// Short peso amount for the top row, like ₱2.45M.
function short_peso(float $v): string
{
    if ($v >= 1000000) return '₱' . number_format($v / 1000000, 2) . 'M';
    if ($v >= 100000) return '₱' . number_format($v / 1000) . 'k';
    return '₱' . number_format($v);
}

require __DIR__ . '/../partials/head.php';
?>

<div class="admin-shell admin-motion dash has-chat">
    <h1>Dashboard</h1>

    <section class="dash-figures" aria-label="Summary">
        <div><?= icon_trending_up(24) ?><strong class="kpi-value"><?= short_peso($yearTotal) ?></strong><span>Revenue, last 12 months</span></div>
        <div><?= icon_wallet(24) ?><strong class="kpi-value"><?= short_peso((float) $paid['unpaid']) ?></strong><span>Unpaid</span></div>
        <div><?= icon_calendar_days(24) ?><strong class="kpi-value"><?= $pendingRes ?></strong><span>Rental requests</span></div>
        <a href="<?= url('/sales/appointments.php') ?>"><?= icon_hammer(24) ?><strong class="kpi-value"><?= $pendingAppts ?></strong><span>Upholstery bookings</span></a>
        <a href="<?= url('/inventory/items.php') ?>"><?= icon_package(24) ?><strong class="kpi-value"><?= $lowStock ?></strong><span>Low stock</span></a>
    </section>

    <div class="dash-main">
        <section class="dash-revenue">
            <div class="dash-head">
                <h2><?= icon_bar_chart_3(22) ?>Revenue</h2>
                <div class="dash-controls">
                    <div class="dash-tabs" data-chart-metric role="group" aria-label="Show">
                        <button type="button" class="seg-btn active" data-metric="rev">Revenue</button>
                        <button type="button" class="seg-btn" data-metric="orders">Orders</button>
                    </div>
                    <div class="dash-tabs" data-chart-range role="group" aria-label="Period">
                        <button type="button" class="seg-btn" data-range="1w">Week</button>
                        <button type="button" class="seg-btn" data-range="1m">Month</button>
                        <button type="button" class="seg-btn active" data-range="1y">Year</button>
                        <button type="button" class="seg-btn" id="customRangeBtn" data-range="custom" aria-expanded="false" aria-controls="customCalPopover"><span id="customRangeBtnLabel">Custom</span></button>
                    </div>
                </div>
            </div>

            <div class="dash-cal" id="customCalPopover" hidden>
                <div class="dash-cal-top">
                    <div class="dash-tabs">
                        <button type="button" data-cal-preset="mtd">This month</button>
                        <button type="button" data-cal-preset="90d">Last 90 days</button>
                        <button type="button" data-cal-preset="ytd">This year</button>
                        <button type="button" data-cal-preset="all">All time</button>
                    </div>
                    <button type="button" class="dash-icon-btn" id="calCloseBtn" aria-label="Close calendar"><?= icon_x(18) ?></button>
                </div>
                <div class="cal-body">
                    <div class="cal-month-widget">
                        <div class="cal-nav">
                            <button type="button" class="cal-nav-btn" id="calPrevMonth" aria-label="Previous month">&lsaquo;</button>
                            <strong class="cal-month-label" id="calMonthTitle"></strong>
                            <button type="button" class="cal-nav-btn" id="calNextMonth" aria-label="Next month">&rsaquo;</button>
                        </div>
                        <div class="cal-weekdays" aria-hidden="true">
                            <span>Su</span><span>Mo</span><span>Tu</span><span>We</span><span>Th</span><span>Fr</span><span>Sa</span>
                        </div>
                        <div class="cal-days-grid" id="calDaysGrid" role="grid" aria-label="Pick the first and last day"></div>
                    </div>
                    <div class="cal-inputs-side">
                        <label class="cal-field"><span>From</span><input type="date" id="calFromInput" max="<?= e($todayStr) ?>"></label>
                        <label class="cal-field"><span>To</span><input type="date" id="calToInput" max="<?= e($todayStr) ?>"></label>
                        <button type="button" class="btn dash-solid" id="calApplyBtn">Show</button>
                    </div>
                </div>
            </div>

            <div class="dash-legend">
                <span><i class="swatch swatch-rental"></i>Rentals <b id="statRentalVal">₱<?= number_format($yearRental) ?></b></span>
                <span><i class="swatch swatch-uph"></i>Upholstery <b id="statUphVal">₱<?= number_format($yearUph) ?></b></span>
            </div>

            <div class="svg-chart-stage" id="revenueChartStage"
                 data-today="<?= e($todayStr) ?>"
                 data-min-date="<?= e($minHistoryDate) ?>"
                 data-endpoint="<?= e(url('/admin/dashboard.php')) ?>"
                 data-daily="<?= e(json_encode($dailySeries, JSON_HEX_APOS | JSON_HEX_QUOT)) ?>">
                <svg class="analytics-svg" id="revenueChartSvg" role="img" aria-label="Revenue by business"></svg>
                <div class="chart-tooltip" id="revenueTooltip" hidden></div>
            </div>
        </section>

        <div class="dash-side">
            <section>
                <h2><?= icon_shopping_bag(22) ?>Orders</h2>
                <dl>
                    <?php foreach ($orderStatusRows as $os): ?>
                        <div><dt><?= e(match ($os['status']) {
                            'complete' => 'Completed',
                            'returned' => 'Returned rentals',
                            default    => ucfirst(str_replace('_', ' ', $os['status'])),
                        }) ?></dt><dd><?= number_format((int) $os['n']) ?></dd></div>
                    <?php endforeach; ?>
                    <div><dt>Total</dt><dd><?= number_format($totalOrders) ?></dd></div>
                </dl>
            </section>
            <section>
                <h2><?= icon_wallet(22) ?>Payments</h2>
                <dl>
                    <div><dt>Collected</dt><dd><?= short_peso((float) $paid['collected']) ?></dd></div>
                    <div><dt>Unpaid</dt><dd><?= short_peso((float) $paid['unpaid']) ?></dd></div>
                </dl>
            </section>
        </div>
    </div>

    <section class="dash-forecast" id="forecast">
        <div class="dash-head">
            <h2><?= icon_trending_up(22) ?><?= $forecastTs ? date('F', $forecastTs) . ' forecast' : 'Forecast' ?></h2>
            <div class="dash-controls no-print">
                <?php if (count($forecastMonthKeys) > 1): ?>
                    <nav class="dash-tabs" aria-label="Forecast month">
                        <?php foreach ($forecastMonthKeys as $fmKey): ?>
                            <a href="?fmonth=<?= urlencode($fmKey) ?>#forecast"<?= $fmKey === $activeFMonth ? ' class="active" aria-current="true"' : '' ?>><?= date('M', strtotime($fmKey . '-01')) ?></a>
                        <?php endforeach; ?>
                    </nav>
                <?php endif; ?>
                <form method="post" class="dash-tabs" id="forecastForm">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="run_forecast">
                    <button type="submit"><?= icon_refresh_cw(16) ?><span>Update</span></button>
                </form>
            </div>
        </div>

        <?php if (!$forecast): ?>
            <p class="dash-note">No forecast yet. Click Update to make one.</p>
        <?php else: ?>
            <?php if ($fSeason): $weekendDays = (int) ($fSeason['weekend_days'] ?? 0); ?>
                <p class="dash-note"><?= icon_calendar_days(18) ?><?= e((string) ($fSeason['label'] ?? '')) ?><?= $weekendDays > 0 ? ', ' . $weekendDays . ' weekend days' : '' ?></p>
            <?php endif; ?>
            <div class="dash-table-wrap">
            <table class="dash-table">
                <?php if ($rentalRows): ?>
                <thead><tr><th>Rentals</th><th class="num">Expected</th><th class="num">Booked</th><th class="num">You own</th><th>Times each piece is rented</th></tr></thead>
                <tbody>
                    <?php foreach ($rentalRows as $r): ?>
                    <tr>
                        <td><?= e($r['name']) ?></td>
                        <td class="num"><?= number_format($r['expected']) ?></td>
                        <td class="num"><?= number_format($r['booked']) ?></td>
                        <td class="num"><?= number_format($r['stock']) ?></td>
                        <td><div class="dash-uses"><i style="width:<?= round($r['uses'] / $maxUses * 100, 1) ?>%"></i><b><?= $r['uses'] < 10 ? number_format($r['uses'], 1) : round($r['uses']) ?></b></div></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <?php endif; ?>
                <?php if ($saleRows): ?>
                <thead><tr><th>For sale</th><th class="num">Expected</th><th class="num">Booked</th><th class="num">In stock</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($saleRows as $r): $short = $r['expected'] - $r['stock']; ?>
                    <tr>
                        <td><?= e($r['name']) ?></td>
                        <td class="num"><?= number_format($r['expected']) ?></td>
                        <td class="num"><?= number_format($r['booked']) ?></td>
                        <td class="num"><?= number_format($r['stock']) ?></td>
                        <td><?= $short > 0 ? '<b class="dash-short">Make ' . number_format($short) . ' more</b>' : 'Enough' ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <?php endif; ?>
            </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php require __DIR__ . '/../partials/chatbot.php'; ?>
<?php require __DIR__ . '/../partials/foot.php'; ?>
