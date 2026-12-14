# Public store launch preparation - 2026-12-13

The owner chose a public store accepting real payments. No domain, hosting,
merchant account or operator/contact/shipping/return details have been supplied.
The application currently implements an academic payment simulation. Passing
local tests does not supply a real payment integration or make the demo catalog
verified merchandise. No purchase, provider signup, DNS change or publication
has been performed.

## Current facts and missing inputs

| Area | Verified locally | Required for the real store |
| --- | --- | --- |
| Application | PHP marketplace with fixed purchases, auctions, reserved inventory, orders, shipping, reviews and cases; executed suites in `TESTING.md`. | Repeat acceptance on a supported staging host and resolve production-specific failures before publication. |
| Domain/hosting | Not purchased. Local Apache serves XAMPP, not this checkout. | Owner chooses a domain and a managed host with the capabilities below. |
| HTTPS | Existing local localhost certificate expired in 2019. | Trusted certificate for the actual domain, automatic renewal, HTTP redirect and verified secure session cookies. |
| Payments | Simulation only; no card details, provider callbacks, settlement or real refunds. | Approved provider and merchant account, EGP integration, test credentials through private configuration, then authorized live activation. |
| Delivery | 27 active local trial governorate fees, EGP80-140, read from the existing test database. | Confirm actual delivery coverage, fees, timelines and return responsibility. Trial fees are not carrier quotations. |
| Catalog | Product212 stores EGP820,000.00, matching its demo importer; its image is served successfully. | Confirm actual products, price, stock, materials, condition and rights to use their images. Demo titles/prices are not appraisals. |
| Storage | Development-server exception exists; Apache account identified, but inherited development ACLs are not a hosting plan. | Host runtime identity, private storage permissions, script denial, authenticated upload and concurrent five-image limit verification. |
| Maintenance | Direct CLI fixture stages and replay passed. Existing Windows task is disabled after a database connection failure. | Host cron/service every minute, observed successful runs, failure monitoring and recovery. |
| Operator information | No actual business contact or shipping/return/privacy policy supplied. | Publish owner-approved business identity, contact and policies; choose a real account-recovery channel. |

## Hosting specification to request

Use a managed provider unless someone will maintain a server. Request a domain
whose document root can point to the project's **public/** directory while PHP
source, `.env`, logs and uploads remain outside it. A conventional cPanel plan
can work only if it permits this layout, the required settings and minute-level
cron; do not assume every shared plan does.

- A currently security-supported 64-bit PHP release, PDO MySQL, fileinfo,
  sessions and image inspection. DOM/curl are required by the acceptance tools;
  GD/WebP is optional for thumbnails. The tested PHP8.0.30 is not a hosting
  recommendation. Revalidate on the version selected by the provider.
- Maintained MariaDB/MySQL with InnoDB, transactions, the migration constraints
  and advisory locks. The local MariaDB10.4.32 baseline is out of upstream
  support. MySQL compatibility and other MariaDB versions must be tested,
  including their schema representation and locking behavior.
- Trusted TLS issuance/renewal and reliable UTC system time. If TLS terminates
  at a proxy, the provider must pass trustworthy HTTPS state to PHP; the app
  deliberately does not trust arbitrary forwarded headers.
- A dedicated database account, private environment variables/files, access to
  PHP error logs, per-site body/upload limits, sufficient private disk and a
  bounded CLI cron job every minute. Keep unrelated tenants out of storage.
- A separate staging database, automated private backups and a tested restore
  procedure. Do not expose production data through the test harnesses.

`apache/bidsquare-production.conf.example` is a provider review template with
unresolved values; it must not be pasted into an active server unreviewed.
`APACHE_DEPLOYMENT_REVIEW.md` records observed local facts and host acceptance
steps. Hosts using Nginx or another PHP handler need an equivalent reviewed
configuration. No Windows task or local certificate can verify the future host.

## Payment integration work after provider selection

The application blocks new checkout, bidding, delivery confirmation for unpaid
auction orders, simulated payment attempts and outcomes in `APP_ENV=production`.
Local/test simulation remains available for verification. This is an explicit
temporary restriction until a real provider is integrated, not a payment adapter.
A real adapter must create the
provider transaction from the persisted order's server-calculated EGP amount;
browser return URLs and submitted outcomes are never proof of payment.

1. Choose a provider whose merchant terms support the intended auction and
   marketplace model. If multiple independent sellers receive funds, determine
   the approved settlement/payout arrangement rather than assuming an ordinary
   single-merchant checkout covers it.
2. Define provider transaction/event identifiers and persisted idempotency rules.
   Prepare the required schema migration separately; do not apply it to the
   existing test database without approval and preflight.
3. Verify signed provider callbacks server-side and match merchant, amount,
   currency, order and event state. A callback replay or browser refresh must
   not consume inventory or issue a second payment again.
4. Resolve pending/failed/late-success events against the original 15-minute
   fixed reservation or 24-hour auction deadline. A late settlement after stock
   release needs a documented refund/manual reconciliation path; do not mark
   unavailable inventory sold silently.
5. Implement provider reconciliation, a reviewed refund flow and operational
   failure handling. Existing case resolution only records a decision; it does
   not perform a financial refund.
6. Run sandbox success/failure/replay/signature/amount/deadline cases, then obtain
   authorization for the concrete live configuration and controlled transaction.

No real provider adapter is claimed complete before a provider's actual API and
merchant setup are available. Do not send passwords, secret API keys or card
details in chat; configure secrets privately on the approved host.

## Release and acceptance order

1. Confirm owner inputs above and provision an approved staging target. Create
   a separate database through the documented one-time migration procedure;
   existing populated databases are never silently adopted or remigrated.
2. Deploy reviewed application source and public assets. Exclude the local
   `.env`, `storage/local-runtime`, browser profiles, logs, test fixtures,
   backups, database dumps and local demo seeding tools from the public release.
   Keep database/migration administration private. Do not copy `bidsquare_test`
   into production: it contains synthetic users, orders, fees and audit history.
3. Set private production configuration: `APP_ENV=production`,
   `APP_DEBUG=false`, real HTTPS origin, fresh private APP_KEY, restricted DB
   credentials and initially `UPLOAD_STORAGE_VERIFIED=false`. Preserve UTC
   persistence and server comparisons.
4. Verify protected paths, HTTPS, headers, cookie flags and pre-PHP request
   bounds. Approve the host's storage plan and run marked image-upload checks
   before enabling uploads for normal users.
5. Configure host maintenance with least privilege; observe at least two real
   intervals and recovery. Check database availability for the scheduler's
   identity, not only the interactive administrator.
6. Complete the chosen real payment integration and owner-approved catalog,
   delivery, contact, privacy, sale/return and recovery content. Run browser
   registration, purchase, bidding, winner payment, shipment, delivery, review
   and case journeys over staging HTTPS.
7. Record exact results, remove/disable only marked test activity, verify the
   backup/restore route, and review the final domain/configuration/content before
   publishing. Live deployment and its remaining gates are still pending.

This file is an actionable preparation record. It does not fabricate a hosting
account, payment provider, real merchandise facts or operator policies.
