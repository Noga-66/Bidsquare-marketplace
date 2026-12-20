# Testing Record

## Administrator 9 sign-in rate-limit investigation - 2026-12-20

Read-only inspection at 14:46:37 UTC confirmed user 9 is active with admin/buyer roles and auth_version 3. The password-reset completion audit is at 14:41:45 UTC and the reset record is consumed. The localhost login-IP bucket reached five attempts in a 900-second window and started a 900-second block at 14:42:41 UTC, expiring at 14:57:41 UTC (16:57:41 Africa/Cairo). User 9 had no separate login-email bucket; the IP-first denial prevents credential verification and creation of a new email bucket. Reset-purpose buckets were not blocked. The source maps this exact message to HTTP 429, and health reports application/database OK. Existing private error logs contained no new December 20 runtime error. The original attempts' submitted credentials were not inspected; this investigation cannot validate the user's new password.

No application defect was reproduced and no live rate-limit counter, password, role, APP_KEY, policy setting or original business record was changed. The supported recovery is natural expiry, followed by one login using admin.demo@example.invalid and the newly chosen password. Resetting again does not clear a source block. Added five isolated database regressions covering shared-IP denial across accounts, no new email bucket for a blocked source, preservation of the block after reset, non-extension on retries, and successful reset-password login after expiry. Only those synthetic bucket times were advanced, under a fresh per-run key; the real localhost bucket was untouched. Security suite: 52 passed, exit 0 (marker sec_1d02e18438d2a55a); dependency-free suite: 80 passed, zero failed; modified PHP test lint passed. Fixture financial/audit history was retained.

## Comprehensive final audit - 2026-12-20

Fresh authorized local results against the existing `bidsquare_test` database: `tests/run.php` **80/80**, integration **43/43**, concurrency **27/27**, HTTP marketplace **116/116**, security **47/47**, auction alerts **36/36 with zero skips**, reset HTTP **16/16**, HTTP boundaries **15/15**, and read-only schema verification **28 tables / migrations 001-008**. PHP lint passed 161 project files, both PowerShell harnesses parsed, and all eight JavaScript files passed `node --check`. No migration or original-row mutation occurred.

The PHP development server is left running at `http://127.0.0.1:8080` with process-only `DB_NAME=bidsquare_test` and `APP_URL` overrides. Health, home, products, login, registration, help, static CSS, and a controlled unknown route returned expected 200/404 responses. The worker argument/lock checks passed; its global lifecycle stage safely skipped because unrelated alert candidates could enter its processing window.

`tests/runtime-inventory.php --verify` remains a deliberate read-only failure for pre-baseline changes in products, auctions, and orders. Read-only row and audit inspection traced them to orders 484-487, bids 84-86, and the recorded expiry of order 38. No original row was restored, deleted, or rewritten.

The browser harnesses now use Chrome's normal sandbox and no longer expose a no-sandbox option. This managed Windows runner cannot execute sandboxed headless Chrome because GPU initialization exits before a DevTools page target is available; its `AllSigned` policy also blocks unsigned PowerShell harnesses. The earlier 47-commerce and 61-responsive results were real loopback Chrome runs made with a temporary no-sandbox accommodation and remain historical evidence only. No new secure-sandbox browser pass is claimed; a supported signed/sandboxed runner is required to refresh it.

## SW302 rubric follow-up and live Chrome upload/AJAX - 2026-12-20

The previous Chrome PNG failure was a test assertion problem. Read-only database and audit inspection found several prior browser fixtures with `catalog.product_image_added` events and stored PNG metadata, even though those runs reported a failed PNG assertion. The earlier assertion combined the visible flash with an exact rendered status phrase. The harness now checks the flash and the persisted product status (`pending_review`) through its fixture-only read path. No application validation or security rule was changed.

The current Chrome 159 process in the managed Windows runner cannot complete `Page.enable` with its normal renderer sandbox: the DevTools endpoint starts but page commands time out. The browser harnesses now use Chrome's normal sandbox and no longer expose a no-sandbox option. The managed runner cannot complete sandboxed page automation because GPU initialization exits before a DevTools target, and its AllSigned policy blocks unsigned PowerShell harnesses. Only historical loopback results used the temporary runner accommodation.

Historical `tests/browser-commerce.ps1 -AllowTestWrites` execution completed **47 passed, zero failed** with the temporary runner accommodation and its uniquely marked fixture cleanup succeeded. Real Chrome and the PHP development server verified seller PNG upload, administrator display through the protected image route, text-file rejection, removal, a valid PNG at exactly 5,000,000 bytes, rejection at 5,000,001 bytes, five accepted images, and server-side rejection of a crafted sixth upload. Database inspection confirmed exact stored byte size, dimensions and image counts. The same browser run verified catalog AJAX search and result updates without replacing the document, saved-search deletion without navigation, and administrator archive updating one row without navigation.

Historical `tests/browser-ui.ps1` execution completed **61 passed, zero failed** with the temporary runner accommodation at 320, 390, 768 and 1366px. `tests/run.php` completed **80 passed, zero failed**. Read-only `bin/verify-schema.php --verify` matched all 28 tables and migration prefix 001-008. No migration ran.

The original-row inventory still reports changes in `products`, `auctions` and `orders`; this is not a test-fixture failure and no original record was changed during this follow-up. Read-only inspection traced the post-baseline changes to recorded activity:

- Original products 195, 205, 209 and 212 were involved in orders 484-487. Orders 484, 486 and 487 were paid; their quantities explain the current stock reductions for products 195, 209 and 212. Order 485 expired; product 205 remains at stock 100.
- Original auctions 6, 20 and 21 have accepted bids 85, 84 and 86 respectively, which match their current prices and update times.
- Original order 38 expired at its auction payment deadline. Its `order.expired` audit event, product 219 archive, and auction 14 end update share the same timestamp, 2026-12-13 22:47:03 UTC.

The inventory baseline stores only table counts, maximum IDs and aggregate hashes, so it cannot reconstruct every original field value from the capture time. The related orders, bids and audit events explain the changes observed. Existing financial and audit history was preserved; no record was restored, deleted or rewritten. Newly created fixtures from the successful Chrome run were scoped by unique marker and cleaned, with history retained.

