<?php
// Multi-item (and single-item compatible) event rental reservation builder & POST handler.
// Customers pick one shared event date range and any combination of available rental items,
// creating a single reservation + order + transaction in one atomic step.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../lib/expiry.php';
require_once __DIR__ . '/../lib/availability.php';
require_once __DIR__ . '/../partials/icons.php';
$u = require_role('customer');
expire_stale_pending();
$title = 'Reserve';

function reserve_back(string $msg, string $to = '/customer/reserve.php'): never
{
    // Keep what was picked, so the customer only fixes the problem.
    $_SESSION['reserve_form'] = ['start' => $_POST['start_date'] ?? '', 'end' => $_POST['end_date'] ?? '',
        'qty' => is_array($_POST['qty'] ?? null) ? $_POST['qty'] : [(string) ($_POST['item_id'] ?? '') => (int) ($_POST['quantity'] ?? 0)]];
    flash_set('error', $msg);
    redirect($to);
}

// ---------- POST: create a pending reservation (1 or more rental items) ----------
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (!rate_limit_check('reserve:' . $u['id'], 10, 600)) {
        security_log('rate_limit_reserve');
        reserve_back('Too many reservation requests in a short time. Please wait a few minutes and try again.');
    }

    $start = is_string($_POST['start_date'] ?? null) ? trim($_POST['start_date']) : '';
    $end   = is_string($_POST['end_date'] ?? null) ? trim($_POST['end_date']) : '';
    $today = date('Y-m-d');
    if (!valid_date($start) || !valid_date($end)) {
        reserve_back('Choose the start and end date.');
    }
    if ($start < $today) {
        reserve_back('The start date cannot be in the past.');
    }
    if ($end < $start) {
        reserve_back('The end date must be on or after the start date.');
    }

    // Collect requested quantities from either multi-item form (qty[uuid] => n)
    // or legacy single-item form (item_id + quantity).
    $requested = [];
    if (isset($_POST['qty']) && is_array($_POST['qty'])) {
        foreach ($_POST['qty'] as $rawId => $rawQty) {
            $q = (int) $rawQty;
            if ($q > 0 && uuid_ok((string) $rawId)) {
                $requested[(string) $rawId] = $q;
            }
        }
    } elseif (!empty($_POST['item_id'])) {
        $singleId = (string) $_POST['item_id'];
        $singleQty = (int) ($_POST['quantity'] ?? 0);
        if (!uuid_ok($singleId)) {
            reserve_back('Invalid item.', '/customer/catalog.php?type=rental');
        }
        if ($singleQty < 1) {
            reserve_back('Quantity must be at least 1.', '/customer/item.php?id=' . urlencode($singleId));
        }
        $requested[$singleId] = $singleQty;
    }

    if (!$requested) {
        reserve_back('Choose at least one item.');
    }

    $db = db();
    $ids = array_keys($requested);
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $days = days_between($start, $end);

    $db->beginTransaction();
    try {
        // Lock requested items so concurrent reservations cannot double-book overlapping dates.
        $stmt = $db->prepare(
            "SELECT id, name, item_type, rental_cost, stock_quantity
               FROM items
              WHERE id IN ($placeholders) AND is_available = TRUE
              FOR UPDATE"
        );
        $stmt->execute($ids);
        $byId = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byId[$r['id']] = $r;
        }

        $free = rental_availability($db, $ids, $start, $end);

        $lines = [];
        $total = 0.0;
        foreach ($requested as $iid => $qty) {
            if (!isset($byId[$iid])) {
                throw new RuntimeException('One of the selected items is no longer available.');
            }
            $item = $byId[$iid];
            if ($item['item_type'] !== 'rental') {
                throw new RuntimeException('Only rental items can be reserved online.');
            }
            $availForDates = $free[$iid] ?? 0;
            if ($qty < 1 || $qty > $availForDates) {
                throw new RuntimeException(sprintf(
                    'Only %d %s left for these dates.',
                    $availForDates,
                    $item['name']
                ));
            }
            $rate = (float) $item['rental_cost'];
            $unitForStay = round($rate * $days, 2);
            $lineSubtotal = round($qty * $unitForStay, 2);
            $total = round($total + $lineSubtotal, 2);
            $lines[] = [
                'id'        => $item['id'],
                'name'      => $item['name'],
                'qty'       => $qty,
                'rate'      => $rate,
                'unit_stay' => $unitForStay,
                'subtotal'  => $lineSubtotal,
            ];
        }

        $insRes = $db->prepare(
            "INSERT INTO reservations (customer_id, start_date, end_date, status, total_cost)
             VALUES (:cid, :s, :e, 'pending', :t) RETURNING id"
        );
        $insRes->execute([
            'cid' => $u['id'],
            's'   => $start,
            'e'   => $end,
            't'   => number_format($total, 2, '.', ''),
        ]);
        $resId = $insRes->fetchColumn();

        $insResItem = $db->prepare(
            'INSERT INTO reservation_items (reservation_id, item_id, quantity, unit_cost)
             VALUES (:r, :i, :q, :c)'
        );

        // The order and its bill exist from the moment the request is made, so the
        // customer can pay the down payment online BEFORE sales approves (Ch. 3).
        $insOrder = $db->prepare(
            "INSERT INTO orders (customer_id, reservation_id, business, order_type, fulfillment_method, status)
             VALUES (:cid, :rid, 'rental', 'rental', 'pickup', 'pending') RETURNING id"
        );
        $insOrder->execute(['cid' => $u['id'], 'rid' => $resId]);
        $orderId = $insOrder->fetchColumn();

        $insOrderItem = $db->prepare(
            'INSERT INTO order_items (order_id, item_id, quantity, unit_price, subtotal)
             VALUES (:o, :i, :q, :up, :st)'
        );

        $summaryParts = [];
        foreach ($lines as $l) {
            $insResItem->execute([
                'r' => $resId,
                'i' => $l['id'],
                'q' => $l['qty'],
                'c' => number_format($l['rate'], 2, '.', ''),
            ]);
            $insOrderItem->execute([
                'o'  => $orderId,
                'i'  => $l['id'],
                'q'  => $l['qty'],
                'up' => number_format($l['unit_stay'], 2, '.', ''),
                'st' => number_format($l['subtotal'], 2, '.', ''),
            ]);
            $summaryParts[] = $l['qty'] . ' ' . $l['name'];
        }

        $db->prepare(
            "INSERT INTO transactions (order_id, total_due, damage_penalty, amount_paid, balance_due, payment_status)
             VALUES (:o, :td, 0, 0, :td, 'unpaid')"
        )->execute(['o' => $orderId, 'td' => number_format($total, 2, '.', '')]);

        $itemsLabel = implode(', ', $summaryParts);
        queue_notification(
            $u['id'],
            'booking_confirmed',
            sprintf(
                'DARA - Aria Aeshia Rentals: We received your reservation for %s (%s to %s), total %s. It is pending approval. Pay the 50%% down payment online or at the shop.',
                $itemsLabel,
                $start,
                $end,
                number_format($total, 2)
            ),
            ['reservation_id' => $resId]
        );

        $db->commit();
    } catch (Throwable $ex) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        reserve_back($ex instanceof RuntimeException ? $ex->getMessage() : 'Could not save the reservation. Please try again.');
    }

    flash_set(
        'ok',
        sprintf(
            'Request sent: %s, %s. The shop will confirm it.',
            $itemsLabel,
            money($total)
        )
    );
    redirect('/customer/reservations.php');
}

