<?php
/**
 * guest_login.php — Rewind Studio guest access handler
 *
 * Lets a visitor get a working account with just a name + email, no
 * password. This creates a real `users` row immediately (same shape as
 * the Google/Facebook login flow: full_name + email, no username or
 * password) and sets $_SESSION['user'] just like a normal login.
 *
 * Because every other customer page (dashboard.php, booking_status.php,
 * user_messages.php, contact.php, book.php, profile.php...) only checks
 * isset($_SESSION['user']), a guest gets full access to booking, booking
 * status, messages, and customer service without any of those pages
 * needing special-casing. profile.php already treats a missing password
 * as "nothing to verify yet" (its Google/Facebook accounts hit the same
 * case), so a guest can set a password there later to turn this into a
 * normal account they can log back into.
 *
 * We flag the session with is_guest so the UI can still say "Guest" if
 * useful, without any page needing to treat guests differently to work.
 */
require_once __DIR__ . '/config.php';
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'httponly' => true,
    'samesite' => 'Strict',
    'secure'   => APP_IS_HTTPS,
]);
session_start();

// ── CSRF check ──────────────────────────────────────────────────────────
if (
    empty($_POST['csrf_token']) ||
    empty($_SESSION['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'], $_POST['csrf_token'])
) {
    $_SESSION['guest_error'] = "Your session expired. Please try again.";
    header("Location: login.php");
    exit();
}

$name  = trim($_POST['guest_name'] ?? '');
$email = trim($_POST['guest_email'] ?? '');

if ($name === '' || $email === '') {
    $_SESSION['guest_error'] = "Please enter your name and email to continue as a guest.";
    header("Location: login.php");
    exit();
}

if (mb_strlen($name) > 50) {
    $name = mb_substr($name, 0, 50);
}

// Keep it to reasonable "name-like" characters.
if (!preg_match('/^[\p{L}\p{M}\s.\'-]+$/u', $name)) {
    $_SESSION['guest_error'] = "Please use letters only for your name.";
    header("Location: login.php");
    exit();
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) {
    $_SESSION['guest_error'] = "Please enter a valid email address.";
    header("Location: login.php");
    exit();
}

// If this email already belongs to a real member account, don't let a
// guest quietly access it — send them to log in instead.
require_once __DIR__ . '/db.php';
$stmt = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
$stmt->bind_param("s", $email);
$stmt->execute();
$stmt->store_result();
if ($stmt->num_rows > 0) {
    $stmt->close();
    $_SESSION['login_error'] = "An account already exists with that email. Please log in instead.";
    header("Location: login.php");
    exit();
}
$stmt->close();

// Create the lightweight account now (same shape as the Google/Facebook
// login flow — full_name + email only, no username or password).
$stmt_insert = $conn->prepare("INSERT INTO users (full_name, email) VALUES (?, ?)");
$stmt_insert->bind_param("ss", $name, $email);

if (!$stmt_insert->execute()) {
    $_SESSION['guest_error'] = "We couldn't set up guest access. Please try again.";
    header("Location: login.php");
    exit();
}

$new_user_id = $stmt_insert->insert_id;

session_regenerate_id(true);

$_SESSION['user'] = [
    'id'        => $new_user_id,
    'full_name' => htmlspecialchars($name, ENT_QUOTES, 'UTF-8'),
    'email'     => $email,
    'is_guest'  => true,
];

// Rotate the CSRF token now that the session id changed.
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));

header("Location: index.php");
exit();