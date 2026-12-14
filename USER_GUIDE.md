# BidSquare user guide

BidSquare is an academic marketplace using Egyptian pounds (EGP). Payments are explicitly simulated and no real card, bank, or payment-provider credentials are collected. Persisted times use UTC; supported browsers show marked dates and deadlines in the viewer's local timezone. Auction setup explicitly takes UTC timestamps in `YYYY-MM-DD HH:MM:SS` format.

## Before using the application

An operator must finish the approved database setup in `INSTALLATION.md` and verify migrations 001 through 008. The existing local schema comparison does not authorize rerunning migrations. Source implementation is not evidence of a working installation. Upload changes in a deployment remain disabled until its runtime identity and private storage permissions are verified and approved. No delivery rates are activated by default; checkout requires an administrator-configured, approved Egyptian fee schedule.

## Visitors and accounts

- Browse `/products`, search by keywords, and filter by category, condition, purchase mode, and EGP price. Listing pages show available stock after reservations.
- Open `/help` from the footer for buying, bidding, seller access, reviews, cases and account-recovery guidance.
- Open a seller's profile from a product to see their public name, listings, and eligible buyer reviews. Personal delivery information is private.
- Register through `/register`. Registration grants the buyer role only. Use `/login` to sign in and `/account` to sign out.
- Open `/dashboard` for the tools permitted by your persisted roles. Save your display name, phone, default delivery region, and address at `/account/profile`.
- The web password-reset page explains that delivery is unavailable. In local development, an operator may use the interactive CLI procedure in `INSTALLATION.md`. Production reset delivery awaits an approved provider. An issued link requires JavaScript; password-validation errors retain its token in the same page for a retry. Reopen the original link after reloading or after the page session expires.

## Fixed-price purchases

1. Open an available fixed-price item and select **Buy this item**.
2. Enter quantity, recipient, phone, Egyptian delivery region, and full address. The server checks stock, ownership, account eligibility, and category status, and derives all EGP totals.
3. Submit checkout to reserve stock for 15 minutes. The order page shows the authoritative total, address snapshot, and original deadline.
4. Select a successful or failed simulation outcome and submit the payment attempt. This does not move real money.
5. Successful payment consumes reserved stock. Failed payment closes this fixed order and releases its stock immediately; start a new checkout to retry. Expired reservations are released by the worker or safe lazy processing.

Each order has one buyer and one seller. Buy directly from one listing or use the basket for up to twenty distinct fixed-price lines from the same seller. Orders cannot combine sellers. Replaying a payment key returns the original result and cannot purchase the same reservation twice.

## Auctions

1. Open an auction and inspect its UTC/local start and end, current bid, and accepted bid history.
2. Sign in as a buyer or seller. You cannot bid on your own listing.
3. Enter an EGP bid at least equal to the persisted current price plus the positive minimum increment. The server controls timing and serializes bids; the countdown is informational.
4. The former leader receives an outbid notification. After the auction ends, the shared worker/lazy finalizer records the highest accepted bidder and creates one winner order.
5. Winners open `/orders`, confirm an available Egyptian delivery region/address and its server-calculated fee, and use simulated payment. The deadline is exactly 24 hours after the auction ended, even if processing or delivery confirmation happened later.
6. Failed auction payment attempts can be retried with a new issued key until the original deadline. Unpaid orders expire; the old listing is archived. Relisting requires the seller to create a new listing and auction manually.

No-bid auctions become unsold. Bid history is retained, and participants can inspect their historical auctions. Public catalog views show currently eligible listings only.

## Seller workflow

