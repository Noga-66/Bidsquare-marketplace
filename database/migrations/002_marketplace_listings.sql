-- BidSquare marketplace catalog, listings, and image metadata.
-- Apply only after migration 001 is verified on the dedicated BidSquare database.
-- MariaDB DDL commits statements individually; this migration is not atomic.

CREATE TABLE categories (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    parent_id BIGINT UNSIGNED NULL,
    name VARCHAR(120) NOT NULL,
    slug VARCHAR(140) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    description VARCHAR(500) NULL,
    position INT UNSIGNED NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_categories_slug (slug),
    KEY idx_categories_parent_active (parent_id, is_active, position),
    CONSTRAINT fk_categories_parent FOREIGN KEY (parent_id) REFERENCES categories (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    -- MariaDB 10.4 cannot reference AUTO_INCREMENT id in a CHECK. The locked
    -- CategoryService hierarchy validation prevents self-parenting and cycles.
    CONSTRAINT chk_categories_parent_positive CHECK (parent_id IS NULL OR parent_id > 0),
    CONSTRAINT chk_categories_active CHECK (is_active IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE products (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    seller_id BIGINT UNSIGNED NOT NULL,
    category_id BIGINT UNSIGNED NOT NULL,
    title VARCHAR(160) NOT NULL,
    description TEXT NOT NULL,
    condition_label VARCHAR(60) NOT NULL,
    purchase_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'draft',
    price DECIMAL(12,2) NULL,
    stock_on_hand INT UNSIGNED NOT NULL DEFAULT 1,
    reserved_quantity INT UNSIGNED NOT NULL DEFAULT 0,
    moderation_note VARCHAR(1000) NULL,
    submitted_at DATETIME NULL,
    reviewed_at DATETIME NULL,
    reviewed_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_products_public (status, category_id, created_at, id),
    KEY idx_products_category (category_id, status, created_at, id),
    KEY idx_products_seller_status (seller_id, status, updated_at),
    KEY idx_products_reviewer (reviewed_by),
    KEY idx_products_type_status (purchase_type, status, created_at),
    KEY idx_products_fixed_price (price, created_at),
    CONSTRAINT fk_products_seller FOREIGN KEY (seller_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_products_category FOREIGN KEY (category_id) REFERENCES categories (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_products_reviewer FOREIGN KEY (reviewed_by) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_products_type CHECK (purchase_type IN ('fixed', 'auction')),
    CONSTRAINT chk_products_status CHECK (status IN ('draft', 'pending_review', 'approved', 'rejected', 'archived', 'suspended', 'sold')),
    CONSTRAINT chk_products_price CHECK (price IS NULL OR price >= 0),
    CONSTRAINT chk_products_stock CHECK (stock_on_hand > 0 AND reserved_quantity <= stock_on_hand),
    CONSTRAINT chk_products_type_fields CHECK (
        (purchase_type = 'fixed' AND price IS NOT NULL)
        OR (purchase_type = 'auction' AND price IS NULL AND stock_on_hand = 1 AND reserved_quantity = 0)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_images (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id BIGINT UNSIGNED NOT NULL,
    stored_name VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    position TINYINT UNSIGNED NOT NULL,
    mime_type VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    byte_size INT UNSIGNED NOT NULL,
    width SMALLINT UNSIGNED NOT NULL,
    height SMALLINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_product_images_stored_name (stored_name),
    UNIQUE KEY uq_product_images_position (product_id, position),
    KEY idx_product_images_product (product_id, position),
    CONSTRAINT fk_product_images_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON UPDATE RESTRICT ON DELETE CASCADE,
    CONSTRAINT chk_product_images_position CHECK (position BETWEEN 1 AND 5),
    CONSTRAINT chk_product_images_mime CHECK (mime_type IN ('image/jpeg', 'image/png', 'image/webp')),
    CONSTRAINT chk_product_images_size CHECK (byte_size BETWEEN 1 AND 5000000),
    CONSTRAINT chk_product_images_dimensions CHECK (width BETWEEN 1 AND 4000 AND height BETWEEN 1 AND 4000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (migration_id, applied_at)
VALUES ('002_marketplace_listings', UTC_TIMESTAMP());
