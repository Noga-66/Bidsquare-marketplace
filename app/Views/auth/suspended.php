<section class="message-page container" aria-labelledby="page-title">
    <p class="eyebrow">Account unavailable</p>
    <h1 id="page-title">This account cannot sign in.</h1>
    <p><?= !empty($deactivated)
        ? 'This account has been deactivated. Contact BidSquare support if you need assistance with account history.'
        : 'This account is suspended. Sign-in and marketplace actions are disabled while the account is under review.' ?></p>
    <form method="post" action="/logout" class="inline-form">
        <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
        <button class="button button-secondary" type="submit">Sign out</button>
    </form>
</section>