The checked-out application is currently demonstrated through the previously approved PHP development server. Read-only Apache inspection found the running XAMPP instance still serves its XAMPP welcome page, and `/health` is unavailable there. Current process-owner lookup was denied to the inspecting account. The upload directory ACL still contains inherited Modify entries, including unresolved SIDs. The development-server upload and removal passed under the sandbox account, whose group has Modify access. No ACL, Apache configuration, `.env`, service, scheduled task or persistent setting changed. Apache upload identity and access remain unverified and require a separate approved storage plan if Apache is selected for demonstration.

These results support a **20/20 local discussion estimate** in `RUBRIC_REVIEW.md`; they do not establish public-host readiness.

## Catalog recovery and category navigation - 2026-12-14

Catalog branch, category-list, and parent-breadcrumb links now refresh their query parameters from the current filter form, so a search or sort change is retained when navigating into another category without carrying the old category or page number. Successful AJAX searches remove server-rendered catalog validation notices; notices in the results region continue to clear on successful retry. Added focused PHP-template and Chrome regressions and the [SW3 demonstration guide](./SW3-DEMO.md).

Verification: `tests/run.php` **77 passed, zero failed**; `tests/browser-ui.ps1` **61 passed, zero failed**, including 320px rendering, retained branch filters, and both server-rendered and AJAX validation-error recovery; `node --check public/assets/js/marketplace.js` and targeted PHP lint passed. The browser suite uses isolated templates/assets and no database. No database, upload, schema, ACL, service, or scheduler operation was part of these checks.

## Administrator product management follow-up - 2026-12-13

Added a paginated administrator product inventory with guarded editing and soft-archive actions. Changes retain the seller as owner and return the listing to moderation; edits and archive requests are denied when stock is reserved or an auction has started/received bids. Archive requires explicit confirmation, preserves the product/financial history, and records the administrator in the audit log. Admin image upload/removal and hard deletion remain unavailable; sellers continue to create listings and own their content.

Verification: `tests/run.php` **70 passed, zero failed**; `tests/integration-marketplace.php --allow-test-writes` **42 passed** against the existing local test database; `tests/browser-ui.ps1` **23 passed**; all nine changed PHP files passed `php -l`. The integration run used marker `it_8d4a7b587ae61490`; its synthetic history is retained by the harness. No schema change/migration or machine configuration change occurred.

## Catalog AJAX submit-state follow-up - 2026-12-13

The shared catalog submit handler was also changing the AJAX search button label to `Loading...`, which the asynchronous search path did not restore. It now leaves `data-ajax-search` forms to their own handler. A real local browser search for `Victorian` updated six results and the URL without a full reload, then restored the enabled `Apply filters` button and cleared `aria-busy`.

The browser UI suite now holds the search response pending to verify the button is disabled without changing its label, then checks that completion restores the label and busy state.

Verification: `tests/run.php` **70 passed, zero failed**; `tests/browser-ui.ps1` **23 passed**; `node --check public/assets/js/marketplace.js` passed. The browser UI suite used isolated fixtures and no database. No database writes or machine configuration changes were made during these UI checks.

## Editor diagnostics in the visual reference - 2026-12-13

The user supplied the editor's actual CSS/JavaScript diagnostics, all pointing to downloaded `storage/local-runtime/reference-fine-art.html`. Removed its empty `text-transform: ;` at line 306 and replaced encoded apostrophes with literal apostrophes only inside 50 double-quoted image `onerror` attributes (five `small`, 45 `medium`). This removes the embedded JavaScript parser errors while preserving the browser-decoded handler commands and all line breaks. Application templates/assets and editor validation remain unchanged.

A temporary Chrome checker compiled **105 inline scripts and 54 actual HTML event handlers**, parsed **one JSON block**, accepted **three CSS blocks**, and found no remaining empty declarations; zero failures. Reference scripts were compiled without execution, and 18 external script resources were not fetched. An independent source/syntax review agreed. The updated reference SHA-256 is `F0B2DC3DE9C7B35B5DF4EE87EA2AD899FB0683C2F4F85C19AFD62DA17EA4FC19`. Actual editor diagnostic refresh is not exposed to the agent; these results verify the supplied locations and embedded syntax, not a direct reading of the editor's current Problems panel.

Application verification during this follow-up: `tests/run.php` **67 passed, zero failed**; **152 PHP files** passed lint; read-only schema verification matched **28 tables and migrations 001-008**. No database-writing suite was repeated. An audit of 88 retained test logs found no PHP warnings/fatals/parse/notices/deprecations in 25 PHP/server stderr files. The selected `browser-error.log` contains ordinary DevTools/TensorFlow startup messages. Six older browser attempts contain Chrome/Windows startup failures, retained as history; subsequent browser runs passed. Separate application logs contain previously documented database/maintenance failures and are not erased by a successful current connection. No persistent environment, ACL, scheduler or service configuration changed.

## Whole-project review and regression execution - 2026-12-13

Reviewed authentication, sessions/reset handling, HTTP boundaries, persisted roles, catalog/categories/images, cart/order/payment services, auctions, concurrency, community features, cases, administration, JavaScript and operational entry points. Fixed confirmed source defects and added focused regression coverage. The final applicable runs below report **355 passed checks, zero failed checks**. One maintenance lifecycle scenario was safely skipped; this is not a zero-skip run. Earlier repetitions and intermediate baseline runs are excluded from the total.

