<?php
use BidSquare\Support\CatalogFilterLinks;
use BidSquare\Views\View;

$fields = CatalogFilterLinks::query($filters);
unset($fields['per_page']);
foreach ($fields as $key => $value): ?>
    <input type="hidden" name="<?= View::escape($key) ?>" value="<?= View::escape($value) ?>">
<?php endforeach; ?>
