<?php use BidSquare\Views\View; ?>
<p class="delivery-country"><strong>Country:</strong> Egypt</p>
<label>Recipient name<input name="recipient_name" autocomplete="name" minlength="2" maxlength="100" required value="<?= View::escape($profile['display_name']??'') ?>"></label>
<label>Phone<input name="phone" type="tel" autocomplete="tel" minlength="8" maxlength="30" required value="<?= View::escape($profile['phone']??'') ?>"></label>
<label>Governorate / delivery region<select name="region_id" autocomplete="address-level1" data-quote-region required><option value="">Choose an Egyptian region</option>
<?php foreach($regions as $region): ?><option value="<?= (int)$region['id'] ?>" data-delivery-fee="<?= View::escape($region['fee']) ?>" <?= (int)($profile['region_id']??0)===(int)$region['id']?'selected':'' ?>><?= View::escape($region['name']) ?> &mdash; EGP <?= View::escape($region['fee']) ?></option><?php endforeach; ?></select></label>
<label>Full delivery address<textarea name="address" autocomplete="street-address" minlength="10" maxlength="1000" required aria-describedby="delivery-address-hint"><?= View::escape($profile['address']??'') ?></textarea></label>
<p class="field-hint" id="delivery-address-hint">Include your city or district, street, building and apartment number.</p>
<?php if(!$regions): ?><p role="status">Checkout is unavailable until an administrator configures an approved Egyptian delivery fee schedule.</p><?php endif; ?>
