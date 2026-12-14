-- Requires 001, 002, 003. ONE TIME, non-atomic MariaDB DDL. Obtain separate approval before applying.
-- Correct the catalog invariant so successful purchases can leave zero units.
ALTER TABLE products DROP CONSTRAINT chk_products_stock;
ALTER TABLE products ADD CONSTRAINT chk_products_stock CHECK (stock_on_hand >= 0 AND reserved_quantity <= stock_on_hand);

CREATE TABLE delivery_regions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    fee DECIMAL(12,2) NOT NULL,
    is_active TINYINT NOT NULL DEFAULT 0,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_delivery_region_name (name),
    CONSTRAINT chk_delivery_fee CHECK (fee >= 0),
    CONSTRAINT chk_delivery_active CHECK (is_active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE user_profiles (
    user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
    display_name VARCHAR(100) NOT NULL,
    phone VARCHAR(30) NOT NULL,
    address VARCHAR(1000) NOT NULL,
    region_id BIGINT UNSIGNED NULL,
    updated_at DATETIME NOT NULL,
    CONSTRAINT fk_profile_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_profile_region FOREIGN KEY (region_id) REFERENCES delivery_regions(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE orders (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    buyer_id BIGINT UNSIGNED NOT NULL,
    seller_id BIGINT UNSIGNED NOT NULL,
    auction_id BIGINT UNSIGNED NULL,
    purchase_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    status VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subtotal DECIMAL(12,2) NOT NULL,
    delivery_fee DECIMAL(12,2) NOT NULL,
    total DECIMAL(12,2) NOT NULL,
    region_name VARCHAR(120) NOT NULL,
    recipient_name VARCHAR(100) NOT NULL,
    phone VARCHAR(30) NOT NULL,
    address_snapshot VARCHAR(1000) NOT NULL,
    address_confirmed TINYINT NOT NULL DEFAULT 0,
    payment_deadline_at DATETIME NOT NULL,
    paid_at DATETIME NULL,
    completed_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_order_auction (auction_id),
    UNIQUE KEY uq_order_id_auction (id, auction_id),
    UNIQUE KEY uq_order_id_type (id, purchase_type),
    UNIQUE KEY uq_order_participants (id, buyer_id, seller_id),
    KEY idx_orders_expiry (status, payment_deadline_at, id),
    KEY idx_orders_buyer (buyer_id, id),
    KEY idx_orders_seller (seller_id, id),
    CONSTRAINT fk_order_buyer FOREIGN KEY (buyer_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_order_seller FOREIGN KEY (seller_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_order_auction FOREIGN KEY (auction_id) REFERENCES auctions(id) ON DELETE RESTRICT,
    CONSTRAINT chk_order_parties CHECK (buyer_id <> seller_id),
    CONSTRAINT chk_order_amounts CHECK (subtotal >= 0 AND delivery_fee >= 0 AND total = subtotal + delivery_fee),
    CONSTRAINT chk_order_type CHECK ((purchase_type = 'fixed' AND auction_id IS NULL) OR (purchase_type = 'auction' AND auction_id IS NOT NULL)),
    CONSTRAINT chk_order_status CHECK (status IN ('pending_payment','paid','shipped','completed','payment_failed','expired')),
    CONSTRAINT chk_order_address CHECK (address_confirmed IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE order_items (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    auction_id BIGINT UNSIGNED NULL,
    purchase_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title_snapshot VARCHAR(160) NOT NULL,
    quantity INT UNSIGNED NOT NULL,
    unit_price DECIMAL(12,2) NOT NULL,
    line_total DECIMAL(12,2) NOT NULL,
    UNIQUE KEY uq_order_item_product (order_id, product_id),
    CONSTRAINT fk_item_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT fk_item_order_type FOREIGN KEY (order_id, purchase_type) REFERENCES orders(id, purchase_type) ON DELETE RESTRICT,
    CONSTRAINT fk_item_product FOREIGN KEY (product_id) REFERENCES products(id) ON DELETE RESTRICT,
    CONSTRAINT fk_item_auction_product FOREIGN KEY (auction_id, product_id) REFERENCES auctions(id, product_id) ON DELETE RESTRICT,
    CONSTRAINT fk_item_order_auction FOREIGN KEY (order_id, auction_id) REFERENCES orders(id, auction_id) ON DELETE RESTRICT,
    CONSTRAINT chk_item_fields CHECK ((purchase_type = 'fixed' AND auction_id IS NULL) OR (purchase_type = 'auction' AND auction_id IS NOT NULL AND quantity = 1)),
    CONSTRAINT chk_item_amounts CHECK (quantity > 0 AND unit_price >= 0 AND line_total = quantity * unit_price)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE stock_reservations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    product_id BIGINT UNSIGNED NOT NULL,
    purchase_type VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'fixed',
    quantity INT UNSIGNED NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_reservation_product (order_id, product_id),
    KEY idx_reservation_expiry (status, expires_at),
    CONSTRAINT fk_reservation_item FOREIGN KEY (order_id, product_id) REFERENCES order_items(order_id, product_id) ON DELETE RESTRICT,
    CONSTRAINT fk_reservation_fixed_order FOREIGN KEY (order_id, purchase_type) REFERENCES orders(id, purchase_type) ON DELETE RESTRICT,
    CONSTRAINT chk_reservation_fixed CHECK (purchase_type = 'fixed'),
    CONSTRAINT chk_reservation_quantity CHECK (quantity > 0),
    CONSTRAINT chk_reservation_status CHECK (status IN ('active','consumed','released'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE payment_attempts (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    idempotency_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    status VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL,
    completed_at DATETIME NULL,
    UNIQUE KEY uq_payment_key (order_id, idempotency_key),
    CONSTRAINT fk_payment_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT,
    CONSTRAINT chk_payment_amount CHECK (amount >= 0),
    CONSTRAINT chk_payment_status CHECK (status IN ('issued','succeeded','failed','expired'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE shipments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    order_id BIGINT UNSIGNED NOT NULL,
    carrier VARCHAR(100) NOT NULL,
    tracking_number VARCHAR(160) NOT NULL,
    shipped_at DATETIME NOT NULL,
    delivered_at DATETIME NULL,
    updated_at DATETIME NOT NULL,
    UNIQUE KEY uq_shipment_order (order_id),
    CONSTRAINT fk_shipment_order FOREIGN KEY (order_id) REFERENCES orders(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- No active fee schedule is invented. Administrator must configure approved Egyptian regions.
INSERT INTO schema_migrations (migration_id, applied_at) VALUES ('004_phase6_orders', UTC_TIMESTAMP());
