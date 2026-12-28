<?php
declare(strict_types=1);

/** Minimal SMTP client (SSL 465 or STARTTLS 587). Works with Hostinger mailboxes. */
function send_mail(string $to, string $subject, string $html): bool {
    $host = env('SMTP_HOST'); $port = (int) env('SMTP_PORT', '465');
    $user = env('SMTP_USER'); $pass = env('SMTP_PASS');
    $from = env('MAIL_FROM', $user); $fromName = env('MAIL_FROM_NAME', 'AASMA');
    if (!$host || !$user) { error_log("[asma] SMTP not configured; mail to $to skipped"); return false; }
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return false;

    $ctx = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true]]);
    $fp = @stream_socket_client(($port === 465 ? 'ssl://' : 'tcp://') . "$host:$port", $en, $es, 15, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) { error_log("[asma] SMTP connect failed: $es"); return false; }
    stream_set_timeout($fp, 15);
    $read = function () use ($fp) {
        $out = '';
        while (($l = fgets($fp, 515)) !== false) { $out .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
        return $out;
    };
    $cmd = function (string $c, string $expect) use ($fp, $read) {
        fwrite($fp, $c . "\r\n");
        $r = $read();
        if (strpos($r, $expect) !== 0) throw new RuntimeException("SMTP: expected $expect got $r");
    };
    try {
        if (strpos($read(), '220') !== 0) throw new RuntimeException('SMTP greeting');
        $cmd('EHLO aasma', '250');
        if ($port !== 465) { $cmd('STARTTLS', '220'); stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT); $cmd('EHLO aasma', '250'); }
        $cmd('AUTH LOGIN', '334'); $cmd(base64_encode($user), '334'); $cmd(base64_encode($pass), '235');
        $cmd("MAIL FROM:<$from>", '250'); $cmd("RCPT TO:<$to>", '250'); $cmd('DATA', '354');
        $headers = "From: =?UTF-8?B?" . base64_encode($fromName) . "?= <$from>\r\nTo: <$to>\r\n"
            . "Subject: =?UTF-8?B?" . base64_encode($subject) . "?=\r\nMIME-Version: 1.0\r\n"
            . "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\nDate: " . date('r') . "\r\n";
        $msg = $headers . "\r\n" . chunk_split(base64_encode($html)) . "\r\n.";
        $cmd($msg, '250');
        fwrite($fp, "QUIT\r\n"); fclose($fp);
        return true;
    } catch (Throwable $e) {
        error_log('[asma] mail failed: ' . $e->getMessage());
        @fclose($fp);
        return false;
    }
}

/** SMS via MSG91 Flow API (DLT-registered template). Set MSG91_AUTH_KEY + MSG91_OTP_TEMPLATE_ID. */
function send_sms_otp(string $phone, string $code): bool {
    $key = env('MSG91_AUTH_KEY'); $tpl = env('MSG91_OTP_TEMPLATE_ID');
    if (!$key || !$tpl) { error_log('[asma] MSG91 not configured; SMS OTP skipped'); return false; }
    $r = http_json('POST', 'https://control.msg91.com/api/v5/flow/', [
        'headers' => ['authkey: ' . $key, 'Content-Type: application/json', 'accept: application/json'],
        'body' => json_encode(['template_id' => $tpl, 'short_url' => '0', 'recipients' => [['mobiles' => '91' . $phone, 'OTP' => $code]]]),
        'timeout' => 15,
    ]);
    if (!$r['ok']) error_log('[asma] MSG91 failed: ' . $r['raw']);
    return $r['ok'];
}

function mail_layout(string $title, string $inner): string {
    $url = env('APP_URL', '');
    return '<div style="font-family:Arial,sans-serif;max-width:560px;margin:auto;border:1px solid #eee">'
        . '<div style="padding:16px 24px;border-bottom:3px solid #4f9400"><b style="font-size:22px;letter-spacing:2px;color:#3e4152">AASMA</b></div>'
        . '<div style="padding:24px;color:#282c3f;font-size:14px;line-height:1.6"><h2 style="margin:0 0 12px;font-size:18px">' . htmlspecialchars($title) . '</h2>' . $inner . '</div>'
        . '<div style="padding:14px 24px;background:#f5f5f6;color:#696b79;font-size:12px">Elegance in every thread &middot; ' . htmlspecialchars($url) . '</div></div>';
}

function send_otp_mail(string $to, string $code): bool {
    return send_mail($to, "$code is your AASMA verification code", mail_layout('Verify your login',
        "<p>Use this one-time password to continue:</p><p style='font-size:30px;letter-spacing:8px;font-weight:bold;color:#4f9400'>$code</p>"
        . "<p>It is valid for 10 minutes. Never share it with anyone - AASMA will never ask for it.</p>"));
}

/** Email the AASMA team (support email setting, else MAIL_FROM) about something that needs a human. Never throws. */
function alert_support(string $subject, string $html): void {
    try {
        $to = (string) (setting('support_email', '') ?: env('MAIL_FROM', ''));
        if ($to !== '') send_mail($to, $subject, mail_layout($subject, $html));
    } catch (Throwable $e) { error_log('[asma] alert_support: ' . $e->getMessage()); }
}

function send_order_mail(array $order, string $headline, string $text): void {
    $u = row('SELECT * FROM users WHERE id = ?', [$order['user_id']]);
    $to = $u ? ($u['email'] ?: ($u['guest_email'] ?? null)) : null;
    if (!$to) return;
    $link = rtrim((string) env('APP_URL', ''), '/') . (is_guest($u) ? '/track?order=' : '/orders/') . $order['order_no'];
    send_mail($to, "AASMA order {$order['order_no']}: $headline", mail_layout($headline,
        '<p>' . htmlspecialchars($text) . '</p><p>Order <b>' . htmlspecialchars($order['order_no']) . '</b> &middot; Total <b>' . money((int) $order['total'])
        . '</b>' . ((int) ($order['wallet_used'] ?? 0) > 0 ? '<br>Paid from your AASMA wallet: <b>-' . money((int) $order['wallet_used']) . '</b><br>' . (($order['payment_method'] ?? '') === 'cod' ? 'To pay on delivery' : 'Paid online') . ': <b>' . money(max(0, (int) $order['total'] - (int) $order['wallet_used'])) . '</b>' : '') . '</p><p><a href="' . htmlspecialchars($link) . '" style="background:#4f9400;color:#fff;padding:10px 20px;text-decoration:none;font-weight:bold">TRACK ORDER</a></p>'));
}
