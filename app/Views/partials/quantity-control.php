<?php
use BidSquare\Views\View;

$inputId = 'quantity-' . (int) $item['id'];
$stockHintId = $inputId . '-stock';
$availableQuantity = max(0, min(999999, (int) $item['available_quantity']));
?>
<div class="commerce-quantity">
    <label for="<?= View::escape($inputId) ?>">Quantity for <?= View::escape($item['title']) ?></label>
    <div class="quantity-control" data-quantity-control>
        <button type="button" data-quantity-decrease hidden aria-controls="<?= View::escape($inputId) ?>" aria-label="Decrease quantity for <?= View::escape($item['title']) ?>">&minus;</button>
        <input id="<?= View::escape($inputId) ?>"<?php if (!empty($formId)): ?> form="<?= View::escape($formId) ?>"<?php endif; ?> type="number" name="quantities[<?= (int) $item['id'] ?>]" min="1" max="<?= max(1, $availableQuantity) ?>" step="1" inputmode="numeric" value="<?= View::escape($quantity) ?>" aria-describedby="<?= View::escape($stockHintId) ?>" data-quantity-input data-quote-quantity data-unit-price="<?= View::escape($item['price'] ?? '') ?>" required>
        <button type="button" data-quantity-increase hidden aria-controls="<?= View::escape($inputId) ?>" aria-label="Increase quantity for <?= View::escape($item['title']) ?>">+</button>
    </div>
    <p class="field-hint" id="<?= View::escape($stockHintId) ?>"><?php if ($availableQuantity === 0): ?>Currently unavailable.<?php elseif ($availableQuantity === 1): ?>Only 1 available; the quantity is limited to 1.<?php else: ?><?= $availableQuantity ?> currently available. Choose between 1 and <?= $availableQuantity ?>.<?php endif; ?></p>
</div>
