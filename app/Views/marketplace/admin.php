<?php
use BidSquare\Views\View;
use BidSquare\Support\Money;

$products = $section === 'products';
$users = $section === 'users';
$search = $search ?? '';
$querySuffix = $search === '' ? '' : '&q=' . rawurlencode($search);
?>
<section class="page-shell container" aria-labelledby="admin-title">
    <div class="page-heading-row">
        <div>
            <p class="eyebrow">Administrator tools</p>
            <h1 id="admin-title"><?= View::escape(ucfirst($section)) ?></h1>
        </div>
        <?php if ($users): ?><a class="button button-primary" href="/admin/users/create">+ Add user</a><?php endif; ?>
        <?php if ($products): ?><a class="button button-primary" href="/admin/products/create">+ Add product</a><?php endif; ?>
    </div>
    <nav class="portal-nav" aria-label="Administration">
        <a href="/dashboard">Dashboard</a>
        <?php foreach (['users','products','regions','reviews','auctions','payments','audit'] as $tab): ?>
            <a href="/admin/manage?section=<?= $tab ?>" <?= $section === $tab ? 'aria-current="page"' : '' ?>><?= ucfirst($tab) ?></a>
        <?php endforeach; ?>
        <a href="/admin/products">Listings awaiting review</a>
        <a href="/admin/categories">Categories</a>
    </nav>
    <?php if ($products || $users): ?>
        <form class="admin-search" method="get" action="/admin/manage" role="search" aria-label="Search <?= $section ?>">
            <input type="hidden" name="section" value="<?= $section ?>">
            <label class="visually-hidden" for="admin-query">Search <?= $section ?></label>
            <input type="search" id="admin-query" name="q" maxlength="100" value="<?= View::escape($search) ?>"
                placeholder="<?= $products ? 'Title, seller email or product ID' : 'Email or user ID' ?>">
            <button class="button button-primary">Search</button>
            <?php if ($search !== ''): ?><a href="/admin/manage?section=<?= $section ?>">Clear</a><?php endif; ?>
        </form>
        <p class="field-hint"><?= $products
            ? 'Edits go to review. Archiving removes a product from the catalog and keeps its history. Reservations and started auctions lock changes.'
            : 'Manage each user’s sign-in email, roles and access. Deactivated accounts retain their order history.' ?></p>
    <?php endif; ?>
    <?php if (!empty($notice)): ?><p class="notice" role="status"><?= View::escape($notice) ?></p><?php endif; ?>
    <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= View::escape($error) ?></p><?php endif; ?>
    <?php if ($records): ?>
    <div class="table-scroll"><table class="<?= $products || $users ? 'admin-inventory' : '' ?>">
        <thead><tr>
            <?php if ($products): ?>
                <th>Product</th><th>Seller</th><th>Price &amp; stock</th><th>Status</th><th>Actions</th>
            <?php elseif ($users): ?>
                <th>Account</th><th>Access</th><th>Status</th><th>Actions</th>
            <?php else: ?>
                <?php foreach (array_keys($records[0]) as $key): ?>
                    <th><?= View::escape(ucwords(str_replace('_',' ',$key))) ?></th>
                <?php endforeach; ?>
            <?php endif; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($records as $record): ?>
            <?php if ($products): ?>
                <tr data-listing-row="<?= (int) $record['id'] ?>">
                    <td data-label="Product">
                        <strong><?= View::escape($record['title']) ?></strong>
                        <small>#<?= (int) $record['id'] ?> &middot; <?= View::escape(View::categoryName($record['category_name'])) ?></small>
                        <small>Updated <time data-local-time datetime="<?= View::escape(str_replace(' ', 'T', $record['updated_at']) . 'Z') ?>"><?= View::escape($record['updated_at']) ?> UTC</time></small>
                    </td>
                    <td data-label="Seller">#<?= (int) $record['seller_id'] ?><small><?= View::escape($record['seller_email']) ?></small></td>
                    <td data-label="Price &amp; stock">
                        <?= $record['purchase_type'] === 'auction' ? 'Auction' : 'EGP ' . View::escape(Money::display($record['price'])) ?>
                        <small><?= (int) $record['stock_on_hand'] ?> in stock &middot; <?= (int) $record['reserved_quantity'] ?> reserved</small>
                    </td>
                    <td data-label="Status" data-listing-status>
                        <span class="status-pill status-<?= View::escape($record['status']) ?>"><?= View::escape(ucfirst(str_replace('_',' ', $record['status']))) ?></span>
                    </td>
                    <td data-label="Actions" data-listing-actions>
                        <a class="back-link" href="/admin/products/edit?id=<?= (int) $record['id'] ?>"><?= !empty($record['auction_locked']) || (int) $record['reserved_quantity'] || in_array($record['status'], ['archived','sold','suspended'], true) ? 'View listing' : 'Edit listing' ?></a>
                        <?php if (in_array($record['status'], ['draft','pending_review','rejected','approved'], true)
                            && (int) $record['reserved_quantity'] === 0 && empty($record['auction_locked'])): ?>
                            <form method="post" action="/admin/products/archive" class="admin-archive" data-ajax-archive>
                                <input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
                                <input type="hidden" name="product_id" value="<?= (int) $record['id'] ?>">
                                <label class="check-label"><input type="checkbox" name="confirm_archive" value="1" required> Confirm archive</label>
                                <button class="button button-secondary" type="submit">Archive</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php elseif ($users): ?>
                <tr>
                    <td data-label="Account"><strong><?= View::escape($record['email']) ?></strong><small>User #<?= (int) $record['id'] ?></small></td>
                    <td data-label="Access"><?= View::escape($record['roles'] ? ucwords(str_replace(',', ', ', $record['roles'])) : 'User (view only)') ?></td>
                    <td data-label="Status"><span class="status-pill status-<?= View::escape($record['status']) ?>"><?= View::escape(ucfirst($record['status'])) ?></span></td>
                    <td data-label="Actions">
                        <div class="admin-actions">
                            <a class="back-link" href="/admin/users/edit?id=<?= (int) $record['id'] ?>">Manage user</a>
                            <?php if ($record['status'] === 'active' && in_array('seller', explode(',', $record['roles'] ?? ''), true)): ?>
                                <a class="back-link" href="/admin/products/create?seller_id=<?= (int) $record['id'] ?>">Add product</a>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php else: ?>
                <tr><?php foreach ($record as $key => $value): ?>
                    <td><?php if ($key === 'order_id'): ?><a href="/order?id=<?= (int) $value ?>">#<?= (int) $value ?></a>
                    <?php elseif ($value && str_ends_with($key, '_at')): ?><time data-local-time datetime="<?= View::escape(str_replace(' ', 'T', $value) . 'Z') ?>"><?= View::escape($value) ?> UTC</time>
                    <?php else: ?><?= View::escape($value ?? '—') ?><?php endif; ?></td>
                <?php endforeach; ?></tr>
            <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php else: ?><p class="empty-state">No records found.</p><?php endif; ?>
    <nav aria-label="Administration pages" class="admin-actions">
        <?php if ($pageNumber > 1): ?><a href="/admin/manage?section=<?= View::escape($section) ?>&amp;page=<?= $pageNumber - 1 ?><?= View::escape($querySuffix) ?>">Previous</a><?php endif; ?>
        <?php if (!empty($hasNextPage)): ?><a href="/admin/manage?section=<?= View::escape($section) ?>&amp;page=<?= $pageNumber + 1 ?><?= View::escape($querySuffix) ?>">Next</a><?php endif; ?>
    </nav>
