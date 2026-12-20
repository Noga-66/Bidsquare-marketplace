# BidSquare

BidSquare is an academic PHP 8.0+ and MySQL/MariaDB marketplace using vanilla JavaScript and Egyptian pounds (EGP). Source now covers catalog/moderation, auctions, fixed-price checkout and stock reservations, simulated payments, shipment tracking, role dashboards, watchlists, saved searches, seller reviews, in-app notifications, disputes/returns, and administrator audit/reporting tools. The local target is 64-bit PHP 8.0.30, MariaDB 10.4.32, and Apache through XAMPP.

**Current local verification (2026-12-20):** unit/template 80/80, service integration 43/43, concurrency 27/27, marketplace HTTP 116/116, security 47/47, auction alerts 36/36, reset HTTP 16/16, and HTTP boundaries 15/15. Read-only schema verification matched 28 tables and migrations 001–008; PHP lint passed 161 files and JavaScript syntax checks passed eight files. The managed runner could not refresh Chrome tests with the normal sandbox; historical browser results and their runner limits are documented in [TESTING.md](TESTING.md). No migration ran or original business row was changed. Enabled private uploads, Apache/deployment permissions, HTTPS, scheduling, and payments remain separate gates; this is not a production-readiness claim.

<img width="1787" height="956" alt="Screenshot 2026-12-20 202645" src="https://github.com/user-attachments/assets/6cb6f9cb-20f0-4b0d-abf5-fc3339cc8586" />


<img width="1787" height="955" alt="Screenshot 2026-12-20 202702" src="https://github.com/user-attachments/assets/1c960753-d6d4-4381-902f-2d13f9e4affc" />


<img width="1791" height="953" alt="Screenshot 2026-12-20 202726" src="https://github.com/user-attachments/assets/be02788b-73b7-4d1a-ba01-8a32222a63e8" />



## Local setup

Follow [INSTALLATION.md](INSTALLATION.md) for exact XAMPP configuration, environment setup, migration preflight, first-administrator provisioning, and local run commands. Keep `.env` private. Never expose `storage/` through Apache.

Listing cards use compact 4:3 photo previews (square in the homepage highlight sections), with auction information and bidding below the price and no forced blank auction row on fixed listings. Mixed catalog/favourites lists place fixed-price listings before auctions in the database query, before pagination. Cards crop the original photo to fill their frame; product and auction detail pages show the original fully at its natural proportions. Previously generated 640-by-800 demo WebP derivatives and the optional `size=card` image rendition are retained but are not used by listing cards. `bin/build-product-thumbnails.php` remains an optional local demo utility and never accesses private uploads or SQL.

New fixed-price demo fixtures start with 100 units; real seller stock remains seller-defined and auction lots remain one unit. Existing fixtures are unchanged until a separately approved database operation. `php bin/set-demo-stock.php --stock=100` prints an offline proposal without a database connection. After explicit SQL approval, `--apply --stock=100 --actor-admin=ID` replenishes only approved, mapped local demo fixed listings with stock at most eight and below the target, with audit events and existing reservations/orders preserved. This utility neither creates nor migrates a database and never removes purchase stock validation.

See [USER_GUIDE.md](USER_GUIDE.md) for role workflows, [IMPLEMENTATION_PLAN.md](IMPLEMENTATION_PLAN.md) for phase gates, and [database/migrations/README.md](database/migrations/README.md) before SQL. No framework, Node.js, paid service, or dependency manager is required.

The website's `/help` page explains buying, bidding, selling, reviews, cases and account recovery. See [REVIEW_NOTES.md](REVIEW_NOTES.md) for the latest source repairs and outstanding website/operational requirements.

The owner now intends a real public store and has no domain, hosting or merchant account yet. [PUBLIC_LAUNCH.md](PUBLIC_LAUNCH.md) lists the exact host, payment, catalog and operator inputs; [FINAL_PROJECT_REVIEW.md](FINAL_PROJECT_REVIEW.md) records the current local verification and Apache limitations. The test database already has 27 active trial governorate fees (EGP80-140). These are not confirmed public shipping tariffs. Product212's EGP820,000.00 and description are demo data, not a verified valuation or material claim.

## Security and design

- Passwords use PHP's password API; reset tokens are random, stored as SHA-256 hashes, expire after 30 minutes, and are single-use.
- The web forgot-password route never delivers or writes reset tokens. Local development uses an interactive CLI terminal for reset links; production delivery is disabled.
- Sessions are stored in MariaDB with hashed session identifiers; cookies are HttpOnly, SameSite=Lax, Secure on HTTPS, and regenerated at authentication boundaries.
- Every state-changing route requires a session CSRF token. Login attempts are rate-limited using APP_KEY keyed hashes.
- Role names and account status are loaded from the database for each protected request. Ordinary registration grants only `buyer`; administrator provisioning is an explicit CLI operation.
- Successful role grants and revocations bump the target's `auth_version`, invalidating existing sessions.
- Account suspension/deactivation and audit history are preserved. Destructive account deletion is not provided.
- Fixed checkout reserves stock for 15 minutes. Simulated failure releases it immediately and closes that order; success consumes it. Transactional order expiry is shared by worker and lazy paths.
- Auction bids lock persisted state. Finalization creates one winner order with a deadline exactly 24 hours after auction end. Failed auction attempts can retry within that original window; expiry archives the listing for manual relisting.
- EGP amounts use integer piastres in commerce calculations and `DECIMAL(12,2)` in SQL. Approved active Egyptian delivery fees and addresses are snapshotted server-side.
- One shipment and one eligible buyer review are permitted per order. Cases retain attributed messages, assignment audits, and status history. Support access is scoped to available/assigned cases and their orders.
- Storage ACL remediation remains pending for Apache/deployment. New `.env` configurations keep `UPLOAD_STORAGE_VERIFIED=false`; this workspace's local test `.env` overrides it after explicit approval and verification. This local exception does not establish production upload readiness.
- MariaDB's DDL implicit commits make the schema migration non-atomic; follow the preflight and recovery steps in `database/migrations/README.md`.

## Verification

Run the dependency-free tests with:

```powershell
& 'C:\xampp\php\php.exe' tests\run.php
```

See [TESTING.md](TESTING.md) for all suite commands, observed results, fixture handling and remaining deployment checks.

The 2026-12-13 suites verified the existing local test database without creating or migrating it. Original rows in 16 tracked business tables matched their pre-run fingerprints; fixture financial/audit history was retained. The bounded maintenance entry point is `bin/maintenance.php`; its advisory lock, three lifecycle stages and idempotent replay passed on guarded fixtures. Scheduling and unattended operation remain separate operational work.
