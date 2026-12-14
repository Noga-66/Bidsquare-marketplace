<?php
use BidSquare\Views\View;
if (!$paymentsAvailable) {
    echo $this->partial('marketplace/payment-unavailable', array());
    return;
}
$oldQuantities = isset($old['quantities']) && is_array($old['quantities']) ? $old['quantities'] : array();
$checkoutBlocked = empty($cart['items']) || empty($regions);
foreach ($cart['items'] as $item) {
    if (!($item['eligible'] ?? $item['available']) || $item['price'] === null || (int) $item['available_quantity'] < 1) { $checkoutBlocked = true; }
}
?>
<section class="page-shell container shopping-shell" aria-labelledby="page-title">
    <p><a href="<?= $checkoutSource === 'cart' ? '/cart' : '/product?id=' . (int) $checkoutProductId ?>"><?= $checkoutSource === 'cart' ? 'Back to basket' : 'Back to listing' ?></a></p>
    <h1 id="page-title">Delivery and checkout</h1>
    <ol class="purchase-steps" aria-label="Purchase steps"><li><a href="/cart">1. Basket</a></li><li aria-current="step">2. Delivery</li><li>3. Payment</li></ol>
    <?php if (!empty($error)): ?><p class="notice notice-error" role="alert"><?= View::escape($error) ?></p><?php endif; ?>
    <?php if (empty($cart['items'])): ?>
        <div class="empty-state"><h2>No items to check out</h2><a class="button button-primary" href="/products?type=fixed">Browse items</a></div>
    <?php else: ?>
        <p>Choose your Egyptian delivery region and address. Continuing reserves the items for 15 minutes and opens simulated payment.</p>
        <form method="post" action="/checkout" class="portal-form commerce-checkout" data-delivery-quote="true">
            <input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
            <input type="hidden" name="source" value="<?= View::escape($checkoutSource) ?>">
            <?php if ($checkoutSource === 'direct'): ?><input type="hidden" name="product_id" value="<?= (int) $checkoutProductId ?>"><?php endif; ?>
            <div class="commerce-layout">
                <div class="commerce-checkout-main">
                    <section class="commerce-panel" aria-labelledby="checkout-items-title">
                        <h2 id="checkout-items-title">Review your items</h2>
                        <ul class="commerce-items">
                        <?php foreach ($cart['items'] as $item): $quantity = isset($oldQuantities[$item['id']]) && is_string($oldQuantities[$item['id']]) ? $oldQuantities[$item['id']] : $item['quantity']; ?>
                            <li class="commerce-item" data-quote-line>
                                <div class="commerce-image">
                                <?php if ($item['available'] && !empty($item['image_id'])): ?><img src="/product-image?id=<?= (int) $item['image_id'] ?>" alt="<?= View::escape($item['title']) ?>" loading="lazy">
                                <?php elseif ($item['available'] && !empty($item['demo_image_url'])): ?><img src="<?= View::escape($item['demo_image_url']) ?>" alt="<?= View::escape($item['title']) ?>" loading="lazy">
                                <?php else: ?><span class="image-placeholder" aria-hidden="true">BidSquare</span><?php endif; ?>
                                </div>
                                <div class="commerce-item-body">
                                    <h3><?= View::escape($item['title']) ?></h3>
                                    <?php if ($item['price'] !== null): ?><p>EGP <?= View::escape($item['price']) ?> each</p><?php endif; ?>
                                    <?= $this->partial('partials/quantity-control', array('item' => $item, 'quantity' => $quantity)) ?>
                                    <?php if (!empty($item['error'])): ?><p class="commerce-error" role="alert"><?= View::escape($item['error']) ?></p><?php endif; ?>
                                </div>
                                <p class="commerce-line-price" data-quote-line-total><?= $item['line_total'] !== null ? 'EGP ' . View::escape($item['line_total']) : 'Unavailable' ?></p>
                            </li>
                        <?php endforeach; ?>
                        </ul>
                    </section>
                    <section class="commerce-panel" aria-labelledby="delivery-address-title">
                        <h2 id="delivery-address-title">Where should we deliver?</h2>
                        <div class="commerce-address-fields"><?= $this->partial('marketplace/address-fields', array('profile' => $profile, 'regions' => $regions)) ?></div>
                    </section>
                </div>
                <aside class="commerce-panel commerce-summary" aria-label="Order summary">
                    <?= $this->partial('marketplace/delivery-quote', array('subtotal' => $cart['subtotal'])) ?>
                    <?php if (!empty($cart['errors'])): ?><ul class="commerce-error" aria-label="Checkout issues"><?php foreach ($cart['errors'] as $issue): ?><li><?= View::escape($issue) ?></li><?php endforeach; ?></ul><?php endif; ?>
                    <p>Your order includes items from one seller. Delivery is charged once per order.</p>
                    <?php if ($checkoutBlocked && $regions): ?><p class="commerce-error" role="status">An item is unavailable. Return to your basket or listing to update your selection.</p><?php endif; ?>
                    <button class="button button-primary" type="submit"<?= $checkoutBlocked ? ' disabled' : '' ?>>Reserve items and continue to payment</button>
                    <p class="field-hint">The 15-minute reservation starts when you continue. Payment is a simulation and asks for no card details.</p>
                </aside>
            </div>
        </form>
    <?php endif; ?>
</section>
