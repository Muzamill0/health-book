<?php
require_once __DIR__ . '/../includes/polar.php';
require_admin();

$mask = fn (string $v) => $v === '' ? null : substr($v, 0, 10) . '…' . substr($v, -4);
$keys = [
    'POLAR_ACCESS_TOKEN'   => ['Organization access token (server-side)', POLAR_ACCESS_TOKEN],
    'POLAR_WEBHOOK_SECRET' => ['Webhook secret', POLAR_WEBHOOK_SECRET],
];

// Optional live check that the token works in this environment.
$check = null;
if (isset($_GET['test']) && POLAR_ACCESS_TOKEN !== '') {
    try {
        $org = polar_request('GET', 'organizations/')['items'][0] ?? [];
        $msg = 'Connected to Polar (' . POLAR_ENV . ')' . (!empty($org['name']) ? ' — organization “' . $org['name'] . '”' : '') . '.';
        $check = ['success', $msg];
    } catch (RuntimeException $ex) {
        $check = ['error', 'Polar rejected the request: ' . $ex->getMessage()];
    }
}

$dashboard = POLAR_ENV === 'production' ? 'https://polar.sh/dashboard' : 'https://sandbox.polar.sh/dashboard';
$adminTitle = 'Polar Payments';
require __DIR__ . '/_top.php';
?>
<?php if ($check): ?><div class="alert <?= e($check[0]) ?>"><?= e($check[1]) ?></div><?php endif; ?>
<div class="panel">
    <div class="panel__head">
        <h2>Configuration</h2>
        <span>
            <span class="badge <?= POLAR_ENV === 'production' ? 'badge-paid' : 'badge-pending' ?>"><?= POLAR_ENV === 'production' ? 'Live' : 'Sandbox' ?> mode</span>
            <?php if (POLAR_ACCESS_TOKEN !== ''): ?><a class="btn btn-sm btn-light" href="?test=1">Test connection</a><?php endif; ?>
        </span>
    </div>
    <div class="table-wrap">
    <table>
        <thead><tr><th>.env variable</th><th>Description</th><th>Value</th></tr></thead>
        <tbody>
            <tr><td><code>POLAR_ENV</code></td><td>sandbox or production</td><td><code><?= e(POLAR_ENV) ?></code></td></tr>
            <?php foreach ($keys as $name => [$label, $value]): ?>
            <tr>
                <td><code><?= e($name) ?></code></td>
                <td><?= e($label) ?></td>
                <td><?= $value === '' ? '<span class="badge badge-failed">Not set</span>' : '<span class="badge badge-paid">Set</span> <code>' . e($mask($value)) . '</code>' ?></td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</div>

<div class="panel">
    <h2>How to set up</h2>
    <div class="alert info" style="margin:0">
        1. In <a href="<?= e($dashboard) ?>" target="_blank" rel="noopener">Polar (<?= POLAR_ENV === 'production' ? 'live' : 'sandbox' ?>)</a> → <strong>Settings → Developers</strong>: create an <strong>Organization Access Token</strong> and paste it into <code>.env</code> as <code>POLAR_ACCESS_TOKEN</code>.<br>
        2. <strong>Products</strong>: nothing to set up. For every order the site uses a private Polar product named after what is bought (the book title, the bundle name, or the list of books), creating it on first use — so buyers see that name on Polar’s payment page and receipt. These products’ own prices are never charged: every checkout is charged your cart total.<br>
        3. <strong>Settings → Webhooks</strong>: add an endpoint <code><?= e(url('webhook.php')) ?></code>, format <em>Raw</em>, with events <code>order.paid</code> and <code>order.refunded</code>; copy its secret into <code>POLAR_WEBHOOK_SECRET</code>. Received webhooks appear in <a href="webhooks.php">Webhook Log</a>.<br>
        4. Test in sandbox with card <code>4242 4242 4242 4242</code>, any future expiry and any CVC. When ready, set <code>POLAR_ENV=production</code> and use your live token and webhook secret.<br>
        5. Polar is the merchant of record: it adds sales tax/VAT where required and emails the buyer a receipt. A full refund in Polar marks the order refunded and stops its downloads.
    </div>
</div>
<?php require __DIR__ . '/_bottom.php'; ?>
