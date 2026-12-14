<?php if (!$items): ?>
    <div class="empty-state"><h2>No listings found</h2><p>Try a different keyword, or clear the filters.</p></div>
<?php else: ?>
    <div class="product-grid">
        <?php foreach ($items as $product): ?>
            <?= $this->partial('partials/product-card', array('product' => $product, 'authUser' => $authUser, 'csrfToken' => $csrfToken)) ?>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
