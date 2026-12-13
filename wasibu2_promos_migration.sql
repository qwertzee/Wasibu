CREATE TABLE IF NOT EXISTS promo_categories (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug VARCHAR(50) NOT NULL,
    title VARCHAR(120) NOT NULL,
    banner_path VARCHAR(255) NOT NULL,
    banner_alt VARCHAR(180) NOT NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_promo_categories_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS promos (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    legacy_key VARCHAR(80) NOT NULL,
    category_id INT UNSIGNED NOT NULL,
    title VARCHAR(150) NOT NULL,
    menu_text VARCHAR(255) DEFAULT NULL,
    description TEXT DEFAULT NULL,
    terms TEXT NOT NULL,
    image_path VARCHAR(255) NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    starts_at DATE DEFAULT NULL,
    ends_at DATE DEFAULT NULL,
    sort_order SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_promos_legacy_key (legacy_key),
    KEY idx_promos_listing (category_id, is_active, sort_order, starts_at, ends_at),
    CONSTRAINT fk_promos_category FOREIGN KEY (category_id)
        REFERENCES promo_categories (id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS promo_products (
    promo_id INT UNSIGNED NOT NULL,
    product_id INT UNSIGNED NOT NULL,
    PRIMARY KEY (promo_id, product_id),
    CONSTRAINT fk_promo_products_promo FOREIGN KEY (promo_id)
        REFERENCES promos (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_promo_products_product FOREIGN KEY (product_id)
        REFERENCES products (id) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO promo_categories (slug, title, banner_path, banner_alt, sort_order) VALUES
    ('harian', 'PROMO HARIAN WASIBU', 'assets/images/proha2.jpeg', 'Placeholder banner Promo Harian', 1),
    ('paket-hemat', 'Promo Paket Hemat', 'assets/images/hemat.jpg', 'Placeholder banner Promo Paket Hemat', 2)
ON DUPLICATE KEY UPDATE slug = VALUES(slug);

INSERT INTO promos
    (legacy_key, category_id, title, menu_text, description, terms, image_path, is_active, starts_at, ends_at, sort_order)
VALUES
    ('legacy-harian-semangat-senin',
        (SELECT id FROM promo_categories WHERE slug = 'harian'),
        'SEMANGAT SENIN',
        '1 Porsi Indomie Telur + 1 Gelas Es Teh Manis',
        NULL,
        'Syarat Promo Semangat Senin.\nKetentuan dapat diperbarui nanti.',
        'assets/images/senin.jpeg', 1, NULL, NULL, 1),
    ('legacy-harian-kamis-manis',
        (SELECT id FROM promo_categories WHERE slug = 'harian'),
        'KAMIS MANIS',
        '1 Porsi Burger dan Kentang + 1 Gelas Es Teh Manis',
        NULL,
        'Syarat Promo Kamis Manis.\nKetentuan dapat diperbarui nanti.',
        'assets/images/kamnis.jpeg', 1, NULL, NULL, 2),
    ('legacy-paket-hemat-1',
        (SELECT id FROM promo_categories WHERE slug = 'paket-hemat'),
        'PAKET KENYANG',
        'Nama menu paket pertama',
        NULL,
        'Syarat paket kenyang.\nKetentuan dapat diperbarui nanti.',
        'assets/images/kenyang.jpeg', 1, NULL, NULL, 1),
    ('legacy-paket-hemat-2',
        (SELECT id FROM promo_categories WHERE slug = 'paket-hemat'),
        'PAKET SHARING',
        'Nama menu paket kedua',
        NULL,
        'Syarat paket sharing.\nKetentuan dapat diperbarui nanti.',
        'assets/images/sharing.jpeg', 1, NULL, NULL, 2)
ON DUPLICATE KEY UPDATE legacy_key = VALUES(legacy_key);
