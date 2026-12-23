<?php
require_once __DIR__ . '/../includes/payments.php';
require_admin();

// Resend a paid order's confirmation email (download link) to the buyer.
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'resend_email') {
    csrf_check();
    $stmt = db()->prepare('SELECT * FROM orders WHERE id = ?');
    $stmt->execute([(int) ($_POST['id'] ?? 0)]);
    $order = $stmt->fetch();
    $error = $order ? send_order_email($order, true) : 'Order not found.';
    flash($error === null ? 'Email sent to ' . $order['customer_email'] . '.' : 'Email not sent: ' . $error, $error === null ? 'success' : 'error');
    redirect('orders.php?' . http_build_query(array_filter(['q' => $order['order_no'] ?? '', 'provider' => 'all'])));
}

if (!isset($_GET['export'])) {
    $justPaid = sync_pending_orders(isset($_GET['sync']) ? 100 : 20);
    if (isset($_GET['sync'])) {
        flash($justPaid ? $justPaid . ' order' . ($justPaid === 1 ? '' : 's') . ' confirmed as paid.' : 'Checked with the payment gateways — no new payments found.');
        redirect('orders.php');
    }
    if ($justPaid) {
        flash($justPaid . ' payment' . ($justPaid === 1 ? '' : 's') . ' confirmed and marked as paid.');
    }
}

$status = $_GET['status'] ?? '';
$provider = $_GET['provider'] ?? 'current';
$q = trim((string) ($_GET['q'] ?? ''));
$ref = (string) ($_GET['ref'] ?? '');
$where = [];
$args = [];
if ($status !== '') {
    $where[] = 'o.status = ?';
    $args[] = $status;
}
if ($q !== '') {
    $where[] = '(o.order_no LIKE ? OR o.customer_email LIKE ? OR o.customer_name LIKE ? OR o.invoice_number LIKE ?)';
    array_push($args, "%$q%", "%$q%", "%$q%", "%$q%");
}
if (in_array($provider, ['paddle', 'polar', 'gumroad', 'stripe'], true)) {
    $where[] = 'o.payment_provider = ?';
    $args[] = $provider;
} elseif ($provider !== 'all') {
    // Default: the three current gateways (old Stripe test orders left out).
    $where[] = "o.payment_provider IN ('paddle', 'polar', 'gumroad')";
}
if ($ref === 'direct') {
    $where[] = 'o.referrer_id IS NULL';
} elseif ($ref !== '') {
    $where[] = 'o.referrer_id = ?';
    $args[] = (int) $ref;
}
$sql = 'SELECT o.*, r.name AS referrer_name FROM orders o LEFT JOIN referrers r ON r.id = o.referrer_id'
    . ($where ? ' WHERE ' . implode(' AND ', $where) : '') . ' ORDER BY o.id DESC LIMIT 500';
$stmt = db()->prepare($sql);
$stmt->execute($args);
$recent = $stmt->fetchAll();

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="orders-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Order', 'Name', 'Email', 'Referred by', 'Type', 'Product', 'Amount', 'Currency', 'Status', 'Tax', 'Invoice', 'Provider', 'Paddle Transaction', 'Polar Order', 'Polar Checkout', 'Gumroad Sale', 'Gumroad Product', 'Stripe PaymentIntent', 'Created', 'Paid', 'Downloads']);
    foreach ($recent as $o) {
        fputcsv($out, [$o['order_no'], $o['customer_name'], $o['customer_email'], $o['referrer_name'] ?? 'Direct', $o['order_type'], $o['product_name'], $o['amount'], $o['currency'], $o['status'], $o['tax_amount'], $o['invoice_number'], $o['payment_provider'], $o['paddle_transaction_id'], $o['polar_order_id'], $o['polar_checkout_id'], $o['gumroad_sale_id'], $o['gumroad_product_id'], $o['stripe_payment_intent'], $o['created_at'], $o['paid_at'], $o['download_count']]);
    }
    exit;
}

$adminTitle = 'Orders';
require __DIR__ . '/_top.php';
?>
<div class="panel">
    <form class="filters" method="get">
        <input name="q" value="<?= e($q) ?>" placeholder="Search order, invoice, name or email">
        <select name="status">
            <option value="">All statuses</option>
            <?php foreach (['paid', 'pending', 'processing', 'failed', 'cancelled', 'refunded'] as $s): ?>
                <option value="<?= $s ?>" <?= $status === $s ? 'selected' : '' ?>><?= ucfirst($s) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="ref">
            <option value="">All sources</option>
            <option value="direct" <?= $ref === 'direct' ? 'selected' : '' ?>>Direct (no link)</option>
            <?php foreach (db()->query('SELECT id, name FROM referrers ORDER BY name') as $rf): ?>
                <option value="<?= (int) $rf['id'] ?>" <?= $ref === (string) $rf['id'] ? 'selected' : '' ?>><?= e($rf['name']) ?></option>
            <?php endforeach; ?>
        </select>
        <select name="provider">
            <option value="current" <?= $provider === 'current' ? 'selected' : '' ?>>Paddle, Polar &amp; Gumroad</option>
            <option value="paddle" <?= $provider === 'paddle' ? 'selected' : '' ?>>Paddle orders</option>
            <option value="polar" <?= $provider === 'polar' ? 'selected' : '' ?>>Polar orders</option>
            <option value="gumroad" <?= $provider === 'gumroad' ? 'selected' : '' ?>>Gumroad orders</option>
            <option value="stripe" <?= $provider === 'stripe' ? 'selected' : '' ?>>Old Stripe orders</option>
            <option value="all" <?= $provider === 'all' ? 'selected' : '' ?>>All providers</option>
        </select>
        <button class="btn btn-light">Filter</button>
        <a class="btn btn-light" href="?sync=1">↻ Sync payments</a>
        <a class="btn btn-light" href="?<?= e(http_build_query(['q' => $q, 'status' => $status, 'ref' => $ref, 'provider' => $provider, 'export' => 'csv'])) ?>">Export CSV</a>
    </form>
    <p class="muted"><small>“Pending” orders are checkouts that were started but not paid.</small></p>
    <?php include __DIR__ . '/_orders_table.php'; ?>
</div>
<?php require __DIR__ . '/_bottom.php'; ?>
