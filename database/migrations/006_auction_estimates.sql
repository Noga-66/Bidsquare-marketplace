-- Optional pre-auction estimate range for auction listings (EGP, display only; does not affect bids).
-- Apply only after migration 005 is verified on the dedicated BidSquare database.
-- MariaDB DDL commits statements individually; this migration is not atomic.

ALTER TABLE auctions
    ADD COLUMN estimate_low DECIMAL(12,2) NULL AFTER minimum_increment,
    ADD COLUMN estimate_high DECIMAL(12,2) NULL AFTER estimate_low,
    ADD CONSTRAINT chk_auctions_estimate CHECK (
        (estimate_low IS NULL AND estimate_high IS NULL)
        OR (estimate_low >= 0 AND estimate_high >= estimate_low)
    );

INSERT INTO schema_migrations (migration_id, applied_at)
VALUES ('006_auction_estimates', UTC_TIMESTAMP());
