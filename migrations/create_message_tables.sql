-- Migration: create chat tables used by the user <-> admin booking chat
-- Safe to run even if the tables already exist.
-- Run e.g.:
--   mysql -u DB_USER -p DB_NAME < migrations/create_message_tables.sql

CREATE TABLE IF NOT EXISTS messages (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id     INT UNSIGNED NOT NULL,
    booking_id  INT UNSIGNED NOT NULL,
    message     TEXT NOT NULL,
    sender      ENUM('user', 'admin') NOT NULL,
    status      VARCHAR(20) NOT NULL DEFAULT 'unread',
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_user_booking (user_id, booking_id),
    INDEX idx_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- AI chatbot replies, attached to the user message they are answering.
-- admin_id = 0 / admin_name = 'AI Assistant' marks a bot reply.
CREATE TABLE IF NOT EXISTS message_replies (
    id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    message_id  INT UNSIGNED NOT NULL,
    admin_id    INT UNSIGNED NOT NULL DEFAULT 0,
    admin_name  VARCHAR(100) NOT NULL DEFAULT 'AI Assistant',
    reply       TEXT NOT NULL,
    created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_message_id (message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
