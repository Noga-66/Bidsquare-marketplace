<?php
use BidSquare\Views\View;
use BidSquare\Support\CategoryImage;
$heroCategories = array_values(array_filter($categories, static fn(array $row): bool => $row['parent_id'] === null));
$heroCount = count($heroCategories);
?>
<section class="hero">
    <div class="container hero-grid">
        <div class="hero-text">
            <p class="eyebrow">The fine objects marketplace</p>
            <h1>Exceptional objects, <span>remarkable stories.</span></h1>
            <p class="hero-copy">Explore art, fashion, electronics and more through live auctions and fixed-price listings across Egypt.</p>
            <div class="hero-actions">
                <a class="button button-primary" href="/products">Browse listings</a>
                <?php if (!is_array($authUser)): ?>
                    <a class="button button-secondary" href="/register">Start selling</a>
                <?php elseif (in_array('seller', $authUser['roles'], true)): ?>
                    <a class="button button-secondary" href="/products/create">Create listing</a>
                <?php else: ?>
                    <a class="button button-secondary" href="/products?type=auction">Explore auctions</a>
                <?php endif; ?>
            </div>
            <p class="hero-stat"><span class="status-dot" aria-hidden="true"></span> <?= (int) $listingTotal ?> live <?= (int) $listingTotal === 1 ? 'listing' : 'listings' ?> right now</p>
        </div>
        <div class="hero-visual">
            <div class="hero-carousel" data-hero-carousel role="region" aria-roledescription="carousel" aria-label="Featured BidSquare collections">
                <?php foreach ($heroCategories as $heroIndex => $heroCategory):
                    $heroName = View::categoryName($heroCategory['name']);
                ?>
                <article class="hero-slide" id="hero-category-<?= (int) $heroCategory['id'] ?>" data-hero-slide role="group" aria-roledescription="slide" aria-label="<?= $heroIndex + 1 ?> of <?= $heroCount ?>: <?= View::escape($heroName) ?>"<?= $heroIndex === 0 ? '' : ' hidden' ?>>
                    <img src="<?= View::escape(CategoryImage::heroUrl($heroCategory['name'], $heroCategory['slug'])) ?>" alt=""<?= $heroIndex === 0 ? ' fetchpriority="high"' : ' loading="lazy"' ?>>
                    <div class="hero-slide-content">
                        <p class="eyebrow">Shop by category</p>
                        <h2><?= View::escape($heroName) ?></h2>
                        <p><?= View::escape(CategoryImage::caption($heroName, $heroCategory['slug'])) ?></p>
                        <a class="button button-light" href="/category?slug=<?= View::escape(rawurlencode((string) $heroCategory['slug'])) ?>">Explore <?= View::escape($heroName) ?></a>
                    </div>
                </article>
                <?php endforeach; ?>
                <?php if ($heroCount === 0): ?>
                <article class="hero-slide">
                    <img src="/assets/luxury/jewelry-blue-statement-set.jpg" alt="">
                    <div class="hero-slide-content">
                        <p class="eyebrow">Explore BidSquare</p>
                        <h2>Discover the marketplace</h2>
                        <p>Explore listings and their details.</p>
                        <a class="button button-light" href="/products">Browse all listings</a>
                    </div>
                </article>
                <?php endif; ?>
                <?php if ($heroCount > 1): ?>
                <div class="hero-carousel-controls">
                    <div class="hero-carousel-dots" role="group" aria-label="Choose a featured collection">
                        <?php foreach ($heroCategories as $heroIndex => $heroCategory): ?>
                        <button class="hero-carousel-dot" type="button" data-carousel-to="<?= $heroIndex ?>" aria-label="Show <?= View::escape(View::categoryName($heroCategory['name'])) ?>" aria-controls="hero-category-<?= (int) $heroCategory['id'] ?>" aria-current="<?= $heroIndex === 0 ? 'true' : 'false' ?>"></button>
                        <?php endforeach; ?>
                    </div>
                    <div class="hero-carousel-arrows">
                        <button class="hero-carousel-button" type="button" data-carousel-previous aria-label="Previous featured collection">&larr;</button>
                        <button class="hero-carousel-button" type="button" data-carousel-next aria-label="Next featured collection">&rarr;</button>
                        <button class="hero-carousel-button" type="button" data-carousel-toggle aria-label="Pause automatic slide rotation">&#10074;&#10074;</button>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</section>

<section class="trust-strip" aria-label="How BidSquare works">
    <div class="container trust-grid">
        <div><strong>Reviewed listings</strong><span>Moderators check every listing before it is published.</span></div>
        <div><strong>Stock held at checkout</strong><span>Items are reserved for 15 minutes while you complete an order.</span></div>
        <div><strong>Prices in EGP</strong><span>One currency across the site, with delivery fees calculated by region.</span></div>
    </div>
