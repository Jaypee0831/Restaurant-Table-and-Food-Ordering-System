-- Migration: Dietary tags, Favorites, Refund/Void Audit Trail, and Activity Audit Log

ALTER TABLE reservations
    ADD COLUMN IF NOT EXISTS dietary_tags VARCHAR(255) NULL AFTER occasion_message;

ALTER TABLE orders
    ADD COLUMN IF NOT EXISTS dietary_tags VARCHAR(255) NULL AFTER order_status,
    ADD COLUMN IF NOT EXISTS order_notes TEXT NULL AFTER dietary_tags,
    ADD COLUMN IF NOT EXISTS prepared_by INT NULL AFTER order_notes,
    ADD COLUMN IF NOT EXISTS prepared_by_name VARCHAR(100) NULL AFTER prepared_by;

ALTER TABLE payments
    ADD COLUMN IF NOT EXISTS refund_reason VARCHAR(255) NULL AFTER reference_number,
    ADD COLUMN IF NOT EXISTS refunded_by INT NULL AFTER refund_reason,
    ADD COLUMN IF NOT EXISTS refunded_at DATETIME NULL AFTER refunded_by;

CREATE TABLE IF NOT EXISTS customer_favorites (
    user_id INT NOT NULL,
    food_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id, food_id),
    CONSTRAINT fk_fav_user FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
    CONSTRAINT fk_fav_food FOREIGN KEY (food_id) REFERENCES menu_items(food_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_logs (
    log_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    user_name VARCHAR(100) NOT NULL,
    user_role VARCHAR(30) NOT NULL,
    action_type VARCHAR(60) NOT NULL,
    entity_type VARCHAR(40) NOT NULL,
    entity_id INT NULL,
    details TEXT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_audit_entity (entity_type, entity_id),
    INDEX idx_audit_created (created_at)
) ENGINE=InnoDB;
