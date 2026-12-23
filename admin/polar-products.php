<?php
/**
 * The private Polar products the site has created, one per name buyers saw at checkout
 * (a book title, the bundle name, or a list of books). Read-only: they are created automatically.
 */
require_once __DIR__ . '/../includes/payments.php';
require_admin();

$env = ($_GET['env'] ?? POLAR_ENV) === 'production' ? 'production' : 'sandbox';
$stmt = db()->prepare('SELECT * FROM polar_products WHERE environment = ? ORDER BY id DESC');
$stmt->execute([$env]);
$rows = $stmt->fetchAll();

$adminTitle = 'Polar Products';
require __DIR__ . '/_top.php';
?>
<div class="panel">
    <div class="panel__head">
        <h2><?= count($rows) ?> product<?= count($rows) === 1 ? '' : 's' ?> (<?= $env === 'production' ? 'live' : 'sandbox' ?>)</h2>
        <span>
            <a class="btn btn-sm <?= $env === 'sandbox' ? '' : 'btn-light' ?>" href="?env=sandbox">Sandbox</a>
            <a class="btn btn-sm <?= $env === 'production' ? '' : 'btn-light' ?>" href="?env=production">Live</a>
        </span>
    </div>
    <p class="muted"><small>These are created automatically the first time a book, the bundle or a set of books is bought, so Polar’s payment page and receipt show that name. They are <strong>private</strong> in Polar: not listed on a Polar storefront, only reachable through this site’s checkout. Their own price is never charged — every order is charged the cart total. A name that changes (e.g. a renamed book) gets a new product on its next order.</small></p>
    <?php if (!$rows): ?>
        <p class="muted">No products yet. One is created with the first checkout.</p>
    <?php else: ?>
    <div class="table-wrap">
    <table>
        <thead><tr><th>Name shown on Polar</th><th>Polar product ID</th><th>Created</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $p):
            $link = $env === POLAR_ENV ? polar_dashboard_url('products', $p['polar_product_id']) : null; ?>
            <tr>
                <td><strong><?= e($p['name']) ?></strong> <span class="badge badge-pending">Private</span></td>
                <td><code><?= e($p['polar_product_id']) ?></code><?php if ($link): ?><br><a href="<?= e($link) ?>" target="_blank" rel="noopener"><small>Open in Polar ↗</small></a><?php endif; ?></td>
                <td><?= e(date('M j, Y H:i', strtotime($p['created_at']))) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</div>
<?php require __DIR__ . '/_bottom.php'; ?>
