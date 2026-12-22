<?php
/**
 * Checks on every page that a customer's login is still good. Require it
 * right after db.php. It logs the browser out when the account was archived
 * or deleted, or when its password or Google link changed since the login
 * (so resetting a password also removes anyone else who was inside).
 */

/** Changes whenever the account may no longer be used by older logins. */
function customer_session_key(mysqli $conn, int $userId): ?string
{
    $stmt = $conn->prepare('SELECT * FROM users WHERE id = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row || !empty($row['is_archived'])) {
        return null;
    }
    return hash('sha256', "$userId|{$row['password']}|{$row['google_id']}");
}

if (isset($_SESSION['user'])) {
    $sessionKey = customer_session_key($conn, (int) ($_SESSION['user']['id'] ?? 0));
    if ($sessionKey === null || !hash_equals($sessionKey, (string) ($_SESSION['user']['key'] ?? ''))) {
        unset($_SESSION['user']);
        $_SESSION['login_error'] = 'Please log in again.';
    }
    unset($sessionKey);
}
