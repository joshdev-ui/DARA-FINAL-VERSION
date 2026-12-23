<?php
// Walk-in point of sale: a customer buys one or more furniture products in the store.
// One screen: pick customer + item(s) + qty + payment -> order, itemized bill,
// payment receipt, stock deduction and SMS queue, all in one atomic transaction.
require_once __DIR__ . '/../config.php';
require_once __DIR__ . '/../lib/auth.php';
require_once __DIR__ . '/../lib/notify.php';
require_once __DIR__ . '/../partials/icons.php';
$me = require_role('sales_staff');
$title = 'Walk-in sale';

$customers = db()->query(
    "SELECT id, first_name, last_name, phone FROM users
      WHERE role = 'customer' AND is_active = TRUE
      ORDER BY last_name, first_name"
)->fetchAll();
$products = db()->query(
    "SELECT id, name, price, stock_quantity, business FROM items
      WHERE item_type = 'product' AND is_available = TRUE AND is_preview = FALSE AND stock_quantity > 0
      ORDER BY name"
)->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $isNew    = ($_POST['customer_kind'] ?? '') === 'new';
    $cid      = is_string($_POST['customer_id'] ?? null) ? $_POST['customer_id'] : '';
    $newField = static fn(string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    $first    = $newField('first_name');
    $last     = $newField('last_name');
    $phone    = $newField('phone');
    $amountIn = trim($_POST['amount'] ?? '');
    $method   = $_POST['method'] ?? 'cash';
    $note     = trim($_POST['note'] ?? '');

    // Support multi-item arrays (items[] / quantities[]) as well as single item_id / quantity.
    $rawItems = $_POST['items'] ?? (isset($_POST['item_id']) ? [$_POST['item_id']] : []);
    $rawQtys  = $_POST['quantities'] ?? (isset($_POST['quantity']) ? [$_POST['quantity']] : []);
    if (!is_array($rawItems)) $rawItems = [$rawItems];
    if (!is_array($rawQtys))  $rawQtys  = [$rawQtys];

    $db = db();
    try {
        if ($isNew) {
            if ($first === '' || $last === '') throw new RuntimeException('Type the first and last name of the customer.');
            if (mb_strlen($first) > 50 || mb_strlen($last) > 50) throw new RuntimeException('The name is too long. Use up to 50 letters.');
            if ($phone !== '' && !preg_match('/^0\d{10}$/', $phone)) throw new RuntimeException('Mobile number must be 11 digits starting with 0.');
        } elseif (!uuid_ok($cid)) {
            throw new RuntimeException('Choose a customer.');
        }
        if (!in_array($method, ['cash', 'gcash', 'maya', 'card'], true)) $method = 'cash';

        // Merge duplicate product rows into one quantity per item_id.
        $cart = [];
        foreach ($rawItems as $idx => $iid) {
            $iid = trim((string) $iid);
            $q   = (int) ($rawQtys[$idx] ?? 0);
            if ($iid === '') continue;
            if (!uuid_ok($iid)) throw new RuntimeException('One of the selected items is invalid.');
            if ($q < 1) throw new RuntimeException('Every item quantity must be at least 1.');
            $cart[$iid] = ($cart[$iid] ?? 0) + $q;
        }
        if (!$cart) throw new RuntimeException('Add at least one product to the sale.');
        ksort($cart); // deterministic lock order

        $db->beginTransaction();

        if ($isNew) {
            // The same name and number is the same person: do not add them twice.
            $same = $db->prepare(
                "SELECT id FROM users
                  WHERE role = 'customer' AND is_active = TRUE AND phone = :p
                    AND lower(first_name) = lower(:f) AND lower(last_name) = lower(:l)
                  ORDER BY created_at LIMIT 1"
            );
            $same->execute(['p' => $phone, 'f' => $first, 'l' => $last]);
            $cid = (string) $same->fetchColumn();
            if ($cid === '') {
                // Nobody knows this password, so the account cannot be used to log in.
                $add = $db->prepare(
                    "INSERT INTO users (role, first_name, last_name, email, phone, password_hash)
                     VALUES ('customer', :f, :l, :e, :p, :h) RETURNING id"
                );
                $add->execute([
                    'f' => $first, 'l' => $last, 'e' => walkin_email(),
                    'p' => $phone !== '' ? $phone : null,
                    'h' => password_hash(bin2hex(random_bytes(24)), PASSWORD_BCRYPT),
                ]);
                $cid = (string) $add->fetchColumn();
            }
        }

        $cust = $db->prepare('SELECT id FROM users WHERE id = :id AND role = \'customer\' AND is_active = TRUE');
        $cust->execute(['id' => $cid]);
        if (!$cust->fetch()) throw new RuntimeException('Customer not found.');

        $lines = [];
        $total = 0.0;
        $orderBiz = null;
        $fetchItem = $db->prepare('SELECT * FROM items WHERE id = :id FOR UPDATE');

        foreach ($cart as $iid => $qty) {
            $fetchItem->execute(['id' => $iid]);
            $item = $fetchItem->fetch();
            if (!$item || $item['item_type'] !== 'product' || !empty($item['is_preview'])) {
                throw new RuntimeException('Only sellable products can be added to a walk-in sale.');
            }
            if ((int) $item['stock_quantity'] < $qty) {
                throw new RuntimeException(sprintf('Only %d in stock for "%s".', (int) $item['stock_quantity'], $item['name']));
            }
            $price = (float) $item['price'];
            $sub   = round($qty * $price, 2);
            $total = round($total + $sub, 2);
            if ($orderBiz === null) {
                $orderBiz = $item['business'];
            } elseif ($item['business'] !== $orderBiz) {
                throw new RuntimeException('Cannot mix Dahab\'s Upholstery and Aria Aeshia Rentals items in one sale. Save them as two sales.');
            }
            $lines[] = [
                'id'       => $item['id'],
                'name'     => $item['name'],
                'qty'      => $qty,
                'price'    => $price,
                'subtotal' => $sub,
            ];
        }

        $amount = $amountIn === '' ? $total : round((float) $amountIn, 2);
        if ($amount <= 0 || $amount > $total + 0.004) {
            throw new RuntimeException('Amount must be between 0 and ' . number_format($total, 2) . '.');
        }

        $order = $db->prepare(
            "INSERT INTO orders (customer_id, handled_by, business, order_type, fulfillment_method, status)
             VALUES (:cid, :me, :biz, 'purchase', 'pickup', 'complete') RETURNING id"
        );
        $order->execute(['cid' => $cid, 'me' => $me['id'], 'biz' => $orderBiz]);
        $orderId = $order->fetchColumn();

        $insLine = $db->prepare(
            'INSERT INTO order_items (order_id, item_id, quantity, unit_price, subtotal)
             VALUES (:o, :i, :q, :p, :s)'
        );
        $updStock = $db->prepare(
            'UPDATE items SET stock_quantity = stock_quantity - :q, updated_at = now()
              WHERE id = :id AND stock_quantity >= :q2'
        );
        $insLog = $db->prepare(
            "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
             VALUES (:i, :me, 'sale', :qc, :n)"
        );

        foreach ($lines as $l) {
            $insLine->execute([
                'o' => $orderId, 'i' => $l['id'], 'q' => $l['qty'],
                'p' => number_format($l['price'], 2, '.', ''),
                's' => number_format($l['subtotal'], 2, '.', ''),
            ]);
            $updStock->execute(['q' => $l['qty'], 'id' => $l['id'], 'q2' => $l['qty']]);
            if (!$updStock->rowCount()) {
                throw new RuntimeException('Stock changed for "' . $l['name'] . '" - please retry.');
            }
            $insLog->execute([
                'i' => $l['id'], 'me' => $me['id'], 'qc' => -$l['qty'],
                'n' => $note !== '' ? $note : null,
            ]);
        }

        $balance = round($total - $amount, 2);
        $status  = $balance <= 0.004 ? 'paid' : ($amount > 0 ? 'partial' : 'unpaid');
        $db->prepare(
            'INSERT INTO transactions (order_id, total_due, damage_penalty, amount_paid, balance_due, payment_status)
             VALUES (:o, :td, 0, :ap, :bd, :st)'
        )->execute([
            'o'  => $orderId,
            'td' => number_format($total, 2, '.', ''),
            'ap' => number_format($amount, 2, '.', ''),
            'bd' => number_format(max(0, $balance), 2, '.', ''),
            'st' => $status,
        ]);

        $receipt = receipt_number();
        $db->prepare(
            "INSERT INTO payments (transaction_id, payment_type, payment_method, amount, gateway, status, processed_by, receipt_number, note)
             VALUES ((SELECT id FROM transactions WHERE order_id = :o), :k, :m, :a, 'none', 'succeeded', :me, :r, NULL)"
        )->execute([
            'o'  => $orderId,
            'k'  => $status === 'paid' ? 'full' : 'down_payment',
            'm'  => $method,
            'a'  => number_format($amount, 2, '.', ''),
            'me' => $me['id'],
            'r'  => $receipt,
        ]);

        if ($status === 'paid') {
            queue_notification($cid, 'transaction_completed',
                sprintf("DARA - Dahab's Upholstery: Payment complete. Receipt %s. Thank you!", $receipt),
                ['order_id' => $orderId]);
        }

        $db->commit();
        $summaryTxt = count($lines) === 1
            ? sprintf('%d %s', $lines[0]['qty'], $lines[0]['name'])
            : sprintf('%d items (%d pieces)', count($lines), array_sum(array_column($lines, 'qty')));
        flash_set('ok', sprintf('Sale saved: %s, %s %s. Receipt %s.',
            $summaryTxt, html_entity_decode(money($amount)), $status === 'paid' ? 'paid' : 'down payment', $receipt));
        redirect('/sales/order.php?id=' . urlencode($orderId));
    } catch (Throwable $ex) {
        if ($db->inTransaction()) $db->rollBack();
        $_SESSION['pos_form'] = $_POST; // keep what was typed
        flash_set('error', 'Not saved. ' . user_error_message($ex, 'Please try again.'));
        redirect('/sales/pos.php');
    }
}

