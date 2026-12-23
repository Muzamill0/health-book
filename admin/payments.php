<?php
require_once __DIR__ . '/../includes/payments.php';
require_admin();

// Choose the gateway buyers pay with. The other gateways' webhooks keep working for their existing orders.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_check();
    $chosen = (string) ($_POST['payment_gateway'] ?? '');
    if (!isset(PAYMENT_GATEWAYS[$chosen])) {
        flash('Unknown payment gateway.', 'error');
    } else {
        save_setting('payment_gateway', $chosen);
        flash('Buyers now pay with ' . gateway_name($chosen) . '.' . (gateway_ready($chosen) ? '' : ' Its keys are not set yet, so checkout is disabled until you add them to .env.'),
              gateway_ready($chosen) ? 'success' : 'error');
    }
    redirect('payments.php');
}

$mask = fn (string $v) => $v === '' ? null : substr($v, 0, 10) . '…' . substr($v, -4);
$active = active_gateway();
$hookUrl = url('webhook.php');

$sections = [
    'paddle' => [
        'mode' => PADDLE_ENV,
        'vars' => [
            'PADDLE_ENV'            => ['sandbox or production', PADDLE_ENV, false],
            'PADDLE_API_KEY'        => ['API key (server-side)', PADDLE_API_KEY, true],
            'PADDLE_CLIENT_TOKEN'   => ['Client-side token', PADDLE_CLIENT_TOKEN, true],
            'PADDLE_WEBHOOK_SECRET' => ['Webhook secret key', PADDLE_WEBHOOK_SECRET, true],
            'PADDLE_TAX_CATEGORY'   => ['Tax category for products', PADDLE_TAX_CATEGORY, false],
        ],
    ],
    'polar' => [
        'mode' => POLAR_ENV,
        'vars' => [
            'POLAR_ENV'            => ['sandbox or production', POLAR_ENV, false],
            'POLAR_ACCESS_TOKEN'   => ['Organization access token (server-side)', POLAR_ACCESS_TOKEN, true],
            'POLAR_WEBHOOK_SECRET' => ['Webhook secret', POLAR_WEBHOOK_SECRET, true],
        ],
    ],
    'gumroad' => [
        'mode' => GUMROAD_ACCEPT_TEST ? 'sandbox' : 'production',
        'vars' => [
            'GUMROAD_ACCESS_TOKEN' => ['Access token of your Gumroad application', GUMROAD_ACCESS_TOKEN, true],
            'GUMROAD_PING_SECRET'  => ['Ping signing secret', GUMROAD_PING_SECRET, true],
            'GUMROAD_ACCEPT_TEST'  => ['Accept test purchases as paid (testing only)', GUMROAD_ACCEPT_TEST ? 'true' : 'false', false],
        ],
    ],
];

// Optional live check that a gateway's key works.
$check = null;
$test = (string) ($_GET['test'] ?? '');
if ($test !== '' && isset(PAYMENT_GATEWAYS[$test])) {
    try {
        $msg = match ($test) {
            'paddle'  => (function () { paddle_request('GET', 'event-types'); return 'Connected to Paddle (' . PADDLE_ENV . ').'; })(),
            'polar'   => (function () {
                $org = polar_request('GET', 'organizations/')['items'][0] ?? [];
                return 'Connected to Polar (' . POLAR_ENV . ')' . (!empty($org['name']) ? ' — organization “' . $org['name'] . '”' : '') . '.';
            })(),
            'gumroad' => (function () {
                $user = gumroad_request('GET', 'user')['user'] ?? [];
                return 'Connected to Gumroad' . (!empty($user['name']) ? ' — account “' . $user['name'] . '”' : '') . '.';
            })(),
        };
        $check = ['success', $msg];
    } catch (RuntimeException $ex) {
        $check = ['error', gateway_name($test) . ' rejected the request: ' . $ex->getMessage()];
    }
}

$adminTitle = 'Payments';
require __DIR__ . '/_top.php';
?>
<?php if ($check): ?><div class="alert <?= e($check[0]) ?>"><?= e($check[1]) ?></div><?php endif; ?>

<form class="panel form" method="post">
    <?= csrf_field() ?>
    <h2>Payment gateway buyers use</h2>
    <div class="form-row">
        <?php foreach (PAYMENT_GATEWAYS as $key => $label): ?>
            <label style="display:flex;gap:.5rem;align-items:center;font-weight:normal;margin:.3rem 0">
                <input type="radio" name="payment_gateway" value="<?= e($key) ?>" <?= $active === $key ? 'checked' : '' ?>>
                <strong><?= e($label) ?></strong>
                <?= gateway_ready($key) ? '<span class="badge badge-paid">Keys set</span>' : '<span class="badge badge-failed">Keys missing</span>' ?>
                <?= $active === $key ? '<span class="badge badge-ref">Active</span>' : '' ?>
            </label>
        <?php endforeach; ?>
        <small class="muted">Only the active gateway is offered at checkout. Webhooks of all three keep working, so orders already made through another gateway still update (paid, refunded).</small>
    </div>
    <button class="btn" type="submit">Save</button>
</form>