// ---------- GET: choose dates and items ----------
$old = is_array($_SESSION['reserve_form'] ?? null) ? $_SESSION['reserve_form'] : [];
unset($_SESSION['reserve_form']);
$today = date('Y-m-d');
$pick  = static fn(mixed $d, string $from, string $else): string => valid_date($d) && $d >= $from ? $d : $else;
$start = $pick($old['start'] ?? ($_GET['start_date'] ?? ''), $today, $today);
$end   = $pick($old['end'] ?? ($_GET['end_date'] ?? ''), $start, $old ? $start : date('Y-m-d', strtotime($start . ' +1 day')));

$wanted = is_array($old['qty'] ?? null) ? $old['qty'] : [];
if (is_string($_GET['add'] ?? null) && uuid_ok($_GET['add'])) $wanted[$_GET['add']] = max(1, (int) ($_GET['qty'] ?? 1));

$items = db()->query(
    "SELECT i.id, i.name, i.rental_cost, c.name AS category,
            COALESCE((SELECT x.image_path FROM item_images x WHERE x.item_id = i.id
                       ORDER BY x.is_primary DESC, x.sort_order ASC LIMIT 1), 'assets/images/7561276.jpg') AS image
       FROM items i JOIN categories c ON c.id = i.category_id
      WHERE i.is_available = TRUE AND i.item_type = 'rental'
      ORDER BY c.name, i.name"
)->fetchAll(PDO::FETCH_ASSOC);
$free = rental_availability(db(), array_column($items, 'id'), $start, $end);
$categories = array_values(array_unique(array_column($items, 'category')));

