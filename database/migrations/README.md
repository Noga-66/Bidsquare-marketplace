# Phase 3 migration procedure

**Current scope:** eight one-time migrations provide the complete source schema. Every migration requires separate approval, a selected dedicated database, backup, object/ledger preflight, immediate stop on error, and full schema comparison. The 2026-12-12 approved local catalog update changed demo catalog data through existing services; no migration file was executed as part of that update. A subsequent approved read-only comparison checked the existing `bidsquare_test` schema against all eight migration files and found no discrepancies. Do not rerun migrations `001`–`008`.

## Sequence and affected objects

| Version | Objects introduced/changed |
| --- | --- |
| `001_phase3_authentication` | `schema_migrations`, `users`, `roles`, `user_roles`, `password_reset_tokens`, `auth_rate_limits`, `auth_sessions`, `audit_logs`; four role names only |
| `002_marketplace_listings` | `categories`, `products`, `product_images` |
| `003_phase5_auctions` | `auctions`, `bids`, `notifications` |
| `004_phase6_orders` | Replaces `products.chk_products_stock` to permit zero stock; adds `delivery_regions`, `user_profiles`, `orders`, `order_items`, `stock_reservations`, `payment_attempts`, `shipments` |
| `005_phase8_community` | `watchlist`, `saved_searches`, `reviews`, `disputes`, `dispute_messages`, `dispute_status_history` |
| `006_auction_estimates` | Adds the optional `estimate_low` and `estimate_high` columns and range check to `auctions` |
| `007_product_attributes` | Adds `product_attributes` and its product FK, filter index, and value constraints |
| `008_listing_delivery_options` | Adds `products.delivery_option` and its allowed-value check |

Files do not create a database, users, active delivery fees, or administrator credentials. Use the numbered files as canonical schema; do not combine/rerun them as an unattended installer.

For each later migration, confirm prerequisite ledger entries **and** full table definitions. If its own ledger entry exists, do not rerun. If a new object exists without its ledger entry, stop and treat the database as partially applied/unmanaged. Never adopt a preexisting object, add a fake ledger row, drop/truncate tables, or suppress mismatches using `IF NOT EXISTS`.

**Migration 004 has an extra partial-application hazard:** dropping/recreating a CHECK changes the existing `products` table before adding new tables. Failure can leave the CHECK missing or changed. Inspect the error and `SHOW CREATE TABLE products`, plus all new objects. Absence of new tables/ledger alone does not prove it is safe to retry. Restore the approved backup or use a reviewed forward repair; never rerun automatically.

Postflight must compare columns/defaults/collations, InnoDB engine, CHECK expressions, unique/secondary indexes, composite FK columns/targets, and seeded roles against each SQL file. Use `SHOW CREATE TABLE` for every affected table. Check order/item type pairing, auction/product pairing, unique auction orders, fixed-order reservations, counter bounds, payment-key uniqueness, one shipment, review participants, and case/history states. Inventory and ledger entries alone are not verification.

After explicit SQL-inspection approval, `php bin/schema-status.php` prints a read-only inventory. It does not validate exact definitions or repair/adopt a schema. Executed on 2026-12-12 against `bidsquare_test`, it reported ledger entries `001`–`008` and 28 InnoDB tables. A subsequent separately approved comparison collected `SHOW CREATE TABLE` for all 28 tables, including `schema_migrations`, and compared them with migrations `001`–`008`: no discrepancy was identified in columns/defaults, indexes, CHECKs, engines, FK columns/targets/actions, or seeded roles. The database is MariaDB 10.4.32; it has the four expected roles and no triggers. JSON columns are represented by MariaDB as `LONGTEXT` plus JSON-validity checks, as expected from the source definitions. No migration or test suite was run, and the database was not modified. This result is specific to the current local database and is not authority to rerun or apply migrations elsewhere.

