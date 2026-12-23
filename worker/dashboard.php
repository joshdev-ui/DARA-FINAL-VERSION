<?php
// Upholstery Worker dashboard - the production queue.
// Workers see upholstery orders (jobs) and move them through the
// production stages: waiting -> in progress -> ready for pickup/delivery, or failed.
// A failed job REQUIRES a reason, which the customer is notified about.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../partials/icons.php';
$me = require_role('upholstery_worker', 'admin');
expire_stale_pending();
$isWorker = $me['role'] === 'upholstery_worker'; // the admin sees the same board as "Production"
$title = $isWorker ? 'Jobs' : 'Production';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $oid = $_POST['order_id'] ?? '';
    $status = $_POST['status'] ?? '';
    $reason = trim($_POST['failure_reason'] ?? '');
    $allowed = ['in_progress', 'ready_for_pickup', 'ready_for_delivery', 'failed'];

    if (!uuid_ok($oid) || !in_array($status, $allowed, true)) {
        flash_set('error', 'Invalid request.');
        redirect('/worker/dashboard.php');
    }
    if ($status === 'failed' && mb_strlen($reason) < 5) {
        flash_set('error', 'Please write the reason the job failed (at least 5 characters).');
        redirect('/worker/dashboard.php');
    }

    $db = db();
    $db->beginTransaction();
    try {
        $o = $db->prepare(
            "SELECT o.*, u.first_name, u.last_name
               FROM orders o
               JOIN users u ON u.id = o.customer_id
              WHERE o.id = :id AND o.business = 'upholstery' FOR UPDATE"
        );
        $o->execute(['id' => $oid]);
        $order = $o->fetch();
        if (!$order) {
            throw new RuntimeException('Job not found.');
        }
        // Only orders still in the production cycle can be moved. Completed or
        // cancelled orders are history - failing one would refund sold stock.
        if (in_array($order['status'], ['complete', 'cancelled', 'returned'], true)) {
            throw new RuntimeException('That order is already ' . $order['status'] . ' and can no longer be changed.');
        }
        if ($status === 'ready_for_pickup' && $order['fulfillment_method'] !== 'pickup') {
            throw new RuntimeException('This order is for delivery - mark it Ready for Delivery instead.');
        }
        if ($status === 'ready_for_delivery' && $order['fulfillment_method'] !== 'delivery') {
            throw new RuntimeException('This order is for store pickup - mark it Ready for Pickup instead.');
        }

        // If reopening a previously failed order, re-deduct its stock atomically
        // so stock is never double-restocked if it fails again later.
        if ($order['status'] === 'failed' && $status !== 'failed') {
            $lines = $db->prepare(
                'SELECT oi.item_id, oi.quantity, i.name
                   FROM order_items oi JOIN items i ON i.id = oi.item_id
                  WHERE oi.order_id = :o'
            );
            $lines->execute(['o' => $oid]);
            $deductLog = $db->prepare(
                "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
                 VALUES (:i, :me, 'sale', :q, :note)"
            );
            foreach ($lines->fetchAll() as $l) {
                $upd = $db->prepare(
                    'UPDATE items SET stock_quantity = stock_quantity - :q, updated_at = now()
                      WHERE id = :id AND stock_quantity >= :q2'
                );
                $upd->execute(['q' => $l['quantity'], 'id' => $l['item_id'], 'q2' => $l['quantity']]);
                if (!$upd->rowCount()) {
                    throw new RuntimeException('Not enough stock to reopen "' . $l['name'] . '" (need ' . (int) $l['quantity'] . ').');
                }
                $deductLog->execute([
                    'i'    => $l['item_id'],
                    'me'   => $me['id'],
                    'q'    => -(int) $l['quantity'],
                    'note' => 'Reopened failed order ' . substr($oid, 0, 8),
                ]);
            }
        }

        $db->prepare('UPDATE orders SET status = :s, failure_reason = :r, updated_at = now() WHERE id = :id')
           ->execute(['s' => $status, 'r' => $status === 'failed' ? $reason : null, 'id' => $oid]);

        if ($status === 'failed') {
            // The order reserved its stock when the customer placed it; a failed
            // job gives it back. (Only when ENTERING failed - not on re-failing.)
            if ($order['status'] !== 'failed') {
                $lines = $db->prepare('SELECT item_id, quantity FROM order_items WHERE order_id = :o');
                $lines->execute(['o' => $oid]);
                $restock = $db->prepare(
                    "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
                     VALUES (:i, :me, 'restock', :q, :note)"
                );
                foreach ($lines->fetchAll() as $l) {
                    $db->prepare('UPDATE items SET stock_quantity = stock_quantity + :q, updated_at = now() WHERE id = :id')
                       ->execute(['q' => $l['quantity'], 'id' => $l['item_id']]);
                    $restock->execute([
                        'i'    => $l['item_id'],
                        'me'   => $me['id'],
                        'q'    => (int) $l['quantity'],
                        'note' => 'Failed order ' . substr($oid, 0, 8) . ' returned to stock',
                    ]);
                }
            }
            queue_notification(
                $order['customer_id'],
                'order_status_updated',
                "DARA - Dahab's Upholstery: We are sorry - your upholstery job could not be completed. Reason: " . $reason . '. We will contact you.',
                ['order_id' => $oid]
            );
        }

        if ($status === 'ready_for_pickup' || $status === 'ready_for_delivery') {
            queue_notification(
                $order['customer_id'],
                'order_status_updated',
                "DARA - Dahab's Upholstery: Good news - your order is ready" . ($status === 'ready_for_delivery' ? ' for delivery.' : ' for pickup at the shop.'),
                ['order_id' => $oid]
            );
        }
        flash_set('ok', 'Order #' . strtoupper(substr($oid, 0, 8)) . ' moved to "' . str_replace('_', ' ', $status) . '".');
        $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        flash_set('error', 'Could not update: ' . user_error_message($ex, 'Please try again.'));
    }
    redirect('/worker/dashboard.php');
}

