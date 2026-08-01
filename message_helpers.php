<?php
/**
 * message_helpers.php
 * Shared helpers for the user <-> admin booking chat.
 *
 * Two tables are involved:
 *   messages         — every user-typed message AND every admin-typed message
 *                       (sender = 'user' | 'admin')
 *   message_replies  — AI chatbot replies, attached to the user message they
 *                       are answering (admin_id = 0, admin_name = 'AI Assistant')
 *
 * get_chat_thread() merges both sources into one chronological array so the
 * user page, the admin page, and the polling endpoint all render an
 * identical conversation.
 */

if (!function_exists('ensure_message_tables')) {
    /**
     * Safety net: create the chat tables on the fly if the migration
     * (migrations/create_message_tables.sql) hasn't been run yet, so the
     * chat never hard-fails (and silently fails to display) just because a
     * table is missing on a given install.
     */
    function ensure_message_tables(mysqli $conn): void {
        $conn->query("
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
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $conn->query("
            CREATE TABLE IF NOT EXISTS message_replies (
                id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                message_id  INT UNSIGNED NOT NULL,
                admin_id    INT UNSIGNED NOT NULL DEFAULT 0,
                admin_name  VARCHAR(100) NOT NULL DEFAULT 'AI Assistant',
                reply       TEXT NOT NULL,
                created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_message_id (message_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    }
}


if (!function_exists('get_chat_thread')) {
    function get_chat_thread(mysqli $conn, int $user_id, int $booking_id): array {
        $thread = [];

        // Direct messages (user + admin)
        $stmt = $conn->prepare("
            SELECT id, message, sender, created_at
            FROM   messages
            WHERE  user_id = ? AND booking_id = ?
            ORDER  BY created_at ASC, id ASC
        ");
        $stmt->bind_param("ii", $user_id, $booking_id);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $thread[] = [
                'kind'       => strtolower($row['sender']) === 'admin' ? 'admin' : 'user',
                'name'       => strtolower($row['sender']) === 'admin' ? 'Admin' : 'You',
                'text'       => $row['message'],
                'created_at' => $row['created_at'],
                'sort_key'   => $row['created_at'] . '-' . str_pad((string)$row['id'], 10, '0', STR_PAD_LEFT),
            ];
        }

        // AI chatbot replies (attached to a specific user message)
        $stmt2 = $conn->prepare("
            SELECT mr.id, mr.admin_id, mr.admin_name, mr.reply, mr.created_at
            FROM   message_replies mr
            JOIN   messages m ON mr.message_id = m.id
            WHERE  m.user_id = ? AND m.booking_id = ?
            ORDER  BY mr.created_at ASC, mr.id ASC
        ");
        $stmt2->bind_param("ii", $user_id, $booking_id);
        $stmt2->execute();
        $res2 = $stmt2->get_result();
        while ($row = $res2->fetch_assoc()) {
            $isBot = ((int)$row['admin_id']) === 0;
            $thread[] = [
                'kind'       => $isBot ? 'bot' : 'admin',
                'name'       => $isBot ? 'AI Assistant' : ($row['admin_name'] ?: 'Admin'),
                'text'       => $row['reply'],
                'created_at' => $row['created_at'],
                'sort_key'   => $row['created_at'] . '-r' . str_pad((string)$row['id'], 10, '0', STR_PAD_LEFT),
            ];
        }

        usort($thread, fn($a, $b) => strcmp($a['sort_key'], $b['sort_key']));

        return $thread;
    }

    /** Has a real human admin ever sent a message in this booking's thread? */
    function admin_has_joined(mysqli $conn, int $user_id, int $booking_id): bool {
        $stmt = $conn->prepare("
            SELECT id FROM messages
            WHERE  user_id = ? AND booking_id = ? AND sender = 'admin'
            LIMIT  1
        ");
        $stmt->bind_param("ii", $user_id, $booking_id);
        $stmt->execute();
        return $stmt->get_result()->num_rows > 0;
    }
}
