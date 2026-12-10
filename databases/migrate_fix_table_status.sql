-- Apply once to update the existing Bella Vista database.
USE `restaurant_management_db`;

ALTER TABLE `restaurant_tables`
  MODIFY COLUMN `table_status`
    ENUM('available','reserved','occupied','clean_up','unavailable')
    NOT NULL DEFAULT 'available';

ALTER TABLE `reservations`
  ADD COLUMN IF NOT EXISTS `reservation_fee` DECIMAL(10,2) NOT NULL DEFAULT 0.00;

ALTER TABLE `orders`
  ADD COLUMN IF NOT EXISTS `reservation_credit` DECIMAL(10,2) NOT NULL DEFAULT 0.00;

INSERT IGNORE INTO `restaurant_tables` (table_number, capacity, table_status) VALUES
  ('S1', 4, 'available'), ('S2', 4, 'available'), ('S3', 4, 'available'), ('S4', 4, 'available'),
  ('F1', 8, 'available'), ('F2', 8, 'available'), ('F3', 8, 'available'),
  ('VIP Room 1', 20, 'available'), ('VIP Room 2', 20, 'available');
