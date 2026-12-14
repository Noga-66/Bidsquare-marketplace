<section class="message-page container" aria-labelledby="page-title">
    <p class="eyebrow">403</p>
    <h1 id="page-title">Access denied.</h1>
    <p><?= \BidSquare\Views\View::escape(isset($message) ? $message : 'You do not have permission to access this page.') ?></p>
    <a class="text-link" href="/">Return to BidSquare home</a>
</section>
