<?php
/**
 * Sends a paid buyer to their invoice PDF at the gateway that took the payment (order number + secret token required).
 * Paddle's invoice links expire, so a fresh one is requested each time; Polar builds its invoice on the first
 * request, so the buyer may be asked to try again a moment later. Gumroad has no invoice API (it emails a receipt).
 */
require_once __DIR__ . '/includes/payments.php';

$stmt = db()->prepare('SELECT * FROM orders WHERE order_no = ?');
$stmt->execute([(string) ($_GET['order'] ?? '')]);
$order = $stmt->fetch();
if (!$order || !hash_equals($order['access_token'], (string) ($_GET['t'] ?? '')) || (!$order['polar_order_id'] && !$order['paddle_transaction_id'])) {
    http_response_code(404);
    exit('Invoice not found.');
}
if ($order['status'] !== 'paid') {
    http_response_code(403);
    exit('The invoice is available once the payment is complete.');
}
$link = $order['payment_provider'] === 'paddle' && $order['paddle_transaction_id']
    ? paddle_invoice_url($order['paddle_transaction_id'])
    : ($order['polar_order_id'] ? polar_invoice_url($order['polar_order_id']) : null);
if (!$link) {
    http_response_code(503);
    header('Retry-After: 30');
    exit('Your invoice is being prepared. Please try again in a minute.');
}
header('Cache-Control: no-store');
redirect($link);
