<?php
require_once __DIR__ . '/includes/payments.php';

$stmt = db()->prepare('SELECT * FROM orders WHERE order_no = ?');
$stmt->execute([(string) ($_GET['order'] ?? '')]);
$order = $stmt->fetch();
if (!$order || !hash_equals($order['access_token'], (string) ($_GET['t'] ?? ''))) {
    $order = null;
}

$error = '';
if ($order && !in_array($order['status'], ['paid', 'refunded'], true)) {
    try {
        // Always confirm with the gateway; never trust the redirect alone. Shows 'processing' until the payment has settled.
        $order = sync_order($order);
    } catch (Throwable $ex) {
        $error = 'We could not confirm your payment yet. Please refresh this page in a moment.';
    }
}

// Gumroad does not send buyers back here: while a recent Gumroad order is unpaid, this page waits for the payment
// (made in the other tab) and refreshes, with a link to reopen Gumroad's checkout.
$gumroadPayUrl = null;
if ($order && $order['payment_provider'] === 'gumroad' && $order['status'] === 'pending'
    && strtotime($order['created_at']) > time() - 6 * 3600 && $order['gumroad_product_id']) {
    $u = db()->prepare('SELECT short_url FROM gumroad_products WHERE gumroad_product_id = ?');
    $u->execute([$order['gumroad_product_id']]);
    if ($productUrl = $u->fetchColumn()) {
        $gumroadPayUrl = gumroad_checkout_url($productUrl, $order['order_no']);
        $order['status'] = 'waiting';
    }
}

if ($order && $order['status'] === 'paid') {
    unset($_SESSION['checkout_order'], $_SESSION['checkout_signature']);
    if (($_SESSION['paid_cart_cleared'] ?? '') !== $order['order_no']) {
        // Empty the cart once after a successful purchase.
        cart_set(false, []);
        $_SESSION['paid_cart_cleared'] = $order['order_no'];
    }
}

