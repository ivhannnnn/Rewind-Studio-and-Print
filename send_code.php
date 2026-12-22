<?php
/**
 * send_code.php — Rewind Studio
 * Handles the "forgot password" form POST: looks up email and sends a reset link.
 *
 * Fixed: added CSRF validation
 * Fixed: added rate limiting (3 attempts per IP per 15 min)
 * Fixed: no longer leaks whether an email exists (generic response either way)
 * Fixed: uses PHPMailer instead of bare mail() for reliable delivery
 * Fixed: token now expires properly and old tokens are cleaned up
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/session_boot.php';
require 'db.php';
require_once __DIR__ . '/login_limits.php';

// Only handle POST
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: forgot_password.php');
    exit();
}

// ── CSRF ──────────────────────────────────────────────────────────────────────
$csrf = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
    $_SESSION['fp_message']      = 'Security token mismatch. Please try again.';
    $_SESSION['fp_message_type'] = 'error';
    header('Location: forgot_password.php');
    exit();
}

// ── Rate limiting (per IP, 3 tries per 15 min) ────────────────────────────────
$ip       = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rk       = 'fp_rate_' . md5($ip);
$max      = 3;
$window   = 15 * 60;

if (!isset($_SESSION[$rk])) {
    $_SESSION[$rk] = ['count' => 0, 'since' => time()];
}
if (time() - $_SESSION[$rk]['since'] > $window) {
    $_SESSION[$rk] = ['count' => 0, 'since' => time()];
}
if ($_SESSION[$rk]['count'] >= $max) {
    $wait = $window - (time() - $_SESSION[$rk]['since']);
    $_SESSION['fp_message']      = "Too many attempts. Please wait " . ceil($wait / 60) . " minute(s) and try again.";
    $_SESSION['fp_message_type'] = 'error';
    header('Location: forgot_password.php');
    exit();
}
$_SESSION[$rk]['count']++;

// ── Generic success message (don't reveal if email exists) ───────────────────
$generic = 'If that email is registered, you will receive a reset link shortly.';

$email = trim($_POST['email'] ?? '');
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    $_SESSION['fp_message']      = $generic;
    $_SESSION['fp_message_type'] = 'success';
    header('Location: forgot_password.php');
    exit();
}

// At most 5 emails to one address from one visitor, whatever their cookies say
$limits = login_limits('reset', $email);
if (login_blocked($conn, $limits)) {
    $_SESSION['fp_message']      = LOGIN_LIMIT_MESSAGE;
    $_SESSION['fp_message_type'] = 'error';
    header('Location: forgot_password.php');
    exit();
}
login_attempt_add($conn, $limits);

$stmt = $conn->prepare("SELECT id FROM users WHERE email = ?");
$stmt->bind_param("s", $email);
$stmt->execute();
$row = $stmt->get_result()->fetch_assoc();

if ($row) {
    $user_id = (int) $row['id'];

    // Clean old tokens for this user
    $del = $conn->prepare("DELETE FROM forgot_password WHERE user_id = ?");
    $del->bind_param("i", $user_id);
    $del->execute();

    // New token: 32 characters, the size of forgot_password.token and what
    // reset_password.php accepts
    $token   = bin2hex(random_bytes(16));
    $expires = date("Y-m-d H:i:s", time() + 15 * 60);

    $ins = $conn->prepare("INSERT INTO forgot_password (user_id, token, expires_at) VALUES (?, ?, ?)");
    $ins->bind_param("iss", $user_id, $token, $expires);
    $ins->execute();

    // Build reset URL from APP_URL (set via env var in production — see config.php)
    $base     = APP_URL;
    $resetUrl = $base . '/reset_password.php?token=' . urlencode($token);

    // ── Send email via PHPMailer ──────────────────────────────────────────────
    require_once 'PHPMailer/src/PHPMailer.php';
    require_once 'PHPMailer/src/SMTP.php';
    require_once 'PHPMailer/src/Exception.php';

    $mail = new PHPMailer\PHPMailer\PHPMailer(true);
    try {
        // SMTP credentials come from config.php (env-backed) — see SMTP_* constants
        $mail->isSMTP();
        $mail->Host       = SMTP_HOST;
        $mail->SMTPAuth   = true;
        $mail->Username   = SMTP_USERNAME;
        $mail->Password   = SMTP_PASSWORD;
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port       = SMTP_PORT;

        $mail->setFrom(SMTP_FROM_EMAIL, SMTP_FROM_NAME);
        $mail->addAddress($email);
        $mail->Subject = 'Reset Your Rewind Studio Password';
        $mail->isHTML(true);
        $mail->Body    = "
            <p>Hello,</p>
            <p>We received a password reset request for your Rewind Studio account.</p>
            <p><a href=\"{$resetUrl}\">Click here to reset your password</a></p>
            <p>This link expires in 15 minutes. If you did not request this, ignore this email.</p>
        ";
        $mail->AltBody = "Reset your password: {$resetUrl}\nExpires in 15 minutes.";
        $mail->send();
    } catch (\Exception $e) {
        // Log internally but don't expose to user
        error_log("PHPMailer error for {$email}: " . $mail->ErrorInfo);
    }
}

// Always show the same message
$_SESSION['fp_message']      = $generic;
$_SESSION['fp_message_type'] = 'success';
header('Location: forgot_password.php');
exit();