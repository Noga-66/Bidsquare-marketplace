# BidSquare System Architecture

**Status (2026-12-13):** source covers the marketplace and local test execution. Service, concurrency, HTTP/security, browser and actual maintenance CLI results are recorded in `TESTING.md`; migrations 001-008 match the existing local schema without rerunning them. Public deployment is selected, but no domain/host exists yet. Host runtime/HTTPS/upload permissions/scheduling still require verification on that target.

Commerce HTTP handling is in `MarketplaceController`; services own eligibility, pricing, states, transactions, and notifications. `MarketplaceRepository` supplies prepared persistence helpers. Templates escape output and render native browser forms; JavaScript localizes marked timestamps and polls a private notification feed. Role middleware, CSRF middleware, and persisted account checks protect mutations.

Seller membership is checked at public discovery/image and commerce boundaries. Revoking it invalidates prior sessions, suspends approved/pending listings and cancels scheduled/active auctions with bidder notifications and audits, preserving financial rows. Membership checks inside transactions read current locked `user_roles` rows after user locks, rather than an older repeatable-read snapshot; immutable role-name resolution avoids locking the shared administrator mutex. Auction term/edit checks refresh database UTC after relevant row/category lock waits. The latest review results and execution limits are at the top of `TESTING.md`.

`OrderService` serializes payment/expiry using the order lock, reservation rows, then product rows in ID order. `TransactionalService` retries rolled-back deadlock/lock-timeout transactions at most three times. Auction bids/finalization serialize through the auction lock. All state/notification/audit writes occur before commit; no payment network calls are performed. Independent-process concurrency checks passed against the local MariaDB baseline; they must be repeated on the chosen host runtime.

The mandatory order `payment_deadline_at` represents both fixed reservation expiry and auction winner expiry. Winner orders start with an unconfirmed address and cannot be paid until approved delivery data is selected. This never extends the original deadline. Order snapshots preserve prior product/address/fee values.

`DashboardService` scopes administration; `CommunityService` handles profiles, saved products/searches, reviews, and private notifications; `DisputeService` enforces participant/assigned-support access, transitions, and history. Support cannot manage platform configuration, users, categories, or listings. A support order view requires an accessible linked case unless the viewer is an order participant.

`bin/maintenance.php` shares lifecycle services with bounded lazy paths. Its three stages and replay passed on guarded local fixtures. Scheduling is separate: the existing local Windows task is disabled, and a future public host needs its own observed schedule. `bin/schema-status.php` is read-only and never migrates. Upload mutations default to disabled until separately approved runtime identity/permission verification sets the private flag; local approvals do not transfer to a host.

## Request flow

```mermaid
flowchart LR
  Browser --> Apache
  Apache --> PublicIndex[public/index.php]
  PublicIndex --> Router
  Router --> Middleware[Session / CSRF / Auth / Role / Ownership]
  Middleware --> Controller
  Controller --> Service[Domain services]
  Service --> Repository[PDO repositories]
  Repository --> DB[(MariaDB InnoDB)]
  Controller --> View[Escaped PHP views]
  View --> Browser
  CLI[PHP CLI auction worker] --> Service
```

## Boundaries

- **Public entry point:** `public/index.php` loads configuration/bootstrap and dispatches only explicitly registered routes. Apache rewrites unknown paths to this front controller; deny direct access to source, config, database scripts, logs, and private uploads.
- **Controllers:** Translate HTTP input to service calls and choose redirects/views/JSON responses. Do not place bid, inventory, or permission business rules in controllers.
- **Middleware:** Start hardened sessions; enforce CSRF on state-changing requests; require login/role; perform resource ownership checks through trusted persisted IDs.
- **Services:** Own transaction boundaries and business rules for accounts, password reset, listings, auctions, checkout, payments, delivery fees, shipping, notifications, reviews, disputes, and moderation.
- **Repositories/models:** Encapsulate PDO prepared statements, row locks, and data mapping. Never build SQL from raw request values.
- **Views/components:** Server-render responsive HTML and escape untrusted content at output. Reuse layouts, navigation, alerts, forms, product cards, and dashboard shells.
- **CLI worker:** `bin/maintenance.php` is the implemented single entry point for bounded auction finalization, unpaid-order expiry and ending-soon notifications. It shares idempotent services and row locks with lazy request paths. Database advisory locking prevents overlapping worker runs; `bin/maintenance-runner.ps1` wraps it for Windows. There are no separate `finalize-auctions.php` or `expire-orders.php` entry points.
- **Password reset:** A reset service generates at least 32 cryptographically secure random bytes, stores only a SHA-256 token hash, and enforces single use and 30-minute expiry. The web application does not deliver or persist active reset tokens while storage ACLs are unverified. Local development uses an interactive CLI-only terminal delivery; tokens are never written to files or logs. Production responses and logs never contain reset tokens; production delivery remains disabled until an approved provider exists.
- **Assets/storage:** CSS and vanilla JS live under `public/assets`. Private uploads/logs live under `storage`, outside web root; expose images only through safe controller routes or move only validated raster files into a non-executable public media directory.
- **Request body bounds:** Read raw input in chunks up to the configured `MAX_REQUEST_BODY_BYTES` limit (default 1 MiB), reject an over-limit declared Content-Length before reading, and still enforce the limit while streaming when the header is absent or false. Respond with a generic 413 and include the same request ID in the header and body when available.

