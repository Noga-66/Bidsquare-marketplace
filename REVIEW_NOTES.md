# Website and purchase review

## Whole-project review and repairs - 2026-12-13

This latest review fixed and verified these additional defects:

| Confirmed problem | Resulting behavior |
| --- | --- |
| Revoking seller membership left approved listings and open auctions purchasable. Transactions could read an old role snapshot after waiting. | Revocation suspends listings/cancels auctions, invalidates sessions, audits the action and notifies current bidders without deleting bids, orders or reservations. Public and commerce boundaries check seller membership; transaction membership reads use current locked rows. Granting seller again does not reopen old listings/auctions. |
| Auction setup/reschedule/edit/archive could use a clock captured before a row/category lock wait. | Recheck the database UTC clock after relevant locks and reject changes when the original or proposed start has passed. Three independent-process lock-wait regressions passed. |
| Category descriptions used byte limits, malformed optional values silently detached/reset fields, and malformed toggles could disable a category. | Accept valid Unicode within schema character limits; reject invalid UTF-8/arrays/status/position values before persistence. Form limits match 120/500 characters. |
| Product attributes required undeclared mbstring and malformed attributes/delivery values could silently replace saved values. | Count validated Unicode with PCRE and reject malformed edits. The dependency-free suite passes with `mb_strlen` disabled for that CLI process. |
| Unknown login accounts generated an extra password hash per request, exposing a systematic timing difference. | Verify a public sentinel hash at the runtime's default bcrypt cost without generating it per request. This removes that extra cost; it is not a claim of perfectly constant request timing. |
| Full final pages offered empty Next destinations; missing image responses could be cached. | Bid history uses actual totals, messages/list pages use lookahead flags, and missing image responses use `no-store`. |

Current final applicable runs: **355 checks passed, zero failed**, with **one safely skipped maintenance lifecycle scenario**. Both real Chrome suites passed, including complete fixed/auction buying flows and actual `pageshow.persisted=true` Back navigation. All 152 PHP files passed lint; five PowerShell scripts parsed. Read-only schema verification matched migrations 001-008/28 tables, and original-row fingerprints matched in 16 tracked business tables. Full scope, markers, the failed initial browser-launch attempts and remaining execution limits are recorded at the top of `TESTING.md`.

The current worker test refused global lifecycle execution because unrelated work could enter its time window. Historical successful lifecycle execution below must not be mistaken for a new run. Enabled uploads/host runtime/HTTPS/permissions/scheduling/backups, real provider integrations and owner-supplied delivery/legal facts remain open. Some catalog/admin mutations roll back a deadlock safely but do not retry it, so a conflicting operation may return a generic error. Non-profile forms can still lose entered text after validation errors. No migration, persistent environment/configuration/ACL change or publication occurred.

## Authorized runtime verification - 2026-12-13

After the user requested all tests, **295 cases/checks passed with zero failures or skipped cases in their final runs**: unit/template 53, service integration 31, concurrent services 22, marketplace HTTP 55, security 36, auction alerts 36, reset HTTP 16, HTTP boundaries 13, Chrome UI/JavaScript 22 and maintenance CLI/lifecycle 11. All 145 PHP files passed lint; four PowerShell scripts parsed. Read-only schema verification matched eight migrations and 28 tables. Detailed commands, scope and limitations are in `TESTING.md`.

Testing found and repaired an actual filter JavaScript selector mismatch: handlers now target the rendered `form#catalog-filters`, restoring loading and `pageshow` recovery. Stale template/checkout test expectations were also corrected. Database checks confirmed fixed-price cards precede auctions before pagination; browser fixtures verified compact cards and bid placement below the price.

Marked fixtures were cleaned up while retaining financial/audit history. Final fingerprints confirmed original rows unchanged in the 16 tracked business tables (only account ID/status/auth version for users). No migration, `.env`, ACL, scheduler or external service configuration changed. Temporary test processes stopped. This is scoped local verification, not proof that the entire database is unchanged or the application has no remaining defects.

Remaining work: ordinary enabled uploads and Apache/deployment permissions/body limits; complete browser purchase journeys and real back/forward-cache behavior; maintenance scheduling/unattended operation, HTTPS and backups; approved delivery fees and operator-supplied contact/legal content. The real maintenance CLI completed all three stages on guarded fixtures and performed no additional work on replay; global-call verification assumes an exclusive test window. Existing payment/reset-provider/pickup limitations and the form/pagination improvements below remain open. Historical pending-test statements below describe the earlier source-only reviews; this entry supersedes them where the executed suites provide coverage.

## Full source review and repairs - 2026-12-13

Reviewed the existing application across authentication/session/reset flows, routing/request handling, catalog and seller tools, cart/checkout/payment/expiry, auctions, reviews/saved searches, disputes, administration, uploads, and user/setup documentation. Independent source reviews checked the changes across these areas. This is a source review, not a claim that the site is free of bugs or ready for production.

