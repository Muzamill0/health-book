<?php
/**
 * The payment gateways (Paddle, Polar, Gumroad) side by side.
 * Buyers pay through the one chosen in Admin → Payments (setting "payment_gateway"); the webhooks and
 * syncing of all three stay active, so an order keeps updating through the gateway it was paid with.
 */
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/paddle.php';
require_once __DIR__ . '/polar.php';
require_once __DIR__ . '/gumroad.php';

const PAYMENT_GATEWAYS = ['paddle' => 'Paddle', 'polar' => 'Polar', 'gumroad' => 'Gumroad'];

/** Whether a gateway has the keys it needs to take payments. */
function gateway_ready(string $gateway): bool
{
    return match ($gateway) {
        'paddle'  => PADDLE_API_KEY !== '' && PADDLE_CLIENT_TOKEN !== '',
        'polar'   => POLAR_ACCESS_TOKEN !== '',
        'gumroad' => GUMROAD_ACCESS_TOKEN !== '' && GUMROAD_PING_SECRET !== '',
        default   => false,
    };
}

/** The gateway buyers pay with (Admin → Payments). Defaults to Polar. */
function active_gateway(): string
{
    $g = setting('payment_gateway', 'polar');
    return isset(PAYMENT_GATEWAYS[$g]) ? $g : 'polar';
}

function gateway_name(string $gateway): string
{
    return PAYMENT_GATEWAYS[$gateway] ?? ucfirst($gateway);
}

/** Apply column changes to an order row and return the updated row (sets paid_at the first time it becomes paid). */
function order_update(array $order, array $updates): array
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

/** After an order is (or stays) paid: email the buyer their download link, once. */
function order_after_paid(array $order): array
{
    if ($order['status'] === 'paid' && empty($order['receipt_sent_at'])) {
        if (send_order_email($order) === null) {
            $order['receipt_sent_at'] = date('Y-m-d H:i:s');
        }
    }
    return $order;
}

/**
 * Check an unpaid order with the gateway it was made with and update it.
 * Its status may come back as 'processing' (not saved) while the gateway is still settling the payment.
 */
function sync_order(array $order): array
{
    return match ($order['payment_provider']) {
        'paddle'  => paddle_sync_order($order),
        'polar'   => polar_sync_order($order),
        'gumroad' => gumroad_sync_order($order),
        default   => $order,
    };
}

/** Re-check recent unpaid orders of every gateway. Returns how many became paid. */
function sync_pending_orders(int $limit = 20): int
{
    return paddle_sync_pending($limit) + polar_sync_pending($limit) + gumroad_sync_pending($limit);
}

/** What the gateway's payment page and receipt show as the product, for a cart. Returns [name, description]. */
function cart_product_label(array $cart): array
{
    $titles = array_column($cart['items'], 'title');
    if ($cart['type'] === 'bundle') {
        return [setting('bundle_name'), count($titles) . ' cookbooks + bonuses (PDF download): ' . implode(', ', $titles)];
    }
    if (count($titles) === 1) {
        return [$titles[0], 'Cookbook (PDF download)'];
    }
    return [count($titles) . ' cookbooks: ' . implode(', ', $titles), count($titles) . ' cookbooks (PDF download): ' . implode(', ', $titles)];
}
