<section class="auth-shell container" aria-labelledby="page-title">
    <div class="auth-card">
        <p class="eyebrow">Account recovery</p>
        <h1 id="page-title">Choose a new password</h1>
        <p class="auth-intro">Reset links expire after 30 minutes and can be used once.</p>
        <?php if (!empty($message)): ?><p class="notice" role="status"><?= \BidSquare\Views\View::escape($message) ?></p><?php endif; ?>
        <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= \BidSquare\Views\View::escape($error) ?></p><?php endif; ?>
        <form method="post" action="/reset-password" class="auth-form" id="password-reset-form">
            <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
            <input type="hidden" name="token" id="reset-token" value="">
            <label for="password">New password</label>
            <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required>
            <label for="password_confirmation">Confirm new password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="72" required>
            <button class="button button-primary" type="submit" disabled>Change password</button>
        </form>
        <noscript><p class="notice">Enable JavaScript and reopen your reset link to use its secure token.</p></noscript>
        <p class="field-hint" id="reset-link-status" role="status"></p>
        <p class="auth-switch"><a href="/forgot-password">Request another link</a></p>
    </div>
</section>