$pageTitle = 'Order status — ' . setting('site_name');
$hideNewsletter = true;
require __DIR__ . '/includes/header.php';
?>
<section class="page-content">
    <div class="container narrow center">
        <div class="card">
        <?php if (!$order): ?>
            <h1>Order not found</h1>
            <p class="muted">We couldn’t find this order. If you were charged, please contact <a href="mailto:<?= e(setting('contact_email')) ?>"><?= e(setting('contact_email')) ?></a>.</p>
        <?php elseif ($order['status'] === 'paid'): ?>
            <div class="success-icon">✓</div>
            <h1><?= e(setting('thankyou_heading')) ?></h1>
            <p class="lead"><?= nl2br(e(setting('thankyou_text'))) ?></p>
            <div class="order-meta">
                <div><strong>Order:</strong> <?= e($order['order_no']) ?></div>
                <?php if ($order['invoice_number']): ?><div><strong>Invoice:</strong> <?= e($order['invoice_number']) ?></div><?php endif; ?>
                <div><strong>Product:</strong> <?= e($order['product_name']) ?></div>
                <div><strong>Amount:</strong> <?= e(setting('currency_symbol')) . number_format((float) $order['amount'], 2) ?> <?= e(strtoupper($order['currency'])) ?><?= (float) $order['tax_amount'] > 0 ? ' (incl. ' . e(setting('currency_symbol')) . number_format((float) $order['tax_amount'], 2) . ' tax)' : '' ?></div>
                <div><strong>Email:</strong> <?= e($order['customer_email']) ?></div>
            </div>
            <?php if ($order['polar_order_id'] || $order['paddle_transaction_id']): ?>
                <div class="invoice-actions" style="margin:0 0 1.5rem">
                    <a class="btn btn-light" href="<?= e(url('invoice.php?order=' . urlencode($order['order_no']) . '&t=' . $order['access_token'])) ?>" target="_blank" rel="noopener">📄 Download invoice (PDF)</a>
                </div>
            <?php elseif ($order['invoice_pdf'] || $order['invoice_url']): ?>
                <div class="invoice-actions" style="margin:0 0 1.5rem">
                    <?php if ($order['invoice_pdf']): ?><a class="btn btn-light" href="<?= e($order['invoice_pdf']) ?>" target="_blank" rel="noopener">📄 Download invoice (PDF)</a><?php endif; ?>
                    <?php if ($order['invoice_url']): ?><a class="btn btn-light" href="<?= e($order['invoice_url']) ?>" target="_blank" rel="noopener">View invoice online</a><?php endif; ?>
                </div>
            <?php endif; ?>
            <?php
            $files = order_files($order);
            $counts = order_download_counts((int) $order['id']);
            $limit = (int) setting('download_limit', '2');
            $ready = array_filter($files, fn ($f) => $f['path'] !== '' || $f['url'] !== '');
            // Downloads left per file (null = unlimited); files at the limit can't be downloaded again.
            $left = [];
            foreach ($ready as $key => $f) {
                $left[$key] = $limit > 0 ? max(0, $limit - (int) ($counts[$key] ?? 0)) : null;
            }
            $available = array_filter($left, fn ($n) => $n === null || $n > 0);
            if ($ready):
                $extraScripts = '<script>window.DOWNLOAD = ' . json_encode([
                    'url'   => url('download.php'),
                    'order' => $order['order_no'],
                    't'     => $order['access_token'],
                    'csrf'  => csrf_token(),
                    'zipName' => preg_replace('/[^A-Za-z0-9]+/', '-', setting('site_name')) . '-' . $order['order_no'] . '.zip',
                    // Start the download automatically on the first visit only.
                    'auto'  => $counts || !$available ? null : (count($available) > 1 ? 'all' : array_key_first($available)),
                    'names' => array_map(fn ($f) => $f['filename'], $ready),
                    'left'  => $left,
                ], JSON_HEX_TAG | JSON_HEX_AMP) . ';</script><script src="' . e(asset('assets/js/download.js')) . '"></script>'; ?>
                <?php if (count($available) > 1): ?>
                    <button type="button" class="btn btn-lg" data-download="all" data-zip>⬇ Download all (<?= count($available) ?> files, ZIP)</button>
                <?php endif; ?>
                <p class="download-status" data-download-status role="status"></p>
                <ul class="files">
                    <?php foreach ($files as $key => $f): ?>
                        <li data-file="<?= e($key) ?>">
                            <span>📘 <?= e($f['title']) ?></span>
                            <?php if (!isset($ready[$key])): ?>
                                <small class="muted">Coming soon</small>
                            <?php elseif ($left[$key] === 0): ?>
                                <small class="muted">Download limit reached</small>
                            <?php else: ?>
                                <button type="button" class="btn btn-sm btn-light" data-download="<?= e($key) ?>">⬇ Download<?= $left[$key] !== null ? ' (' . $left[$key] . ' left)' : '' ?></button>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="muted" style="font-size:.9rem">Bookmark this page — you can come back to download again<?= $limit > 0 ? ' — each file can be downloaded ' . ($limit === 1 ? 'once' : $limit . ' times') . ' in total' : '' ?>.</p>
            <?php else: ?>
                <p class="muted">Your files are being prepared and will be available on this page shortly.</p>
            <?php endif; ?>
        <?php elseif ($order['status'] === 'processing'): ?>
            <h1>Payment processing…</h1>
            <p class="muted">Your payment is being confirmed. This page will refresh automatically.</p>
            <script>setTimeout(function () { location.reload(); }, 4000);</script>
        <?php elseif ($order['status'] === 'waiting'): ?>
            <h1>Waiting for your payment…</h1>
            <p class="muted">Complete your payment on Gumroad (it opened in a new tab). This page updates automatically once it’s confirmed, and we’ll also email your download link to <strong><?= e($order['customer_email']) ?></strong>.</p>
            <p><a class="btn" href="<?= e($gumroadPayUrl) ?>" target="_blank" rel="noopener">Open the payment page again</a></p>
            <script>setTimeout(function () { location.reload(); }, 6000);</script>
        <?php elseif ($order['status'] === 'refunded'): ?>
            <h1>Order refunded</h1>
            <p class="muted">This order was refunded, so its downloads are no longer available. Questions? Contact <a href="mailto:<?= e(setting('contact_email')) ?>"><?= e(setting('contact_email')) ?></a>.</p>
        <?php else: ?>
            <h1>Payment not completed</h1>
            <p class="muted"><?= e($error ?: 'Your payment was not completed and you have not been charged.') ?></p>
            <a class="btn" href="<?= e(url('checkout.php')) ?>">Try again</a>
        <?php endif; ?>
        </div>
    </div>
</section>
<?php require __DIR__ . '/includes/footer.php'; ?>
