<?php
/**
 * google_auth.php — Google OAuth 2.0 Callback Handler
 *
 * Flow:
 *  1. Login page calls this with ?action=login  → redirects user to Google
 *  2. Google redirects back here with ?code=... → exchanges code for token
 *  3. Fetches user info from Google
 *  4. Finds or creates user in DB → sets session → redirects to app
 *
 * No external library required — uses PHP cURL only.
 */

require_once __DIR__ . '/config.php';   // GOOGLE_* settings, from .env

// ── Coming back from Google ────────────────────────────────────────────────
// The session cookie is SameSite=Strict, so the browser does not send it on a
// redirect that started at google.com. Continue from a page of our own, where
// it is sent. This must run before session_start(), which would otherwise
// replace the visitor's session with an empty one.
if ((isset($_GET['code']) || isset($_GET['error'])) && !isset($_GET['returned'])) {
    require_once __DIR__ . '/security_headers.php';
    header('Cache-Control: no-store');
    $next = 'google_auth.php?' . http_build_query([
        'state'    => (string) ($_GET['state'] ?? ''),
        isset($_GET['code']) ? 'code' : 'error' => (string) ($_GET['code'] ?? $_GET['error']),
        'returned' => 1,
    ]);
    $next = htmlspecialchars($next, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Signing in</title>'
       . '<meta http-equiv="refresh" content="0;url=' . $next . '"></head>'
       . '<body><p>Signing you in. <a href="' . $next . '">Continue</a></p></body></html>';
    exit();
}

// ── Session hardening ──────────────────────────────────────────────────────
require_once __DIR__ . '/session_boot.php';
require_once __DIR__ . '/auth_redirect.php';

require_once 'db.php';          // provides $conn (mysqli)
require_once __DIR__ . '/customer_session.php';

const GOOGLE_LOGIN_SUCCESS_URL = 'index.php';
const GOOGLE_AUTH_URL     = 'https://accounts.google.com/o/oauth2/v2/auth';
const GOOGLE_TOKEN_URL    = 'https://oauth2.googleapis.com/token';
const GOOGLE_USERINFO_URL = 'https://www.googleapis.com/oauth2/v3/userinfo';

// ── Helper: cURL POST ──────────────────────────────────────────────────────
function curl_post(string $url, array $fields): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query($fields),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/x-www-form-urlencoded'],
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => true,   // always verify SSL in production
    ]);
    $response = curl_exec($ch);
    $error    = curl_error($ch);

    if ($error) {
        throw new RuntimeException("cURL error: $error");
    }

    return json_decode($response, true) ?? [];
}

// ── Helper: cURL GET with Bearer token ────────────────────────────────────
function curl_get_bearer(string $url, string $token): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ["Authorization: Bearer $token"],
        CURLOPT_TIMEOUT        => 10,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $response = curl_exec($ch);
    $error    = curl_error($ch);

    if ($error) {
        throw new RuntimeException("cURL error: $error");
    }

    return json_decode($response, true) ?? [];
}

// ── Helper: abort with message ─────────────────────────────────────────────
function abort(string $message): never
{
    $_SESSION['login_error'] = $message;
    header('Location: login.php');
    exit();
}

// ── Not set up yet: say so instead of sending visitors to a Google error ───
if (
    in_array(GOOGLE_CLIENT_ID, ['', 'YOUR_GOOGLE_CLIENT_ID_HERE'], true) ||
    in_array(GOOGLE_CLIENT_SECRET, ['', 'YOUR_GOOGLE_CLIENT_SECRET_HERE'], true) ||
    !preg_match('#^https?://#', GOOGLE_REDIRECT_URI)
) {
    error_log('[Google OAuth] Set GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET and APP_URL in .env');
    abort('Google login is not available yet. Please log in with your email and password.');
}

// ── Determine action ───────────────────────────────────────────────────────
$action = $_GET['action'] ?? '';

/* ════════════════════════════════════════════════════════════════════════════
   STEP 1 — Redirect user to Google's consent screen
════════════════════════════════════════════════════════════════════════════ */
if ($action === 'login') {

    // Generate CSRF state token and store in session
    $state = bin2hex(random_bytes(32));
    $_SESSION['google_oauth_state'] = $state;

    $params = [
        'client_id'     => GOOGLE_CLIENT_ID,
        'redirect_uri'  => GOOGLE_REDIRECT_URI,
        'response_type' => 'code',
        'scope'         => 'openid email profile',
        'access_type'   => 'online',
        'prompt'        => 'select_account',   // always show account picker
        'state'         => $state,
    ];

    header('Location: ' . GOOGLE_AUTH_URL . '?' . http_build_query($params));
    exit();
}

/* ════════════════════════════════════════════════════════════════════════════
   STEP 2 — Google redirects back with ?code=... (the callback)
════════════════════════════════════════════════════════════════════════════ */

// ── 2a. Check for user-denied or OAuth errors ──────────────────────────────
if (isset($_GET['error'])) {
    abort('Google login was cancelled or denied. Please try again.');
}

// ── 2b. Verify CSRF state parameter ───────────────────────────────────────
if (
    empty($_GET['state'])                          ||
    empty($_SESSION['google_oauth_state'])         ||
    !hash_equals($_SESSION['google_oauth_state'], $_GET['state'])
) {
    unset($_SESSION['google_oauth_state']);
    abort('Security check failed (invalid state). Please try again.');
}
unset($_SESSION['google_oauth_state']);

