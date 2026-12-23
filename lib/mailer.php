<?php
// Sends email through the Brevo API (v3) - https://developers.brevo.com
// Safe by design: with no API key in config.php every send is a no-op that
// reports 'not configured', so nothing ever blocks on email.
//
// Brevo calls this "transactional email": POST /v3/smtp/email with the
// api-key header. A successful send answers HTTP 201 with a message id.

function send_email(string $to, string $toName, string $subject, string $html, string $text = ''): array
{
    if (defined('DARA_TESTING_MODE') && DARA_TESTING_MODE) {
        return [false, 'suppressed by DARA_TESTING_MODE (preview only)'];
    }
    if (!defined('BREVO_API_KEY') || BREVO_API_KEY === '') {
        return [false, 'email not configured (no BREVO_API_KEY)'];
    }
    $senderEmail = defined('BREVO_SENDER_EMAIL') && BREVO_SENDER_EMAIL !== '' ? BREVO_SENDER_EMAIL : 'noreply@dara.test';
    $senderName  = defined('BREVO_SENDER_NAME') && BREVO_SENDER_NAME !== '' ? BREVO_SENDER_NAME : 'DARA';

    $payload = [
        'sender'      => ['email' => $senderEmail, 'name' => $senderName],
        'to'          => [['email' => $to, 'name' => $toName]],
        'subject'     => $subject,
        'htmlContent' => $html,
        'textContent' => $text !== '' ? $text : strip_tags($html),
    ];

    $ch = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . BREVO_API_KEY,
        ],
        CURLOPT_POSTFIELDS     => json_encode($payload),
        CURLOPT_TIMEOUT        => 15,
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $err  = curl_error($ch);
    // note: curl_close() is a deprecated no-op since PHP 8 - not needed.

    if ($body === false) {
        return [false, 'network error: ' . $err];
    }
    if ($code === 201) {
        $data = json_decode($body, true);
        return [true, 'sent (Brevo id ' . ($data['messageId'] ?? '?') . ')'];
    }
    $data = json_decode($body, true);
    $msg = $data['message'] ?? ($data['code'] ?? '') ;
    return [false, "Brevo HTTP $code $msg"];
}

/** The credentials email a new account receives. Returns [subject, html]. */
function credentials_email(string $first, string $last, string $role, string $email, string $password): array
{
    $subject = 'Your DARA account is ready';
    $esc = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#3d3d35;max-width:520px;margin:auto;border:1px solid #e3ded5;border-radius:8px;overflow:hidden">'
          . '<div style="background:#8b7155;color:#fffdf7;padding:18px 24px;font-size:18px">DARA</div>'
          . '<div style="padding:24px">'
          . '<p>Hello ' . $esc($first) . ',</p>'
          . '<p>An account has been created for you as <b>' . $esc(ucwords(str_replace('_', ' ', $role))) . '</b> '
          . 'on DARA - the management system of Dahab&rsquo;s Upholstery Shop and Aria Aeshia Rental Services.</p>'
          . '<p>Your login details:</p>'
          . '<p style="background:#f1ede5;border-radius:6px;padding:12px 16px;font-family:Consolas,monospace">'
          . 'Email: ' . $esc($email) . '<br>Password: ' . $esc($password) . '</p>'
          . '<p>Please log in and change your password from <b>My Account</b> on your first visit.</p>'
          . '<p style="color:#777269;font-size:12px">If you were not expecting this account, you may ignore this email.</p>'
          . '</div></div>';
    return [$subject, $html];
}

/** Branded DARA appointment notification email. Returns [subject, html]. */
function appointment_email(
    string $first,
    string $event, // requested | approved | completed | cancelled
    string $whenFormatted,
    string $request,
    string $serviceDetails = ''
): array {
    $esc = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    [$subject, $headline, $intro] = match ($event) {
        'approved' => [
            'Your DARA upholstery appointment is confirmed',
            'Appointment Confirmed',
            'Good news - Dahab&rsquo;s Upholstery Shop has confirmed your assessment schedule.',
        ],
        'completed' => [
            'Your DARA upholstery appointment is complete',
            'Appointment Completed',
            'Your upholstery assessment at Dahab&rsquo;s Upholstery Shop has been marked complete.',
        ],
        'cancelled' => [
            'Your DARA upholstery appointment was cancelled',
            'Appointment Cancelled',
            'Your upholstery appointment at Dahab&rsquo;s Upholstery Shop has been cancelled. You may book a new schedule anytime.',
        ],
        default => [
            'We received your DARA upholstery appointment request',
            'Appointment Request Received',
            'We have received your upholstery assessment request for Dahab&rsquo;s Upholstery Shop and will confirm your schedule shortly.',
        ],
    };

    $notesHtml = '';
    if ($serviceDetails !== '') {
        $notesHtml = '<p style="margin:14px 0 4px"><b>Assessment / Workshop Notes:</b></p>'
                   . '<p style="background:#f1ede5;border-radius:6px;padding:12px 16px;margin:0">'
                   . nl2br($esc($serviceDetails)) . '</p>';
    }

    $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#3d3d35;max-width:520px;margin:auto;border:1px solid #e3ded5;border-radius:8px;overflow:hidden">'
          . '<div style="background:#8b7155;color:#fffdf7;padding:18px 24px;font-size:18px">DARA &middot; ' . $headline . '</div>'
          . '<div style="padding:24px">'
          . '<p>Hello ' . $esc($first) . ',</p>'
          . '<p>' . $intro . '</p>'
          . '<p style="background:#f1ede5;border-radius:6px;padding:12px 16px">'
          . '<b>Scheduled:</b> ' . $esc($whenFormatted) . '<br>'
          . '<b>Request:</b> ' . nl2br($esc($request)) . '</p>'
          . $notesHtml
          . '<p style="color:#777269;font-size:12px;margin-top:18px">Dahab&rsquo;s Upholstery Shop &middot; Tagbilaran City, Bohol</p>'
          . '</div></div>';

    return [$subject, $html];
}

/** Branded DARA transactional email for orders, rentals, payments, and delivery milestones. */
function notification_email(string $first, string $type, string $message): array
{
    $esc = fn($s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    [$subject, $headline] = match ($type) {
        'booking_confirmed'    => ['Your DARA booking confirmation', 'Booking Confirmed'],
        'reservation_approved' => ['Your DARA rental reservation is approved', 'Reservation Approved'],
        'transaction_completed'=> ['Your DARA payment receipt', 'Payment & Transaction Update'],
        'order_status_updated' => ['Update on your DARA order', 'Order Status Update'],
        default                => ['Notification from DARA', 'DARA Update'],
    };

    $html = '<div style="font-family:Arial,Helvetica,sans-serif;color:#3d3d35;max-width:520px;margin:auto;border:1px solid #e3ded5;border-radius:8px;overflow:hidden">'
          . '<div style="background:#8b7155;color:#fffdf7;padding:18px 24px;font-size:18px">DARA &middot; ' . $headline . '</div>'
          . '<div style="padding:24px">'
          . '<p>Hello ' . $esc($first) . ',</p>'
          . '<p style="background:#f1ede5;border-radius:6px;padding:14px 16px;line-height:1.55">'
          . nl2br($esc($message)) . '</p>'
          . '<p style="color:#777269;font-size:12px;margin-top:18px">Dahab&rsquo;s Upholstery Shop &amp; Aria Aeshia Rental Service &middot; Tagbilaran City, Bohol</p>'
          . '</div></div>';

    return [$subject, $html];
}
