<?php
/**
 * signup.php — Customer signup (processes the form on login.php)
 *
 * Hardened to match admin_register.php's standard:
 *  - CSRF token check (login.php now sets $_SESSION['csrf_token'] and
 *    posts it as a hidden field on the signup form)
 *  - Per-IP rate limiting (5 attempts / 15 min) to blunt automated signup abuse
 *  - Real email format validation
 *  - Minimum password strength (8+ chars, 1 uppercase, 1 number) — matches
 *    the rule already enforced for admin accounts
 *  - Generic existing-account message that doesn't reveal which of
 *    email/username was the match
 */
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/login_limits.php';

// ── Rate limiting (per IP, 5 attempts per 15 min) ─────────────────────────
$ip     = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rk     = 'signup_rate_' . md5($ip);
$max    = 5;
$window = 15 * 60;

if (!isset($_SESSION[$rk])) {
    $_SESSION[$rk] = ['count' => 0, 'since' => time()];
}
if (time() - $_SESSION[$rk]['since'] > $window) {
    $_SESSION[$rk] = ['count' => 0, 'since' => time()];
}
if ($_SESSION[$rk]['count'] >= $max) {
    $_SESSION['signup_error'] = "Too many signup attempts. Please wait a few minutes and try again.";
    header("Location: login.php");
    exit();
}
$_SESSION[$rk]['count']++;

// ── CSRF check ──────────────────────────────────────────────────────────────
if (
    empty($_POST['csrf_token']) ||
    empty($_SESSION['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
) {
    $_SESSION['signup_error'] = "Your session expired. Please refresh the page and try again.";
    header("Location: login.php");
    exit();
}

if (isset($_POST['username'], $_POST['full_name'], $_POST['email'], $_POST['password'])) {

    $username = trim($_POST['username']);
    $full_name = trim($_POST['full_name']);
    $email = trim($_POST['email']);
    $password_raw = $_POST['password'];

    // ── Validation ───────────────────────────────────────────────────────
    if ($full_name === '' || $username === '' || $email === '' || $password_raw === '') {
        $_SESSION['signup_error'] = "Please fill in all fields!";
        header("Location: login.php");
        exit();
    }

    if (strlen($full_name) > 80) {
        $_SESSION['signup_error'] = "Full name must be 80 characters or fewer.";
        header("Location: login.php");
        exit();
    }

    if (!preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username)) {
        $_SESSION['signup_error'] = "Username must be 3–30 characters and contain only letters, numbers, or underscores.";
        header("Location: login.php");
        exit();
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 100) {
        $_SESSION['signup_error'] = "Please enter a valid email address.";
        header("Location: login.php");
        exit();
    }

    if (
        strlen($password_raw) < 8 ||
        !preg_match('/[A-Z]/', $password_raw) ||
        !preg_match('/[0-9]/', $password_raw)
    ) {
        $_SESSION['signup_error'] = "Password must be at least 8 characters and include an uppercase letter and a number.";
        header("Location: login.php");
        exit();
    }

    $password = password_hash($password_raw, PASSWORD_BCRYPT, ['cost' => 12]);

    // Check if user already exists (generic message either way — doesn't
    // reveal whether it was the email or the username that collided)
    $stmt = $conn->prepare("SELECT id FROM users WHERE email=? OR username=? LIMIT 1");
    $stmt->bind_param("ss", $email, $username);
    $stmt->execute();
    $stmt->store_result();

    if ($stmt->num_rows > 0) {
        $stmt->close();
        $_SESSION['signup_error'] = "That email or username is already registered.";
        header("Location: login.php");
        exit();
    }
    $stmt->close();

    if (login_blocked($conn, new_account_limits())) {
        $_SESSION['signup_error'] = "Too many new accounts from this connection. Please wait 15 minutes and try again.";
        header("Location: login.php");
        exit();
    }

    $stmt_insert = $conn->prepare("INSERT INTO users (username, full_name, email, password) VALUES (?, ?, ?, ?)");
    $stmt_insert->bind_param("ssss", $username, $full_name, $email, $password);

    if ($stmt_insert->execute()) {
        login_attempt_add($conn, new_account_limits());
        // Rotate CSRF token after a successful state-changing action
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        $_SESSION['signup_success'] = "Account created successfully! You can now log in.";
        header("Location: login.php");
        exit();
    } else {
        $_SESSION['signup_error'] = "Something went wrong. Please try again!";
        header("Location: login.php");
        exit();
    }

} else {
    $_SESSION['signup_error'] = "Please fill in all fields!";
    header("Location: login.php");
    exit();
}