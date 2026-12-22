<?php
// Session hardening — must come before session_start()
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/session_boot.php';

/* ── Session messages ─────────────────────────────────────────────────── */
$login_error  = $_SESSION['login_error']   ?? '';
$signup_error = $_SESSION['signup_error']  ?? '';
$guest_error  = $_SESSION['guest_error']   ?? '';
$success      = $_SESSION['signup_success'] ?? $_SESSION['logout_success'] ?? '';

unset(
    $_SESSION['login_error'],
    $_SESSION['signup_error'],
    $_SESSION['guest_error'],
    $_SESSION['signup_success'],
    $_SESSION['logout_success']
);

// ── CSRF token (used by the signup form below; signup.php verifies it) ────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Auto-flip to signup side when signup validation fails
$flip = !empty($signup_error);

// Which top-level screen should be showing on load?
//   choice  → the "Member or Guest" picker (default landing state)
//   member  → the login / signup flip card
//   guest   → the quick guest-access form
$view = 'choice';
if ($login_error || $signup_error) {
    $view = 'member';
} elseif ($guest_error) {
    $view = 'guest';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rewind Studio | Login</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@500;600;700;800&family=Inter:wght@300;400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">

    <style>
        /* ── Reset & Tokens ──────────────────────────────────────────────── */
        *, *::before, *::after { margin: 0; padding: 0; box-sizing: border-box; }

        :root {
            --gold: #8a8d91;
            --gold-light: #c8cacd;
            --gold-dim: rgba(138,141,145,0.28);
            --gold-bdr: rgba(138,141,145,0.45);
            --glass-bg:   rgba(255,255,255,0.5);
            --glass-bg2:  rgba(255,255,255,0.45);
            --glass-bdr:  rgba(255,255,255,0.13);
            --white:      #ffffff;
            --off-white:  rgba(255,255,255,0.88);
            --muted:      rgba(255,255,255,0.52);
            --c-green: #000000;
            --c-red: #000000;
            --c-yellow: #000000;
            --c-blue: #000000;
            --radius-sm:  10px;
            --radius-md:  16px;
            --radius-lg:  22px;
            --blur:       blur(20px);
            --transition: 0.26s ease;
            --shadow-lg:  0 24px 64px rgba(0,0,0,0.55);
        }

        html { scroll-behavior: smooth; }

        body {
            font-family: 'Inter', sans-serif;
            min-height: 100vh;
            color: #000000;
            line-height: 1.6;
            -webkit-font-smoothing: antialiased;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 28px 20px;
            overflow-x: hidden;
            background: #ffffff;
            background-size: cover;
            background-position: center;
            background-attachment: fixed;
        }

        /* ── Outer stage: holds whichever screen is active ──────────────── */
        .stage {
            position: relative;
            z-index: 1;
            width: 100%;
            max-width: 470px;
        }

        .screen {
            display: none;
        }
        .screen.active {
            display: block;
            animation: screenIn 0.38s var(--ease-out, ease) both;
        }

        @keyframes screenIn {
            /* no opacity here: fading a wrapper turns off the blur of the card in it */
            from { transform: translateY(10px); }
            to   { transform: translateY(0); }
        }

        /* ══════════════════════════════════════════════════════════════════
           CHOICE SCREEN — pick Member or Guest
        ══════════════════════════════════════════════════════════════════ */
        .choice-panel {
            padding: 42px 38px 36px;
            border-radius: var(--radius-lg);
            background: var(--glass-bg);
            backdrop-filter: var(--blur);
            -webkit-backdrop-filter: var(--blur);
            border: 1px solid #000000;
            box-shadow: var(--shadow-lg);
        }

        .choice-options {
            display: flex;
            flex-direction: column;
            gap: 14px;
            margin-top: 26px;
        }

        .choice-card {
            display: flex;
            align-items: center;
            gap: 16px;
            width: 100%;
            padding: 18px 20px;
            border-radius: var(--radius-md);
            border: 1.5px solid #000000;
            background: #ffffff;
            color: #000000;
            cursor: pointer;
            text-align: left;
            font-family: 'Inter', sans-serif;
            transition: transform var(--transition), box-shadow var(--transition), background var(--transition);
        }

        .choice-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 24px rgba(0,0,0,0.18);
        }

        .choice-card .choice-icon {
            flex-shrink: 0;
            width: 46px;
            height: 46px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            background: #000000;
            color: #ffffff;
        }

        .choice-card.guest-card .choice-icon {
            background: #ffffff;
            color: #000000;
            border: 1.5px solid #000000;
        }

        .choice-card .choice-text { flex: 1; }

        .choice-card .choice-title {
            display: block;
            font-family: 'Poppins', serif;
            font-size: 1.02rem;
            font-weight: 700;
            margin-bottom: 3px;
        }

        .choice-card .choice-desc {
            display: block;
            font-size: 0.8rem;
            color: #3a3a3a;
            line-height: 1.4;
        }

        .choice-card .choice-arrow {
            flex-shrink: 0;
            font-size: 0.85rem;
            opacity: 0.6;
            transition: transform var(--transition);
        }

        .choice-card:hover .choice-arrow { transform: translateX(4px); }

        .choice-footer {
            margin-top: 26px;
            text-align: center;
        }

        /* ── Back button used on member & guest screens ─────────────────── */
        .back-row {
            margin-bottom: 18px;
        }

        .back-to-choice {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: none;
            border: none;
            color: #000000;
            font-size: 0.8rem;
            font-weight: 600;
            cursor: pointer;
            padding: 0;
            font-family: 'Inter', sans-serif;
            opacity: 0.75;
            transition: opacity var(--transition);
        }

        .back-to-choice:hover { opacity: 1; text-decoration: underline; }

        /* ══════════════════════════════════════════════════════════════════
           MEMBER SCREEN — existing flip-card login / signup
        ══════════════════════════════════════════════════════════════════ */
        .card-container {
            position: relative;
            width: 100%;
            perspective: 1800px;
        }

        /* ── Flip card ───────────────────────────────────────────────────── */
        .card {
            position: relative;
            width: 100%;
            transform-style: preserve-3d;
            transition: transform 0.75s cubic-bezier(0.45, 0.05, 0.15, 1.0);
        }

        .card.flip { transform: rotateY(180deg); }

        /* ── Front & Back shared ─────────────────────────────────────────── */
        .front,
        .back {
            position: relative;   /* the side you see sets the height of the card */
            width: 100%;
            padding: 42px 38px 36px;
            border-radius: var(--radius-lg);
            background: var(--glass-bg);
            backdrop-filter: var(--blur);
            -webkit-backdrop-filter: var(--blur);
            border: 1px solid #000000;
            box-shadow: var(--shadow-lg);
            transition: box-shadow 0.4s var(--ease-out);
            backface-visibility: hidden;
            -webkit-backface-visibility: hidden;
            overflow-y: auto;
            overflow-x: hidden;
        }

        .front:hover, .back:hover { box-shadow: var(--shadow-glow); }

        .back { transform: rotateY(180deg); }

        /* the side turned away takes no room */
        .card:not(.flip) .back,
        .card.flip .front {
            position: absolute;
            top: 0; left: 0;
            height: 100%;
        }

        /* ── Brand header ────────────────────────────────────────────────── */
        .card-brand {
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
            margin-bottom: 28px;
        }

        .brand-logo-wrap {
            width: 58px;
            height: 58px;
            border-radius: 50%;
            background: #ffffff;
            border: 2px solid #000000;
            box-shadow: 0 1px 3px rgba(0,0,0,0.15);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.4rem;
            color: #000000;
            flex-shrink: 0;
        }

        .brand-logo-wrap img {
            width: 100%;
            height: 100%;
            border-radius: 50%;
            object-fit: cover;
        }

        .brand-eyebrow {
            font-size: 0.7rem;
            letter-spacing: 0.14em;
            text-transform: uppercase;
            color: #000000;
            font-weight: 600;
        }

        .brand-title {
            font-family: 'Poppins', serif;
            font-size: 1.7rem;
            font-weight: 700;
            color: #000000;
            letter-spacing: 0.01em;
            line-height: 1.1;
            text-align: center;
        }

        .brand-sub {
            font-size: 0.82rem;
            color: #000000;
            text-align: center;
            letter-spacing: 0.04em;
        }

        /* ── Alerts ──────────────────────────────────────────────────────── */
        .alert {
            display: flex;
            align-items: flex-start;
            gap: 9px;
            padding: 12px 15px;
            border-radius: var(--radius-sm);
            font-size: 0.84rem;
            font-weight: 500;
            margin-bottom: 20px;
            line-height: 1.5;
        }

        .alert i { margin-top: 2px; flex-shrink: 0; font-size: 0.8rem; }

        .alert-success { background: rgba(255,255,255,0.55); backdrop-filter: var(--blur); -webkit-backdrop-filter: var(--blur); border: 1px solid #000000;  color: #000000; }
        .alert-error   { background: rgba(255,255,255,0.55); backdrop-filter: var(--blur); -webkit-backdrop-filter: var(--blur); border: 1px solid #000000; color: #000000; }

        /* ── Divider ─────────────────────────────────────────────────────── */
        .section-divider {
            display: flex;
            align-items: center;
            gap: 12px;
            margin: 20px 0;
            color: #000000;
            font-size: 0.72rem;
            letter-spacing: 0.1em;
        }

        .section-divider::before,
        .section-divider::after {
            content: '';
            flex: 1;
            height: 1px;
            background: #ffffff;
        }

        /* ── Form groups ─────────────────────────────────────────────────── */
        .form-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
            margin-bottom: 15px;
        }

        .form-label {
            font-size: 0.76rem;
            font-weight: 600;
            letter-spacing: 0.07em;
            text-transform: uppercase;
            color: #000000;
        }

        .input-wrap { position: relative; }

        .input-icon {
            position: absolute;
            left: 14px;
            top: 50%;
            transform: translateY(-50%);
            color: #000000;
            font-size: 0.8rem;
            opacity: 0.65;
            pointer-events: none;
            transition: opacity var(--transition);
        }

        .input-wrap:focus-within .input-icon { opacity: 1; }

        .form-input {
            width: 100%;
            padding: 13px 14px 13px 40px;
            border-radius: var(--radius-sm);
            border: 1px solid #000000;
            background: #ffffff;
            color: #000000;
            font-family: 'Inter', sans-serif;
            font-size: 0.9rem;
            outline: none;
            transition: border-color var(--transition), background var(--transition),
                        box-shadow var(--transition);
        }

        .form-input::placeholder { color: #000000; }

        .form-input:focus {
            border-color: #000000;
            background: #ffffff;
            box-shadow: 0 1px 3px rgba(0,0,0,0.15);
        }

        /* Password field with toggle */
        .form-input.has-toggle { padding-right: 50px; }

        .pw-toggle {
            position: absolute;
            right: 13px;
            top: 50%;
            transform: translateY(-50%);
            background: #ffffff;
            border: none;
            color: #000000;
            cursor: pointer;
            font-size: 0.82rem;
            padding: 4px;
            line-height: 1;
            transition: color var(--transition);
        }

        .pw-toggle:hover { color: #000000; }

        /* Forgot link */
        .forgot-row {
            display: flex;
            justify-content: flex-end;
            margin-top: 5px;
        }

        .forgot-link {
            font-size: 0.76rem;
            color: #000000;
            text-decoration: none;
            font-weight: 500;
            transition: color var(--transition);
        }

        .forgot-link:hover { color: #000000; text-decoration: underline; }

        /* ── Primary button ──────────────────────────────────────────────── */
        .btn-primary {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 30px;
            background: #ffffff;
            color: #000000;
            font-family: 'Inter', sans-serif;
            font-size: 0.92rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            margin-top: 4px;
            transition: transform var(--transition), box-shadow var(--transition),
                        filter var(--transition);
            position: relative;
            overflow: hidden;
        }

        .btn-primary::after {
            content: '';
            position: absolute;
            inset: 0;
            background: #ffffff;
            opacity: 0;
            transition: opacity var(--transition);
        }

        .btn-primary:hover {
            transform: translateY(-2px);
            box-shadow: 0 1px 3px rgba(0,0,0,0.15);
            filter: brightness(1.06);
        }

        .btn-primary:hover::after { opacity: 1; }

        /* Solid black primary variant, used on choice/guest screens where the
           translucent glass button would sit on a flat white panel. */
        .btn-primary.solid {
            background: #000000;
            color: #ffffff;
            border: 1px solid #000000;
        }
        .btn-primary.solid:hover { filter: brightness(1.15); }

        /* ── Google button ───────────────────────────────────────────────── */
        .btn-google {
            width: 100%;
            padding: 13px 14px;
            border-radius: 30px;
            border: 1px solid #000000;
            background: #ffffff;
            color: #000000;
            font-family: 'Inter', sans-serif;
            font-size: 0.88rem;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            transition: background var(--transition), border-color var(--transition),
                        transform var(--transition);
        }

        .btn-google:hover {
            background: #ffffff;
            border-color: #000000;
            transform: translateY(-2px);
        }

        .btn-google .g-icon { font-size: 1rem; }

        /* ── Footer area ─────────────────────────────────────────────────── */
        .card-footer {
            margin-top: 22px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
        }

        .home-btn {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 0.8rem;
            color: #000000;
            text-decoration: none;
            transition: color var(--transition);
        }

        .home-btn:hover { color: #000000; }

        .switch-row {
            font-size: 0.82rem;
            color: #000000;
            text-align: center;
        }

        .link-btn {
            background: none;
            border: none;
            color: #000000;
            cursor: pointer;
            font-size: 0.82rem;
            font-weight: 700;
            font-family: 'Inter', sans-serif;
            padding: 0;
            transition: color var(--transition);
        }

        .link-btn:hover { color: #000000; text-decoration: underline; }

        /* ══════════════════════════════════════════════════════════════════
           GUEST SCREEN
        ══════════════════════════════════════════════════════════════════ */
        .guest-panel {
            padding: 42px 38px 36px;
            border-radius: var(--radius-lg);
            background: var(--glass-bg);
            backdrop-filter: var(--blur);
            -webkit-backdrop-filter: var(--blur);
            border: 1px solid #000000;
            box-shadow: var(--shadow-lg);
        }

        .guest-note {
            display: flex;
            align-items: flex-start;
            gap: 9px;
            padding: 12px 15px;
            border-radius: var(--radius-sm);
            border: 1px dashed #000000;
            font-size: 0.8rem;
            line-height: 1.5;
            color: #2b2b2b;
            margin-top: 18px;
        }

        .guest-note i { margin-top: 2px; flex-shrink: 0; }

        /* ── Focus visible ───────────────────────────────────────────────── */
        :focus-visible {
            outline: 2px solid var(--gold);
            outline-offset: 3px;
            border-radius: 4px;
        }

        /* ── Reduced motion ──────────────────────────────────────────────── */
        @media (prefers-reduced-motion: reduce) {
            .card { transition-duration: 0.01ms !important; }
            *, *::before, *::after {
                animation-duration: 0.01ms !important;
                transition-duration: 0.01ms !important;
            }
        }

        /* ── Mobile ──────────────────────────────────────────────────────── */
        @media (max-width: 500px) {
            .front, .back { padding: 32px 22px 28px; }
            .brand-title  { font-size: 1.45rem; }
            body          { align-items: flex-start; padding-top: 36px; }
            .choice-panel, .guest-panel { padding: 32px 22px 28px; }
        }
    </style>
</head>
<body class="photo-page">

<div class="stage">

    <!-- ══════════════════════════════════════
         SCREEN 1 — CHOOSE MEMBER OR GUEST
    ═══════════════════════════════════════ -->
    <div class="screen choice-panel <?= $view === 'choice' ? 'active' : '' ?>" id="screenChoice">

        <div class="card-brand">
            <div class="brand-logo-wrap">
                <?php if (file_exists('logo.jpg')): ?>
                    <img src="logo.jpg" alt="Rewind Studio logo">
                <?php else: ?>
                    <i class="fa-solid fa-film" aria-hidden="true"></i>
                <?php endif; ?>
            </div>
            <div class="brand-eyebrow">Photography &amp; Prints</div>
            <h1 class="brand-title">Rewind Studio</h1>
            <p class="brand-sub">How would you like to continue?</p>
        </div>

        <?php if ($success): ?>
            <div class="alert alert-success" role="alert">
                <i class="fa-solid fa-circle-check"></i>
                <span><?= htmlspecialchars($success) ?></span>
            </div>
        <?php endif; ?>

        <div class="choice-options">
            <button type="button" class="choice-card member-card" onclick="showScreen('member')">
                <span class="choice-icon"><i class="fa-solid fa-user" aria-hidden="true"></i></span>
                <span class="choice-text">
                    <span class="choice-title">Login as Member</span>
                    <span class="choice-desc">Book sessions, track orders, and manage your profile.</span>
                </span>
                <i class="fa-solid fa-chevron-right choice-arrow" aria-hidden="true"></i>
            </button>

            <button type="button" class="choice-card guest-card" onclick="showScreen('guest')">
                <span class="choice-icon"><i class="fa-solid fa-user-clock" aria-hidden="true"></i></span>
                <span class="choice-text">
                    <span class="choice-title">Continue as Guest</span>
                    <span class="choice-desc">Book, message us, and track your booking status — just name &amp; email.</span>
                </span>
                <i class="fa-solid fa-chevron-right choice-arrow" aria-hidden="true"></i>
            </button>
        </div>

        <div class="choice-footer">
            <a href="index.php" class="home-btn">
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                Back to Home
            </a>
        </div>
    </div><!-- /screenChoice -->


    <!-- ══════════════════════════════════════
         SCREEN 2 — MEMBER (LOGIN / SIGNUP FLIP CARD)
    ═══════════════════════════════════════ -->
    <div class="screen <?= $view === 'member' ? 'active' : '' ?>" id="screenMember">

        <div class="back-row">
            <button type="button" class="back-to-choice" onclick="showScreen('choice')">
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                Choose a different way to continue
            </button>
        </div>

        <div class="card-container">
            <div id="authCard" class="card <?= $flip ? 'flip' : '' ?>">

                <!-- ══════════════════════════════════════
                     FRONT — LOGIN
                ═══════════════════════════════════════ -->
                <div class="front" aria-label="Login form">

                    <!-- Brand -->
                    <div class="card-brand">
                        <div class="brand-logo-wrap">
                            <?php if (file_exists('logo.jpg')): ?>
                                <img src="logo.jpg" alt="Rewind Studio logo">
                            <?php else: ?>
                                <i class="fa-solid fa-film" aria-hidden="true"></i>
                            <?php endif; ?>
                        </div>
                        <div class="brand-eyebrow">Photography &amp; Print</div>
                        <h1 class="brand-title">Rewind Studio</h1>
                        <p class="brand-sub">Sign in to your account</p>
                    </div>

                    <!-- Success / Error alerts -->
                    <?php if ($success): ?>
                        <div class="alert alert-success" role="alert">
                            <i class="fa-solid fa-circle-check"></i>
                            <span><?= htmlspecialchars($success) ?></span>
                        </div>
                    <?php endif; ?>

                    <?php if ($login_error): ?>
                        <div class="alert alert-error" role="alert">
                            <i class="fa-solid fa-triangle-exclamation"></i>
                            <span><?= htmlspecialchars($login_error) ?></span>
                        </div>
                    <?php endif; ?>

                    <!-- Login form -->
                    <form action="logins.php" method="POST" autocomplete="on" novalidate>

                        <div class="form-group">
                            <label class="form-label" for="login-user">Email or Username</label>
                            <div class="input-wrap">
                                <input
                                    type="text"
                                    id="login-user"
                                    name="username"
                                    class="form-input"
                                    placeholder="you@email.com"
                                    autocomplete="username"
                                    required
                                >
                                <i class="fa-solid fa-user input-icon" aria-hidden="true"></i>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="loginPass">Password</label>
                            <div class="input-wrap">
                                <input
                                    type="password"
                                    id="loginPass"
                                    name="password"
                                    class="form-input has-toggle"
                                    placeholder="Your password"
                                    autocomplete="current-password"
                                    required
                                >
                                <i class="fa-solid fa-lock input-icon" aria-hidden="true"></i>
                                <button type="button" class="pw-toggle" aria-label="Show / hide password"
                                        onclick="togglePw('loginPass','eye-login')">
                                    <i class="fa-solid fa-eye" id="eye-login"></i>
                                </button>
                            </div>
                            <div class="forgot-row">
                                <a href="forgot_password.php" class="forgot-link">Forgot Password?</a>
                            </div>
                        </div>

                        <button type="submit" class="btn-primary">
                            <i class="fa-solid fa-arrow-right-to-bracket"></i>
                            Sign In
                        </button>

                    </form>

                    <div class="section-divider">OR</div>

                    <!-- Google login -->
                    <button type="button" class="btn-google" onclick="loginWithGoogle()">
                        <i class="fab fa-google g-icon"></i>
                        Continue with Google
                    </button>

                    <!-- Footer -->
                    <div class="card-footer">
                        <div class="switch-row">
                            Don't have an account?&nbsp;
                            <button type="button" class="link-btn" onclick="flipCard()">
                                Create one free
                            </button>
                        </div>
                    </div>

                </div><!-- /front -->


                <!-- ══════════════════════════════════════
                     BACK — SIGN UP
                ═══════════════════════════════════════ -->
                <div class="back" aria-label="Sign up form">

                    <!-- Brand -->
                    <div class="card-brand">
                        <div class="brand-logo-wrap">
                            <?php if (file_exists('logo.jpg')): ?>
                                <img src="logo.jpg" alt="Rewind Studio logo">
                            <?php else: ?>
                                <i class="fa-solid fa-film" aria-hidden="true"></i>
                            <?php endif; ?>
                        </div>
                        <div class="brand-eyebrow">Join Rewind Studio</div>
                        <h1 class="brand-title">Create Account</h1>
                        <p class="brand-sub">It's free — takes 30 seconds</p>
                    </div>

                    <!-- Signup error alert -->
                    <?php if ($signup_error): ?>
                        <div class="alert alert-error" role="alert">
                            <i class="fa-solid fa-triangle-exclamation"></i>
                            <span><?= htmlspecialchars($signup_error) ?></span>
                        </div>
                    <?php endif; ?>

                    <!-- Signup form -->
                    <form action="signup.php" method="POST" autocomplete="off" novalidate>
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

                        <div class="form-group">
                            <label class="form-label" for="su-username">Username</label>
                            <div class="input-wrap">
                                <input
                                    type="text"
                                    id="su-username"
                                    name="username"
                                    class="form-input"
                                    placeholder="e.g. juan_dela_cruz"
                                    maxlength="30"
                                    autocomplete="username"
                                    required
                                >
                                <i class="fa-solid fa-at input-icon" aria-hidden="true"></i>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="su-fullname">Full Name</label>
                            <div class="input-wrap">
                                <input
                                    type="text"
                                    id="su-fullname"
                                    name="full_name"
                                    class="form-input"
                                    placeholder="Your full name"
                                    maxlength="80"
                                    autocomplete="name"
                                    required
                                >
                                <i class="fa-solid fa-id-card input-icon" aria-hidden="true"></i>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="su-email">Email</label>
                            <div class="input-wrap">
                                <input
                                    type="email"
                                    id="su-email"
                                    name="email"
                                    class="form-input"
                                    placeholder="you@email.com"
                                    maxlength="120"
                                    autocomplete="email"
                                    required
                                >
                                <i class="fa-solid fa-envelope input-icon" aria-hidden="true"></i>
                            </div>
                        </div>

                        <div class="form-group">
                            <label class="form-label" for="signupPass">Password</label>
                            <div class="input-wrap">
                                <input
                                    type="password"
                                    id="signupPass"
                                    name="password"
                                    class="form-input has-toggle"
                                    placeholder="Min 8 chars"
                                    maxlength="128"
                                    autocomplete="new-password"
                                    required
                                >
                                <i class="fa-solid fa-lock input-icon" aria-hidden="true"></i>
                                <button type="button" class="pw-toggle" aria-label="Show / hide password"
                                        onclick="togglePw('signupPass','eye-signup')">
                                    <i class="fa-solid fa-eye" id="eye-signup"></i>
                                </button>
                            </div>
                        </div>

                        <button type="submit" class="btn-primary">
                            <i class="fa-solid fa-user-plus"></i>
                            Create Account
                        </button>

                    </form>

                    <!-- Footer -->
                    <div class="card-footer">
                        <div class="switch-row">
                            Already have an account?&nbsp;
                            <button type="button" class="link-btn" onclick="flipCard()">
                                Sign in instead
                            </button>
                        </div>
                    </div>

                </div><!-- /back -->

            </div><!-- /card -->
        </div><!-- /card-container -->
    </div><!-- /screenMember -->


    <!-- ══════════════════════════════════════
         SCREEN 3 — GUEST QUICK ACCESS
    ═══════════════════════════════════════ -->
    <div class="screen guest-panel <?= $view === 'guest' ? 'active' : '' ?>" id="screenGuest">

        <div class="back-row">
            <button type="button" class="back-to-choice" onclick="showScreen('choice')">
                <i class="fa-solid fa-arrow-left" aria-hidden="true"></i>
                Choose a different way to continue
            </button>
        </div>

        <div class="card-brand">
            <div class="brand-logo-wrap">
                <?php if (file_exists('logo.jpg')): ?>
                    <img src="logo.jpg" alt="Rewind Studio logo">
                <?php else: ?>
                    <i class="fa-solid fa-film" aria-hidden="true"></i>
                <?php endif; ?>
            </div>
            <div class="brand-eyebrow">Quick Access</div>
            <h1 class="brand-title">Continue as Guest</h1>
            <p class="brand-sub">Name &amp; email — no password needed</p>
        </div>

        <?php if ($guest_error): ?>
            <div class="alert alert-error" role="alert">
                <i class="fa-solid fa-triangle-exclamation"></i>
                <span><?= htmlspecialchars($guest_error) ?></span>
            </div>
        <?php endif; ?>

        <form action="guest_login.php" method="POST" autocomplete="off" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

            <div class="form-group">
                <label class="form-label" for="guest-name">Your Name</label>
                <div class="input-wrap">
                    <input
                        type="text"
                        id="guest-name"
                        name="guest_name"
                        class="form-input"
                        placeholder="e.g. Juan Dela Cruz"
                        maxlength="50"
                        autocomplete="name"
                        required
                    >
                    <i class="fa-solid fa-user input-icon" aria-hidden="true"></i>
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="guest-email">Email</label>
                <div class="input-wrap">
                    <input
                        type="email"
                        id="guest-email"
                        name="guest_email"
                        class="form-input"
                        placeholder="you@email.com"
                        maxlength="120"
                        autocomplete="email"
                        required
                    >
                    <i class="fa-solid fa-envelope input-icon" aria-hidden="true"></i>
                </div>
            </div>

            <button type="submit" class="btn-primary solid">
                <i class="fa-solid fa-eye"></i>
                Continue as Guest
            </button>
        </form>

        <div class="guest-note">
            <i class="fa-solid fa-circle-info" aria-hidden="true"></i>
            <span>Guests get full access — booking, booking status, messages, and customer service — with just a name and email, no password required. Set a password anytime in your profile to keep this account and log back in later.</span>
        </div>
    </div><!-- /screenGuest -->

</div><!-- /stage -->

<script>
/* ── Password visibility toggle ─────────────────────────────────────── */
function togglePw(inputId, iconId) {
    const input = document.getElementById(inputId);
    const icon  = document.getElementById(iconId);
    const show  = input.type === 'password';
    input.type  = show ? 'text' : 'password';
    icon.className = show ? 'fa-solid fa-eye-slash' : 'fa-solid fa-eye';
}

/* ── Card flip (member login <-> signup) ───────────────────────────── */
function flipCard() {
    document.getElementById('authCard').classList.toggle('flip');
}

/* ── Top-level screen switching (choice / member / guest) ──────────── */
function showScreen(name) {
    document.querySelectorAll('.screen').forEach(function (el) {
        el.classList.remove('active');
    });
    const target = document.getElementById(
        name === 'member' ? 'screenMember' : (name === 'guest' ? 'screenGuest' : 'screenChoice')
    );
    if (target) target.classList.add('active');
    focusActiveScreen();
}

/* ── Google login (placeholder) ─────────────────────────────────────── */
function loginWithGoogle() {
    window.location.href = 'google_auth.php?action=login';
}

/* ── Auto-focus whichever field makes sense on the active screen ────── */
function focusActiveScreen() {
    const active = document.querySelector('.screen.active');
    if (!active) return;
    let target = null;
    if (active.id === 'screenMember') {
        const isFlipped = document.getElementById('authCard').classList.contains('flip');
        target = isFlipped
            ? document.getElementById('su-username')
            : document.getElementById('login-user');
    } else if (active.id === 'screenGuest') {
        target = document.getElementById('guest-name');
    }
    if (target) target.focus();
}

document.addEventListener('DOMContentLoaded', focusActiveScreen);
</script>

</body>
</html>