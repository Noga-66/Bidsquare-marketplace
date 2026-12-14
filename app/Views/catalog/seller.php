<section class="page-shell container" aria-labelledby="page-title">
    <p class="eyebrow">Seller workspace</p>
    <?php if (!empty($notice)): ?><p class="notice" role="status"><?= \BidSquare\Views\View::escape($notice) ?></p><?php endif; ?>
    <div class="page-heading-row"><div><h1 id="page-title">Your listings</h1><p class="page-intro">Draft listings remain private until approved by a marketplace administrator.</p></div><a class="button button-primary" href="/products/create">Create listing</a></div>
    <?php if (count($products) === 0): ?><div class="empty-state"><h2>No listings yet</h2><p>Start by creating a product listing.</p></div>
    <?php else: ?><div class="table-wrap"><table class="data-table"><thead><tr><th>Listing</th><th>Category</th><th>Type</th><th>Status</th><th>Price</th><th>Stock</th><th>Updated</th><th></th></tr></thead><tbody>
        <?php foreach ($products as $product): ?>
            <tr data-listing-row="<?= (int) $product['id'] ?>">
                <td><?= \BidSquare\Views\View::escape($product['title']) ?></td>
                <td><?= \BidSquare\Views\View::escape($product['category_name']) ?></td>
                <td><?= \BidSquare\Views\View::escape(ucfirst($product['purchase_type'])) ?></td>
                <td data-listing-status><span class="status-pill status-<?= \BidSquare\Views\View::escape($product['status']) ?>"><?= \BidSquare\Views\View::escape(str_replace('_', ' ', ucfirst($product['status']))) ?></span></td>
                <td><?= $product['price'] === null ? '—' : 'EGP ' . \BidSquare\Views\View::escape((string) $product['price']) ?></td>
                <td><?= (int) $product['stock_on_hand'] ?></td>
                <td><time data-local-time datetime="<?= \BidSquare\Views\View::escape(str_replace(' ', 'T', $product['updated_at']) . 'Z') ?>"><?= \BidSquare\Views\View::escape($product['updated_at']) ?> UTC</time></td>
                <td data-listing-actions>
                    <?php if ($product['status'] === 'archived'): ?>
                        Archived
                    <?php else: ?>
                        <a href="/products/edit?id=<?= (int) $product['id'] ?>">Manage</a>
                        <?php if (in_array($product['status'], array('draft', 'pending_review', 'rejected', 'approved'), true) && empty($product['reserved_quantity']) && empty($product['auction_locked'])): ?>
                            <form method="post" action="/products/archive" data-ajax-archive>
                                <input type="hidden" name="_csrf" value="<?= \BidSquare\Views\View::escape($csrfToken) ?>">
                                <input type="hidden" name="product_id" value="<?= (int) $product['id'] ?>">
                                <button class="button button-secondary" type="submit">Archive</button>
                            </form>
                        <?php endif; ?>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
    </tbody></table></div><?php endif; ?>
</section>
