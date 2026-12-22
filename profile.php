<?php
/**
 * profile.php — Customer: view and edit personal info, change password.
 */
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/login_limits.php';

if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION['user']['id'];

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/** What is wrong with the current password that was typed, or null when it is right. */
function current_password_error(mysqli $conn, int $user_id, string $hash, string $wrong): ?string
{
    $limits = login_limits('profile', "#$user_id");
    if (login_blocked($conn, $limits)) {
        return LOGIN_LIMIT_MESSAGE;
    }
    $typed = $_POST['current_password'] ?? '';
    if (is_string($typed) && password_verify($typed, $hash)) {
        login_attempts_clear($conn, $limits);
        return null;
    }
    login_attempt_add($conn, $limits);
    return $wrong;
}

/* ── Handle form submissions ──────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf_ok = hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '');

    if (!$csrf_ok) {
        $_SESSION['msg'] = ['type' => 'error', 'text' => 'Security token mismatch. Please try again.'];
        header("Location: profile.php");
        exit();
    }

    /* ── Update personal info ────────────────────────────────────────── */
    if (isset($_POST['update_profile'])) {
        $full_name = trim($_POST['full_name'] ?? '');
        $username  = trim($_POST['username']  ?? '');
        $email     = trim($_POST['email']     ?? '');

        $errors = [];

        $stmt = $conn->prepare("SELECT username, email, password, google_id FROM users WHERE id = ?");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $old = $stmt->get_result()->fetch_assoc();
        $email_changed = strcasecmp($email, (string) $old['email']) !== 0;
        $unlink_google = $email_changed && !empty($old['google_id']);

        if ($full_name === '') $errors[] = "Full name is required.";
        if (mb_strlen($full_name) > 100) $errors[] = "Full name must be 100 characters or fewer.";
        if ($username === '')  $errors[] = "Username is required.";
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = "Please enter a valid email address.";
        } elseif (mb_strlen($email) > 100) {
            $errors[] = "Email must be 100 characters or fewer.";
        }

        // Same rule as signup.php. Without it, someone could take another
        // person's email as their username and block that person's login.
        if ($username !== '' && $username !== $old['username'] && !preg_match('/^[a-zA-Z0-9_]{3,30}$/', $username)) {
            $errors[] = "Username must be 3–30 characters and contain only letters, numbers, or underscores.";
        }
        if ($unlink_google && empty($old['password'])) {
            $errors[] = "Please set a password first. Google login stops working for this account when its email changes.";
        }

        // The email is the key to the account (password resets go there), so an
        // open browser alone is not enough to change it.
        if ($email_changed && !empty($old['password'])
            && ($error = current_password_error($conn, $user_id, $old['password'], "To change your email, please enter your current password."))) {
            $errors[] = $error;
        }

        if (empty($errors)) {
            // Make sure username/email aren't already taken by someone else
            $check = $conn->prepare("SELECT id FROM users WHERE (email = ? OR username = ?) AND id != ? LIMIT 1");
            $check->bind_param("ssi", $email, $username, $user_id);
            $check->execute();
            if ($check->get_result()->num_rows > 0) {
                $errors[] = "That username or email is already in use by another account.";
            }
        }

        if (empty($errors)) {
            $update = $conn->prepare("UPDATE users SET full_name = ?, username = ?, email = ? WHERE id = ?");
            $update->bind_param("sssi", $full_name, $username, $email, $user_id);

            if ($update->execute()) {
                if ($email_changed) {
                    // Google and reset links proved the old email, not this one
                    foreach (["UPDATE users SET google_id = NULL WHERE id = ?", "DELETE FROM forgot_password WHERE user_id = ?"] as $sql) {
                        $stmt = $conn->prepare($sql);
                        $stmt->bind_param("i", $user_id);
                        $stmt->execute();
                    }
                    $_SESSION['user']['key'] = customer_session_key($conn, $user_id);
                }
                // Keep session data in sync
                $_SESSION['user']['full_name'] = $full_name;
                $_SESSION['user']['email']     = $email;

                $_SESSION['msg'] = ['type' => 'success', 'text' => 'Your profile has been updated.'
                    . ($unlink_google ? ' Google login was removed because the email changed, so please log in with your password.' : '')];
            } else {
                $_SESSION['msg'] = ['type' => 'error', 'text' => 'Something went wrong. Please try again.'];
            }
        } else {
            $_SESSION['msg'] = ['type' => 'error', 'text' => implode(' ', $errors)];
        }

        header("Location: profile.php");
        exit();
    }

    /* ── Change password ─────────────────────────────────────────────── */
    if (isset($_POST['change_password'])) {
        $new_password      = $_POST['new_password']      ?? '';
        $confirm_password  = $_POST['confirm_password']  ?? '';

        $stmt = $conn->prepare("SELECT password FROM users WHERE id = ? LIMIT 1");
        $stmt->bind_param("i", $user_id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();

        $errors = [];
        $has_password = !empty($row['password']);

        // Accounts created via Google/Facebook may not have a password yet —
        // in that case there's nothing to verify, they're just setting one.
        if ($has_password && ($error = current_password_error($conn, $user_id, $row['password'], "Current password is incorrect."))) {
            $errors[] = $error;
        }
        if (strlen($new_password) < 8) {
            $errors[] = "New password must be at least 8 characters.";
        }
        if ($new_password !== $confirm_password) {
            $errors[] = "New password and confirmation do not match.";
        }

        if (empty($errors)) {
            $hashed = password_hash($new_password, PASSWORD_DEFAULT);
            $update = $conn->prepare("UPDATE users SET password = ? WHERE id = ?");
            $update->bind_param("si", $hashed, $user_id);

            if ($update->execute()) {
                $del = $conn->prepare("DELETE FROM forgot_password WHERE user_id = ?"); // old reset links stop working
                $del->bind_param("i", $user_id);
                $del->execute();
                $_SESSION['csrf_token'] = bin2hex(random_bytes(32)); // rotate after sensitive action
                $_SESSION['user']['key'] = customer_session_key($conn, $user_id); // other browsers are logged out
                $_SESSION['msg'] = ['type' => 'success', 'text' => 'Your password has been changed.'];
            } else {
                $_SESSION['msg'] = ['type' => 'error', 'text' => 'Something went wrong. Please try again.'];
            }
        } else {
            $_SESSION['msg'] = ['type' => 'error', 'text' => implode(' ', $errors)];
        }

        header("Location: profile.php");
        exit();
    }
}

