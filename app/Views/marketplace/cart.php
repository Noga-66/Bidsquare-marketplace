<?php
use BidSquare\Views\View;
$oldQuantities = isset($old['quantities']) && is_array($old['quantities']) ? $old['quantities'] : array();
$canContinue = !empty($cart['items']) && $cart['seller_id'] !== null;
foreach ($cart['items'] as $item) {
    if (!($item['eligible'] ?? $item['available'])) { $canContinue = false; }
}
?>
<section class="page-shell container shopping-shell" aria-labelledby="page-title">
    <p class="eyebrow">Your shopping basket</p>
    <h1 id="page-title">Basket</h1>
    <ol class="purchase-steps" aria-label="Purchase steps"><li aria-current="step">1. Basket</li><li>2. Delivery</li><li>3. Payment</li></ol>
    <?php if (!empty($message)): ?><p class="notice" role="status"><?= View::escape($message) ?></p><?php endif; ?>
    <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= View::escape($error) ?></p><?php endif; ?>
    <?php if (empty($cart['items'])): ?>
        <div class="empty-state"><h2>Your basket is empty</h2><p>Add a fixed-price item to start shopping.</p><a class="button button-primary" href="/products?type=fixed">Browse items</a></div>
    <?php else: ?>
        <p>Each basket contains items from one seller. Items are reserved when you continue from delivery to payment.</p>
        <form id="cart-update" method="post" action="/cart/update"><input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>"></form>
        <div class="commerce-layout" data-cart-quote>
            <section class="commerce-panel" aria-labelledby="basket-items-title">
                <h2 id="basket-items-title">Your items</h2>
                <ul class="commerce-items">
                <?php foreach ($cart['items'] as $item): $quantity = isset($oldQuantities[$item['id']]) && is_string($oldQuantities[$item['id']]) ? $oldQuantities[$item['id']] : $item['quantity']; ?>
                    <li class="commerce-item" data-quote-line>
                        <div class="commerce-image">
                        <?php if ($item['available'] && !empty($item['image_id'])): ?><img src="/product-image?id=<?= (int) $item['image_id'] ?>" alt="<?= View::escape($item['title']) ?>" loading="lazy">
                        <?php elseif ($item['available'] && !empty($item['demo_image_url'])): ?><img src="<?= View::escape($item['demo_image_url']) ?>" alt="<?= View::escape($item['title']) ?>" loading="lazy">
                        <?php else: ?><span class="image-placeholder" aria-hidden="true">BidSquare</span><?php endif; ?>
                        </div>
                        <div class="commerce-item-body">
                            <h3><?php if ($item['available']): ?><a href="/product?id=<?= (int) $item['id'] ?>"><?= View::escape($item['title']) ?></a><?php else: ?><?= View::escape($item['title']) ?><?php endif; ?></h3>
                            <?php if ($item['price'] !== null): ?><p>EGP <?= View::escape($item['price']) ?> each</p><?php endif; ?>
                            <?= $this->partial('partials/quantity-control', array('item' => $item, 'quantity' => $quantity, 'formId' => 'cart-update')) ?>
                            <?php if (!empty($item['error'])): ?><p class="commerce-error" role="alert"><?= View::escape($item['error']) ?></p><?php endif; ?>
                            <form method="post" action="/cart/remove"><input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>"><input type="hidden" name="product_id" value="<?= (int) $item['id'] ?>"><button class="button button-secondary" type="submit">Remove item</button></form>
                        </div>
                        <p class="commerce-line-price" data-quote-line-total><?= $item['line_total'] !== null ? 'EGP ' . View::escape($item['line_total']) : 'Unavailable' ?></p>
                    </li>
                <?php endforeach; ?>
                </ul>
                <div class="commerce-actions"><button class="button button-secondary" type="submit" form="cart-update">Update quantities</button><a href="/products?type=fixed">Continue shopping</a></div>
            </section>
            <aside class="commerce-panel commerce-summary" aria-labelledby="basket-summary-title">
                <h2 id="basket-summary-title">Basket summary</h2>
                <dl class="commerce-totals"><div><dt>Item subtotal</dt><dd data-quote-subtotal aria-live="polite" aria-atomic="true">EGP <?= View::escape($cart['subtotal']) ?></dd></div><div><dt>Delivery</dt><dd>Calculated after region selection</dd></div></dl>
                <?php if (!empty($cart['errors'])): ?><ul class="commerce-error" aria-label="Basket issues"><?php foreach ($cart['errors'] as $issue): ?><li><?= View::escape($issue) ?></li><?php endforeach; ?></ul><?php endif; ?>
                <p>Delivery is available within Egypt. Choose your governorate and address in the next step.</p>
                <?php if (!$paymentsAvailable): ?><p class="notice" role="status"><?= View::escape($paymentUnavailableMessage) ?></p>
                <?php elseif ($canContinue): ?><button class="button button-primary" type="submit" form="cart-update" name="continue" value="checkout">Continue to delivery</button>
                <?php else: ?><p class="commerce-error" role="status">Update quantities or remove unavailable items before continuing.</p><?php endif; ?>
                <p class="field-hint">Continuing saves your quantities. Prices and availability are checked again at checkout.</p>
                <?php if ($paymentsAvailable): ?><p class="field-hint">Payment is a simulation. No card or bank details are needed.</p><?php endif; ?>
            </aside>
        </div>
    <?php endif; ?>
</section>
