<section class="auth-shell container" aria-labelledby="page-title">
    <div class="auth-card">
        <p class="eyebrow">Account recovery</p>
        <h1 id="page-title">Reset your password</h1>
        <?php if (!empty($deliveryAvailable)): ?>
        <p class="auth-intro">Enter the email address associated with your account. If it can receive a reset link, instructions will be available shortly.</p>
        <?php else: ?>
        <p class="auth-intro">Password reset delivery is currently unavailable. Contact the site administrator for help recovering your account.</p>
        <p><a href="/help#account-recovery">Read account recovery guidance</a></p>
        <?php endif; ?>
        <?php if (!empty($message)): ?><p class="notice" role="status"><?= \BidSquare\Views\View::escape($message) ?></p><?php endif; ?>
        <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= \BidSquare\Views\View::escape($error) ?></p><?php endif; ?>
        <?php if (!empty($deliveryAvailable)): ?><form method="post" action="/forgot-password" class="auth-form">
            <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" maxlength="254" required>
            <button class="button button-primary" type="submit">Send reset instructions</button>
        </form><?php endif; ?>
        <p class="auth-switch"><a href="/login">Return to sign in</a></p>
    </div>
</section>
