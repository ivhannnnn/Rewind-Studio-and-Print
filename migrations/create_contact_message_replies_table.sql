-- Migration: allow multiple admin replies per contact_messages row
-- (previously only a single admin_reply/replied_by/replied_at set of
-- columns existed, so staff could only reply once per message).
-- Safe to run even if the table already exists.
-- Run e.g.:
--   mysql -u DB_USER -p DB_NAME < migrations/create_contact_message_replies_table.sql

CREATE TABLE IF NOT EXISTS contact_message_replies (
    id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    contact_message_id INT UNSIGNED NOT NULL,
    reply_text         TEXT NOT NULL,
    replied_by         VARCHAR(150) NULL,
    created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_contact_message_id (contact_message_id),
    CONSTRAINT fk_cmr_contact_message
        FOREIGN KEY (contact_message_id) REFERENCES contact_messages(id)
        ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Backfill: copy any existing single admin_reply into the new thread table
-- so history isn't lost when upgrading.
INSERT INTO contact_message_replies (contact_message_id, reply_text, replied_by, created_at)
SELECT id, admin_reply, replied_by, COALESCE(replied_at, created_at)
FROM contact_messages
WHERE admin_reply IS NOT NULL AND admin_reply <> '';