| Suite | Passed | Current coverage/result |
| --- | ---: | --- |
| `tests/run.php` | 67 | Domain/validation/templates/auth; includes category Unicode and malformed-field regressions, runtime-cost invalid credential sentinel, full-final-page navigation and image cache policy. Ran with `-d disable_functions=mb_strlen` to verify the removed extension dependency without changing PHP configuration. |
| `tests/integration-marketplace.php --allow-test-writes` | 33 | Checkout/payment/fulfillment/cases/auctions; added revoked-seller rejection including a transaction with an older repeatable-read snapshot. |
| `tests/concurrency-marketplace.php --allow-test-writes` | 27 | Existing independent-process races, conversation pagination, and observed lock waits crossing auction creation/reschedule/archive start times. |
| `tests/http-marketplace.php --allow-test-writes` | 66 | Actual controllers/session/CSRF/ownership and buying flows, plus persisted order/case/administration lookahead navigation. |
| `tests/security-regressions.php --allow-test-writes` | 47 | Existing authentication/catalog checks plus seller-role revocation: session invalidation, suspended listings, cancelled auctions, bidder notifications, preserved financial rows, unavailable favourites and idempotent revoke/regrant. |
| `tests/auction-alerts.php --allow-test-writes` | 36 | Recipient eligibility, batching, concurrent deduplication, lock-time rechecks, rollback/retry; zero skipped here. |
| `tests/reset-http.php --allow-test-writes` | 16 | Actual reset validation/retry/expiry/reuse, credential change and stale-session invalidation. |
| `tests/http-boundaries.php` | 13 | Body limits, multipart framing, HEAD/status/Allow and safe failures. |
| `tests/browser-ui.ps1` | 22 | Real Chrome at mobile/desktop widths; JavaScript compilation, filters/help and isolated reset UI. |
| `tests/browser-commerce.ps1 -AllowTestWrites` | 22 | Real Chrome/PHP/database: registration/login return, quantity buttons, failed/new successful checkout, shipping, receipt/review, bid correction, winner delivery/payment retry and logout. Actual Back navigation observed `pageshow.persisted=true`. |
| `tests/maintenance-worker.php --allow-test-writes` | 6 | Arguments/help and advisory-lock exclusion passed. Full lifecycle skipped because unrelated due/soon-due rows or alert recipients could enter the worker window. No global lifecycle call was forced. |
| **Total** | **355** | **Zero failed checks; one guarded maintenance lifecycle scenario skipped.** |

Runtime remained local PHP 8.0.30, MariaDB 10.4.32 and installed Chrome. All **152 PHP files** outside generated storage passed lint; all **five PowerShell scripts** parsed. Read-only `bin/verify-schema.php --verify` matched 28 tables and migrations 001-008. `tests/runtime-inventory.php --verify` passed before and after test writes for the original records in its 16 tracked tables; account comparison remains limited to ID/status/auth version. The inventory excludes sessions, audit/notification/community tables and all later fixture rows.

Final suite markers include integration `it_81a5efc2e7b0fc2f`, concurrency `cc_919d2db3f8a23102`, HTTP `http-af102f7858ca26c5`, security `sec_e1ab795622c9eb32`, alerts `alerts_cc504ae1fb958c7a`, reset `reset-http-3d317dc74fa351cd`, browser commerce `browser_0cf56ef5176f1d79` and guarded worker `worker_3b4887292d689ab6`. Marked financial/audit history was retained; fixture reservations were released and corresponding regions/listings/categories disabled as each harness specifies. Existing data was not migrated, deleted or replenished.

Browser launch first hit the machine's script-signature policy, then a sandboxed Chrome WebSocket connection failure. Approved process-local PowerShell execution-policy overrides and external-sandbox temporary browser runs completed both browser suites; no persistent execution policy or machine service configuration was changed. Test servers forced `UPLOAD_STORAGE_VERIFIED=false`; `.env`, ACLs, scheduler and Apache configuration were not edited.

The complete browser flows above supersede the older browser-purchase/BFCache coverage gap for those tested Chrome scenarios. Enabled private uploads, deployed permissions/HTTPS/body framing, a supported public host, unattended scheduling/backups, real payments/reset delivery and operator delivery/legal details still require their existing gates. The prior maintenance lifecycle pass below is historical, not a result of this review. Some catalog/admin transaction paths can still return a safe generic failure after a deadlock; consistent rollback prevents partial changes, while commerce paths already retry. Preserving text across every non-profile validation form remains a usability follow-up.

## Authorized test execution - 2026-12-13

The user explicitly requested all tests. The final successful runs completed **295 test cases/checks, zero failures and zero skipped cases**, across the suites below. Full maintenance lifecycle execution passed on guarded, marked fixtures. Earlier failed attempts and shorter runs are not counted again. Historical entries below describe earlier work and are superseded by this execution record where coverage overlaps. These totals count each suite's reported cases, not every nested assertion or every possible scenario.

Runtime: PHP **8.0.30**, MariaDB **10.4.32**, Chrome **159.0.8154.58**, Windows PowerShell. Database suites used the existing loopback `bidsquare_test` database with process-only `APP_ENV=test`. The private `.env` was not edited. No database was created or migrated; no ACL, scheduler, service configuration, or private upload storage was changed. Temporary loopback servers and the browser were stopped after their suites.

| Suite | Passed | Observed coverage |
| --- | ---: | --- |
| `tests/run.php` | 53 | Dependency-free domain, validation, image-content, routing and template regressions; includes `marketplace-unit.php` and `web-regressions.php`. |
| `tests/integration-marketplace.php --allow-test-writes` | 31 | Actual service transactions: EGP totals, fee snapshots, reservations, failure/replay/expiry, bounded lazy cleanup, fulfillment, reviews, cases and auction winner checkout. |
| `tests/concurrency-marketplace.php --allow-test-writes` | 22 | Independent processes: bids, finalization, last-unit stock, payment replay/expiry, shipment/review uniqueness, case claims/replies and deadlines crossed while waiting for locks. |
| `tests/http-marketplace.php --allow-test-writes` | 55 | Actual controller/session/CSRF/ownership and purchase/form flows. Reran successfully after extracting shared HTTP helpers. |
| `tests/security-regressions.php --allow-test-writes` | 36 | Persisted authorization, session/reset safeguards, exact migration ledger, Unicode searches and SQL fixed-first ordering across pages, price directions, filters and favourites. |
| `tests/auction-alerts.php --allow-test-writes` | 36 | Batch progress, recipient eligibility, deduplication, observed concurrent calls, lock-time rechecks, expiry and injected rollback/retry; zero skipped in this run. |
| `tests/reset-http.php --allow-test-writes` | 16 | Real JSON reset endpoint: CSRF, mismatch/length retries, expiry/reuse/sibling-token rejection, password change and invalidation of an existing authenticated session. |
| `tests/http-boundaries.php` | 13 | HEAD status/body/Allow behavior, safe errors, ordinary versus upload limits, malformed/missing/chunked multipart framing and generic 413 responses. |
| `tests/browser-ui.ps1` | 22 | Real Chrome, templates and assets at 390px/1280px: keyboard/help/filter behavior, card/action geometry, reset UI and compilation of all eight JavaScript files. Quantity-control JavaScript was compiled, not interacted with. |
| `tests/maintenance-worker.php --allow-test-writes` | 11 | Invalid arguments/help/advisory lock; actual CLI finalization, order expiry/reservation release and alert delivery on fixtures; repeat run performs zero additional work. |
| **Total** | **295** | **Zero failures or skipped cases in the final runs.** |

