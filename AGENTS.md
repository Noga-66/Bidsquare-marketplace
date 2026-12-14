# BidSquare Contributor Guide

## Project scope

BidSquare is an academic PHP 8.0+, MySQL/MariaDB online marketplace with fixed-price listings and timed auctions. Use vanilla JavaScript and HTML/CSS, with Bootstrap 5 only where it helps. Do not introduce Laravel, React, Node.js, or paid services.

## Architecture and quality

- Keep HTTP handling, domain services, persistence, middleware, and templates separated as described in `SYSTEM_ARCHITECTURE.md`.
- Use PDO prepared statements for database access and transactions for stock changes, bids, and auction finalization.
- Enforce authentication, role checks, ownership, CSRF validation, input validation, and output escaping on the server.
- Store passwords using `password_hash()` and verify with `password_verify()`; never commit secrets or real credentials.
- Keep business rules in services, not templates or JavaScript. JavaScript may improve interaction but is never authoritative.
- Use UTC for persisted timestamps and comparisons; render times in the user's local timezone. Document any deviation.
- Do not overwrite unrelated user files. Keep generated uploads out of source control and disallow script execution in upload storage.
- Bound raw request-body reads using `MAX_REQUEST_BODY_BYTES` (default 1 MiB); return a generic 413 for oversized input, including input without a trustworthy Content-Length. Keep `display_errors` disabled for web requests.
- Keep dated application logs for `LOG_RETENTION_DAYS` (default 30); retention cleanup is limited to named log files inside `storage/logs` and runs at most once per day.
- Avoid dead controls, placeholder business logic, and claims of verification that was not run.
- Use Egyptian pounds (EGP) as the single marketplace currency. Persist monetary values as `DECIMAL(12,2)`; do not accept per-order currency choices or perform currency conversion.
- Fixed-price checkout reserves stock for 15 minutes. Payment failure releases it immediately; expiry releases it through the scheduled worker or safe lazy processing.
- Auction winners have 24 hours from auction end to pay. On timeout, expire the order and leave the seller to manually create a new listing if they want to relist.
- Support at most one shipment record per order in the initial version.
- Product images are limited to five per product, JPG/PNG/WebP, at most 5,000,000 bytes (5 MB) and 4000 by 4000 pixels each. Inspect content server-side, generate random storage names, and never use the submitted filename as a storage path.
- Password reset tokens use cryptographically secure random bytes; persist only hashes and expire after 30 minutes. Do not write active tokens to files/logs. Web reset delivery remains disabled until storage access is verified; local development may display links only in an interactive CLI terminal. Production delivery remains disabled until an approved provider exists.
- Authentication uses the Phase 3 schema migration and database-backed sessions. Session IDs are hashed at rest; `.env` must contain a private random `APP_KEY` for rate-limit bucket HMACs. Never add session or reset secrets to public assets or logs.
- Registration assigns only the buyer role. Protected routes load account status and roles from persisted server-side state. First-administrator bootstrap is an interactive CLI-only operation and role grants are audited.
- Calculate EGP delivery fees server-side from the selected Egyptian delivery region and snapshot the fee and address in each order. Never accept a client-computed total.
- A failed fixed-price payment releases reservations and closes that order; retry requires a new checkout. Auction payment attempts can be retried until the original 24-hour deadline.
- Preserve users with financial history through suspension/deactivation, not deletion. Suspended accounts cannot bid, buy, sell, or create listings. Dispute statuses are `open`, `under_review`, `resolved`, and `rejected`; record each transition, actor, and audit event.

## Workflow

- Follow the phases and dependency order in `IMPLEMENTATION_PLAN.md`.
- Update the development log in that plan when completing a phase or recording a meaningful decision.
- Source covers Phases 1-9. On 2026-12-13 the user explicitly authorized all tests; local unit/service/concurrency/HTTP/security/browser/worker results are recorded in `TESTING.md`. The existing local database schema matches migrations 001-008; no migration was rerun. Preserve existing data and obtain separate approval before database creation/migration or external machine configuration changes.
- Apache/deployment storage approval remains pending. The current local PHP development-server upload exception was previously approved and verified; it does not transfer to Apache or a host. Do not change ACLs or store uploads in another runtime until its identity is verified and its permission plan approved. Database sessions avoid filesystem session storage.
- The Phase 3.2 migration is one-time and non-atomic under MariaDB DDL semantics. Read `database/migrations/README.md`; never rerun after partial application or silently adopt preexisting tables. Role changes bump `auth_version`; stale sessions must be rejected.
- Make changes in small, reviewable increments and report actual verification. Test execution has been explicitly authorized in the current session; database fixtures must remain uniquely marked and preserve unrelated records and financial/audit history.
- Do not claim production readiness from local passes. Revalidate the chosen supported host runtime, HTTPS, upload permissions, scheduler, backups and browser flows. New environments keep `UPLOAD_STORAGE_VERIFIED=false` until their storage gate is approved and verified; local test HTTP harnesses force it false.
- The user selected a real public store accepting real payments on 2026-12-13 and confirmed no domain, hosting, merchant account or operator policies are ready. See `PUBLIC_LAUNCH.md`. Prepare reviewable source/templates locally; domain/DNS/hosting/certificate provisioning and publication require a concrete target and the applicable approval. Keep simulated payment disabled in production; never invent a provider success flow or merchandise/operator facts. Do not enable local machine services merely to claim public-host readiness.
- The existing local test database contains 27 active trial governorate fees (EGP80-140), confirmed read-only on 2026-12-13. These are not validated carrier quotations or authorization to copy the test database into production. Preserve them and existing order snapshots.

## Local environment

The local test baseline is XAMPP at `C:\xampp`: PHP 8.0.30 CLI, MariaDB 10.4.32 and Apache 2.4.58, outside PATH. These versions are not a public-host recommendation; use security-supported versions and repeat compatibility checks there. Read-only inspection on 2026-12-13 found running Apache under `Nada\Nada Hossam`, serving XAMPP htdocs rather than BidSquare, and an expired local TLS certificate. The existing `BidSquare Maintenance` task is disabled; its last run failed with a scrubbed database connection error. See `APACHE_DEPLOYMENT_REVIEW.md`. Recheck live state before any operational action; do not overwrite or duplicate the existing task.
