<?php
use BidSquare\Views\View;
use BidSquare\Support\AuctionTimeLeft;
use BidSquare\Support\Money;
?>
<section class="page-shell container"><h1>Favourites</h1><p><a href="/dashboard">Dashboard</a></p><h2>Watched listings</h2>
<?php if(!$library['products']): ?><p>You have no favourite listings yet.</p><?php endif; ?>
<div class="product-grid"><?php foreach($library['products'] as $product):
$cardImage = $product['available'] ? \BidSquare\Support\ProductCardImage::source($product) : null;
$isAvailableAuction = $product['available'] && $product['purchase_type'] === 'auction';
$bidCount = (int) ($product['bid_count'] ?? 0);
$cardPrice = $product['purchase_type'] === 'auction' ? $product['auction_current_price'] : $product['price'];
$auctionStart = $isAvailableAuction ? (string) ($product['auction_starts_at'] ?? '') : '';
$auctionEnd = $isAvailableAuction ? (string) ($product['auction_ends_at'] ?? '') : '';
$auctionStartIso = $auctionStart === '' ? '' : str_replace(' ', 'T', $auctionStart) . 'Z';
$auctionEndIso = $auctionEnd === '' ? '' : str_replace(' ', 'T', $auctionEnd) . 'Z';
$canBidOnCard = $paymentsAvailable && !empty($product['auction_accepts_bids'])
    && !(isset($authUser['id'], $product['seller_id']) && (int) $authUser['id'] === (int) $product['seller_id']);
?>
<article class="product-card">
<?php if($product['available']): ?><a class="product-card-image" href="/product?id=<?= (int)$product['id'] ?>">
<?php if($cardImage !== null): ?><img src="<?= View::escape($cardImage) ?>" alt="<?= View::escape($product['title']) ?>" loading="lazy" decoding="async">
<?php else: ?><span class="image-placeholder">BidSquare</span><?php endif; ?>
</a><?php endif; ?>
<div class="product-card-body">
<p class="product-kicker"><?= View::escape($product['category_name']) ?> &middot; <?= View::escape(ucfirst($product['condition_label'])) ?></p>
<h2><?php if($product['available']): ?><a href="/product?id=<?= (int)$product['id'] ?>" title="<?= View::escape($product['title']) ?>"><?= View::escape($product['title']) ?></a><?php else: ?><?= View::escape($product['title']) ?><?php endif; ?></h2>
<?php if(!$product['available']): ?><p>This listing is currently unavailable.</p><?php endif; ?>
<?php if($isAvailableAuction): ?><p class="product-card-price-label"><?= $bidCount > 0 ? 'Current bid' : 'Starting bid' ?></p><?php endif; ?>
<?php if($cardPrice !== null): ?><p class="product-price">EGP <?= View::escape(Money::display((string) $cardPrice)) ?></p><?php endif; ?>
<?php if($isAvailableAuction): ?>
<div class="product-card-meta">
<p class="product-meta"><?= $bidCount > 0 ? $bidCount . ' bid' . ($bidCount === 1 ? '' : 's') : 'No bids yet' ?></p>
<p class="product-meta time-left product-card-countdown" data-auction-starts-at="<?= View::escape($auctionStartIso) ?>" data-auction-ends-at="<?= View::escape($auctionEndIso) ?>"><?= View::escape(AuctionTimeLeft::label($auctionEnd, $auctionStart)) ?></p>
</div>
<?php if(!empty($product['auction_id'])): ?><a class="button button-secondary product-card-action" href="/auction?id=<?= (int)$product['auction_id'] ?>" aria-label="<?= $canBidOnCard ? 'Place a bid on ' : 'View auction for ' ?><?= View::escape($product['title']) ?>" data-auction-card-action><?= $canBidOnCard ? 'Place bid' : 'View auction' ?></a><?php endif; ?>
<?php endif; ?>
<form method="post" action="/watchlist"><input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>"><input type="hidden" name="id" value="<?= (int)$product['id'] ?>"><input type="hidden" name="operation" value="remove"><button class="button button-secondary" type="submit">Remove favourite</button></form>
</div></article><?php endforeach; ?></div>
<section id="saved-searches" aria-labelledby="saved-title">
    <h2 id="saved-title">Saved searches</h2>
    <div data-search-feedback aria-live="polite">
        <?php if (!empty($notice)): ?><p class="notice" role="status"><?= View::escape($notice) ?></p><?php endif; ?>
        <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= View::escape($error) ?></p><?php endif; ?>
    </div>
    <p data-empty-searches <?= $library['searches'] ? 'hidden' : '' ?>>No saved searches yet.</p>
    <ul class="portal-list">
        <?php foreach ($library['searches'] as $search): ?>
            <?php $filters = json_decode($search['filters_json'], true); $query = http_build_query(is_array($filters) ? $filters : []); ?>
            <li data-saved-search>
                <a href="/products?<?= View::escape($query) ?>"><?= View::escape($search['name']) ?></a>
                <form method="post" action="/searches/delete" data-ajax-delete>
                    <input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
                    <input type="hidden" name="id" value="<?= (int) $search['id'] ?>">
                    <button class="button button-secondary" type="submit">Delete search</button>
                </form>
            </li>
        <?php endforeach; ?>
    </ul>
    <h3>Save a search</h3>
    <p class="field-hint">Use the same name to replace the filters of an existing search.</p>
    <?php
    $oldSearch = isset($oldSearch) && is_array($oldSearch) ? $oldSearch : array();
    $oldVal = static fn(string $key): string => isset($oldSearch[$key]) && is_string($oldSearch[$key]) ? $oldSearch[$key] : '';
    $oldType = $oldVal('type');
    ?>
    <form method="post" action="/searches" class="portal-form">
        <input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
        <label>Name<input name="name" required minlength="2" maxlength="100" value="<?= View::escape($oldVal('name')) ?>"></label>
        <label>Keywords<input name="q" maxlength="100" value="<?= View::escape($oldVal('q')) ?>"></label>
        <label>Purchase mode<select name="type"><option value=""<?= $oldType === '' ? ' selected' : '' ?>>Any</option><option value="fixed"<?= $oldType === 'fixed' ? ' selected' : '' ?>>Fixed price</option><option value="auction"<?= $oldType === 'auction' ? ' selected' : '' ?>>Auction</option></select></label>
        <label>Minimum EGP<input type="number" name="min_price" min="0" max="9999999999.99" step="0.01" value="<?= View::escape($oldVal('min_price')) ?>"></label>
        <label>Maximum EGP<input type="number" name="max_price" min="0" max="9999999999.99" step="0.01" value="<?= View::escape($oldVal('max_price')) ?>"></label>
        <button class="button button-primary">Save search</button>
    </form>
</section>
</section>
