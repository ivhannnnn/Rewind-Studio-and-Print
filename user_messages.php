<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';

header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");

if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit();
}

$user_id = (int) $_SESSION['user']['id'];
$current = basename($_SERVER['PHP_SELF']);

/* ── One row per booking conversation the user has, latest activity first ── */
$stmt = $conn->prepare("
    SELECT
        m.booking_id,
        b.service_name,
        b.status AS booking_status,
        (SELECT message FROM messages
          WHERE user_id = m.user_id AND booking_id = m.booking_id
          ORDER BY created_at DESC LIMIT 1)              AS last_message,
        (SELECT sender FROM messages
          WHERE user_id = m.user_id AND booking_id = m.booking_id
          ORDER BY created_at DESC LIMIT 1)               AS last_sender,
        MAX(m.created_at)                                 AS last_activity,
        SUM(CASE WHEN m.sender = 'admin' AND m.status = 'unread' THEN 1 ELSE 0 END) AS unread_count
    FROM   messages m
    JOIN   bookings b ON b.id = m.booking_id
    WHERE  m.user_id = ?
    GROUP  BY m.booking_id
    ORDER  BY last_activity DESC
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$conversations = $stmt->get_result();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messages — Rewind Studio</title>
    <link rel="stylesheet" href="booking_status_v11.css?v=<?= @filemtime(__DIR__ . '/booking_status_v11.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .msg-shell { max-width: 760px; margin: 0 auto; display: flex; flex-direction: column; gap: 12px; }

        .convo-card {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            background: #ffffff;
            border: 1px solid #000000;
            backdrop-filter: var(--blur);
            -webkit-backdrop-filter: var(--blur);
            border-radius: var(--radius-md);
            padding: 16px 20px;
            text-decoration: none;
            color: #000000;
            transition: var(--transition);
        }
        .convo-card:hover { border-color: #000000; transform: translateY(-1px); }

        .convo-avatar {
            width: 42px; height: 42px; border-radius: 50%;
            background: #ffffff;
            color: #000000;
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; flex-shrink: 0;
            position: relative;
        }
        /* Unread dot — a new reply from the studio on this booking's thread. */
        .convo-dot {
            position: absolute; top: -2px; right: -2px;
            width: 12px; height: 12px; border-radius: 50%;
            background: var(--info, #2563eb);
            border: 2px solid #fff;
            box-shadow: 0 0 0 2px rgba(37,99,235,.18);
        }

        .convo-main { flex: 1; min-width: 0; }
        .convo-top { display: flex; align-items: baseline; gap: 8px; }
        .convo-name { font-weight: 600; }
        .convo-booking { font-size: .78rem; color: #000000; }
        .convo-snippet {
            font-size: .85rem;
            color: #000000;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 480px;
        }
        .convo-snippet .who { color: #000000; }

        .convo-side { display: flex; flex-direction: column; align-items: flex-end; gap: 6px; flex-shrink: 0; }
        .convo-time { font-size: .72rem; color: #000000; }
        .convo-unread {
            background: var(--info-bg, #eaf1fd);
            color: var(--info, #2563eb);
            font-size: .7rem;
            font-weight: 700;
            border-radius: 999px;
            padding: 3px 10px;
        }

        .empty { text-align: center; padding: 60px 20px; color: #000000; }

        /* ═══════════════ MOBILE ═══════════════ */
        @media (max-width: 640px) {
            section.hero { padding: 16px 12px 24px; }
            .convo-card { flex-wrap: wrap; padding: 14px 16px; gap: 10px; }
            .convo-main { order: 2; flex-basis: 100%; }
            .convo-side { order: 3; flex-direction: row; align-items: center; gap: 8px; }
            .convo-snippet { max-width: 100%; }
            .convo-top { flex-wrap: wrap; }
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
                <p class="topbar-eyebrow">Inbox</p>
                <h1 class="topbar-title">Messages</h1>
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
<div class="msg-shell">

    <?php if ($conversations->num_rows === 0): ?>
        <div class="empty">
            <i class="fas fa-comments" style="font-size:2.5rem;margin-bottom:14px;opacity:.3"></i>
            <p>No conversations yet. Open a booking on the Booking Status page and tap "Message Admin" to start one.</p>
        </div>
    <?php else: ?>
        <?php while ($c = $conversations->fetch_assoc()): ?>
            <?php
                $who     = $c['last_sender'] === 'user' ? 'You: ' : '';
                $snippet = trim((string) $c['last_message']);
            ?>
            <a class="convo-card" href="user_message.php?booking_id=<?= (int)$c['booking_id'] ?>">
                <div class="convo-avatar">
                    <i class="fas fa-comments"></i>
                    <?php if ((int)$c['unread_count'] > 0): ?>
                        <span class="convo-dot" title="Unread"></span>
                    <?php endif; ?>
                </div>
                <div class="convo-main">
                    <div class="convo-top">
                        <span class="convo-name"><?= htmlspecialchars($c['service_name']) ?></span>
                        <span class="convo-booking">· Booking #<?= (int)$c['booking_id'] ?> · <?= htmlspecialchars($c['booking_status']) ?></span>
                    </div>
                    <div class="convo-snippet">
                        <?php if ($who): ?><span class="who"><?= $who ?></span><?php endif; ?>
                        <?= htmlspecialchars($snippet !== '' ? $snippet : 'No messages yet') ?>
                    </div>
                </div>
                <div class="convo-side">
                    <span class="convo-time"><?= date('M j, g:i A', strtotime($c['last_activity'])) ?></span>
                    <?php if ((int)$c['unread_count'] > 0): ?>
                        <span class="convo-unread"><?= (int)$c['unread_count'] ?> new</span>
                    <?php endif; ?>
                </div>
            </a>
        <?php endwhile; ?>
    <?php endif; ?>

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