</section>

<?php if ($heroCount > 0): ?>
<section class="container home-section" aria-labelledby="categories-title">
    <div class="section-heading">
        <div>
            <p class="eyebrow">Find your next discovery</p>
            <h2 id="categories-title">Shop by category</h2>
        </div>
        <a href="/products">Browse all listings <span aria-hidden="true">&rarr;</span></a>
    </div>
    <div class="category-showcase">
        <?php foreach ($heroCategories as $category): ?>
            <a class="category-showcase-card" href="/category?slug=<?= View::escape(rawurlencode((string) $category['slug'])) ?>">
                <span class="category-showcase-image"><img src="<?= View::escape(CategoryImage::url($category['name'], $category['slug'])) ?>" alt="" loading="lazy" width="180" height="180"></span>
                <span class="category-showcase-name"><?= View::escape(View::categoryName($category['name'])) ?></span>
                <span class="category-showcase-link">Explore collection <span aria-hidden="true">&rarr;</span></span>
            </a>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<?php if (count($fixedItems) > 0): ?>
<section class="container home-section" aria-labelledby="favourites-title">
    <div class="section-heading">
        <h2 id="favourites-title">Buy-now picks</h2>
        <a href="/products?type=fixed">View all</a>
    </div>
    <div class="buy-now-grid">
        <?php foreach ($fixedItems as $product): ?>
            <?= $this->partial('partials/product-card', array('product' => $product, 'authUser' => $authUser, 'csrfToken' => $csrfToken)) ?>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<section class="container home-section editorial-section" aria-labelledby="auction-edit-title">
    <div class="editorial-grid">
        <article class="editorial-card editorial-card-dark">
            <img src="/assets/luxury/hero-watch.jpg" alt="Luxury watch auction collection" loading="lazy">
            <div class="editorial-card-content">
                <p class="eyebrow">Live auctions</p>
                <h2 id="auction-edit-title">Find it. Bid for it. Make it yours.</h2>
                <p>Explore timed auctions across watches, jewelry and curated collectibles.</p>
                <a class="button button-light" href="/products?type=auction">Explore auctions</a>
            </div>
        </article>
        <article class="editorial-card">
            <img src="/assets/luxury/accessories-category.jpg" alt="Curated accessories" loading="lazy">
            <div class="editorial-card-content">
                <p class="eyebrow">Curated finds</p>
                <h2>Exceptional details, every day</h2>
                <p>Buy memorable pieces instantly at a fixed EGP price.</p>
                <a class="button button-secondary" href="/products?type=fixed">Shop buy-now</a>
            </div>
        </article>
    </div>
</section>

<?php if (count($auctionItems) > 0): ?>
<section class="container home-section trending-section" aria-labelledby="trending-title">
    <div class="section-heading trending-heading">
        <div>
            <p class="eyebrow">Discover what's popular</p>
            <h2 id="trending-title">Trending auctions</h2>
        </div>
        <div class="trending-tabs" aria-label="Marketplace sections">
            <a class="is-active" href="/products?type=auction&amp;sort=most_bids">Trending</a>
            <a href="/products?type=auction&amp;sort=ending_soon">Ending soon</a>
            <a href="/products?type=fixed">Buy now</a>
        </div>
    </div>
    <div class="trending-grid">
        <?php foreach ($auctionItems as $index => $product): ?>
            <?= $this->partial('partials/product-card', array('product' => $product, 'authUser' => $authUser, 'csrfToken' => $csrfToken)) ?>
        <?php endforeach; ?>
    </div>
</section>
<?php endif; ?>

