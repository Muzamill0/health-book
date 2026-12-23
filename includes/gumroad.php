<?php
/**
 * Minimal Gumroad API v2 client (no Composer needed).
 * Docs: https://gumroad.com/api and https://gumroad.com/ping
 *
 * How a Gumroad order works:
 *  - Gumroad has no checkout API with a price set per checkout, so each distinct cart (a book, the bundle, a set of
 *    books) is sold as its own Gumroad product, created through the API on first use with the cart's price and name,
 *    and remembered in gumroad_products (price included, so a price change makes a new product).
 *  - The buyer is sent to that product's page with ?wanted=true (straight to checkout) and our order number as
 *    the custom URL parameter "hb_order", which Gumroad returns in the Ping's url_params.
 *  - Gumroad does not send the buyer back to the site after paying, so the site emails the download link
 *    when the Ping arrives, and the order page the buyer left open refreshes until then.
 *  - The Ping (Settings → Advanced → Ping) is signed with X-Gumroad-Signature; the sale is then read back
 *    through the API, which is the source of truth (product, price, refund state).
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';

const GUMROAD_API = 'https://api.gumroad.com/v2/';
const GUMROAD_ORDER_PARAM = 'hb_order';

/** Call the Gumroad API (form-encoded) and return the decoded JSON. Throws on failure. */
function gumroad_request(string $method, string $path, array $params = []): array
{
    if (GUMROAD_ACCESS_TOKEN === '') {
        throw new RuntimeException('Gumroad access token is not configured. Add GUMROAD_ACCESS_TOKEN to the .env file.');
    }
    $params['access_token'] = GUMROAD_ACCESS_TOKEN;
    $url = GUMROAD_API . ltrim($path, '/');
    $ch = curl_init($method === 'GET' ? $url . '?' . http_build_query($params) : $url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    if ($method !== 'GET') {
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($params));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException('Could not reach Gumroad: ' . curl_error($ch));
    }
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $json = json_decode($raw, true) ?: [];
    if ($status >= 400 || empty($json['success'])) {
        throw new RuntimeException('Gumroad: ' . ($json['message'] ?? ('error (HTTP ' . $status . ').')));
    }
    return $json;
}

/**
 * Verify a Ping against its X-Gumroad-Signature header ("t=<unix time>,v1=<hex>"):
 * v1 = hex HMAC-SHA256 of "<t>.<raw body>" with the Ping signing secret. https://gumroad.com/ping
 */
function gumroad_verify_signature(string $payload, string $header, string $secret, int $tolerance = 300): bool
{
    if ($secret === '' || $header === '') {
        return false;
    }
    $t = null;
    $sigs = [];
    foreach (explode(',', $header) as $part) {
        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($k === 't') {
            $t = $v;
        } elseif ($k === 'v1') {
            $sigs[] = $v;
        }
    }
    if ($t === null || !ctype_digit($t) || abs(time() - (int) $t) > $tolerance) {
        return false;
    }
    $expected = hash_hmac('sha256', $t . '.' . $payload, $secret);
    foreach ($sigs as $sig) {
        if (hash_equals($expected, $sig)) {
            return true;
        }
    }
    return false;
}

/**
 * The Gumroad product to sell this cart as: one per distinct name + description + price, created on first use.
 * Returns ['id' => ..., 'url' => short_url]. Set $fresh to skip the remembered one (e.g. it was deleted in Gumroad).
 */