Separate verification, excluded from that total: all **145 PHP files** outside generated storage passed `php -l`; all **four PowerShell scripts** parsed successfully. `bin/verify-schema.php --verify` found the existing **28 tables / eight migrations (001-008)** consistent with the expected schema. This read-only result does not verify applying migrations to a new database or authorize rerunning them.

### Failures repaired

Browser execution exposed a real application defect: `marketplace.js` searched for `form.catalog-filters`, while the rendered filter form is `form#catalog-filters.listing-sidebar`. Reveal, submit-loading and `pageshow` recovery now target the actual form ID. The browser suite passed after the correction.

Other initial failures were stale test assumptions: category/condition are now native selects, the checkout view requires the current cart/source/product contract, and the seller's own-product GET checkout correctly renders an explanatory disabled form (200) while POST rejects the purchase (422). The assertions/fixtures were corrected, and the affected suites passed.

### Data preservation and scope

Each database run created uniquely marked synthetic records. Synthetic delivery regions were disabled and test fixed-price reservations released during cleanup; relevant HTTP/security/alert/worker listings were archived and their categories disabled. Financial, notification and audit history was retained rather than deleted. The successful HTTP rerun marker is `http-528618560fec604c`; alert, concurrency, reset and worker markers are `alerts_eb8e1634d5110508`, `cc_6377ebc4882f5942`, `reset-http-36fe06a7fc65db11` and `worker_6b6e99be7bdce81c`.

The final `tests/runtime-inventory.php --verify` passed: original rows matched the pre-run count/SHA-256 fingerprints in **16 business tables**. For `users`, only `id`, `status` and `auth_version` were compared. Sessions, rate-limit buckets, audit events, profiles, roles, watches, saved searches and notifications are outside this inventory; it is not a claim of byte-for-byte equality of the whole database. The private aggregate baseline contains no credentials or raw reset tokens and was not overwritten.

Alert global batch checks ran only after an equivalent selector found no nonfixture pending candidates. Other alert cases targeted fixture auction IDs. The worker preflight also excluded unrelated due auctions/orders with a one-minute margin and pending alert recipients within 61 minutes; it rechecked immediately before each CLI invocation. The real worker reported `1/1/1` (finalized/expired/alerted), and its repeat reported `0/0/0`. The final original-row inventory passed after worker cleanup. Selector checks and global calls are separate, so future runs need an exclusive test window or an isolated dataset; the guards alone are not transaction isolation. See `tests/fixtures/auction-alert-cases.md` for alert details.

### Reproducing the authorized suites

Use the project root. The following environment override applies only to this PowerShell process; do not rewrite `.env` to run tests. Database suites add retained fixture history, so use a verified local test database and an exclusive test window. They never create or migrate it.

```powershell
$env:APP_ENV = 'test'
& 'C:\xampp\php\php.exe' tests/run.php
& 'C:\xampp\php\php.exe' tests/integration-marketplace.php --allow-test-writes
& 'C:\xampp\php\php.exe' tests/concurrency-marketplace.php --allow-test-writes
& 'C:\xampp\php\php.exe' tests/http-marketplace.php --allow-test-writes
& 'C:\xampp\php\php.exe' tests/security-regressions.php --allow-test-writes
& 'C:\xampp\php\php.exe' tests/auction-alerts.php --allow-test-writes
& 'C:\xampp\php\php.exe' tests/reset-http.php --allow-test-writes
& 'C:\xampp\php\php.exe' tests/http-boundaries.php
& .\tests\browser-ui.ps1
& 'C:\xampp\php\php.exe' tests/maintenance-worker.php --allow-test-writes
& 'C:\xampp\php\php.exe' bin/verify-schema.php --verify
```

### Remaining execution limits

- Browser fixtures use real templates/assets without a database. Reset UI fetch responses are controlled stubs; the separate reset HTTP suite verifies the actual backend. The persisted `pageshow` event is simulated, not a real browser back-forward-cache navigation. These checks do not constitute every full browser purchase journey or cross-browser/accessibility certification.
- HTTP suites run the PHP built-in loopback server. Multipart/HEAD checks exercise the actual request/application/router code but do not verify Apache, proxies, HTTPS cookies or deployment-level body/framing limits.
- HTTP servers force `UPLOAD_STORAGE_VERIFIED=false`. Ordinary authenticated private-upload success, concurrent five-image limits, deployed script-execution protection and Apache storage identity/ACLs remain untested. No upload gate was enabled by these tests.
- The actual CLI maintenance stages and replay passed on guarded fixtures. Task Scheduler integration, sustained unattended operation, worker-stage failure recovery, backup/restore and deployment operations remain untested. The local global-call checks assume no unrelated concurrent writers during their preflight/call window.
- Synthetic fees were only test fixtures. Real delivery rates, operator contacts/legal policies, real payments/refunds/pickup fulfillment and production reset delivery still require their existing product/operator decisions. Passing these local suites is not production certification.

## Full source review and website repairs - 2026-12-13

PHP 8.0.30 `php -l` passed for all **137 PHP files** discovered outside `storage/`, including test source without executing it. The subsequent two stock-validation/form edits also passed PHP lint. Independent source reviews checked authentication recovery/HEAD handling, multipart bounds, commerce deadline checks, dispute permissions/reply navigation, profile/region input validation, zero fixed stock, and the public help page. JavaScript changes were reviewed as source only.

No test suite, SQL, HTTP/browser check, migration, upload, server, scheduled task, environment or ACL change ran during this review. See `REVIEW_NOTES.md` for specific defects repaired and remaining gaps. Syntax checks do not prove database locking, request framing, live navigation, rendering, or end-to-end workflows.

Additional acceptance scenarios for future authorized execution:

