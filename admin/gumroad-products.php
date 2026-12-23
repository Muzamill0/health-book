<?php
/**
 * The Gumroad products the site has created, one per name + price buyers saw at checkout
 * (a book title, the bundle name, or a list of books). Read-only: they are created automatically.
 */
require_once __DIR__ . '/../includes/payments.php';
require_admin();

$rows = db()->query('SELECT * FROM gumroad_products ORDER BY id DESC')->fetchAll();

$adminTitle = 'Gumroad Products';
require __DIR__ . '/_top.php';
?>
<div class="panel">
    <h2><?= count($rows) ?> product<?= count($rows) === 1 ? '' : 's' ?></h2>
    <p class="muted"><small>Created automatically the first time a book, the bundle or a set of books is bought through Gumroad, so Gumroad’s checkout and receipt show that name. Gumroad charges the product’s own price, so the price is part of each product: when a book’s price changes, its next order gets a new product. Products are published on Gumroad (a Gumroad product must be published to be bought); you can hide them from your Gumroad profile in Gumroad.</small></p>
    <?php if (!$rows): ?>
        <p class="muted">No products yet. One is created with the first Gumroad checkout.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Name shown on Gumroad</th><th>Price</th><th>Gumroad product</th><th>Created</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $p): ?>
            <tr>
                <td><strong><?= e($p['name']) ?></strong></td>
                <td><?= e(number_format(from_minor_units((int) $p['price_minor'], $p['currency']), 2)) ?> <?= e(strtoupper($p['currency'])) ?></td>
                <td><code><?= e($p['gumroad_product_id']) ?></code><br><a href="<?= e($p['short_url']) ?>" target="_blank" rel="noopener"><small>Open on Gumroad ↗</small></a></td>
                <td><?= e(date('M j, Y H:i', strtotime($p['created_at']))) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/_bottom.php'; ?>
