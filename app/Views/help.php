<section class="page-shell container" aria-labelledby="page-title">
    <nav class="breadcrumb" aria-label="Breadcrumb"><a href="/">Home</a> <span aria-hidden="true">/</span> <span>Help</span></nav>
    <p class="eyebrow">Using BidSquare</p>
    <h1 id="page-title">Help with buying and selling</h1>
    <p class="page-intro">Choose a topic below for the buying, auction and account workflows. <?= $paymentsAvailable ? 'BidSquare is an academic project: payments are simulated and no real money is collected.' : \BidSquare\Views\View::escape($paymentUnavailableMessage) ?></p>

    <ul class="portal-list">
        <li><details open>
            <summary><strong>Prices, delivery and payments</strong></summary>
            <p>All prices and delivery fees use Egyptian pounds (EGP). Checkout calculates delivery from your selected Egyptian region and shows the total before payment. Each checkout contains items from one seller.</p>
            <p>Online checkout uses delivery; pickup-only listings cannot be bought online. <?= $paymentsAvailable ? 'Payment buttons simulate success or failure. You do not need to enter card details.' : \BidSquare\Views\View::escape($paymentUnavailableMessage) ?></p>
        </details></li>
        <li><details>
            <summary><strong>Buying a fixed-price listing</strong></summary>
            <?php if ($paymentsAvailable): ?>
            <p>Open a listing and select <strong>Buy this item</strong>, or add it to your <a href="/cart">basket</a>. Sign in, check the quantity and delivery details, then submit checkout. This creates an order and reserves available stock for 15 minutes.</p>
            <p>Complete the simulated payment before the deadline shown on the order. A failed payment releases stock immediately and closes that order. If payment fails or the reservation expires, start a new checkout while stock is available.</p>
            <?php else: ?><p><?= \BidSquare\Views\View::escape($paymentUnavailableMessage) ?></p><?php endif; ?>
        </details></li>
        <li><details>
            <summary><strong>Bidding and paying for an auction win</strong></summary>
            <?php if ($paymentsAvailable): ?>
            <p>Open an auction, check its starting or current bid, minimum increase and end time, then sign in to place a bid. You cannot bid on your own listing. The auction page shows accepted bids and the countdown.</p>
            <p>If you win, open <a href="/orders">Orders</a>, confirm your delivery address and pay within 24 hours of the auction's end. Failed auction payments can be retried before that original deadline; retries do not extend it. An unpaid order expires, and the seller must create a new listing to offer the item again.</p>
            <?php else: ?><p><?= \BidSquare\Views\View::escape($paymentUnavailableMessage) ?> You can still browse auction details and existing bid history.</p><?php endif; ?>
        </details></li>
        <li><details>
            <summary><strong>Starting to sell</strong></summary>
            <p><a href="/register">Registration</a> creates a buyer account. Ask the site administrator to grant the seller role, then sign in again to use it. Your <a href="/dashboard">dashboard</a> shows the tools available to your account.</p>
            <p>Sellers create a listing, choose fixed price or auction, enter item details and submit it for review. Auction terms are set after saving the draft. Approved listings become available to buyers. Image changes are available only when enabled for this installation.</p>
        </details></li>
        <li><details>
            <summary><strong>Tracking an order and writing a review</strong></summary>
            <p>Open <a href="/orders">Orders</a> to view payment status and shipment details. After the seller marks the order shipped and your parcel arrives, select <strong>Confirm delivery</strong>.</p>
            <p>A completed purchase lets its buyer select <strong>Write a review</strong> on that order. Submit one rating and comment per order. Visible reviews appear on the seller's profile.</p>
        </details></li>
        <li><details>
            <summary><strong>Opening a dispute or return request</strong></summary>
            <p>Open the relevant order after payment to start a case. Buyers and sellers can open disputes; only the buyer can request a return. Each order has one case, so continue an existing case when one is already open.</p>
            <p>Use <a href="/disputes">Cases and returns</a> to read replies and follow its status. Open cases accept messages; staff record review and resolution decisions. A case decision does not trigger an automatic real payment or refund.</p>
        </details></li>
        <li><details>
            <summary><strong>Favourites and saved searches</strong></summary>
            <p>Sign in and use the heart on a listing to save it to <a href="/watchlist">Favourites</a>. On a filtered catalog page, use <strong>Save this search</strong> to keep its filters under a name. Open that saved search from Favourites to see matching listings again.</p>
        </details></li>
        <li><details id="account-recovery">
            <summary><strong>Password recovery and account access</strong></summary>
            <p>Automatic password-reset delivery is currently unavailable. Contact the administrator or operator who provided access to this installation for account-recovery help. Local development recovery requires the operator's interactive procedure; the website does not send reset links.</p>
            <p>If your roles change, sign in again. If your account is suspended, ask the site administrator about its status.</p>
        </details></li>
    </ul>

    <p><a class="button button-primary" href="/products">Browse listings</a></p>
</section>
