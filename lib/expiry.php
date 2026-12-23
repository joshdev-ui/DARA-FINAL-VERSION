<?php
// Automatic expiration for stale pending items:
//   1. Unpaid pending purchase orders (> PENDING_HOLD_HOURS old, ₱0 paid)
//      -> cancelled, stock restored with an append-only inventory_logs entry.
//   2. Unpaid pending rental reservations (> PENDING_HOLD_HOURS old OR start_date passed, ₱0 paid)
//      -> reservation & linked pending order cancelled, freeing date-window availability.
//   3. Past-due pending upholstery appointments (appointment_date < now())
//      -> cancelled.
//
// Zero schema migration: deadlines are derived from created_at + PENDING_HOLD_HOURS
// and reuse the existing 'cancelled' enum status.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/notify.php';

if (!defined('PENDING_HOLD_HOURS')) {
    define('PENDING_HOLD_HOURS', 48);
}

/**
 * Returns the Unix timestamp when an unpaid pending purchase order expires.
 */
function pending_order_deadline(string $createdAt): int
{
    $ts = strtotime($createdAt);
    return ($ts !== false ? $ts : time()) + (PENDING_HOLD_HOURS * 3600);
}

/**
 * Returns the Unix timestamp when an unpaid pending rental reservation expires:
 * PENDING_HOLD_HOURS after creation, or end of start_date - whichever is earlier.
 */
function pending_rental_deadline(string $createdAt, string $startDate): int
{
    $byHold = pending_order_deadline($createdAt);
    $byStart = strtotime($startDate . ' 23:59:59');
    if ($byStart === false) {
        return $byHold;
    }
    return min($byHold, $byStart);
}

/**
 * Formats a human-readable countdown and deadline timestamp for UI notices.
 *
 * @return array{expired: bool, urgent: bool, remaining: string, until: string}
 */
function pending_deadline_info(int $deadlineTs, ?int $nowTs = null): array
{
    $now = $nowTs ?? time();
    $diff = $deadlineTs - $now;
    $until = date('M j, g:i A', $deadlineTs);

    if ($diff <= 0) {
        return [
            'expired'   => true,
            'urgent'    => true,
            'remaining' => 'Expired',
            'until'     => $until,
        ];
    }

    $hours = intdiv($diff, 3600);
    $mins  = intdiv($diff % 3600, 60);
    if ($hours >= 24) {
        $days = intdiv($hours, 24);
        $remH = $hours % 24;
        $remaining = $remH > 0 ? "{$days}d {$remH}h left" : "{$days}d left";
    } elseif ($hours >= 1) {
        $remaining = $mins > 0 ? "{$hours}h {$mins}m left" : "{$hours}h left";
    } else {
        $remaining = max(1, $mins) . 'm left';
    }

    return [
        'expired'   => false,
        'urgent'    => $diff <= 6 * 3600,
        'remaining' => $remaining,
        'until'     => $until,
    ];
}

/**
 * Sweeps expired pending purchase orders, rental reservations, and appointments.
 *
 * Safe to call on web requests: throttled to at most once every 30 seconds via
 * a temp-file stamp unless $force is true (CLI script / explicit sweep).
 * Uses FOR UPDATE SKIP LOCKED inside transactions to prevent double-restores.
 *
 * @return array{orders: int, reservations: int, appointments: int, skipped: bool}
 */
