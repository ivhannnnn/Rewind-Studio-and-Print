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
require_once __DIR__ . '/session_boot.php';
require_once __DIR__ . '/auth_redirect.php';
require_once __DIR__ . '/guest_cookie.php';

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

// If this email already belongs to an account, figure out what kind:
//   - a REAL account (has a password, or is linked to Google/Facebook)
//     must not be quietly taken over — send them to log in instead.
//   - a PREVIOUS GUEST account (created by this same guest flow, so it
//     has no password and no social login) is resumed only in the
//     browser that created it. An email address is not a secret, so
//     anyone else has to prove it is theirs with the emailed link.
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/login_limits.php';
$stmt = $conn->prepare(
    "SELECT * FROM users WHERE email = ? LIMIT 1"
);
$stmt->bind_param("s", $email);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($existing) {
    if (!empty($existing['is_archived'])) {
        $_SESSION['login_error'] = "This account is closed. Please contact us if you need it back.";
        header("Location: login.php");
        exit();
    }

    $isRealAccount = !empty($existing['password'])
        || !empty($existing['google_id'])
        || !empty($existing['facebook_id']);

    if ($isRealAccount) {
        $_SESSION['login_error'] = "An account already exists with that email. Please log in instead.";
        header("Location: login.php");
        exit();
    }

    $signedInAsThem = (int) ($_SESSION['user']['id'] ?? 0) === (int) $existing['id'];
    if (!$signedInAsThem && !guest_cookie_matches((int) $existing['id'], $email)) {
        $_SESSION['login_error'] = "You have used this email here before. To open that account, "
            . "choose Forgot Password and we'll email you a link to set a password.";
        header("Location: login.php");
        exit();
    }

    // It's a previous guest row for this same email — resume it instead
    // of trying (and failing) to create a duplicate.
    $new_user_id = (int) $existing['id'];

    // Keep the name in sync in case they typed it differently this time.
    if ($existing['full_name'] !== $name) {
        $update = $conn->prepare("UPDATE users SET full_name = ? WHERE id = ?");
        $update->bind_param("si", $name, $new_user_id);
        $update->execute();
    }
} else {
    // Brand new guest — create the lightweight account now (same shape as
    // the Google/Facebook login flow: full_name + email only, no username
    // or password).
    if (login_blocked($conn, new_account_limits())) {
        $_SESSION['guest_error'] = "Too many new accounts from this connection. Please wait 15 minutes and try again.";
        header("Location: login.php");
        exit();
    }
    $stmt_insert = $conn->prepare("INSERT INTO users (full_name, email) VALUES (?, ?)");
    $stmt_insert->bind_param("ss", $name, $email);

    if (!$stmt_insert->execute()) {
        $_SESSION['guest_error'] = "We couldn't set up guest access. Please try again.";
        header("Location: login.php");
        exit();
    }

    $new_user_id = $stmt_insert->insert_id;
    login_attempt_add($conn, new_account_limits());
}

session_regenerate_id(true);
guest_cookie_set(guest_cookie_value($new_user_id, $email));

$_SESSION['user'] = [
    'id'        => $new_user_id,
    'full_name' => htmlspecialchars($name, ENT_QUOTES, 'UTF-8'),
    'email'     => $email,
    'is_guest'  => true,
    'key'       => customer_session_key($conn, (int) $new_user_id),
];

// Rotate the CSRF token now that the session id changed.
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));

header("Location: " . pop_post_login_redirect('index.php'));
exit();