<?php
/**
 * Called by assets/js/checkout.js when the buyer clicks "Continue to payment".
 *  1. Prices the session cart (bundle or selected books) on the server.
 *  2. Saves a pending order with the books bought.
 *  3. Creates a Polar checkout for a product named after what is bought (the book title, the bundle name or
 *     the list of books), so Polar's payment page shows it, priced at the cart total (ad-hoc price).
 *  4. Returns the checkout URL; the buyer pays on Polar's page and comes back to success.php.
 * Books sell at their own price; the bundle (books and price set by the admin) is the only discount.
 * Prices always come from the database, never from the browser. Polar adds tax where required.
 */
require_once __DIR__ . '/includes/polar.php';
header('Content-Type: application/json');

function fail(string $msg, int $code = 400): never
{
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function respond(string $checkoutUrl): never
{
    echo json_encode(['checkoutUrl' => $checkoutUrl]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Method not allowed.', 405);
}
if (!hash_equals(csrf_token(), (string) ($_POST['csrf'] ?? ''))) {
    fail('Your session expired. Please refresh the page.');
}
if (POLAR_ACCESS_TOKEN === '') {
    fail('Payments are not configured yet. Please try again later.', 503);
}

$name = trim((string) ($_POST['name'] ?? ''));
$email = mb_strtolower(trim((string) ($_POST['email'] ?? '')));
if ($name === '' || mb_strlen($name) > 150) {
    fail('Please enter your name.');
}
if ($email === '') {
    fail('Email address is required.');
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || mb_strlen($email) > 190) {
    fail('Please enter a valid email address.');
}

$cart = cart_summary();
$currency = strtolower(setting('currency', 'usd'));
if ($cart['type'] === 'empty') {
    fail('Your cart is empty. Please choose your books again.');
}
$totalMinor = to_minor_units($cart['total'], $currency);
if ((int) ($_POST['expected'] ?? -1) !== $totalMinor) {
    fail('Your cart or prices changed. Please refresh the page to see the latest total.');
}

// Identifies this exact purchase so a retry (e.g. after going back from the payment page) can reuse the same checkout.
$signature = hash('sha256', json_encode([$email, $name, $cart['type'], array_column($cart['items'], 'id'), $totalMinor, $currency]));

try {
    if (!empty($_SESSION['checkout_order'])) {
        $stmt = db()->prepare("SELECT * FROM orders WHERE id = ? AND status IN ('pending', 'failed')");
        $stmt->execute([$_SESSION['checkout_order']]);
        $previous = $stmt->fetch();
        if ($previous && $previous['polar_checkout_id']) {
            $previousCheckout = polar_request('GET', 'checkouts/' . rawurlencode($previous['polar_checkout_id']));
            $state = $previousCheckout['status'] ?? '';
            if ($state === 'open' && ($_SESSION['checkout_signature'] ?? '') === $signature && !empty($previousCheckout['url'])) {
                respond($previousCheckout['url']);
            }
            // A checkout the buyer already paid (or is paying) is left for the webhook; anything else is abandoned.
            if (!in_array($state, ['confirmed', 'succeeded'], true)) {
                db()->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ? AND status <> 'paid'")->execute([$previous['id']]);
            }
        }
        unset($_SESSION['checkout_order'], $_SESSION['checkout_signature']);
    }

    $referrer = current_referrer();
    $orderNo = 'HB-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $token = bin2hex(random_bytes(24));
    // Polar metadata values must be short strings.
    $metadata = ['order_no' => $orderNo, 'order_type' => $cart['type'], 'books' => (string) $cart['count'],
                 'items' => mb_substr(implode(', ', array_column($cart['items'], 'title')), 0, 500)]
        + ($referrer ? ['referrer' => mb_substr($referrer['name'], 0, 100), 'referrer_code' => $referrer['code']] : []);

    db()->beginTransaction();
    db()->prepare('INSERT INTO orders (order_no, access_token, customer_name, customer_email, referrer_id, product_name, order_type,
                   subtotal, discount_amount, amount, currency, payment_provider)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$orderNo, $token, $name, $email, $referrer['id'] ?? null, $cart['name'], $cart['type'],
                   $cart['subtotal'], $cart['discount'], $cart['total'], $currency, 'polar']);
    $orderId = (int) db()->lastInsertId();
    // Record the books bought (for a bundle: the bundle's books right now), so later bundle changes don't affect this order.
    $item = db()->prepare('INSERT INTO order_items (order_id, book_id, title, unit_price) VALUES (?,?,?,?)');
    foreach ($cart['items'] as $b) {
        $item->execute([$orderId, $b['id'], $b['title'], $cart['type'] === 'bundle' ? 0 : $b['price']]);
    }
    db()->commit();

    // What Polar's payment page and receipt show as the product.
    $titles = array_column($cart['items'], 'title');
    if ($cart['type'] === 'bundle') {
        $productName = setting('bundle_name');
        $productDescription = count($titles) . ' cookbooks + bonuses (PDF download): ' . implode(', ', $titles);
    } elseif (count($titles) === 1) {
        $productName = $titles[0];
        $productDescription = 'Cookbook (PDF download)';
    } else {
        $productName = count($titles) . ' cookbooks: ' . implode(', ', $titles);
        $productDescription = count($titles) . ' cookbooks (PDF download): ' . implode(', ', $titles);
    }
    $createCheckout = fn (string $productId) => polar_request('POST', 'checkouts/', [
        'products'             => [$productId],
        // The price comes from our cart, not from the product in Polar.
        'prices'               => [$productId => [['amount_type' => 'fixed', 'price_amount' => $totalMinor, 'price_currency' => $currency]]],
        'customer_email'       => $email,
        'customer_name'        => $name,
        'metadata'             => $metadata,
        'allow_discount_codes' => false,
        'success_url'          => url('success.php?order=' . urlencode($orderNo) . '&t=' . $token),
        'return_url'           => url('checkout.php'),
    ]);
    try {
        $checkout = $createCheckout(polar_product_for($productName, $productDescription, $totalMinor, $currency));
    } catch (RuntimeException $ex) {
        if (!preg_match('/product|price/i', $ex->getMessage())) {
            throw $ex;
        }
        // The remembered product may have been archived or deleted in Polar: make a new one and try once more.
        $checkout = $createCheckout(polar_product_for($productName, $productDescription, $totalMinor, $currency, true));
    }
    if (empty($checkout['id']) || empty($checkout['url'])) {
        throw new RuntimeException('Polar did not return a checkout.');
    }

    db()->prepare('UPDATE orders SET polar_checkout_id = ? WHERE id = ?')->execute([$checkout['id'], $orderId]);

    $_SESSION['checkout_order'] = $orderId;
    $_SESSION['checkout_signature'] = $signature;
    respond($checkout['url']);
} catch (Throwable $ex) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    // Polar refused the checkout: drop the order we just saved so no empty pending order is left behind.
    if (!empty($orderId) && empty($checkout['id'])) {
        db()->prepare('DELETE FROM order_items WHERE order_id = ?')->execute([$orderId]);
        db()->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
    }
    error_log('Checkout error: ' . $ex->getMessage());
    fail($ex instanceof RuntimeException ? $ex->getMessage() : 'Could not create the order. Please try again.', 500);
}
