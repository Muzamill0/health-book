<?php
/**
 * Minimal Polar API client (no Composer needed).
 * Docs: https://docs.polar.sh/api-reference
 *
 * Every order uses one Polar product (Admin → Payments). The cart total from our database is sent
 * as that product's ad-hoc price when the checkout is created, so books and prices are never set up in Polar.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';

function polar_api_base(): string
{
    return POLAR_ENV === 'production' ? 'https://api.polar.sh/v1' : 'https://sandbox-api.polar.sh/v1';
}

function polar_dashboard_base(): string
{
    return POLAR_ENV === 'production' ? 'https://polar.sh/dashboard' : 'https://sandbox.polar.sh/dashboard';
}

/** Polar dashboard link for an order (admin convenience). */
function polar_order_dashboard_url(string $orderId): ?string
{
    return polar_dashboard_url('sales', $orderId);
}

/** Polar dashboard link for an item in a section (sales, products). Needs the organization slug, looked up once and saved. */
function polar_dashboard_url(string $section, string $id): ?string
{
    $key = 'polar_org_slug_' . POLAR_ENV;
    $slug = setting($key);
    if ($slug === '' && POLAR_ACCESS_TOKEN !== '') {
        try {
            $slug = (string) (polar_request('GET', 'organizations/')['items'][0]['slug'] ?? '');
            if ($slug !== '') {
                save_setting($key, $slug);
            }
        } catch (RuntimeException $ex) {
            error_log('Could not look up the Polar organization: ' . $ex->getMessage());
        }
    }
    return $slug === '' ? null : polar_dashboard_base() . '/' . rawurlencode($slug) . '/' . $section . '/' . rawurlencode($id);
}

/** Call the Polar API and return the decoded JSON response. */
function polar_request(string $method, string $path, ?array $body = null, array $query = []): array
{
    if (POLAR_ACCESS_TOKEN === '') {
        throw new RuntimeException('Polar access token is not configured. Add POLAR_ACCESS_TOKEN to the .env file.');
    }
    $ch = curl_init(polar_api_base() . '/' . ltrim($path, '/') . ($query ? '?' . http_build_query($query) : ''));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => $method,
        CURLOPT_TIMEOUT        => 30,
        CURLOPT_HTTPHEADER     => [
            'Authorization: Bearer ' . POLAR_ACCESS_TOKEN,
            'Content-Type: application/json',
            'Accept: application/json',
        ],
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    $raw = curl_exec($ch);
    if ($raw === false) {
        throw new RuntimeException('Could not reach Polar: ' . curl_error($ch));
    }
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $json = json_decode($raw, true) ?: [];
    if ($status >= 400) {
        $detail = $json['detail'] ?? null;
        if (is_array($detail)) {
            // Validation errors: a list of {loc, msg}. Show each distinct message once.
            $messages = array_unique(array_map(fn ($d) => (string) ($d['msg'] ?? ''), $detail));
            // Polar also reports the request shapes it did not match ("Field required"); keep the real problem when there is one.
            $useful = array_diff($messages, ['Field required']);
            $detail = implode(' ', $useful ?: $messages);
        }
        throw new RuntimeException(trim((string) ($detail ?: 'Polar error (HTTP ' . $status . ').')));
    }
    return $json;
}

/**
 * Verify a webhook (Standard Webhooks format: webhook-id, webhook-timestamp, webhook-signature headers).
 * The signature is base64(HMAC-SHA256("{id}.{timestamp}.{body}")). Polar signs with the secret string itself;
 * the base64-decoded form of the "whsec_" secret is also accepted, so either way of reading it works.
 * https://docs.polar.sh/integrate/webhooks/delivery
 */
function polar_verify_signature(string $payload, string $id, string $timestamp, string $signatures, string $secret, int $tolerance = 300): bool
{
    if ($id === '' || !ctype_digit($timestamp) || abs(time() - (int) $timestamp) > $tolerance || $secret === '') {
        return false;
    }
    $keys = [$secret];
    if (str_starts_with($secret, 'whsec_') && ($decoded = base64_decode(substr($secret, 6), true)) !== false) {
        $keys[] = $decoded;
    }
    $signed = $id . '.' . $timestamp . '.' . $payload;
    foreach ($keys as $key) {
        $expected = base64_encode(hash_hmac('sha256', $signed, $key, true));
        foreach (preg_split('/\s+/', trim($signatures)) as $sig) {
            [$version, $value] = array_pad(explode(',', $sig, 2), 2, '');
            if ($version === 'v1' && hash_equals($expected, $value)) {
                return true;
            }
        }
    }
    return false;
}

