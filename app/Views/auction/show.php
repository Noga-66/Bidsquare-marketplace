<?php $productImages = isset($productImages) && is_array($productImages) ? $productImages : array(); ?>
<section class="page-shell container product-detail" aria-labelledby="page-title">
    <p class="eyebrow"><a href="/products">Marketplace</a> / Auction</p>
    <div class="product-detail-grid">
    <div class="product-gallery">
        <?php if (count($productImages) > 0): ?>
            <?php foreach ($productImages as $index => $image): ?>
                <figure class="<?= $index === 0 ? 'gallery-main' : 'gallery-extra' ?>"><img src="/product-image?id=<?= (int) $image['id'] ?>" alt="<?= \BidSquare\Views\View::escape($auction['title']) ?>, image <?= (int) $image['position'] ?>" loading="<?= $index === 0 ? 'eager' : 'lazy' ?>"></figure>
            <?php endforeach; ?>
        <?php elseif (!empty($demoImageUrl)): ?>
            <figure class="gallery-main"><img src="<?= \BidSquare\Views\View::escape($demoImageUrl) ?>" alt="Demo illustration: <?= \BidSquare\Views\View::escape($auction['title']) ?>"></figure>
        <?php else: ?>
            <div class="image-placeholder image-placeholder-large">BidSquare</div>
        <?php endif; ?>
    </div>
    <div class="product-detail-copy">
        <p class="eyebrow">Auction listing #<?= (int) $auction['product_id'] ?></p>
        <h1 id="page-title"><?= \BidSquare\Views\View::escape($auction['title']) ?></h1>
        <p id="live-price" class="product-price product-price-large">Current bid: EGP <?= \BidSquare\Views\View::escape((string) $auction['current_price']) ?></p>
        <p class="field-hint">Minimum increase: EGP <?= \BidSquare\Views\View::escape((string) $auction['minimum_increment']) ?>.</p>
        <p>Status: <strong id="live-status"><?= \BidSquare\Views\View::escape(str_replace('_', ' ', ucfirst($auction['status']))) ?></strong></p>
        <p>Starts: <time data-local-time datetime="<?= \BidSquare\Views\View::escape(str_replace(' ', 'T', (string) $auction['starts_at']) . 'Z') ?>"><?= \BidSquare\Views\View::escape((string) $auction['starts_at']) ?> UTC</time></p>
        <p>Ends: <time data-local-time datetime="<?= \BidSquare\Views\View::escape(str_replace(' ', 'T', (string) $auction['ends_at']) . 'Z') ?>"><?= \BidSquare\Views\View::escape((string) $auction['ends_at']) ?> UTC</time></p>
        <?php if (in_array($auction['status'], array('scheduled', 'active'), true)): ?><p id="auction-countdown" class="notice" data-auction-starts-at="<?= \BidSquare\Views\View::escape(str_replace(' ', 'T', (string) $auction['starts_at']) . 'Z') ?>" data-auction-ends-at="<?= \BidSquare\Views\View::escape(str_replace(' ', 'T', (string) $auction['ends_at']) . 'Z') ?>">See the start and end times above. Refresh for the latest auction status.</p><?php endif; ?>
        <p class="seller-label">Seller #<?= (int) $auction['seller_id'] ?></p>
        <h2>About this item</h2>
        <div class="product-description"><?= nl2br(\BidSquare\Views\View::escape($auction['description']), false) ?></div>
        <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= \BidSquare\Views\View::escape($error) ?></p><?php endif; ?>
        <?php
            $roles = is_array($authUser) && isset($authUser['roles']) && is_array($authUser['roles']) ? $authUser['roles'] : array();
            $mayBid = is_array($authUser) && isset($authUser['id'])
                && (in_array('buyer', $roles, true) || in_array('seller', $roles, true));
            $ownAuction = is_array($authUser) && isset($authUser['id']) && (int) $authUser['id'] === (int) $auction['seller_id'];
            $acceptsBids = !empty($auction['accepts_bids']);
            $pickupOnly = $auction['delivery_option'] === 'pickup';
        ?>
        <?php if (!$paymentsAvailable): ?>
            <p class="notice" role="status"><?= \BidSquare\Views\View::escape($paymentUnavailableMessage) ?></p>
        <?php elseif ($pickupOnly && in_array($auction['status'], array('scheduled', 'active'), true)): ?>
            <p class="notice">Bidding is unavailable for this pickup-only listing. Online auctions require delivery.</p>
        <?php elseif ($mayBid && !$ownAuction && in_array($auction['status'], array('scheduled', 'active'), true)): ?>
            <form method="post" action="/auction/bid" class="stack-form">
                <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape((string) $csrfToken) ?>">
                <input type="hidden" name="auction_id" value="<?= (int) $auction['id'] ?>">
                <label for="amount">Your bid (EGP)</label>
                <input id="amount" name="amount" inputmode="decimal" autocomplete="off" required value="<?= \BidSquare\Views\View::escape(isset($oldAmount) && is_string($oldAmount) ? $oldAmount : '') ?>" placeholder="Minimum increment enforced by server"<?= $acceptsBids ? '' : ' disabled' ?>>
                <button class="button button-primary" type="submit"<?= $acceptsBids ? '' : ' disabled' ?>>Place bid</button>
            </form>
        <?php elseif (!is_array($authUser)): ?>
            <p><a href="/login?next=<?= \BidSquare\Views\View::escape(rawurlencode('/auction?id=' . (int) $auction['id'])) ?>">Sign in</a> to place a bid.</p>
        <?php elseif ($ownAuction): ?>
            <p class="notice">You cannot bid on your own auction.</p>
        <?php endif; ?>
    </div>
    </div>
    <section class="auction-history" aria-labelledby="history-title" data-state-url="/auction/state?id=<?= (int) $auction['id'] ?>">
        <h2 id="history-title">Latest accepted bids</h2>
        <p class="field-hint" id="live-note" aria-live="polite"><?= (int) $bidActivity['bid_count'] ?> accepted bid(s). Updates every few seconds.</p>
        <p id="live-empty"<?= count($bidActivity['recent_bids']) > 0 ? ' hidden' : '' ?>>No bids have been accepted.</p>
        <ol id="live-bids"><?php foreach ($bidActivity['recent_bids'] as $bid): ?><li>EGP <?= \BidSquare\Views\View::escape((string) $bid['amount']) ?> <time data-local-time datetime="<?= \BidSquare\Views\View::escape(str_replace(' ', 'T', (string) $bid['created_at']) . 'Z') ?>"><?= \BidSquare\Views\View::escape((string) $bid['created_at']) ?> UTC</time></li><?php endforeach; ?></ol>
        <h3>Bid history</h3>
        <?php if (count($bids) === 0): ?><p>No bids have been accepted.</p><?php else: ?>
            <ol start="<?= ((int) ($pageNumber ?? 1) - 1) * 100 + 1 ?>"><?php foreach ($bids as $bid): ?><li>EGP <?= \BidSquare\Views\View::escape((string) $bid['amount']) ?> <time data-local-time datetime="<?= \BidSquare\Views\View::escape(str_replace(' ', 'T', (string) $bid['created_at']) . 'Z') ?>"><?= \BidSquare\Views\View::escape((string) $bid['created_at']) ?> UTC</time></li><?php endforeach; ?></ol>
        <?php endif; ?>
        <nav aria-label="Bid history pages"><?php if (($pageNumber ?? 1)>1): ?><a href="/auction?id=<?= (int)$auction['id'] ?>&amp;page=<?= (int)$pageNumber-1 ?>">Previous</a><?php endif; ?> <?php if((int)($pageNumber ?? 1) * 100 < (int)$bidActivity['bid_count']): ?><a href="/auction?id=<?= (int)$auction['id'] ?>&amp;page=<?= (int)($pageNumber ?? 1)+1 ?>">Next</a><?php endif; ?></nav>
        <?php if($mayBid && in_array($auction['status'],array('awaiting_payment','sold','ended'),true)): ?><p><a href="/orders">Open your orders for auction payment and fulfillment</a></p><?php endif; ?>
    </section>
</section>
