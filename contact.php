<?php
/**
 * contact.php — Customer Service (Contact + FAQ)
 * Public page, not tied to any booking. Anyone (logged in or not) can send
 * a message; it's stored in contact_messages and emailed to the studio via
 * PHPMailer (same pattern as send_code.php). Uses the Post/Redirect/Get
 * pattern so refreshing the page never resubmits the form.
 */
require_once __DIR__ . '/session_boot.php';
require_once __DIR__ . '/config.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/contact_cookie_helpers.php';
require_once __DIR__ . '/login_limits.php';

// Every message sends an email and uses the AI limit, so count them in the
// database too: the session count is lost when cookies are cleared.
$contact_limits = ['contact|ip|' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') => 10];

// Safety net: create the replies table on the fly if the migration hasn't
// been run yet, so this page never hard-fails because of a missing table.
$conn->query(
    "CREATE TABLE IF NOT EXISTS contact_message_replies (
        id                 INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        contact_message_id INT UNSIGNED NOT NULL,
        reply_text         TEXT NOT NULL,
        replied_by         VARCHAR(150) NULL,
        sender             ENUM('admin','customer') NOT NULL DEFAULT 'admin',
        created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_contact_message_id (contact_message_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
);
$hasSenderCol = $conn->query("SHOW COLUMNS FROM contact_message_replies LIKE 'sender'");
if ($hasSenderCol && $hasSenderCol->num_rows === 0) {
    $conn->query("ALTER TABLE contact_message_replies ADD COLUMN sender ENUM('admin','customer') NOT NULL DEFAULT 'admin' AFTER replied_by");
}
$hasSeenCol = $conn->query("SHOW COLUMNS FROM contact_messages LIKE 'customer_seen'");
if ($hasSeenCol && $hasSeenCol->num_rows === 0) {
    $conn->query("ALTER TABLE contact_messages ADD COLUMN customer_seen TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
}
// SECURITY FIX: see migrations/add_user_id_to_contact_messages.sql — messages
// are now tied to the actual logged-in account (if any) at submission time,
// not just a self-reported email address, so "Your Messages" can't be
// spoofed by signing up with someone else's email.
$hasUserIdCol = $conn->query("SHOW COLUMNS FROM contact_messages LIKE 'user_id'");
if ($hasUserIdCol && $hasUserIdCol->num_rows === 0) {
    $conn->query("ALTER TABLE contact_messages ADD COLUMN user_id INT UNSIGNED NULL AFTER id, ADD INDEX idx_user_id (user_id)");
}

$current = basename($_SERVER['PHP_SELF']);
$loggedInNow = isset($_SESSION['user']);
$userName    = $_SESSION['user']['full_name'] ?? '';

// ── Which contact messages belong to THIS visitor? ───────────────────────
// SECURITY FIX: this used to match by comparing contact_messages.email to
// $_SESSION['user']['email']. That's not a safe identity check — signup.php
// never verifies that someone actually owns the email they typed in when
// creating an account (no confirmation link/code). That meant anyone could
// register a new account using a target's email address and immediately
// see, and even reply to, every Customer Service conversation ever sent
// from that email — a real cross-account data leak / impersonation bug.
//
// Fix: for logged-in users, match on user_id instead — a value the server
// sets itself from the authenticated session at the moment a message is
// submitted (see the INSERT below), never something a visitor can just
// type into a form. Anonymous (not-logged-in) submissions still use the
// signed rsp_contact_ids cookie, which was already tamper-proof.
$myContactIds = [];
if ($loggedInNow && !empty($_SESSION['user']['id'])) {
    $sessionUserId = (int) $_SESSION['user']['id'];
    $stmt = $conn->prepare(
        "SELECT id FROM contact_messages WHERE user_id = ? ORDER BY created_at DESC LIMIT 50"
    );
    $stmt->bind_param("i", $sessionUserId);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($r = $res->fetch_assoc()) {
        $myContactIds[] = (int) $r['id'];
    }
} elseif (!empty($_COOKIE['rsp_contact_ids'])) {
    // Signed cookie — see contact_cookie_helpers.php. A tampered/forged
    // cookie (e.g. someone editing document.cookie to add other visitors'
    // IDs) verifies as empty rather than being trusted.
    $myContactIds = rsp_verify_contact_ids($_COOKIE['rsp_contact_ids']);
}

// CSRF token
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Pull flash message set after a submit (see handling below)
$flash      = $_SESSION['contact_flash']      ?? '';
$flash_type = $_SESSION['contact_flash_type'] ?? 'success'; // 'success' | 'error'
$bot_reply_flash = $_SESSION['contact_bot_reply'] ?? '';
unset($_SESSION['contact_flash'], $_SESSION['contact_flash_type'], $_SESSION['contact_bot_reply']);

// Repopulate the form on validation error
$old = $_SESSION['contact_old'] ?? [];
unset($_SESSION['contact_old']);

// ── Handle submission ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'customer_reply') {

    $token      = $_POST['csrf_token'] ?? '';
    $contactId  = (int) ($_POST['contact_message_id'] ?? 0);
    $replyText  = trim($_POST['reply_text'] ?? '');

    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        $_SESSION['contact_flash']      = "Your session expired. Please try again.";
        $_SESSION['contact_flash_type'] = 'error';
    } elseif (!in_array($contactId, $myContactIds, true)) {
        $_SESSION['contact_flash']      = "We couldn't find that message.";
        $_SESSION['contact_flash_type'] = 'error';
    } elseif ($replyText === '' || mb_strlen($replyText) > 5000) {
        $_SESSION['contact_flash']      = "Please enter a reply (max 5000 characters).";
        $_SESSION['contact_flash_type'] = 'error';
    } elseif (login_blocked($conn, $contact_limits)) {
        $_SESSION['contact_flash']      = LOGIN_LIMIT_MESSAGE;
        $_SESSION['contact_flash_type'] = 'error';
    } else {
        $stmt = $conn->prepare("SELECT * FROM contact_messages WHERE id=?");
        $stmt->bind_param("i", $contactId);
        $stmt->execute();
        $origRow = $stmt->get_result()->fetch_assoc();

        if (!$origRow) {
            $_SESSION['contact_flash']      = "We couldn't find that message.";
            $_SESSION['contact_flash_type'] = 'error';
        } else {
            login_attempt_add($conn, $contact_limits);
            $custName = $origRow['name'];
            $insert = $conn->prepare(
                "INSERT INTO contact_message_replies (contact_message_id, reply_text, replied_by, sender)
                 VALUES (?, ?, ?, 'customer')"
            );
            $insert->bind_param("iss", $contactId, $replyText, $custName);
            $insert->execute();

            // Flag it as needing attention again so it shows up for the admin
            $statusUpd = $conn->prepare("UPDATE contact_messages SET status='new' WHERE id=?");
            $statusUpd->bind_param("i", $contactId);
            $statusUpd->execute();

            // Best-effort notification to the studio
            require_once __DIR__ . '/mail_helpers.php';
            $safeName  = htmlspecialchars($custName, ENT_QUOTES, 'UTF-8');
            $safeReply = nl2br(htmlspecialchars($replyText, ENT_QUOTES, 'UTF-8'));
            $htmlBody = "
                <p><strong>{$safeName}</strong> replied to their customer service message (\"" . htmlspecialchars($origRow['subject'], ENT_QUOTES, 'UTF-8') . "\"):</p>
                <p>{$safeReply}</p>
            ";
            $altBody = "{$custName} replied:\n\n{$replyText}";
            send_studio_email(
                'rewindstudio88@gmail.com',
                'Rewind Studio and Prints',
                "Customer replied: " . $origRow['subject'],
                $htmlBody,
                $altBody
            );

            $_SESSION['contact_flash']      = "Your reply has been sent!";
            $_SESSION['contact_flash_type'] = 'success';
        }
    }

    header("Location: contact.php#your-messages");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /* ── Rate-limit contact submissions (max 5 per IP per 10 minutes) ────────
       SECURITY FIX: this form had a honeypot and CSRF check but nothing to
       stop rapid repeat submissions from the same visitor. Every successful
       submission triggers a real email send AND a Gemini API call
       (contact_bot.php) — without a throttle, a scripted loop (trivially
       bypassing the honeypot by just not filling it) could rack up email
       and AI API costs. Same IP-based session-throttle pattern already used
       in admin_register.php. ──────────────────────────────────────────── */
    $ip           = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
    $contact_key  = 'contact_attempts_' . md5($ip);
    $max_contact  = 5;
    $contact_window = 600; // 10 minutes

    if (!isset($_SESSION[$contact_key])) {
        $_SESSION[$contact_key] = ['count' => 0, 'first' => time()];
    }
    $contact_throttle = &$_SESSION[$contact_key];
    if (time() - $contact_throttle['first'] > $contact_window) {
        $contact_throttle = ['count' => 0, 'first' => time()];
    }
    $contact_locked = $contact_throttle['count'] >= $max_contact;

    $token = $_POST['csrf_token'] ?? '';
    $name    = trim($_POST['name']    ?? '');
    $email   = trim($_POST['email']   ?? '');
    $phone   = trim($_POST['phone']   ?? '');
    $subject = trim($_POST['subject'] ?? '');
    $message = trim($_POST['message'] ?? '');

    $errors = [];

    if ($contact_locked) {
        $errors[] = "You've sent several messages recently. Please wait a few minutes before sending another.";
    }
    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        $errors[] = "Your session expired. Please try again.";
    }
    if ($name === '' || mb_strlen($name) > 150) {
        $errors[] = "Please enter your name.";
    }
    if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $errors[] = "Please enter a valid email address.";
    }
    if ($subject === '' || mb_strlen($subject) > 150) {
        $errors[] = "Please enter a subject.";
    }
    if ($message === '' || mb_strlen($message) > 5000) {
        $errors[] = "Please enter a message (max 5000 characters).";
    }
    // Honeypot — real visitors never fill this hidden field
    if (!empty($_POST['website'])) {
        $errors[] = "Submission blocked.";
    }
    if (!$errors && login_blocked($conn, $contact_limits)) {
        $errors[] = LOGIN_LIMIT_MESSAGE;
    }

    if (!$contact_locked) {
        $contact_throttle['count']++;
    }

    if ($errors) {
        $_SESSION['contact_flash']      = implode(' ', $errors);
        $_SESSION['contact_flash_type'] = 'error';
        $_SESSION['contact_old']        = compact('name', 'email', 'phone', 'subject', 'message');
        header("Location: contact.php#contact-form");
        exit();
    }

    login_attempt_add($conn, $contact_limits);
    $submitterUserId = $loggedInNow ? (int) $_SESSION['user']['id'] : null;

    $stmt = $conn->prepare(
        "INSERT INTO contact_messages (user_id, name, email, phone, subject, message) VALUES (?, ?, ?, ?, ?, ?)"
    );
    $stmt->bind_param("isssss", $submitterUserId, $name, $email, $phone, $subject, $message);
    $stmt->execute();

    $contactId = $stmt->insert_id;

    // ── Remember this message so we can show the customer the admin's reply
    //    later, right here on the site (no login required for this form) ──
    //    Logged-in customers find theirs by account, so nothing is left behind
    //    on a shared computer.
    if (!$loggedInNow) {
        $myIdList = rsp_verify_contact_ids($_COOKIE['rsp_contact_ids'] ?? null);
        array_unshift($myIdList, $contactId);
        $myIdList = array_slice(array_unique($myIdList), 0, 15); // keep it small
        rsp_set_contact_cookie($myIdList);
        // Update the in-memory copy too (signed form) so it's usable if this
        // same request reads $_COOKIE['rsp_contact_ids'] again later.
        $_COOKIE['rsp_contact_ids'] = rsp_sign_contact_ids($myIdList);
    }

    // ── Email notification to the studio (best-effort; DB row is already saved) ──
    require_once __DIR__ . '/mail_helpers.php';

    $safeName    = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $safeEmail   = htmlspecialchars($email, ENT_QUOTES, 'UTF-8');
    $safePhone   = htmlspecialchars($phone !== '' ? $phone : '—', ENT_QUOTES, 'UTF-8');
    $safeSubject = htmlspecialchars($subject, ENT_QUOTES, 'UTF-8');
    $safeMessage = nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8'));

    $htmlBody = "
        <p><strong>Name:</strong> {$safeName}</p>
        <p><strong>Email:</strong> {$safeEmail}</p>
        <p><strong>Phone:</strong> {$safePhone}</p>
        <p><strong>Subject:</strong> {$safeSubject}</p>
        <p><strong>Message:</strong><br>{$safeMessage}</p>
    ";
    $altBody = "Name: {$name}\nEmail: {$email}\nPhone: {$phone}\nSubject: {$subject}\n\n{$message}";

    send_studio_email(
        'rewindstudio88@gmail.com',
        'Rewind Studio and Prints',
        "New Contact Form Message: {$subject}",
        $htmlBody,
        $altBody
    );
    // Note: we don't branch on the result here — either way the message is
    // already safely stored in contact_messages, and the admin panel is the
    // source of truth regardless of whether the email notification went out.

    // ── AI instant first-response, shown right on the page (no email needed) ──
    require_once __DIR__ . '/contact_bot.php';
    $bot_reply = get_contact_bot_reply($name, $subject, $message);

    if ($bot_reply !== null) {
        $upd = $conn->prepare("UPDATE contact_messages SET bot_reply=?, bot_replied_at=NOW() WHERE id=?");
        $upd->bind_param("si", $bot_reply, $contactId);
        $upd->execute();

        $_SESSION['contact_bot_reply'] = $bot_reply;
    }

    $_SESSION['contact_flash']      = "Thanks for reaching out! We've received your message — see the instant reply below, and our team will personally follow up soon.";
    $_SESSION['contact_flash_type'] = 'success';
    header("Location: contact.php#contact-form");
    exit();
}