- Registration does not grant seller privileges. An administrator must grant the seller role; changed roles invalidate old sessions, so sign in again.
- Use **Your listings** and **Create listing** from the dashboard. Save a fixed-price draft with EGP price and stock, or an auction draft with one unit and no fixed price.
- For an auction draft, set future UTC start/end times, starting EGP price, and positive increment before submitting it for moderation.
- Submit the draft for review. Administrators approve or reject with a reason. Editing an approved listing returns it to moderation.
- Auction content, images, and terms are locked after the start or first bid. Historical listings and financial records are retained. Eligible scheduled auctions can be cancelled by archiving before they start.
- Uploads, once separately enabled after permission verification, accept one JPG/PNG/WebP per request: at most five images per product, 5,000,000 bytes each and at most 4000 by 4000 pixels. Names and MIME values supplied by the browser are not trusted.
- Open paid sales under **Orders**. Save carrier and tracking reference to create the order's sole shipment; updating it changes the existing shipment.
- Buyers confirm delivery after receipt. Seller dashboards show order totals by status and the seller profile shows visible verified-order reviews.

## Reviews, saved items, and notifications

- Use **Add to watchlist** on a listing. Remove saved items from `/watchlist`; unavailable listings remain labeled as unavailable.
- Save named keyword/mode/price searches under **Watchlist and searches**. Search criteria are applied to the normal catalog; saved searches do not imply automated email alerts.
- Read the latest notifications at `/notifications`. Dashboard unread counts refresh while that page is open. Marking a notification read affects only your account. When maintenance is enabled, watchers and bidders receive one ending-soon alert per eligible auction in its final hour; watching and bidding on the same auction does not create two alerts.
- Open **Orders → Write a review** after confirming delivery to publish one rating from 1 to 5 and a written review for a completed purchase. Reviews cover the items and the seller's service for that order; they appear on the seller's profile, rather than as separate per-product ratings. Submitted reviews are shown on the order instead of a second form. Ineligible or duplicate reviews are rejected. Administrators can hide or restore review visibility with an audit record.

## Disputes and returns

1. From a paid, shipped, or completed order, open a dispute; buyers may also request a return. The initial version permits one case per order.
2. Describe the issue and use the case conversation for follow-up. Both order participants can see the case and respond while it is open or under review.
3. Support staff see unassigned cases and cases assigned to them. Staff claim a case before deciding it; administrators have oversight. Staff cannot assign or decide their own order cases.
4. Permitted transitions are `open -> under_review`, `open -> rejected`, and `under_review -> resolved/rejected`. Closed cases cannot be reopened or receive new messages in this version.
5. Each opening and transition records an actor, note, status history, and audit event. Resolution records a decision; it does not initiate real payments or refunds.

## Administrator workflow

- Bootstrap the first administrator through the guarded interactive CLI process; no administrator credentials are seeded.
- Manage roles, suspend/deactivate/reactivate users, and inspect audit records under **Administration**. Accounts with financial history are retained rather than deleted. The final active administrator is protected.
- Suspending/deactivating an account invalidates sessions, hides active listings, and cancels scheduled/active seller auctions with bidder notifications. Reactivation does not silently restore old listings or reopen auctions. Existing orders remain for staff handling.
- Review submitted listings and rejection notes, manage categories, configure approved Egyptian delivery regions/EGP fees, and inspect auctions, payment attempts, cases, and sales totals. The listing-review queue includes submitted photos, attributes, delivery choices, and auction terms. Administrators can open submitted photos privately in a new tab while the listing awaits review.
- Only activate delivery fees from an approved schedule. Later fee changes do not rewrite existing order snapshots.

## Operator responsibilities and limits

Run the bounded CLI worker every minute on the approved host and observe its results. Local database, concurrency, HTTP/security, browser and worker verification is recorded in `TESTING.md`; this does not verify a different host. The current local Windows task is disabled after a database connection failure, so it does not provide automatic maintenance. The local database already contains 27 active trial governorate delivery fees; public operation needs approved real pricing. The owner selected public deployment and has not purchased hosting/domain yet; see `PUBLIC_LAUNCH.md`. The repository does not automatically configure services, permissions, DNS, tasks, real payments or an email provider.
