<?php use BidSquare\Views\View; ?>
<section class="page-shell container"><h1>Notifications</h1><p><a href="/dashboard">Dashboard</a></p><p>Your latest 100 notifications.</p>
<?php if(!$notifications): ?><p>No notifications yet.</p><?php endif; ?><ul class="portal-list">
<?php foreach($notifications as $notification): ?><?php $payload=json_decode($notification['payload'],true); ?>
<li><p><strong><?= View::escape(ucwords(str_replace('_',' ',$notification['type']))) ?></strong> &middot; <time data-local-time datetime="<?= View::escape(str_replace(' ','T',$notification['created_at']).'Z') ?>"><?= View::escape($notification['created_at']) ?> UTC</time></p>
<?php if(isset($payload['order_id'])): ?><a href="/order?id=<?= (int)$payload['order_id'] ?>">View order</a><?php endif; ?>
<?php if(isset($payload['dispute_id'])): ?><a href="/dispute?id=<?= (int)$payload['dispute_id'] ?>">View case</a><?php endif; ?>
<?php if(isset($payload['auction_id'])): ?><a href="/auction?id=<?= (int)$payload['auction_id'] ?>">View auction</a><?php endif; ?>
<?php if($notification['read_at']===null): ?><form method="post" action="/notifications/read"><input type="hidden" name="_csrf" value="<?= View::escape($csrfToken) ?>"><input type="hidden" name="id" value="<?= (int)$notification['id'] ?>"><button>Mark read</button></form><?php endif; ?></li><?php endforeach; ?></ul></section>