function expire_stale_pending(?PDO $pdo = null, bool $force = false): array
{
    $result = ['orders' => 0, 'reservations' => 0, 'appointments' => 0, 'skipped' => false];

    $stampFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'dara_expiry_sweep.stamp';
    if (!$force) {
        $last = @filemtime($stampFile);
        if ($last !== false && (time() - $last) < 30) {
            $result['skipped'] = true;
            return $result;
        }
        @touch($stampFile);
    }

    try {
        $db = $pdo ?? db();
        $hours = (int) PENDING_HOLD_HOURS;
        $notifications = [];

        // 1. Unpaid pending purchase orders past hold window -> cancel & restore stock.
        $db->beginTransaction();
        try {
            $ordStmt = $db->prepare(
                "SELECT o.id, o.customer_id, o.fulfillment_method, t.id AS txn_id
                   FROM orders o
                   LEFT JOIN transactions t ON t.order_id = o.id
                  WHERE o.order_type = 'purchase'
                    AND o.status = 'pending'
                    AND COALESCE(t.amount_paid, 0) <= 0.005
                    AND o.created_at <= now() - make_interval(hours => :hrs)
                    FOR UPDATE OF o SKIP LOCKED"
            );
            $ordStmt->execute(['hrs' => $hours]);
            $expiredOrders = $ordStmt->fetchAll(PDO::FETCH_ASSOC);

            if ($expiredOrders) {
                $linesStmt = $db->prepare(
                    "SELECT oi.item_id, oi.quantity, i.name
                       FROM order_items oi
                       JOIN items i ON i.id = oi.item_id
                      WHERE oi.order_id = :oid"
                );
                $restockStmt = $db->prepare(
                    "UPDATE items SET stock_quantity = stock_quantity + :q, updated_at = now()
                      WHERE id = :iid"
                );
                $logStmt = $db->prepare(
                    "INSERT INTO inventory_logs (item_id, changed_by, change_type, quantity_change, note)
                     VALUES (:iid, NULL, 'adjustment', :qc, :note)"
                );
                $cancelOrdStmt = $db->prepare(
                    "UPDATE orders SET status = 'cancelled', updated_at = now()
                      WHERE id = :oid AND status = 'pending'"
                );
                $failPayStmt = $db->prepare(
                    "UPDATE payments SET status = 'failed'
                      WHERE transaction_id = :tid AND status = 'pending'"
                );
                $failDelStmt = $db->prepare(
                    "UPDATE deliveries d
                        SET status = 'failed',
                            note = COALESCE(NULLIF(d.note, '') || ' | ', '') || 'Auto-cancelled: unpaid order expired',
                            updated_at = now()
                       FROM delivery_orders dox
                      WHERE dox.delivery_id = d.id
                        AND dox.order_id = :oid
                        AND d.status = 'pending'"
                );

                foreach ($expiredOrders as $o) {
                    $oid = (string) $o['id'];
                    $linesStmt->execute(['oid' => $oid]);
                    $lines = $linesStmt->fetchAll(PDO::FETCH_ASSOC);

                    $itemSummary = [];
                    foreach ($lines as $ln) {
                        $qty = (int) $ln['quantity'];
                        if ($qty > 0) {
                            $restockStmt->execute(['q' => $qty, 'iid' => $ln['item_id']]);
                            $logStmt->execute([
                                'iid'  => $ln['item_id'],
                                'qc'   => $qty,
                                'note' => "Auto-cancelled: unpaid order expired after {$hours}h",
                            ]);
                            $itemSummary[] = $qty . 'x ' . $ln['name'];
                        }
                    }

                    $cancelOrdStmt->execute(['oid' => $oid]);
                    if (!empty($o['txn_id'])) {
                        $failPayStmt->execute(['tid' => $o['txn_id']]);
                    }
                    if ($o['fulfillment_method'] === 'delivery') {
                        $failDelStmt->execute(['oid' => $oid]);
                    }

                    $result['orders']++;
                    $summaryText = $itemSummary ? implode(', ', $itemSummary) : 'your furniture order';
                    $notifications[] = [
                        'kind' => 'queue',
                        'user_id' => (string) $o['customer_id'],
                        'type' => 'order_status_updated',
                        'message' => sprintf(
                            "DARA - Dahab's Upholstery: Your unpaid order for %s was automatically cancelled after %d hours without payment. Stock has been released; you may reorder anytime.",
                            $summaryText,
                            $hours
                        ),
                        'fks' => [
                            'order_id'       => $oid,
                            'transaction_id' => $o['txn_id'] ?: null,
                        ],
                    ];
                }
            }
            $db->commit();
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('DARA-EXPIRY orders error: ' . $ex->getMessage());
        }

        // 2. Unpaid pending rental reservations past hold window OR past start_date -> cancel.
        //    (Pending rentals have not deducted items.stock_quantity; cancelling frees pendingOverlap.)
        $db->beginTransaction();
        try {
            $resStmt = $db->prepare(
                "SELECT r.id, r.customer_id, r.start_date, r.end_date,
                        o.id AS order_id, t.id AS txn_id
                   FROM reservations r
                   LEFT JOIN orders o ON o.reservation_id = r.id
                   LEFT JOIN transactions t ON t.order_id = o.id
                  WHERE r.status = 'pending'
                    AND COALESCE(t.amount_paid, 0) <= 0.005
                    AND (r.created_at <= now() - make_interval(hours => :hrs) OR r.start_date < CURRENT_DATE)
                    FOR UPDATE OF r SKIP LOCKED"
            );
            $resStmt->execute(['hrs' => $hours]);
            $expiredRes = $resStmt->fetchAll(PDO::FETCH_ASSOC);

            if ($expiredRes) {
                $cancelResStmt = $db->prepare(
                    "UPDATE reservations SET status = 'cancelled', updated_at = now()
                      WHERE id = :rid AND status = 'pending'"
                );
                $cancelResOrdStmt = $db->prepare(
                    "UPDATE orders SET status = 'cancelled', updated_at = now()
                      WHERE id = :oid AND status = 'pending'"
                );
                $failPayStmt = $db->prepare(
                    "UPDATE payments SET status = 'failed'
                      WHERE transaction_id = :tid AND status = 'pending'"
                );

                foreach ($expiredRes as $r) {
                    $rid = (string) $r['id'];
                    $cancelResStmt->execute(['rid' => $rid]);
                    if (!empty($r['order_id'])) {
                        $cancelResOrdStmt->execute(['oid' => $r['order_id']]);
                    }
                    if (!empty($r['txn_id'])) {
                        $failPayStmt->execute(['tid' => $r['txn_id']]);
                    }

                    $result['reservations']++;
                    $datesFmt = date('M j', strtotime($r['start_date'])) . ' - ' . date('M j, Y', strtotime($r['end_date']));
                    $notifications[] = [
                        'kind' => 'queue',
                        'user_id' => (string) $r['customer_id'],
                        'type' => 'order_status_updated',
                        'message' => sprintf(
                            'DARA - Aria Aeshia Rentals: Your pending rental reservation (%s) expired before payment or confirmation and was automatically cancelled. Dates have been released; you may rebook anytime.',
                            $datesFmt
                        ),
                        'fks' => [
                            'reservation_id' => $rid,
                            'order_id'       => $r['order_id'] ?: null,
                            'transaction_id' => $r['txn_id'] ?: null,
                        ],
                    ];
                }
            }
            $db->commit();
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('DARA-EXPIRY reservations error: ' . $ex->getMessage());
        }

        // 3. Past-due pending upholstery appointments -> cancel.
        $db->beginTransaction();
        try {
            $appStmt = $db->prepare(
                "SELECT a.id, a.customer_id, a.appointment_date, a.customer_request,
                        u.first_name, u.last_name, u.email
                   FROM appointments a
                   JOIN users u ON u.id = a.customer_id
                  WHERE a.status = 'pending'
                    AND a.appointment_date < now()
                    FOR UPDATE OF a SKIP LOCKED"
            );
            $appStmt->execute();
            $expiredAppts = $appStmt->fetchAll(PDO::FETCH_ASSOC);

            if ($expiredAppts) {
                $cancelAppStmt = $db->prepare(
                    "UPDATE appointments SET status = 'cancelled', updated_at = now()
                      WHERE id = :aid AND status = 'pending'"
                );
                foreach ($expiredAppts as $a) {
                    $aid = (string) $a['id'];
                    $cancelAppStmt->execute(['aid' => $aid]);
                    $result['appointments']++;
                    $notifications[] = [
                        'kind' => 'appointment',
                        'customer' => [
                            'id'         => $a['customer_id'],
                            'first_name' => $a['first_name'],
                            'last_name'  => $a['last_name'],
                            'email'      => $a['email'],
                        ],
                        'appointment_id' => $aid,
                        'when'           => (string) $a['appointment_date'],
                        'request'        => (string) $a['customer_request'],
                    ];
                }
            }
            $db->commit();
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('DARA-EXPIRY appointments error: ' . $ex->getMessage());
        }

        // Send notifications outside the DB transactions so email/SMS latency never holds row locks.
        foreach ($notifications as $n) {
            try {
                if ($n['kind'] === 'appointment') {
                    notify_appointment(
                        $n['customer'],
                        $n['appointment_id'],
                        'cancelled',
                        $n['when'],
                        $n['request']
                    );
                } else {
                    queue_notification($n['user_id'], $n['type'], $n['message'], $n['fks']);
                }
            } catch (Throwable $ex) {
                error_log('DARA-EXPIRY notify error: ' . $ex->getMessage());
            }
        }
    } catch (Throwable $ex) {
        error_log('DARA-EXPIRY sweep error: ' . $ex->getMessage());
    }

    return $result;
}
