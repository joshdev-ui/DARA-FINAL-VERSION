<?php
// Admin-only JSON endpoint for the "Ask your dashboard" Gemini analytics assistant.
// Grounds every answer in a live, read-only PostgreSQL executive snapshot of DARA.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/gemini.php';
require_once __DIR__ . '/../lib/shop_answers.php';

header('Content-Type: application/json; charset=utf-8');

$u = current_user();
if (!$u || $u['role'] !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Admin access required.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed.']);
    exit;
}

if (!is_string($_POST['csrf_token'] ?? null) || !hash_equals(csrf_token(), $_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Session token expired. Please refresh the page.']);
    exit;
}

$action = $_POST['action'] ?? 'ask';

if ($action === 'reset') {
    unset($_SESSION['admin_ai_chat']);
    echo json_encode(['ok' => true]);
    exit;
}

$question = trim((string) ($_POST['question'] ?? ''));
if ($question === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Please enter a question.']);
    exit;
}
if (mb_strlen($question) > 500) {
    $question = mb_substr($question, 0, 500);
}

/** Saves the question and answer so the chat is still there after a page change. */
function send_reply(string $question, string $reply, ?string $model = null): never
{
    $history = is_array($_SESSION['admin_ai_chat'] ?? null) ? $_SESSION['admin_ai_chat'] : [];
    $history[] = ['role' => 'user', 'text' => $question];
    $history[] = ['role' => 'model', 'text' => $reply];
    $_SESSION['admin_ai_chat'] = array_slice($history, -12);
    echo json_encode(['ok' => true, 'reply' => $reply, 'model' => $model]);
    exit;
}

// No AI key: answer the common questions straight from the database.
if (!gemini_configured()) {
    try {
        send_reply($question, shop_answer(db(), $question) ?? "I can't answer that one.\n" . SHOP_ANSWER_HELP);
    } catch (PDOException $ex) {
        error_log('chatbot: ' . $ex->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Could not read the shop data. Please try again.']);
        exit;
    }
}

// Gentle anti-double-click throttle (1.2s per admin session).
$now = microtime(true);
$lastAt = (float) ($_SESSION['admin_ai_last_at'] ?? 0);
if (($now - $lastAt) < 1.2) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Please wait a moment before sending another question.']);
    exit;
}
$_SESSION['admin_ai_last_at'] = $now;
security_log('ai_ask', mb_strlen($question) . ' letters');

/**
 * Builds a compact, live, PII-free executive analytics snapshot from PostgreSQL.
 */
function build_dashboard_snapshot(PDO $d): array
{
    $revWindows = $d->query(
        "SELECT
            COALESCE(SUM(oi.subtotal) FILTER (WHERE o.created_at >= now() - interval '7 days'), 0)::float AS rev_7d,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE o.created_at >= now() - interval '30 days'), 0)::float AS rev_30d,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE o.created_at >= now() - interval '30 days' AND o.business = 'rental'), 0)::float AS rental_rev_30d,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE o.created_at >= now() - interval '30 days' AND o.business = 'upholstery'), 0)::float AS uph_rev_30d,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE date_trunc('month', o.created_at) = date_trunc('month', now())), 0)::float AS rev_mtd,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE date_trunc('month', o.created_at) = date_trunc('month', now()) AND o.business = 'rental'), 0)::float AS rental_rev_mtd,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE date_trunc('month', o.created_at) = date_trunc('month', now()) AND o.business = 'upholstery'), 0)::float AS uph_rev_mtd,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE date_trunc('month', o.created_at) = date_trunc('month', now() - interval '1 month')), 0)::float AS rev_last_month,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE o.created_at >= now() - interval '12 months'), 0)::float AS rev_12m,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE o.created_at >= now() - interval '12 months' AND o.business = 'rental'), 0)::float AS rental_rev_12m,
            COALESCE(SUM(oi.subtotal) FILTER (WHERE o.created_at >= now() - interval '12 months' AND o.business = 'upholstery'), 0)::float AS uph_rev_12m,
            COUNT(DISTINCT o.id) FILTER (WHERE o.created_at >= now() - interval '30 days')::int AS orders_30d,
            COUNT(DISTINCT o.id) FILTER (WHERE o.created_at >= now() - interval '12 months')::int AS orders_12m
           FROM orders o
           JOIN order_items oi ON oi.order_id = o.id
          WHERE o.status IN ('complete', 'returned')"
    )->fetch(PDO::FETCH_ASSOC) ?: [];

    $monthlyTrend = $d->query(
        "SELECT to_char(date_trunc('month', o.created_at), 'YYYY-MM') AS month,
                COALESCE(SUM(oi.subtotal) FILTER (WHERE o.business = 'rental'), 0)::float AS rental_rev,
                COALESCE(SUM(oi.subtotal) FILTER (WHERE o.business = 'upholstery'), 0)::float AS uph_rev,
                COALESCE(SUM(oi.subtotal), 0)::float AS total_rev,
                COUNT(DISTINCT o.id)::int AS orders
           FROM orders o
           JOIN order_items oi ON oi.order_id = o.id
          WHERE o.status IN ('complete', 'returned')
            AND o.created_at >= date_trunc('month', now()) - interval '5 months'
          GROUP BY 1
          ORDER BY 1 ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $topItems = $d->query(
        "SELECT i.name, i.business::text AS business, i.item_type::text AS item_type,
                SUM(oi.quantity)::int AS qty_90d,
                COALESCE(SUM(oi.subtotal), 0)::float AS rev_90d,
                i.stock_quantity::int AS current_stock
           FROM order_items oi
           JOIN orders o ON o.id = oi.order_id
           JOIN items i ON i.id = oi.item_id
          WHERE o.status IN ('complete', 'returned')
            AND o.created_at >= now() - interval '90 days'
          GROUP BY i.id, i.name, i.business, i.item_type, i.stock_quantity
          ORDER BY rev_90d DESC
          LIMIT 8"
    )->fetchAll(PDO::FETCH_ASSOC);

    $txnSummary = $d->query(
        "SELECT payment_status::text AS status,
                COUNT(*)::int AS count,
                COALESCE(SUM(total_due + damage_penalty), 0)::float AS billed,
                COALESCE(SUM(amount_paid), 0)::float AS paid,
                COALESCE(SUM(balance_due), 0)::float AS balance
           FROM transactions
          WHERE order_id NOT IN (SELECT id FROM orders WHERE status IN ('cancelled', 'failed'))
          GROUP BY payment_status"
    )->fetchAll(PDO::FETCH_ASSOC);

    $payMix = $d->query(
        "SELECT payment_method::text AS method,
                COUNT(*)::int AS count,
                COALESCE(SUM(amount), 0)::float AS total
           FROM payments
          WHERE status = 'succeeded'
          GROUP BY payment_method
          ORDER BY total DESC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $orderPipeline = $d->query(
        "SELECT status::text AS status, COUNT(*)::int AS count
           FROM orders
          GROUP BY status
          ORDER BY count DESC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $lowItems = $d->query(
        "SELECT name, business::text AS business, item_type::text AS item_type,
                stock_quantity::int AS stock, reorder_level::int AS reorder,
                COALESCE(price, rental_cost)::float AS unit_price
           FROM items
          WHERE is_available = TRUE AND is_preview = FALSE AND stock_quantity <= reorder_level
          ORDER BY (stock_quantity - reorder_level) ASC, stock_quantity ASC
          LIMIT 12"
    )->fetchAll(PDO::FETCH_ASSOC);

    $lowMaterials = $d->query(
        "SELECT name, stock_quantity::float AS stock, reorder_level::float AS reorder, unit::text AS unit
           FROM materials
          WHERE is_active = TRUE AND stock_quantity <= reorder_level
          ORDER BY stock_quantity ASC
          LIMIT 10"
    )->fetchAll(PDO::FETCH_ASSOC);

    $forecastRows = $d->query(
        "SELECT f.item_id, to_char(f.month, 'YYYY-MM') AS month, f.month::text AS month_date,
                f.model_info,
                i.name AS item_name, i.business::text AS business,
                f.predicted_quantity::float AS predicted_qty,
                i.stock_quantity::int AS current_stock,
                CASE WHEN i.item_type = 'product' THEN GREATEST(0, CEIL(f.predicted_quantity - i.stock_quantity))::int END AS shortfall,
                CASE WHEN i.item_type = 'rental' THEN ROUND((f.predicted_quantity / GREATEST(i.stock_quantity, 1))::numeric, 1)::float END AS rentals_per_piece
           FROM demand_forecasts f
           JOIN items i ON i.id = f.item_id
          WHERE f.month >= date_trunc('month', now())::date
          ORDER BY f.month ASC, f.predicted_quantity DESC"
    )->fetchAll(PDO::FETCH_ASSOC);

    if (!$forecastRows) {
        $forecastRows = $d->query(
            "SELECT f.item_id, to_char(f.month, 'YYYY-MM') AS month, f.month::text AS month_date,
                    f.model_info,
                    i.name AS item_name, i.business::text AS business,
                    f.predicted_quantity::float AS predicted_qty,
                    i.stock_quantity::int AS current_stock,
                    CASE WHEN i.item_type = 'product' THEN GREATEST(0, CEIL(f.predicted_quantity - i.stock_quantity))::int END AS shortfall,
                CASE WHEN i.item_type = 'rental' THEN ROUND((f.predicted_quantity / GREATEST(i.stock_quantity, 1))::numeric, 1)::float END AS rentals_per_piece
               FROM demand_forecasts f
               JOIN items i ON i.id = f.item_id
              WHERE f.month = (SELECT MAX(month) FROM demand_forecasts)
              ORDER BY f.predicted_quantity DESC"
        )->fetchAll(PDO::FETCH_ASSOC);
    }

    $bookedMap = [];
    $forecastContext = null;
    if ($forecastRows) {
        $firstMonthDate = (string) $forecastRows[0]['month_date'];
        $lastMonthDate  = (string) $forecastRows[count($forecastRows) - 1]['month_date'];
        $bStmt = $d->prepare(
            "SELECT ri.item_id, to_char(date_trunc('month', r.start_date), 'YYYY-MM') AS ym,
                    COALESCE(SUM(ri.quantity), 0)::int AS booked_qty
               FROM reservation_items ri
               JOIN reservations r ON r.id = ri.reservation_id
              WHERE r.status IN ('pending', 'approved', 'completed')
                AND r.start_date >= (:m_start::date)
                AND r.start_date <  (:m_end::date + interval '1 month')
              GROUP BY 1, 2"
        );
        $bStmt->execute(['m_start' => $firstMonthDate, 'm_end' => $lastMonthDate]);
        foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $br) {
            $bookedMap[(string) $br['item_id'] . '|' . (string) $br['ym']] = (int) $br['booked_qty'];
        }
        $meta = json_decode((string) $forecastRows[0]['model_info'], true);
        if (is_array($meta)) {
            $seasonalByMonth = [];
            foreach ($forecastRows as $fr) {
                $ym = (string) $fr['month'];
                if (!isset($seasonalByMonth[$ym])) {
                    $rm = json_decode((string) $fr['model_info'], true);
                    if (is_array($rm['seasonal_context'] ?? null)) {
                        $seasonalByMonth[$ym] = $rm['seasonal_context'];
                    }
                }
            }
            $forecastContext = [
                'eval_mae'          => $meta['eval_mae'] ?? null,
                'eval_wape_pct'     => $meta['eval_wape_pct'] ?? ($meta['eval_mape_pct'] ?? null),
                'horizon_months'    => count($seasonalByMonth) ?: 1,
                'top_features'      => $meta['top_features'] ?? null,
                'seasonal_by_month' => $seasonalByMonth,
            ];
        }
    }

    $forecast = array_map(static function (array $r) use ($bookedMap): array {
        $rm = json_decode((string) $r['model_info'], true) ?: [];
        return [
            'month'                => $r['month'],
            'item_name'            => $r['item_name'],
            'business'             => $r['business'],
            'predicted_qty'        => $r['predicted_qty'],
            'prediction_low'       => $rm['prediction_low'] ?? null,
            'prediction_high'      => $rm['prediction_high'] ?? null,
            'already_booked'       => $bookedMap[(string) $r['item_id'] . '|' . (string) $r['month']] ?? 0,
            'booked_floor_applied' => !empty($rm['booked_floor_applied']),
            'current_stock'        => $r['current_stock'],
            'shortfall'            => $r['shortfall'],
            'rentals_per_piece'    => $r['rentals_per_piece'],
        ];
    }, $forecastRows);

    $ops = [
        'pending_reservations' => (int) $d->query("SELECT COUNT(*) FROM reservations WHERE status = 'pending'")->fetchColumn(),
        'pending_appointments' => (int) $d->query("SELECT COUNT(*) FROM appointments WHERE status = 'pending'")->fetchColumn(),
        'active_workshop_jobs' => (int) $d->query("SELECT COUNT(*) FROM orders WHERE business = 'upholstery' AND status IN ('pending','approved','in_progress','failed')")->fetchColumn(),
        'failed_workshop_jobs' => (int) $d->query("SELECT COUNT(*) FROM orders WHERE business = 'upholstery' AND status = 'failed'")->fetchColumn(),
        'queued_notifications' => (int) $d->query("SELECT COUNT(*) FROM notifications WHERE status = 'pending'")->fetchColumn(),
        'total_catalog_items'  => (int) $d->query("SELECT COUNT(*) FROM items WHERE is_available = TRUE")->fetchColumn(),
    ];

    $roles = $d->query(
        "SELECT role::text AS role, COUNT(*)::int AS total, COUNT(*) FILTER (WHERE is_active)::int AS active
           FROM users
          GROUP BY role
          ORDER BY total DESC"
    )->fetchAll(PDO::FETCH_ASSOC);

    return [
        'as_of'             => date('Y-m-d H:i') . ' (Asia/Manila)',
        'currency'          => 'PHP (₱)',
        'revenue_windows'   => $revWindows,
        'monthly_trend_6m'  => $monthlyTrend,
        'top_items_90d'     => $topItems,
        'transactions'      => $txnSummary,
        'payment_methods'   => $payMix,
        'order_pipeline'    => $orderPipeline,
        'operations_queue'  => $ops,
        'low_stock_items'   => $lowItems,
        'low_stock_mats'    => $lowMaterials,
        'demand_forecast'   => $forecast,
        'forecast_context'  => $forecastContext,
        'accounts_by_role'  => $roles,
    ];
}

try {
    $snapshot = build_dashboard_snapshot(db());
} catch (Throwable $ex) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not load dashboard metrics.']);
    exit;
}