// Production queue: active upholstery orders, oldest first within each stage.
$db = db();
$jobs = $db->query(
    "SELECT o.id, o.status, o.fulfillment_method, o.failure_reason, o.created_at, o.updated_at,
            c.first_name, c.last_name, c.phone
       FROM orders o
       JOIN users c ON c.id = o.customer_id
      WHERE o.business = 'upholstery'
        AND o.status IN ('pending','approved','in_progress','ready_for_pickup','ready_for_delivery','failed')
      ORDER BY o.created_at ASC"
)->fetchAll(PDO::FETCH_ASSOC);

// Fetch structured line items per order so we can render clean chips instead of a comma blob.
$linesByOrder = [];
if ($jobs) {
    $ids = array_column($jobs, 'id');
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $lineStmt = $db->prepare(
        "SELECT oi.order_id, oi.quantity, i.name
           FROM order_items oi
           JOIN items i ON i.id = oi.item_id
          WHERE oi.order_id IN ($placeholders)
          ORDER BY i.name"
    );
    $lineStmt->execute($ids);
    foreach ($lineStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $linesByOrder[$row['order_id']][] = $row;
    }
}

// Furniture of customers that was approved by the sales staff. The admin has the Appointments page for this.
$bookings = $isWorker ? $db->query(
    "SELECT a.id, a.appointment_date, a.customer_request, c.first_name, c.last_name, c.phone
       FROM appointments a JOIN users c ON c.id = a.customer_id
      WHERE a.status = 'approved' AND a.business = 'upholstery'
      ORDER BY a.appointment_date"
)->fetchAll(PDO::FETCH_ASSOC) : [];

function pq_stage_key(string $status): string
{
    return match ($status) {
        'in_progress' => 'working',
        'ready_for_pickup', 'ready_for_delivery' => 'ready',
        'failed' => 'failed',
        default => 'waiting',
    };
}

function pq_relative_age(string $timestamp): string
{
    $ts = strtotime($timestamp);
    if ($ts === false) {
        return substr($timestamp, 0, 10);
    }
    $days = (int) floor((time() - $ts) / 86400);
    if ($days <= 0) return 'Today';
    if ($days === 1) return 'Yesterday';
    if ($days < 14) return $days . ' days ago';
    return date('M j', $ts);
}

$buckets = ['waiting' => [], 'working' => [], 'ready' => [], 'failed' => []];
foreach ($jobs as &$j) {
    $j['lines'] = $linesByOrder[$j['id']] ?? [];
    $j['stage'] = pq_stage_key($j['status']);
    $j['code'] = strtoupper(substr($j['id'], 0, 8));
    $j['customer'] = trim($j['first_name'] . ' ' . $j['last_name']);
    $j['search_blob'] = strtolower(
        $j['code'] . ' ' . $j['customer'] . ' ' . ($j['phone'] ?? '') . ' ' .
        implode(' ', array_column($j['lines'], 'name'))
    );
    $buckets[$j['stage']][] = $j;
}
unset($j);