| Confirmed problem | Repair |
| --- | --- |
| Multipart input could receive the upload limit on unrelated routes, and PHP may consume multipart bytes before the raw-input reader can inspect them. | Reserve the larger limit for POST `/products/images/add`; reject missing/invalid/oversized length and Transfer-Encoding with generic 413, retain bounded raw reads, and close the stream. Actual-byte/framing enforcement before PHP remains a deployment requirement. |
| Password recovery offered a send form despite disabled delivery; reset validation replaced the page and lost its fragment token. | Show truthful unavailable guidance with a help link. Reset submits JSON, requires matching confirmation, retains the token in the existing page for validation retries, and clears it on success. Delivery/token creation requires the local interactive CLI adapter. |
| HEAD requests to GET routes returned 405 or could include an error body. | Provide GET fallback and HEAD in Allow; strip response bodies at router/application/startup-error boundaries. |
| Malformed auction form fields could produce array-to-string warnings and HTTP 500 during error recovery. | Restore string fields only and use HTTP 422 for validation responses. |
| Payment/address processing could pass its first deadline check, wait for a seller/region lock, then proceed after expiry. | Recheck the unchanged deadline after those lock waits. Runtime/concurrency verification is pending. |
| Replies in case conversations above 100 messages redirected to the first page, making the reply appear missing. Staff controls offered changes before claiming a case. | Redirect to the committed reply's page; derive claim/status controls from persisted roles, assignment, participants, and case state. |
| Saved searches silently discarded filters above 200 bytes, including valid Unicode keywords. | Preserve valid Unicode filters and normalize keywords to the catalog's 100-character limit; reject malformed inputs. |
| Seller review pagination linked to an empty page at exact multiples of 30; filter submission could stay disabled after browser Back. | Calculate/clamp review pages; restore the submit button on pageshow. |
| Missing jewelry categories showed unrelated catalog results; home Favourite/Trending labels did not match the selected data. | Return 404 for unavailable category context, label public fixed listings Buy-now picks, and rank trending auctions by bids. |
| Profile validation discarded entered values; malformed optional delivery IDs could create a new region or clear the profile default. | Re-render the filled profile with an inline error; validate optional region IDs and administration active/inactive status explicitly. |
| Sold-out fixed listings could not be edited without inventing positive stock, despite the schema allowing zero. | Accept zero fixed stock in the service/form while preserving reservation bounds and exactly one unit for auctions. |
| Missing fileinfo support referenced an unimported RuntimeException class. | Resolve the intended exception so the existing generic error handler can handle missing image-inspection support. |
| Website workflow guidance existed primarily in repository documentation. | Add public `/help`, linked from the footer and account recovery, covering actual buying/selling/review/case flows without a fabricated contact channel or payment provider. |
| Setup documentation stopped at migration 005 and the README still said schema comparison was pending. | Document all eight required migrations and the previously recorded local comparison, with an explicit prohibition on rerunning them. |

Verification: PHP 8.0.30 syntax validation passed for all 137 PHP files, followed by syntax validation of the final stock-form edits. JavaScript changes were inspected as source only. No tests, HTTP/browser checks, SQL, migrations, uploads, environment edits, services, scheduled tasks, or ACL changes ran in this review. Existing compact cards and buy-now-before-auction ordering are preserved.

### Remaining work, in priority order

1. **Verify actual workflows:** authorized integration/HTTP/security/concurrency/browser checks against an approved dedicated test setup. Cover last-unit checkout, bid/payment/expiry races, session invalidation, CSRF/ownership, malformed multipart, reset retry, and keyboard/mobile flows. PHP lint cannot establish these behaviors.
2. **Verify operational setup:** approved active delivery fees, bounded maintenance scheduling/observability, backups and restore procedure, HTTPS, and deployment upload identity/ACL/body limits. This review did not inspect current database contents or machine settings; earlier environment records may be historical.
3. **Finish deployment-specific website content:** actual operator contact/support channel, privacy terms, sale/return policy and site ownership information. These require owner-supplied facts and policies; `/help` explains implemented behavior without inventing them.
4. **Improve remaining forms and pagination:** preserve submitted text after validation in shipment/review/case/admin forms; list pages still use a full-page heuristic for Next in some order/case/admin lists. Those can lead to an empty last page. Seller review pagination is fixed; the broader list pagination remains follow-up work.
5. **Optional scope expansion:** an approved reset-message provider and real payment/refund/pickup workflows. Current payment is deliberately simulated; case resolution records a decision and does not refund money. These are not silently activated by a source review.

## Source continuation — 2026-12-13

- New buyers retain their selected checkout or auction when they choose to register from sign-in, including validation errors and the return to sign-in. Both request methods apply the existing local destination allowlist. PHP lint passed for the three authentication files; no runtime tests ran.
- Ending-soon alert selection now skips audiences already fully notified before applying the batch limit, allowing later auctions to progress. Notification delivery locks and rechecks each auction, filters unavailable listings/sellers/categories and inactive recipients, and deduplicates watchers who also bid. Concurrent delivery and rollback still require MariaDB verification.
- Uploaded seller images now appear in the bidding page using the existing public listing/image checks and gallery styles. Participant access to historical auctions does not expose private uploads.
- Saved searches retain the current seller and condition, which were previously omitted by the form.
- Administrators can inspect submitted photos, attributes, delivery choice, and auction terms before approving a listing. Image inspection requires a persisted active administrator and current pending-review listing; the route uses private, nonstored responses.

