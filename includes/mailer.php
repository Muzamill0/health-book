<?php
/**
 * Minimal SMTP mail sender (no Composer needed): SSL (port 465), STARTTLS (port 587) or plain, with AUTH LOGIN.
 * Settings come from MAIL_* in .env. Works with Hostinger (smtp.hostinger.com) and most SMTP providers.
 */
require_once __DIR__ . '/functions.php';

function mail_configured(): bool
{
    return MAIL_HOST !== '' && MAIL_FROM_ADDRESS !== '';
}

/** Encode a header value (e.g. a subject or name) so non-ASCII text survives. */
function mail_header_encode(string $value): string
{
    return preg_match('/[^\x20-\x7E]/', $value) ? '=?UTF-8?B?' . base64_encode($value) . '?=' : $value;
}

/**
 * Send one email with an HTML and a plain-text part. Throws RuntimeException on failure.
 */
function send_mail(string $to, string $toName, string $subject, string $html, string $text, ?string $replyTo = null): void
{
    if (!mail_configured()) {
        throw new RuntimeException('Email is not configured (MAIL_HOST / MAIL_FROM_ADDRESS in .env).');
    }
    $clean = fn (string $v) => trim(str_replace(["\r", "\n"], '', $v)); // no header injection
    $to = $clean($to);
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('Invalid recipient address.');
    }
    $from = $clean(MAIL_FROM_ADDRESS);
    $fromName = $clean(MAIL_FROM_NAME !== '' ? MAIL_FROM_NAME : setting('site_name'));

    $remote = (MAIL_ENCRYPTION === 'ssl' ? 'ssl://' : 'tcp://') . MAIL_HOST . ':' . MAIL_PORT;
    $context = stream_context_create(['ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'peer_name' => MAIL_HOST]]);
    $smtp = @stream_socket_client($remote, $errno, $errstr, 20, STREAM_CLIENT_CONNECT, $context);
    if (!$smtp) {
        throw new RuntimeException('Could not connect to the mail server ' . MAIL_HOST . ':' . MAIL_PORT . ' — ' . $errstr);
    }
    stream_set_timeout($smtp, 20);

    // Read one (possibly multi-line) reply and check its code.
    $expect = function (array $codes) use ($smtp): string {
        $reply = '';
        while (($line = fgets($smtp, 1024)) !== false) {
            $reply .= $line;
            if (strlen($line) < 4 || $line[3] !== '-') {
                break;
            }
        }
        if (!in_array((int) substr($reply, 0, 3), $codes, true)) {
            throw new RuntimeException('Mail server said: ' . trim($reply ?: 'no reply'));
        }
        return $reply;
    };
    $send = function (string $line, array $codes) use ($smtp, $expect): string {
        fwrite($smtp, $line . "\r\n");
        return $expect($codes);
    };

    try {
        $expect([220]);
        $host = parse_url(BASE_URL, PHP_URL_HOST) ?: 'localhost';
        $ehlo = $send('EHLO ' . $host, [250]);
        if (MAIL_ENCRYPTION === 'tls') {
            $send('STARTTLS', [220]);
            if (!stream_socket_enable_crypto($smtp, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) {
                throw new RuntimeException('Could not start TLS with the mail server.');
            }
            $ehlo = $send('EHLO ' . $host, [250]);
        }
        if (MAIL_USERNAME !== '') {
            if (!preg_match('/AUTH[ =][^\r\n]*LOGIN/i', $ehlo) && preg_match('/AUTH[ =][^\r\n]*PLAIN/i', $ehlo)) {
                $send('AUTH PLAIN ' . base64_encode("\0" . MAIL_USERNAME . "\0" . MAIL_PASSWORD), [235]);
            } else {
                $send('AUTH LOGIN', [334]);
                $send(base64_encode(MAIL_USERNAME), [334]);
                $send(base64_encode(MAIL_PASSWORD), [235]);
            }
        }
        $send('MAIL FROM:<' . $from . '>', [250]);
        $send('RCPT TO:<' . $to . '>', [250, 251]);
        $send('DATA', [354]);

        $boundary = 'b' . bin2hex(random_bytes(12));
        $headers = [
            'Date: ' . date('r'),
            'From: ' . mail_header_encode($fromName) . ' <' . $from . '>',
            'To: ' . ($toName !== '' ? mail_header_encode($clean($toName)) . ' ' : '') . '<' . $to . '>',
            'Subject: ' . mail_header_encode($clean($subject)),
            'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . (substr(strrchr($from, '@'), 1) ?: $host) . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];
        if ($replyTo && filter_var($clean($replyTo), FILTER_VALIDATE_EMAIL)) {
            $headers[] = 'Reply-To: ' . $clean($replyTo);
        }
        $part = fn (string $type, string $body) => "--$boundary\r\nContent-Type: $type; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n"
            . rtrim(chunk_split(base64_encode($body), 76, "\r\n")) . "\r\n";
        $message = implode("\r\n", $headers) . "\r\n\r\n"
            . $part('text/plain', $text) . $part('text/html', $html) . "--$boundary--\r\n";
        // Base64 bodies never start a line with ".", so no dot-stuffing is needed beyond the headers.
        $message = preg_replace('/^\./m', '..', $message);
        $send($message . '.', [250]);
        $send('QUIT', [221]);
    } finally {
        fclose($smtp);
    }
}

/**
 * Email the buyer their order confirmation with the private link to their downloads and invoice.
 * Sent once per order (receipt_sent_at); pass $force to send again (e.g. from the admin).
 * Never throws: returns null on success or an error message.
 */
function send_order_email(array $order, bool $force = false): ?string
{
    if ($order['status'] !== 'paid') {
        return 'The order is not paid.';
    }
    if (!mail_configured()) {
        return 'Email is not configured (MAIL_HOST / MAIL_FROM_ADDRESS in .env).';
    }
    // Claim the send first so two requests (webhook + success page) can't both send it.
    $claim = db()->prepare('UPDATE orders SET receipt_sent_at = NOW() WHERE id = ?' . ($force ? '' : ' AND receipt_sent_at IS NULL'));
    $claim->execute([$order['id']]);
    if ($claim->rowCount() === 0) {
        return null; // already sent
    }

    $site = setting('site_name');
    $link = url('success.php?order=' . urlencode($order['order_no']) . '&t=' . $order['access_token']);
    $titles = array_column(order_files($order), 'title');
    $amount = setting('currency_symbol') . number_format((float) $order['amount'], 2) . ' ' . strtoupper($order['currency']);
    $limit = (int) setting('download_limit', '2');
    $limitNote = $limit > 0 ? 'Each file can be downloaded ' . ($limit === 1 ? 'once' : $limit . ' times') . '.' : '';
    $contact = setting('contact_email');
    $firstName = strtok(trim($order['customer_name']), ' ') ?: 'there';
    $color = setting('color_primary', '#c1622d');

    $list = implode('', array_map(fn ($t) => '<li style="margin:0 0 4px">' . e($t) . '</li>', $titles));
    $html = '<!doctype html><html><body style="margin:0;padding:24px;background:#f5f3ef;font-family:Arial,Helvetica,sans-serif;color:#22332f">'
        . '<div style="max-width:560px;margin:0 auto;background:#ffffff;border-radius:12px;padding:28px">'
        . '<h1 style="font-size:22px;margin:0 0 12px">Thank you for your order, ' . e($firstName) . '!</h1>'
        . '<p style="margin:0 0 16px;line-height:1.5">Your payment was successful. Your cookbooks are ready to download:</p>'
        . '<p style="margin:0 0 20px"><a href="' . e($link) . '" style="display:inline-block;background:' . e($color) . ';color:#ffffff;text-decoration:none;font-weight:bold;padding:12px 22px;border-radius:8px">Download your cookbooks</a></p>'
        . ($list ? '<ul style="margin:0 0 16px;padding-left:20px;line-height:1.4">' . $list . '</ul>' : '')
        . '<table style="font-size:14px;line-height:1.6;margin:0 0 16px"><tr><td style="padding-right:12px;color:#6b7470">Order</td><td><strong>' . e($order['order_no']) . '</strong></td></tr>'
        . '<tr><td style="padding-right:12px;color:#6b7470">Amount</td><td>' . e($amount) . '</td></tr></table>'
        . '<p style="margin:0 0 12px;font-size:14px;line-height:1.5;color:#4a5552">Keep this email: the button above always takes you back to your downloads and your invoice. ' . e($limitNote) . '</p>'
        . '<p style="margin:0;font-size:13px;line-height:1.5;color:#6b7470">If the button does not work, copy this link into your browser:<br><a href="' . e($link) . '" style="color:' . e($color) . ';word-break:break-all">' . e($link) . '</a></p>'
        . ($contact ? '<p style="margin:16px 0 0;font-size:13px;color:#6b7470">Questions? Reply to this email or write to ' . e($contact) . '.</p>' : '')
        . '</div><p style="text-align:center;font-size:12px;color:#8a918e;margin:16px 0 0">' . e($site) . '</p></body></html>';
    $text = "Thank you for your order, $firstName!\n\nYour payment was successful. Download your cookbooks here:\n$link\n\n"
        . ($titles ? '- ' . implode("\n- ", $titles) . "\n\n" : '')
        . "Order: {$order['order_no']}\nAmount: $amount\n\nKeep this email: the link always takes you back to your downloads and your invoice. $limitNote\n"
        . ($contact ? "\nQuestions? Write to $contact.\n" : '') . "\n$site\n";

    try {
        send_mail($order['customer_email'], $order['customer_name'], 'Your ' . $site . ' order ' . $order['order_no'] . ' — download your cookbooks', $html, $text, $contact ?: null);
        return null;
    } catch (Throwable $ex) {
        // Free the claim so a later webhook retry, success-page visit or the admin can send it.
        db()->prepare('UPDATE orders SET receipt_sent_at = NULL WHERE id = ?')->execute([$order['id']]);
        error_log('Order email failed for ' . $order['order_no'] . ': ' . $ex->getMessage());
        return $ex->getMessage();
    }
}