$counts = [
    'waiting' => count($buckets['waiting']),
    'working' => count($buckets['working']),
    'ready'   => count($buckets['ready']),
    'failed'  => count($buckets['failed']),
];

function render_pq_actions(array $j): void
{
    $status = $j['status'];
    $isDelivery = ($j['fulfillment_method'] ?? 'pickup') === 'delivery';
    [$next, $word] = match ($status) {
        'pending', 'approved' => ['in_progress', 'Start job'],
        'in_progress'         => $isDelivery ? ['ready_for_delivery', 'Ready for delivery'] : ['ready_for_pickup', 'Ready for pickup'],
        'failed'              => ['in_progress', 'Start again'],
        default               => [null, null],
    };
    ?>
    <div class="job-actions">
        <?php if ($next): ?>
            <form method="post">
                <?= csrf_field() ?>
                <input type="hidden" name="order_id" value="<?= e($j['id']) ?>">
                <input type="hidden" name="status" value="<?= $next ?>">
                <button type="submit" class="btn dash-solid"><?= $word ?></button>
            </form>
        <?php endif; ?>
        <?php if ($status !== 'failed'): ?>
            <button type="button" class="text-link is-bad" data-fail-open
                    data-order-id="<?= e($j['id']) ?>" data-order-code="<?= e($j['code']) ?>" data-customer="<?= e($j['customer']) ?>">Can't finish</button>
        <?php endif; ?>
    </div>
    <?php
}

function render_pq_handoff(array $j): string
{
    $isDelivery = ($j['fulfillment_method'] ?? 'pickup') === 'delivery';
    return '<span class="job-handoff">' . ($isDelivery ? icon_truck(18) . 'Delivery' : icon_store(18) . 'Pickup') . '</span>';
}

function render_pq_card(array $j): void
{
    ?>
    <article class="job" data-pq-item data-stage="<?= e($j['stage']) ?>" data-search="<?= e($j['search_blob']) ?>">
        <h3><?= e($j['customer']) ?></h3>
        <ul>
            <?php foreach ($j['lines'] as $l): ?>
                <li><?= (int) $l['quantity'] ?> <?= e($l['name']) ?></li>
            <?php endforeach; ?>
        </ul>
        <?php if (!empty($j['failure_reason'])): ?>
            <p class="is-bad"><?= e($j['failure_reason']) ?></p>
        <?php endif; ?>
        <p class="job-meta"><?= render_pq_handoff($j) ?><span title="<?= e(date('F j, Y, g:i A', strtotime($j['created_at']))) ?>"><?= e(pq_relative_age($j['created_at'])) ?></span><span>#<?= e($j['code']) ?></span><?php if (!empty($j['phone'])): ?><span><?= e($j['phone']) ?></span><?php endif; ?></p>
        <?php render_pq_actions($j); ?>
    </article>
    <?php
}

require_once __DIR__ . '/../partials/staff_ui.php';
require __DIR__ . '/../partials/head.php';
?>