$systemPrompt = "You are the DARA Executive Analytics Assistant for the Admin Dashboard.\n"
    . "DARA operates two businesses in Tagbilaran City, Bohol:\n"
    . "1. Dahab's Upholstery Shop (referred to as 'Dahab' or 'upholstery' - furniture for sale and custom repair/reupholstery)\n"
    . "2. Aria Aeshia Rental Service (referred to as 'Aria' or 'rental' - event chairs, tables, and tents rented per day)\n"
    . "DARA's demand forecast incorporates Bohol & Tagbilaran City's celebration calendar (May Bohol Fiesta Month & Tagbilaran City Fiesta, July Sandugo Festival & Bohol Day, December Christmas & holiday parties, graduations, weddings) alongside past orders and already-booked reservations.\n\n"
    . "STRICT SCOPE GUARDRAIL (MANDATORY):\n"
    . "- You ONLY answer questions directly related to DARA, Dahab's Upholstery, Aria Aeshia Rentals, and the business data in the snapshot (revenue, orders, rentals, inventory, stock, forecasts, collections, payments, staff/customer accounts, and operational priorities).\n"
    . "- If the user asks ANYTHING unrelated to DARA (history, trivia, general knowledge, weather, math puzzles, coding, politics, personal advice, etc.), you MUST refuse and reply ONLY with:\n"
    . "  \"I can only help with DARA dashboard analytics, revenue, inventory, orders, and operations.\"\n"
    . "- Never answer or partially answer off-topic questions, even if framed casually.\n\n"
    . "Formatting & accuracy rules:\n"
    . "- Answer ONLY using the live database snapshot below. Never invent numbers, dates, or item names.\n"
    . "- Rental items come back and are rented again, so never tell the user to restock a rental because the forecast is above the stock. Use rentals_per_piece (how many times each piece goes out that month) instead. Shortfall applies only to items for sale.\n"
    . "- If a DARA metric is not in the snapshot, say so plainly and suggest which DARA page has it (Reports, Catalog, Production, or Users).\n"
    . "- Format amounts in Philippine Pesos (₱) with commas. Keep answers concise, actionable, and easy to scan (short paragraphs or 2-5 bullet points).\n\n"
    . "LIVE DASHBOARD SNAPSHOT (JSON):\n"
    . json_encode($snapshot, JSON_UNESCAPED_UNICODE);

$history = $_SESSION['admin_ai_chat'] ?? [];
if (!is_array($history)) {
    $history = [];
}
// Keep last 12 messages (6 turns) to stay fast and focused.
$history = array_slice($history, -12);
$messages = array_merge($history, [['role' => 'user', 'text' => $question]]);

$res = gemini_chat($systemPrompt, $messages, [
    'temperature' => 0.2,
    'max_tokens'  => 900,
]);

if (!$res['ok']) {
    // The AI service failed: use the database answer if there is one.
    $local = shop_answer(db(), $question);
    if ($local !== null) {
        send_reply($question, $local);
    }
    http_response_code(($res['code'] ?? 0) === 429 ? 429 : 502);
    echo json_encode(['ok' => false, 'error' => $res['error'] ?? 'Assistant request failed.']);
    exit;
}

send_reply($question, $res['text'], $res['model'] ?? GEMINI_MODEL_CHAIN[0]);
