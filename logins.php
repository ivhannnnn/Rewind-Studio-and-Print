<?php
/**
 * logins.php — Rewind Studio login processor
 *
 * Handles standard username/password login only.
 *
 * SECURITY FIX (critical): this file used to also handle "Google Login"
 * and "Facebook Login" by trusting $_POST['google_id'] / $_POST['email'] /
 * $_POST['facebook_id'] directly, with no verification that the request
 * actually came from Google or Facebook. Because the lookup matched on
 * `email` as a fallback, anyone could POST directly to this file (bypassing
 * the UI entirely) with nothing more than a target user's email address
 * and be logged in as that user — a full authentication bypass / account
 * takeover, no password required.
 *
 * Real Google login is handled by google_auth.php, which does a proper
 * server-side OAuth authorization-code exchange with Google and only
 * trusts the email Google itself returns. There is no equivalent
 * Facebook login button anywhere in the frontend (login.php has no
 * Facebook button), so that branch was dead/unverifiable code as well as
 * a vulnerability. Both branches have been removed. If Facebook login is
 * ever wanted, it must be built the same way as google_auth.php: a
 * server-side token exchange with Facebook's API, never trusting a
 * client-supplied id/email pair.
 *
 * Fixed: session_set_cookie_params added for session hardening.
 * Fixed: session_regenerate_id() added after login to prevent fixation.
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/session_boot.php';
require_once __DIR__ . '/auth_redirect.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/login_limits.php';

// ── Standard username/password login ──────────────────────────────────────────
if (!empty($_POST['username']) && !empty($_POST['password'])) {
    $username = trim($_POST['username']);
    $password = $_POST['password'];

    $stmt = $conn->prepare("SELECT * FROM users WHERE email = ? OR username = ? ORDER BY email = ? DESC LIMIT 1");
    $stmt->bind_param("sss", $username, $username, $username);   // an email always means its owner
    $stmt->execute();
    $result = $stmt->get_result();

    $row    = $result->fetch_assoc();

    // Count by account, so switching between email and username gains nothing.
    $limits = login_limits('customer', $row ? '#' . $row['id'] : $username);

    if (login_blocked($conn, $limits)) {
        $_SESSION['login_error'] = LOGIN_LIMIT_MESSAGE;
    } else {
        if ($row && password_verify($password, $row['password'] ?? '')) {
            login_attempts_clear($conn, $limits);
            if (!empty($row['is_archived'])) {
                $_SESSION['login_error'] = "This account is closed. Please contact us if you need it back.";
                header("Location: login.php");
                exit();
            }
            session_regenerate_id(true); // prevent session fixation
            unset($_SESSION['login_error']);
            $_SESSION['user'] = [
                'id'        => $row['id'],
                'full_name' => $row['full_name'],
                'email'     => $row['email'],
                'key'       => customer_session_key($conn, (int) $row['id']),
            ];
            $_SESSION['login_success'] = "Welcome back, " . htmlspecialchars($row['full_name']) . "!";
            // If they were bounced here from a service they wanted to book,
            // take them back to it; otherwise the normal dashboard.
            header("Location: " . pop_post_login_redirect('dashboard.php'));
            exit();
        }
        login_attempt_add($conn, $limits);
        // The same message either way, so it doesn't reveal who has an account.
        $_SESSION['login_error'] = "Incorrect email, username or password.";
    }
    header("Location: login.php");
    exit();
}

// Google login goes through google_auth.php (real OAuth code exchange).
// Facebook login is not implemented anywhere in the frontend.
// Neither should ever be handled here by trusting raw POST fields — see
// the note at the top of this file for why.

// If we reach here, the request didn't match the username/password branch
// above (e.g. missing fields) and isn't a recognized login type.
$_SESSION['login_error'] = "Invalid login request.";
header("Location: login.php");
exit();