<?php
/**
 * reset_password.php — Rewind Studio
 * Handles password reset via token from email link.
 * Fixed: was using non-existent 'db_connection.php'; now uses db.php
 * Fixed: token not invalidated/deleted after use
 * Fixed: no session hardening
 */
require_once __DIR__ . '/config.php';
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Strict',
    'secure'   => APP_IS_HTTPS,    // true automatically when served over HTTPS
]);
session_start();
require 'db.php';

$error   = '';
$success = '';
$valid   = false;
$user_id = null;

if (!isset($_GET['token']) || !preg_match('/^[a-f0-9]{32}$/', $_GET['token'])) {
    $error = 'Invalid or missing reset token.';
} else {
    $token = $_GET['token'];

    $stmt = $conn->prepare("SELECT user_id, expires_at FROM forgot_password WHERE token = ?");
    $stmt->bind_param("s", $token);
    $stmt->execute();
    $result = $stmt->get_result();
    $row    = $result->fetch_assoc();

    if (!$row) {
        $error = 'Invalid or already used reset token.';
    } elseif (strtotime($row['expires_at']) < time()) {
        // Clean up expired token
        $del = $conn->prepare("DELETE FROM forgot_password WHERE token = ?");
        $del->bind_param("s", $token);
        $del->execute();
        $error = 'This reset link has expired. Please request a new one.';
    } else {
        $valid   = true;
        $user_id = (int) $row['user_id'];
    }

    if ($valid && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $password  = $_POST['password']  ?? '';
        $password2 = $_POST['password2'] ?? '';

        if (strlen($password) < 8) {
            $error = 'Password must be at least 8 characters.';
            $valid = true; // keep form showing
        } elseif ($password !== $password2) {
            $error = 'Passwords do not match.';
            $valid = true;
        } else {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $upd = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
            $upd->bind_param("si", $hashed, $user_id);
            $upd->execute();

            // Invalidate the token so it cannot be reused
            $del = $conn->prepare("DELETE FROM forgot_password WHERE token = ?");
            $del->bind_param("s", $token);
            $del->execute();

            $success = 'Password reset successfully! You can now log in.';
            $valid   = false;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password — Rewind Studio</title>
    <style>
        body { font-family: sans-serif; background: #ffffff; color: #000000; display: flex; justify-content: center; align-items: center; min-height: 100vh; }
        .box { background: #ffffff; border: 1px solid #000000; border-radius: 12px; padding: 2rem; width: 100%; max-width: 400px; }
        h2 { margin-bottom: 1.2rem; }
        input[type=password] { width: 100%; padding: .6rem; margin-bottom: .8rem; border-radius: 6px; border: 1px solid #000000; background: #ffffff; color: #000000; }
        button { width: 100%; padding: .7rem; background: #ffffff; color: #000000; border: none; border-radius: 6px; font-weight: bold; cursor: pointer; }
        .msg { padding: .6rem; border-radius: 6px; margin-bottom: 1rem; }
        .error   { background: #ffffff; border: 1px solid #000000; }
        .success { background: #ffffff; border: 1px solid #000000; }
        a { color: #000000; }
    </style>
</head>
<body>
<div class="box">
    <h2>Reset Password</h2>

    <?php if ($error): ?>
        <div class="msg error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="msg success"><?= htmlspecialchars($success) ?> <a href="login.php">Go to Login</a></div>
    <?php endif; ?>

    <?php if ($valid): ?>
    <form method="POST" action="reset_password.php?token=<?= htmlspecialchars(urlencode($token)) ?>">
        <label>New Password (min 8 chars)</label>
        <input type="password" name="password" required minlength="8" autocomplete="new-password">
        <label>Confirm Password</label>
        <input type="password" name="password2" required minlength="8" autocomplete="new-password">
        <button type="submit">Reset Password</button>
    </form>
    <?php elseif (!$success): ?>
        <p><a href="forgot_password.php">← Request a new reset link</a></p>
    <?php endif; ?>
</div>
</body>
</html>
