<footer class="site-footer">
    <div class="container footer-grid">
        <div>
            <p class="footer-brand">BidSquare</p>
            <p class="footer-muted">A marketplace for fixed-price listings and timed auctions, priced in Egyptian pounds.</p>
        </div>
        <div>
            <p class="footer-title">Shop</p>
            <a href="/products">All listings</a>
            <a href="/products?type=auction">Auctions</a>
            <a href="/products?sort=price_asc">Lowest price</a>
            <a href="/#how-it-works">How it works</a>
            <a href="/#trust-reviews">Trust &amp; reviews</a>
        </div>
        <div>
            <p class="footer-title">Account</p>
            <?php if (isset($authUser)): ?>
                <a href="/account">Your account</a>
                <?php if (!empty($authUser['roles'])): ?><a href="/dashboard">Dashboard</a><?php endif; ?>
            <?php else: ?>
                <a href="/login">Sign in</a>
                <a href="/register">Create account</a>
                <a href="/forgot-password">Forgot password</a>
            <?php endif; ?>
        </div>
        <div>
            <p class="footer-title">About this project</p>
            <a href="/help">Help with buying and selling</a>
            <p class="footer-muted"><?= $paymentsAvailable ? 'Academic web engineering project. Payments are simulated and listings may be demo data.' : \BidSquare\Views\View::escape($paymentUnavailableMessage) ?></p>
        </div>
    </div>
    <div class="container footer-bottom">
        <span>&copy; <?= date('Y') ?> BidSquare</span>
        <span>Egyptian pounds (EGP) only</span>
    </div>
</footer>