/* ── Load current user data ──────────────────────────────────────────── */
$stmt = $conn->prepare("SELECT full_name, username, email, password, google_id, facebook_id, created_at FROM users WHERE id = ? LIMIT 1");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();

if (!$user) {
    header("Location: login.php");
    exit();
}

$has_password  = !empty($user['password']);
$linked_google   = !empty($user['google_id']);
$linked_facebook = !empty($user['facebook_id']);
$linked_social   = $linked_google || $linked_facebook;
$member_since    = !empty($user['created_at']) ? date('F Y', strtotime($user['created_at'])) : null;

$current = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile — Rewind Studio</title>
    <link rel="stylesheet" href="booking_status_v11.css?v=<?= @filemtime(__DIR__ . '/booking_status_v11.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .profile-container {
            width: 100%;
            max-width: 880px;
            display: flex;
            flex-direction: column;
            gap: 22px;
        }

        /* ── Identity header ──────────────────────────────────────────── */
        .profile-header {
            display: flex;
            align-items: center;
            gap: 22px;
            padding: 28px 32px;
        }
        .profile-header:hover {
            transform: none !important;
            box-shadow: var(--shadow-sm) !important;
            border-color: var(--glass-border) !important;
        }

        .profile-avatar {
            width: 76px;
            height: 76px;
            border-radius: 50%;
            flex-shrink: 0;
            background: linear-gradient(135deg, var(--accent), var(--accent-dark));
            color: var(--accent-text-on);
            display: flex;
            align-items: center;
            justify-content: center;
            font-family: var(--font-display);
            font-size: 1.7rem;
            font-weight: 700;
            box-shadow: var(--shadow-md);
        }

        .profile-identity { min-width: 0; flex: 1; }

        .profile-identity h2 {
            font-family: var(--font-display);
            font-size: 1.35rem;
            font-weight: 700;
            color: #0a0a0a;
            line-height: 1.2;
        }

        .profile-identity .username {
            font-size: 0.88rem;
            color: var(--text-tertiary);
            margin-top: 2px;
        }

        .profile-meta-row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px 10px;
            margin-top: 12px;
        }

        .profile-meta-row .meta-text {
            font-size: 0.78rem;
            color: var(--text-tertiary);
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }

        /* Badge color variants layered on top of the shared .badge styling */
        .badge--success { background: var(--success-bg) !important; color: var(--success) !important; border-color: var(--success) !important; }
        .badge--neutral  { background: #f4f4f4 !important; color: #55555a !important; border-color: #d8d8d8 !important; }
        .badge--info     { background: var(--info-bg) !important; color: var(--info) !important; border-color: var(--info) !important; }

        /* ── Section cards ─────────────────────────────────────────────── */
        .profile-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 22px;
            align-items: start;
        }

        .profile-card {
            padding: 28px 32px;
        }

        .card-heading {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 4px;
        }

        .card-heading .card-icon {
            width: 34px;
            height: 34px;
            border-radius: var(--radius-sm);
            background: var(--glass-bg-strong);
            border: 1px solid var(--glass-border);
            display: flex;
            align-items: center;
            justify-content: center;
            color: var(--accent-dark);
            font-size: 0.85rem;
            flex-shrink: 0;
        }

        .profile-card h2 {
            font-family: var(--font-display);
            font-size: 1.08rem;
            font-weight: 700;
            color: #0a0a0a;
        }

        .profile-card .card-sub {
            font-size: 0.82rem;
            color: var(--text-tertiary);
            margin-bottom: 22px;
            line-height: 1.5;
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-bottom: 16px;
        }

        .form-label {
            font-size: 0.72rem;
            font-weight: 600;
            letter-spacing: 0.06em;
            text-transform: uppercase;
            color: var(--text-secondary);
        }

        .input-icon-group { position: relative; }
        .input-icon-group i {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            font-size: 0.82rem;
            color: var(--text-tertiary);
            pointer-events: none;
        }
        .input-icon-group input { padding-left: 38px !important; }

        .form-group input {
            padding: 12px 14px;
            font-size: 0.92rem;
            width: 100%;
        }

        .form-hint {
            font-size: 0.78rem;
            color: var(--text-tertiary);
        }

        .btn-block {
            display: block;
            width: 100%;
            text-align: center;
            padding: 12px;
            font-size: 0.92rem;
            margin-top: 6px;
        }

        /* Quiet trust note under the password form */
        .security-note {
            display: flex;
            align-items: flex-start;
            gap: 8px;
            margin-top: 16px;
            padding: 11px 14px;
            border-radius: var(--radius-sm);
            background: var(--glass-bg);
            border: 1px solid var(--glass-border);
            font-size: 0.78rem;
            color: var(--text-tertiary);
            line-height: 1.5;
        }
        .security-note i { margin-top: 2px; color: var(--accent-dark); flex-shrink: 0; }

        .alert {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 13px 16px;
            border-radius: var(--radius-sm);
            font-size: 0.88rem;
            font-weight: 500;
            line-height: 1.5;
        }
        .alert i { margin-top: 2px; flex-shrink: 0; }
        .alert-error   { background: var(--danger-bg);  border: 1px solid var(--danger);  color: var(--danger); }
        .alert-success { background: var(--success-bg); border: 1px solid var(--success); color: var(--success); }

        /* ═══════════════ MOBILE ═══════════════ */
        @media (max-width: 860px) {
            .profile-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 640px) {
            section.hero { padding: 16px 12px 24px; }
            .profile-header { flex-direction: column; align-items: flex-start; padding: 22px 20px; gap: 14px; }
            .profile-card { padding: 22px 20px; }
        }
    </style>