<?php if($section==='regions'):
    $old=isset($old)&&is_array($old)?$old:array();
    $oldVal=static fn(string $key,string $fallback=''): string => isset($old[$key])&&is_string($old[$key])?$old[$key]:$fallback;
?>
<h2>Approved Egyptian delivery schedule</h2><p>No fees are activated by default. Enter an approved region and EGP fee. Existing order snapshots are retained.</p>
<form method="post" action="/admin/regions" class="portal-form"><input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>"><label>Region ID (leave blank to create)<input type="number" name="region_id" min="1" value="<?= View::escape($oldVal('region_id')) ?>"></label><label>Egyptian region name<input name="name" required minlength="2" maxlength="120" value="<?= View::escape($oldVal('name')) ?>"></label><label>Delivery fee EGP<input name="fee" type="number" min="0" max="9999999999.99" step="0.01" required value="<?= View::escape($oldVal('fee')) ?>"></label><label>Status<select name="is_active"><option value="0"<?= $oldVal('is_active','0')==='0'?' selected':'' ?>>Inactive</option><option value="1"<?= $oldVal('is_active','0')==='1'?' selected':'' ?>>Active</option></select></label><label class="check-label"><input type="checkbox" name="approved_schedule" value="1" required<?= $oldVal('approved_schedule')==='1'?' checked':'' ?>> I confirm this region and fee belong to the approved Egyptian delivery schedule.</label><button class="button button-primary">Save delivery region</button></form>
<?php elseif($section==='reviews'):
    $old=isset($old)&&is_array($old)?$old:array();
    $oldVal=static fn(string $key,string $fallback=''): string => isset($old[$key])&&is_string($old[$key])?$old[$key]:$fallback;
?>
<h2>Moderate review visibility</h2><form method="post" action="/admin/reviews" class="portal-form"><input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>"><label>Review ID<input type="number" min="1" name="id" required value="<?= View::escape($oldVal('id')) ?>"></label><label>Visibility<select name="status"><option value="hidden"<?= $oldVal('status','hidden')==='hidden'?' selected':'' ?>>Hidden</option><option value="visible"<?= $oldVal('status','hidden')==='visible'?' selected':'' ?>>Visible</option></select></label><button class="button button-primary">Save visibility</button></form>
<?php endif; ?></section>