- Ordinary and image-upload multipart requests with valid, missing, invalid, false, excessive and conflicting length/transfer framing; verify generic 413 and actual server body bounds before PHP parsing. Ordinary routes must not inherit the upload limit.
- HEAD to GET-only routes, explicit HEAD, missing paths, role denial and startup/runtime errors: same status/relevant headers, no body.
- Reset-link fragment loading, password mismatch/length errors followed by a valid retry, expiry/session loss, single use, stale-session invalidation, and unavailable web delivery creating no token. Confirm no active token appears in responses, logs or storage outside the approved hashed database record.
- Malformed auction field arrays return a controlled validation page; payment/address waiting on seller/region locks cannot cross the original deadline successfully.
- Concurrent case replies crossing messages 100/101 redirect each author to the page containing their committed message; unassigned/other-staff/participant staff controls match server checks.
- Saved Unicode searches retain the same matching criteria; seller review counts 0/30/31/60 do not create empty Next pages; browser Back restores filter submission.
- Profile errors retain scalar fields, malformed region IDs do not clear/create records, and zero fixed stock remains editable while reserved quantities and one-unit auctions stay enforced.
- Verify `/help`, footer/recovery links, homepage labels/ranking, category absence, native keyboard details controls and mobile layout.

## Auction expansion, actual demo stock and review discovery — 2026-12-13

The user's explicit request authorized the narrow catalog data update in the existing local bidsquare_test database. Preflight verified all 111 mapped fixture identities, demo seller 7 and active administrator 4. The stock tool updated 103 eligible approved fixed-price demo products to stock 100, retaining reserved quantities. Product 212 from the user's screenshot changed from five available to 100 available. Added eight new synthetic auctions through existing listing/auction/moderation services, with existing public JPGs, EGP amounts, one item each and 7–14-day end times; their product IDs are 224–231 and auction IDs 15–22. UTC starts were one minute after insertion. No existing auction was converted, reopened or rescheduled. Default offline planning and independent source review preceded application.

Read-only postflight found no remaining mapped low-stock fixed listings, no fixture identity mismatch, and unchanged prior auction IDs/statuses/dates/bid counts. History row counts remain 44 orders, 44 order items, 39 stock reservations, 43 payment attempts, five shipments, seven bids and three reviews. Before/after catalog inventories are private local-runtime files without credentials. This verifies the targeted data outcome; it is not a concurrency or browser result.

Orders now exposes Write a review for eligible completed buyer purchases; order detail displays a submitted rating/comment instead of a duplicate form, with moderation visibility explained. Reviews remain one per completed purchase and describe the items/seller; no per-product review schema or synthetic review was added. PHP 8.0.30 lint passed for seed-auction-demo.php, OrderService.php, MarketplaceController.php, orders.php, order.php and catalog/show.php. Existing server quantity controls derive their limit from unreserved stock; no hard-coded five-unit cap was removed. No test suite, HTTP/browser check, migration, upload, ACL, delivery-rate activation or server/environment change ran.

## Marketplace discovery and trust UI — 2026-12-13

Added homepage categories, How it works, payment/delivery guidance and genuine completed-order reviews with an honest empty state. Catalog has visible category/condition selectors with preserved filter navigation and an explicit sorting submission. Auction summaries include starting/current EGP bid, accepted bid count, scheduled/ending countdowns and links to the actual bidding page across catalog/home/favourite cards and product detail. UTC target times are localized in countdown tooltips; the server still validates bidding. Cards retain their compact source-photo presentation. Price/bid counts on listing surfaces are snapshots; live price/bid polling runs on auction detail.

PHP 8.0.30 lint passed for all 16 changed/new PHP files: both support helpers, HomeController, CatalogController, CommunityService, ProductListingService, routes/web.php, home, layout, header, footer, shared product card, catalog index/detail, auction detail and favourites. JavaScript syntax validation passed for auction-countdown.js. Independent source reviews checked public completed-order eligibility and escaping, real-data empty states, native GET/filter/pagination wiring, script markers, countdown states and CSS breakpoint rules. No tests, SQL, HTTP/browser checks, migrations, uploads, ACL, environment or server changes ran. Source and syntax review do not verify rendered layouts or database execution.

## Demo stock expansion preparation — 2026-12-13

Source review confirmed that five is a demo seed quantity, not a global basket limit. Cart/checkout quantities remain constrained by actual unreserved stock, the six-digit quantity bound, and supported EGP totals. New fixed demo stock is now 100 in the four seed/import scripts; existing database rows and auction stock are unchanged. The CLI stock updater's offline mode ran successfully and reported 111 mapped product references, target stock 100, and no database connection. Actual eligible/affected rows are unknown until separate SQL authorization.

PHP 8.0.30 lint passed for `seed-demo.php`, `seed-fashion-demo.php`, `import-demo-collection.php`, `refresh-demo-bags.php`, and `set-demo-stock.php`. Source inspection covered local-only target guards, mapped demo identity, transaction/product locks, unchanged reservations/history, and per-product audits. No SQL, test suites, migrations, HTTP/browser checks, or machine changes ran.

## Compact previews and full detail photos — 2026-12-13

The latest user request supersedes the 4:5 card presentation below. Catalog/favourite previews use the original 4:3 frame; homepage highlights retain their original square frame. Cards fill the preview with the original source photo, while product and auction galleries display the original fully at natural proportions. Card alignment improvements remain; banner styling is unchanged. Earlier generated WebP derivatives are retained but unused by the cards.

PHP 8.0.30 lint passed for `ProductCardImage.php` and both card templates; `marketplace.js` passed JavaScript syntax validation. Source inspection checked original image URLs, removal of the contain-switching script, restored preview ratios, and unchanged full gallery rendering. No tests, HTTP/browser checks, SQL, asset generation, or machine changes ran.

## Uniform listing cards and thumbnail preparation — 2026-12-13

The approved design supersedes the earlier natural-height card treatment: shared cards now have 4:5 media, two-line names, consistently reserved price/auction rows, and 14px corners. Originals fit fully when cover would crop more than 2%; JavaScript is optional. Product and auction detail galleries show original photos fully. Banner/category imagery is unchanged.

