-- Seller-chosen delivery option per listing: delivery, pickup, or both.
-- Apply only after migration 007 is verified on the dedicated BidSquare database.
-- MariaDB DDL commits statements individually; this migration is not atomic.

ALTER TABLE products
    ADD COLUMN delivery_option VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'delivery' AFTER reserved_quantity,
    ADD CONSTRAINT chk_products_delivery_option CHECK (delivery_option IN ('delivery', 'pickup', 'both'));

INSERT INTO schema_migrations (migration_id, applied_at)
VALUES ('008_listing_delivery_options', UTC_TIMESTAMP());