// ── Look up this visitor's own messages, using $myContactIds computed
//    above (session email when logged in, cookie only for anonymous
//    visitors) so we can show them the studio's reply right here ─────────
$my_messages = [];
$ids = $myContactIds;
if ($ids) {
    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids));
    $stmt = $conn->prepare(
        "SELECT id, subject, message, status, bot_reply, bot_replied_at, created_at
           FROM contact_messages
          WHERE id IN ($placeholders)
          ORDER BY created_at DESC"
    );
    $stmt->bind_param($types, ...$ids);
    $stmt->execute();
    $res = $stmt->get_result();
    while ($row = $res->fetch_assoc()) {
        $my_messages[] = $row;
    }

    // NOTE: customer_seen is no longer cleared just by loading this page —
    // that cleared the "new reply" sidebar badge the instant the nav link
    // was clicked, before the customer had actually read anything. It's now
    // marked seen per-message, only once the reply actually scrolls into
    // view in the browser (see mark_contact_seen.php and the
    // IntersectionObserver below).

    // Pull every admin reply (there can be more than one now) for these messages
    $stmt = $conn->prepare(
        "SELECT contact_message_id, reply_text, replied_by, sender, created_at
           FROM contact_message_replies
          WHERE contact_message_id IN ($placeholders)
              ORDER BY created_at ASC"
        );
        $stmt->bind_param($types, ...$ids);
        $stmt->execute();
        $res = $stmt->get_result();
        $replies_by_id = [];
        while ($r = $res->fetch_assoc()) {
            $replies_by_id[$r['contact_message_id']][] = $r;
        }
        foreach ($my_messages as &$mm) {
            $mm['replies'] = $replies_by_id[$mm['id']] ?? [];
        }
        unset($mm);
}

