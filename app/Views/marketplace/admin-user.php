<?php
use BidSquare\Views\View;

$editing = $account !== null;
$own = $editing && (int) $account['id'] === (int) $authUser['id'];
?>
<section class="page-shell container admin-editor" aria-labelledby="page-title">
    <a class="back-link" href="/admin/manage?section=users">&larr; All users</a>
    <h1 id="page-title"><?= View::escape($title) ?><?= $editing ? ' #' . (int) $account['id'] : '' ?></h1>
    <?php if ($error): ?><p role="alert" class="notice notice-error"><?= View::escape($error) ?></p><?php endif; ?>
    <?php if (!$own): ?>
    <form method="post" action="<?= $editing ? '/admin/users/update' : '/admin/users/create' ?>" class="stack-form admin-panel">
        <input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
        <label for="account-email">Email address</label>
        <input id="account-email" type="email" name="email" maxlength="254" value="<?= View::escape($email) ?>" autocomplete="off" required>
        <?php if ($editing): ?>
            <input type="hidden" name="id" value="<?= (int) $account['id'] ?>">
            <p class="field-hint">Changing the sign-in email ends existing sessions and invalidates unused password reset links.</p>
        <?php else: ?>
            <label for="initial-access">Initial access</label>
            <select id="initial-access" name="access" required>
                <option value="viewer">User · View products only</option>
                <option value="buyer" <?= $access === 'buyer' ? 'selected' : '' ?>>Buyer · Shop and bid</option>
            </select>
            <p class="field-hint">Seller, support and administrator permissions can be granted separately after creation.</p>
            <label for="new-password">Password</label>
            <input id="new-password" type="password" name="password" minlength="12" maxlength="72" autocomplete="new-password" required>
            <p class="field-hint">Use 12 to 72 bytes. A space-only password is invalid.</p>
            <label for="repeat-password">Confirm password</label>
            <input id="repeat-password" type="password" name="password_confirmation" minlength="12" maxlength="72" autocomplete="new-password" required>
        <?php endif; ?>
        <button type="submit" class="button button-primary"><?= $editing ? 'Save email' : 'Create user' ?></button>
    </form>
    <?php else: ?>
        <p class="notice">You are signed in as <?= View::escape($account['email']) ?>. Another administrator can manage your email and account status.</p>
    <?php endif; ?>
    <?php if ($editing): ?>
        <h2>Account access</h2>
        <p><?= View::escape(ucfirst($account['status'])) ?> &middot; <?= View::escape(implode(', ', $account['roles']) ?: 'User (view only)') ?></p>
        <?php if ($account['status'] === 'active'): ?>
        <form method="post" action="/admin/roles" class="portal-form admin-panel">
            <input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
            <input type="hidden" name="user_id" value="<?= (int) $account['id'] ?>">
            <label>Role
                <select name="role"><?php foreach (['buyer','seller','support','admin'] as $role): ?>
                    <option value="<?= $role ?>"><?= ucfirst($role) ?><?= in_array($role, $account['roles'], true) ? ' (assigned)' : '' ?></option>
                <?php endforeach; ?></select>
            </label>
            <p class="field-hint">Accounts without assigned roles can only browse. Revoking seller access hides listings and cancels open auctions. Role changes require a new sign-in.</p>
            <div class="admin-actions">
                <button class="button button-primary" name="operation" value="grant">Grant role</button>
                <button class="button button-secondary" name="operation" value="revoke">Revoke role</button>
            </div>
        </form>
        <?php endif; ?>
        <?php if (!$own): ?>
        <h2>Account status</h2>
        <form method="post" action="/admin/account-status" class="portal-form admin-panel">
            <input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
            <input type="hidden" name="id" value="<?= (int) $account['id'] ?>">
            <label>Change status
                <select name="status" required>
                    <option value="">Choose an action</option>
                    <?php foreach (['active'=>'Reactivate', 'suspended'=>'Suspend', 'deactivated'=>'Remove access (deactivate)'] as $value=>$label): ?>
                        <?php if ($account['status'] !== $value): ?><option value="<?= $value ?>"><?= $label ?></option><?php endif; ?>
                    <?php endforeach; ?>
                </select>
            </label>
            <p class="field-hint">Suspension and deactivation block sign-in, hide current listings and cancel open auctions. Reactivation keeps those changes. Orders and account history are retained.</p>
            <button class="button button-secondary" type="submit">Update status</button>
        </form>
        <?php endif; ?>
    <?php endif; ?>
</section>