`001_phase3_authentication.sql` is a one-time migration for an explicitly selected, dedicated BidSquare database. It is not atomic: MariaDB implicitly commits DDL statements such as `CREATE TABLE`, so a failure can leave earlier tables in place. The migration creates `schema_migrations` first and records `001_phase3_authentication` only after all tables and the role seed succeed. The `CREATE TABLE` statements intentionally do not use `IF NOT EXISTS`; a preexisting or partially created table stops the script instead of being silently accepted.

## Preflight and already-applied detection

Before applying:

1. Confirm the selected connection is the intended BidSquare database (`SELECT DATABASE();`). Use a dedicated empty test database for verification.
2. Query `schema_migrations`. If `001_phase3_authentication` exists, do not re-run the SQL. Compare every Phase 3 table with the migration using `SHOW CREATE TABLE` and inspect its columns, indexes, foreign keys, and CHECK constraints through `information_schema`.
3. If the ledger is absent, check whether any of these names already exist: `users`, `roles`, `user_roles`, `password_reset_tokens`, `auth_rate_limits`, `auth_sessions`, `audit_logs`. The ledger table may also exist after a partial attempt. If any exist without the ledger record, stop: treat the database as partially applied or unmanaged and do not retry automatically.
4. Back up the dedicated database before a first application. Do not use a production or unrelated database for initial verification.

After a successful application, verify the ledger row and all seven Phase 3 tables. Compare `SHOW CREATE TABLE` output with the migration; check each declared index, FK, CHECK, collation, and seeded role. A ledger row alone does not prove the schema has not drifted.

Read-only verification queries (run only after deliberately selecting the dedicated database):

```sql
SELECT DATABASE();
SELECT migration_id, applied_at FROM schema_migrations
WHERE migration_id = '001_phase3_authentication';
SELECT table_name FROM information_schema.tables
WHERE table_schema = DATABASE()
  AND table_name IN ('users','roles','user_roles','password_reset_tokens',
                     'auth_rate_limits','auth_sessions','audit_logs')
ORDER BY table_name;
SELECT table_name, column_name, column_type, is_nullable, column_default
FROM information_schema.columns
WHERE table_schema = DATABASE()
  AND table_name IN ('users','roles','user_roles','password_reset_tokens',
                     'auth_rate_limits','auth_sessions','audit_logs')
ORDER BY table_name, ordinal_position;
SELECT table_name, index_name, non_unique, seq_in_index, column_name
FROM information_schema.statistics
WHERE table_schema = DATABASE()
  AND table_name IN ('users','roles','user_roles','password_reset_tokens',
                     'auth_rate_limits','auth_sessions','audit_logs')
ORDER BY table_name, index_name, seq_in_index;
SELECT table_name, constraint_name, constraint_type
FROM information_schema.table_constraints
WHERE constraint_schema = DATABASE()
  AND table_name IN ('users','roles','user_roles','password_reset_tokens',
                     'auth_rate_limits','auth_sessions','audit_logs')
ORDER BY table_name, constraint_type, constraint_name;
```

Also inspect `SHOW CREATE TABLE` for each table to compare FK targets, CHECK expressions, and character sets/collations. The ledger query must return exactly one row; the table query must return all seven expected names.

## Partial-application recovery

Do not drop tables or re-run the migration to “finish” a partial apply. Preserve the database and capture the error plus `SHOW CREATE TABLE` output for every existing Phase 3 object. Restore the dedicated test database from its pre-migration backup, or have a database administrator prepare and review a forward-repair migration against the observed schema. Only then retry on that dedicated database. Never modify existing user or production data as part of recovery.

The ledger provides version tracking and detects completed applications; absence of the ledger alongside any Phase 3 table detects an incomplete application. Plain `CREATE TABLE` statements prevent the SQL from silently adopting mismatched existing table definitions. Schema verification remains an explicit pre/postflight step because DDL cannot be wrapped in a transaction that rolls the whole migration back.