## Security and consistency boundaries

- Sessions use strict mode, cookie-only IDs, HttpOnly, SameSite, and Secure when HTTPS is active. Regenerate the session ID at authentication/privilege changes.
- Passwords use PHP's password hashing APIs. Secrets come from local environment/config outside the public tree; checked-in config contains safe defaults only.
- Every mutation validates input, CSRF token, role and record ownership on the server. Templates escape output. Uploads use MIME/content checks, size limits, random filenames, and executable-file denial.
- Bid flow: transaction → lock auction row → refresh server time and persisted leader → validate owner/status/time/minimum increment → insert bid → update leader/price → add outbid notification → commit. Use consistent lock order.
- Bid acceptance order is the successful insert sequence (`bids.id`), since every writer must lock the auction before inserting. Bid history is ordered by ID ascending; current winner is the greatest accepted amount, then greatest ID as deterministic tie-breaker. Strict minimum-increment validation means valid bids should not tie. Failed/concurrent attempts never enter history.
- **Currency:** The marketplace is EGP-only. Store amounts as `DECIMAL(12,2)` and do not accept or persist client-selected currency codes or perform conversion. Format values with EGP labels at the UI boundary.
- **Fixed checkout reservation:** In one transaction, lock product rows in stable ID order, validate approval/status and `stock_on_hand - reserved_quantity`, create order/item snapshots with `payment_deadline_at` 15 minutes from checkout start, copy it to each reservation expiry, increment reserved counters, and issue the simulation payment attempt. Do not decrement stock-on-hand until payment succeeds.
- **Payment success/failure:** Lock order, reservation rows, then products in stable order. Success before expiry commits each reservation, decrementing both `reserved_quantity` and `stock_on_hand` and confirming the order. Simulated failure immediately releases all active reservations, decrements reserved counters, and closes the order. A timeout releases reservations and expires the order. Conditional status transitions and locks ensure expiry cannot release stock twice or race a successful payment into consuming released stock.
- **Payment idempotency:** Require a server-issued key for each payment attempt and enforce `UNIQUE(order_id,idempotency_key)`. Under the order lock, replay returns the persisted attempt/result without a second state change; a deliberate retry uses a new key. Amount and order state are recomputed server-side.
- **Auction winner checkout:** Finalization locks the auction, selects the latest accepted leader, and creates one unique pending-payment order with a fixed `payment_deadline_at` 24 hours after auction end. Failed simulated payment attempts may be retried before this deadline and never extend it. The product is unavailable during the payment window. Payment marks the order paid and listing sold. If still unpaid at the deadline, expire the order and archive the old listing; the seller must manually create a fresh listing/auction. Keep the original auction/order immutable for history.
- **Finalization:** Transaction → lock auction → return if already finalized/not expired → choose latest accepted leader → mark no-bid auctions unsold or create the unique winner order → enqueue notifications → commit. Never reopen an ended auction automatically.
- **Shipping:** Enforce one shipment per order in the initial version with a unique `shipments.order_id` constraint. Order creation and payment do not create duplicate shipment rows; seller fulfillment creates or updates the sole shipment.
- **Delivery fee:** Resolve an active Egyptian delivery region and fee from the database on the server. Recompute line subtotal, fee, and total under checkout; ignore client-submitted totals. Store region name, delivery fee, and complete address snapshot in the order.
- **Order item integrity:** `CHECK` constraints require fixed items to have a product and no auction, and auction items to have both references. Composite foreign keys prove `(auction_id,product_id)` is the auction's actual listing and `(order_id,auction_id)` matches the auction attached to the winner order. Unique `(order_id,product_id)` and one reservation per order/product prevent duplicate stock reservation lines.
- **Disputes/audit:** Use only `open`, `under_review`, `resolved`, and `rejected`. In the same transaction as a permitted support/admin status update, append a status-history row with old/new values, actor, timestamp, and note, plus an audit event. Opening, assignment changes, messages, and resolution actions retain actor attribution. Financial and audit rows are append-only.
- **Account lifecycle:** Never delete users with financial history. Suspend/deactivate the account and recheck buyer and seller status in every bid, purchase, sale, listing-creation service, and public sale query, including requests with an existing session. On suspension, hide active fixed listings and cancel scheduled/active auctions while preserving bids and notifying bidders. Preserve existing orders for staff-supported handling and historical access.
- **Product uploads:** Accept only JPG, PNG, and WebP with inspected server-side MIME/content; max five images per product, 5,000,000 bytes (5 MB) each, dimensions no larger than 4000 × 4000. Lock the product when enforcing the image count. Generate random filenames and never derive paths from the original filename.
- Notifications are database records written in the same transaction as triggering state changes where possible. Polling endpoint returns only the authenticated user's data.
- **Amounts and database invariants:** Use InnoDB checks for nonnegative EGP amounts/stock, `reserved_quantity <= stock_on_hand`, positive quantities/increments, valid auction date order, item purchase-type/reference pairing, unique reservation per order/product, unique payment idempotency key per order, unique auction order, and unique shipment per order. Timed expiry and cross-row counter consistency are enforced inside locked transactions and reconciled by the expiry worker; a SQL CHECK alone cannot enforce elapsed-time rules.

