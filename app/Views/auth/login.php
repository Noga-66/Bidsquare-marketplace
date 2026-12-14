<section class="auth-shell container" aria-labelledby="page-title">
    <div class="auth-card">
        <p class="eyebrow">Welcome back</p>
        <h1 id="page-title">Sign in</h1>
        <?php if (!empty($message)): ?><p class="notice" role="status"><?= \BidSquare\Views\View::escape($message) ?></p><?php endif; ?>
        <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= \BidSquare\Views\View::escape($error) ?></p><?php endif; ?>
        <form method="post" action="/login" class="auth-form">
            <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
            <input type="hidden" name="next" value="<?= \BidSquare\Views\View::escape(isset($next) && is_string($next) ? $next : '') ?>">
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" autocomplete="username" maxlength="254" value="<?= \BidSquare\Views\View::escape($email) ?>" required>
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" maxlength="72" required>
            <button class="button button-primary" type="submit">Sign in</button>
        </form>
        <?php $registrationNext = \BidSquare\Support\LoginDestination::normalize(isset($next) && is_string($next) ? $next : ''); ?>
        <div class="auth-links"><a href="/forgot-password">Forgot password?</a><span>New here? <a href="<?= \BidSquare\Views\View::escape('/register' . ($registrationNext !== '' ? '?next=' . rawurlencode($registrationNext) : '')) ?>">Create an account</a></span></div>
    </div>
</section>
