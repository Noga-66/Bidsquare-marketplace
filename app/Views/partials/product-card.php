<?php
use BidSquare\Views\View;
use BidSquare\Support\AuctionTimeLeft;
use BidSquare\Support\Money;
$isAuction = $product['purchase_type'] === 'auction';
$bidCount = isset($product['bid_count']) ? (int) $product['bid_count'] : 0;
$isAuthenticatedCard = isset($authUser) && is_array($authUser)
    && array_intersect(array('buyer','seller'), $authUser['roles'] ?? []);
$csrfCardToken = isset($csrfToken) && is_string($csrfToken) ? $csrfToken : null;
$cardImage = \BidSquare\Support\ProductCardImage::source($product);
$auctionEnd = $isAuction ? (string) ($product['auction_ends_at'] ?? '') : '';
$auctionStart = $isAuction ? (string) ($product['auction_starts_at'] ?? '') : '';
$auctionEndIso = $auctionEnd === '' ? '' : str_replace(' ', 'T', $auctionEnd) . 'Z';
$auctionStartIso = $auctionStart === '' ? '' : str_replace(' ', 'T', $auctionStart) . 'Z';
$canBidOnCard = (!isset($authUser) || $isAuthenticatedCard) && $paymentsAvailable && !empty($product['auction_accepts_bids'])
    && !(isset($authUser['id'], $product['seller_id']) && (int) $authUser['id'] === (int) $product['seller_id']);
?>
<article class="product-card">
    <a class="product-card-image" href="/product?id=<?= (int) $product['id'] ?>" aria-label="View <?= View::escape($product['title']) ?>">
        <?php if ($cardImage !== null): ?><img src="<?= View::escape($cardImage) ?>" alt="<?= View::escape($product['title']) ?>" loading="lazy" decoding="async">
        <?php else: ?><span class="image-placeholder" aria-hidden="true">BidSquare</span><?php endif; ?>
        <span class="product-badge <?= $isAuction ? 'badge-auction' : 'badge-fixed' ?>"><?= $isAuction ? 'Auction' : 'Buy now' ?></span>
    </a>
    <?php if ($isAuthenticatedCard && $csrfCardToken !== null): ?>
        <form class="product-favourite-form" method="post" action="/watchlist">
            <input type="hidden" name="_csrf" value="<?= View::escape($csrfCardToken) ?>">
            <input type="hidden" name="id" value="<?= (int) $product['id'] ?>">
            <button class="product-favourite" type="submit" aria-label="Add <?= View::escape($product['title']) ?> to favourites" title="Add to favourites">&#9825;</button>
        </form>
    <?php elseif (!isset($authUser)): ?>
        <a class="product-favourite" href="/login?next=%2Fwatchlist" aria-label="Sign in to add <?= View::escape($product['title']) ?> to favourites" title="Sign in to add to favourites">&#9825;</a>
    <?php endif; ?>
    <div class="product-card-body">
        <p class="product-kicker"><?= View::escape($product['category_name']) ?> &middot; <?= View::escape(ucfirst($product['condition_label'])) ?></p>
        <h2><a href="/product?id=<?= (int) $product['id'] ?>" title="<?= View::escape($product['title']) ?>"><?= View::escape($product['title']) ?></a></h2>
        <?php if (!$isAuction): ?>
            <p class="product-price">EGP <?= View::escape(Money::display((string) $product['price'])) ?></p>
        <?php else: ?>
            <p class="product-card-price-label"><?= $bidCount > 0 ? 'Current bid' : 'Starting bid' ?></p>
            <p class="product-price">EGP <?= View::escape(Money::display((string) $product['auction_current_price'])) ?></p>
            <div class="product-card-meta">
            <?php if ($product['estimate_low'] !== null && $product['estimate_high'] !== null): ?>
                <p class="product-meta">Estimate EGP <?= View::escape(Money::display((string) $product['estimate_low'])) ?> &ndash; <?= View::escape(Money::display((string) $product['estimate_high'])) ?></p>
            <?php else: ?>
                <span aria-hidden="true"></span>
            <?php endif; ?>
            <p class="product-meta"><?= $bidCount > 0 ? $bidCount . ' bid' . ($bidCount === 1 ? '' : 's') : 'No bids yet' ?></p>
            <p class="product-meta time-left product-card-countdown" data-auction-starts-at="<?= View::escape($auctionStartIso) ?>" data-auction-ends-at="<?= View::escape($auctionEndIso) ?>"><?= View::escape(AuctionTimeLeft::label($auctionEnd, $auctionStart)) ?></p>
            </div>
            <?php if (!empty($product['auction_id'])): ?>
                <a class="button button-secondary product-card-action" href="/auction?id=<?= (int) $product['auction_id'] ?>" aria-label="<?= $canBidOnCard ? 'Place a bid on ' : 'View auction for ' ?><?= View::escape($product['title']) ?>" data-auction-card-action><?= $canBidOnCard ? 'Place bid' : 'View auction' ?></a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</article>
