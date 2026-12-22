<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/admin_session.php';
include(__DIR__ . "/message_helpers.php");
ensure_message_tables($conn);

header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");

if (!isset($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}

if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

$user_id    = (int) ($_GET['user_id'] ?? 0);
$booking_id = (int) ($_GET['booking_id'] ?? 0);

if ($user_id <= 0 || $booking_id <= 0) {
    header("Location: admin_bookings.php");
    exit();
}

/* ================= SEND MESSAGE ================= */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!hash_equals($_SESSION['admin_csrf'], $_POST['csrf_token'] ?? '')) {
        $_SESSION['msg'] = ['type' => 'error', 'text' => 'Invalid request token.'];
        header("Location: admin_message.php?user_id=$user_id&booking_id=$booking_id");
        exit();
    }

    $message = trim($_POST['message'] ?? '');

    if ($message !== '' && strlen($message) <= 2000) {
        $stmt = $conn->prepare("
            INSERT INTO messages (user_id, booking_id, message, sender, status, created_at)
            VALUES (?, ?, ?, 'admin', 'read', NOW())
        ");
        $stmt->bind_param("iis", $user_id, $booking_id, $message);
        $stmt->execute();

        // The customer's own messages are now considered read/handled.
        $markRead = $conn->prepare("
            UPDATE messages SET status='read'
            WHERE user_id=? AND booking_id=? AND sender='user' AND status <> 'read'
        ");
        $markRead->bind_param("ii", $user_id, $booking_id);
        $markRead->execute();
    }

    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    header("Location: admin_message.php?user_id=$user_id&booking_id=$booking_id");
    exit();
}

/* ================= LOAD BOOKING + CUSTOMER ================= */
$stmt = $conn->prepare("
    SELECT b.*, u.full_name, u.email
    FROM   bookings b
    JOIN   users    u ON b.user_id = u.id
    WHERE  b.id = ? AND b.user_id = ?
    LIMIT  1
");
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();

if (!$booking) {
    header("Location: admin_bookings.php");
    exit();
}

/* Opening this thread counts as the admin having seen the customer's
   messages — clear the unread flag now, not only when the admin replies.
   (Previously this only happened inside the POST/reply branch above, so a
   conversation the admin opened and read but didn't reply to stayed
   "unread" forever, and the sidebar/list badges never cleared.) */
$markRead = $conn->prepare("
    UPDATE messages SET status='read'
    WHERE user_id=? AND booking_id=? AND sender='user' AND status <> 'read'
");
$markRead->bind_param("ii", $user_id, $booking_id);
$markRead->execute();

$thread = get_chat_thread($conn, $user_id, $booking_id);
$csrf   = htmlspecialchars($_SESSION['admin_csrf'], ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Chat — Booking #<?= (int)$booking_id ?> — Rewind Admin</title>
<link rel="stylesheet" href="admin_dashboardv4.css?v=<?= @filemtime(__DIR__ . '/admin_dashboardv4.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    .chat-page { padding: 24px; max-width: 820px; margin: 0 auto; }

    .chat-topbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        background: #ffffff;
        border: 1px solid #000000;
        backdrop-filter: var(--blur);
        -webkit-backdrop-filter: var(--blur);
        border-radius: var(--radius-md);
        padding: 14px 20px;
        margin-bottom: 14px;
    }

    .chat-topbar a.back { color: #000000; font-size: .85rem; display: inline-flex; align-items: center; gap: 6px; }
    .chat-topbar h1 { font-family: 'Poppins', serif; font-size: 1.1rem; margin: 4px 0 2px; }
    .chat-topbar .sub { color: #000000; font-size: .8rem; }

    /* ── Chat box: same look as the customer's chat box ───────────────── */
    .chat-window {
        display: flex;
        flex-direction: column;
        height: 62vh;
        min-height: 400px;
        overflow: hidden;
        background: var(--glass-bg);
        backdrop-filter: var(--glass-blur);
        -webkit-backdrop-filter: var(--glass-blur);
        border: 1px solid var(--glass-border);
        border-radius: var(--radius-lg);
        box-shadow: var(--shadow-sm);
    }

    .chat-window-head {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 16px 22px;
        border-bottom: 1px solid var(--glass-border);
        flex-shrink: 0;
    }
    .chat-window-head .bot-dot {
        width: 8px; height: 8px;
        border-radius: 50%;
        background: var(--success);
        box-shadow: 0 0 0 3px var(--success-bg);
        flex-shrink: 0;
    }
    .chat-window-head span {
        font-size: 0.8rem;
        font-weight: 600;
        color: var(--text-secondary);
    }

    .chat-messages { flex: 1; overflow-y: auto; padding: 22px; display: flex; flex-direction: column; gap: 16px; }

    .chat-empty {
        margin: auto;
        text-align: center;
        color: var(--text-tertiary);
        font-size: 0.9rem;
        max-width: 340px;
        line-height: 1.6;
    }

    .bubble-row { display: flex; flex-direction: column; max-width: 76%; animation: fadeInUp 0.3s var(--ease-out) both; }
    .bubble-row.mine   { align-self: flex-end;   align-items: flex-end; }
    .bubble-row.theirs { align-self: flex-start; align-items: flex-start; }

    .bubble-label {
        font-size: 0.68rem;
        color: var(--text-tertiary);
        margin-bottom: 4px;
        padding: 0 4px;
        text-transform: uppercase;
        letter-spacing: 0.05em;
        font-weight: 600;
    }

    .bubble {
        padding: 11px 16px;
        border-radius: 18px;
        font-size: 0.92rem;
        line-height: 1.5;
        word-wrap: break-word;
        white-space: pre-wrap;
    }

    /* Admin's own messages: solid dark fill */
    .bubble-row.mine .bubble {
        background: #0a0a0a;
        color: #ffffff;
        border-bottom-right-radius: 5px;
        box-shadow: var(--shadow-sm);
    }

    /* Customer messages: quiet glass */
    .bubble-row.theirs .bubble {
        background: var(--glass-bg-strong);
        backdrop-filter: var(--glass-blur);
        -webkit-backdrop-filter: var(--glass-blur);
        border: 1px solid var(--glass-border);
        color: #0a0a0a;
        border-bottom-left-radius: 5px;
    }

    /* AI assistant replies: soft accent tint */
    .bubble-row.bot .bubble { background: var(--accent-glow-soft); border: 1px solid var(--accent-glow); }
    .bubble-row.bot .bubble-label { color: var(--accent-dark); }
    .bubble-row.bot .bubble-label::before {
        content: '\f544'; /* fa-robot */
        font-family: 'Font Awesome 6 Free';
        font-weight: 900;
        margin-right: 5px;
    }

    .bubble-time { font-size: 0.65rem; color: var(--text-tertiary); margin-top: 4px; padding: 0 4px; }

    .chat-input-bar { display: flex; gap: 10px; padding: 16px 20px; border-top: 1px solid var(--glass-border); flex-shrink: 0; }
    .chat-input-bar input[type=text] { flex: 1 1 auto; min-width: 0; padding: 12px 18px; border-radius: 999px; font-size: 0.9rem; }
    .chat-input-bar button {
        border: none;
        border-radius: 999px;
        padding: 0 22px;
        background: #0a0a0a;
        color: #ffffff;
        font-weight: 700;
        cursor: pointer;
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 0.88rem;
        flex-shrink: 0;
        white-space: nowrap;
        transition: transform 0.25s var(--ease-spring), opacity 0.2s var(--ease-out);
    }
    .chat-input-bar button:hover { transform: translateY(-2px); }

    /* ═══════════════ MOBILE ═══════════════ */
    @media (max-width: 640px) {
        .chat-page { padding: 12px; }

        .chat-topbar { padding: 12px 14px; border-radius: var(--radius-sm); flex-direction: column; align-items: flex-start; }
        .chat-topbar h1 { font-size: 1rem; }
        .chat-topbar .sub { font-size: .74rem; }

        .chat-window {
            height: calc(100dvh - 190px);
            min-height: 320px;
            border-radius: var(--radius-md);
        }

        .chat-window-head { padding: 12px 16px; }
        .chat-messages { padding: 16px; gap: 12px; }
        .bubble-row { max-width: 86%; }
        .bubble { font-size: 0.9rem; padding: 10px 14px; }

        .chat-input-bar { padding: 12px 14px; gap: 8px; }
        .chat-input-bar input[type=text] { padding: 11px 16px; font-size: 16px; }
        .chat-input-bar button { padding: 0 18px; font-size: 0.85rem; }
        .chat-input-bar button span { display: none; }
    }
</style>
</head>
<body>

<div class="chat-page">

    <div class="chat-topbar">
        <div>
            <a href="admin_bookings.php" class="back"><i class="fas fa-arrow-left"></i> Back to Bookings</a>
            <h1>Chat with <?= htmlspecialchars($booking['full_name']) ?></h1>
            <div class="sub">Booking #<?= (int)$booking_id ?> · <?= htmlspecialchars($booking['service_name']) ?> · <?= htmlspecialchars($booking['email']) ?></div>
        </div>
    </div>

    <div class="chat-window">
        <div class="chat-window-head">
            <span class="bot-dot" aria-hidden="true"></span>
            <span>Chatting with <?= htmlspecialchars($booking['full_name']) ?></span>
        </div>
        <div class="chat-messages" id="chatMessages">
            <?php if (empty($thread)): ?>
                <p class="chat-empty" id="chatEmptyMsg">No messages yet in this conversation.</p>
            <?php else: ?>
                <?php foreach ($thread as $m): ?>
                    <?php
                        $rowClass = $m['kind'] === 'admin' ? 'mine' : ($m['kind'] === 'bot' ? 'theirs bot' : 'theirs');
                        $label    = ['admin' => 'You', 'user' => $booking['full_name']][$m['kind']] ?? $m['name'];
                    ?>
                    <div class="bubble-row <?= $rowClass ?>">
                        <span class="bubble-label"><?= htmlspecialchars($label) ?></span>
                        <div class="bubble"><?= htmlspecialchars($m['text']) ?></div>
                        <span class="bubble-time"><?= date('g:i A · M j', strtotime($m['created_at'])) ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <form class="chat-input-bar" method="POST" id="chatForm">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="text" name="message" id="chatInput" placeholder="Reply to <?= htmlspecialchars($booking['full_name']) ?>..." autocomplete="off" required maxlength="2000">
            <button type="submit"><i class="fas fa-paper-plane"></i> <span>Send</span></button>
        </form>
    </div>

</div>

<script>
const USER_ID    = <?= (int)$user_id ?>;
const BOOKING_ID = <?= (int)$booking_id ?>;
const CUSTOMER   = <?= json_encode($booking['full_name'], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
const messagesEl = document.getElementById('chatMessages');
let renderedCount = <?= count($thread) ?>;

/* Bumped every time a poll is *started*. Used to discard a response that
   comes back after a newer poll has already started — without this, a slow
   poll response can land after a fresher one and silently overwrite the
   chat back to an older (shorter) state. See pollMessages() below. */
let pollToken = 0;

function escapeHtml(str) {
    const d = document.createElement('div');
    d.innerText = str;
    return d.innerHTML;
}

function renderThread(thread) {
    if (thread.length === renderedCount) return;
    renderedCount = thread.length;

    messagesEl.innerHTML = '';
    if (thread.length === 0) {
        messagesEl.innerHTML = '<p class="chat-empty">No messages yet in this conversation.</p>';
        return;
    }

    thread.forEach(m => {
        const mine = m.kind === 'admin';
        const bot  = m.kind === 'bot';
        const row  = document.createElement('div');
        row.className = 'bubble-row ' + (mine ? 'mine' : (bot ? 'theirs bot' : 'theirs'));

        const label = document.createElement('span');
        label.className = 'bubble-label';
        label.textContent = mine ? 'You' : (bot ? m.name : CUSTOMER);

        const bubble = document.createElement('div');
        bubble.className = 'bubble';
        bubble.textContent = m.text; // .bubble is white-space: pre-wrap, so newlines already show

        const time = document.createElement('span');
        time.className = 'bubble-time';
        time.textContent = m.time;

        row.appendChild(label);
        row.appendChild(bubble);
        row.appendChild(time);
        messagesEl.appendChild(row);
    });

    messagesEl.scrollTop = messagesEl.scrollHeight;
}

async function pollMessages() {
    const myToken = ++pollToken;
    try {
        const res = await fetch(`get_messages.php?booking_id=${BOOKING_ID}&user_id=${USER_ID}`, { credentials: 'same-origin' });
        const data = await res.json();
        if (myToken !== pollToken) return; // a newer poll has since started — this response is stale, ignore it
        if (data.success) renderThread(data.thread);
    } catch (e) { /* silent */ }
}

setInterval(pollMessages, 4000);
messagesEl.scrollTop = messagesEl.scrollHeight;
</script>

</body>
</html>