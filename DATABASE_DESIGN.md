# BidSquare database design

The canonical schema is the ordered SQL in `database/migrations/001...005`. Source is implemented; no migration or schema verification was executed by the latest work. Obtain separate database approval and follow `database/migrations/README.md` before any SQL. MariaDB DDL is non-atomic: never rerun after partial application or silently adopt existing tables.

## Conventions

- InnoDB, restrictive financial/history foreign keys, `utf8mb4`, explicit binary/ASCII comparison for tokens and state identifiers, UTC `DATETIME` values.
- Egyptian pounds only, persisted as `DECIMAL(12,2)`. Commerce calculations use exact integer piastres in 64-bit PHP. No currency selection/conversion or real payment credentials.
- Server validation and prepared statements complement SQL CHECK, UNIQUE, FK, and composite FK constraints. Row locks/transactions enforce time and cross-row inventory rules that row-local CHECKs cannot express.
- The migration ledger records successful completion last. A ledger row is not a substitute for comparing full table definitions, indexes, checks, foreign keys, and seeds.
- `products` permits zero stock after migration 004 while requiring nonnegative stock and `reserved_quantity <= stock_on_hand`. Auction products retain one unit and zero fixed-price reservation quantity.

## Relationships

```mermaid
erDiagram
  USERS ||--o{ USER_ROLES : holds
  ROLES ||--o{ USER_ROLES : grants
  USERS ||--o| USER_PROFILES : saves
  DELIVERY_REGIONS o|--o{ USER_PROFILES : defaults
  USERS ||--o{ PRODUCTS : owns
  CATEGORIES o|--o{ CATEGORIES : parents
  CATEGORIES ||--o{ PRODUCTS : classifies
  PRODUCTS ||--o{ PRODUCT_IMAGES : illustrates
  PRODUCTS ||--o| AUCTIONS : terms
  AUCTIONS ||--o{ BIDS : accepts
  USERS ||--o{ BIDS : places
  USERS ||--o{ ORDERS : buys_or_sells
  AUCTIONS o|--o| ORDERS : wins
  ORDERS ||--|{ ORDER_ITEMS : snapshots
  PRODUCTS ||--o{ ORDER_ITEMS : source
  ORDER_ITEMS ||--o| STOCK_RESERVATIONS : reserves
  ORDERS ||--o{ PAYMENT_ATTEMPTS : simulates
  ORDERS ||--o| SHIPMENTS : fulfills
  ORDERS ||--o| REVIEWS : qualifies
  ORDERS ||--o| DISPUTES : concerns
  DISPUTES ||--o{ DISPUTE_MESSAGES : contains
  DISPUTES ||--|{ DISPUTE_STATUS_HISTORY : records
  USERS ||--o{ NOTIFICATIONS : receives
  USERS ||--o{ WATCHLIST : saves
  PRODUCTS ||--o{ WATCHLIST : watched
  USERS ||--o{ SAVED_SEARCHES : saves
  USERS o|--o{ AUDIT_LOGS : acts
```

## Tables

| Table | Implemented keys, fields, and purpose |
| --- | --- |
| `schema_migrations` | Unique migration ID and applied UTC timestamp; inserted last after that migration's operations succeed. |
| `users` | Unique normalized email, password hash, status `active/suspended/deactivated`, `auth_version`, login/create/update timestamps. No destructive account deletion. |
| `roles`, `user_roles` | Four seeded role names: buyer, seller, support, admin. Composite membership PK. Registration grants only buyer; audited changes bump target `auth_version`. |
| `password_reset_tokens` | Unique SHA-256 token hash in `BINARY(32)`, user FK, expiry/use/create timestamps. Secure random 32-byte tokens, 30-minute expiry, single use. No active token files/logs. |
| `auth_sessions` | SHA-256 session ID digest PK, session payload, expiry/update timestamps. Per-session advisory locks. Raw session IDs are not persisted. |
| `auth_rate_limits` | Scope and APP_KEY HMAC bucket digest PK, attempts and block/window/update timestamps; bounded cleanup and blocked-audit throttling. |
| `audit_logs` | Actor, action, entity type/ID, JSON metadata, timestamp. Append-only service history without secrets. |
| `categories` | Unique slug, nullable parent, name/description, order, active flag, timestamps. Hierarchy mutation serializes existing rows; active ancestry is checked in public/purchase/bid paths. |
| `products` | Seller/category FKs, immutable purchase mode, title/description/condition, moderation status, nullable fixed EGP price, on-hand/reserved counters and moderation actor/note/timestamps. Stock constraints updated by migration 004. |
| `product_images` | Product FK, unique random stored name, position 1-5 unique per product, inspected MIME/byte size/dimensions. Bytes live in private, non-executable storage behind an explicit approval gate. |
| `auctions` | Unique product FK; unique `(id,product_id)` reference key; UTC start/end, starting/current EGP prices, positive minimum increment, status, winner, finalization timestamps. End must follow start. |
| `bids` | Auction/user FKs, positive EGP amount, UTC timestamp. Accepted insert ID is the deterministic sequence; leader index supports amount descending then ID descending. Rejected attempts are not inserted. |
| `notifications` | Recipient FK, event type and JSON payload, read/create timestamps. Indexed private feed, recipient-scoped read updates. |
| `delivery_regions` | Unique Egyptian region name, nonnegative EGP fee, active flag, update timestamp. No active fees are seeded or invented. |
| `user_profiles` | User PK/FK, public display name, private phone/address and optional default delivery-region FK. One reusable address per account. Existing orders are unaffected by profile edits. |
| `orders` | Buyer/seller FKs, purchase mode, unique nullable auction FK, status, EGP subtotal/delivery fee/total, region/name/phone/address snapshots, address-confirmed flag, mandatory payment deadline, paid/completed/create/update timestamps. Unique `(id,auction_id)`, `(id,purchase_type)`, `(id,buyer_id,seller_id)` composite reference keys. Parties differ and total equals subtotal plus fee. |
| `order_items` | Order/product FKs, optional auction FK, purchase mode, immutable title/unit-price/quantity/line-total snapshots. Unique `(order_id,product_id)`. Composite FKs prove order/type, auction/product, and order/auction pairings. Positive quantity and exact line-total checks; auction quantity is one. |
| `stock_reservations` | Unique order/product pair referencing its order item, positive quantity, fixed-only purchase type tied to order/type by FK, status `active/consumed/released`, expiry/update timestamps. Service maintains equality with its fixed item quantity and product counters. |
| `payment_attempts` | Order FK, unique `(order_id,idempotency_key)`, exact EGP amount, status `issued/succeeded/failed/expired`, create/completion timestamps. Keys are server-generated random hex values; no provider/card/bank fields. |
| `shipments` | Unique order FK, carrier, tracking reference, shipped/delivered/update timestamps. Database permits at most one shipment per order. |
| `watchlist` | Composite user/product PK and FKs, creation timestamp. Service limits each user's collection to 500. |
| `saved_searches` | User FK, unique name per user, JSON filter allowlist, timestamp. Service limits fifty named searches; no arbitrary saved redirect URLs. |
| `reviews` | Unique order FK, buyer/seller participant composite FK, rating 1-5, text, visible/hidden state, timestamp. Only the purchasing buyer of a completed order may insert one. |
| `disputes` | Unique order FK, opener, optional assigned staff, kind `dispute/return`, subject, status, timestamps. One initial-version case per order. |
| `dispute_messages` | Case/actor FKs, message body, timestamp, ordered case-conversation index. Attributed, permission-checked messages. |
| `dispute_status_history` | Case/actor FKs, nullable old status on opening, new status, mandatory note/timestamp. Append-only transition trail; opening and changes also write audit events transactionally. |

