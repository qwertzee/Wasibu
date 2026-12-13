-- Action 02 additive migration for WASIBU.
-- Run manually in XAMPP MySQL/MariaDB. No existing data or transaction history is modified.

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS min_stock INT UNSIGNED NOT NULL DEFAULT 5 AFTER stock;

CREATE TABLE IF NOT EXISTS articles (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    title VARCHAR(180) NOT NULL,
    slug VARCHAR(190) NOT NULL,
    category VARCHAR(100) NOT NULL,
    excerpt VARCHAR(500) NOT NULL,
    content MEDIUMTEXT NOT NULL,
    thumbnail VARCHAR(255) DEFAULT NULL,
    status ENUM('draft','published') NOT NULL DEFAULT 'draft',
    published_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_articles_slug (slug),
    KEY idx_articles_status_published (status, published_at),
    KEY idx_articles_category (category)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stock_mutations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    variant_id INT UNSIGNED DEFAULT NULL,
    mutation_type ENUM('Restock','Penjualan reguler','Penjualan paket/promo','Penyesuaian stok','Pengembalian stok') NOT NULL,
    quantity_change INT NOT NULL,
    stock_before INT NOT NULL,
    stock_after INT NOT NULL,
    reason_text VARCHAR(255) DEFAULT NULL,
    order_id BIGINT UNSIGNED DEFAULT NULL,
    admin_id INT UNSIGNED DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_stock_mutations_product (product_id),
    KEY idx_stock_mutations_type (mutation_type),
    KEY idx_stock_mutations_created (created_at),
    KEY idx_stock_mutations_order (order_id),
    CONSTRAINT fk_stock_mutations_product FOREIGN KEY (product_id)
        REFERENCES products (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_stock_mutations_variant FOREIGN KEY (variant_id)
        REFERENCES product_variants (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_stock_mutations_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS order_stock_deductions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    event_type VARCHAR(30) NOT NULL DEFAULT 'payment_confirmation',
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_order_stock_event (order_id, event_type),
    CONSTRAINT fk_order_stock_deduction_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
