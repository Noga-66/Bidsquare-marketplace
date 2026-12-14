<?php
use BidSquare\Views\View;
$attrLabels = \BidSquare\Support\ProductAttributes::labels();
$deliveryLabels = array('delivery' => 'Delivery to buyer', 'pickup' => 'Pickup only', 'both' => 'Delivery or pickup');
function bs_compare_price(array $p): string {
    return $p['purchase_type'] === 'auction'
        ? 'EGP ' . (string) $p['auction_current_price'] . ' (current bid)'
        : 'EGP ' . (string) $p['price'];
}
?>
<section class="page-shell container" aria-labelledby="page-title">
    <nav class="breadcrumb" aria-label="Breadcrumb"><a href="/">Home</a> <span aria-hidden="true">/</span> <a href="/products">Listings</a> <span aria-hidden="true">/</span> <span>Compare</span></nav>
    <h1 id="page-title">Compare listings</h1>
    <p class="page-intro">Compare up to four approved listings side by side. Prices are in Egyptian pounds (EGP).</p>

    <?php if ($missing > 0): ?><p class="notice notice-error" role="alert"><?= (int) $missing ?> listing(s) could not be found or are no longer available and were left out.</p><?php endif; ?>

    <?php if (!$limitReached): ?>
        <form method="get" action="/compare" class="compare-add">
            <input type="hidden" name="ids" value="<?= View::escape(implode(',', $validIds)) ?>">
            <label>Add a listing by its ID
                <input name="add" inputmode="numeric" pattern="[0-9]+" placeholder="e.g. 12" required>
            </label>
            <button class="button button-secondary" type="submit">Add to comparison</button>
        </form>
    <?php else: ?>
        <p class="field-hint">You can compare up to four listings. Remove one to add another.</p>
    <?php endif; ?>

    <?php if (count($products) === 0): ?>
        <div class="empty-state"><h2>Nothing to compare yet</h2><p>Open a listing and choose <strong>Compare listings</strong>, or add a listing ID above.</p></div>
    <?php else: ?>
        <div class="table-scroll">
            <table class="compare-table">
                <caption class="visually-hidden">Side-by-side comparison of selected listings</caption>
                <thead>
                    <tr>
                        <th scope="col">Listing</th>
                        <?php foreach ($products as $p): $others = array_values(array_diff($validIds, array((int) $p['id']))); ?>
                            <th scope="col">
                                <a href="/product?id=<?= (int) $p['id'] ?>"><?= View::escape($p['title']) ?></a>
                                <a class="compare-remove" href="/compare?ids=<?= View::escape(implode(',', $others)) ?>">Remove</a>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <tr><th scope="row">Listing type</th><?php foreach ($products as $p): ?><td><?= $p['purchase_type'] === 'auction' ? 'Timed auction' : 'Buy now' ?></td><?php endforeach; ?></tr>
                    <tr><th scope="row">Price</th><?php foreach ($products as $p): ?><td><?= View::escape(bs_compare_price($p)) ?></td><?php endforeach; ?></tr>
                    <tr><th scope="row">Auction ends</th><?php foreach ($products as $p): ?><td><?php if ($p['purchase_type'] === 'auction'): ?><time datetime="<?= View::escape(str_replace(' ', 'T', (string) $p['ends_at']) . 'Z') ?>" data-local-time><?= View::escape((string) $p['ends_at']) ?> UTC</time><?php else: ?>&mdash;<?php endif; ?></td><?php endforeach; ?></tr>
                    <tr><th scope="row">Available</th><?php foreach ($products as $p): ?><td><?= $p['purchase_type'] === 'auction' ? '1 (auction)' : (int) $p['stock_on_hand'] ?></td><?php endforeach; ?></tr>
                    <tr><th scope="row">Condition</th><?php foreach ($products as $p): ?><td><?= View::escape(ucfirst($p['condition_label'])) ?></td><?php endforeach; ?></tr>
                    <tr><th scope="row">Category</th><?php foreach ($products as $p): ?><td><?= View::escape($p['category_name']) ?></td><?php endforeach; ?></tr>
                    <tr><th scope="row">Delivery</th><?php foreach ($products as $p): ?><td><?= View::escape($deliveryLabels[$p['delivery_option'] ?? 'delivery'] ?? 'Delivery to buyer') ?></td><?php endforeach; ?></tr>
                    <?php foreach ($attrLabels as $key => $label): ?>
                        <tr><th scope="row"><?= View::escape($label) ?></th><?php foreach ($products as $p): ?><td><?= View::escape($p['attributes'][$key] ?? '—') ?></td><?php endforeach; ?></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
