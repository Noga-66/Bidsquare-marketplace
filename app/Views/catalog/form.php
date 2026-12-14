<section class="page-shell container form-page" aria-labelledby="page-title">
    <?php $selectedType = isset($product['purchase_type']) && is_string($product['purchase_type']) ? $product['purchase_type'] : 'fixed'; ?>
    <?php
    $adminEditing = !empty($adminEditing);
    $adminCreate = $adminEditing && !$editing;
    $base = $adminEditing ? '/admin/products' : '/products';
    $waitingForSchedule = $adminEditing && $editing && $selectedType === 'auction' && empty($product['auction_status'])
        && in_array($product['status'], ['draft', 'rejected'], true);
    ?>
    <?php if ($adminEditing): ?><a class="back-link" href="/admin/manage?section=products">&larr; Product management</a><?php endif; ?>
    <p class="eyebrow"><?= $adminEditing ? 'Administrator tools' : 'Seller workspace' ?></p>
    <h1 id="page-title"><?= !$editing ? 'Create a listing' : ($adminEditing ? 'Edit listing for review' : 'Manage listing') ?></h1>
    <?php if (!empty($notice)): ?><p class="notice" role="status"><?= \BidSquare\Views\View::escape($notice) ?></p><?php endif; ?>
    <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= \BidSquare\Views\View::escape($error) ?></p><?php endif; ?>
    <?php if ($editing): ?>
        <p class="status-summary">Status: <span class="status-pill status-<?= \BidSquare\Views\View::escape($product['status']) ?>"><?= \BidSquare\Views\View::escape(str_replace('_', ' ', ucfirst($product['status']))) ?></span></p>
        <?php if (!empty($product['moderation_note'])): ?><p class="notice"><?= \BidSquare\Views\View::escape($product['moderation_note']) ?></p><?php endif; ?>
        <?php if ($adminEditing): ?>
            <p>Seller #<?= (int) $product['seller_id'] ?> · <?= \BidSquare\Views\View::escape($product['seller_email']) ?>. <?= $waitingForSchedule ? 'The seller must set auction terms before review.' : 'Saving sends this listing back to review.' ?></p>
            <?php if ($product['status'] === 'pending_review'): ?><a href="/admin/products#listing-<?= (int) $product['id'] ?>">Go to listing review</a><?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($editing && (!in_array($product['status'], $adminEditing ? array('draft','pending_review','rejected','approved') : array('draft','rejected','approved'), true) || !empty($product['auction_locked']) || ($adminEditing && (int) $product['reserved_quantity'] !== 0))): ?>
        <p class="notice"><?= $adminEditing ? 'This listing is preserved and cannot be edited because its status, reserved stock, or auction activity locks it.' : 'This listing is preserved in its current state and cannot be edited. Auctions are locked after they start.' ?> <a href="<?= $adminEditing ? '/admin/manage?section=products' : '/products/create' ?>"><?= $adminEditing ? 'Return to product management' : 'Create a new listing' ?></a></p>
        <?php if (!$adminEditing && $product['status'] === 'pending_review' && empty($product['auction_locked'])): ?><form method="post" action="/products/archive"><input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>"><input type="hidden" name="product_id" value="<?= (int)$product['id'] ?>"><button class="button button-secondary">Archive submission</button></form><?php endif; ?>
    <?php else: ?>
    <?php if (!$waitingForSchedule): ?>
    <form method="post" action="<?= $base . ($editing ? '/update' : '/create') ?>" class="stack-form">
        <?php if ($adminCreate): ?>
            <label for="listing-seller">Seller account</label>
            <input id="listing-seller" type="text" list="seller-options" name="seller_id" inputmode="numeric" pattern="[1-9][0-9]{0,17}" required
                   placeholder="Select a seller or enter their ID" value="<?= $sellerId ? (int) $sellerId : '' ?>">
            <datalist id="seller-options">
                <?php foreach ($sellers as $owner): ?>
                    <option value="<?= (int) $owner['id'] ?>"><?= \BidSquare\Views\View::escape($owner['email']) ?></option>
                <?php endforeach; ?>
            </datalist>
            <p class="field-hint">Choose the active seller who owns this listing. Find their ID under <a href="/admin/manage?section=users">Users</a>. The seller can manage photos and schedule auctions.</p>
        <?php endif; ?>
        <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
        <?php if ($editing): ?><input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>"><input type="hidden" name="purchase_type" value="<?= \BidSquare\Views\View::escape($product['purchase_type']) ?>">
        <?php else: ?><label for="purchase_type">Purchase type</label><select id="purchase_type" name="purchase_type"><option value="fixed" <?= $selectedType === 'fixed' ? 'selected' : '' ?>>Fixed price</option><option value="auction" <?= $selectedType === 'auction' ? 'selected' : '' ?>>Timed auction</option></select><?php endif; ?>
        <label for="title">Title</label><input id="title" name="title" maxlength="160" minlength="3" required value="<?= \BidSquare\Views\View::escape(isset($product['title']) ? (string) $product['title'] : '') ?>">
        <label for="category_id">Category</label><select id="category_id" name="category_id" required><option value="">Choose category</option><?php foreach ($categories as $category): ?><option value="<?= (int) $category['id'] ?>" <?= isset($product['category_id']) && (int) $product['category_id'] === (int) $category['id'] ? 'selected' : '' ?>><?= \BidSquare\Views\View::escape(\BidSquare\Views\View::categoryName($category['name'])) ?></option><?php endforeach; ?></select>
        <label for="condition_label">Condition</label><input id="condition_label" name="condition_label" maxlength="60" required value="<?= \BidSquare\Views\View::escape(isset($product['condition_label']) ? (string) $product['condition_label'] : '') ?>" placeholder="For example: new, lightly used">
        <label for="delivery_option">Delivery option</label>
        <select id="delivery_option" name="delivery_option">
            <?php $currentDelivery = isset($product['delivery_option']) && is_string($product['delivery_option']) ? $product['delivery_option'] : 'delivery'; ?>
            <?php foreach (array('delivery' => 'Delivery to buyer', 'pickup' => 'Pickup only', 'both' => 'Delivery or pickup') as $dValue => $dLabel): ?>
                <option value="<?= $dValue ?>" <?= $currentDelivery === $dValue ? 'selected' : '' ?>><?= $dLabel ?></option>
            <?php endforeach; ?>
        </select>
        <p class="field-hint">Online auction purchases require delivery. For delivery or pickup listings, online checkout uses delivery.</p>
        <label for="description">Description</label><textarea id="description" name="description" rows="8" maxlength="10000" required><?= \BidSquare\Views\View::escape(isset($product['description']) ? (string) $product['description'] : '') ?></textarea>
        <fieldset class="attribute-fields">
            <legend>Item details (optional)</legend>
            <?php $attrs = isset($product['attributes']) && is_array($product['attributes']) ? $product['attributes'] : array(); ?>
            <?php foreach (array('style' => 'Style', 'period' => 'Period', 'material' => 'Material') as $attrKey => $attrLabel): ?>
                <label for="attr_<?= $attrKey ?>"><?= $attrLabel ?>
                    <select id="attr_<?= $attrKey ?>" name="attr_<?= $attrKey ?>">
                        <option value="">Not specified</option>
                        <?php foreach (\BidSquare\Support\ProductAttributes::options($attrKey) as $option): ?>
                            <option value="<?= \BidSquare\Views\View::escape($option) ?>" <?= isset($attrs[$attrKey]) && $attrs[$attrKey] === $option ? 'selected' : '' ?>><?= \BidSquare\Views\View::escape($option) ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
            <?php endforeach; ?>
            <label for="attr_designer">Artist, designer or maker
                <input id="attr_designer" name="attr_designer" maxlength="80" value="<?= \BidSquare\Views\View::escape(isset($attrs['designer']) ? $attrs['designer'] : '') ?>">
            </label>
        </fieldset>
        <?php if ($selectedType === 'fixed' || !$editing): ?>
            <div id="fixed-fields" <?= $selectedType === 'auction' ? 'hidden' : '' ?>>
                <label for="price">Fixed price (EGP)</label><input id="price" name="price" inputmode="decimal" <?= $editing && $selectedType === 'fixed' ? 'required' : '' ?> value="<?= \BidSquare\Views\View::escape(isset($product['price']) && $product['price'] !== null ? (string) $product['price'] : '') ?>">
                <label for="stock_on_hand">Quantity</label><input id="stock_on_hand" name="stock_on_hand" type="number" min="<?= $adminEditing ? '1' : '0' ?>" max="2147483647" step="1" <?= $selectedType === 'fixed' ? 'required' : '' ?> value="<?= $selectedType === 'auction' ? '1' : (isset($product['stock_on_hand']) ? (int) $product['stock_on_hand'] : 1) ?>">
                <p class="field-hint"><?= $adminEditing ? 'Stock must be at least one item. Reserved stock and active auctions cannot be changed.' : 'Use zero for an out-of-stock fixed-price listing. Stock cannot be lower than reserved quantities.' ?></p>
            </div>
            <?php if (!$editing): ?><noscript><p class="field-hint">For a timed auction, leave the fixed price empty and set quantity to 1. Auction terms are added after saving.</p></noscript><?php endif; ?>
        <?php else: ?><p class="field-hint">Auction terms are added after saving this draft.</p><input type="hidden" name="stock_on_hand" value="1"><input type="hidden" name="price" value=""><?php endif; ?>
        <?php if ($adminCreate): ?><p class="field-hint">Fixed-price products go to review. Auctions are saved as drafts for the seller to schedule. Add photos after saving.</p><?php endif; ?>
        <button class="button button-primary" type="submit"><?= $editing ? 'Save listing' : ($adminCreate ? 'Create listing' : 'Save draft') ?></button>
    </form>
    <?php endif; ?>

    <?php if ($editing): ?>
        <?php if (empty($uploadsEnabled)): ?>
            <p class="notice">Image changes are disabled until private storage has been verified for this server.</p>
        <?php elseif ((int) ($product['reserved_quantity'] ?? 0) !== 0): ?>
            <p class="notice">Images cannot be changed while stock is reserved.</p>
        <?php else: ?>
            <section class="image-manager" aria-labelledby="images-title">
                <h2 id="images-title">Product images</h2>
                <p class="field-hint">Upload up to five JPG, PNG or WebP images. Each can be up to 5 MB and 4000 × 4000 pixels.</p>
                <?php if ($product['images']): ?>
                    <div class="image-manager-grid">
                        <?php foreach ($product['images'] as $image): ?>
                            <figure>
                                <img src="<?= $adminEditing ? '/admin/products/images/preview' : '/product-image-preview' ?>?id=<?= (int) $image['id'] ?>" alt="Listing image <?= (int) $image['position'] ?>">
                                <figcaption><?= (int) $image['width'] ?> × <?= (int) $image['height'] ?> px</figcaption>
                                <form method="post" action="<?= $base ?>/images/remove">
                                    <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
                                    <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                                    <input type="hidden" name="image_id" value="<?= (int) $image['id'] ?>">
                                    <button class="button button-secondary" type="submit">Remove image</button>
                                </form>
                            </figure>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
                <?php if (count($product['images']) < 5): ?>
                    <form method="post" action="<?= $base ?>/images/add" enctype="multipart/form-data" class="upload-form">
                        <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
                        <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                        <label for="image">Add one image</label>
                        <input id="image" name="image" type="file" accept="image/jpeg,image/png,image/webp" required>
                        <button class="button button-secondary" type="submit">Upload image</button>
                    </form>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    <?php endif; ?>
    <?php if ($editing && !$adminEditing): ?>
        <?php if (in_array($product['status'], array('draft', 'rejected'), true) && $product['purchase_type'] === 'auction'): ?><p><a class="button button-secondary" href="/auctions/setup?product_id=<?= (int) $product['id'] ?>">Set up auction terms</a></p><?php endif; ?>
        <?php if (in_array($product['status'], array('draft', 'rejected'), true)): ?><form method="post" action="/products/submit" class="submit-listing-form"><input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>"><input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>"><button class="button button-primary" type="submit">Submit for review</button></form><?php endif; ?>
        <?php if (in_array($product['status'], array('draft', 'pending_review', 'rejected', 'approved'), true)): ?><form method="post" action="/products/archive" class="submit-listing-form"><input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>"><input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>"><button class="button button-secondary" type="submit">Archive listing</button></form><?php endif; ?>
    <?php endif; ?>
    <?php endif; ?>
</section>
