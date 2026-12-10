ALTER TABLE notifications
    ADD COLUMN IF NOT EXISTS account_action_request_id INT NULL AFTER notification_type;

CREATE TABLE IF NOT EXISTS account_action_requests (
    request_id INT AUTO_INCREMENT PRIMARY KEY,
    customer_id INT NOT NULL,
    action_type ENUM('deactivate', 'delete') NOT NULL,
    request_status ENUM('pending', 'approved', 'declined', 'completed') NOT NULL DEFAULT 'pending',
    requested_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_by INT NULL,
    handled_at DATETIME NULL,
    INDEX idx_account_action_status (request_status, requested_at),
    INDEX idx_account_action_customer (customer_id, request_status)
) ENGINE=InnoDB;
