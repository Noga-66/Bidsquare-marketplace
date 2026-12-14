-- Product attributes (style, period, material, designer) used for filtering and listing details.
-- Apply only after migration 006 is verified on the dedicated BidSquare database.
-- MariaDB DDL commits statements individually; this migration is not atomic.

CREATE TABLE product_attributes (
    product_id BIGINT UNSIGNED NOT NULL,
    attribute_key VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attribute_value VARCHAR(80) NOT NULL,
    PRIMARY KEY (product_id, attribute_key),
    KEY idx_product_attributes_filter (attribute_key, attribute_value, product_id),
    CONSTRAINT fk_product_attributes_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON UPDATE RESTRICT ON DELETE CASCADE,
    CONSTRAINT chk_product_attributes_key CHECK (attribute_key IN ('style', 'period', 'material', 'designer')),
    CONSTRAINT chk_product_attributes_value CHECK (CHAR_LENGTH(attribute_value) BETWEEN 1 AND 80)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (migration_id, applied_at)
VALUES ('007_product_attributes', UTC_TIMESTAMP());
