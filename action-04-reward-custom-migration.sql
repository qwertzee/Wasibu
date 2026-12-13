-- Action 04 additive follow-up for custom rewards and merchandise.
-- Apply manually after action-04-reward-redemption-migration.sql.
-- Existing menu rewards and claims remain unchanged.

ALTER TABLE reward_catalog
    MODIFY COLUMN product_id INT UNSIGNED NULL,
    ADD COLUMN reward_type ENUM('menu','custom') NOT NULL DEFAULT 'menu' AFTER name,
    ADD COLUMN image_path VARCHAR(255) DEFAULT NULL AFTER variant_id,
    ADD COLUMN stock_quantity INT UNSIGNED DEFAULT NULL AFTER image_path;

ALTER TABLE reward_claims
    MODIFY COLUMN product_id INT UNSIGNED NULL,
    ADD COLUMN reward_type ENUM('menu','custom') NOT NULL DEFAULT 'menu' AFTER reward_id,
    ADD COLUMN stock_quantity INT UNSIGNED DEFAULT NULL AFTER points_required;

ALTER TABLE stock_mutations
    MODIFY COLUMN product_id INT UNSIGNED NULL,
    ADD COLUMN reward_claim_id BIGINT UNSIGNED NULL AFTER order_id,
    ADD KEY idx_action04_stock_mutation_claim (reward_claim_id),
    ADD CONSTRAINT fk_action04_stock_mutation_claim
        FOREIGN KEY (reward_claim_id) REFERENCES reward_claims (id)
        ON UPDATE CASCADE ON DELETE RESTRICT;
