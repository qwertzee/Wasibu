-- Additive promo ordering support. Review and run manually with the project database.
ALTER TABLE promos
    ADD COLUMN promo_price DECIMAL(12,2) NULL AFTER menu_text,
    ADD COLUMN active_weekdays VARCHAR(20) NULL AFTER promo_price;

ALTER TABLE promo_products
    ADD COLUMN quantity INT UNSIGNED NOT NULL DEFAULT 1 AFTER product_id;

ALTER TABLE order_items
    ADD COLUMN promo_id INT UNSIGNED NULL AFTER variant_id,
    ADD COLUMN promo_name_snapshot VARCHAR(150) NULL AFTER promo_id,
    ADD KEY idx_order_items_promo_id (promo_id);

