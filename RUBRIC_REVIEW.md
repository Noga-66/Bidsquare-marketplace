# SW302 Mini-Project Rubric Review

Review date: 2026-12-20

This is a local university-discussion readiness estimate. It does not certify a public host or production operations.

## Revised score

| Rubric area | Evidence | Score |
| --- | --- | ---: |
| Authentication | Live registration, login/logout, reset, session rotation, stale-session rejection and deactivation were previously verified against the existing test database. | 2/2 |
| Authorization and roles | Persisted buyer, seller, support, admin and viewer boundaries, ownership checks, role changes and revoked/suspended accounts were live-tested. | 2/2 |
| MVC design | Controllers handle HTTP, services implement domain behavior, repositories persist through PDO, and PHP views render responses. The request flow is documented and source-reviewed. | 2/2 |
| Singleton | Database construction and clone/serialization/reconfiguration guards pass the dependency-free suite. | 2/2 |
| CRUD | Live account/listing mutations, saved-search operations, order/fulfillment changes and soft archive preserve history. | 4/4 |
| File upload | Real Chrome verified accepted PNGs, protected display, removal, invalid content, exact and excessive byte limits, and the server-side five-image cap. | 1/1 |
| AJAX | Real database-backed catalog search, saved-search deletion and archive update the page without replacing the document. | 4/4 |
| UI and usability | Real Chrome passed responsive, keyboard, navigation, form-recovery and commerce checks at the tested widths. | 3/3 |
| **Total local discussion estimate** | | **20/20** |

The MVC score treats the model responsibilities as the documented domain-service and repository layers. The project does not use a separate populated app/Models directory. That is a layout choice, not a missing request-model-view separation in the architecture. If the instructor explicitly requires entity classes under that exact directory, confirm that convention before the discussion.

## Current verification

The latest local runs used PHP 8.0.30 and MariaDB 10.4.32. Chrome 159.0.8154.58 is installed, but secure-sandbox automation is blocked by the managed runner.

- tests/run.php: 80 passed, 0 failed.
- Fresh final-audit runs: integration 43/43, concurrency 27/27, HTTP marketplace 116/116, security 47/47, auction alerts 36/36 with zero skips, reset HTTP 16/16, HTTP boundaries 15/15, and PHP lint 161 files.
- Historical `tests/browser-ui.ps1` run: 61 passed at 320, 390, 768 and 1366 pixels using the temporary runner accommodation; no new secure-sandbox browser pass is claimed.
- Historical `tests/browser-commerce.ps1` run: 47 passed with marked writes and successful scoped cleanup using the temporary runner accommodation; no new secure-sandbox browser pass is claimed.
- bin/verify-schema.php --verify: 28 tables matched the existing migration prefix 001-008; no migration was run.
- Previously recorded same-day live suites: integration-marketplace, concurrency-marketplace (27 assertions), http-marketplace (116 assertions), security-regressions (47), auction-alerts (36, zero skipped), reset-http (16), and HTTP boundaries (15). The maintenance-worker argument/lock checks passed; its guarded lifecycle scenario was skipped because unrelated records could enter its worker window.

The browser harnesses now use Chrome's normal sandbox and no longer expose a no-sandbox option. The managed Windows runner cannot complete this check: sandboxed headless Chrome exits during GPU initialization before a page target is available, and its `AllSigned` policy blocks unsigned PowerShell harnesses. The earlier browser runs used a temporary no-sandbox accommodation and are retained as historical functional evidence only. No application security or upload validation was relaxed; a supported signed/sandboxed runner is required for a fresh browser execution.

## Upload and AJAX evidence

The earlier PNG failure was a brittle browser assertion. Read-only inspection found earlier browser fixtures with product_image_added audit events and stored image metadata, proving those upload requests had succeeded. The prior check depended on a rendered status phrase. The harness now checks the upload flash and the persisted pending_review state.

The latest browser run verified a valid PNG upload by a seller, protected image rendering by an administrator, invalid text-file rejection, and removal. It then uploaded a valid PNG at exactly 5,000,000 bytes, displayed it through the protected image route, removed it, rejected a 5,000,001-byte upload, stored five images, and rejected a crafted sixth request while retaining exactly five images. The test inspected database metadata for exact byte size and count. No application validation changes were required.

The database-backed browser search found its dedicated approved fixture and retained the same document after replacing catalog results. Saved-search deletion removed the row and announced success without navigation. Admin archive changed only the selected inventory row in place. The shared document identity was checked after each AJAX mutation.

## Read-only review of original-row changes

The inventory baseline was captured on 2026-12-13 and stores only per-table counts, maximum IDs and aggregate SHA-256 hashes. A read-only verification still reports changed rows in products, auctions and orders. Original row counts inside the recorded ID bounds are unchanged: 230 products, 22 auctions and 46 orders. The later test rows are outside those bounds.

Read-only row and audit inspection traced the changes:

| Original rows | Observed history |
| --- | --- |
| Products 195, 205, 209 and 212 | Orders 484-487 were created after the baseline. Orders 484, 486 and 487 were paid. Product 195 is now at stock 97 after its quantity-three sale; product 209 is at 97 after its quantity-three sale; product 212 is at 92 after quantities five and two were sold. Order 485 for product 205 expired, leaving its stock at 100. |
| Auctions 6, 20 and 21 | Accepted bids 85, 84 and 86 correspond to current prices 990.00, 880.00 and 9700.00 EGP. Their row update times match the bid records. |
| Product 219, auction 14 and order 38 | The unpaid auction order expired at 2026-12-13 22:47:03 UTC. The order.expired audit entry, product archive and auction update share that timestamp. |

These are recorded marketplace operations, not unexplained test cleanup. The old fingerprint file cannot reconstruct the exact values of each row at capture time. No original record was restored, deleted or modified during this follow-up, and existing financial/audit history was preserved.

## Runtime and storage scope

The approved local PHP development server served the successful browser upload and removal flow. Its process used the current sandbox account, which has Modify access through the storage ACL. The upload gate was enabled only in the test process; .env and persistent configuration were not changed.

Read-only Apache inspection found that XAMPP Apache still serves the XAMPP welcome page and does not serve this checkout. Its current process-owner lookup was denied to the inspecting account. The private product-upload ACL still has inherited Modify entries, including unresolved SIDs. No Apache ACL or configuration change was made. Apache storage identity and access remain unverified, so the approved PHP development server is the current discussion environment.

## Discussion path

1. Explain the request path from public/index.php through routes, middleware, controller, service, repository and escaped view.
2. Show buyer-only registration, a failed login, a successful login and logout.
3. Show a role boundary and an admin role change that invalidates the affected session.
4. Create and moderate a listing, then show a protected image upload and removal.
5. Apply a catalog filter and show results change without a reload.
6. Delete a saved search and archive a listing while each page remains in place.
7. Show responsive behavior at desktop and narrow mobile widths.

Public HTTPS, a supported host, Apache storage access, unattended scheduling, backups, validated delivery quotations, real payment-provider confirmation and production reset delivery remain separate deployment/operator gates. This 20/20 estimate applies to the local university discussion.
