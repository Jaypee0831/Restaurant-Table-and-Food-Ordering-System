-- Migration: add preorder_pending flag and token column to reservations
ALTER TABLE reservations
  ADD COLUMN preorder_pending TINYINT(1) NOT NULL DEFAULT 0,
  ADD COLUMN preorder_token VARCHAR(64) NULL;

-- Migration: create table for one‑time order tokens
CREATE TABLE IF NOT EXISTS reservation_tokens (
    token VARCHAR(64) PRIMARY KEY,
    reservation_id INT NOT NULL,
    expires_at DATETIME NOT NULL,
    FOREIGN KEY (reservation_id) REFERENCES reservations(reservation_id) ON DELETE CASCADE
);