require __DIR__ . '/../partials/head.php';
?>
<div class="page-container reserve-page">
    <header class="page-title">
        <h1>Reserve for your event</h1>
    </header>

    <?php if (!$items): ?>
        <p class="my-empty">There is nothing to rent right now.</p>
    <?php else: ?>
    <form method="post" class="reserve-form" id="reserveForm" data-endpoint="<?= e(url('/customer/availability.php')) ?>">
        <?= csrf_field() ?>
        <div>
            <section>
                <h2><?= icon_calendar_days(22) ?>Dates</h2>
                <div class="reserve-dates">
                    <label>Start<input type="date" name="start_date" required min="<?= $today ?>" value="<?= e($start) ?>"></label>
                    <label>End<input type="date" name="end_date" required min="<?= e($start) ?>" value="<?= e($end) ?>"></label>
                </div>
            </section>

            <section>
                <div class="reserve-head">
                    <h2><?= icon_package(22) ?>Items</h2>
                    <?php if (count($categories) > 1): ?>
                    <div class="reserve-tabs" role="group" aria-label="Category">
                        <button type="button" class="active" data-cat="" aria-pressed="true">All</button>
                        <?php foreach ($categories as $c): ?><button type="button" data-cat="<?= e($c) ?>" aria-pressed="false"><?= e($c) ?></button><?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <?php foreach ($items as $it): $left = $free[$it['id']] ?? 0; $q = min($left, max(0, (int) ($wanted[$it['id']] ?? 0))); ?>
                <div class="reserve-item" data-id="<?= e($it['id']) ?>" data-cat="<?= e($it['category']) ?>" data-name="<?= e($it['name']) ?>" data-rate="<?= number_format((float) $it['rental_cost'], 2, '.', '') ?>">
                    <a href="<?= url('/customer/item.php?id=' . urlencode($it['id'])) ?>"><img src="<?= url('/' . e($it['image'])) ?>" alt="" loading="lazy"></a>
                    <div>
                        <h3><?= e($it['name']) ?></h3>
                        <p><?= money($it['rental_cost']) ?> a day</p>
                        <p data-left><?= $left > 0 ? number_format($left) . ' available' : 'None left for these dates' ?></p>
                    </div>
                    <div class="stepper">
                        <button type="button" data-step="-1" aria-label="One less <?= e($it['name']) ?>">-</button>
                        <input type="number" name="qty[<?= e($it['id']) ?>]" min="0" max="<?= $left ?>" value="<?= $q ?>" inputmode="numeric" aria-label="Pieces of <?= e($it['name']) ?>">
                        <button type="button" data-step="1" aria-label="One more <?= e($it['name']) ?>">+</button>
                    </div>
                </div>
                <?php endforeach; ?>
            </section>
        </div>

        <aside class="reserve-sum" aria-live="polite">
            <h2>Your reservation</h2>
            <p data-dates></p>
            <ul data-lines></ul>
            <p data-none>Nothing chosen yet.</p>
            <dl>
                <div class="is-total"><dt>Total</dt><dd data-total></dd></div>
                <div><dt>50% down payment</dt><dd data-half></dd></div>
            </dl>
            <button type="submit" class="button sage">Send request</button>
        </aside>
    </form>
    <?php endif; ?>