PHP 8.0.30 syntax checks passed for `ProductThumbnail.php`, `ProductCardImage.php`, `CatalogController.php`, the shared card/favourites templates, and `build-product-thumbnails.php`; `marketplace.js` passed JavaScript syntax validation. Independent source review covered publication checks before conversion, bounded memory/paths, unchanged originals, EXIF orientation fallback, narrow-card price wrapping, and preservation of quantity controls. The builder ran with GD enabled only for its CLI process and created 75 public demo WebP derivatives at 640 by 800, quality 82; it skipped 33 entries. The two reported jewelry derivatives were inspected visually and show the products fully.

The normal local PHP runtime does not load GD, so uploaded-image thumbnail requests currently return originals with the same card-fitting fallback. No PHP configuration or storage gate was changed. No tests, SQL, migrations, private uploads, HTTP/browser checks, ACL, or server operations ran. Source/lint and derivative inspection do not verify browser layout or runtime uploads.

The image presentation changes described in the quantity-controls entry below were subsequently reverted at the user's request on 2026-12-13. The original image styling is restored; quantity controls and estimate updates remain. Source inspection only; no additional tests or browser checks ran.

## Quantity controls and complete product images — 2026-12-13

Basket and checkout share explicit plus/minus controls, with native numeric editing as a fallback. Controls respect the rendered stock bounds, explain a single available piece, and trigger line/subtotal estimates immediately. Basket inputs remain attached to the existing update form; checkout still submits to the server for authoritative stock, pricing, and reservation validation. All twelve photographic image rules now use `contain` with padding; image hover zoom was removed to keep edges visible.

PHP 8.0.30 syntax checks passed for `partials/quantity-control.php`, `marketplace/cart.php`, `marketplace/checkout.php`, and `layouts/main.php`. JavaScript syntax checks passed for `quantity-controls.js` and `checkout.js`. Independent source review found no blocking issue in form wiring, bounds, estimate events, or image selectors. No tests, HTTP/browser checks, SQL, uploads, environment, ACL, or machine changes ran. Browser behavior and visual appearance remain unverified.

## Favourites demo-image repair — 2026-12-13

Favourites now resolves and renders the existing catalog demo image when an available saved listing has no uploaded `image_id`. Uploaded images retain priority, unavailable listings retain their existing visibility restrictions, and image URLs/titles are escaped. Static inspection confirmed the pictured product 212 is mapped to `jewelry-pearl-floral-hair-ornament` and its JPG exists locally (107,514 bytes).

PHP 8.0.30 syntax checks passed for `app/Services/CommunityService.php` and `app/Views/marketplace/library.php`. Independent source review found no blocking issue. No test suite, HTTP/browser check, SQL, upload, environment, ACL, or machine operation ran. Browser confirmation of the saved item's image remains unexecuted.

## Registration purchase destination repair — 2026-12-13

The selected purchase destination is now retained through sign-in → registration → validation error/success → sign-in. GET and POST values are independently normalized by `LoginDestination`; URLs are encoded and HTML-escaped, and array/external/malformed destinations are rejected. Registration still grants only buyer and does not automatically sign in.

PHP 8.0.30 syntax checks passed for `AuthController.php`, `auth/login.php`, and `auth/register.php`. Independent source review found no blocking issue. No tests, SQL, HTTP/browser checks, or environment/machine changes ran. Pending authorized HTTP checks should exercise this flow with valid checkout and auction destinations, duplicate email and password mismatch, switching back to sign-in, and malicious/array `next` parameters. Syntax and source review do not establish runtime success.

## Auction alerts and moderation source completion — 2026-12-13

PHP 8.0.30 syntax checks (`php -l`) passed for the nine changed PHP files: `AuctionService.php`, `ProductListingService.php`, `ProductImageService.php`, `AuctionController.php`, `CatalogController.php`, `routes/web.php`, and the auction, moderation, and catalog-index templates. Independent source review checked native-PDO bindings, alert selection before the batch limit, per-auction serialization/rechecks, image-route authorization/caching, and saved-search filter preservation.

**Not executed:** automated tests, SQL/schema inspection, migrations, HTTP/browser requests, concurrent service calls, uploads, worker/scheduler operations, or deployment storage checks. No environment or machine configuration changed. Syntax checks do not validate MariaDB query execution, actual notification counts under concurrency, private-image HTTP behavior, or responsive rendering.

Prepared alert scenarios are in `tests/fixtures/auction-alert-cases.md`. The alert service acts globally on eligible auctions, so runtime verification requires a separately approved isolated test dataset; do not invoke it against the populated local demo database as a fixture-only test. Additional required HTTP checks: ordinary buyer/seller/support/anonymous users cannot inspect submitted images; an active administrator can inspect only current pending-review images; success and missing-image responses use `private, no-store`; auction galleries respect public visibility; saved seller/condition searches restore both criteria. Execute only after the existing explicit test/data authorization gates are satisfied.

## Website and purchase source review — 2026-12-12

After the website/purchase repairs described in `REVIEW_NOTES.md`, PHP 8.0.30 syntax validation (`php -l`) passed for **all 117 PHP files**, including source, CLI tools, and test files. Reading/linting test files did not execute them. Independent source reviews checked login return-path validation and the order/payment locking and replay paths.

**Not executed in this review:** test suites, SQL/schema reads or writes, migrations, HTTP/browser checks, uploads, workers, or concurrency checks. Existing XAMPP process names were inspected without starting/stopping them. No `.env`, ACL, service, or scheduler configuration changed. Syntax success and source review do not establish that checkout works against the running database or in a browser.

The existing instruction to keep provisional delivery fees inactive still applies. Until an approved active schedule exists, checkout remains unavailable by design. Large expired-reservation backlogs still require the bounded maintenance worker: one request processes at most twenty due orders. The repairs do not establish deployment or production readiness.

## Local demo catalog update — 2026-12-12

The user explicitly approved updating the local `bidsquare_test` demo catalog. MariaDB was started through the XAMPP script after approval. `bin/refresh-demo-bags.php` created six original, synthetic bag listings and soft-archived two duplicate demo fixtures after confirming they had no order, reservation, or auction history. Later, the user approved importing seven provided JPGs: the Bags category was nested under Demo Fashion, seven existing demo bag listings were updated at the supplied EGP prices, and one surplus listing was archived after confirming it had no order, reservation, or auction history. No financial records were deleted.