<section class="container home-section" aria-labelledby="featured-title">
    <div class="section-heading">
        <h2 id="featured-title">Latest listings</h2>
        <a href="/products">View all</a>
    </div>
    <?php if (count($featured) === 0): ?>
        <div class="empty-state"><h3>No listings yet</h3><p>Approved listings will appear here.</p></div>
    <?php else: ?>
        <div class="product-grid">
            <?php foreach ($featured as $product): ?>
                <?= $this->partial('partials/product-card', array('product' => $product, 'authUser' => $authUser, 'csrfToken' => $csrfToken)) ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<section class="home-section" id="how-it-works" aria-labelledby="how-it-works-title">
    <div class="container how-it-works-panel">
        <div class="section-heading">
            <div>
                <p class="eyebrow">Your first find starts here</p>
                <h2 id="how-it-works-title">How it works</h2>
            </div>
            <a href="/products?type=auction">Discover auctions <span aria-hidden="true">&rarr;</span></a>
        </div>
        <ol class="how-it-works-grid">
            <li class="how-it-works-step">
                <span class="step-number" aria-hidden="true">01</span>
                <h3>Browse products</h3>
                <p>Find something you love. Filter by category, condition and EGP price, then check the photos and seller details.</p>
            </li>
            <li class="how-it-works-step">
                <span class="step-number" aria-hidden="true">02</span>
                <h3><?= $paymentsAvailable ? 'Place your bid' : 'Explore auction details' ?></h3>
                <p><?= $paymentsAvailable ? 'Sign in, check the current bid and minimum increment, and bid before the countdown ends. Follow updates on the auction page.' : 'Check the item description, seller details and existing bid history. New bidding is currently unavailable.' ?></p>
            </li>
            <li class="how-it-works-step">
                <span class="step-number" aria-hidden="true">03</span>
                <h3><?= $paymentsAvailable ? 'Win &amp; checkout' : 'Save your favourites' ?></h3>
                <p><?= $paymentsAvailable ? 'Won the auction? Open your order, confirm delivery and complete payment within 24 hours of the auction ending.' : 'Sign in to save listings and revisit them later. Checkout and payments are currently unavailable.' ?></p>
            </li>
        </ol>
        <p class="how-it-works-note">Prefer to skip the bidding? <a href="/products?type=fixed">Shop Buy now listings</a> at a fixed price. <?= $paymentsAvailable ? 'Payments in this project are simulated.' : View::escape($paymentUnavailableMessage) ?></p>
    </div>
</section>

<section class="container home-section trust-section" id="trust-reviews" aria-labelledby="trust-title">
    <div class="section-heading">
        <div>
            <p class="eyebrow">Know before you buy</p>
            <h2 id="trust-title">Shop with clarity</h2>
        </div>
    </div>
    <div class="assurance-grid">
        <article class="assurance-card">
            <span class="assurance-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3 4 6v6c0 4 4 7 8 9 4-2 8-5 8-9V6z"/><path d="m8 12 3 3 5-6"/></svg></span>
            <h3>Reviewed listings</h3>
            <p>Listings go through moderation before publication. Check the item description and seller reviews before you buy.</p>
        </article>
        <article class="assurance-card">
            <span class="assurance-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="5" width="18" height="14" rx="3"/><path d="M3 10h18M7 15h4"/></svg></span>
            <h3>Clear EGP pricing</h3>
            <p><?= $paymentsAvailable ? 'Fixed-price stock is reserved for 15 minutes at checkout. Payments are simulated; no real money is collected.' : View::escape($paymentUnavailableMessage) ?></p>
        </article>
        <article class="assurance-card">
            <span class="assurance-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M3 6h11v12H3zM14 10h4l3 4v4h-7M3 11h6"/><circle cx="7" cy="18" r="2"/><circle cx="18" cy="18" r="2"/></svg></span>
            <h3>Delivery by region</h3>
            <p>Delivery availability and fees depend on the selected Egyptian region. Confirm your address and delivery fee at checkout.</p>
        </article>
    </div>
    <div class="reviews-heading">
        <h3 id="reviews-title">Buyer reviews</h3>
        <p>Feedback from completed BidSquare orders.</p>
    </div>
    <?php if (empty($recentReviews)): ?>
        <div class="reviews-empty" aria-labelledby="reviews-title">
            <p><strong>The next story could be yours.</strong> Buyer reviews will appear here after completed orders. You can also find feedback on each seller's profile.</p>
            <a href="/products">Explore listings <span aria-hidden="true">&rarr;</span></a>
        </div>
    <?php else: ?>
        <div class="review-grid" aria-labelledby="reviews-title">
            <?php foreach ($recentReviews as $review): ?>
                <figure class="review-card">
                    <div class="review-rating">
                        <span class="review-stars" aria-hidden="true"><?php for ($star = 1; $star <= 5; $star++): ?><span<?= $star <= (int) $review['rating'] ? ' class="is-filled"' : '' ?>>&#9733;</span><?php endfor; ?></span>
                        <span><?= (int) $review['rating'] ?> / 5</span>
                        <span class="review-order-label">Completed order</span>
                    </div>
                    <blockquote><p><?= nl2br(View::escape($review['body']), false) ?></p></blockquote>
                    <figcaption>Review of <a href="/seller-profile?id=<?= (int) $review['seller_id'] ?>"><?= View::escape($review['seller_name']) ?></a></figcaption>
                </figure>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</section>

<?php if (!is_array($authUser)): ?>
<section class="container">
    <div class="cta-band">
        <div>
            <h2>Have something to sell?</h2>
            <p>Register as a buyer and ask an administrator for seller access to start listing your items.</p>
        </div>
        <a class="button button-primary" href="/register">Create an account</a>
    </div>
</section>
<?php endif; ?>
