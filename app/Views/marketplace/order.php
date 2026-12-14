<?php use BidSquare\Views\View;
$buyer=(int)$authUser['id']===(int)$order['buyer_id'];
$seller=(int)$authUser['id']===(int)$order['seller_id'];
$csrf='<input type="hidden" name="_csrf" value="'.View::escape($csrfToken).'"><input type="hidden" name="id" value="'.(int)$order['id'].'">';
$old=isset($old)&&is_array($old)?$old:array();
$oldAction=isset($oldAction)&&is_string($oldAction)?$oldAction:'';
$oldVal=static fn(string $action,string $key,string $fallback=''): string => $oldAction===$action&&isset($old[$key])&&is_string($old[$key])?$old[$key]:$fallback;
?>
<section class="page-shell container"><p><a href="/orders">All orders</a></p><h1>Order #<?= (int)$order['id'] ?></h1><p class="eyebrow"><?= View::escape($order['status']) ?></p>
<?php if(!empty($error)): ?><p class="notice notice-error" role="alert"><?= View::escape($error) ?></p><?php endif; ?>
<?php if(!$paymentsAvailable && $order['status']==='pending_payment'): ?><p class="notice" role="status"><?= View::escape($paymentUnavailableMessage) ?></p><?php endif; ?>
<?php if($buyer&&$order['purchase_type']==='fixed'&&in_array($order['status'],array('payment_failed','expired'),true)): ?>
<p role="status">This order is closed and its stock reservation has been released. Start a new checkout from an available listing to try again.</p>
<p><?php foreach($order['items'] as $item): ?><a href="/product?id=<?= (int)$item['product_id'] ?>"><?= View::escape($item['title_snapshot']) ?></a> <?php endforeach; ?></p>
<?php elseif($buyer&&$order['purchase_type']==='auction'&&$order['status']==='expired'): ?>
<p role="status">The auction payment deadline has passed. This order is closed; the seller can create a new listing if they choose to relist.</p>
<?php endif; ?>
<div class="table-scroll"><table><thead><tr><th>Item snapshot</th><th>Quantity</th><th>Unit price EGP</th><th>Total EGP</th></tr></thead><tbody>
<?php foreach($order['items'] as $item): ?><tr><td><?= View::escape($item['title_snapshot']) ?></td><td><?= (int)$item['quantity'] ?></td><td><?= View::escape($item['unit_price']) ?></td><td><?= View::escape($item['line_total']) ?></td></tr><?php endforeach; ?></tbody></table></div>
<dl class="stat-grid"><div><dt>Subtotal</dt><dd>EGP <?= View::escape($order['subtotal']) ?></dd></div><div><dt>Delivery</dt><dd>EGP <?= View::escape($order['delivery_fee']) ?></dd></div><div><dt>Total</dt><dd>EGP <?= View::escape($order['total']) ?><?= !(int)$order['address_confirmed']?' + delivery fee to be confirmed':'' ?></dd></div></dl>
<?php if($order['status']==='pending_payment'): ?><p>Payment deadline: <time data-local-time datetime="<?= View::escape(str_replace(' ','T',$order['payment_deadline_at']).'Z') ?>"><?= View::escape($order['payment_deadline_at']) ?> UTC</time>. The deadline cannot be extended.</p><?php endif; ?>
<?php if((int)$order['address_confirmed']): ?><h2>Delivery snapshot</h2><p><?= View::escape($order['recipient_name']) ?><br><?= View::escape($order['phone']) ?><br><?= nl2br(View::escape($order['address_snapshot']),false) ?><br><?= View::escape($order['region_name']) ?>, Egypt</p><?php endif; ?>
<?php if($paymentsAvailable&&$buyer&&$order['purchase_type']==='auction'&&$order['status']==='pending_payment'): ?>
<h2>Confirm auction delivery</h2><form method="post" action="/order/address" class="portal-form" data-delivery-quote="true" data-unit-price="<?= View::escape($order['subtotal']) ?>"><?= $csrf ?><?= $this->partial('marketplace/address-fields',array('profile'=>$profile,'regions'=>$regions)) ?><?= $this->partial('marketplace/delivery-quote',array('subtotal'=>$order['subtotal'])) ?><button class="button button-primary" <?= !$regions?'disabled':'' ?>>Confirm address and delivery fee</button></form><?php endif; ?>
<?php if($paymentsAvailable&&$order['can_pay']&&$order['status']==='pending_payment'&&(int)$order['address_confirmed']): ?>
<h2>Simulated payment</h2><p>This academic simulation moves no real money. Do not enter card or bank information.</p>
<?php $issued=null; foreach($order['attempts'] as $attempt){if($attempt['status']==='issued'){$issued=$attempt;break;}} ?>
<?php if($issued!==null): ?><form method="post" action="/order/pay" class="portal-form"><?= $csrf ?><input type="hidden" name="key" value="<?= View::escape($issued['idempotency_key']) ?>"><label>Simulation outcome<select name="outcome"><option value="success">Successful payment</option><option value="failure">Failed payment</option></select></label><button class="button button-primary">Run simulated payment</button></form>
<?php else: ?><form method="post" action="/order/attempt"><?= $csrf ?><button class="button button-primary">Create a new payment attempt</button></form><?php endif; ?><?php endif; ?>
<?php if($order['attempts']): ?><h2>Payment attempts</h2><ul><?php foreach($order['attempts'] as $attempt): ?><li>Attempt #<?= (int)$attempt['id'] ?>: <?= View::escape($attempt['status']) ?> &middot; EGP <?= View::escape($attempt['amount']) ?></li><?php endforeach; ?></ul><?php endif; ?>
<?php if($order['shipment']!==null): ?><h2>Shipment</h2><p><?= View::escape($order['shipment']['carrier']) ?> &middot; Tracking reference: <?= View::escape($order['shipment']['tracking_number']) ?></p><?php endif; ?>
<?php if($seller&&in_array('seller',$authUser['roles'],true)&&in_array($order['status'],array('paid','shipped'),true)): ?>
<h2>Seller fulfillment</h2><form method="post" action="/order/ship" class="portal-form"><?= $csrf ?><label>Carrier<input name="carrier" minlength="2" maxlength="100" required value="<?= View::escape($oldVal('ship','carrier',$order['shipment']['carrier']??'')) ?>"></label><label>Tracking reference<input name="tracking_number" minlength="2" maxlength="160" required value="<?= View::escape($oldVal('ship','tracking_number',$order['shipment']['tracking_number']??'')) ?>"></label><button class="button button-primary">Save shipment</button></form><?php endif; ?>
<?php if($buyer&&$order['status']==='shipped'): ?><form method="post" action="/order/complete"><?= $csrf ?><p>Confirm only once the parcel has arrived.</p><button class="button button-primary">Confirm delivery</button></form><?php endif; ?>
<?php if(!empty($order['can_review'])): ?>
<section id="review" aria-labelledby="review-title">
<h2 id="review-title">Review your purchase</h2>
<p>How were the items and your experience with this seller? You can leave one review for this completed order. Published reviews appear on the seller's profile.</p>
<?php $oldRating=$oldVal('review','rating','5'); ?><form method="post" action="/order/review" class="portal-form"><?= $csrf ?><label>Rating<select name="rating" required><?php for($n=5;$n>=1;$n--): ?><option value="<?= $n ?>"<?= $oldRating===(string)$n?' selected':'' ?>><?= $n ?> / 5</option><?php endfor; ?></select></label><label>Your experience<textarea name="body" required minlength="5" maxlength="2000" placeholder="Tell other buyers about the items and your experience with the seller."><?= View::escape($oldVal('review','body')) ?></textarea></label><button class="button button-primary">Publish review</button></form>
</section>
<?php elseif($buyer&&$order['review']!==null): ?>
<section id="review" aria-labelledby="review-title">
<h2 id="review-title">Your review</h2>
<p class="notice" role="status">Your review has been recorded. Each completed order allows one review.</p>
<p><strong><?= (int)$order['review']['rating'] ?> / 5</strong></p>
<p class="product-description"><?= nl2br(View::escape($order['review']['body']),false) ?></p>
<?php if($order['review']['status']==='hidden'): ?><p class="field-hint">This review is currently hidden from public pages by moderation.</p><?php endif; ?>
</section>
<?php elseif($buyer): ?><p class="field-hint">Reviews become available after delivery is confirmed and this order is completed.</p>
<?php elseif($order['review']!==null): ?><p>A review has been recorded for this order.</p><?php endif; ?>
<?php if($order['case']!==null): ?><p><a href="/dispute?id=<?= (int)$order['case']['id'] ?>">Open order case</a></p>
<?php elseif(($buyer||$seller)&&in_array($order['status'],array('paid','shipped','completed'),true)): ?>
<?php $oldKind=$oldVal('case_open','kind','dispute'); ?><h2>Need help with this order?</h2><form method="post" action="/dispute/open" class="portal-form"><?= $csrf ?><label>Case type<select name="kind"><option value="dispute"<?= $oldKind==='dispute'?' selected':'' ?>>Dispute</option><?php if($buyer): ?><option value="return"<?= $oldKind==='return'?' selected':'' ?>>Return request</option><?php endif; ?></select></label><label>Subject<input name="subject" required minlength="5" maxlength="160" value="<?= View::escape($oldVal('case_open','subject')) ?>"></label><label>Describe the issue<textarea name="body" required minlength="10" maxlength="5000"><?= View::escape($oldVal('case_open','body')) ?></textarea></label><button class="button button-secondary">Open case</button></form><?php endif; ?>
</section>
