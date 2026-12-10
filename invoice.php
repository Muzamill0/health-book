<?php
/**
 * Sends a paid buyer to their Polar invoice PDF. Polar builds the invoice on the first request,
 * so the buyer may be asked to try again a moment later (order number + secret token required).
 */
require_once __DIR__ . '/includes/polar.php';

$stmt = db()->prepare('SELECT * FROM orders WHERE order_no = ?');
$stmt->execute([(string) ($_GET['order'] ?? '')]);
$order = $stmt->fetch();
if (!$order || !hash_equals($order['access_token'], (string) ($_GET['t'] ?? '')) || !$order['polar_order_id']) {
    http_response_code(404);
    exit('Invoice not found.');
}
if ($order['status'] !== 'paid') {
    http_response_code(403);
    exit('The invoice is available once the payment is complete.');
}
$link = polar_invoice_url($order['polar_order_id']);
if (!$link) {
    http_response_code(503);
    header('Retry-After: 30');
    exit('Your invoice is being prepared. Please try again in a minute.');
}
header('Cache-Control: no-store');
redirect($link);
