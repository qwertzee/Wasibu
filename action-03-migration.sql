-- Action 03 additive schema for CRM, Rewards, support, refunds, and notifications.
-- Apply manually after reviewing. This migration does not rewrite existing orders
-- or award points for historical transactions.

CREATE TABLE IF NOT EXISTS reward_settings (
    id TINYINT UNSIGNED NOT NULL,
    rupiah_per_point INT UNSIGNED NOT NULL DEFAULT 10000,
    silver_min_points INT UNSIGNED NOT NULL DEFAULT 50,
    gold_min_points INT UNSIGNED NOT NULL DEFAULT 150,
    program_started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_by INT UNSIGNED DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    CONSTRAINT fk_action03_reward_settings_admin FOREIGN KEY (updated_by)
        REFERENCES admins (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO reward_settings (id, rupiah_per_point, silver_min_points, gold_min_points)
VALUES (1, 10000, 50, 150)
ON DUPLICATE KEY UPDATE id = VALUES(id);

CREATE TABLE IF NOT EXISTS customer_complaints (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id BIGINT UNSIGNED NOT NULL,
    order_item_id BIGINT UNSIGNED DEFAULT NULL,
    customer_id BIGINT UNSIGNED DEFAULT NULL,
    guest_token_hash CHAR(64) DEFAULT NULL,
    affected_quantity INT UNSIGNED DEFAULT NULL,
    category ENUM('incorrect_order','missing_item','food_quality','payment_issue','other') NOT NULL,
    description TEXT NOT NULL,
    idempotency_key CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_action03_complaint_idempotency (idempotency_key),
    KEY idx_action03_complaints_order (order_id, created_at),
    KEY idx_action03_complaints_customer (customer_id, created_at),
    KEY idx_action03_complaints_guest (guest_token_hash, created_at),
    CONSTRAINT fk_action03_complaints_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action03_complaints_item FOREIGN KEY (order_item_id)
        REFERENCES order_items (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action03_complaints_customer FOREIGN KEY (customer_id)
        REFERENCES customers (id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS complaint_rma (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    complaint_id BIGINT UNSIGNED NOT NULL,
    requested_resolution ENUM('replacement','refund','other') NOT NULL,
    approved_resolution ENUM('replacement','refund','other') DEFAULT NULL,
    approved_refund_amount DECIMAL(12,2) DEFAULT NULL,
    status ENUM('submitted','reviewing','approved','rejected','completed') NOT NULL DEFAULT 'submitted',
    customer_response TEXT DEFAULT NULL,
    resolution_note TEXT DEFAULT NULL,
    decided_by INT UNSIGNED DEFAULT NULL,
    decided_at DATETIME DEFAULT NULL,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_action03_rma_complaint (complaint_id),
    KEY idx_action03_rma_status_updated (status, updated_at),
    CONSTRAINT fk_action03_rma_complaint FOREIGN KEY (complaint_id)
        REFERENCES customer_complaints (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action03_rma_admin FOREIGN KEY (decided_by)
        REFERENCES admins (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS complaint_attachments (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    complaint_id BIGINT UNSIGNED NOT NULL,
    storage_key VARCHAR(80) NOT NULL,
    mime_type ENUM('image/jpeg','image/png','image/webp') NOT NULL,
    file_size INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_action03_attachment_storage (storage_key),
    KEY idx_action03_attachment_complaint (complaint_id),
    CONSTRAINT fk_action03_attachment_complaint FOREIGN KEY (complaint_id)
        REFERENCES customer_complaints (id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS complaint_status_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rma_id BIGINT UNSIGNED NOT NULL,
    previous_status ENUM('submitted','reviewing','approved','rejected','completed') DEFAULT NULL,
    new_status ENUM('submitted','reviewing','approved','rejected','completed') NOT NULL,
    actor_type ENUM('customer','admin') NOT NULL,
    actor_id BIGINT UNSIGNED DEFAULT NULL,
    note TEXT DEFAULT NULL,
    idempotency_key CHAR(64) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_action03_status_history_event (idempotency_key),
    KEY idx_action03_status_history (rma_id, created_at),
    CONSTRAINT fk_action03_status_history_rma FOREIGN KEY (rma_id)
        REFERENCES complaint_rma (id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS refund_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    rma_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED NOT NULL,
    amount DECIMAL(12,2) NOT NULL,
    reference_no VARCHAR(100) DEFAULT NULL,
    notes VARCHAR(500) DEFAULT NULL,
    idempotency_key CHAR(64) NOT NULL,
    processed_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_action03_refund_idempotency (idempotency_key),
    KEY idx_action03_refunds_order (order_id, created_at),
    KEY idx_action03_refunds_rma (rma_id, created_at),
    CONSTRAINT fk_action03_refund_rma FOREIGN KEY (rma_id)
        REFERENCES complaint_rma (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action03_refund_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action03_refund_admin FOREIGN KEY (processed_by)
        REFERENCES admins (id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS reward_ledger (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED DEFAULT NULL,
    refund_record_id BIGINT UNSIGNED DEFAULT NULL,
    event_type ENUM('earned','refund_reversal') NOT NULL,
    points_change INT NOT NULL,
    description VARCHAR(255) NOT NULL,
    idempotency_key VARCHAR(100) NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_action03_reward_event (idempotency_key),
    KEY idx_action03_reward_customer (customer_id, created_at),
    KEY idx_action03_reward_order (order_id, event_type),
    CONSTRAINT fk_action03_reward_customer FOREIGN KEY (customer_id)
        REFERENCES customers (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action03_reward_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE CASCADE ON DELETE RESTRICT,
    CONSTRAINT fk_action03_reward_refund FOREIGN KEY (refund_record_id)
        REFERENCES refund_records (id) ON UPDATE CASCADE ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS customer_notifications (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id BIGINT UNSIGNED NOT NULL,
    order_id BIGINT UNSIGNED DEFAULT NULL,
    notification_type VARCHAR(40) NOT NULL,
    title VARCHAR(160) NOT NULL,
    body VARCHAR(500) NOT NULL,
    target_url VARCHAR(255) NOT NULL,
    idempotency_key VARCHAR(140) NOT NULL,
    read_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_action03_notification_event (idempotency_key),
    KEY idx_action03_notification_customer (customer_id, read_at, created_at),
    CONSTRAINT fk_action03_notification_customer FOREIGN KEY (customer_id)
        REFERENCES customers (id) ON UPDATE CASCADE ON DELETE CASCADE,
    CONSTRAINT fk_action03_notification_order FOREIGN KEY (order_id)
        REFERENCES orders (id) ON UPDATE CASCADE ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