<div class="admin-shell dash">
    <h1><?= $title ?></h1>

    <div class="page-filters">
        <div class="dash-tabs" role="tablist" aria-label="Layout">
            <button type="button" class="active" data-pq-view="board" role="tab" aria-selected="true">Board</button>
            <button type="button" data-pq-view="list" role="tab" aria-selected="false">List</button>
        </div>
        <div class="page-tools"><?= staff_search('Search', 'id="pqSearch"') ?></div>
    </div>

    <?php if (!$jobs): ?>
        <p class="page-empty">No jobs right now. New upholstery orders show up here.</p>
    <?php else: ?>
        <section id="pqBoardView" class="job-board">
            <?php foreach ([
                'waiting' => ['Waiting', icon_clock_3(22), 'No jobs waiting.'],
                'working' => ['In progress', icon_hammer(22), 'No jobs in progress.'],
                'ready'   => ['Ready', icon_package_check(22), 'No jobs ready.'],
                'failed'  => ['Failed', icon_alert_circle(22), ''],
            ] as $stage => [$name, $icon, $none]):
                if ($stage === 'failed' && !$buckets['failed']) continue;
            ?>
                <div class="job-lane is-<?= $stage ?>" data-pq-lane="<?= $stage ?>">
                    <h2><?= $icon . $name ?> <span class="n" data-lane-count="<?= $stage ?>"><?= $counts[$stage] ?></span></h2>
                    <?php foreach ($buckets[$stage] as $j) render_pq_card($j); ?>
                    <?php if (!$buckets[$stage]): ?><p class="job-none"><?= $none ?></p><?php endif; ?>
                    <p class="job-none pq-search-none" hidden>No match.</p>
                </div>
            <?php endforeach; ?>
        </section>

        <section id="pqListView" hidden>
            <div class="dash-tabs job-filter" role="group" aria-label="Stage">
                <?php foreach (['all' => ['All', count($jobs)], 'waiting' => ['Waiting', $counts['waiting']], 'working' => ['In progress', $counts['working']], 'ready' => ['Ready', $counts['ready']], 'failed' => ['Failed', $counts['failed']]] as $key => [$word, $n]): ?>
                    <button type="button"<?= $key === 'all' ? ' class="active"' : '' ?> data-pq-filter="<?= $key ?>"><?= $word ?> <span class="n"><?= $n ?></span></button>
                <?php endforeach; ?>
            </div>
            <table class="plain-table" data-no-paginate>
                <thead><tr><th>Customer</th><th>Items</th><th>Ordered</th><th>Handoff</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($jobs as $j): ?>
                        <tr data-pq-row data-stage="<?= e($j['stage']) ?>" data-search="<?= e($j['search_blob']) ?>">
                            <td><b><?= e($j['customer']) ?></b><small><?= e($j['phone'] ?? '') ?></small></td>
                            <td class="wide"><?= implode('<br>', array_map(static fn($l) => (int) $l['quantity'] . ' ' . e($l['name']), $j['lines'])) ?>
                                <?php if (!empty($j['failure_reason'])): ?><small class="is-bad"><?= e($j['failure_reason']) ?></small><?php endif; ?></td>
                            <td class="nowrap" data-label="Ordered"><?= e(pq_relative_age($j['created_at'])) ?><small>#<?= e($j['code']) ?></small></td>
                            <td data-label="Handoff"><?= render_pq_handoff($j) ?></td>
                            <td class="state-cell"><?= match ($j['stage']) {
                                'waiting' => staff_state('pending', 'Waiting'),
                                'working' => '<span class="state">' . icon_hammer(18) . 'In progress</span>',
                                'failed'  => staff_state('failed'),
                                default   => staff_state('ready', 'Ready'),
                            } ?></td>
                            <td><?php render_pq_actions($j); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </section>
    <?php endif; ?>

    <?php if ($isWorker): ?>
    <section class="report-part job-bookings" data-so-table-scope data-so-page-size="8" data-so-page-resize="false">
        <h2><?= icon_calendar_days(22) ?>Bookings</h2>
        <?php if (!$bookings): ?><p class="page-empty">No approved bookings.</p><?php else: ?>
        <div class="table-wrap">
        <table class="plain-table">
            <thead><tr><th>Customer</th><th>When</th><th>Request</th></tr></thead>
            <tbody>
            <?php foreach ($bookings as $b): $ts = strtotime($b['appointment_date']); ?>
                <tr data-so-row>
                    <td><b><?= e($b['first_name'] . ' ' . $b['last_name']) ?></b><small><?= e($b['phone'] ?? '') ?></small></td>
                    <td class="nowrap"><?= date('Y-m-d', $ts) === date('Y-m-d') ? 'Today' : date('D, M j, Y', $ts) ?><small><?= date('g:i A', $ts) ?></small></td>
                    <td class="wide"><?= nl2br(e($b['customer_request'])) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<dialog id="pqFailDialog" class="staff-dialog" aria-labelledby="pqFailTitle">
    <form method="post">
        <?= csrf_field() ?>
        <input type="hidden" name="order_id" id="pqFailOrderId" value="">
        <input type="hidden" name="status" value="failed">
        <h2 id="pqFailTitle">Why can't this job be finished?</h2>
        <p><strong id="pqFailCustomer"></strong>, order <span id="pqFailCode"></span>. The customer gets this reason by text, and the items go back to stock.</p>
        <label>Reason<textarea name="failure_reason" id="pqFailReason" rows="3" minlength="5" required></textarea></label>
        <div class="dialog-ideas">
            <button type="button" class="text-link" data-reason-chip="Frame is beyond repair">Frame is beyond repair</button>
            <button type="button" class="text-link" data-reason-chip="Requested fabric is out of stock">Fabric is out of stock</button>
            <button type="button" class="text-link" data-reason-chip="Item damaged during inspection">Damaged on inspection</button>
        </div>
        <div class="page-actions">
            <button type="submit" class="btn dash-solid is-danger">Mark as failed</button>
            <button type="button" class="text-link" data-fail-close>Cancel</button>
        </div>
    </form>
