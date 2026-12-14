# BidSquare

BidSquare is an academic PHP 8.0+ and MySQL/MariaDB marketplace using vanilla JavaScript and Egyptian pounds (EGP). Source now covers catalog/moderation, auctions, fixed-price checkout and stock reservations, simulated payments, shipment tracking, role dashboards, watchlists, saved searches, seller reviews, in-app notifications, disputes/returns, and administrator audit/reporting tools. The local target is 64-bit PHP 8.0.30, MariaDB 10.4.32, and Apache through XAMPP.

**Authorized local suites completed on 2026-12-13: 295 cases/checks passed, zero failures or skipped cases in the final runs.** Coverage includes services, concurrency, HTTP/security, password reset, auction alerts, Chrome UI and the actual maintenance CLI lifecycle/replay on guarded fixtures. Existing-schema verification matched migrations 001 through 008 and 28 tables; no migration was rerun. Enabled private uploads, Apache/deployment permissions, HTTPS and scheduling remain separate gates. The historical locally approved storage exception is unchanged; test HTTP servers forced uploads off. No real delivery fee schedule was activated. See [TESTING.md](TESTING.md) for exact coverage and limitations; this is not a production-readiness claim.

<img width="1847" height="960" alt="Screenshot 2026-12-14 184754" src="https://github.com/user-attachments/assets/fa96f083-5f79-41e3-a6b6-81cf5e2bae4f" />



<img width="1845" height="952" alt="Screenshot 2026-12-14 184810" src="https://github.com/user-attachments/assets/5fbf2760-da0c-4a71-9a68-3cbbc3068016" />



<img width="1841" height="957" alt="Screenshot 2026-12-14 184822" src="https://github.com/user-attachments/assets/122e1eed-2d16-4698-8858-8433aaca8b21" />



<img width="1852" height="957" alt="Screenshot 2026-12-14 184956" src="https://github.com/user-attachments/assets/91ccb9d3-f3ce-40a1-9cba-7e737d6f5c5f" />





## Local setup

Follow [INSTALLATION.md](INSTALLATION.md) for exact XAMPP configuration, environment setup, migration preflight, first-administrator provisioning, and local run commands. Keep `.env` private. Never expose `storage/` through Apache.

Listing cards use compact 4:3 photo previews (square in the homepage highlight sections), with auction information and bidding below the price and no forced blank auction row on fixed listings. Mixed catalog/favourites lists place fixed-price listings before auctions in the database query, before pagination. Cards crop the original photo to fill their frame; product and auction detail pages show the original fully at its natural proportions. Previously generated 640-by-800 demo WebP derivatives and the optional `size=card` image rendition are retained but are not used by listing cards. `bin/build-product-thumbnails.php` remains an optional local demo utility and never accesses private uploads or SQL.

New fixed-price demo fixtures start with 100 units; real seller stock remains seller-defined and auction lots remain one unit. Existing fixtures are unchanged until a separately approved database operation. `php bin/set-demo-stock.php --stock=100` prints an offline proposal without a database connection. After explicit SQL approval, `--apply --stock=100 --actor-admin=ID` replenishes only approved, mapped local demo fixed listings with stock at most eight and below the target, with audit events and existing reservations/orders preserved. This utility neither creates nor migrates a database and never removes purchase stock validation.

See [USER_GUIDE.md](USER_GUIDE.md) for role workflows, [IMPLEMENTATION_PLAN.md](IMPLEMENTATION_PLAN.md) for phase gates, and [database/migrations/README.md](database/migrations/README.md) before SQL. No framework, Node.js, paid service, or dependency manager is required.

The website's `/help` page explains buying, bidding, selling, reviews, cases and account recovery. See [REVIEW_NOTES.md](REVIEW_NOTES.md) for the latest source repairs and outstanding website/operational requirements.

The owner now intends a real public store and has no domain, hosting or merchant account yet. [PUBLIC_LAUNCH.md](PUBLIC_LAUNCH.md) lists the exact host, payment, catalog and operator inputs; [APACHE_DEPLOYMENT_REVIEW.md](APACHE_DEPLOYMENT_REVIEW.md) records the current local Apache/TLS/task findings. The test database already has 27 active trial governorate fees (EGP80-140). These are not confirmed public shipping tariffs. Product212's EGP820,000.00 and description are demo data, not a verified valuation or material claim.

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
