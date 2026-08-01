-- Migration: add AI chatbot instant-reply tracking to contact_messages
-- Safe to run even if columns already exist.
-- Run e.g.:
--   mysql -u DB_USER -p DB_NAME < migrations/add_bot_reply_to_contact_messages.sql

SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'contact_messages'
      AND COLUMN_NAME = 'bot_reply'
);

SET @sql := IF(@col_exists = 0,
    'ALTER TABLE contact_messages
        ADD COLUMN bot_reply     TEXT NULL AFTER message,
        ADD COLUMN bot_replied_at DATETIME NULL AFTER bot_reply',
    'SELECT ("bot_reply already exists")'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
