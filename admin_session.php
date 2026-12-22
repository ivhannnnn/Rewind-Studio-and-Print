<?php
/**
 * Checks on every admin page that the admin's login is still good. Require it
 * right after db.php and before the page's own login check. It logs the
 * browser out when the admin account was deleted or its password changed.
 */

/** Changes whenever older logins of this admin must stop working. */
function admin_session_key(mysqli $conn, int $adminId): ?string
{
    $stmt = $conn->prepare('SELECT password FROM admins WHERE id = ?');
    $stmt->bind_param('i', $adminId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? hash('sha256', "$adminId|{$row['password']}") : null;
}

if (isset($_SESSION['admin'])) {
    $adminKey = admin_session_key($conn, (int) ($_SESSION['admin']['id'] ?? 0));
    if ($adminKey === null || !hash_equals($adminKey, (string) ($_SESSION['admin']['key'] ?? ''))) {
        unset($_SESSION['admin']);
    }
    unset($adminKey);
}
