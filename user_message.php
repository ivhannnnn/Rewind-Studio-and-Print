<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
include(__DIR__ . "/message_helpers.php");
ensure_message_tables($conn);

header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");

if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit();
}

/* CSRF token — save_message.php / messagebot_reply.php require this, but it's
   only ever set today during the Google OAuth flow. Make sure it exists for
   everyone (including standard email/password logins) before we render the
   form that depends on it. */
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

$user_id    = (int) $_SESSION['user']['id'];
$booking_id = (int) ($_GET['booking_id'] ?? 0);

/* ── Verify the booking belongs to this user ─────────────────────────── */
$stmt = $conn->prepare("SELECT * FROM bookings WHERE id = ? AND user_id = ? LIMIT 1");
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();

if (!$booking) {
    header("Location: booking_status.php");
    exit();
}

/* Mark any admin messages in this thread as read now that the user opened it */
$markRead = $conn->prepare("
    UPDATE messages SET status='read'
    WHERE user_id=? AND booking_id=? AND sender='admin' AND status <> 'read'
");
$markRead->bind_param("ii", $user_id, $booking_id);
$markRead->execute();

$thread    = get_chat_thread($conn, $user_id, $booking_id);
$csrf      = htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8');
// This is a detail view reached from the Messages inbox — treat it as part
// of that section for sidebar highlighting purposes.
$current   = 'user_messages.php';

// Same shape get_messages.php returns — used client-side as the baseline
// for detecting when a poll actually brings something new.
$threadForJs = array_map(function ($m) {
    return [
        'kind' => $m['kind'],
        'name' => $m['name'],
        'text' => $m['text'],
        'time' => date('g:i A · M j', strtotime($m['created_at'])),
    ];
}, $thread);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Chat — Booking #<?= (int)$booking['id'] ?> — Rewind Studio</title>
<link rel="stylesheet" href="booking_status_v11.css?v=<?= @filemtime(__DIR__ . '/booking_status_v11.css') ?>">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    .chat-shell {
        max-width: 820px;
        width: 100%;
        display: flex;
        flex-direction: column;
        gap: 14px;
    }

    .chat-back-link {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        font-size: 0.78rem;
        font-weight: 600;
        color: var(--text-tertiary);
        margin-bottom: 4px;
        transition: color 0.2s var(--ease-out), gap 0.2s var(--ease-out);
    }
    .chat-back-link:hover { color: var(--accent-dark); gap: 9px; }

    .chat-status-badge {
        margin-left: 8px;
    }

    .chat-window {
        display: flex;
        flex-direction: column;
        height: 62vh;
        min-height: 400px;
        overflow: hidden;
        padding: 0 !important; /* the shared .card padding fights the flush header/input bar below */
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

    .chat-messages {
        flex: 1;
        overflow-y: auto;
        padding: 22px;
        display: flex;
        flex-direction: column;
        gap: 16px;
    }

    .chat-empty {
        margin: auto;
        text-align: center;
        color: var(--text-tertiary);
        font-size: 0.9rem;
        max-width: 340px;
        line-height: 1.6;
    }
    .chat-empty i {
        display: block;
        font-size: 1.8rem;
        margin-bottom: 10px;
        opacity: 0.35;
    }

    .bubble-row { display: flex; flex-direction: column; max-width: 76%; animation: fadeInUp 0.3s var(--ease-out) both; }
    .bubble-row.mine { align-self: flex-end; align-items: flex-end; }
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

    /* Customer's own messages: solid dark fill, matching the site's
       primary-button treatment, so "you" always reads as the active voice */
    .bubble-row.mine .bubble {
        background: #0a0a0a;
        color: #ffffff;
        border-bottom-right-radius: 5px;
        box-shadow: var(--shadow-sm);
    }

    /* Admin replies: quiet glass, matching every other card on the site */
    .bubble-row.theirs .bubble {
        background: var(--glass-bg-strong);
        backdrop-filter: var(--glass-blur);
        -webkit-backdrop-filter: var(--glass-blur);
        border: 1px solid var(--glass-border);
        color: #0a0a0a;
        border-bottom-left-radius: 5px;
    }

    /* AI first-responder: same shape as admin, but a soft accent tint so
       it's visually distinct from a human reply at a glance */
    .bubble-row.bot .bubble {
        background: var(--accent-glow-soft);
        border: 1px solid var(--accent-glow);
    }
    .bubble-row.bot .bubble-label {
        color: var(--accent-dark);
    }
    .bubble-row.bot .bubble-label::before {
        content: '\f544'; /* fa-robot */
        font-family: 'Font Awesome 6 Free';
        font-weight: 900;
        margin-right: 5px;
    }

    .bubble-time {
        font-size: 0.65rem;
        color: var(--text-tertiary);
        margin-top: 4px;
        padding: 0 4px;
    }

    .chat-input-bar {
        display: flex;
        gap: 10px;
        padding: 16px 20px;
        border-top: 1px solid var(--glass-border);
        flex-shrink: 0;
    }

    .chat-input-bar input[type=text] {
        flex: 1 1 auto;
        /* Without this, a text input's intrinsic min-width can exceed the
           space actually available in the row, pushing the Send button
           past the (overflow:hidden) container edge where it gets clipped
           — this was cutting the button off on narrow phones. */
        min-width: 0;
        padding: 12px 18px;
        border-radius: 999px;
        font-size: 0.9rem;
    }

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
    .chat-input-bar button:hover:not(:disabled) { transform: translateY(-2px); }
    .chat-input-bar button:disabled { opacity: 0.5; cursor: not-allowed; }

    .typing-hint {
        font-size: 0.72rem;
        color: var(--text-tertiary);
        padding: 0 22px 8px;
        min-height: 14px;
    }

    /* ═══════════════ MOBILE ═══════════════ */
    @media (max-width: 640px) {
        section.hero { padding: 16px 12px 24px; }

        .chat-window {
            height: calc(100dvh - 230px);
            min-height: 320px;
        }

        .chat-window-head { padding: 12px 16px; }
        .chat-messages { padding: 16px; gap: 12px; }
        .bubble-row { max-width: 86%; }
        .bubble { font-size: 0.9rem; padding: 10px 14px; }

        .chat-input-bar { padding: 12px 14px; gap: 8px; }
        /* font-size must stay >=16px or iOS Safari auto-zooms on focus */
        .chat-input-bar input[type=text] { padding: 11px 16px; font-size: 16px; }
        .chat-input-bar button { padding: 0 18px; font-size: 0.85rem; }
        .chat-input-bar button span { display: none; }
    }

    @media (max-width: 380px) {
        .chat-window { height: calc(100dvh - 210px); }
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
                <a href="booking_status.php" class="chat-back-link">
                    <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to Bookings
                </a>
                <p class="topbar-eyebrow">
                    Booking #<?= (int)$booking['id'] ?>
                    <span class="badge chat-status-badge"><?= htmlspecialchars($booking['status']) ?></span>
                </p>
                <h1 class="topbar-title"><?= htmlspecialchars($booking['service_name']) ?></h1>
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
<div class="chat-shell">

    <div class="card chat-window">
        <div class="chat-window-head">
            <span class="bot-dot" aria-hidden="true"></span>
            <span>Our team &amp; AI assistant reply here</span>
        </div>
        <div class="chat-messages" id="chatMessages">
            <?php if (empty($thread)): ?>
                <p class="chat-empty" id="chatEmptyMsg">
                    <i class="fas fa-comments" aria-hidden="true"></i>
                    No messages yet — say hello! Our team (and instant AI assistant) will get back to you here.
                </p>
            <?php else: ?>
                <?php foreach ($thread as $m): ?>
                    <?php
                        $rowClass = $m['kind'] === 'user' ? 'mine' : ($m['kind'] === 'bot' ? 'theirs bot' : 'theirs');
                        $label    = $m['kind'] === 'user' ? 'You' : $m['name'];
                    ?>
                    <div class="bubble-row <?= $rowClass ?>">
                        <span class="bubble-label"><?= htmlspecialchars($label) ?></span>
                        <div class="bubble"><?= nl2br(htmlspecialchars($m['text'])) ?></div>
                        <span class="bubble-time"><?= date('g:i A · M j', strtotime($m['created_at'])) ?></span>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <div class="typing-hint" id="typingHint"></div>
        <form class="chat-input-bar" id="chatForm">
            <input type="text" id="chatInput" placeholder="Type your message..." autocomplete="off" required maxlength="2000">
            <button type="submit" id="chatSendBtn"><i class="fas fa-paper-plane"></i> <span>Send</span></button>
        </form>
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

const BOOKING_ID   = <?= (int)$booking['id'] ?>;
let   CSRF_TOKEN    = <?= json_encode($csrf) ?>;

const messagesEl = document.getElementById('chatMessages');
const emptyMsgEl = document.getElementById('chatEmptyMsg');
const form       = document.getElementById('chatForm');
const input      = document.getElementById('chatInput');
const sendBtn    = document.getElementById('chatSendBtn');
const typingHint = document.getElementById('typingHint');

let lastThreadJSON = <?= json_encode(json_encode($threadForJs)) ?>;

/* Bumped every time a poll is *started*. Used to discard a response that
   comes back after a newer poll has already started — without this, a slow
   poll fired just before "send" can land AFTER the fresh poll that shows
   your new message, and silently overwrite the chat back to the old
   (shorter) state. See pollMessages() below. */
let pollToken = 0;

function escapeHtml(str) {
    const d = document.createElement('div');
    d.innerText = str;
    return d.innerHTML;
}

function makeBubbleRow(m) {
    const mine = m.kind === 'user';
    const bot  = m.kind === 'bot';
    const row  = document.createElement('div');
    row.className = 'bubble-row ' + (mine ? 'mine' : (bot ? 'theirs bot' : 'theirs'));

    const label = document.createElement('span');
    label.className = 'bubble-label';
    label.textContent = mine ? 'You' : m.name;

    const bubble = document.createElement('div');
    bubble.className = 'bubble';
    bubble.innerHTML = escapeHtml(m.text).replace(/\n/g, '<br>');

    const time = document.createElement('span');
    time.className = 'bubble-time';
    time.textContent = m.time;

    row.appendChild(label);
    row.appendChild(bubble);
    row.appendChild(time);
    return row;
}

function renderThread(thread) {
    const key = JSON.stringify(thread);
    if (key === lastThreadJSON) return; // nothing new
    lastThreadJSON = key;

    if (emptyMsgEl) emptyMsgEl.remove();

    messagesEl.innerHTML = '';
    if (thread.length === 0) {
        messagesEl.innerHTML = '<p class="chat-empty">No messages yet — say hello!</p>';
        return;
    }

    thread.forEach(m => messagesEl.appendChild(makeBubbleRow(m)));

    messagesEl.scrollTop = messagesEl.scrollHeight;
}

/* Show the customer's own message the instant it's sent, rather than
   waiting on a poll round-trip to confirm it. A slow bot/API call or a
   busy connection can otherwise delay that round-trip by several
   seconds, making it look like the message never went through.
   Deliberately does NOT touch lastThreadJSON — the next poll (whether
   triggered here or by the background interval) will see the
   authoritative thread from the server differs from our stale baseline
   and do a full re-render, seamlessly replacing this temporary bubble
   and adding anything else that came in (like the bot's reply). This
   avoids any hand-kept counter ever drifting out of sync and silently
   swallowing a real new message. */
function appendOwnMessageNow(text) {
    if (emptyMsgEl) emptyMsgEl.remove();
    const now = new Date();
    const time = now.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', hour12: true })
        + ' · ' + now.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
    messagesEl.appendChild(makeBubbleRow({ kind: 'user', name: 'You', text, time }));
    messagesEl.scrollTop = messagesEl.scrollHeight;
}

async function pollMessages() {
    const myToken = ++pollToken;
    try {
        const res = await fetch(`get_messages.php?booking_id=${BOOKING_ID}`, { credentials: 'same-origin' });
        const data = await res.json();
        if (myToken !== pollToken) return; // a newer poll has since started — this response is stale, ignore it
        if (data.success) renderThread(data.thread);
    } catch (e) { /* silent — keep trying */ }
}

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const message = input.value.trim();
    if (!message) return;

    sendBtn.disabled = true;
    input.value = '';

    let saveData;
    try {
        const saveRes = await fetch('save_message.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ csrf_token: CSRF_TOKEN, booking_id: BOOKING_ID, message })
        });
        saveData = await saveRes.json();
    } catch (err) {
        typingHint.textContent = 'Network error — please try again.';
        sendBtn.disabled = false;
        input.focus();
        return;
    }

    if (!saveData.success) {
        typingHint.textContent = saveData.error || 'Message failed to send. Please try again.';
        sendBtn.disabled = false;
        input.focus();
        return;
    }

    if (saveData.new_csrf) CSRF_TOKEN = saveData.new_csrf;

    appendOwnMessageNow(message);

    // The message is saved — let the user keep chatting right away instead
    // of waiting on the bot call below (which can take several seconds).
    sendBtn.disabled = false;
    input.focus();

    // Ask the AI first-responder to jump in (it will stay silent once a
    // real admin has joined the conversation, or if the bot is off).
    // This runs in its own try/catch — if the bot call is slow, times out,
    // or the connection drops, we still MUST fall through to pollMessages()
    // below. Previously a flaky bot request would throw, skip the poll
    // entirely, and leave the reply invisible until the customer manually
    // reloaded the page. Now the poll always runs once the bot call settles
    // (success or failure), and the background interval acts as a backstop
    // either way.
    typingHint.textContent = 'Sending…';
    try {
        await fetch('messagebot_reply.php', {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                csrf_token: CSRF_TOKEN,
                booking_id: BOOKING_ID,
                message_id: saveData.message_id,
                message
            })
        });
    } catch (err) {
        /* Network hiccup talking to the bot endpoint — ignore here, the
           poll below (and the background interval) will pick up the reply
           whenever it actually lands. */
    }
    typingHint.textContent = '';

    await pollMessages();
});

// Keep the thread live in case the admin replies while the page is open.
setInterval(pollMessages, 4000);
messagesEl.scrollTop = messagesEl.scrollHeight;
</script>

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollUser();</script>

</body>
</html>