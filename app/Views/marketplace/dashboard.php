<?php use BidSquare\Views\View; ?>
<section class="page-shell container"><p class="eyebrow">Your marketplace</p><h1>Dashboard</h1>
<nav class="portal-nav" aria-label="Account tools">
<a href="/account/profile">Profile and address</a><a href="/orders">Orders</a><a href="/notifications">Notifications <span data-unread-count></span></a><a href="/disputes">Cases and returns</a>
<?php if(array_intersect(array('buyer','seller'),$overview['roles'])): ?><a href="/watchlist">Watchlist and searches</a><?php endif; ?>
<?php if(in_array('seller',$overview['roles'],true)): ?><a href="/seller/products">Your listings</a><a href="/products/create">Create listing</a><a href="/seller-profile?id=<?= (int)$authUser['id'] ?>">Your seller profile and reviews</a><?php endif; ?>
<?php if(in_array('admin',$overview['roles'],true)): ?><a href="/admin/manage?section=users">Users</a><a href="/admin/manage?section=products">Manage products</a><a href="/admin/products">Moderation</a><a href="/admin/categories">Categories</a><a href="/admin/manage">Administration</a><?php endif; ?>
</nav>
<?php if(isset($overview['platform'])): ?><h2>Platform totals</h2><dl class="stat-grid"><?php foreach($overview['platform'] as $key=>$value): ?><div><dt><?= View::escape(ucwords(str_replace('_',' ',$key))) ?></dt><dd><?= $key==='paid_total'?'EGP ':'' ?><?= View::escape($value) ?></dd></div><?php endforeach; ?></dl><?php endif; ?>
<?php foreach(array('purchases'=>'Your purchases','sales'=>'Your sales','listings'=>'Your listings','cases'=>'Support queue') as $key=>$label): ?>
<?php if(isset($overview[$key])): ?><h2><?= View::escape($label) ?></h2><div class="stat-grid">
<?php foreach($overview[$key] as $row): ?><p><strong><?= View::escape(ucwords(str_replace('_',' ',$row['status']))) ?></strong><br><?= (int)$row['quantity'] ?><?= isset($row['total'])?' &middot; EGP '.View::escape($row['total']):'' ?></p><?php endforeach; ?>
<?php if(!$overview[$key]): ?><p>No activity yet.</p><?php endif; ?></div><?php endif; ?><?php endforeach; ?>
<?php if(isset($overview['bids'])): ?><h2>Your recent auctions</h2><div class="table-scroll"><table><thead><tr><th>Auction</th><th>Your highest bid</th><th>Current bid</th><th>Status</th></tr></thead><tbody>
<?php foreach($overview['bids'] as $bid): ?><tr><td><a href="/auction?id=<?= (int)$bid['id'] ?>"><?= View::escape($bid['title']) ?></a></td><td>EGP <?= View::escape($bid['your_bid']) ?></td><td>EGP <?= View::escape($bid['current_price']) ?></td><td><?= View::escape($bid['status']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<?php if(isset($overview['monthly'])): ?><h2>Paid sales by month (UTC)</h2><div class="table-scroll"><table><thead><tr><th>Month</th><th>Orders</th><th>Total EGP</th></tr></thead><tbody><?php foreach($overview['monthly'] as $row): ?><tr><td><?= View::escape($row['month']) ?></td><td><?= (int)$row['orders'] ?></td><td><?= View::escape($row['total']) ?></td></tr><?php endforeach; ?></tbody></table></div><?php endif; ?>
<p><a href="/account">Account and sign out</a></p></section>