**Verified:** PHP syntax checks passed for the refresh script and `DemoAssets.php`; all six new SVG illustrations parsed as XML and were served with HTTP 200. For this local environment only, the user approved the existing storage ACL; a temporary create/read/delete probe passed, and the local `.env` upload gate is enabled. No ACLs were changed. `/health`, `/`, `/category?slug=bags`, `/category?slug=demo-fashion`, and `/products?category_id=5&q=bag` returned HTTP 200. Both Bags routes rendered seven products at the requested prices, and all seven stored image endpoints returned JPEGs with HTTP 200.

**Not run:** dependency-free or integration test suites, migrations, ordinary authenticated seller-upload flows, Apache/deployment ACL checks, concurrency/security suites, or visual browser review. The separate approved read-only schema comparison is recorded below. The local import/readback is not a production-readiness result.

## Read-only schema inventory — 2026-12-12

After explicit approval, `bin/schema-status.php` inspected `bidsquare_test` without changing it. The ledger reports migrations `001_phase3_authentication` through `008_listing_delivery_options`; 28 tables were listed and all reported `InnoDB`. The inventory alone does not verify exact schema definitions.

After separate explicit approval, `SHOW CREATE TABLE` was collected for all 28 tables, including `schema_migrations`, and compared with migrations `001`–`008`. The comparison covered columns/defaults, indexes, checks, engines, FK columns/targets/actions, and role seeds. On MariaDB 10.4.32, all expected tables were InnoDB, all eight ledger entries were present, the roles were `admin`, `buyer`, `seller`, and `support`, and there were no triggers. No discrepancy was identified. MariaDB's `JSON` alias appeared as `LONGTEXT` with JSON-validity checks, consistent with the migration definitions. No migration or test suite was run, and the database was not modified. This read-only comparison does not verify application behavior or authorize rerunning any migration.

## Latest source verification — 2026-12-07

**Executed:** PHP 8.0.30 syntax validation (`php -l`) passed for all **106 PHP files** under `app`, `bin`, `config`, `routes`, `public`, `tests`, plus `autoload.php` and `bootstrap.php`, after the source edits then present. Source read-back confirmed the migration files then present, new marketplace templates, changed prepared bindings, participant auction access, and fail-closed upload gate.

**Not executed:** dependency-free tests, service integration tests, SQL/migrations/schema inspection, HTTP/browser checks, concurrency/security tests, workers, uploads, ACL changes, service configuration, or scheduler setup. `AGENTS.md` requires explicit test authorization and separate database/external configuration approval. Syntax success does not validate SQL, runtime behavior, race handling, or rendered layout. Historical passes below do not cover the new code.

Added but unrun:

- `tests/marketplace-unit.php`, included by `tests/run.php`: exact EGP piastres and overflow/format rejection, text validation, buyer dashboard tools, and escaped notification rendering.
- `tests/integration-marketplace.php`: fixture-based service checks for checkout totals/reservations, unrelated-user/support authorization, fixed payment failure/replay/release, expiry idempotency, zero remaining stock after success, one shipment, eligible/duplicate reviews, dispute authorization/history, self-bid/minimum increment, unique finalization and 24-hour deadline, auction failure/retry, and suspended sellers.

The integration script refuses before SQL unless explicitly invoked with `--allow-test-writes`, `APP_ENV=test`, a local database host, and an explicitly dedicated database name ending `_test`. It checks all prerequisite ledger entries but assumes the documented full schema verification already happened. It never creates/migrates/drops/truncates a database. It creates randomly marked test accounts/listings/fees/orders, retains their financial/audit history, and prints their fixture IDs. Existing unrelated records are not removed. The generated fee is a synthetic **test-only** fixture, not an approved marketplace delivery rate.

Commands below are preparation only, not authorization or executed results:

```powershell
& 'C:\xampp\php\php.exe' tests\run.php
# Only after approval, full migration verification, and explicit test environment configuration:
& 'C:\xampp\php\php.exe' tests\integration-marketplace.php --allow-test-writes
```

### Remaining runtime acceptance checks

1. For a future migration, obtain separate approval, preserve data, and perform schema pre/postflight against the approved database; stop on any existing/partial mismatch. Do not rerun migrations `001`–`008` on the current database. Migration 004 can partially change an existing CHECK before adding tables: follow its extra recovery warning.
2. Explicitly authorize and run the updated dependency-free suite and service integration script. Record actual results and repair failures; do not infer that adding test source proves behavior.
3. Exercise HTTP login/session/role invalidation and every mutation with missing/wrong/valid CSRF. Try other users' product/order/case/message/notification/review IDs, arrays in scalar inputs, SQL/HTML payloads, suspended accounts, and mixed support/buyer roles. Ensure admin tools are denied to ordinary support accounts.
4. Use independent database connections/processes for simultaneous same-auction bids, bid-versus-end, duplicate finalization, competing checkouts for the last unit, payment-versus-expiry, replayed payment requests, simultaneous shipment/review insertion, and role/suspension races. Verify accepted bid sequence/current leader, exactly one winner order, product counters equal active reservations, and no duplicate terminal financial transition. A sequential script is not a concurrency test.
5. Check UTC boundaries at start/end, the exact 15-minute fixed deadline and 24-hour auction deadline, failed auction retries without extension, late finalizer processing, no-bid auctions, unsupported/oversized money/quantity totals, server-derived delivery fees, and unchanged historical snapshots.
6. Check dispute assignment races, unavailable/other-staff cases, own-order staff decisions, allowed/forbidden transitions, closed-case messages, notification recipient scope, opening/transition audit-history pairing, review eligibility/visibility, and retained financial records on suspension.
7. The local PHP development-server identity and private-storage probe were verified after explicit local approval; seven images were stored and served successfully without ACL changes. Before Apache/deployment uploads, establish that runtime identity, separately approve/apply/verify the storage ACL plan, then test upload byte/dimension/content/count/path limits, concurrent fifth/sixth images, private access, and executable denial.
8. With approved active test fees and a running approved test server, review complete visitor/buyer/seller/support/admin workflows on narrow and wide screens, keyboard focus/forms, local-time displays with JavaScript on/off, pagination, inaccessible historical links, validation recovery, and actual HTTP error/caching/security headers. No responsive rendering result is claimed from source/CSS inspection.
9. After separately approved worker/scheduler setup, verify bounded batches clear due records with no browser requests, repeated worker execution is harmless, failures use private scrubbed logs, and operational status is recorded. Production reset delivery/real payments remain disabled by scope.

