-- Action 04 additive migration for manual in-store reward redemption.
-- Review and apply manually. Existing reward data is preserved.

CREATE TABLE IF NOT EXISTS reward_catalog (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    name VARCHAR(150) NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    variant_id INT UNSIGNED DEFAULT NULL,
    points_required INT UNSIGNED NOT NULL,
    minimum_tier ENUM('Bronze','Silver','Gold') NOT NULL DEFAULT 'Bronze',
    is_active TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_action04_reward_catalog_active (is_active, minimum_tier, points_required),
    CONSTRAINT fk_action04_reward_catalog_product
        FOREIGN KEY (product_id) REFERENCES products (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action04_reward_catalog_variant
        FOREIGN KEY (variant_id) REFERENCES product_variants (id)
        ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reward_claims (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id BIGINT UNSIGNED NOT NULL,
    reward_id BIGINT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    variant_id INT UNSIGNED DEFAULT NULL,
    points_required INT UNSIGNED NOT NULL,
    claim_code VARCHAR(16) NOT NULL,
    status ENUM('pending','completed','cancelled') NOT NULL DEFAULT 'pending',
    idempotency_key VARCHAR(100) NOT NULL,
    completed_by INT UNSIGNED DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME DEFAULT NULL,
    cancelled_at DATETIME DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_action04_reward_claim_code (claim_code),
    UNIQUE KEY uq_action04_reward_claim_idempotency (idempotency_key),
    KEY idx_action04_reward_claim_customer_status (customer_id, status, created_at),
    KEY idx_action04_reward_claim_reward (reward_id),
    CONSTRAINT fk_action04_reward_claim_customer
        FOREIGN KEY (customer_id) REFERENCES customers (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action04_reward_claim_reward
        FOREIGN KEY (reward_id) REFERENCES reward_catalog (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action04_reward_claim_product
        FOREIGN KEY (product_id) REFERENCES products (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action04_reward_claim_variant
        FOREIGN KEY (variant_id) REFERENCES product_variants (id)
        ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action04_reward_claim_admin
        FOREIGN KEY (completed_by) REFERENCES admins (id)
        ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE reward_ledger
    MODIFY COLUMN event_type ENUM('earned','refund_reversal','reward_redemption') NOT NULL,
    ADD COLUMN reward_claim_id BIGINT UNSIGNED NULL AFTER refund_record_id,
    ADD KEY idx_action04_reward_claim (reward_claim_id),
    ADD CONSTRAINT fk_action04_reward_claim
        FOREIGN KEY (reward_claim_id) REFERENCES reward_claims (id)
        ON UPDATE CASCADE ON DELETE RESTRICT;

ALTER TABLE stock_mutations
    MODIFY COLUMN mutation_type ENUM(
        'Restock',
        'Penjualan reguler',
        'Penjualan paket/promo',
        'Penyesuaian stok',
        'Pengembalian stok',
        'Penukaran reward'
    ) NOT NULL;