// ── 2c. Authorization code must be present ────────────────────────────────
if (empty($_GET['code'])) {
    abort('Google did not return an authorization code. Please try again.');
}

$auth_code = $_GET['code'];

try {
    /* ── 2d. Exchange auth code for access token ────────────────────────── */
    $token_data = curl_post(GOOGLE_TOKEN_URL, [
        'code'          => $auth_code,
        'client_id'     => GOOGLE_CLIENT_ID,
        'client_secret' => GOOGLE_CLIENT_SECRET,
        'redirect_uri'  => GOOGLE_REDIRECT_URI,
        'grant_type'    => 'authorization_code',
    ]);

    if (empty($token_data['access_token'])) {
        $err = $token_data['error_description'] ?? 'Unknown token error';
        throw new RuntimeException("Token exchange failed: $err");
    }

    $access_token = $token_data['access_token'];

    /* ── 2e. Fetch user info from Google ────────────────────────────────── */
    $google_user = curl_get_bearer(GOOGLE_USERINFO_URL, $access_token);

    if (empty($google_user['email'])) {
        throw new RuntimeException('Could not retrieve email from Google.');
    }

    // Sanitise fields coming from Google
    $google_id   = $google_user['sub']            ?? '';
    $email       = strtolower(trim($google_user['email']));
    $full_name   = trim($google_user['name']      ?? '');
    $verified    = (bool) ($google_user['email_verified'] ?? false);

    if (!$verified) {
        abort('Your Google account email is not verified. Please verify it first.');
    }

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        abort('Invalid email received from Google.');
    }

    /* ── 2f. Find or create user in database ────────────────────────────── */
    // Match on google_id first (returning users), then on email, which links
    // an existing account.
    $user = null;

    // 1. Look up by google_id
    $stmt = $conn->prepare(
        "SELECT *
         FROM users
         WHERE google_id = ?
         LIMIT 1"
    );
    $stmt->bind_param('s', $google_id);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // 2. Fall back to email match (link existing account)
    if (!$user) {
        $stmt = $conn->prepare(
            "SELECT *
             FROM users
             WHERE email = ?
             LIMIT 1"
        );
        $stmt->bind_param('s', $email);
        $stmt->execute();
        $user = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if ($user) {
            // Link google_id to the existing account. Google has just proved
            // who owns this email; whoever made the account never did, so the
            // old password (and reset links) must stop working.
            $upd = $conn->prepare(
                "UPDATE users
                 SET google_id = ?, password = NULL
                 WHERE id = ?"
            );
            $upd->bind_param('si', $google_id, $user['id']);
            $upd->execute();
            $upd->close();
            $del = $conn->prepare('DELETE FROM forgot_password WHERE user_id = ?');
            $del->bind_param('i', $user['id']);
            $del->execute();
        }
    }

    // 3. Create new user if neither matched
    if (!$user) {
        // Generate a unique username from the email prefix
        $base_username = preg_replace('/[^a-z0-9_]/', '', strtolower(
            substr($email, 0, strpos($email, '@'))
        ));
        $base_username = $base_username ?: 'user';

        // Ensure uniqueness — append random suffix if taken
        $username = $base_username;
        $check    = $conn->prepare("SELECT id FROM users WHERE username = ? LIMIT 1");

        for ($i = 0; $i < 10; $i++) {
            $check->bind_param('s', $username);
            $check->execute();
            $check->store_result();
            if ($check->num_rows === 0) break;
            $username = $base_username . '_' . rand(100, 9999);
        }
        $check->close();

        // No password for Google-only accounts (NULL)
        $ins = $conn->prepare(
            "INSERT INTO users (full_name, username, email, password, google_id, created_at)
             VALUES (?, ?, ?, NULL, ?, NOW())"
        );
        $ins->bind_param('ssss', $full_name, $username, $email, $google_id);

        if (!$ins->execute()) {
            throw new RuntimeException('Failed to create user account: ' . $conn->error);
        }

        $new_id = $ins->insert_id;
        $ins->close();

        $user = [
            'id'        => $new_id,
            'full_name' => $full_name,
            'username'  => $username,
            'email'     => $email,
        ];
    }

    if (!empty($user['is_archived'])) {
        abort('This account is closed. Please contact us if you need it back.');
    }

    /* ── 2g. Start authenticated session ────────────────────────────────── */
    session_regenerate_id(true);   // prevent session fixation

    // Stored as is, like logins.php: pages escape these when printing them.
    $_SESSION['user'] = [
        'id'        => (int) $user['id'],
        'full_name' => $user['full_name'],
        'username'  => $user['username'],
        'email'     => $user['email'],
        'auth'      => 'google',
        'key'       => customer_session_key($conn, (int) $user['id']),
    ];
    $_SESSION['login_time'] = time();

    // Rotate CSRF token after login
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    header('Location: ' . pop_post_login_redirect(GOOGLE_LOGIN_SUCCESS_URL));
    exit();

} catch (RuntimeException $e) {
    // Log the real error, show a safe message to the user
    error_log('[Google OAuth] ' . $e->getMessage());
    abort('Google login failed. Please try again or use email/password.');
}