PHP 8.0.30 lint passed for all nine changed PHP files. No tests, SQL, HTTP/browser checks, uploads, environment/ACL changes, services, workers, or scheduled tasks ran. Alert acceptance scenarios are prepared in `tests/fixtures/auction-alert-cases.md`. Approved delivery fees and runtime/deployment verification remain open.

## Prior source review — 2026-12-12

Source repairs cover browsing, sign-in, favorites, listing submission, auctions, checkout, and order recovery. No database contents or environment settings changed during this review.

| Problem | Source repair |
| --- | --- |
| Signed-in users were sent to sign-in from favorite buttons; the homepage did not load their session. | Public pages now load the necessary session and pass persisted account/CSRF context into cards and navigation. |
| The catalog filter form wrapped favorite forms, producing invalid nested forms. | Filters have their own form; sorting and page-size controls explicitly reference it. Category, seller, condition, and feed choices are retained. |
| Account and browsing links disappeared on small screens; the header always offered sign-in. | Navigation remains available and signed-in pages show account/sign-out controls. Visual browser verification is pending. |
| An anonymous buyer lost their selected checkout after signing in. | A strict local destination allowlist preserves checkout/product ID through login. External URLs, extra parameters, arrays, and malformed IDs are rejected. |
| Homepage auction/fixed sections could appear empty when the newest page contained only the other type. | Each section queries its own listing type. |
| Failed listing edits discarded entered text; creating an auction depended on JavaScript clearing the required fixed price. | Valid string inputs survive HTTP 422 responses; native forms can create auction drafts without JavaScript. |
| Pickup-only eligibility was read before checkout's transaction. | It is now checked on the locked product row with price, seller, and stock validation. |
| Checkout offered quantities above currently available stock or a seller's own product. | Displayed quantities are capped, empty stock has a clear state, and self-checkout is rejected. Services remain authoritative. |
| Phone fields accepted punctuation without digits. | Checkout/profile phone numbers require at least eight actual digits while retaining the supported formatting. |
| Closed fixed orders offered little recovery guidance. | Failed/expired orders explain released reservations and link buyers to listings for a new checkout. Auction expiry explains the original deadline. |
| Auction updates counted only the first history page and showed stale recent bids. | Total count and newest ten bids are fetched independently; live updates preserve the selected history page and work from an empty list. |
| Scheduled auction controls could appear open before the start and would not become enabled correctly. | Server-time eligibility controls bidding; countdowns distinguish the start from the end; controls respond to live state. |
| Finalization could make participant live updates return a public 404. | The state endpoint now permits the same authenticated participant history access as the auction page. |
| Invalid estimate values could silently clear both estimates. | Optional estimates must be valid amounts or empty, with both endpoints and ordered bounds. |
| Pickup-only auctions could accept bids even though winner checkout requires delivery. | Listing, setup, approval, and bid services reject this unsupported combination. Existing records are retained. Fixed pickup listings explicitly state that online checkout is unavailable; orders for listings marked `both` use delivery. |
| Seller image previews used public caching; support dashboard totals included inaccessible cases. | Previews use `private, no-store`; case totals follow the case-list access scope. |

## Verification and open work

- All 117 PHP files passed `php -l` with PHP 8.0.30. No test suite, SQL, HTTP, or browser check ran during this review, in accordance with the project's explicit execution boundary. JavaScript changes were reviewed as source only.
- Checkout still requires an approved active Egyptian delivery fee schedule. Existing documentation requires provisional development fees to remain inactive; this review does not activate or invent rates.
- Payments are an academic simulation. Real payments, provider delivery of password-reset messages, and pickup order/fulfillment flows are not implemented.
- The maintenance worker must be configured separately. Current lazy cleanup targets orders reserving the selected products, processing at most twenty affected expired orders per request. If more remain, checkout asks the buyer to reload; unrelated expired orders cannot consume that cleanup allowance. No worker or scheduler was run/configured here.
- Database integration, CSRF/ownership HTTP checks, simultaneous purchases/bids/payment-versus-expiry, and mobile/desktop browser verification remain required before readiness can be claimed. Historical schema comparison and the locally approved upload exception do not establish Apache/deployment storage readiness.

## Next runtime checks (not executed)

Once test execution is explicitly requested and the required test-data writes are approved, verify anonymous checkout → sign-in → same product checkout; favorites/filtering with JavaScript on and off; approved test-fee totals; last-unit reservation races; fixed payment success/failure/replay/expiry; auction start/end and histories above 100 bids; winner delivery confirmation and retry before the original deadline; and one shipment plus delivery confirmation. Preserve existing financial history and do not rerun migrations on the current database.