<?php foreach ($sections as $key => $sec): ?>
<div class="panel">
    <div class="panel__head">
        <h2><?= e(gateway_name($key)) ?></h2>
        <span>
            <?php if ($key !== 'gumroad'): ?>
                <span class="badge <?= $sec['mode'] === 'production' ? 'badge-paid' : 'badge-pending' ?>"><?= $sec['mode'] === 'production' ? 'Live' : 'Sandbox' ?> mode</span>
            <?php elseif (GUMROAD_ACCEPT_TEST): ?>
                <span class="badge badge-pending">Test purchases accepted</span>
            <?php endif; ?>
            <?php if (gateway_ready($key) || ($key === 'polar' && POLAR_ACCESS_TOKEN !== '')): ?><a class="btn btn-sm btn-light" href="?test=<?= e($key) ?>">Test connection</a><?php endif; ?>
        </span>
    </div>
    <div class="table-wrap">
    <table>
        <thead><tr><th>.env variable</th><th>Description</th><th>Value</th></tr></thead>
        <tbody>
        <?php foreach ($sec['vars'] as $name => [$label, $value, $secret]): ?>
            <tr>
                <td><code><?= e($name) ?></code></td>
                <td><?= e($label) ?></td>
                <td><?php if (!$secret): ?><code><?= e($value) ?></code>
                    <?php else: ?><?= $value === '' ? '<span class="badge badge-failed">Not set</span>' : '<span class="badge badge-paid">Set</span> <code>' . e($mask($value)) . '</code>' ?><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <div class="alert info" style="margin:12px 0 0">
    <?php if ($key === 'paddle'): ?>
        1. <a href="<?= PADDLE_ENV === 'production' ? 'https://vendors.paddle.com' : 'https://sandbox-vendors.paddle.com' ?>" target="_blank" rel="noopener">Paddle</a> → <strong>Developer tools → Authentication</strong>: create an <strong>API key</strong> and a <strong>client-side token</strong>; put them in <code>.env</code> as <code>PADDLE_API_KEY</code> and <code>PADDLE_CLIENT_TOKEN</code>.<br>
        2. <strong>Checkout → Checkout settings</strong>: set the <em>Default payment link</em> to <code><?= e(url('checkout.php')) ?></code>. For live, also add your domain under <em>Website approval</em>.<br>
        3. <strong>Developer tools → Notifications</strong>: destination <code><?= e($hookUrl) ?></code> with events <code>transaction.completed</code>, <code>transaction.paid</code>, <code>transaction.payment_failed</code>, <code>transaction.past_due</code>, <code>transaction.canceled</code>; copy its secret into <code>PADDLE_WEBHOOK_SECRET</code>.<br>
        4. Sandbox test card <code>4242 4242 4242 4242</code>, any future expiry, CVC <code>100</code>. Paddle is the merchant of record and shows one line per book at checkout.
    <?php elseif ($key === 'polar'): ?>
        1. <a href="<?= POLAR_ENV === 'production' ? 'https://polar.sh/dashboard' : 'https://sandbox.polar.sh/dashboard' ?>" target="_blank" rel="noopener">Polar</a> → <strong>Settings → Developers</strong>: create an <strong>Organization Access Token</strong>; put it in <code>.env</code> as <code>POLAR_ACCESS_TOKEN</code>.<br>
        2. <strong>Products</strong>: nothing to set up — the site creates a private product per name on first use (see <a href="polar-products.php">Polar Products</a>); every checkout is charged your cart total.<br>
        3. <strong>Settings → Webhooks</strong>: endpoint <code><?= e($hookUrl) ?></code>, format <em>Raw</em>, events <code>order.paid</code> and <code>order.refunded</code>; copy its secret into <code>POLAR_WEBHOOK_SECRET</code>.<br>
        4. Sandbox test card <code>4242 4242 4242 4242</code>. Polar is the merchant of record; a full refund stops the order’s downloads.
    <?php else: ?>
        1. <a href="https://gumroad.com/settings/advanced" target="_blank" rel="noopener">Gumroad → Settings → Advanced</a> → <strong>Applications</strong>: create an application (any name; redirect URI <code><?= e(url()) ?></code>), open it and click <strong>Generate access token</strong>; put it in <code>.env</code> as <code>GUMROAD_ACCESS_TOKEN</code>.<br>
        2. Same page → <strong>Ping</strong>: set the endpoint to <code><?= e($hookUrl) ?></code>, turn on <strong>signing</strong> and copy the secret into <code>GUMROAD_PING_SECRET</code>.<br>
        3. <strong>Products</strong>: nothing to set up — the site creates a Gumroad product per name and price on first use (see <a href="gumroad-products.php">Gumroad Products</a>). Gumroad charges the product’s price, so a book whose price changes gets a new product. Keep <strong>purchasing power parity</strong> and discount codes off for them: a sale paid below the order total is marked failed.<br>
        4. Gumroad does not send buyers back to the site: checkout opens Gumroad in a new tab while the order page waits, and the download link is emailed when the payment is confirmed — so the <strong>email (MAIL_*)</strong> settings must be set.<br>
        5. Testing: buying your own product records a free test purchase. Set <code>GUMROAD_ACCEPT_TEST=true</code> only while testing, so such purchases count as paid; set it back to <code>false</code> before going live. Gumroad is the merchant of record and charges its own fee.
    <?php endif; ?>
    </div>
</div>
<?php endforeach; ?>
<?php require __DIR__ . '/_bottom.php'; ?>