## State and transaction rules

### Fixed-price orders

Checkout accepts one seller and at most twenty distinct product lines. It rechecks buyer/seller activity and category ancestry, locks product rows in ID order, validates available stock, resolves an active Egyptian delivery fee, computes exact EGP totals, and snapshots delivery/item details. It creates a pending order, one reservation per product, increments reserved counters, and issues a payment key in one transaction.

`orders.payment_deadline_at` and each reservation expiry equal checkout start plus 15 minutes. Payment and expiry serialize on the order lock, then reservation rows and product rows. Success before the deadline consumes reservations and decrements both stock and reserved counters. Failure releases them and closes the order as `payment_failed`; retry requires a new checkout. Expiry releases active reservations once and marks the order `expired`.

### Auctions and winner orders

Bids lock auction state before validating UTC timing, account status, ownership, and current price plus increment. History is `id ASC`; finalization selects highest amount then ID descending while holding the auction lock. No-bid/ineligible finalizations become unsold. The finalizer creates one unique winner order and notifications transactionally, without network work.

The winning order deadline is always original auction end plus 24 hours. It begins with `address_confirmed=0`, a zero provisional delivery fee, and no payable attempt. Buyer confirmation selects an approved active region, snapshots delivery/address data, recomputes total, and issues a key. Changing an unpaid auction delivery snapshot expires earlier issued keys; deadlines never move.

Failed auction attempts leave the order pending and permit a newly issued retry until the same deadline. Success marks the order paid and auction/listing sold. Timeout expires the order, ends the auction, and archives the listing. Manual relisting creates fresh listing/auction records and preserves all history.

Auctions use `scheduled/active/awaiting_payment/sold/ended/unsold/cancelled`. Listing content, images, and terms cannot be changed after auction start or accepted bids. Bid/finalization transactions use the same auction serialization point. Worker and bounded lazy paths call the same services. Database concurrency tests remain required.

### Payments, fulfillment, and reviews

A server-issued key binds an immutable quoted EGP amount to one order attempt. Under the order lock, replay returns its persisted result. Terminal attempts cannot consume/release stock twice. Payment states are `issued/succeeded/failed/expired`; order states are `pending_payment/paid/shipped/completed/payment_failed/expired`.

Only the owning active seller can create/update the paid order's sole shipment. A purchasing active buyer confirms receipt to complete a shipped order. Only that completed-order buyer may leave one review. Moderation changes review visibility and writes an audit event; it does not change financial history.

### Cases and account lifecycle

Order participants may open a case on paid/shipped/completed orders; only the buyer may request a return. Support sees available or assigned cases and linked orders; administrators have oversight. Staff cannot assign/decide their own order cases. Transitions are `open -> under_review/rejected` and `under_review -> resolved/rejected`. Closed cases cannot reopen or receive new messages. Every opening/transition records history and an audit event atomically; messages and assignment are audited. Decisions do not initiate real refunds.

Suspension/deactivation invalidates sessions, hides active listings, and cancels scheduled/active seller auctions while retaining accepted bids and notifying bidders. Financial/history rows and previous orders remain. Reactivation does not reopen auctions or silently restore listings. The final active administrator is protected.

## Operational decisions still required

- Separately approve the dedicated database, one-time migrations, schema comparisons, and test execution. Do not infer current server availability from installed binaries.
- Verify/approve runtime identity and private upload ACL remediation before enabling `UPLOAD_STORAGE_VERIFIED` or storing images.
- Supply an approved Egyptian delivery-region fee schedule; no real rates were supplied or activated.
- Obtain separate approval for any Windows scheduler, service, Apache, or hosts-file change. The maintenance worker source alone is not an installed schedule.
- Production reset delivery requires an approved provider. Real payment processing and financial refunds are not part of this academic simulation.