// ── FAQ content ──────────────────────────────────────────────────────────
$faqs = [
    [
        'q' => 'How do I book a session?',
        'a' => 'Create an account or log in, then go to Services, choose a package, and pick an available date on the booking calendar. You\'ll get a confirmation once your booking is submitted.',
    ],
    [
        'q' => 'How much is the downpayment?',
        'a' => 'Most packages require a 30% downpayment to secure your date, with the balance due on or before the session. Once your booking is approved, you can choose to pay that down payment or pay the full amount upfront instead — paying in full means no balance to pay later. Either way, payment must be made within 7 days of approval or the booking is cancelled automatically. Exact amounts are shown on each package in Services.',
    ],
    [
        'q' => 'How do I pay?',
        'a' => 'After booking, go to your dashboard and submit your payment receipt. Our team reviews and approves payments manually, and you\'ll see the status update in Booking Status.',
    ],
    [
        'q' => 'Can I reschedule or cancel my booking?',
        'a' => 'Yes — message us through your account (Messages) or use this contact form as early as possible, and we\'ll help you find a new date. Please check your package terms for cancellation policies.',
    ],
  
    [
        'q' => 'I already have a booking — where do I message you about it?',
        'a' => 'Log in and open Messages from your dashboard sidebar to chat with us directly about that booking. Use this contact form for general questions instead.',
    ],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Service — Rewind Studio and Prints</title>
    <link rel="icon" type="image/jpeg" href="logo.jpg">
    <link rel="stylesheet" href="style_v4.css?v=<?= @filemtime(__DIR__ . '/style_v4.css') ?>">
    <link rel="stylesheet" href="contact.css?v=<?= @filemtime(__DIR__ . '/contact.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body>

<?php if ($loggedInNow): ?>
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
                <p class="topbar-eyebrow">We're here to help</p>
                <h1 class="topbar-title">Customer Service</h1>
            </div>
        </div>
        <div class="admin-chip">
            <div class="admin-avatar" aria-hidden="true">
                <?= strtoupper(substr($userName, 0, 1)) ?>
            </div>
            <span><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    </div>

<?php else: ?>
<div class="admin-layout">

<?php include 'public_sidebar.php'; ?>

<main class="main">

    <div class="topbar">
        <div class="topbar-left">
            <button class="sidebar-toggle" id="sidebarToggle"
                    aria-label="Toggle navigation" aria-expanded="false">
                <i class="fas fa-bars" aria-hidden="true"></i>
            </button>
            <div>
                <p class="topbar-eyebrow">We're here to help</p>
                <h1 class="topbar-title">Customer Service</h1>
            </div>
        </div>
        <a href="login.php" class="hero-btn topbar-login-btn">Login</a>
    </div>

<?php endif; ?>

<!-- ═══════════════════════════ HERO ══════════════════════════════════════ -->
<section class="contact-hero">
    <div class="contact-hero-inner">
        <h1>Customer Service</h1>
        <p>Questions about a package, a booking, or anything else? We're happy to help.</p>
    </div>
</section>

<!-- ═══════════════════════════ QUICK CONTACT CARDS ═══════════════════════ -->
<section class="contact-quick">
    <div class="contact-quick-grid">
        <div class="contact-card">
            <i class="fas fa-phone" aria-hidden="true"></i>
            <h3>Call / Text</h3>
            <p>0955-382-6475</p>
        </div>
        <div class="contact-card">
            <i class="fas fa-envelope" aria-hidden="true"></i>
            <h3>Email</h3>
            <p>rewindstudio88@gmail.com</p>
        </div>
        <div class="contact-card">
            <i class="fas fa-location-dot" aria-hidden="true"></i>
            <h3>Visit Us</h3>
            <p>2F Building, Manga District,<br>Tagbilaran City, Bohol 6343</p>
        </div>
        <div class="contact-card">
            <i class="fas fa-clock" aria-hidden="true"></i>
            <h3>Business Hours</h3>
            <p>Mon – Sat: 9AM – 5PM<br>Sunday: Closed</p>
        </div>
    </div>
</section>

<!-- ═══════════════════════════ CONTACT FORM ═══════════════════════════════ -->
<section class="contact-form-section" id="contact-form">
    <div class="contact-form-wrap">
        <div class="contact-form-intro">
            <h2>Send Us a Message</h2>
            <p>Fill out the form and our team will get back to you as soon as possible. If your question is about an existing booking, you can also message us directly from your account.</p>
        </div>

        <?php if ($flash): ?>
            <div class="contact-alert contact-alert--<?= $flash_type === 'success' ? 'success' : 'error' ?>">
                <i class="fas fa-<?= $flash_type === 'success' ? 'circle-check' : 'circle-exclamation' ?>" aria-hidden="true"></i>
                <span><?= htmlspecialchars($flash, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <?php if ($bot_reply_flash): ?>
            <div class="contact-bot-reply">
                <div class="contact-bot-reply-label">
                    <i class="fas fa-robot" aria-hidden="true"></i> Instant Reply
                </div>
                <p><?= nl2br(htmlspecialchars($bot_reply_flash, ENT_QUOTES, 'UTF-8')) ?></p>
                <div class="contact-bot-reply-note">Our team will also personally follow up with you.</div>
            </div>
        <?php endif; ?>

        <form class="contact-form" method="POST" action="contact.php#contact-form" novalidate>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <!-- Honeypot field — hidden from real users via CSS -->
            <div class="contact-honeypot" aria-hidden="true">
                <label for="website">Website</label>
                <input type="text" id="website" name="website" tabindex="-1" autocomplete="off">
            </div>

            <div class="contact-form-row">
                <div class="form-group">
                    <label class="form-label" for="name">Full Name</label>
                    <input type="text" id="name" name="name" class="form-input" maxlength="150" required
                           value="<?= htmlspecialchars($old['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="email">Email</label>
                    <input type="email" id="email" name="email" class="form-input" maxlength="150" required
                           value="<?= htmlspecialchars($old['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
            </div>

            <div class="contact-form-row">
                <div class="form-group">
                    <label class="form-label" for="phone">Phone <span class="optional">(optional)</span></label>
                    <input type="tel" id="phone" name="phone" class="form-input" maxlength="30"
                           value="<?= htmlspecialchars($old['phone'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <div class="form-group">
                    <label class="form-label" for="subject">Subject</label>
                    <input type="text" id="subject" name="subject" class="form-input" maxlength="150" required
                           value="<?= htmlspecialchars($old['subject'] ?? '', ENT_QUOTES, 'UTF-8') ?>">
                </div>
            </div>

            <div class="form-group">
                <label class="form-label" for="message">Message</label>
                <textarea id="message" name="message" class="form-input" rows="6" maxlength="5000" required><?= htmlspecialchars($old['message'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea>
            </div>

            <button type="submit" class="hero-btn">Send Message</button>
        </form>
    </div>
</section>

<?php if ($my_messages): ?>
<!-- ═══════════════════════════ YOUR MESSAGES ══════════════════════════════ -->
<section class="contact-form-section" id="your-messages">
    <div class="contact-form-wrap">
        <div class="contact-form-intro">
            <h2>Your Messages</h2>
            <p>Here's what you've sent us. Once our team replies, you'll see it below — no need to check your email.</p>
        </div>

        <div class="my-messages-list" id="my-messages-list"
             data-csrf="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <?php foreach ($my_messages as $mm): ?>
                <div class="my-message-card" data-message-id="<?= (int) $mm['id'] ?>">
                    <div class="my-message-top">
                        <span class="my-message-subject"><?= htmlspecialchars($mm['subject'], ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="my-message-status my-message-status--<?= htmlspecialchars($mm['status'], ENT_QUOTES, 'UTF-8') ?>" data-role="status">
                            <?= $mm['status'] === 'replied' ? 'Replied' : 'Awaiting reply' ?>
                        </span>
                    </div>
                    <div class="my-message-meta">Sent <?= date('M j, Y g:i A', strtotime($mm['created_at'])) ?></div>
                    <div class="my-message-body"><?= nl2br(htmlspecialchars($mm['message'], ENT_QUOTES, 'UTF-8')) ?></div>

                    <div class="my-message-bot-wrap" data-role="bot-wrap" data-rendered="<?= !empty($mm['bot_reply']) ? '1' : '0' ?>">
                    <?php if (!empty($mm['bot_reply'])): ?>
                        <div class="my-message-reply my-message-reply--bot">
                            <div class="my-message-reply-label"><i class="fas fa-robot" aria-hidden="true"></i> Instant Reply</div>
                            <p><?= nl2br(htmlspecialchars($mm['bot_reply'], ENT_QUOTES, 'UTF-8')) ?></p>
                        </div>
                    <?php endif; ?>
                    </div>

                    <div class="my-message-replies" data-role="replies" data-count="<?= count($mm['replies']) ?>">
                    <?php foreach ($mm['replies'] as $reply): ?>
                        <?php if (($reply['sender'] ?? 'admin') === 'customer'): ?>
                            <div class="my-message-reply my-message-reply--you">
                                <div class="my-message-reply-label">
                                    <i class="fas fa-user" aria-hidden="true"></i> You replied
                                    · <?= date('M j, Y g:i A', strtotime($reply['created_at'])) ?>
                                </div>
                                <p><?= nl2br(htmlspecialchars($reply['reply_text'], ENT_QUOTES, 'UTF-8')) ?></p>
                            </div>
                        <?php else: ?>
                            <div class="my-message-reply my-message-reply--admin">
                                <div class="my-message-reply-label">
                                    <i class="fas fa-headset" aria-hidden="true"></i> Reply from <?= htmlspecialchars($reply['replied_by'] ?? 'Rewind Studio', ENT_QUOTES, 'UTF-8') ?>
                                    · <?= date('M j, Y g:i A', strtotime($reply['created_at'])) ?>
                                </div>
                                <p><?= nl2br(htmlspecialchars($reply['reply_text'], ENT_QUOTES, 'UTF-8')) ?></p>
                            </div>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    </div>

                    <!-- Reply box — the customer can keep the conversation going anytime -->
                    <form class="my-message-reply-form" method="POST" action="contact.php#your-messages">
                        <input type="hidden" name="action" value="customer_reply">
                        <input type="hidden" name="contact_message_id" value="<?= (int) $mm['id'] ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
                        <textarea name="reply_text" placeholder="Write a reply…" maxlength="5000" required></textarea>
                        <button type="submit" class="cm-btn-you">
                            <i class="fas fa-paper-plane" aria-hidden="true"></i> Reply
                        </button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>
<?php endif; ?>

<!-- ═══════════════════════════ FAQ ═══════════════════════════════════════ -->
<section class="faq-section">
    <h2 class="section-title">Frequently Asked Questions</h2>

    <div class="faq-list">
        <?php foreach ($faqs as $i => $faq): ?>
            <div class="faq-item">
                <button type="button" class="faq-question" aria-expanded="false" aria-controls="faq-answer-<?= $i ?>">
                    <span><?= htmlspecialchars($faq['q'], ENT_QUOTES, 'UTF-8') ?></span>
                    <i class="fas fa-chevron-down" aria-hidden="true"></i>
                </button>
                <div class="faq-answer" id="faq-answer-<?= $i ?>">
                    <p><?= htmlspecialchars($faq['a'], ENT_QUOTES, 'UTF-8') ?></p>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</section>

<?php if ($loggedInNow): ?>
</main><!-- /.main -->
</div><!-- /.admin-layout -->
<?php else: ?>

<!-- ═══════════════════════════ FOOTER ═══════════════════════════════════════ -->
<footer class="footer">
    <div class="footer-container">

        <div class="footer-section">
            <h3>Contact Us</h3>
            <p>📍 2F Building, Manga District, Tagbilaran City, Bohol, Philippines, 6343</p>
            <p>📞 0955-382-6475</p>
            <p>✉️ rewindstudio88@gmail.com</p>
        </div>

        <div class="footer-section center">
            <h2>Rewind Studio and Print</h2>
            <p>Wind Back Your Memories.</p>
            <div class="social-icons">
                <a href="https://www.facebook.com/rewindstudioandprint"
                   target="_blank"
                   rel="noopener noreferrer"
                   aria-label="Visit our Facebook page">
                    <i class="fab fa-facebook-f"></i>
                </a>
            </div>
        </div>

        <div class="footer-section">
            <h3>Business Hours</h3>
            <p>Mon – Sat: 9:00 AM – 5:00 PM</p>
            <p>Sunday: Closed</p>
        </div>

    </div>

    <div class="footer-bottom">
        <p>© <?php echo date('Y'); ?> Rewind Studio Prints. All Rights Reserved.</p>
    </div>
</footer>

</main><!-- /.main -->
</div><!-- /.admin-layout -->
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.faq-question').forEach((btn) => {
        btn.addEventListener('click', () => {
            const item = btn.closest('.faq-item');
            const isOpen = item.classList.toggle('open');
            btn.setAttribute('aria-expanded', isOpen);
        });
    });

    const sidebarToggle = document.getElementById('sidebarToggle');
    const sidebarEl = document.getElementById('sidebar');
    sidebarToggle?.addEventListener('click', () => {
        const open = sidebarEl.classList.toggle('open');
        sidebarToggle.setAttribute('aria-expanded', open);
    });
});

// ── Live-update "Your Messages" (no page refresh needed to see replies) ────
(function () {
    const list = document.getElementById('my-messages-list');
    if (!list) return; // nothing to poll if there are no tracked messages yet

    function updateStatus(card, statusValue) {
        const el = card.querySelector('[data-role="status"]');
        if (!el) return;
        const replied = statusValue === 'replied';
        el.textContent = replied ? 'Replied' : 'Awaiting reply';
        el.className = 'my-message-status my-message-status--' + (replied ? 'replied' : 'new');
    }

    function updateBotReply(card, botReply) {
        const wrap = card.querySelector('[data-role="bot-wrap"]');
        if (!wrap || !botReply || wrap.dataset.rendered === '1') return;

        const box = document.createElement('div');
        box.className = 'my-message-reply my-message-reply--bot';

        const label = document.createElement('div');
        label.className = 'my-message-reply-label';
        const icon = document.createElement('i');
        icon.className = 'fas fa-robot';
        icon.setAttribute('aria-hidden', 'true');
        label.appendChild(icon);
        label.append(' Instant Reply');

        const p = document.createElement('p');
        p.textContent = botReply; // textContent only — never innerHTML with server text

        box.appendChild(label);
        box.appendChild(p);
        wrap.appendChild(box);
        wrap.dataset.rendered = '1';
    }

    function appendNewReplies(card, replies) {
        const wrap = card.querySelector('[data-role="replies"]');
        if (!wrap) return;
        const known = parseInt(wrap.dataset.count || '0', 10);
        if (replies.length <= known) return;

        for (let i = known; i < replies.length; i++) {
            const r = replies[i];
            const isYou = r.sender === 'customer';

            const box = document.createElement('div');
            box.className = 'my-message-reply ' + (isYou ? 'my-message-reply--you' : 'my-message-reply--admin');

            const label = document.createElement('div');
            label.className = 'my-message-reply-label';
            const icon = document.createElement('i');
            icon.className = isYou ? 'fas fa-user' : 'fas fa-headset';
            icon.setAttribute('aria-hidden', 'true');
            label.appendChild(icon);
            label.append(
                ' ' + (isYou ? 'You replied' : ('Reply from ' + (r.replied_by || 'Rewind Studio')))
                + ' · ' + r.created_at
            );

            const p = document.createElement('p');
            p.textContent = r.reply_text; // textContent only — never innerHTML with server text

            box.appendChild(label);
            box.appendChild(p);
            wrap.appendChild(box);
        }
        wrap.dataset.count = String(replies.length);
    }

    async function pollContactMessages() {
        try {
            const res = await fetch('contact_updates.php', { credentials: 'same-origin' });
            const data = await res.json();
            if (!data.success) return;

            data.messages.forEach((mm) => {
                const card = list.querySelector(`.my-message-card[data-message-id="${mm.id}"]`);
                if (!card) return; // a brand-new message only appears after the page reload that follows submitting it
                updateStatus(card, mm.status);
                updateBotReply(card, mm.bot_reply);
                appendNewReplies(card, mm.replies || []);
            });
        } catch (e) {
            /* silent — keep trying on the next interval */
        }
    }

    setInterval(pollContactMessages, 4000);
})();

// ── Clear the "new reply" sidebar badge per-message, only once the
// customer actually scrolls that reply into view (not just by landing on
// this page via the nav link) — see mark_contact_seen.php. ────────────────
(function () {
    const list = document.getElementById('my-messages-list');
    if (!list || !('IntersectionObserver' in window)) return;

    const csrfToken = list.dataset.csrf || '';
    const reported = new Set();
    const pending = new Map();

    function reportSeen(id) {
        if (reported.has(id)) return;
        reported.add(id);
        fetch('mark_contact_seen.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'contact_message_id=' + encodeURIComponent(id) + '&csrf_token=' + encodeURIComponent(csrfToken),
        }).catch(() => {
            reported.delete(id); // network hiccup — allow a retry on the next intersection
        });
    }

    const observer = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
            const id = parseInt(entry.target.dataset.messageId, 10);
            if (!id) return;
            if (entry.isIntersecting) {
                if (pending.has(id) || reported.has(id)) return;
                // Require ~1.2s of actual visibility, not just a quick scroll-past.
                pending.set(id, setTimeout(() => {
                    pending.delete(id);
                    reportSeen(id);
                }, 1200));
            } else {
                const timer = pending.get(id);
                if (timer) {
                    clearTimeout(timer);
                    pending.delete(id);
                }
            }
        });
    }, { threshold: 0.6 });

    list.querySelectorAll('.my-message-card').forEach((card) => observer.observe(card));
})();
</script>

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollUser();</script>

</body>
</html>