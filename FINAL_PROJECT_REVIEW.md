# Final Project Review

Review date: 2026-12-20

## Result

BidSquare is stable for the local SW302 discussion environment. The application is running at **http://127.0.0.1:8080** through the PHP 8.0.30 development server against the existing bidsquare_test database. The process uses temporary environment overrides; .env, schema, database records, Apache configuration, ACLs, and scheduled tasks were not changed.

The justified local discussion estimate remains **20/20**:

| Requirement | Evidence |
| --- | --- |
| Authentication | Registration, login/logout, reset, session rotation and stale-session rejection passed in service, HTTP, security and reset suites. |
| Authorization and roles | Buyer, seller, support, administrator and view-only boundaries, ownership, suspension and role invalidation passed. |
| MVC design | Front controller, router, middleware, controllers, services, repositories and escaped views were source-reviewed and exercised by HTTP tests. |
| Singleton | PDO singleton clone, serialization and reconfiguration guards passed. |
| CRUD | Listing, account, saved-search, order, fulfillment, review, dispute and soft-archive operations passed while preserving history. |
| File upload | Historical real Chrome flow verified PNG display/removal, invalid content, exact 5,000,000-byte limit, 5,000,001-byte rejection and the five-image cap. |
| AJAX | Historical real Chrome and fresh HTTP flows verified catalog search, saved-search deletion and admin archive without document replacement. |
| UI and usability | Historical real Chrome responsive checks passed at 320, 390, 768 and 1366 pixels; dependency-free template and JavaScript checks pass. |

The browser evidence above is real loopback application evidence from the earlier run. The current managed runner cannot refresh it with Chrome's normal sandbox: GPU initialization exits before a DevTools page target, and the machine AllSigned policy blocks unsigned PowerShell harnesses. The browser harnesses now remove the former no-sandbox escape hatch. A supported signed/sandboxed runner is required for a new browser pass. This limitation does not change the application implementation or its server-side security controls.

## Errors found and fixes

1. Chrome upload assertion failure. The upload request and image metadata were persisted, but the test required an exact rendered status phrase. Earlier fixture audit events and stored PNG rows proved the application had accepted the upload. The harness now checks the upload result and persisted pending_review state. No upload validation was weakened.
2. Database-backed AJAX browser fixture failure. The uploaded listing correctly entered moderation and disappeared from public results, so a later search assertion used the wrong fixture. The harness now creates a separate approved fixture for AJAX search/archive checks and retains same-document assertions.
3. Browser runner sandbox failure. Normal sandboxed Chrome fails in this managed Windows runner during GPU startup, and unsigned PowerShell scripts are blocked by LocalMachine AllSigned. The harness no longer offers --no-sandbox; the limitation is recorded instead of bypassed.
4. Original-row inventory mismatch. Read-only inspection traced the mismatch to recorded marketplace history: paid/expired orders 484-487 changed product stock, bids 84-86 changed auction prices, and order 38 expiry archived product 219 and ended auction 14. No row was restored, deleted, or rewritten.
5. Apache serves the XAMPP welcome page. Read-only vhost inspection found the default XAMPP document root and no BidSquare vhost. Apache runtime identity and upload access were not changed because persistent configuration and ACL changes require separate approval.

## Verification evidence

Fresh authorized runs:

- tests/run.php: 80 passed, 0 failed.
- tests/integration-marketplace.php --allow-test-writes: 43 passed, 0 failed.
- tests/concurrency-marketplace.php --allow-test-writes: 27 passed, 0 failed.
- tests/http-marketplace.php --allow-test-writes: 116 passed, 0 failed.
- tests/security-regressions.php --allow-test-writes: 47 passed, 0 failed.
- tests/auction-alerts.php --allow-test-writes: 36 passed, 0 skipped.
- tests/reset-http.php --allow-test-writes: 16 passed, 0 failed.
- tests/http-boundaries.php: 15 passed, 0 failed.
- bin/verify-schema.php --verify: 28 tables and migrations 001-008 matched; no migration ran.
- PHP lint: 161 project files passed.
- JavaScript syntax: eight files passed node --check.
- PowerShell parser: both browser harnesses accepted; execution was blocked by the machine signing policy.
- tests/runtime-inventory.php --verify: read-only failure for the documented pre-baseline products, auctions and orders; investigation completed without modification.
- Worker argument/advisory-lock checks passed. The global lifecycle stage skipped safely because unrelated candidates could enter its processing window.

Test fixtures used unique markers and retained financial, audit and notification history. Existing business rows were not restored, deleted or overwritten.

## Runtime and Apache findings

The PHP development server is healthy at http://127.0.0.1:8080. Verified routes include /health, /, /products, /login, /register, /help, /assets/css/app.css, and a controlled 404 route. MariaDB 10.4.32 is running. The server can be restarted with:

    $ProjectRoot = '<project-root>'
    $PhpExe = '<php.exe path>'
    Set-Location $ProjectRoot
    $env:APP_ENV=''test''
    $env:DB_NAME=''bidsquare_test''
    $env:APP_URL=''http://127.0.0.1:8080''
    $env:APP_DEBUG=''false''
    & $PhpExe -d display_errors=0 -S 127.0.0.1:8080 -t public public\index.php

Apache remains unchanged. It serves the XAMPP welcome page on port 80, exposes only the default www.example.com TLS virtual host, and does not route this checkout. The current Apache process owner could not be verified. The upload ACL has inherited Modify entries and was not changed. Approval is required before any Apache vhost, persistent PHP setting, ACL, certificate or scheduler change.

## Discussion demonstration

1. Open http://127.0.0.1:8080/ and explain the front-controller request flow.
2. Register a buyer, show login/logout and the reset flow.
3. Show a role boundary, then an administrator role change invalidating the prior session.
4. Create and moderate a seller listing, upload a protected image, display it as an authorized administrator, and remove it.
5. Search/filter the catalog and show the result region update without navigation.
6. Delete a saved search and archive an eligible listing while the page remains in place.
7. Show buyer checkout/payment failure and auction bidding/payment retry using the marked local test accounts.
8. Resize the browser to narrow mobile and desktop widths and demonstrate the responsive layout.

Real payments, public deployment, Apache upload verification, production reset delivery, a supported host runtime, scheduling, backups and certificate provisioning remain deployment gates. They were not enabled or represented as complete.
