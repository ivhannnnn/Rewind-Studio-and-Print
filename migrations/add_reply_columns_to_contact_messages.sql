-- Migration: add in-app reply tracking to contact_messages
-- Safe to run even if columns already exist (checked via information_schema).
-- Run e.g.:
--   mysql -u DB_USER -p DB_NAME < migrations/add_reply_columns_to_contact_messages.sql

SET @col_exists := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'contact_messages'
      AND COLUMN_NAME = 'admin_reply'
);

SET @sql := IF(@col_exists = 0,
    'ALTER TABLE contact_messages
        ADD COLUMN admin_reply TEXT NULL AFTER message,
        ADD COLUMN replied_by  VARCHAR(150) NULL AFTER status,
        ADD COLUMN replied_at  DATETIME NULL AFTER replied_by',
    'SELECT ("admin_reply already exists")'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
