# Ending-soon auction alert acceptance cases

Prepared on 2026-12-13. The executable `tests/auction-alerts.php` passed **36 assertions,
zero skipped, exit 0** on 2026-12-13 against PHP 8.0.30 and the already verified local
MariaDB test database. These cases supplement the service, security, and concurrency
acceptance gates in `TESTING.md`.

The user authorized all tests and marked fixture writes in the existing test database.
That execution used unique marker `alerts_eb8e1634d5110508`. Targeted delivery checks
called only the per-auction method for newly created fixture IDs. Public batch checks
ran only after an equivalent read-only selector found no pending nonfixture auction
candidates immediately before each invocation. No unrelated worker/browser mutations
were assumed during that guarded run. A new unrelated candidate could appear between
the preflight and global call, so this guard is not transaction isolation; future runs
must preserve the same exclusive test window or use a separately approved isolated
database. If the guard finds an unrelated candidate, batch checks skip and targeted
fixture checks continue.

The 36 assertions cover bounded batch progress, exact payloads, watcher/bidder
deduplication, read/replay behavior, late watchers, inactive recipients/sellers,
nonpublic product states, terminal auction states, expiry/window/pickup exclusions,
category ancestry, scheduled auctions, two independent callers with observed lock
waits, eligibility rechecks after waiting, and a recipient lock wait crossing expiry.
A local test-only PDO statement subclass injected failure on the second notification
insert; rollback removed the first insert and retry delivered once to both recipients.
No triggers, schema changes, or production injection hooks were added.

Fixture references: users 71–76, categories 28–29, products 263–276, auctions 32–45.
Cleanup archived those products, cancelled their remaining active/scheduled auctions,
and disabled both categories while retaining notification/bid/audit history. No
scheduler, deployment configuration, or full maintenance worker was run by this suite.

## Required isolated environment

`AuctionService::notifyEndingSoon()` selects auctions across the configured
database. It does not accept a fixture scope. Do not invoke it unguarded against the
populated local `bidsquare_test` catalog: it could create notifications for unrelated
users and change the expected batch order. The reviewed executable implements the
guarded exception documented above for the explicitly authorized existing test runtime.

Obtain explicit approval for test execution and test-data writes, and use a
separately approved, isolated local test dataset with verified migrations
`001`–`008`, `APP_ENV=test`, and a dedicated database name ending `_test`.
Provisioning or migrating another database requires separate approval; this
document does not authorize or perform either action. Confirm the selected
database before any fixture writes. Prevent other applications, scheduled
workers, and browser requests from changing that dataset during the cases.

Use uniquely marked accounts, products, auctions, bids, watches, categories, and
notifications. Retain fixture IDs and resulting history. Cleanup must target
only those fixtures and preserve financial/audit references; do not drop or
truncate tables or rewrite unrelated records.

Choose a visible category name such as `Auction alert fixture <random marker>`.
The current category service excludes names beginning `Integration fixture` or
`Concurrency` from public categories, so those existing fixture naming
conventions would suppress alert candidates and invalidate these cases.

## Base fixtures and assertions

Create an active seller, active recipients, an active parent category and active
child category, and approved delivery-capable auction products. Use UTC times
with auctions already started and ending comfortably within the next hour.
Keep end times far enough away that unrelated wall-clock expiry cannot affect
assertions. Starting prices, accepted bids, and positive increments must satisfy
the normal auction rules.

Count only `auction_ending_soon` notifications matching the fixture auction ID
and recipient ID in their JSON payload and `user_id`. Verify stored payloads
contain the correct product ID and unchanged UTC end time. Service return
values count notifications inserted; the batch limit counts candidate auctions,
not recipients.

