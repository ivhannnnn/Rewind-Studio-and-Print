<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/admin_session.php';
include(__DIR__ . "/message_helpers.php");
ensure_message_tables($conn);

header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");

if (!isset($_SESSION['admin']) || empty($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}

/* ── Sidebar notification badges ($pending_bookings, $unread_messages,
   $new_contact_count) ─────────────────────────────────────────────────── */
include __DIR__ . "/notify_counts.php";

$admin_name = htmlspecialchars($_SESSION['admin']['full_name'], ENT_QUOTES, 'UTF-8');

/* ── One row per (user, booking) conversation, with the latest message
   and an unread-from-customer count, newest activity first ──────────── */
$conversations = $conn->query("
    SELECT
        m.user_id,
        m.booking_id,
        u.full_name,
        u.email,
        b.service_name,
        b.status AS booking_status,
        (SELECT message FROM messages
          WHERE user_id = m.user_id AND booking_id = m.booking_id
          ORDER BY created_at DESC LIMIT 1)              AS last_message,
        (SELECT sender FROM messages
          WHERE user_id = m.user_id AND booking_id = m.booking_id
          ORDER BY created_at DESC LIMIT 1)               AS last_sender,
        MAX(m.created_at)                                 AS last_activity,
        SUM(CASE WHEN m.sender = 'user' AND m.status = 'unread' THEN 1 ELSE 0 END) AS unread_count
    FROM   messages m
    JOIN   users    u ON u.id = m.user_id
    JOIN   bookings b ON b.id = m.booking_id
    GROUP  BY m.user_id, m.booking_id
    ORDER  BY last_activity DESC
");
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Messages — Rewind Admin</title>
    <link rel="stylesheet" href="admin_dashboardv4.css?v=<?= @filemtime(__DIR__ . '/admin_dashboardv4.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .topbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; }
        .topbar-left { display: flex; align-items: center; gap: 14px; }
        .topbar-eyebrow { font-size: .75rem; opacity: .55; text-transform: uppercase; margin: 0; }
        .topbar-title   { font-size: 1.5rem; font-weight: 700; margin: 0; }
        .admin-chip { display: flex; align-items: center; gap: 10px; }
        .convo-list { display: flex; flex-direction: column; gap: 10px; }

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
        /* Needs-attention dot — unread messages from the customer, same
           visual language as the dots on Bookings / Payments / Customer
           Service. The numeric .convo-unread badge next to it still shows
           exactly how many. */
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

    <!-- ═══ SIDEBAR ══════════════════════════════════════════════════════ -->
    <script src="nav-hover.js?v=<?= @filemtime(__DIR__ . '/nav-hover.js') ?>"></script>
    <aside class="sidebar" id="sidebar" aria-label="Admin navigation">
        <div class="brand">
            <img src="385319258_714193217393851_8500146797645932462_n (1).jpg" alt="Rewind Studio logo">
            <h2>Rewind Studio</h2>
            <span>Admin Panel</span>
        </div>
        <nav>
            <a href="admin_dashboard.php"><i class="fas fa-chart-line" aria-hidden="true"></i><span>Dashboard</span></a>
            <a href="admin_bookings.php">
                <i class="fas fa-calendar-check" aria-hidden="true"></i><span>Bookings</span>
                <span class="badge" data-badge="pending_bookings" aria-label="<?= $pending_bookings ?> pending"<?= $pending_bookings > 0 ? '' : ' hidden' ?>><?= $pending_bookings ?></span>
            </a>
            <a href="admin_payments.php">
                <i class="fas fa-credit-card" aria-hidden="true"></i><span>Payments</span>
                <span class="badge" data-badge="pending_payments" aria-label="<?= $pending_payments ?> pending verification"<?= $pending_payments > 0 ? '' : ' hidden' ?>><?= $pending_payments ?></span>
            </a>
            <a href="admin_messages.php" class="active">
                <i class="fas fa-envelope" aria-hidden="true"></i><span>Messages</span>
                <span class="badge" data-badge="unread_messages" aria-label="<?= $unread_messages ?> unread"<?= $unread_messages > 0 ? '' : ' hidden' ?>><?= $unread_messages ?></span>
            </a>
            <a href="admin_users.php">
                <i class="fas fa-users" aria-hidden="true"></i><span>Users</span>
                <span class="badge" data-badge="new_users_count" aria-label="<?= $new_users_count ?> new"<?= $new_users_count > 0 ? '' : ' hidden' ?>><?= $new_users_count ?></span>
            </a>
            <a href="admin_sales_report.php"><i class="fas fa-chart-pie" aria-hidden="true"></i><span>Sales Report</span></a>
            <a href="admin_pricing.php"><i class="fas fa-tags" aria-hidden="true"></i><span>Pricing</span></a>
            <a href="admin_services.php">
                <i class="fas fa-box-open" aria-hidden="true"></i><span>Services</span>
            </a>
            <a href="admin_contact_messages.php">
                <i class="fas fa-headset" aria-hidden="true"></i><span>Customer Service</span>
                <span class="badge" data-badge="new_contact_count" aria-label="<?= $new_contact_count ?> new"<?= $new_contact_count > 0 ? '' : ' hidden' ?>><?= $new_contact_count ?></span>
            </a>
            <a href="logout.php" class="nav-logout"><i class="fas fa-right-from-bracket" aria-hidden="true"></i><span>Log Out</span></a>
        </nav>
    </aside>

    <!-- ═══ MAIN ═════════════════════════════════════════════════════════ -->
    <main class="main">

        <div class="topbar">
            <div class="topbar-left">
                <button class="sidebar-toggle" id="sidebarToggle" aria-label="Toggle navigation" aria-expanded="false">
                    <i class="fas fa-bars" aria-hidden="true"></i>
                </button>
                <div>
                    <p class="topbar-eyebrow">Inbox</p>
                    <h1 class="topbar-title">Messages</h1>
                </div>
            </div>
            <div class="admin-chip">
                <div class="admin-avatar" aria-hidden="true"><?= strtoupper(substr($_SESSION['admin']['full_name'], 0, 1)) ?></div>
                <span><?= $admin_name ?></span>
            </div>
        </div>

        <?php if ($conversations->num_rows === 0): ?>
            <div class="empty">
                <i class="fas fa-comments" style="font-size:2.5rem;margin-bottom:14px;opacity:.3"></i>
                <p>No conversations yet.</p>
            </div>
        <?php else: ?>
            <div class="convo-list">
                <?php while ($c = $conversations->fetch_assoc()): ?>
                    <?php
                        $initial = strtoupper(substr($c['full_name'], 0, 1));
                        $who     = $c['last_sender'] === 'admin' ? 'You: ' : '';
                        $snippet = trim((string) $c['last_message']);
                    ?>
                    <a class="convo-card" href="admin_message.php?user_id=<?= (int)$c['user_id'] ?>&booking_id=<?= (int)$c['booking_id'] ?>">
                        <div class="convo-avatar">
                            <?= htmlspecialchars($initial) ?>
                            <?php if ((int)$c['unread_count'] > 0): ?>
                                <span class="convo-dot" title="Unread"></span>
                            <?php endif; ?>
                        </div>
                        <div class="convo-main">
                            <div class="convo-top">
                                <span class="convo-name"><?= htmlspecialchars($c['full_name']) ?></span>
                                <span class="convo-booking">· Booking #<?= (int)$c['booking_id'] ?> · <?= htmlspecialchars($c['service_name']) ?></span>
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
            </div>
        <?php endif; ?>

    </main>

</div>

<script>
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});
</script>

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollAdmin();</script>

</body>
</html>