/**
 * The Polar product to sell this cart under, so Polar's payment page and receipt show what the buyer is buying
 * (e.g. the book's title). Polar takes the name from the product, so there is one private product per distinct
 * name + description, created on first use and remembered in polar_products. Its own price is never charged:
 * every checkout sends the cart total as an ad-hoc price.
 * Set $fresh to skip the remembered product (e.g. after it was archived in Polar).
 */
function polar_product_for(string $name, string $description, int $amountMinor, string $currency, bool $fresh = false): string
{
    $name = mb_strimwidth(trim($name), 0, 64, '…');           // Polar: 3–64 characters
    if (mb_strlen($name) < 3) {
        $name .= str_repeat('.', 3 - mb_strlen($name));
    }
    $key = hash('sha256', POLAR_ENV . "\n" . $name . "\n" . $description);

    $stmt = db()->prepare('SELECT polar_product_id FROM polar_products WHERE name_key = ?');
    $stmt->execute([$key]);
    $known = $stmt->fetchColumn();
    if ($known && !$fresh) {
        return $known;
    }

    $product = polar_request('POST', 'products/', [
        'name'        => $name,
        'description' => $description,
        'visibility'  => 'private', // not listed on a Polar storefront; only reachable through our checkouts
        'prices'      => [['amount_type' => 'fixed', 'price_amount' => max(50, $amountMinor), 'price_currency' => $currency]],
    ]);
    if (empty($product['id'])) {
        throw new RuntimeException('Polar did not create the product.');
    }
    db()->prepare('INSERT INTO polar_products (name_key, environment, name, polar_product_id) VALUES (?,?,?,?)
                   ON DUPLICATE KEY UPDATE polar_product_id = VALUES(polar_product_id)')
        ->execute([$key, POLAR_ENV, $name, $product['id']]);
    return $product['id'];
}

/** The order's paid Polar order (if any) for a checkout that has succeeded. */
function polar_order_for_checkout(string $checkoutId): ?array
{
    $found = polar_request('GET', 'orders/', null, ['checkout_id' => $checkoutId, 'limit' => 10]);
    foreach ($found['items'] ?? [] as $o) {
        if (($o['checkout_id'] ?? '') === $checkoutId) {
            return $o;
        }
    }
    return null;
}

/** Find our order for a Polar order object: by checkout id, then by the order number in its metadata. */
function polar_find_local_order(array $polarOrder): ?array
{
    if (!empty($polarOrder['checkout_id'])) {
        $stmt = db()->prepare('SELECT * FROM orders WHERE polar_checkout_id = ?');
        $stmt->execute([$polarOrder['checkout_id']]);
        if ($order = $stmt->fetch()) {
            return $order;
        }
    }
    if (!empty($polarOrder['metadata']['order_no'])) {
        $stmt = db()->prepare("SELECT * FROM orders WHERE order_no = ? AND payment_provider = 'polar'");
        $stmt->execute([(string) $polarOrder['metadata']['order_no']]);
        if ($order = $stmt->fetch()) {
            return $order;
        }
    }
    return null;
}

/** Apply column changes to an order row and return the updated row. */
function polar_update_order(array $order, array $updates): array
{
    $changed = array_filter($updates, fn ($v, $k) => (string) $order[$k] !== (string) $v, ARRAY_FILTER_USE_BOTH);
    if ($changed) {
        $set = implode(', ', array_map(fn ($k) => "$k = ?", array_keys($changed)));
        if (($changed['status'] ?? '') === 'paid') {
            $set .= ', paid_at = COALESCE(paid_at, NOW())';
        }
        db()->prepare("UPDATE orders SET $set WHERE id = ?")->execute([...array_values($changed), $order['id']]);
        $order = array_merge($order, $changed);
    }
    return $order;
}

/** Update our order from a Polar order object (from the API or an order.* webhook). */
function sync_order_from_polar_order(array $polarOrder): ?array
{
    $order = polar_find_local_order($polarOrder);
    if (!$order) {
        return null;
    }
    $polarStatus = $polarOrder['status'] ?? '';
    // A partial refund keeps the purchase (and its downloads); only a full refund revokes it.
    $status = match ($polarStatus) {
        'paid', 'partially_refunded' => 'paid',
        'refunded'                   => 'refunded',
        default                      => $order['status'] === 'paid' ? 'paid' : 'pending',
    };
    // Webhooks can arrive late or out of order: a late order.paid must not undo a refund.
    if ($order['status'] === 'refunded' && $status === 'paid') {
        $status = 'refunded';
    }

    $updates = ['status' => $status, 'polar_order_id' => $polarOrder['id'] ?? $order['polar_order_id']];
    if (!empty($polarOrder['customer_id'])) {
        $updates['polar_customer_id'] = $polarOrder['customer_id'];
    }
    if (in_array($polarStatus, ['paid', 'partially_refunded', 'refunded'], true)) {
        $currency = strtolower($polarOrder['currency'] ?? $order['currency']);
        if (isset($polarOrder['total_amount'])) {
            // What the buyer actually paid, including any tax Polar added.
            $updates['amount'] = from_minor_units((int) $polarOrder['total_amount'], $currency);
            $updates['tax_amount'] = from_minor_units((int) ($polarOrder['tax_amount'] ?? 0), $currency);
        }
        if (!empty($polarOrder['invoice_number'])) {
            $updates['invoice_number'] = $polarOrder['invoice_number'];
        }
    }
    $order = polar_update_order($order, $updates);
    if ($order['status'] === 'paid' && empty($order['receipt_sent_at'])) {
        // Email the buyer their download link (once per order; a failure is logged and retried on the next sync).
        if (send_order_email($order) === null) {
            $order['receipt_sent_at'] = date('Y-m-d H:i:s');
        }
    }
    return $order;
}

/**
 * Check an unpaid order's checkout with Polar and update it.
 * Returns the order; its status is 'processing' (not saved) while Polar is still settling a completed checkout.
 */
function polar_sync_order(array $order): array
{
    if ($order['status'] === 'paid' || $order['status'] === 'refunded' || !$order['polar_checkout_id']) {
        return $order;
    }
    $checkout = polar_request('GET', 'checkouts/' . rawurlencode($order['polar_checkout_id']));
    switch ($checkout['status'] ?? '') {
        case 'succeeded':
            $polarOrder = polar_order_for_checkout($order['polar_checkout_id']);
            if ($polarOrder) {
                $order = sync_order_from_polar_order($polarOrder) ?? $order;
            }
            if ($order['status'] !== 'paid') {
                $order['status'] = 'processing';
            }
            return $order;
        case 'confirmed':
            $order['status'] = 'processing'; // payment submitted, Polar is confirming it
            return $order;
        case 'failed':
            return polar_update_order($order, ['status' => 'failed']);
        case 'expired':
            return polar_update_order($order, ['status' => 'cancelled']);
        default:
            return $order; // open: the buyer has not paid yet
    }
}

/**
 * Re-check recent unpaid Polar orders against Polar and update them.
 * A safety net for when the buyer's redirect or the webhook didn't reach us.
 * Returns how many orders became paid.
 */
function polar_sync_pending(int $limit = 20): int
{
    if (POLAR_ACCESS_TOKEN === '') {
        return 0;
    }
    $stmt = db()->prepare("SELECT * FROM orders WHERE payment_provider = 'polar' AND polar_checkout_id IS NOT NULL
                           AND status IN ('pending', 'failed', 'processing') AND created_at >= NOW() - INTERVAL 14 DAY
                           ORDER BY id DESC LIMIT " . max(1, $limit));
    $stmt->execute();
    $paid = 0;
    foreach ($stmt->fetchAll() as $order) {
        try {
            if (polar_sync_order($order)['status'] === 'paid') {
                $paid++;
            }
        } catch (RuntimeException $ex) {
            error_log('Polar sync failed for ' . $order['order_no'] . ': ' . $ex->getMessage());
        }
    }
    return $paid;
}

/**
 * A link to the order's invoice PDF. Polar builds the invoice on request, so the first call
 * may only start it; returns null until it is ready.
 */
function polar_invoice_url(string $polarOrderId): ?string
{
    try {
        return polar_request('GET', 'orders/' . rawurlencode($polarOrderId) . '/invoice')['url'] ?? null;
    } catch (RuntimeException $ex) {
        try {
            polar_request('POST', 'orders/' . rawurlencode($polarOrderId) . '/invoice');
        } catch (RuntimeException $ex2) {
            error_log('Could not generate invoice for ' . $polarOrderId . ': ' . $ex2->getMessage());
        }
        return null;
    }
}
