<?php
use BidSquare\Support\ProductAttributes;
use BidSquare\Views\View;
$deliveryLabels = array('delivery' => 'Delivery to buyer', 'pickup' => 'Pickup only', 'both' => 'Delivery or pickup');
?>
<section class="page-shell container" aria-labelledby="page-title">
    <p class="eyebrow">Administrator tools</p>
    <h1 id="page-title">Listings awaiting review</h1>
    <a href="/admin/manage?section=products">&larr; Product management</a>
    <?php if (!empty($notice)): ?><p class="notice" role="status"><?= View::escape($notice) ?></p><?php endif; ?>
    <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= View::escape($error) ?></p><?php endif; ?>
    <?php if (count($products) === 0): ?>
        <div class="empty-state"><h2>Queue is clear</h2><p>New seller submissions will appear here.</p></div>
    <?php else: ?>
        <div class="moderation-list">
            <?php foreach ($products as $product): ?>
                <article class="moderation-card" aria-labelledby="listing-<?= (int) $product['id'] ?>">
                    <div>
                        <p class="eyebrow"><?= View::escape($product['category_name']) ?> &middot; Seller #<?= (int) $product['seller_id'] ?> &middot; Listing #<?= (int) $product['id'] ?></p>
                        <h2 id="listing-<?= (int) $product['id'] ?>"><?= View::escape($product['title']) ?></h2>
                        <p><?= nl2br(View::escape($product['description']), false) ?></p>
                        <dl class="spec-list">
                            <div><dt>Condition</dt><dd><?= View::escape($product['condition_label']) ?></dd></div>
                            <div><dt>Listing type</dt><dd><?= $product['purchase_type'] === 'auction' ? 'Timed auction' : 'Fixed price' ?></dd></div>
                            <?php if ($product['price'] !== null): ?><div><dt>Price</dt><dd>EGP <?= View::escape($product['price']) ?></dd></div><?php endif; ?>
                            <div><dt>Quantity</dt><dd><?= (int) $product['stock_on_hand'] ?></dd></div>
                            <div><dt>Delivery</dt><dd><?= View::escape($deliveryLabels[$product['delivery_option']] ?? $product['delivery_option']) ?></dd></div>
                            <?php if ($product['submitted_at'] !== null): ?>
                                <div><dt>Submitted</dt><dd><time data-local-time datetime="<?= View::escape(str_replace(' ', 'T', $product['submitted_at']) . 'Z') ?>"><?= View::escape($product['submitted_at']) ?> UTC</time></dd></div>
                            <?php endif; ?>
                            <?php foreach (ProductAttributes::labels() as $key => $label): if (isset($product['attributes'][$key])): ?>
                                <div><dt><?= View::escape($label) ?></dt><dd><?= View::escape($product['attributes'][$key]) ?></dd></div>
                            <?php endif; endforeach; ?>
                        </dl>
                        <?php if ($product['purchase_type'] === 'auction'): ?>
                            <h3>Auction terms</h3>
                            <?php if ($product['auction_id'] === null): ?>
                                <p role="status">Auction terms are missing. This listing cannot be approved until the seller configures them.</p>
                            <?php else: ?>
                                <dl class="spec-list">
                                    <div><dt>Status</dt><dd><?= View::escape(str_replace('_', ' ', $product['auction_status'])) ?></dd></div>
                                    <div><dt>Starting price</dt><dd>EGP <?= View::escape($product['starting_price']) ?></dd></div>
                                    <div><dt>Minimum increase</dt><dd>EGP <?= View::escape($product['minimum_increment']) ?></dd></div>
                                    <?php foreach (array('starts_at' => 'Starts', 'ends_at' => 'Ends') as $key => $label): ?>
                                        <div><dt><?= View::escape($label) ?></dt><dd><time data-local-time datetime="<?= View::escape(str_replace(' ', 'T', $product[$key]) . 'Z') ?>"><?= View::escape($product[$key]) ?> UTC</time></dd></div>
                                    <?php endforeach; ?>
                                    <?php if ($product['estimate_low'] !== null && $product['estimate_high'] !== null): ?>
                                        <div><dt>Estimate</dt><dd>EGP <?= View::escape($product['estimate_low']) ?> &ndash; <?= View::escape($product['estimate_high']) ?></dd></div>
                                    <?php endif; ?>
                                </dl>
                            <?php endif; ?>
                        <?php endif; ?>
                        <h3>Submitted images</h3>
                        <?php if (!$product['images']): ?>
                            <p>No images submitted.</p>
                        <?php else: ?>
                            <div class="image-manager-grid">
                                <?php foreach ($product['images'] as $image): ?>
                                    <figure>
                                        <a href="/admin/products/image-preview?id=<?= (int) $image['id'] ?>" target="_blank" rel="noopener"><img src="/admin/products/image-preview?id=<?= (int) $image['id'] ?>" alt="<?= View::escape($product['title']) ?>, submitted image <?= (int) $image['position'] ?>" loading="lazy"></a>
                                        <figcaption>Image <?= (int) $image['position'] ?> &middot; <?= (int) $image['width'] ?> &times; <?= (int) $image['height'] ?> px &middot; <a href="/admin/products/image-preview?id=<?= (int) $image['id'] ?>" target="_blank" rel="noopener">Open full image (new tab)</a></figcaption>
                                    </figure>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <form method="post" action="/admin/products/review" class="stack-form">
                        <input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
                        <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                        <label for="note-<?= (int) $product['id'] ?>">Review note (required for rejection)</label>
                        <?php $noteValue = isset($errorProductId) && (int) $errorProductId === (int) $product['id'] && isset($oldNote) && is_string($oldNote) ? $oldNote : ''; ?>
                        <textarea id="note-<?= (int) $product['id'] ?>" name="note" maxlength="1000" rows="3"><?= View::escape($noteValue) ?></textarea>
                        <div class="form-actions">
                            <button class="button button-primary" type="submit" name="decision" value="approve">Approve</button>
                            <button class="button button-secondary" type="submit" name="decision" value="reject">Reject</button>
                        </div>
                    </form>
                </article>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>
