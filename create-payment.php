<?php
/**
 * Called by assets/js/checkout.js when the buyer clicks "Continue to payment".
 *  1. Prices the session cart (bundle or selected books) on the server and saves a pending order with its books.
 *  2. Starts the payment with the gateway chosen in Admin → Payments:
 *     - Paddle:  creates a transaction (one line per book, or one for the bundle) for Paddle.js's inline checkout.
 *     - Polar:   creates a checkout for a product named after what is bought, priced at the cart total.
 *     - Gumroad: uses a Gumroad product named and priced after what is bought, and returns its checkout URL.
 * Books sell at their own price; the bundle (books and price set by the admin) is the only discount.
 * Prices always come from the database, never from the browser. The gateways add tax where required.
 */
require_once __DIR__ . '/includes/payments.php';
header('Content-Type: application/json');

function fail(string $msg, int $code = 400): never
{
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function respond(array $data): never
{
    echo json_encode($data);
    exit;
}

/** Where the buyer's order page is. */
function order_page_url(string $orderNo, string $token): string
{
    return url('success.php?order=' . urlencode($orderNo) . '&t=' . $token);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    fail('Method not allowed.', 405);
}
if (!hash_equals(csrf_token(), (string) ($_POST['csrf'] ?? ''))) {
    fail('Your session expired. Please refresh the page.');
}
$gateway = active_gateway();
if (!gateway_ready($gateway)) {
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

// Identifies this exact purchase so a retry (e.g. after going back from the payment page) can reuse the same payment.
$signature = hash('sha256', json_encode([$gateway, $email, $name, $cart['type'], array_column($cart['items'], 'id'), $totalMinor, $currency]));

try {
    // A previous unpaid attempt in this session: reuse it when nothing changed, otherwise abandon it.
    if (!empty($_SESSION['checkout_order'])) {
        $stmt = db()->prepare("SELECT * FROM orders WHERE id = ? AND status IN ('pending', 'failed')");
        $stmt->execute([$_SESSION['checkout_order']]);
        $previous = $stmt->fetch();
        $same = $previous && ($_SESSION['checkout_signature'] ?? '') === $signature;
        if ($previous) {
            switch ($previous['payment_provider']) {
                case 'paddle':
                    if ($previous['paddle_transaction_id']) {
                        if ($same) {
                            $txn = paddle_request('GET', 'transactions/' . $previous['paddle_transaction_id']);
                            if (in_array($txn['status'] ?? '', ['draft', 'ready'], true)) {
                                respond(['gateway' => 'paddle', 'transactionId' => $txn['id'], 'successUrl' => order_page_url($previous['order_no'], $previous['access_token'])]);
                            }
                        }
                        paddle_cancel_transaction($previous);
                    }
                    break;
                case 'polar':
                    if ($previous['polar_checkout_id']) {
                        $previousCheckout = polar_request('GET', 'checkouts/' . rawurlencode($previous['polar_checkout_id']));
                        $state = $previousCheckout['status'] ?? '';
                        if ($state === 'open' && $same && !empty($previousCheckout['url'])) {
                            respond(['gateway' => 'polar', 'checkoutUrl' => $previousCheckout['url']]);
                        }
                        // A checkout the buyer already paid (or is paying) is left for the webhook; anything else is abandoned.
                        if (!in_array($state, ['confirmed', 'succeeded'], true)) {
                            db()->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ? AND status <> 'paid'")->execute([$previous['id']]);
                        }
                    }
                    break;
                case 'gumroad':
                    // Gumroad has no checkout to reuse or cancel: the same product link works again; a paid sale still arrives by Ping.
                    if ($same && $previous['gumroad_product_id'] && $previous['status'] === 'pending') {
                        $url = db()->prepare('SELECT short_url FROM gumroad_products WHERE gumroad_product_id = ?');
                        $url->execute([$previous['gumroad_product_id']]);
                        if ($productUrl = $url->fetchColumn()) {
                            respond(['gateway' => 'gumroad', 'checkoutUrl' => gumroad_checkout_url($productUrl, $previous['order_no']),
                                     'orderUrl' => order_page_url($previous['order_no'], $previous['access_token'])]);
                        }
                    }
                    if (!$previous['gumroad_sale_id']) {
                        db()->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ? AND status <> 'paid'")->execute([$previous['id']]);
                    }
                    break;
            }
        }
        unset($_SESSION['checkout_order'], $_SESSION['checkout_signature']);
    }

    $referrer = current_referrer();
    $orderNo = 'HB-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));
    $token = bin2hex(random_bytes(24));

    db()->beginTransaction();
    db()->prepare('INSERT INTO orders (order_no, access_token, customer_name, customer_email, referrer_id, product_name, order_type,
                   subtotal, discount_amount, amount, currency, payment_provider)
                   VALUES (?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$orderNo, $token, $name, $email, $referrer['id'] ?? null, $cart['name'], $cart['type'],
                   $cart['subtotal'], $cart['discount'], $cart['total'], $currency, $gateway]);
    $orderId = (int) db()->lastInsertId();
    // Record the books bought (for a bundle: the bundle's books right now), so later bundle changes don't affect this order.
    $item = db()->prepare('INSERT INTO order_items (order_id, book_id, title, unit_price) VALUES (?,?,?,?)');
    foreach ($cart['items'] as $b) {
        $item->execute([$orderId, $b['id'], $b['title'], $cart['type'] === 'bundle' ? 0 : $b['price']]);
    }
    db()->commit();

    $started = false; // set once the gateway accepted the payment, so a failure before it removes the empty order
    $orderUrl = order_page_url($orderNo, $token);
    [$productName, $productDescription] = cart_product_label($cart);

    if ($gateway === 'paddle') {
        $customer = paddle_find_or_create_customer($email, $name);
        $customData = ['order_no' => $orderNo, 'order_type' => $cart['type'], 'books' => (string) $cart['count']]
            + ($referrer ? ['referrer' => $referrer['name'], 'referrer_code' => $referrer['code']] : []);
        // Non-catalog items: prices come from our database, so nothing has to be set up in the Paddle catalog.
        $line = fn (string $title, string $description, int $amount) => [
            'quantity' => 1,
            'price'    => [
                'description' => mb_substr($title, 0, 200),
                'name'        => mb_substr($title, 0, 150),
                'unit_price'  => ['amount' => (string) $amount, 'currency_code' => strtoupper($currency)],
                'product'     => [
                    'name'         => mb_substr($title, 0, 200),
                    'description'  => mb_substr($description, 0, 500),
                    'tax_category' => PADDLE_TAX_CATEGORY,
                ],
            ],
        ];
        $items = $cart['type'] === 'bundle'
            ? [$line($cart['name'], implode(', ', array_column($cart['items'], 'title')), $totalMinor)]
            : array_map(fn ($b) => $line($b['title'] . ' (cookbook PDF)', (string) $b['description'], to_minor_units((float) $b['price'], $currency)), $cart['items']);
        $txn = paddle_request('POST', 'transactions', [
            'items'           => $items,
            'customer_id'     => $customer['id'],
            'currency_code'   => strtoupper($currency),
            'collection_mode' => 'automatic',
            'custom_data'     => $customData,
        ]);
        if (empty($txn['id'])) {
            throw new RuntimeException('Paddle did not return a transaction.');
        }
        $started = true;
        db()->prepare('UPDATE orders SET paddle_transaction_id = ?, paddle_customer_id = ? WHERE id = ?')->execute([$txn['id'], $customer['id'], $orderId]);
        $response = ['gateway' => 'paddle', 'transactionId' => $txn['id'], 'successUrl' => $orderUrl];
    } elseif ($gateway === 'polar') {
        // Polar metadata values must be short strings.
        $metadata = ['order_no' => $orderNo, 'order_type' => $cart['type'], 'books' => (string) $cart['count'],
                     'items' => mb_substr(implode(', ', array_column($cart['items'], 'title')), 0, 500)]
            + ($referrer ? ['referrer' => mb_substr($referrer['name'], 0, 100), 'referrer_code' => $referrer['code']] : []);
        $createCheckout = fn (string $productId) => polar_request('POST', 'checkouts/', [
            'products'             => [$productId],
            // The price comes from our cart, not from the product in Polar.
            'prices'               => [$productId => [['amount_type' => 'fixed', 'price_amount' => $totalMinor, 'price_currency' => $currency]]],
            'customer_email'       => $email,
            'customer_name'        => $name,
            'metadata'             => $metadata,
            'allow_discount_codes' => false,
            'success_url'          => $orderUrl,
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
        $started = true;
        db()->prepare('UPDATE orders SET polar_checkout_id = ? WHERE id = ?')->execute([$checkout['id'], $orderId]);
        $response = ['gateway' => 'polar', 'checkoutUrl' => $checkout['url']];
    } else {
        $product = gumroad_product_for($productName, $productDescription, $totalMinor, $currency);
        $started = true;
        db()->prepare('UPDATE orders SET gumroad_product_id = ? WHERE id = ?')->execute([$product['id'], $orderId]);
        $response = ['gateway' => 'gumroad', 'checkoutUrl' => gumroad_checkout_url($product['url'], $orderNo), 'orderUrl' => $orderUrl];
    }

    $_SESSION['checkout_order'] = $orderId;
    $_SESSION['checkout_signature'] = $signature;
    respond($response);
} catch (Throwable $ex) {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    // The gateway refused the payment: drop the order we just saved so no empty pending order is left behind.
    if (!empty($orderId) && empty($started)) {
        db()->prepare('DELETE FROM order_items WHERE order_id = ?')->execute([$orderId]);
        db()->prepare('DELETE FROM orders WHERE id = ?')->execute([$orderId]);
    }
    error_log('Checkout error: ' . $ex->getMessage());
    fail($ex instanceof RuntimeException ? $ex->getMessage() : 'Could not create the order. Please try again.', 500);
}