## Error handling and observability

Return user-safe validation and authorization messages without exposing SQL, stack traces, paths, credentials, or tokens. Log unexpected failures to a nonpublic dated log with a request correlation ID and scrubbed context. Retain logs for `LOG_RETENTION_DAYS` (default 30), running cleanup at most once per day and only against matching log files directly inside `storage/logs`. Use a generic public error page and keep PHP error display disabled for web requests.

## Phase 3 authentication implementation

- `SessionMiddleware` starts database-backed sessions only for authentication, account, and protected route scopes. `DatabaseSessionHandler` persists payloads in `auth_sessions`, stores only a SHA-256 digest of each 256-bit session ID, and uses a MariaDB advisory lock for concurrent requests. This avoids filesystem session storage while storage ACL remediation is pending.
- `CsrfMiddleware` checks every non-safe HTTP method, including registration, login, logout, and password reset. Forms use a session token; stateful non-form clients can send `X-CSRF-Token`.
- `AuthenticationMiddleware` loads account status, roles, and `auth_version` from the database. Reset increments `auth_version`, invalidating existing sessions. Suspended/deactivated users cannot use protected routes; role middleware denies access by default.
- `LoginRateLimiter` stores HMAC-SHA-256 digests of normalized email and IP bucket identifiers, keyed by `APP_KEY`, and atomically locks the IP bucket before creating/locking an email bucket. Active blocks are not extended by blocked requests; expired blocks reset counters on the first retry. Stale buckets are removed in bounded batches under a MariaDB advisory cleanup lock, and repetitive blocked-login audits are throttled per IP. Password reset requests use separate scopes.
- Local reset links contain 32 random bytes, are stored only as SHA-256 digests, expire after 30 minutes, and are consumed transactionally. The browser forgot-password endpoint has no delivery adapter; `bin/request-password-reset.php` requires local environment and an interactive terminal and displays a link without writing it. Production creates no token.
- Registration grants only buyer. Privileged role grants/revocations require a persisted active administrator actor, update the target `auth_version` atomically, and are audited. The first administrator can be provisioned only through the interactive CLI command and only when no administrator exists. The migration does not include hardcoded users or credentials.
- The migrations use a `schema_migrations` ledger, plain `CREATE TABLE` statements that fail on preexisting objects, and record their versions last. MariaDB DDL implicitly commits; follow `database/migrations/README.md` preflight and partial-recovery instructions. The existing local database already has the verified schema; never rerun migrations there.

## Phase 4 catalog implementation status

- Source routes and services cover public catalog search/filter/pagination, seller-owned listing drafts and edits, moderation submission/review, soft archiving, category administration, and public/private product-image delivery. Migration 002 is present in the verified local schema along with migrations 001 and 003-008.
- Category hierarchy mutations lock existing category rows in ID order to serialize parent changes. Deactivation requires active descendants to be deactivated first; public categories are filtered against inactive ancestors.
- Upload checks inspect server-side MIME and image dimensions, generate random storage names, enforce byte/dimension/image-count limits, and use private `storage/uploads/products`. The local Apache identity is now known, but its storage permission gate and actual hosted seller-upload verification remain open.
- The local test database currently has 27 active trial governorate fees (EGP80-140). Checkout uses those persisted fees and snapshots them. They are test data, not verified carrier tariffs; public operations need owner-approved pricing.
- Dependency-free cases are supplemented by actual service, HTTP and concurrent MariaDB suites in `TESTING.md`. File persistence and Apache/host behavior require their separate storage and deployment checks.