function gumroad_product_for(string $name, string $description, int $amountMinor, string $currency, bool $fresh = false): array
{
    $name = mb_strimwidth(trim($name), 0, 250, '…');
    $key = hash('sha256', implode("\n", [$name, $description, $amountMinor, $currency]));

    $stmt = db()->prepare('SELECT gumroad_product_id, short_url FROM gumroad_products WHERE name_key = ?');
    $stmt->execute([$key]);
    $known = $stmt->fetch();
    if ($known && !$fresh) {
        return ['id' => $known['gumroad_product_id'], 'url' => $known['short_url']];
    }

    $res = gumroad_request('POST', 'products', [
        'name'                => $name,
        'description'         => '<p>' . e($description) . '</p><p>Your PDF download link is emailed to you by ' . e(setting('site_name')) . ' right after payment.</p>',
        'native_type'         => 'digital',
        'price'               => $amountMinor,
        'price_currency_type' => $currency,
        'customizable_price'  => 'false',
    ]);
    $product = $res['product'] ?? [];
    if (empty($product['id']) || empty($product['short_url'])) {
        throw new RuntimeException('Gumroad did not create the product.');
    }
    if (isset($product['published']) && !$product['published']) {
        // Saved as a draft (e.g. unconfirmed email or no payment method connected): buyers could not pay for it.
        // Delete the draft so every retry doesn't leave another one in the Gumroad account; the reason goes to the log.
        error_log('Gumroad saved the product as a draft: ' . ($res['warning'] ?? 'no reason given'));
        try {
            gumroad_request('DELETE', 'products/' . rawurlencode($product['id']));
        } catch (RuntimeException $ex) {
            error_log('Could not delete the Gumroad draft ' . $product['id'] . ': ' . $ex->getMessage());
        }
        throw new RuntimeException('Payments are temporarily unavailable. Please try again later.');
    }
    db()->prepare('INSERT INTO gumroad_products (name_key, name, price_minor, currency, gumroad_product_id, short_url) VALUES (?,?,?,?,?,?)
                   ON DUPLICATE KEY UPDATE gumroad_product_id = VALUES(gumroad_product_id), short_url = VALUES(short_url)')
        ->execute([$key, $name, $amountMinor, $currency, $product['id'], $product['short_url']]);
    return ['id' => $product['id'], 'url' => $product['short_url']];
}

/** The URL that opens Gumroad's checkout for this order's product. */
function gumroad_checkout_url(string $productUrl, string $orderNo): string
{
    return $productUrl . (str_contains($productUrl, '?') ? '&' : '?') . http_build_query(['wanted' => 'true', GUMROAD_ORDER_PARAM => $orderNo]);
}

/**
 * Update our order from a Gumroad sale object (read through the API — the source of truth).
 * $test marks a test purchase (the seller buying their own product), accepted only when GUMROAD_ACCEPT_TEST is on.
 */
function sync_order_from_gumroad_sale(array $order, array $sale, bool $test = false): array
{
    // The sale must be for the product this order was sent to.
    if ($order['gumroad_product_id'] && ($sale['product_id'] ?? '') !== $order['gumroad_product_id']) {
        error_log('Gumroad sale ' . ($sale['id'] ?? '?') . ' is for another product than order ' . $order['order_no']);
        return $order;
    }
    $updates = ['gumroad_sale_id' => $sale['id'] ?? $order['gumroad_sale_id']];

    $refunded = !empty($sale['refunded']) || !empty($sale['chargedback']);
    $currency = strtolower($sale['currency'] ?? $order['currency']);
    $price = (int) ($sale['price'] ?? 0);
    $expected = to_minor_units((float) $order['amount'], $order['currency']);

    if ($refunded) {
        $status = 'refunded';
    } elseif ($test && !GUMROAD_ACCEPT_TEST) {
        error_log('Gumroad test purchase ignored for ' . $order['order_no'] . ' (set GUMROAD_ACCEPT_TEST=true to accept test purchases)');
        return $order;
    } elseif ($currency === strtolower($order['currency']) && $price < $expected && !$test) {
        // Paid less than the order total (e.g. a discount or purchasing-power pricing on the Gumroad side).
        error_log("Gumroad sale for {$order['order_no']} paid $price, expected $expected");
        $status = $order['status'] === 'paid' ? 'paid' : 'failed';
    } else {
        $status = 'paid';
    }
    if ($order['status'] === 'refunded') {
        $status = 'refunded'; // a late sale ping must not undo a refund
    }
    $updates['status'] = $status;

    if ($status === 'paid' || $status === 'refunded') {
        $tax = (int) ($sale['tax_cents'] ?? 0);
        $total = $price + (empty($sale['tax_included_in_price']) ? $tax : 0);
        if ($total > 0) {
            $updates['amount'] = from_minor_units($total, $currency);
            $updates['tax_amount'] = from_minor_units($tax, $currency);
        }
        if (!empty($sale['order_id'])) {
            $updates['invoice_number'] = (string) $sale['order_id'];
        }
    }
    return order_after_paid(order_update($order, $updates));
}

/**
 * Handle a verified Ping (form fields as parsed by PHP). Returns [order|null, result text].
 */
function gumroad_handle_ping(array $ping): array
{
    $saleId = (string) ($ping['sale_id'] ?? '');
    $orderNo = (string) ($ping['url_params'][GUMROAD_ORDER_PARAM] ?? '');
    $resource = (string) ($ping['resource_name'] ?? 'sale');
    if ($saleId === '') {
        return [null, 'Ignored (no sale_id)'];
    }

    $order = null;
    $stmt = db()->prepare("SELECT * FROM orders WHERE gumroad_sale_id = ? AND payment_provider = 'gumroad'");
    $stmt->execute([$saleId]);
    $order = $stmt->fetch() ?: null;
    if (!$order && $orderNo !== '') {
        $stmt = db()->prepare("SELECT * FROM orders WHERE order_no = ? AND payment_provider = 'gumroad'");
        $stmt->execute([$orderNo]);
        $order = $stmt->fetch() ?: null;
    }
    if (!$order) {
        return [null, 'No matching order'];
    }
    // Do not attach a sale to an order that already has a different one.
    if ($order['gumroad_sale_id'] && $order['gumroad_sale_id'] !== $saleId) {
        return [$order, 'Ignored: order already has sale ' . $order['gumroad_sale_id']];
    }

    $sale = gumroad_request('GET', 'sales/' . rawurlencode($saleId))['sale'] ?? [];
    if (!$sale) {
        throw new RuntimeException('Gumroad returned no sale for ' . $saleId);
    }
    $test = filter_var($ping['test'] ?? false, FILTER_VALIDATE_BOOLEAN);
    $order = sync_order_from_gumroad_sale($order, $sale, $test);
    return [$order, ucfirst($resource) . ': order is ' . $order['status'] . ($test ? ' (test purchase)' : '')];
}

/**
 * Look for this order's sale in Gumroad (a safety net when the Ping did not arrive) and update the order.
 * Matches a sale of the order's product, by the buyer's email, made after the order, not linked to another order.
 */
function gumroad_sync_order(array $order): array
{
    if ($order['status'] === 'refunded' || !$order['gumroad_product_id']) {
        return $order;
    }
    if ($order['gumroad_sale_id']) {
        if ($order['status'] === 'paid') {
            return $order;
        }
        $sale = gumroad_request('GET', 'sales/' . rawurlencode($order['gumroad_sale_id']))['sale'] ?? [];
        return $sale ? sync_order_from_gumroad_sale($order, $sale) : $order;
    }
    $found = gumroad_request('GET', 'sales', [
        'product_id' => $order['gumroad_product_id'],
        'email'      => $order['customer_email'],
        'after'      => date('Y-m-d', strtotime($order['created_at'] . ' -1 day')),
    ]);
    $used = db()->prepare('SELECT 1 FROM orders WHERE gumroad_sale_id = ?');
    foreach ($found['sales'] ?? [] as $sale) {
        if (strtotime($sale['created_at'] ?? '') < strtotime($order['created_at']) - 60) {
            continue;
        }
        $used->execute([$sale['id']]);
        if ($used->fetchColumn()) {
            continue;
        }
        return sync_order_from_gumroad_sale($order, $sale);
    }
    return $order;
}

/** Re-check recent unpaid Gumroad orders. Returns how many became paid. */
function gumroad_sync_pending(int $limit = 20): int
{
    if (GUMROAD_ACCESS_TOKEN === '') {
        return 0;
    }
    $stmt = db()->prepare("SELECT * FROM orders WHERE payment_provider = 'gumroad' AND gumroad_product_id IS NOT NULL
                           AND status IN ('pending', 'failed', 'processing') AND created_at >= NOW() - INTERVAL 14 DAY
                           ORDER BY id DESC LIMIT " . max(1, $limit));
    $stmt->execute();
    $paid = 0;
    foreach ($stmt->fetchAll() as $order) {
        try {
            if (gumroad_sync_order($order)['status'] === 'paid') {
                $paid++;
            }
        } catch (RuntimeException $ex) {
            error_log('Gumroad sync failed for ' . $order['order_no'] . ': ' . $ex->getMessage());
        }
    }
    return $paid;
}
