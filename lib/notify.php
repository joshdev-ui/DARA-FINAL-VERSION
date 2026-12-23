<?php
// Queues a notification row (SMS via Semaphore, or email via Brevo).
require_once __DIR__ . '/mailer.php';

function queue_notification(
    string $userId,
    string $type, // booking_confirmed | reservation_approved | order_status_updated | transaction_completed
    string $message,
    array $fks = [], // optional: appointment_id, reservation_id, order_id, transaction_id
    string $channel = 'sms', // sms | email | in_app
    string $status = 'pending', // pending | sent | failed
    bool $alsoEmail = true // when channel='sms', also send immediately via Brevo email
): void {
    $stmt = db()->prepare(
        'INSERT INTO notifications
            (user_id, appointment_id, reservation_id, order_id, transaction_id,
             notification_type, channel, message, status, sent_at)
         VALUES
            (:user_id, :appointment_id, :reservation_id, :order_id, :transaction_id,
             :type, :channel, :message, :status, ' . ($status === 'sent' ? 'now()' : 'NULL') . ')'
    );
    $stmt->execute([
        'user_id'         => $userId,
        'appointment_id'  => $fks['appointment_id']  ?? null,
        'reservation_id'  => $fks['reservation_id']  ?? null,
        'order_id'        => $fks['order_id']        ?? null,
        'transaction_id'  => $fks['transaction_id']  ?? null,
        'type'            => $type,
        'channel'         => $channel,
        'message'         => $message,
        'status'          => $status,
    ]);

    // Mirror milestone SMS notifications to Brevo email (fail-safe: never breaks a transaction).
    if ($channel === 'sms' && $alsoEmail) {
        try {
            $uStmt = db()->prepare('SELECT first_name, last_name, email FROM users WHERE id = :id LIMIT 1');
            $uStmt->execute(['id' => $userId]);
            $u = $uStmt->fetch(PDO::FETCH_ASSOC);
            $email = real_email($u['email'] ?? '');
            if ($email !== '') {
                $first = (string) ($u['first_name'] ?? 'Customer');
                $fullName = trim($first . ' ' . ($u['last_name'] ?? ''));
                [$subject, $html] = notification_email($first, $type, $message);
                [$sent] = send_email($email, $fullName ?: $first, $subject, $html, $message);
                queue_notification(
                    $userId,
                    $type,
                    $subject . ' - ' . $message,
                    $fks,
                    'email',
                    $sent ? 'sent' : 'pending',
                    false
                );
            }
        } catch (Throwable) {
            // Never fail the parent order/payment transaction if email transport errors.
        }
    }
}

/**
 * Notifies a customer about an appointment event via BOTH Semaphore (queued SMS)
 * and Brevo (immediate transactional email + logged email notification row).
 */
function notify_appointment(
    array $customer,
    string $appointmentId,
    string $event, // requested | approved | completed | cancelled
    string $whenRaw,
    string $request,
    string $serviceDetails = ''
): array {
    $ts = strtotime($whenRaw);
    $whenFmt = $ts !== false ? date('M j, Y g:i A', $ts) : $whenRaw;
    $smsType = $event === 'requested' ? 'booking_confirmed' : 'order_status_updated';

    $smsText = match ($event) {
        'approved'  => sprintf('DARA: Your upholstery appointment for %s is confirmed. See you at Dahab\'s Upholstery Shop.', $whenFmt),
        'completed' => sprintf('DARA: Your upholstery appointment (%s) is complete. Thank you for choosing Dahab\'s Upholstery Shop.', $whenFmt),
        'cancelled' => sprintf('DARA: Your upholstery appointment for %s has been cancelled. You may rebook anytime on DARA.', $whenFmt),
        default     => sprintf('DARA: We received your upholstery appointment request for %s. We will confirm it soon.', $whenFmt),
    };

    // 1. Queue SMS for Semaphore (alsoEmail=false because we send the richer appointment_email below).
    queue_notification(
        (string) $customer['id'],
        $smsType,
        $smsText,
        ['appointment_id' => $appointmentId],
        'sms',
        'pending',
        false
    );

    // 2. Send email via Brevo immediately and record in notifications table.
    $emailSent = false;
    $emailInfo = 'no email on file';
    $email = real_email($customer['email'] ?? '');
    if ($email !== '') {
        $first = (string) ($customer['first_name'] ?? 'Customer');
        $fullName = trim($first . ' ' . ($customer['last_name'] ?? ''));
        [$subject, $html] = appointment_email($first, $event, $whenFmt, $request, $serviceDetails);
        [$emailSent, $emailInfo] = send_email($email, $fullName ?: $first, $subject, $html, $smsText);

        queue_notification(
            (string) $customer['id'],
            $smsType,
            $subject . ' - ' . $smsText,
            ['appointment_id' => $appointmentId],
            'email',
            $emailSent ? 'sent' : 'pending',
            false
        );
    }

    return ['email_sent' => $emailSent, 'email_info' => $emailInfo];
}
