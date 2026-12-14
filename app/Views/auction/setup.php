<section class="page-shell container form-page" aria-labelledby="page-title">
    <p class="eyebrow">Seller workspace</p>
    <h1 id="page-title">Auction setup</h1>
    <p class="page-intro">Enter all times in UTC using YYYY-MM-DD HH:MM:SS. Auction amounts use EGP.</p>
    <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= \BidSquare\Views\View::escape($error) ?></p><?php endif; ?>
    <p><a href="/products/edit?id=<?= (int) $product['id'] ?>">Return to listing</a></p>
    <form method="post" action="<?= $auction === null ? '/auctions/setup' : '/auctions/reschedule' ?>" class="stack-form">
        <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
        <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
        <label for="starts_at">Starts at (UTC)</label>
        <input id="starts_at" name="starts_at" required pattern="[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}" placeholder="2026-12-15 12:00:00" value="<?= \BidSquare\Views\View::escape(isset($old['starts_at']) ? (string) $old['starts_at'] : (string) ($auction['starts_at'] ?? '')) ?>">
        <label for="ends_at">Ends at (UTC)</label>
        <input id="ends_at" name="ends_at" required pattern="[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}" placeholder="2026-12-22 12:00:00" value="<?= \BidSquare\Views\View::escape(isset($old['ends_at']) ? (string) $old['ends_at'] : (string) ($auction['ends_at'] ?? '')) ?>">
        <label for="starting_price">Starting price (EGP)</label>
        <input id="starting_price" name="starting_price" inputmode="decimal" required value="<?= \BidSquare\Views\View::escape(isset($old['starting_price']) ? (string) $old['starting_price'] : (string) ($auction['starting_price'] ?? '')) ?>">
        <label for="minimum_increment">Minimum increment (EGP)</label>
        <input id="minimum_increment" name="minimum_increment" inputmode="decimal" required value="<?= \BidSquare\Views\View::escape(isset($old['minimum_increment']) ? (string) $old['minimum_increment'] : (string) ($auction['minimum_increment'] ?? '')) ?>">
        <label for="estimate_low">Estimate low (EGP, optional)</label>
        <input id="estimate_low" name="estimate_low" inputmode="decimal" value="<?= \BidSquare\Views\View::escape(isset($old['estimate_low']) ? (string) $old['estimate_low'] : (string) ($auction['estimate_low'] ?? '')) ?>">
        <label for="estimate_high">Estimate high (EGP, optional)</label>
        <input id="estimate_high" name="estimate_high" inputmode="decimal" value="<?= \BidSquare\Views\View::escape(isset($old['estimate_high']) ? (string) $old['estimate_high'] : (string) ($auction['estimate_high'] ?? '')) ?>">
        <p class="field-hint">Estimates are shown to buyers for guidance only. They do not change the bidding rules.</p>
        <button class="button button-primary" type="submit"><?= $auction === null ? 'Save auction terms' : 'Reschedule auction' ?></button>
    </form>
    <?php if ($auction !== null): ?><p class="status-summary">Auction status: <strong><?= \BidSquare\Views\View::escape($auction['status']) ?></strong>. A scheduled auction can be changed only before it starts and before bids are placed.</p><?php endif; ?>
</section>