$old = is_array($_SESSION['pos_form'] ?? null) ? $_SESSION['pos_form'] : [];
unset($_SESSION['pos_form']);
$val = static fn(string $key): string => is_string($old[$key] ?? null) ? $old[$key] : '';
$newCustomer = !$customers || $val('customer_kind') !== 'listed';
$oldLines = [];
foreach (is_array($old['items'] ?? null) ? array_values($old['items']) : [''] as $k => $iid) {
    $oldLines[] = [(string) $iid, max(1, (int) ($old['quantities'][$k] ?? 1))];
}

require __DIR__ . '/../partials/head.php';
?>
<div class="admin-shell dash">
    <h1>Walk-in sale</h1>

    <?php if (!$products): ?>
        <p class="page-empty">Nothing for sale is in stock right now.</p>
    <?php else: ?>
    <div class="with-side pos-page">
        <form method="post" class="plain-form" data-pos-form>
            <?= csrf_field() ?>
            <section>
                <h2><?= icon_user_round(22) ?>Customer</h2>
                <?php if ($customers): ?>
                <div class="choices" role="radiogroup" aria-label="Customer">
                    <label><input type="radio" name="customer_kind" value="new"<?= $newCustomer ? ' checked' : '' ?>><span>New customer</span></label>
                    <label><input type="radio" name="customer_kind" value="listed"<?= $newCustomer ? '' : ' checked' ?>><span>Already on the list</span></label>
                </div>
                <?php else: ?>
                <input type="hidden" name="customer_kind" value="new">
                <?php endif; ?>
                <fieldset class="field-row pos-new" data-pos-kind="new"<?= $newCustomer ? '' : ' hidden disabled' ?>>
                    <label>First name<input type="text" name="first_name" required maxlength="50" autocomplete="off" value="<?= e($val('first_name')) ?>"></label>
                    <label>Last name<input type="text" name="last_name" required maxlength="50" autocomplete="off" value="<?= e($val('last_name')) ?>"></label>
                    <label>Mobile number (optional)<input type="tel" name="phone" autocomplete="off" placeholder="09171234567" pattern="0\d{10}" title="11 digits, starting with 0" value="<?= e($val('phone')) ?>"></label>
                </fieldset>
                <fieldset data-pos-kind="listed"<?= $newCustomer ? ' hidden disabled' : '' ?>>
                <label>Name
                    <select name="customer_id" required>
                        <option value="">Choose a customer</option>
                        <?php foreach ($customers as $c): ?>
                            <option value="<?= e($c['id']) ?>"<?= $val('customer_id') === $c['id'] ? ' selected' : '' ?>><?= e($c['last_name'] . ', ' . $c['first_name'] . ($c['phone'] ? ', ' . $c['phone'] : '')) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                </fieldset>
            </section>

            <section>
                <h2><?= icon_package(22) ?>Items</h2>
                <div class="pos-lines" data-pos-lines>
                    <?php foreach ($oldLines as [$oldItem, $oldQty]): ?>
                    <div class="pos-line" data-pos-line>
                        <label>Item
                            <select name="items[]" required>
                                <option value="">Choose an item</option>
                                <?php foreach ($products as $p): ?>
                                    <option value="<?= e($p['id']) ?>" data-name="<?= e($p['name']) ?>" data-price="<?= e(number_format((float) $p['price'], 2, '.', '')) ?>" data-stock="<?= (int) $p['stock_quantity'] ?>"<?= $oldItem === $p['id'] ? ' selected' : '' ?>><?= e($p['name']) ?>, <?= money($p['price']) ?> (<?= (int) $p['stock_quantity'] ?> in stock)</option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Pieces<input type="number" name="quantities[]" required min="1" value="<?= $oldQty ?>"></label>
                        <button type="button" class="dash-icon-btn" data-pos-remove aria-label="Remove this item" title="Remove" hidden><?= icon_x(20) ?></button>
                    </div>
                    <?php endforeach; ?>
                </div>
                <button type="button" class="text-link" data-pos-add-line><?= icon_plus_circle(18) ?><span>Add another item</span></button>
            </section>

            <section>
                <h2><?= icon_wallet(22) ?>Payment</h2>
                <div class="field-row">
                    <label>Paid by
                        <select name="method">
                            <?php foreach (['cash' => 'Cash', 'gcash' => 'GCash', 'maya' => 'Maya', 'card' => 'Card'] as $key => $word): ?>
                                <option value="<?= $key ?>"<?= $val('method') === $key ? ' selected' : '' ?>><?= $word ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <label>Amount (₱)<input type="number" step="0.01" min="0.01" name="amount" value="<?= e($val('amount')) ?>" placeholder="Full amount"></label>
                </div>
                <label>Note (optional)<input type="text" name="note" value="<?= e($val('note')) ?>"></label>
            </section>
            <button class="btn dash-solid" type="submit">Save sale</button>
        </form>

        <aside>
            <div class="plain-form receipt" aria-live="polite">
                <h2>Receipt</h2>
                <div class="receipt-rows" data-pos-breakdown></div>
                <div class="receipt-rows">
                    <div class="receipt-total"><span>Total</span><b data-pos-total></b></div>
                    <div><span data-pos-method>Cash</span><b data-pos-paid></b></div>
                    <div><span>Unpaid</span><b data-pos-bal></b></div>
                </div>
            </div>
        </aside>
    </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/../partials/foot.php'; ?>