</head>
<body>

<div class="admin-layout">

<?php include 'customer_sidebar.php'; ?>

<main class="main">

    <div class="topbar">
        <div class="topbar-left">
            <button class="sidebar-toggle" id="sidebarToggle"
                    aria-label="Toggle navigation" aria-expanded="false">
                <i class="fas fa-bars" aria-hidden="true"></i>
            </button>
            <div>
                <p class="topbar-eyebrow">Manage your account</p>
                <h1 class="topbar-title">My Profile</h1>
            </div>
        </div>
        <div class="admin-chip">
            <div class="admin-avatar" aria-hidden="true">
                <?= strtoupper(substr($_SESSION['user']['full_name'], 0, 1)) ?>
            </div>
            <span><?php echo htmlspecialchars($_SESSION['user']['full_name']); ?></span>
        </div>
    </div>

<section class="hero">
<div class="profile-container">

    <?php if (isset($_SESSION['msg'])): ?>
        <?php $msg = $_SESSION['msg']; unset($_SESSION['msg']); ?>
        <div class="alert alert-<?= htmlspecialchars($msg['type'], ENT_QUOTES, 'UTF-8') ?>"
             role="alert" aria-live="polite">
            <i class="fas <?= $msg['type'] === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"
               aria-hidden="true"></i>
            <?= htmlspecialchars($msg['text'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <!-- ── Identity header ──────────────────────────────────────────── -->
    <div class="card profile-header">
        <div class="profile-avatar" aria-hidden="true">
            <?= strtoupper(substr($user['full_name'], 0, 1)) ?>
        </div>
        <div class="profile-identity">
            <h2><?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?></h2>
            <div class="username">
                <?php if (!empty($user['username'])): ?>
                    @<?= htmlspecialchars($user['username'], ENT_QUOTES, 'UTF-8') ?> ·
                <?php endif; ?>
                <?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?>
            </div>
            <div class="profile-meta-row">
                <?php if ($linked_google): ?>
                    <span class="badge badge--success"><i class="fa-brands fa-google" aria-hidden="true"></i> Google connected</span>
                <?php endif; ?>
                <?php if ($linked_facebook): ?>
                    <span class="badge badge--success"><i class="fa-brands fa-facebook" aria-hidden="true"></i> Facebook connected</span>
                <?php endif; ?>
                <span class="badge <?= $has_password ? 'badge--info' : 'badge--neutral' ?>">
                    <i class="fas fa-key" aria-hidden="true"></i> <?= $has_password ? 'Password set' : 'No password yet' ?>
                </span>
                <?php if ($member_since): ?>
                    <span class="meta-text"><i class="fas fa-calendar" aria-hidden="true"></i> Member since <?= $member_since ?></span>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="profile-grid">

        <!-- ── Personal information ────────────────────────────────── -->
        <div class="card profile-card">
            <div class="card-heading">
                <span class="card-icon"><i class="fas fa-user" aria-hidden="true"></i></span>
                <h2>Personal Information</h2>
            </div>
            <p class="card-sub">Update your name, username, and email address.</p>

            <form action="profile.php" method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="update_profile" value="1">

                <div class="form-group">
                    <label class="form-label" for="full_name">Full Name</label>
                    <div class="input-icon-group">
                        <i class="fas fa-user" aria-hidden="true"></i>
                        <input type="text" id="full_name" name="full_name" required maxlength="100"
                               value="<?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="username">Username</label>
                    <div class="input-icon-group">
                        <i class="fas fa-at" aria-hidden="true"></i>
                        <input type="text" id="username" name="username" required
                               value="<?= htmlspecialchars($user['username'] ?? '', ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <div class="form-group">
                    <label class="form-label" for="email">Email</label>
                    <div class="input-icon-group">
                        <i class="fas fa-envelope" aria-hidden="true"></i>
                        <input type="email" id="email" name="email" required maxlength="100"
                               value="<?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8'); ?>">
                    </div>
                </div>

                <?php if ($has_password): ?>
                    <div class="form-group">
                        <label class="form-label" for="email_password">Current Password</label>
                        <div class="input-icon-group">
                            <i class="fas fa-lock" aria-hidden="true"></i>
                            <input type="password" id="email_password" name="current_password" autocomplete="current-password">
                        </div>
                        <span class="form-hint">Only needed when you change your email.</span>
                    </div>
                <?php endif; ?>

                <button type="submit" class="btn btn-primary btn-block">
                    <i class="fas fa-floppy-disk" style="margin-right:6px;" aria-hidden="true"></i>
                    Save Changes
                </button>
            </form>
        </div>

        <!-- ── Password ─────────────────────────────────────────────────── -->
        <div class="card profile-card">
            <div class="card-heading">
                <span class="card-icon"><i class="fas fa-shield-halved" aria-hidden="true"></i></span>
                <h2><?= $has_password ? 'Change Password' : 'Set a Password' ?></h2>
            </div>
            <p class="card-sub">
                <?php if ($has_password): ?>
                    Choose a new password. You'll need your current password to confirm.
                <?php elseif ($linked_social): ?>
                    Your account was created with Google/Facebook and has no password yet.
                    Set one if you'd like to be able to log in with your email too.
                <?php else: ?>
                    Set a password for your account.
                <?php endif; ?>
            </p>

            <form action="profile.php" method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                <input type="hidden" name="change_password" value="1">

                <?php if ($has_password): ?>
                    <div class="form-group">
                        <label class="form-label" for="current_password">Current Password</label>
                        <div class="input-icon-group">
                            <i class="fas fa-lock" aria-hidden="true"></i>
                            <input type="password" id="current_password" name="current_password" required autocomplete="current-password">
                        </div>
                    </div>
                <?php endif; ?>

                <div class="form-group">
                    <label class="form-label" for="new_password">New Password</label>
                    <div class="input-icon-group">
                        <i class="fas fa-key" aria-hidden="true"></i>
                        <input type="password" id="new_password" name="new_password" required minlength="8" autocomplete="new-password">
                    </div>
                    <span class="form-hint">At least 8 characters.</span>
                </div>

                <div class="form-group">
                    <label class="form-label" for="confirm_password">Confirm New Password</label>
                    <div class="input-icon-group">
                        <i class="fas fa-key" aria-hidden="true"></i>
                        <input type="password" id="confirm_password" name="confirm_password" required minlength="8" autocomplete="new-password">
                    </div>
                </div>

                <button type="submit" class="btn btn-primary btn-block">
                    <i class="fas fa-floppy-disk" style="margin-right:6px;" aria-hidden="true"></i>
                    <?= $has_password ? 'Update Password' : 'Set Password' ?>
                </button>
            </form>

            <div class="security-note">
                <i class="fas fa-lock" aria-hidden="true"></i>
                <span>Your password is hashed and never stored in plain text — not even we can see it.</span>
            </div>
        </div>

    </div>

</div>
</section>

</main><!-- /.main -->
</div><!-- /.admin-layout -->

<script>
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});
</script>

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollUser();</script>

</body>
</html>