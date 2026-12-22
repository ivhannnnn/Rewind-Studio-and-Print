<?php
/* Prevents the "Allocation of JIT memory failed" PCRE warning some hosts
   throw on preg_split()/preg_match() from leaking into the page output. */
ini_set('pcre.jit', '0');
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
require_once __DIR__ . '/admin_session.php';
if (empty($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}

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
//
// NOTICE HANDLING: notices are tied to the specific message they're about
// (via cm_notice_id) wherever that message is still on the page, so the
// admin sees "Reply sent to Jane" right on Jane's conversation instead of
// one generic banner at the top that could be about anybody. Only actions
// that remove the conversation entirely (delete) or aren't about one
// particular message (bad CSRF token) fall back to the top-of-page banner
// — and even then the customer's name is spelled out in the message text.
$reply_error     = '';
$reply_error_id  = null;

$reply_notice      = $_SESSION['cm_notice']      ?? '';
$reply_notice_type = $_SESSION['cm_notice_type'] ?? 'success';
$reply_notice_id   = $_SESSION['cm_notice_id']   ?? null;
unset($_SESSION['cm_notice'], $_SESSION['cm_notice_type'], $_SESSION['cm_notice_id']);

/* ── Mark ONE conversation as read ────────────────────────────────────────
   Called via fetch() from the browser when the admin clicks a customer in
   the list. This must stay above the general POST handler below so it
   answers with JSON and exits before anything else runs. It deliberately
   does NOT rotate the CSRF token — the other forms on the page still need
   the same token to keep working. ─────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'mark_read' && isset($_POST['id'])) {
    header('Content-Type: application/json');

    if (!hash_equals($_SESSION['admin_csrf'], $_POST['csrf_token'] ?? '')) {
        http_response_code(403);
        echo json_encode(['ok' => false]);
        exit();
    }

    $id = (int) $_POST['id'];
    $stmt = $conn->prepare("UPDATE contact_messages SET status='read' WHERE id=? AND status='new'");
    $stmt->bind_param("i", $id);
    $stmt->execute();

    echo json_encode(['ok' => true]);
    exit();
}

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
            $reply_error    = "Message not found.";
            $reply_error_id = $id;
        } elseif ($reply_text === '') {
            $reply_error    = "Reply can't be empty.";
            $reply_error_id = $id;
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
                $reply_error    = "Couldn't send the email. Please check the SMTP settings and try again.";
                $reply_error_id = $id;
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
                    ? "Reply to {$row['name']} was saved, but no email was actually sent because SMTP isn't configured yet (local/dev environment) — see config.php."
                    : "Reply sent to {$row['name']} ({$row['email']}).";
                $_SESSION['cm_notice_type'] = $result['skipped'] ? 'warning' : 'success';
                $_SESSION['cm_notice_id']   = $id;
                $_SESSION['admin_csrf']     = bin2hex(random_bytes(32));

                header("Location: admin_contact_messages.php");
                exit();
            }
        }
    } elseif ($_POST['action'] === 'mark_replied') {
        $stmt = $conn->prepare("SELECT name FROM contact_messages WHERE id=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $nameRow = $stmt->get_result()->fetch_assoc();

        $stmt = $conn->prepare("UPDATE contact_messages SET status='replied' WHERE id=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();

        $_SESSION['cm_notice']      = $nameRow ? "Marked {$nameRow['name']}'s message as replied." : "Message marked as replied.";
        $_SESSION['cm_notice_type'] = 'success';
        $_SESSION['cm_notice_id']   = $id;
        $_SESSION['admin_csrf']     = bin2hex(random_bytes(32));
        header("Location: admin_contact_messages.php");
        exit();
    } elseif ($_POST['action'] === 'delete') {
        $stmt = $conn->prepare("SELECT name FROM contact_messages WHERE id=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $nameRow = $stmt->get_result()->fetch_assoc();

        $stmt = $conn->prepare("DELETE FROM contact_messages WHERE id=?");
        $stmt->bind_param("i", $id);
        $stmt->execute();

        // The conversation is gone after this, so there's nothing to attach
        // an inline alert to — the customer's name goes into the banner text.
        $_SESSION['cm_notice']      = $nameRow ? "Deleted the message from {$nameRow['name']}." : "Message deleted.";
        $_SESSION['cm_notice_type'] = 'success';
        $_SESSION['admin_csrf']     = bin2hex(random_bytes(32));
        header("Location: admin_contact_messages.php");
        exit();
    }
}

// NOTE: opening this page no longer marks every "new" message as "read".
// That used to happen here in one blanket UPDATE, which is why the unread
// dots never had a chance to show. Now a message only becomes "read" when
// its conversation is actually opened (see the mark_read handler above and
// the auto-open block below).

// Pulled into a plain array (rather than left as a mysqli result) because
// this page now needs to walk the message set twice — once to build the
// left-hand customer list, once to build the right-hand conversation panels.
$messagesResult = $conn->query("SELECT * FROM contact_messages ORDER BY created_at DESC");
$messages = [];
while ($row = $messagesResult->fetch_assoc()) {
    $messages[] = $row;
}

// Group all replies (there can be several per message now) by contact_message_id
$replies_by_message = [];
$repliesResult = $conn->query(
    "SELECT * FROM contact_message_replies ORDER BY created_at ASC"
);
while ($r = $repliesResult->fetch_assoc()) {
    $replies_by_message[$r['contact_message_id']][] = $r;
}

// Notices/errors tied to a specific message render inline on that
// conversation instead of in the top banner — this tracks whether the top
// banner still has anything left to show once all the id-matched ones are
// accounted for.
$show_top_notice = $reply_notice && $reply_notice_id === null;
$show_top_error  = $reply_error && $reply_error_id === null;

// Which conversation should be open when the page loads: whichever one a
// notice/error is attached to (so replying/marking/deleting keeps that
// person's thread in view), otherwise just the most recent customer.
$initial_id = null;
if ($reply_notice_id !== null) {
    $initial_id = (int) $reply_notice_id;
} elseif ($reply_error_id !== null) {
    $initial_id = (int) $reply_error_id;
} elseif (!empty($messages)) {
    $initial_id = (int) $messages[0]['id'];
}

// The conversation that's already open on page load counts as "seen", so
// mark just that one as read. Every other "new" message keeps its dot
// until the admin clicks into it.
foreach ($messages as &$mm) {
    if ((int)$mm['id'] === $initial_id && $mm['status'] === 'new') {
        $u = $conn->prepare("UPDATE contact_messages SET status='read' WHERE id=? AND status='new'");
        $u->bind_param("i", $initial_id);
        $u->execute();
        $mm['status'] = 'read';
    }
}
unset($mm);

$initials = function (string $name): string {
    $name = trim($name);
    if ($name === '') return '?';
    $parts = preg_split('/\s+/', $name);
    $first = mb_substr($parts[0], 0, 1);
    $last  = count($parts) > 1 ? mb_substr(end($parts), 0, 1) : '';
    return mb_strtoupper($first . $last);
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Service — Rewind Admin</title>
    <link rel="stylesheet" href="admin_dashboardv4.css?v=<?= @filemtime(__DIR__ . '/admin_dashboardv4.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --cm-accent:       #1a1a1a;
            --cm-border:       #e4e4e7;
            --cm-border-soft:  #ececef;
            --cm-muted:        #6b6b73;
            --cm-bg-subtle:    #fafafa;
            --cm-success:      #0f9d5c;
            --cm-success-bg:   #e9f8f0;
            --cm-warning:      #b45309;
            --cm-warning-bg:   #fef3e2;
            --cm-danger:       #d63847;
            --cm-danger-bg:    #fdecee;
            --cm-info:         #2563eb;
            --cm-info-bg:      #edf3ff;
        }

        .topbar { display: flex; justify-content: space-between; align-items: center; margin-bottom: 26px; }
        .topbar-left { display: flex; align-items: center; gap: 14px; }
        .topbar-eyebrow { font-size: .72rem; letter-spacing: .06em; text-transform: uppercase; opacity: .55; margin: 0 0 2px; }
        .topbar-title   { font-size: 1.5rem; font-weight: 700; margin: 0; letter-spacing: -0.01em; }
        .admin-chip { display: flex; align-items: center; gap: 10px; }
        .admin-avatar {
            width: 36px; height: 36px; border-radius: 50%;
            background: var(--cm-accent); color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: .85rem;
        }

        /* ── Two-pane inbox layout ─────────────────────────────────────────
           Left: a fast-scanning list of every customer who's messaged in.
           Right: the full conversation for whichever one is selected. Only
           one conversation is ever visible at once, so there's no more
           scrolling past a wall of cards to find someone. ───────────────── */
        .cm-layout {
            display: flex;
            gap: 20px;
            align-items: stretch;
            height: calc(100vh - 150px);
            min-height: 480px;
        }

        .cm-inbox {
            width: 340px;
            flex-shrink: 0;
            display: flex;
            flex-direction: column;
            background: rgba(255, 255, 255, 0.35);
            backdrop-filter: blur(5px);
            -webkit-backdrop-filter: blur(20px);
            border: 1px solid rgba(255, 255, 255, 0.6);
            border-radius: 14px;
            overflow: hidden;
            box-shadow: 0 8px 32px rgba(0,0,0,0.08);
        }
        .cm-inbox-header {
            padding: 16px 16px 12px;
            border-bottom: 1px solid var(--cm-border-soft);
            flex-shrink: 0;
        }
        .cm-inbox-title { font-weight: 700; font-size: 1rem; margin-bottom: 10px; }
        .cm-inbox-count { font-weight: 500; color: var(--cm-muted); }
        .cm-search {
            position: relative;
            display: flex;
            align-items: center;
        }
        .cm-search i {
            position: absolute; left: 11px; color: var(--cm-muted); font-size: .8rem;
        }
        .cm-search input {
            width: 100%;
            padding: 8px 10px 8px 30px;
            border: 1px solid var(--cm-border);
            border-radius: 8px;
            font-size: .85rem;
            font-family: inherit;
            background: rgba(255, 255, 255, 0.6);
        }
        .cm-search input:focus { outline: none; border-color: var(--cm-accent); }

        .cm-inbox-list {
            overflow-y: auto; flex: 1;
            display: flex; flex-direction: column; gap: 9px;
            padding: 12px;
        }
        .cm-inbox-item {
            width: 100%;
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 13px 14px;
            border: 1px solid var(--cm-border-soft);
            border-radius: 12px;
            background: #ffffff;
            cursor: pointer;
            text-align: left;
            font-family: inherit;
            position: relative;
            transition: background .12s ease, border-color .12s ease, box-shadow .12s ease;
        }
        .cm-inbox-item:hover { background: var(--cm-bg-subtle); border-color: #d8d8dc; }
        .cm-inbox-item.active {
            background: #f1f5ff;
            border-color: var(--cm-accent);
            box-shadow: inset 3px 0 0 0 var(--cm-accent);
        }
        .cm-inbox-avatar {
            width: 36px; height: 36px; border-radius: 50%; flex-shrink: 0;
            background: var(--cm-bg-subtle); border: 1px solid var(--cm-border);
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: .74rem; color: var(--cm-accent);
        }
        .cm-inbox-info { min-width: 0; flex: 1; }
        .cm-inbox-row1 { display: flex; justify-content: space-between; gap: 8px; align-items: baseline; }
        .cm-inbox-name { font-weight: 700; font-size: .87rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cm-inbox-time { font-size: .7rem; color: var(--cm-muted); flex-shrink: 0; }
        .cm-inbox-subject {
            font-size: .8rem; font-weight: 600; color: #333338; margin-top: 2px;
            overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        }
        .cm-inbox-snippet {
            font-size: .76rem; color: var(--cm-muted); margin-top: 1px;
            overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        }

        /* ── Unread indicator: a blue dot on any conversation whose status
           is still "new". Disappears as soon as the conversation is opened. */
        .cm-unread-dot {
            width: 10px; height: 10px; border-radius: 50%; flex-shrink: 0;
            background: var(--cm-info);
            box-shadow: 0 0 0 3px rgba(37, 99, 235, .18);
            align-self: center;
        }
        .cm-inbox-item.unread .cm-inbox-name,
        .cm-inbox-item.unread .cm-inbox-subject { color: #000; }
        .cm-inbox-item.unread .cm-inbox-snippet { color: #333338; font-weight: 600; }

        .cm-detail { flex: 1; min-width: 0; overflow-y: auto; }
        .cm-detail-panel { display: none; }
        .cm-detail-panel.active { display: block; }
        .cm-back-btn {
            display: none; /* only shown on narrow screens, see media query */
            align-items: center; gap: 7px;
            background: none; border: none; cursor: pointer;
            font-size: .85rem; font-weight: 600; color: var(--cm-accent);
            padding: 4px 0 14px; font-family: inherit;
        }

        .cm-card {
            background: var(--glass-bg-strong);
            backdrop-filter: var(--glass-blur);
            -webkit-backdrop-filter: var(--glass-blur);
            border: 1px solid var(--glass-border);
            border-radius: 18px;
            padding: 26px 26px 22px;
            box-shadow: var(--shadow-md);
        }

        .cm-top {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 14px;
            margin-bottom: 12px;
        }
        .cm-who-row { display: flex; align-items: center; gap: 12px; }
        .cm-avatar {
            width: 40px; height: 40px; border-radius: 50%; flex-shrink: 0;
            background: var(--cm-bg-subtle); border: 1px solid var(--cm-border);
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: .8rem; color: var(--cm-accent);
        }
        .cm-who { font-weight: 700; font-size: .96rem; line-height: 1.3; }
        .cm-meta { font-size: .78rem; color: var(--cm-muted); margin-top: 1px; }
        .cm-subject { font-weight: 600; font-size: .95rem; margin: 12px 0 6px; }
        .cm-body {
            font-size: .89rem; color: #333338; white-space: pre-wrap;
            line-height: 1.6; background: var(--cm-bg-subtle);
            border: 1px solid var(--cm-border-soft); border-radius: 10px;
            padding: 12px 14px;
        }

        .cm-status {
            font-size: .68rem; font-weight: 700; text-transform: uppercase;
            letter-spacing: .03em;
            padding: 4px 11px; border-radius: 999px; flex-shrink: 0;
            white-space: nowrap;
        }
        .cm-status.new     { background: var(--cm-info-bg);    color: var(--cm-info); }
        .cm-status.read    { background: #f1f1f3;              color: var(--cm-muted); }
        .cm-status.replied { background: var(--cm-success-bg); color: var(--cm-success); }

        .cm-actions { display: flex; gap: 10px; margin-top: 14px; flex-wrap: wrap; }
        .cm-actions form { display: inline; }
        .cm-btn {
            font-size: .8rem; font-weight: 600; padding: 8px 14px;
            border-radius: 8px; border: 1px solid var(--cm-border);
            background: #ffffff; cursor: pointer; text-decoration: none;
            color: var(--cm-accent); transition: background .15s ease, border-color .15s ease,
                   transform .15s ease, box-shadow .15s ease;
            display: inline-flex; align-items: center; gap: 6px;
        }
        .cm-btn:hover { background: var(--cm-bg-subtle); border-color: #cfcfd4; transform: translateY(-1px); box-shadow: 0 6px 16px rgba(16,16,20,0.08); }
        .cm-btn.danger { color: var(--cm-danger); border-color: #f3c7cc; }
        .cm-btn.danger:hover { background: var(--cm-danger-bg); border-color: var(--cm-danger); }
        .cm-btn.primary { background: var(--cm-accent); color: #ffffff; border-color: var(--cm-accent); }
        .cm-btn.primary:hover { background: #333338; }

        .cm-bot-reply { margin-top: 14px; }
        .cm-bot-reply-box {
            background: #fbfbfc;
            border: 1px dashed #c7c7cf;
            border-radius: 10px;
            padding: 12px 14px;
            font-size: .85rem;
            line-height: 1.55;
        }
        .cm-bot-reply-meta { color: var(--cm-muted); font-size: .74rem; margin-bottom: 6px; display: flex; align-items: center; gap: 6px; }

        /* ── Reply thread: simple chat-style alignment ──
           admin replies lean right (studio voice), customer replies lean
           left (their voice) — easy to scan a back-and-forth at a glance. */
        .cm-thread { margin-top: 16px; display: flex; flex-direction: column; gap: 8px; }
        .cm-bubble {
            max-width: 82%;
            border-radius: 12px;
            padding: 10px 13px;
            font-size: .85rem;
            line-height: 1.55;
        }
        .cm-bubble-meta { font-size: .72rem; margin-bottom: 4px; display: flex; align-items: center; gap: 6px; opacity: .75; }
        .cm-bubble.admin {
            align-self: flex-end;
            background: #f1f5ff;
            border: 1px solid #d7e3fb;
            color: #1c2b4a;
        }
        .cm-bubble.customer {
            align-self: flex-start;
            background: var(--cm-bg-subtle);
            border: 1px solid var(--cm-border-soft);
            color: #2b2b2b;
        }

        .cm-reply-box { margin-top: 16px; padding-top: 16px; border-top: 1px solid var(--cm-border-soft); }
        .cm-reply-form textarea {
            width: 100%; min-height: 84px; padding: 10px 13px;
            border: 1px solid var(--cm-border); border-radius: 10px;
            font-family: inherit; font-size: .88rem; resize: vertical;
            margin-bottom: 10px; transition: border-color .15s ease;
        }
        .cm-reply-form textarea:focus { outline: none; border-color: var(--cm-accent); }

        /* ── Alerts: same visual language whether shown at the top of the
           page or inline on one specific conversation. ─────────────────── */
        .cm-alert {
            display: flex; align-items: flex-start; gap: 9px;
            border-radius: 10px;
            padding: 11px 14px;
            font-size: .85rem;
            line-height: 1.5;
            margin-bottom: 16px;
        }
        .cm-alert i { margin-top: 2px; }
        .cm-alert.success { background: var(--cm-success-bg); color: var(--cm-success); border: 1px solid #bfe9d3; }
        .cm-alert.warning { background: var(--cm-warning-bg); color: var(--cm-warning); border: 1px solid #f5dcac; }
        .cm-alert.error   { background: var(--cm-danger-bg);  color: var(--cm-danger);  border: 1px solid #f3c7cc; }
        .cm-card .cm-alert { margin-bottom: 12px; }

        .empty { text-align: center; padding: 70px 20px; color: var(--cm-muted); }
        .empty i { display: block; margin-bottom: 14px; opacity: .3; }
        .cm-inbox-empty { text-align: center; padding: 40px 16px; color: var(--cm-muted); font-size: .85rem; }

        /* ── Narrow screens: stack list/detail, one visible at a time ────── */
        @media (max-width: 900px) {
            .cm-layout { height: auto; min-height: 0; flex-direction: column; }
            .cm-inbox { width: 100%; }
            .cm-inbox-list { max-height: 60vh; }
            .cm-detail { display: none; }
            .cm-back-btn { display: inline-flex; }
            .cm-layout.cm-mobile-detail-open .cm-inbox { display: none; }
            .cm-layout.cm-mobile-detail-open .cm-detail { display: block; }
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
            <a href="admin_dashboard.php">
                <i class="fas fa-chart-line" aria-hidden="true"></i><span>Dashboard</span>
            </a>
            <a href="admin_bookings.php">
                <i class="fas fa-calendar-check" aria-hidden="true"></i><span>Bookings</span>
                <span class="badge" data-badge="pending_bookings" aria-label="<?= $pending_bookings ?> pending"<?= $pending_bookings > 0 ? '' : ' hidden' ?>>
                    <?= $pending_bookings ?>
                </span>
            </a>
            <a href="admin_payments.php">
                <i class="fas fa-credit-card" aria-hidden="true"></i><span>Payments</span>
                <span class="badge" data-badge="pending_payments" aria-label="<?= $pending_payments ?> pending verification"<?= $pending_payments > 0 ? '' : ' hidden' ?>>
                    <?= $pending_payments ?>
                </span>
            </a>
            <a href="admin_messages.php">
                <i class="fas fa-envelope" aria-hidden="true"></i><span>Messages</span>
                <span class="badge" data-badge="unread_messages" aria-label="<?= $unread_messages ?> unread"<?= $unread_messages > 0 ? '' : ' hidden' ?>>
                    <?= $unread_messages ?>
                </span>
            </a>
            <a href="admin_users.php">
                <i class="fas fa-users" aria-hidden="true"></i><span>Users</span>
                <span class="badge" data-badge="new_users_count" aria-label="<?= $new_users_count ?> new"<?= $new_users_count > 0 ? '' : ' hidden' ?>>
                    <?= $new_users_count ?>
                </span>
            </a>
            <a href="admin_sales_report.php" >
                <i class="fas fa-chart-pie" aria-hidden="true"></i><span>Sales Report</span>
            </a>
            <a href="admin_pricing.php">
                <i class="fas fa-tags" aria-hidden="true"></i><span>Pricing</span>
            </a>
            <a href="admin_services.php">
                <i class="fas fa-box-open" aria-hidden="true"></i><span>Services</span>
            </a>
            <a href="admin_contact_messages.php" class="active">
                <i class="fas fa-headset" aria-hidden="true"></i><span>Customer Service</span>
                <span class="badge" data-badge="new_contact_count" aria-label="<?= $new_contact_count ?> new"<?= $new_contact_count > 0 ? '' : ' hidden' ?>>
                    <?= $new_contact_count ?>
                </span>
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

        <!-- Only actions not tied to one visible conversation (delete, bad
             CSRF) fall back to this top banner; everything else shows
             inline on the customer's own conversation. -->
        <?php if ($show_top_notice): ?>
            <div class="cm-alert <?= htmlspecialchars($reply_notice_type, ENT_QUOTES, 'UTF-8') ?>">
                <i class="fas fa-<?= $reply_notice_type === 'warning' ? 'triangle-exclamation' : 'circle-check' ?>" aria-hidden="true"></i>
                <span><?= htmlspecialchars($reply_notice, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <?php if ($show_top_error): ?>
            <div class="cm-alert error">
                <i class="fas fa-circle-exclamation" aria-hidden="true"></i>
                <span><?= htmlspecialchars($reply_error, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <?php if (empty($messages)): ?>
            <div class="empty">
                <i class="fas fa-headset" style="font-size:2.5rem"></i>
                <p>No customer service messages yet.</p>
            </div>
        <?php else: ?>
            <div class="cm-layout" id="cmLayout">

                <!-- ── Left: the customer list ─────────────────────────── -->
                <aside class="cm-inbox">
                    <div class="cm-inbox-header">
                        <div class="cm-inbox-title">Customers <span class="cm-inbox-count">(<?= count($messages) ?>)</span></div>
                        <div class="cm-search">
                            <i class="fas fa-search" aria-hidden="true"></i>
                            <input type="text" id="cmSearch" placeholder="Search by name, email or subject…" autocomplete="off">
                        </div>
                    </div>
                    <div class="cm-inbox-list" id="cmInboxList">
                        <?php foreach ($messages as $m): ?>
                            <?php
                                $searchBlob = mb_strtolower(
                                    $m['name'] . ' ' . $m['email'] . ' ' . $m['subject'] . ' ' . $m['message']
                                );
                                $snippet   = mb_strimwidth(trim(preg_replace('/\s+/', ' ', $m['message'])), 0, 70, '…');
                                $isUnread  = ($m['status'] === 'new');
                            ?>
                            <button
                                type="button"
                                class="cm-inbox-item<?= ((int)$m['id'] === $initial_id) ? ' active' : '' ?><?= $isUnread ? ' unread' : '' ?>"
                                data-id="<?= (int)$m['id'] ?>"
                                data-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>"
                                onclick="cmSelectMessage(<?= (int)$m['id'] ?>)"
                            >
                                <div class="cm-inbox-avatar"><?= htmlspecialchars($initials($m['name']), ENT_QUOTES, 'UTF-8') ?></div>
                                <div class="cm-inbox-info">
                                    <div class="cm-inbox-row1">
                                        <span class="cm-inbox-name"><?= htmlspecialchars($m['name'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="cm-inbox-time"><?= date('M j', strtotime($m['created_at'])) ?></span>
                                    </div>
                                    <div class="cm-inbox-subject"><?= htmlspecialchars($m['subject'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="cm-inbox-snippet"><?= htmlspecialchars($snippet, ENT_QUOTES, 'UTF-8') ?></div>
                                </div>
                                <?php if ($isUnread): ?>
                                    <span class="cm-unread-dot" title="New message"></span>
                                <?php endif; ?>
                            </button>
                        <?php endforeach; ?>
                        <div class="cm-inbox-empty" id="cmInboxEmpty" style="display:none;">No customers match your search.</div>
                    </div>
                </aside>

                <!-- ── Right: the selected customer's full conversation ─── -->
                <section class="cm-detail" id="cmDetail">
                    <?php foreach ($messages as $m): ?>
                        <div class="cm-detail-panel<?= ((int)$m['id'] === $initial_id) ? ' active' : '' ?>" id="cm-detail-<?= (int)$m['id'] ?>">
                            <button type="button" class="cm-back-btn" onclick="cmBackToList()">
                                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to customers
                            </button>

                            <div class="cm-card">

                                <?php if ($reply_notice_id !== null && $reply_notice_id === (int)$m['id']): ?>
                                    <div class="cm-alert <?= htmlspecialchars($reply_notice_type, ENT_QUOTES, 'UTF-8') ?>">
                                        <i class="fas fa-<?= $reply_notice_type === 'warning' ? 'triangle-exclamation' : 'circle-check' ?>" aria-hidden="true"></i>
                                        <span><?= htmlspecialchars($reply_notice, ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                <?php endif; ?>

                                <?php if ($reply_error_id !== null && $reply_error_id === (int)$m['id']): ?>
                                    <div class="cm-alert error">
                                        <i class="fas fa-circle-exclamation" aria-hidden="true"></i>
                                        <span><?= htmlspecialchars($reply_error, ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                <?php endif; ?>

                                <div class="cm-top">
                                    <div class="cm-who-row">
                                        <div class="cm-avatar" aria-hidden="true"><?= htmlspecialchars($initials($m['name']), ENT_QUOTES, 'UTF-8') ?></div>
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
                                    <div class="cm-thread">
                                        <?php foreach ($thread as $reply): ?>
                                            <?php $isCustomer = ($reply['sender'] ?? 'admin') === 'customer'; ?>
                                            <div class="cm-bubble <?= $isCustomer ? 'customer' : 'admin' ?>">
                                                <div class="cm-bubble-meta">
                                                    <i class="fas fa-<?= $isCustomer ? 'user' : 'reply' ?>" aria-hidden="true"></i>
                                                    <?php if ($isCustomer): ?>
                                                        <?= htmlspecialchars($m['name'], ENT_QUOTES, 'UTF-8') ?> replied
                                                    <?php else: ?>
                                                        Replied by <?= htmlspecialchars($reply['replied_by'] ?? 'Admin', ENT_QUOTES, 'UTF-8') ?>
                                                    <?php endif; ?>
                                                    · <?= date('M j, Y g:i A', strtotime($reply['created_at'])) ?>
                                                </div>
                                                <?= nl2br(htmlspecialchars($reply['reply_text'], ENT_QUOTES, 'UTF-8')) ?>
                                            </div>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>

                                <!-- Reply form always available — admins can send as many follow-up replies as needed -->
                                <div class="cm-reply-box">
                                    <form class="cm-reply-form" method="POST">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                        <input type="hidden" name="action" value="reply">
                                        <textarea name="reply_text" placeholder="<?= $thread ? 'Write a follow-up reply to ' : 'Write your reply to ' ?><?= htmlspecialchars($m['name'], ENT_QUOTES, 'UTF-8') ?> — this will be emailed to <?= htmlspecialchars($m['email'], ENT_QUOTES, 'UTF-8') ?>" required></textarea>
                                        <button type="submit" class="cm-btn primary">
                                            <i class="fas fa-paper-plane" aria-hidden="true"></i> <?= $thread ? 'Send Follow-up' : 'Send Reply' ?>
                                        </button>
                                    </form>
                                </div>

                                <div class="cm-actions">
                                    <a class="cm-btn" href="mailto:<?= htmlspecialchars($m['email'], ENT_QUOTES, 'UTF-8') ?>?subject=Re: <?= rawurlencode($m['subject']) ?>">
                                        <i class="fas fa-envelope-open-text" aria-hidden="true"></i> Open in Email App Instead
                                    </a>
                                    <?php if ($m['status'] !== 'replied'): ?>
                                        <form method="POST">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                            <input type="hidden" name="action" value="mark_replied">
                                            <button type="submit" class="cm-btn">
                                                <i class="fas fa-check" aria-hidden="true"></i> Mark as Replied
                                            </button>
                                        </form>
                                    <?php endif; ?>
                                    <form method="POST" onsubmit="return confirm('Delete the message from <?= htmlspecialchars(addslashes($m['name']), ENT_QUOTES, 'UTF-8') ?>?');">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
                                        <input type="hidden" name="id" value="<?= (int)$m['id'] ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <button type="submit" class="cm-btn danger">
                                            <i class="fas fa-trash" aria-hidden="true"></i> Delete
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </section>
            </div>
        <?php endif; ?>

    </main>

</div>

<script>
// Same CSRF token the forms use — needed for the mark_read fetch below.
const CM_CSRF = <?= json_encode($_SESSION['admin_csrf']) ?>;

const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});

// ── Inbox list <-> conversation switching ──────────────────────────────
// Every conversation is already rendered in the DOM (so all the PHP-driven
// forms/CSRF tokens/notices work exactly as before); we just show/hide
// which one is visible instead of navigating anywhere.
function cmSelectMessage(id) {
    document.querySelectorAll('.cm-detail-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.cm-inbox-item').forEach(i => i.classList.remove('active'));

    const panel = document.getElementById('cm-detail-' + id);
    const item  = document.querySelector('.cm-inbox-item[data-id="' + id + '"]');
    if (panel) panel.classList.add('active');
    if (item)  item.classList.add('active');

    // Opening an unread conversation: clear its dot right away, flip the
    // status pill, and tell the server so it stays read after a refresh.
    if (item && item.classList.contains('unread')) {
        item.classList.remove('unread');
        item.querySelector('.cm-unread-dot')?.remove();

        const pill = panel?.querySelector('.cm-status');
        if (pill && pill.classList.contains('new')) {
            pill.classList.replace('new', 'read');
            pill.textContent = 'read';
        }

        const fd = new FormData();
        fd.append('action', 'mark_read');
        fd.append('id', id);
        fd.append('csrf_token', CM_CSRF);
        fetch('admin_contact_messages.php', { method: 'POST', body: fd }).catch(() => {});
    }

    document.getElementById('cmLayout')?.classList.add('cm-mobile-detail-open');
    panel?.scrollTo?.(0, 0);
}

function cmBackToList() {
    document.getElementById('cmLayout')?.classList.remove('cm-mobile-detail-open');
}

// ── Live search across name / email / subject / message body ──────────
const cmSearchInput = document.getElementById('cmSearch');
cmSearchInput?.addEventListener('input', function () {
    const q = this.value.trim().toLowerCase();
    const items = document.querySelectorAll('.cm-inbox-item');
    let visibleCount = 0;

    items.forEach(item => {
        const matches = !q || (item.dataset.search || '').includes(q);
        item.style.display = matches ? '' : 'none';
        if (matches) visibleCount++;
    });

    const emptyState = document.getElementById('cmInboxEmpty');
    if (emptyState) emptyState.style.display = visibleCount === 0 ? 'block' : 'none';
});
</script>

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollAdmin();</script>

</body>
</html>