</div>

<script nonce="<?= csp_nonce() ?>">
(function () {
    var form = document.getElementById('reserveForm');
    if (!form) return;
    var from = form.elements.start_date, to = form.elements.end_date, call = 0;
    var rows = Array.prototype.slice.call(form.querySelectorAll('.reserve-item'));
    var out = function (n) { return form.querySelector('[data-' + n + ']'); };
    var peso = function (n) { return '\u20B1' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    var day = function (v) { return new Date(v + 'T00:00:00'); };
    var nice = function (v) { return day(v).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }); };
    var days = function () { return from.value && to.value ? Math.max(0, Math.round((day(to.value) - day(from.value)) / 86400000) + 1) : 0; };

    var show = function () {
        var d = days(), total = 0, any = false, list = out('lines');
        list.textContent = '';
        rows.forEach(function (row) {
            var box = row.querySelector('input'), max = +box.max, n = Math.max(0, parseInt(box.value, 10) || 0);
            row.querySelector('[data-step="1"]').disabled = n >= max;
            row.querySelector('[data-step="-1"]').disabled = n < 1;
            row.classList.toggle('is-chosen', n > 0);
            if (n < 1) return;
            any = true;
            var sum = n * +row.dataset.rate * d, li = document.createElement('li'), name = document.createElement('span'), cost = document.createElement('b');
            total += sum;
            name.textContent = n + ' ' + row.dataset.name;
            cost.textContent = peso(sum);
            li.append(name, cost);
            list.append(li);
        });
        out('dates').textContent = d ? (from.value === to.value ? nice(from.value) : nice(from.value) + ' to ' + nice(to.value)) + ', ' + d + (d === 1 ? ' day' : ' days') : '';
        out('none').hidden = any;
        out('total').textContent = peso(total);
        out('half').textContent = peso(total / 2);
        rows[0].querySelector('input').setCustomValidity(any ? '' : 'Choose at least one item.');
    };

    // Ask the shop how many are left whenever the dates change.
    var check = function () {
        if (from.value && to.value < from.value) to.value = from.value;
        to.min = from.value;
        show();
        if (!days()) return;
        var mine = ++call;
        fetch(form.dataset.endpoint + '?start=' + from.value + '&end=' + to.value, { headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                if (mine !== call || !data.ok) return;
                rows.forEach(function (row) {
                    var left = data.items[row.dataset.id] || 0, box = row.querySelector('input'), note = row.querySelector('[data-left]');
                    var had = parseInt(box.value, 10) || 0;
                    box.max = left;
                    note.textContent = left > 0 ? left.toLocaleString('en-US') + ' available' : 'None left for these dates';
                    note.classList.toggle('is-bad', had > left);
                    if (had > left) { box.value = left; note.textContent = left > 0 ? 'Only ' + left + ' left for these dates' : 'None left for these dates'; }
                });
                show();
            }).catch(function () {});
    };

    rows.forEach(function (row) {
        var box = row.querySelector('input');
        row.querySelectorAll('[data-step]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                box.value = Math.min(+box.max, Math.max(0, (parseInt(box.value, 10) || 0) + +btn.dataset.step));
                show();
            });
        });
        box.addEventListener('input', show);
        box.addEventListener('focus', function () { box.select(); });
    });
    form.querySelectorAll('.reserve-tabs button').forEach(function (tab) {
        tab.addEventListener('click', function () {
            form.querySelectorAll('.reserve-tabs button').forEach(function (t) { t.classList.toggle('active', t === tab); t.setAttribute('aria-pressed', t === tab); });
            rows.forEach(function (row) { row.hidden = tab.dataset.cat !== '' && row.dataset.cat !== tab.dataset.cat; });
        });
    });
    from.addEventListener('change', check);
    to.addEventListener('change', check);
    show();
})();
</script>
<?php require __DIR__ . '/../partials/foot.php'; ?>
