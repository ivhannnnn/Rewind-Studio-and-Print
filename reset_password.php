<?php
/**
 * reset_password.php — Rewind Studio
 * Handles password reset via token from email link.
 * Fixed: was using non-existent 'db_connection.php'; now uses db.php
 * Fixed: token not invalidated/deleted after use
 * Fixed: no session hardening
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/session_boot.php';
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
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password — Rewind Studio</title>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@500;600;700;800&family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <style>
        *, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: 'Inter', sans-serif; line-height: 1.6; color: #000000; display: flex; justify-content: center; align-items: center; min-height: 100vh; padding: 28px 20px; }
        .box { padding: 42px 38px 36px; width: 100%; max-width: 470px; }
        .logo { display: block; width: 58px; height: 58px; margin: 0 auto 10px; border-radius: 50%; border: 2px solid #000000; object-fit: cover; }
        h2 { margin-bottom: 26px; font-size: 1.55rem; line-height: 1.15; text-align: center; }
        label { display: block; margin-bottom: 7px; font-size: .76rem; font-weight: 600; letter-spacing: .07em; text-transform: uppercase; }
        input[type=password] { width: 100%; padding: 13px 14px; margin-bottom: 18px; border-radius: 10px; border: 1px solid #000000; background: #ffffff; color: #000000; font-size: .92rem; }
        button { width: 100%; padding: 14px; border-radius: 30px; font-size: .92rem; cursor: pointer; }
        .msg { padding: 13px 16px; border-radius: 10px; margin-bottom: 22px; background: #ffffff; border: 1px solid #000000; font-size: .85rem; font-weight: 500; }
        .back { text-align: center; font-size: .82rem; }
        @media (max-width: 480px) { .box { padding: 34px 22px 28px; } }
    </style>
</head>
<body>
<div class="box">
    <img src="logo.jpg" alt="Rewind Studio logo" class="logo">
    <h2>Reset Password</h2>

    <?php if ($error): ?>
        <div class="msg error"><?= htmlspecialchars($error) ?></div>
    <?php endif; ?>
    <?php if ($success): ?>
        <div class="msg success"><?= htmlspecialchars($success) ?> <a href="login.php">Go to Login</a></div>
    <?php endif; ?>

    <?php if ($valid): ?>
    <form method="POST" action="reset_password.php?token=<?= htmlspecialchars(urlencode($token)) ?>">
        <label for="password">New Password (min 8 chars)</label>
        <input type="password" id="password" name="password" required minlength="8" autocomplete="new-password">
        <label for="password2">Confirm Password</label>
        <input type="password" id="password2" name="password2" required minlength="8" autocomplete="new-password">
        <button type="submit">Reset Password</button>
    </form>
    <?php elseif (!$success): ?>
        <p class="back"><a href="forgot_password.php">← Request a new reset link</a></p>
    <?php endif; ?>
</div>
</body>
</html>