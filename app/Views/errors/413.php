<section class="message-page container">
    <p class="eyebrow">413</p>
    <h1>Request too large.</h1>
    <p>The submitted request exceeds the allowed size.</p>
    <?php if (isset($requestId) && is_string($requestId)): ?>
        <p>Reference: <?= \BidSquare\Views\View::escape($requestId) ?></p>
    <?php endif; ?>
    <a class="text-link" href="/">Return to BidSquare home</a>
</section>
