<?php
require_once __DIR__ . '/session_boot.php';

header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");

/* ── Auth guard ───────────────────────────────────────────────────────────
   SECURITY FIX: this used to run below the schema-migration block, which
   meant every unauthenticated hit to this page — not just admin visits —
   triggered a CREATE TABLE IF NOT EXISTS / SHOW COLUMNS / possible
   ALTER TABLE on every request. None of that DDL took user input, so it
   wasn't exploitable, but there's no reason to let anonymous traffic touch
   the database schema at all. Auth now runs first, before any DB work. */
if (!isset($_SESSION['admin']) || empty($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}

include("db.php");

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
// In case the table already existed from before customer replies were added,
// make sure the 'sender' column is there too.
$hasSenderCol = $conn->query("SHOW COLUMNS FROM contact_message_replies LIKE 'sender'");
if ($hasSenderCol && $hasSenderCol->num_rows === 0) {
    $conn->query("ALTER TABLE contact_message_replies ADD COLUMN sender ENUM('admin','customer') NOT NULL DEFAULT 'admin' AFTER replied_by");
}

$admin_name = htmlspecialchars($_SESSION['admin']['full_name'], ENT_QUOTES, 'UTF-8');

/* ── CSRF token ───────────────────────────────────────────────────────────
   SECURITY FIX: the reply/mark_replied/delete actions below used to have
   no CSRF protection at all — a forged cross-site POST from another page
   could make an already-logged-in admin unknowingly send a reply email or
   delete a customer message. Uses the same admin_csrf session token and
   pattern as admin_bookings.php. ─────────────────────────────────────── */
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

/* ── Sidebar notification badges ($pending_bookings, $unread_messages,
   $new_contact_count) ─────────────────────────────────────────────────── */
include __DIR__ . "/notify_counts.php";

// ── Reply, mark read/replied, or delete a message ───────────────────────
$reply_error = '';
$reply_notice      = $_SESSION['cm_notice']      ?? '';
$reply_notice_type = $_SESSION['cm_notice_type'] ?? 'success';
unset($_SESSION['cm_notice'], $_SESSION['cm_notice_type']);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'], $_POST['id'])) {

    if (!hash_equals($_SESSION['admin_csrf'], $_POST['csrf_token'] ?? '')) {
        $_SESSION['cm_notice']      = 'Invalid request token. Please try again.';
        $_SESSION['cm_notice_type'] = 'error';
        header("Location: admin_contact_messages.php");
        exit();
    }

    $id = (int) $_POST['id'];

    if ($_POST['action'] === 'reply') {
        $reply_text = trim($_POST['reply_text'] ?? '');

        $stmt = $conn->prepare("SELECT * FROM contact_messages WHERE id=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();

        if (!$row) {
            $reply_error = "Message not found.";
        } elseif ($reply_text === '') {
            $reply_error = "Reply can't be empty.";
        } else {
            require_once __DIR__ . '/mail_helpers.php';

            $safeReplyHtml    = nl2br(htmlspecialchars($reply_text, ENT_QUOTES, 'UTF-8'));
            $safeOriginalHtml = nl2br(htmlspecialchars($row['message'], ENT_QUOTES, 'UTF-8'));
            $htmlBody = "
                <p>{$safeReplyHtml}</p>
                <hr>
                <p style=\"color:#888;font-size:.85em\">
                    Your original message:<br>{$safeOriginalHtml}
                </p>
            ";
            $altBody = $reply_text . "\n\n---\nYour original message:\n" . $row['message'];

            $result = send_studio_email(
                $row['email'],
                $row['name'],
                "Re: " . $row['subject'],
                $htmlBody,
                $altBody
            );

            if (!$result['sent'] && !$result['skipped']) {
                // A real send was attempted and genuinely failed (bad credentials,
                // no network, etc.) — don't silently mark it replied.
                $reply_error = "Couldn't send the email. Please check the SMTP settings and try again.";
            } else {
                $replied_by_raw = $_SESSION['admin']['full_name'];

                // Log this reply in the thread table — admins can reply as many
                // times as they need, each one is kept instead of overwriting.
                $stmt2 = $conn->prepare(
                    "INSERT INTO contact_message_replies (contact_message_id, reply_text, replied_by, sender)
                     VALUES (?, ?, ?, 'admin')"
                );
                $stmt2->bind_param("iss", $id, $reply_text, $replied_by_raw);
                $stmt2->execute();

                // Keep these columns updated too (last-reply snapshot used for
                // quick status checks / backward compatibility).
                $stmt3 = $conn->prepare(
                    "UPDATE contact_messages
                        SET status='replied', admin_reply=?, replied_by=?, replied_at=NOW()
                      WHERE id=?"
                );
                $stmt3->bind_param("ssi", $reply_text, $replied_by_raw, $id);
                $stmt3->execute();

                $_SESSION['cm_notice'] = $result['skipped']
                    ? "Reply saved. Email wasn't actually sent because SMTP isn't configured yet (local/dev environment) — see config.php."
                    : "Reply sent to {$row['email']}.";
                $_SESSION['cm_notice_type'] = $result['skipped'] ? 'warning' : 'success';
                $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));

                header("Location: admin_contact_messages.php");
                exit();
            }
        }
    } elseif ($_POST['action'] === 'mark_replied') {
        $stmt = $conn->prepare("UPDATE contact_messages SET status='replied' WHERE id=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
        header("Location: admin_contact_messages.php");
        exit();
    } elseif ($_POST['action'] === 'delete') {
        $stmt = $conn->prepare("DELETE FROM contact_messages WHERE id=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
        header("Location: admin_contact_messages.php");
        exit();
    }
}

// Opening the list marks all "new" messages as "read"
$conn->query("UPDATE contact_messages SET status='read' WHERE status='new'");

$messages = $conn->query("SELECT * FROM contact_messages ORDER BY created_at DESC");

// Group all replies (there can be several per message now) by contact_message_id
$replies_by_message = [];
$repliesResult = $conn->query(
    "SELECT * FROM contact_message_replies ORDER BY created_at ASC"
);
while ($r = $repliesResult->fetch_assoc()) {
    $replies_by_message[$r['contact_message_id']][] = $r;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Service — Rewind Admin</title>
    <link rel="stylesheet" href="admin_dashboardv4.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .topbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 24px; }
        .topbar-left { display: flex; align-items: center; gap: 14px; }
        .topbar-eyebrow { font-size: .75rem; opacity: .55; text-transform: uppercase; margin: 0; }
        .topbar-title   { font-size: 1.5rem; font-weight: 700; margin: 0; }
        .admin-chip { display: flex; align-items: center; gap: 10px; }
        .admin-avatar {
            width: 36px; height: 36px; border-radius: 50%;
            background: #ffffff;
            display: flex; align-items: center; justify-content: center;
            font-weight: 700;
        }

        .cm-list { display: flex; flex-direction: column; gap: 12px; }

        .cm-card {
            background: #ffffff;
            border: 1px solid #000000;
            border-radius: var(--radius-md);
            padding: 18px 20px;
        }
        .cm-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 8px;
        }
        .cm-who { font-weight: 700; }
        .cm-meta { font-size: .78rem; color: #55555a; }
        .cm-subject { font-weight: 600; margin: 4px 0 8px; }
        .cm-body { font-size: .9rem; color: #2b2b2b; white-space: pre-wrap; line-height: 1.5; }
        .cm-status {
            font-size: .7rem; font-weight: 700; text-transform: uppercase;
            padding: 3px 10px; border-radius: 999px; flex-shrink: 0;
        }
        .cm-status.new     { background: var(--info-bg, #eaf1fd); color: var(--info, #2563eb); }
        .cm-status.read    { background: #f0f0f0; color: #55555a; }
        .cm-status.replied { background: var(--success-bg, #e6f7ee); color: var(--success, #0f9d5c); }

        .cm-actions { display: flex; gap: 10px; margin-top: 12px; flex-wrap: wrap; }
        .cm-actions form { display: inline; }
        .cm-btn {
            font-size: .8rem; font-weight: 600; padding: 7px 14px;
            border-radius: var(--radius-sm); border: 1px solid #000000;
            background: #ffffff; cursor: pointer; text-decoration: none; color: #000000;
        }
        .cm-btn:hover { background: #f0f0f0; }
        .cm-btn.danger { color: #e0374b; border-color: #e0374b; }
        .cm-btn.primary { background: #000000; color: #ffffff; }
        .cm-btn.primary:hover { background: #222222; }

        .cm-bot-reply {
            margin-top: 14px;
            padding-top: 14px;
            border-top: 1px solid #eee;
        }
        .cm-bot-reply-box {
            background: #f6f6f6;
            border: 1px dashed #888;
            border-radius: var(--radius-sm);
            padding: 12px 14px;
            font-size: .85rem;
        }
        .cm-bot-reply-meta { color: #55555a; font-size: .75rem; margin-bottom: 6px; }

        .cm-reply-box {
            margin-top: 14px;
            padding-top: 14px;
            border-top: 1px solid #eee;
        }
        .cm-reply-sent {
            background: var(--success-bg, #e6f7ee);
            border: 1px solid var(--success, #0f9d5c);
            border-radius: var(--radius-sm);
            padding: 12px 14px;
            font-size: .85rem;
        }
        .cm-reply-sent + .cm-reply-sent { margin-top: 10px; }
        .cm-reply-sent--customer {
            background: var(--info-bg, #eaf1fd);
            border: 1px solid var(--info, #2563eb);
        }
        .cm-reply-sent .cm-reply-meta { color: #55555a; font-size: .75rem; margin-bottom: 6px; }
        .cm-reply-form textarea {
            width: 100%; min-height: 90px; padding: 10px 12px;
            border: 1px solid #000000; border-radius: var(--radius-sm);
            font-family: inherit; font-size: .9rem; resize: vertical;
            margin-bottom: 10px;
        }

        .cm-error {
            background: var(--danger-bg, #fdeaec);
            color: var(--danger, #e0374b);
            border: 1px solid var(--danger, #e0374b);
            border-radius: var(--radius-sm);
            padding: 10px 14px;
            font-size: .85rem;
            margin-bottom: 16px;
        }
        .cm-notice {
            border-radius: var(--radius-sm);
            padding: 10px 14px;
            font-size: .85rem;
            margin-bottom: 16px;
        }
        .cm-notice.success {
            background: var(--success-bg, #e6f7ee);
            color: var(--success, #0f9d5c);
            border: 1px solid var(--success, #0f9d5c);
        }
        .cm-notice.warning {
            background: var(--warning-bg, #fef3e2);
            color: var(--warning, #b45309);
            border: 1px solid var(--warning, #b45309);
        }

        .empty { text-align: center; padding: 60px 20px; color: #000000; }
    </style>
</head>
<body>

<div class="admin-layout">

    <!-- ═══ SIDEBAR ══════════════════════════════════════════════════════ -->
    <aside class="sidebar" id="sidebar" aria-label="Admin navigation">
        <div class="brand">
            <img src="385319258_714193217393851_8500146797645932462_n (1).jpg" alt="Rewind Studio logo">
            <h2>Rewind Studio</h2>
            <span>Admin Panel</span>
        </div>
      <nav>
            <a href="admin_dashboard.php">
                <i class="fas fa-chart-line" aria-hidden="true"></i><span>Dashboard</span>
            </a>
            <a href="admin_bookings.php">
                <i class="fas fa-calendar-check" aria-hidden="true"></i><span>Bookings</span>
                <?php if ($pending_bookings > 0): ?>
                    <span class="badge" aria-label="<?= $pending_bookings ?> pending">
                        <?= $pending_bookings ?>
                    </span>
                <?php endif; ?>
            </a>
            <a href="admin_payments.php">
                <i class="fas fa-credit-card" aria-hidden="true"></i><span>Payments</span>
            </a>
            <a href="admin_messages.php">
                <i class="fas fa-envelope" aria-hidden="true"></i><span>Messages</span>
                <?php if ($unread_messages > 0): ?>
                    <span class="badge" aria-label="<?= $unread_messages ?> unread">
                        <?= $unread_messages ?>
                    </span>
                <?php endif; ?>
            </a>
            <a href="admin_users.php">
                <i class="fas fa-users" aria-hidden="true"></i><span>Users</span>
            </a>
            <a href="admin_sales_report.php" >
                <i class="fas fa-chart-pie" aria-hidden="true"></i><span>Sales Report</span>
            </a>
            <a href="admin_contact_messages.php" class="active">
                <i class="fas fa-headset" aria-hidden="true"></i><span>Customer Service</span>
                <?php if ($new_contact_count > 0): ?>
                    <span class="badge" aria-label="<?= $new_contact_count ?> new">
                        <?= $new_contact_count ?>
                    </span>
                <?php endif; ?>
            </a>
            <a href="logout.php" class="nav-logout">
                <i class="fas fa-right-from-bracket" aria-hidden="true"></i><span>Log Out</span>
            </a>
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
                    <p class="topbar-eyebrow">Contact form</p>
                    <h1 class="topbar-title">Customer Service</h1>
                </div>
            </div>
            <div class="admin-chip">
                <div class="admin-avatar" aria-hidden="true"><?= strtoupper(substr($_SESSION['admin']['full_name'], 0, 1)) ?></div>
                <span><?= $admin_name ?></span>
            </div>
        </div>

        <?php if ($reply_notice): ?>
            <div class="cm-notice <?= htmlspecialchars($reply_notice_type, ENT_QUOTES, 'UTF-8') ?>">
                <i class="fas fa-<?= $reply_notice_type === 'warning' ? 'triangle-exclamation' : 'circle-check' ?>" aria-hidden="true"></i>
                <?= htmlspecialchars($reply_notice, ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if ($reply_error): ?>
            <div class="cm-error"><i class="fas fa-circle-exclamation" aria-hidden="true"></i> <?= htmlspecialchars($reply_error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if ($messages->num_rows === 0): ?>
            <div class="empty">
                <i class="fas fa-headset" style="font-size:2.5rem;margin-bottom:14px;opacity:.3"></i>
                <p>No customer service messages yet.</p>
            </div>
        <?php else: ?>
            <div class="cm-list">
                <?php while ($m = $messages->fetch_assoc()): ?>
                    <div class="cm-card">
                        <div class="cm-top">
                            <div>
                                <div class="cm-who"><?= htmlspecialchars($m['name'], ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="cm-meta">
                                    <?= htmlspecialchars($m['email'], ENT_QUOTES, 'UTF-8') ?>
                                    <?php if (!empty($m['phone'])): ?>
                                        · <?= htmlspecialchars($m['phone'], ENT_QUOTES, 'UTF-8') ?>
                                    <?php endif; ?>
                                    · <?= date('M j, Y g:i A', strtotime($m['created_at'])) ?>
                                </div>
                            </div>
                            <span class="cm-status <?= htmlspecialchars($m['status'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($m['status'], ENT_QUOTES, 'UTF-8') ?>
                            </span>
                        </div>
                        <div class="cm-subject"><?= htmlspecialchars($m['subject'], ENT_QUOTES, 'UTF-8') ?></div>
                        <div class="cm-body"><?= htmlspecialchars($m['message'], ENT_QUOTES, 'UTF-8') ?></div>

                        <?php if (!empty($m['bot_reply'])): ?>
                            <div class="cm-bot-reply">
                                <div class="cm-bot-reply-box">
                                    <div class="cm-bot-reply-meta">
                                        <i class="fas fa-robot" aria-hidden="true"></i> AI instant reply
                                        <?php if (!empty($m['bot_replied_at'])): ?>
                                            · <?= date('M j, Y g:i A', strtotime($m['bot_replied_at'])) ?>
                                        <?php endif; ?>
                                        (sent automatically to the customer on the site)
                                    </div>
                                    <?= nl2br(htmlspecialchars($m['bot_reply'], ENT_QUOTES, 'UTF-8')) ?>
                                </div>
                            </div>
                        <?php endif; ?>

                        <?php $thread = $replies_by_message[$m['id']] ?? []; ?>
                        <?php if ($thread): ?>
                            <div class="cm-reply-box">
                                <?php foreach ($thread as $reply): ?>
                                    <?php if (($reply['sender'] ?? 'admin') === 'customer'): ?>
                                        <div class="cm-reply-sent cm-reply-sent--customer">
                                            <div class="cm-reply-meta">
                                                <i class="fas fa-user" aria-hidden="true"></i>
                                                <?= htmlspecialchars($m['name'], ENT_QUOTES, 'UTF-8') ?> replied
                                                · <?= date('M j, Y g:i A', strtotime($reply['created_at'])) ?>
                                            </div>
                                            <?= nl2br(htmlspecialchars($reply['reply_text'], ENT_QUOTES, 'UTF-8')) ?>
                                        </div>
                                    <?php else: ?>
                                        <div class="cm-reply-sent">
                                            <div class="cm-reply-meta">
                                                <i class="fas fa-reply" aria-hidden="true"></i>
                                                Replied by <?= htmlspecialchars($reply['replied_by'] ?? 'Admin', ENT_QUOTES, 'UTF-8') ?>
                                                · <?= date('M j, Y g:i A', strtotime($reply['created_at'])) ?>
                                            </div>
                                            <?= nl2br(htmlspecialchars($reply['reply_text'], ENT_QUOTES, 'UTF-8')) ?>
                                        </div>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>

                        <!-- Reply form always available — admins can send as many follow-up replies as needed -->
                        <div class="cm-reply-box">
                            <form class="cm-reply-form" method="POST">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                <input type="hidden" name="action" value="reply">
                                <textarea name="reply_text" placeholder="<?= $thread ? 'Write a follow-up reply — this will be emailed to ' : 'Write your reply — this will be emailed to ' ?><?= htmlspecialchars($m['email'], ENT_QUOTES, 'UTF-8') ?>" required></textarea>
                                <button type="submit" class="cm-btn primary">
                                    <i class="fas fa-paper-plane" aria-hidden="true"></i> <?= $thread ? 'Send Follow-up' : 'Send Reply' ?>
                                </button>
                            </form>
                        </div>

                        <div class="cm-actions">
                            <a class="cm-btn" href="mailto:<?= htmlspecialchars($m['email'], ENT_QUOTES, 'UTF-8') ?>?subject=Re: <?= rawurlencode($m['subject']) ?>">
                                <i class="fas fa-envelope-open-text" aria-hidden="true"></i> Open in Email App Instead
                            </a>
                            <form method="POST" onsubmit="return confirm('Delete this message?');">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                <input type="hidden" name="action" value="delete">
                                <button type="submit" class="cm-btn danger">
                                    <i class="fas fa-trash" aria-hidden="true"></i> Delete
                                </button>
                            </form>
                        </div>
                    </div>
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

<script src="realtime-poll.js"></script>
<script>startRealtimePollAdmin();</script>

</body>
</html>