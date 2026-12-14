<?php use BidSquare\Views\View; ?>
<section class="page-shell container"><h1>Profile and address</h1><p>Order addresses are saved as snapshots. Editing your profile does not change existing orders.</p>
<?php if(!empty($error)): ?><p role="alert"><?= View::escape($error) ?></p><?php endif; ?>
<form method="post" action="/account/profile" class="portal-form"><input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>">
<label>Display name<input name="display_name" autocomplete="name" required minlength="2" maxlength="100" value="<?= View::escape($profile['display_name']) ?>"></label>
<label>Phone<input type="tel" name="phone" autocomplete="tel" required minlength="8" maxlength="30" value="<?= View::escape($profile['phone']) ?>"></label>
<label>Default region<select name="region_id"><option value="">Choose later</option><?php foreach($regions as $region): ?><option value="<?= (int)$region['id'] ?>" <?= (int)$profile['region_id']===(int)$region['id']?'selected':'' ?>><?= View::escape($region['name']) ?></option><?php endforeach; ?></select></label>
<label>Delivery address<textarea name="address" autocomplete="street-address" required minlength="10" maxlength="1000"><?= View::escape($profile['address']) ?></textarea></label>
<button class="button button-primary">Save profile</button></form><p><a href="/dashboard">Dashboard</a></p></section>
