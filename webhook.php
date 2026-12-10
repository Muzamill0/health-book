<?php
/**
 * Polar webhook endpoint. In Polar → Settings → Webhooks, add an endpoint:
 *   URL:    {BASE_URL}/webhook.php
 *   Format: Raw
 *   Events: order.paid, order.refunded
 * and put its secret in POLAR_WEBHOOK_SECRET.
 * Every request is recorded in webhook_events (Admin → Webhook Log).
 */
require_once __DIR__ . '/includes/polar.php';

function webhook_log(array $event, bool $signatureOk, string $result, ?string $orderNo = null, ?string $payload = null): void
{
    try {
        db()->prepare('INSERT INTO webhook_events (event_id, event_type, transaction_id, order_no, signature_ok, result, payload)
                       VALUES (?,?,?,?,?,?,?)')
            ->execute([
                mb_substr((string) ($_SERVER['HTTP_WEBHOOK_ID'] ?? ''), 0, 100) ?: null,
                mb_substr((string) ($event['type'] ?? ''), 0, 100),
                mb_substr((string) ($event['data']['id'] ?? ''), 0, 100) ?: null,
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

$payload = file_get_contents('php://input');
$event = json_decode($payload, true) ?: [];

$validSignature = polar_verify_signature(
    $payload,
    (string) ($_SERVER['HTTP_WEBHOOK_ID'] ?? ''),
    (string) ($_SERVER['HTTP_WEBHOOK_TIMESTAMP'] ?? ''),
    (string) ($_SERVER['HTTP_WEBHOOK_SIGNATURE'] ?? ''),
    POLAR_WEBHOOK_SECRET
);
if (!$validSignature) {
    // Not stored with its payload: an unsigned request may not come from Polar.
    webhook_log($event, false, POLAR_WEBHOOK_SECRET === '' ? 'Rejected: POLAR_WEBHOOK_SECRET is not set' : 'Rejected: invalid signature');
    http_response_code(403);
    exit('Invalid signature');
}

$type = $event['type'] ?? '';
$data = $event['data'] ?? [];

try {
    if (!str_starts_with($type, 'order.') || empty($data['id'])) {
        webhook_log($event, true, 'Ignored (not an order event)', null, $payload);
    } else {
        $order = sync_order_from_polar_order($data);
        webhook_log($event, true, $order ? 'Order is ' . $order['status'] : 'No matching order', $order['order_no'] ?? null, $payload);
    }
} catch (Throwable $ex) {
    // Tell Polar it failed so it retries the event later.
    error_log('Webhook error: ' . $ex->getMessage());
    webhook_log($event, true, 'Error: ' . $ex->getMessage(), null, $payload);
    http_response_code(500);
    exit('Error');
}

http_response_code(202);
echo 'ok';
