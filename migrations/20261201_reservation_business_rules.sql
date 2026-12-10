ALTER TABLE reservations
    ADD COLUMN IF NOT EXISTS reminder_sent_at DATETIME NULL;