</dialog>

<script nonce="<?= csp_nonce() ?>">
(function () {
    var boardView = document.getElementById('pqBoardView');
    var listView = document.getElementById('pqListView');
    var viewBtns = document.querySelectorAll('[data-pq-view]');
    var filterBtns = document.querySelectorAll('[data-pq-filter]');
    var searchInput = document.getElementById('pqSearch');
    var activeFilter = 'all';

    function setView(mode) {
        if (!boardView || !listView) return;
        var isList = mode === 'list';
        boardView.hidden = isList;
        listView.hidden = !isList;
        viewBtns.forEach(function (b) {
            var active = b.getAttribute('data-pq-view') === mode;
            b.classList.toggle('active', active);
            b.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        try { localStorage.setItem('dara_pq_view', mode); } catch (e) {}
    }

    try {
        var saved = localStorage.getItem('dara_pq_view');
        if (saved === 'list' || saved === 'board') setView(saved);
    } catch (e) {}

    viewBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            setView(btn.getAttribute('data-pq-view'));
        });
    });

    function applyFilters() {
        var q = searchInput ? searchInput.value.trim().toLowerCase().replace(/^#/, '') : '';

        // Board cards
        document.querySelectorAll('[data-pq-lane]').forEach(function (lane) {
            var cards = lane.querySelectorAll('[data-pq-item]');
            var visible = 0;
            cards.forEach(function (card) {
                var match = !q || (card.getAttribute('data-search') || '').indexOf(q) !== -1;
                card.hidden = !match;
                if (match) visible++;
            });
            var countEl = lane.querySelector('[data-lane-count]');
            if (countEl) countEl.textContent = visible;
            var noneEl = lane.querySelector('.pq-search-none');
            if (noneEl) noneEl.hidden = !(cards.length > 0 && visible === 0);
        });

        // List rows
        document.querySelectorAll('[data-pq-row]').forEach(function (row) {
            var stage = row.getAttribute('data-stage');
            var matchStage = activeFilter === 'all' || stage === activeFilter;
            var matchQuery = !q || (row.getAttribute('data-search') || '').indexOf(q) !== -1;
            row.hidden = !(matchStage && matchQuery);
        });
    }

    if (searchInput) {
        searchInput.addEventListener('input', applyFilters);
        searchInput.addEventListener('search', applyFilters);
    }

    filterBtns.forEach(function (btn) {
        btn.addEventListener('click', function () {
            activeFilter = btn.getAttribute('data-pq-filter') || 'all';
            filterBtns.forEach(function (b) { b.classList.toggle('active', b === btn); });
            applyFilters();
        });
    });

    // Fail modal
    var dialog = document.getElementById('pqFailDialog');
    var orderIdInput = document.getElementById('pqFailOrderId');
    var codeSpan = document.getElementById('pqFailCode');
    var custSpan = document.getElementById('pqFailCustomer');
    var reasonInput = document.getElementById('pqFailReason');

    document.querySelectorAll('[data-fail-open]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            orderIdInput.value = btn.getAttribute('data-order-id') || '';
            codeSpan.textContent = '#' + (btn.getAttribute('data-order-code') || '');
            custSpan.textContent = btn.getAttribute('data-customer') || '';
            reasonInput.value = '';
            if (dialog && typeof dialog.showModal === 'function') {
                dialog.showModal();
                reasonInput.focus();
            }
        });
    });

    document.querySelectorAll('[data-fail-close]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (dialog && dialog.open) dialog.close();
        });
    });

    if (dialog) {
        dialog.addEventListener('click', function (e) {
            if (e.target === dialog) dialog.close();
        });
    }

    document.querySelectorAll('[data-reason-chip]').forEach(function (chip) {
        chip.addEventListener('click', function () {
            reasonInput.value = chip.getAttribute('data-reason-chip') || '';
            reasonInput.focus();
        });
    });
})();
</script>

<?php require __DIR__ . '/../partials/foot.php'; ?>