| Case | Steps | Required observation |
| --- | --- | --- |
| Bounded batch progress | Prepare at least three eligible auctions with distinct increasing end times and one awaiting recipient each. Call `notifyEndingSoon(1)` three times. | Each call inserts one notification for the next auction. Previously notified earliest auctions do not consume later batches. A fourth call inserts zero. |
| Watch and bid deduplication | One recipient both watches a product and has an accepted bid on its auction. Include another watch-only recipient and another bid-only recipient. | Each eligible recipient receives exactly one alert for that auction; the dual watcher/bidder receives one. The return value equals the three inserted notifications. |
| Repeated delivery | Call the service again after every current recipient was notified. Mark an existing alert read and call again. | No duplicate rows are inserted. Read state does not permit redelivery. |
| Late watcher | After an auction's original audience was notified, add a new active watcher while it remains eligible and call again. | Only the new watcher receives an alert. The auction becomes a candidate again without duplicating earlier recipients. |
| Inactive recipient | Make a watcher or bidder suspended/deactivated before calling. Keep a separate active recipient for the same auction. | The inactive account receives no alert; the active account still receives one. An auction with only inactive recipients does not block a later eligible auction in a batch of one. |
| Nonpublic listing | Put an otherwise eligible watched product into draft, pending review, rejected, suspended, or archived state, testing each state independently. | No alert is inserted for the nonpublic product, and it does not consume a batch ahead of an eligible auction. |
| Auction lifecycle and window | Use cancelled, unsold, awaiting-payment, sold, or ended fixture auctions; also use an auction ending at/before server UTC now and one ending more than an hour later. | None receives an ending-soon alert or blocks the eligible batch. Preserve required lifecycle fields when preparing terminal fixture states. |
| Pickup-only product | Prepare an existing fixture auction whose product is pickup-only using explicitly approved fixture setup; normal creation rules reject this combination. | No alert is inserted and the unsupported product does not block an eligible batch. |
| Inactive seller | Make a fixture seller suspended/deactivated before calling. Use isolated fixture state preparation if normal suspension also cancels the auction. | No alert is inserted for that seller's auction, including when its stored auction status still appears active. |
| Category ancestry | Independently deactivate the product category or one of its ancestors. Also prepare an eligible later auction in a separate active hierarchy. | The hidden category's auction receives no alert and does not consume the batch. The later eligible auction progresses. |
| Recheck after selection | Pause a caller after candidate selection but before its per-auction lock. In another connection, revoke listing/seller/category eligibility, cancel the auction, or move its end past the alert window. Resume the caller. | The locked eligibility check suppresses delivery. Candidate selection alone is not treated as authorization. |

Scheduled auctions may enter the ending-soon window before their start time.
Current behavior allows alerts for eligible scheduled auctions in that window;
do not assert that being scheduled or not yet started alone suppresses delivery.

## Independent-call concurrency and rollback

Use independent PHP processes and database connections calling the service
directly. Two invocations of `bin/maintenance.php` only exercise the worker's
advisory lock and do not establish the service's own serialization behavior.

1. Prepare one eligible auction with multiple awaiting recipients. Hold its
   auction row lock in a coordinator connection, start two service callers, and
   confirm both reached the contested work before releasing the lock. Both
   callers should complete within the documented retry bounds, and each
   recipient must have exactly one matching alert. The sum of their successful
   return counts must equal the number of inserted alerts.
2. Repeat with one recipient both watching and bidding, and with an already-read
   alert present for a different recipient. Both remain deduplicated under
   concurrent calls.
3. Hold a recipient lock while an alert caller waits, then allow the fixture
   auction to end before releasing it. Assert that no alert is inserted after
   the locked recipient query resumes past the auction end.
4. In the isolated test environment, use an explicitly reviewed failure-injection
   mechanism to raise a database exception after one recipient insert but
   before the per-auction transaction commits. Do not add production triggers or
   schema changes solely for this case. No notification for that auction may
   remain committed after rollback. Remove the injection and retry: every
   eligible recipient receives exactly one alert. Record any intentionally
   completed earlier auction batches separately; they may remain committed.
5. Record MariaDB/PHP versions, exact fixture IDs, observed counts, timing,
   exceptions, and any deadlock retries. Source inspection or a sequential
   replay is not a pass for these concurrent cases.

The current schema has no dedicated unique ending-soon notification key. These
cases must therefore verify the per-auction transactional serialization against
the actual MariaDB runtime before claiming duplicate prevention is proven.
