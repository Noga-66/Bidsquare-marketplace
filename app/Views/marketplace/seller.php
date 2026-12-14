<?php use BidSquare\Views\View; ?>
<section class="page-shell container">
    <p class="eyebrow">Seller profile</p>
    <h1><?= View::escape($seller['display_name']) ?></h1>
    <p><?= (int) $seller['summary']['review_count'] ?> verified order reviews<?php if ($seller['summary']['average_rating'] !== null): ?> &middot; <?= View::escape(number_format((float) $seller['summary']['average_rating'], 1)) ?> / 5<?php endif; ?></p>

    <section aria-labelledby="buyer-reviews-title">
        <h2 id="buyer-reviews-title">Buyer reviews</h2>
        <div class="review-guidance">
            <div>
                <h3>Want to leave a review?</h3>
                <p>Write your review from your completed order. It will appear here on the seller's profile.</p>
                <ol>
                    <li>Open <strong>Orders</strong> and choose your purchase from this seller.</li>
                    <li>After your parcel arrives and the seller marks it shipped, select <strong>Confirm delivery</strong>.</li>
                    <li>Select <strong>Write a review</strong>, choose 1–5 stars, write your comment and press <strong>Publish review</strong>.</li>
                </ol>
                <p class="field-hint">One review per completed purchase. If you have not bought from this seller yet, the review form will not be available.</p>
            </div>
            <?php if (isset($authUser) && is_array($authUser)): ?>
                <a class="button button-primary" href="/orders">Open my orders</a>
            <?php else: ?>
                <a class="button button-primary" href="/login?next=%2Forders">Sign in to review</a>
            <?php endif; ?>
        </div>
        <?php if (!$seller['reviews']): ?>
            <p class="field-hint"><?= (int) $seller['summary']['review_count'] === 0 ? 'No buyer reviews yet. Reviews appear after completed purchases.' : 'There are no reviews on this page. Return to the previous page to see earlier reviews.' ?></p>
        <?php else: ?>
            <ul class="portal-list">
                <?php foreach ($seller['reviews'] as $review): ?>
                    <li><strong><?= (int) $review['rating'] ?> / 5</strong><p><?= nl2br(View::escape($review['body']), false) ?></p></li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($seller['review_page_count'] > 1): ?>
            <nav class="pagination" aria-label="Review pages">
                <?php if ($seller['review_page'] > 1): ?><a href="/seller-profile?id=<?= (int) $seller['id'] ?>&amp;page=<?= $seller['review_page'] - 1 ?>">Previous</a><?php endif; ?>
                <span>Page <?= (int) $seller['review_page'] ?> of <?= (int) $seller['review_page_count'] ?></span>
                <?php if ($seller['review_page'] < $seller['review_page_count']): ?><a href="/seller-profile?id=<?= (int) $seller['id'] ?>&amp;page=<?= $seller['review_page'] + 1 ?>">Next</a><?php endif; ?>
            </nav>
        <?php endif; ?>
    </section>

    <h2>Listings</h2>
    <ul>
        <?php foreach ($seller['listings']['items'] as $product): ?>
            <li><a href="/product?id=<?= (int) $product['id'] ?>"><?= View::escape($product['title']) ?></a></li>
        <?php endforeach; ?>
    </ul>
    <p><a href="/products?seller_id=<?= (int) $seller['id'] ?>">Browse all listings from this seller</a></p>
</section>
