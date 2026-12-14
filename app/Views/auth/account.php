<section class="auth-shell container" aria-labelledby="page-title">
    <div class="auth-card account-card">
        <p class="eyebrow">Your BidSquare account</p>
        <h1 id="page-title">Account details</h1>
        <dl class="account-details">
            <div><dt>Email</dt><dd><?= \BidSquare\Views\View::escape($email) ?></dd></div>
            <div><dt>Roles</dt><dd><?= \BidSquare\Views\View::escape(implode(', ', $roles)) ?></dd></div>
        </dl>
        <?php if (empty($authUser['roles'])): ?>
            <p class="auth-intro">Your account has view-only access. <a href="/products">Browse products</a></p>
        <?php else: ?>
            <p class="auth-intro"><a href="/dashboard">Open your marketplace dashboard</a> &middot; <a href="/account/profile">Edit profile and delivery address</a></p>
        <?php endif; ?>
        <form method="post" action="/logout">
            <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
            <button class="button button-secondary" type="submit">Sign out</button>
        </form>
    </div>
</section>