Tests run with the installed PHP 8.0.30 CLI at `C:\xampp\php\php.exe`. Unit and filesystem tests use isolated temporary directories and do not connect to or modify a database.

## Historical dependency-free verification before the latest source changes

Run:

```powershell
& 'C:\xampp\php\php.exe' tests\run.php
```

Executed on 2026-12-07 after Phase 4 source changes: **31 passed, 0 failed**. Foundation unit/component tests cover routing, method handling, bounded request bodies, safe errors, escaping, configuration, environment precedence, and log retention. Authentication unit/filesystem/source tests cover password hash APIs, email normalization, no-file reset delivery over a noninteractive pipe, production reset-delivery rejection, rate-limit bucket/policy decisions and cleanup boundaries, stale credential/auth-version comparisons, target invalidation after role changes, serialized admin-role mutation ordering, logout ordering when audit/logging fails, migration ledger/static fail-fast properties, role middleware decisions with synthetic attributes, session-ID shape, and no-store rendered responses. Marketplace tests inspect real image fixtures for MIME, format, size, and dimension handling, verify service authorization renders generic 403 output, and assert catalog route/storage wiring. These tests do not exercise catalog SQL, concurrent category edits, upload moves, or moderation against MariaDB.

These are not MariaDB integration tests. The rate-limit cases verify pure policy helpers only; they do not prove SQL locking, cleanup races, or audit throttling against concurrent database connections. Role invalidation and admin serialization checks inspect source and pure helpers; they do not execute role grants/revocations. The migration source assertion is not SQL parsing or schema verification.

PHP lint across project source and test files:

```powershell
$phpExe = 'C:\xampp\php\php.exe'
rg --files -g '*.php' | ForEach-Object {
    & $phpExe -l $_
    if ($LASTEXITCODE -ne 0) { throw "PHP syntax check failed: $_" }
}
```

Executed on 2026-12-07: all 76 project PHP files passed `php -l` under PHP 8.0.30.

## Database-dependent tests

Phase 3.3 preflight executed on 2026-12-07. MariaDB was not started. TCP to `127.0.0.1:3306` was not accepting connections; no matching running MariaDB/MySQL process or Windows service was found. The project `.env` file is absent, and the application defaults to database name `bidsquare`, which is not an explicitly dedicated test database. No database was created, selected, migrated, or modified; no SQL was executed. Database integration testing stopped at preflight as required.

The following remain **unverified**: MariaDB version from a running server; migration application and schema inspection; registration/duplicate-email persistence and transaction rollback; login success/failure and concurrent reset-versus-rehash; database-backed session regeneration, logout deletion, role-version invalidation and parallel sessions; CSRF over actual HTTP; persistent rate-limit bucket creation, blocked-IP behavior, bounded cleanup and audit throttling under concurrent database connections; role grant/revoke and concurrent first-admin safety; stored suspended-account behavior; reset expiry/reuse under concurrency; and SQL-injection probes. Run only against an explicitly dedicated test database after reviewing the migration, following `database/migrations/README.md`. Do not point tests at a personal or unrelated database.

Before resuming database tests, an administrator must make MariaDB available without having this review start it, provide credentials in an untracked project `.env` with `DB_NAME=bidsquare_test`, and confirm that this is a dedicated empty test database approved for the one-time migration. If the database does not exist, obtain explicit approval before creating it. Back up the dedicated database before migration; follow the documented partial-application stop/recovery procedure. Do not substitute the default `bidsquare` database.

## Required database integration plan

1. With explicit approval, provision a dedicated empty `bidsquare_test` database. Verify `SELECT DATABASE()` before importing. Back it up and use uniquely suffixed test emails. Never drop or truncate the database as part of the suite.
2. On a newly approved dedicated database only, apply the migration once and compare `SHOW CREATE TABLE` for all seven identity/support tables; inspect indexes, foreign keys, checks, collations, and role seeds. The current `bidsquare_test` already records migration 001 and must not be migrated again.
3. Test registration, duplicate and case-normalized email conflicts, stored password hashes, buyer-only role, audit events, rollback, and concurrent duplicate registration.
4. Test valid/invalid/suspended login, generic responses, rehash, reset racing with a stale login, session ID rotation, strict-mode invalid IDs, cookie flags, 30-minute expiry, logout cookie/session-row deletion, and parallel requests on the same session.
5. Submit missing, wrong, and valid CSRF tokens to each state-changing route: register, login, logout, forgot/reset password, and admin role changes.
6. Test rate limits across changed sessions, many emails from one blocked IP, multiple IPs for one email, success/recovery semantics, expiry boundaries, repeated blocked attempts, cleanup batch limits, and simultaneous claims. Confirm no email bucket is created after the IP bucket blocks and no active deadline slides.
7. Test role grant and revoke in transactions, `auth_version` bump only for a changed target, acting-admin session preservation when target differs, stale target-session rejection, last-admin protection, audit events, and simultaneous first-admin provisioning.
8. Test reset token hash-only persistence, local web path creates no token, interactive CLI-only delivery, production no-token behavior, 30-minute boundary, single-use and concurrent redemption, and `auth_version` invalidation.
9. Remove only the unique test rows created by the suite in FK-safe order, preserving the migration ledger and schema for repeatable test runs. Record the exact DB version and observed results.

The pre-existing Phase 2.2 verification was 17 passed, 0 failed under PHP 8.0.30; its historical HTTP and ACL checks are documented in the prior project record. No ACLs were changed. General Apache/deployment ACL remediation remains pending.

## Phase 4 verification limits

The approved read-only comparison found no schema discrepancy between the current 28-table `bidsquare_test` schema and migrations `001`–`008`. It does not establish migration execution safety on another database or complete seller/admin integration behavior. The local image import and HTTP reads were verified, but normal authenticated seller uploads and category concurrency were not. Apache/deployment storage ACL remediation remains pending. Do not treat the historical 31 dependency-free tests or this catalog smoke check as Phase 4 approval.

The user selected a provisional development delivery-fee table that must remain inactive. No production delivery regions or rates were supplied; checkout must fail closed until approved rates are configured. No fee has been activated or used in an order.
