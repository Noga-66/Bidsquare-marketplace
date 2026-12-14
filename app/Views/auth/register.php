<?php $registrationNext = \BidSquare\Support\LoginDestination::normalize(isset($next) && is_string($next) ? $next : ''); ?>
<section class="auth-shell container" aria-labelledby="page-title">
    <div class="auth-card">
        <p class="eyebrow">Join BidSquare</p>
        <h1 id="page-title">Create your account</h1>
        <p class="auth-intro">Create a buyer account to get started. Additional roles are granted by an administrator.</p>
        <?php if (!empty($message)): ?><p class="notice" role="status"><?= \BidSquare\Views\View::escape($message) ?></p><?php endif; ?>
        <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= \BidSquare\Views\View::escape($error) ?></p><?php endif; ?>
        <form method="post" action="/register" class="auth-form">
            <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
            <input type="hidden" name="next" value="<?= \BidSquare\Views\View::escape($registrationNext) ?>">
            <label for="email">Email address</label>
            <input id="email" name="email" type="email" autocomplete="email" maxlength="254" value="<?= \BidSquare\Views\View::escape($email) ?>" required>
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="new-password" minlength="12" maxlength="72" required aria-describedby="password-hint">
            <p class="field-hint" id="password-hint">Use 12–72 characters. Passwords are stored as one-way hashes.</p>
            <label for="password_confirmation">Confirm password</label>
            <input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password" minlength="12" maxlength="72" required>
            <button class="button button-primary" type="submit">Create account</button>
        </form>
        <p class="auth-switch">Already registered? <a href="<?= \BidSquare\Views\View::escape('/login' . ($registrationNext !== '' ? '?next=' . rawurlencode($registrationNext) : '')) ?>">Sign in</a></p>
    </div>
</section>
