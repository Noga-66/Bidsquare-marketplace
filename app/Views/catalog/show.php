<?php
use BidSquare\Views\View;
use BidSquare\Support\Money;
$isAuction = $product['purchase_type'] === 'auction';
$isSeller = is_array($authUser) && isset($authUser['id']) && (int) $authUser['id'] === (int) $product['seller_id'];
$isPickupOnly = ($product['delivery_option'] ?? 'delivery') === 'pickup';
$canShop = !is_array($authUser) || array_intersect(['buyer','seller'], $authUser['roles'] ?? []);
$canBuy = $canShop && $paymentsAvailable && !$isAuction && !$isPickupOnly && (int) $product['stock_on_hand'] > 0 && !$isSeller;
?>
<article class="page-shell container product-detail" aria-labelledby="page-title">
    <nav class="breadcrumb" aria-label="Breadcrumb"><a href="/">Home</a> <span aria-hidden="true">/</span> <a href="/products">Listings</a> <span aria-hidden="true">/</span> <span><?= View::escape($product['category_name']) ?></span></nav>
    <div class="product-detail-grid">
        <div class="product-gallery">
            <?php if (count($product['images']) === 0 && !empty($product['demo_image_url'])): ?>
                <figure class="gallery-main"><img src="<?= View::escape($product['demo_image_url']) ?>" alt="<?= View::escape($product['title']) ?>"></figure>
            <?php elseif (count($product['images']) === 0): ?>
                <div class="image-placeholder image-placeholder-large">BidSquare</div>
            <?php else: ?>
                <?php foreach ($product['images'] as $index => $image): ?>
                    <figure class="<?= $index === 0 ? 'gallery-main' : 'gallery-extra' ?>"><img src="/product-image?id=<?= (int) $image['id'] ?>" alt="<?= View::escape($product['title']) ?>, image <?= (int) $image['position'] ?>" loading="<?= $index === 0 ? 'eager' : 'lazy' ?>"></figure>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>

        <div class="product-detail-copy">
            <div class="badge-row">
                <span class="product-badge <?= $isAuction ? 'badge-auction' : 'badge-fixed' ?>"><?= $isAuction ? 'Auction' : 'Buy now' ?></span>
                <span class="badge-plain"><?= View::escape(ucfirst($product['condition_label'])) ?></span>
            </div>
            <h1 id="page-title"><?= View::escape($product['title']) ?></h1>

            <div class="price-panel">
                <?php if (!$isAuction): ?>
                    <p class="price-label">Price</p>
                    <p class="product-price product-price-large">EGP <?= View::escape(Money::display((string) $product['price'])) ?></p>
                    <p class="stock-label"><?= (int) $product['stock_on_hand'] > 0 ? (int) $product['stock_on_hand'] . ' available' : 'Currently sold out' ?></p>
                <?php else: ?>
                    <p class="price-label"><?= (int) $product['bid_count'] > 0 ? 'Current bid' : 'Starting bid' ?></p>
                    <p class="product-price product-price-large">EGP <?= View::escape(Money::display((string) $product['auction_current_price'])) ?></p>
                    <?php if ($product['estimate_low'] !== null && $product['estimate_high'] !== null): ?>
                        <p class="stock-label">Estimate EGP <?= View::escape(Money::display((string) $product['estimate_low'])) ?> &ndash; <?= View::escape(Money::display((string) $product['estimate_high'])) ?></p>
                    <?php endif; ?>
                    <p class="stock-label">Starts at EGP <?= View::escape(Money::display((string) $product['starting_price'])) ?> &middot; minimum increase EGP <?= View::escape(Money::display((string) $product['minimum_increment'])) ?></p>
                    <p class="stock-label"><?= (int) $product['bid_count'] ?> accepted bid(s)</p>
                    <p class="stock-label">Starts <time datetime="<?= View::escape(str_replace(' ', 'T', (string) $product['starts_at']) . 'Z') ?>" data-local-time><?= View::escape((string) $product['starts_at']) ?> UTC</time></p>
                    <p class="stock-label" data-auction-starts-at="<?= View::escape(str_replace(' ', 'T', (string) $product['starts_at']) . 'Z') ?>" data-auction-ends-at="<?= View::escape(str_replace(' ', 'T', (string) $product['ends_at']) . 'Z') ?>">Ends <time datetime="<?= View::escape(str_replace(' ', 'T', (string) $product['ends_at']) . 'Z') ?>" data-local-time><?= View::escape((string) $product['ends_at']) ?> UTC</time></p>
                <?php endif; ?>
            </div>

            <div class="purchase-actions">
                <?php if (!$paymentsAvailable): ?><p class="notice" role="status"><?= View::escape($paymentUnavailableMessage) ?></p><?php endif; ?>
                <?php if ($isAuction && $product['auction_id'] !== null): ?>
                    <a class="button button-primary" href="/auction?id=<?= (int) $product['auction_id'] ?>"><?= $canShop && $paymentsAvailable && !empty($product['auction_accepts_bids']) && !$isSeller ? 'Place bid' : 'View auction' ?></a>
                <?php elseif ($isPickupOnly && !$isAuction): ?>
                    <p class="notice">Online checkout is unavailable for pickup-only listings.</p>
                <?php elseif ($canBuy): ?>
                    <a class="button button-primary" href="/checkout?id=<?= (int) $product['id'] ?>">Buy this item</a>
                    <?php if (isset($csrfToken) && is_string($csrfToken)): ?><form method="post" action="/cart/add"><input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>"><input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>"><input type="hidden" name="quantity" value="1"><button class="button button-secondary" type="submit">Add to basket</button></form><?php endif; ?>
                <?php endif; ?>
                <?php if (is_array($authUser) && array_intersect(array('buyer','seller'), $authUser['roles'])): ?>
                    <form method="post" action="/watchlist"><input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>"><input type="hidden" name="id" value="<?= (int) $product['id'] ?>"><button class="button button-secondary" type="submit">Add to watchlist</button></form>
                <?php endif; ?>
                <a class="button button-secondary" href="/compare?ids=<?= (int) $product['id'] ?>">Compare listings</a>
            <?php if ($isSeller): ?><a class="button button-secondary" href="/products/edit?id=<?= (int) $product['id'] ?>">Edit listing</a><?php endif; ?>
            </div>

            <ul class="assurance-list">
                <li>Reviewed by moderators before it was published</li>
                <li><?= $isAuction ? 'Auction winners have 24 hours from auction end to complete payment' : 'Stock is held for 15 minutes once checkout starts' ?></li>
                <li><?= $paymentsAvailable ? 'Payments are simulated in this build; no card details are requested' : View::escape($paymentUnavailableMessage) ?></li>
            </ul>

            <dl class="spec-list">
                <div><dt>Category</dt><dd><?= View::escape($product['category_name']) ?></dd></div>
                <div><dt>Condition</dt><dd><?= View::escape(ucfirst($product['condition_label'])) ?></dd></div>
                <div><dt>Listing type</dt><dd><?= $isAuction ? 'Timed auction' : 'Fixed price' ?></dd></div>
                <?php foreach (\BidSquare\Support\ProductAttributes::labels() as $attrKey => $attrLabel): if (isset($product['attributes'][$attrKey])): ?>
                    <div><dt><?= View::escape($attrLabel) ?></dt><dd><?= View::escape($product['attributes'][$attrKey]) ?></dd></div>
                <?php endif; endforeach; ?>
                <div><dt>Delivery</dt><dd><?= ['delivery' => 'Delivery to buyer', 'pickup' => 'Pickup only', 'both' => 'Delivery or pickup'][$product['delivery_option'] ?? 'delivery'] ?? 'Delivery to buyer' ?></dd></div>
                <div><dt>Seller &amp; reviews</dt><dd><a href="/seller-profile?id=<?= (int) $product['seller_id'] ?>">View Seller #<?= (int) $product['seller_id'] ?> &amp; buyer reviews</a></dd></div>
            </dl>

            <h2>About this item</h2>
            <div class="product-description"><?= nl2br(View::escape($product['description']), false) ?></div>
        </div>
    </div>
</article>
