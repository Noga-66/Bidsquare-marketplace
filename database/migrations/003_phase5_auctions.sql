-- Phase 5 auction and notification schema.
-- Requires verified migrations 001 and 002 on an explicitly approved database.
-- MariaDB DDL commits statements individually; this migration is not atomic.

CREATE TABLE auctions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id BIGINT UNSIGNED NOT NULL,
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NOT NULL,
    starting_price DECIMAL(12,2) NOT NULL,
    current_price DECIMAL(12,2) NOT NULL,
    minimum_increment DECIMAL(12,2) NOT NULL,
    status VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'scheduled',
    winner_user_id BIGINT UNSIGNED NULL,
    finalized_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_auctions_product (product_id),
    UNIQUE KEY uq_auctions_id_product (id, product_id),
    KEY idx_auctions_status_end (status, ends_at, id),
    KEY idx_auctions_start (status, starts_at, id),
    KEY idx_auctions_winner (winner_user_id, status),
    CONSTRAINT fk_auctions_product FOREIGN KEY (product_id) REFERENCES products (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_auctions_winner FOREIGN KEY (winner_user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_auctions_dates CHECK (ends_at > starts_at),
    CONSTRAINT chk_auctions_prices CHECK (
        starting_price >= 0 AND current_price >= starting_price AND minimum_increment > 0
    ),
    CONSTRAINT chk_auctions_status CHECK (
        status IN ('scheduled', 'active', 'ended', 'unsold', 'awaiting_payment', 'sold', 'cancelled')
    ),
    CONSTRAINT chk_auctions_finalized CHECK (
        (status IN ('ended', 'unsold', 'awaiting_payment', 'sold', 'cancelled') AND finalized_at IS NOT NULL)
        OR (status IN ('scheduled', 'active') AND finalized_at IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE bids (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    auction_id BIGINT UNSIGNED NOT NULL,
    bidder_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_bids_auction_order (auction_id, id),
    KEY idx_bids_auction_leader (auction_id, amount, id),
    KEY idx_bids_bidder_created (bidder_id, created_at),
    CONSTRAINT fk_bids_auction FOREIGN KEY (auction_id) REFERENCES auctions (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_bids_bidder FOREIGN KEY (bidder_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_bids_amount CHECK (amount > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    type VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload JSON NOT NULL,
    read_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_notifications_feed (user_id, read_at, created_at, id),
    CONSTRAINT fk_notifications_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT chk_notifications_json CHECK (JSON_VALID(payload))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO schema_migrations (migration_id, applied_at)
VALUES ('003_phase5_auctions', UTC_TIMESTAMP());
