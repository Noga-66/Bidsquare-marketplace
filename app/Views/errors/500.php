<section class="message-page container">
    <p class="eyebrow">500</p>
    <h1>Something went wrong.</h1>
    <p>The request could not be completed. Please try again later.</p>
    <?php if (isset($requestId) && is_string($requestId)): ?>
        <p>Reference: <?= \BidSquare\Views\View::escape($requestId) ?></p>
    <?php endif; ?>
    <a class="text-link" href="/">Return to BidSquare home</a>
</section>
