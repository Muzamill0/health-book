<?php
/**
 * One webhook endpoint for all three payment gateways ({BASE_URL}/webhook.php); each request is recognised by
 * its signature header and verified with that gateway's secret:
 *   Paddle  — Paddle-Signature.       Developer tools → Notifications: events transaction.completed, transaction.paid,
 *             transaction.payment_failed, transaction.past_due, transaction.canceled; secret in PADDLE_WEBHOOK_SECRET.
 *   Polar   — webhook-signature.      Settings → Webhooks (format Raw): events order.paid, order.refunded;
 *             secret in POLAR_WEBHOOK_SECRET.
 *   Gumroad — X-Gumroad-Signature.    Settings → Advanced → Ping: this URL, signing on; secret in GUMROAD_PING_SECRET.
 * Every request is recorded in webhook_events (Admin → Webhook Log).
 */
require_once __DIR__ . '/includes/payments.php';

function webhook_log(string $gateway, string $eventId, string $type, string $objectId, bool $signatureOk, string $result, ?string $orderNo = null, ?string $payload = null): void
{
    try {
        db()->prepare('INSERT INTO webhook_events (event_id, event_type, transaction_id, order_no, signature_ok, result, payload)
                       VALUES (?,?,?,?,?,?,?)')
            ->execute([
                mb_substr($eventId, 0, 100) ?: null,
                mb_substr($gateway . ': ' . $type, 0, 100),
                mb_substr($objectId, 0, 100) ?: null,
                $orderNo,
                $signatureOk ? 1 : 0,
                mb_substr($result, 0, 255),
                $payload,
            ]);
        // Keep the log small: drop entries older than 90 days now and then.
        if (random_int(1, 50) === 1) {
            db()->exec('DELETE FROM webhook_events WHERE created_at < NOW() - INTERVAL 90 DAY');
        }
    } catch (Throwable $ex) {
        error_log('Webhook log failed: ' . $ex->getMessage());
    }
}

/** Answer and stop. */
function webhook_reply(int $code, string $text): never
{
    http_response_code($code);
    exit($text);
}

$payload = file_get_contents('php://input');

// ---------------- Paddle ----------------
if (isset($_SERVER['HTTP_PADDLE_SIGNATURE'])) {
    $event = json_decode($payload, true) ?: [];
    $type = (string) ($event['event_type'] ?? '');
    $txn = $event['data'] ?? [];
    $log = fn (bool $ok, string $result, ?string $orderNo = null, bool $withPayload = true)
        => webhook_log('paddle', (string) ($event['event_id'] ?? ''), $type, (string) ($txn['id'] ?? ''), $ok, $result, $orderNo, $withPayload ? $payload : null);

    if (PADDLE_WEBHOOK_SECRET === '' || !paddle_verify_signature($payload, $_SERVER['HTTP_PADDLE_SIGNATURE'], PADDLE_WEBHOOK_SECRET)) {
        // Not stored with its payload: an unsigned request may not come from Paddle.
        $log(false, PADDLE_WEBHOOK_SECRET === '' ? 'Rejected: PADDLE_WEBHOOK_SECRET is not set' : 'Rejected: invalid signature', null, false);
        webhook_reply(400, 'Invalid signature');
    }
    try {
        if (!str_starts_with($type, 'transaction.') || empty($txn['id'])) {
            $log(true, 'Ignored (not a transaction event)');
        } elseif ($type === 'transaction.payment_failed') {
            // A declined attempt; the buyer can retry on the same transaction, so only flag unpaid orders.
            db()->prepare("UPDATE orders SET status = 'failed' WHERE paddle_transaction_id = ? AND status = 'pending'")->execute([$txn['id']]);
            $find = db()->prepare('SELECT order_no, status FROM orders WHERE paddle_transaction_id = ?');
            $find->execute([$txn['id']]);
            $order = $find->fetch();
            $log(true, $order ? 'Payment declined — order is ' . $order['status'] : 'No matching order', $order['order_no'] ?? null);
        } else {
            $order = sync_order_from_transaction($txn);
            $log(true, $order ? 'Order is ' . $order['status'] : 'No matching order', $order['order_no'] ?? null);
        }
    } catch (Throwable $ex) {
        // Tell Paddle it failed so it retries the event later.
        error_log('Paddle webhook error: ' . $ex->getMessage());
        $log(true, 'Error: ' . $ex->getMessage());
        webhook_reply(500, 'Error');
    }
    webhook_reply(200, 'ok');
}

// ---------------- Gumroad ----------------
if (isset($_SERVER['HTTP_X_GUMROAD_SIGNATURE'])) {
    // Form-encoded; PHP has parsed it into $_POST (url_params[...] becomes an array). The signature covers the raw body.
    $ping = $_POST;
    $resource = (string) ($ping['resource_name'] ?? 'sale');
    $saleId = (string) ($ping['sale_id'] ?? '');
    $log = fn (bool $ok, string $result, ?string $orderNo = null, bool $withPayload = true)
        => webhook_log('gumroad', $saleId . ':' . $resource, $resource, $saleId, $ok, $result, $orderNo,
                       $withPayload ? json_encode($ping, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null);

    if (!gumroad_verify_signature($payload, $_SERVER['HTTP_X_GUMROAD_SIGNATURE'], GUMROAD_PING_SECRET)) {
        $log(false, GUMROAD_PING_SECRET === '' ? 'Rejected: GUMROAD_PING_SECRET is not set' : 'Rejected: invalid signature', null, false);
        // Gumroad does not retry a 4xx, so a rejected ping is dropped: the order is picked up later by the sync (Admin → Orders).
        webhook_reply(400, 'Invalid signature');
    }
    try {
        [$order, $result] = gumroad_handle_ping($ping);
        $log(true, $result, $order['order_no'] ?? null);
    } catch (Throwable $ex) {
        // 500 is retried by Gumroad (after 1, 3, 10 and 60 minutes).
        error_log('Gumroad ping error: ' . $ex->getMessage());
        $log(true, 'Error: ' . $ex->getMessage());
        webhook_reply(500, 'Error');
    }
    webhook_reply(200, 'ok');
}

// ---------------- Polar ----------------
$event = json_decode($payload, true) ?: [];
$type = (string) ($event['type'] ?? '');
$data = $event['data'] ?? [];
$log = fn (bool $ok, string $result, ?string $orderNo = null, bool $withPayload = true)
    => webhook_log('polar', (string) ($_SERVER['HTTP_WEBHOOK_ID'] ?? ''), $type, (string) ($data['id'] ?? ''), $ok, $result, $orderNo, $withPayload ? $payload : null);

$validSignature = polar_verify_signature(
    $payload,
    (string) ($_SERVER['HTTP_WEBHOOK_ID'] ?? ''),
    (string) ($_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? ''),
    (string) ($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? ''),
    POLAR_WEBHOOK_SECRET
);
if (!$validSignature) {
    // Not stored with its payload: an unsigned request may not come from Polar.
    $log(false, isset($_SERVER['HTTP_WEBHOOK_SIGNATURE'])
        ? (POLAR_WEBHOOK_SECRET === '' ? 'Rejected: POLAR_WEBHOOK_SECRET is not set' : 'Rejected: invalid signature')
        : 'Rejected: no signature header', null, false);
    webhook_reply(403, 'Invalid signature');
}
try {
    if (!str_starts_with($type, 'order.') || empty($data['id'])) {
        $log(true, 'Ignored (not an order event)');
    } else {
        $order = sync_order_from_polar_order($data);
        $log(true, $order ? 'Order is ' . $order['status'] : 'No matching order', $order['order_no'] ?? null);
    }
} catch (Throwable $ex) {
    // Tell Polar it failed so it retries the event later.
    error_log('Polar webhook error: ' . $ex->getMessage());
    $log(true, 'Error: ' . $ex->getMessage());
    webhook_reply(500, 'Error');
}
webhook_reply(202, 'ok');
