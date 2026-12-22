<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/admin_session.php';

/* ── Security headers ─────────────────────────────────────────────────── */
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("X-XSS-Protection: 1; mode=block");

/* ── Auth guard ───────────────────────────────────────────────────────── */
if (!isset($_SESSION['admin']) || empty($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}

/* ── CSRF token ───────────────────────────────────────────────────────── */
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

/* ── Schema safety net ────────────────────────────────────────────────────
   ARCHIVE FEATURE: users are no longer hard-deleted from an active click —
   they're archived (hidden from the active list, data kept intact) and can
   be restored, or permanently deleted later once they're already archived.
   These columns may not exist yet on older installs, so add them on the
   fly the same way admin_contact_messages.php patches its replies table. */
$hasArchivedCol = $conn->query("SHOW COLUMNS FROM users LIKE 'is_archived'");
if ($hasArchivedCol && $hasArchivedCol->num_rows === 0) {
    $conn->query("ALTER TABLE users ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0");
}
$hasArchivedAtCol = $conn->query("SHOW COLUMNS FROM users LIKE 'archived_at'");
if ($hasArchivedAtCol && $hasArchivedAtCol->num_rows === 0) {
    $conn->query("ALTER TABLE users ADD COLUMN archived_at DATETIME NULL DEFAULT NULL");
}

/* ── Handle archive / restore / permanent delete ──────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['csrf_token'])) {

    $redirectView = ($_POST['view'] ?? 'active') === 'archived' ? 'archived' : 'active';

    if (!hash_equals($_SESSION['admin_csrf'], $_POST['csrf_token'] ?? '')) {
        $_SESSION['msg'] = ['type' => 'error', 'text' => 'Invalid request token.'];
        header("Location: admin_users.php?view=" . $redirectView);
        exit();
    }

    if (isset($_POST['archive_id'])) {
        $id = (int) $_POST['archive_id'];
        /* Double safety: never touch admins */
        $stmt = $conn->prepare("UPDATE users SET is_archived=1, archived_at=NOW() WHERE id=? AND is_admin=0");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $_SESSION['msg'] = ['type' => 'success', 'text' => 'User #' . $id . ' archived. Their data is kept — you can restore them anytime.'];

    } elseif (isset($_POST['restore_id'])) {
        $id = (int) $_POST['restore_id'];
        $stmt = $conn->prepare("UPDATE users SET is_archived=0, archived_at=NULL WHERE id=? AND is_admin=0");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $_SESSION['msg'] = ['type' => 'success', 'text' => 'User #' . $id . ' restored to active users.'];
        $redirectView = 'active';

    } elseif (isset($_POST['delete_id'])) {
        $id = (int) $_POST['delete_id'];
        /* Extra safety: permanent delete only allowed once a user is
           already archived, so this can never be a one-click accident
           from the active list. Never with bookings: those would vanish
           from the admin pages while still holding their dates. */
        $stmt = $conn->prepare("DELETE FROM users WHERE id=? AND is_admin=0 AND is_archived=1
            AND NOT EXISTS (SELECT 1 FROM bookings WHERE bookings.user_id = users.id)");
        $stmt->bind_param("i", $id);
        $stmt->execute();
        $_SESSION['msg'] = $stmt->affected_rows > 0
            ? ['type' => 'success', 'text' => 'User #' . $id . ' permanently deleted.']
            : ['type' => 'error',   'text' => 'Only archived users without any bookings can be permanently deleted.'];
    }

    /* Rotate token */
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));

    header("Location: admin_users.php?view=" . $redirectView);
    exit();
}

/* ── Which list are we looking at? ────────────────────────────────────── */
$view         = (($_GET['view'] ?? 'active') === 'archived') ? 'archived' : 'active';
$archivedFlag = $view === 'archived' ? 1 : 0;

$activeCount   = (int) ($conn->query("SELECT COUNT(*) c FROM users WHERE is_admin=0 AND is_archived=0")->fetch_assoc()['c'] ?? 0);
$archivedCount = (int) ($conn->query("SELECT COUNT(*) c FROM users WHERE is_admin=0 AND is_archived=1")->fetch_assoc()['c'] ?? 0);

/* ── Fetch non-admin users for the current view ───────────────────────── */
$stmt = $conn->prepare("
    SELECT u.*,
           COUNT(b.id)  AS total_bookings,
           MAX(b.created_at) AS last_booking
    FROM   users u
    LEFT JOIN bookings b ON b.user_id = u.id
    WHERE  u.is_admin = 0 AND u.is_archived = ?
    GROUP  BY u.id
    ORDER  BY u.id DESC
");
$stmt->bind_param("i", $archivedFlag);
$stmt->execute();
$users = $stmt->get_result();

/* ── Sidebar notification badges ($pending_bookings, $unread_messages,
   $new_contact_count) ─────────────────────────────────────────────────── */
include __DIR__ . "/notify_counts.php";

/* Opening this page counts as "seen" — the Users badge clears here the
   same way an unread conversation clears the moment it's opened. The
   count above still reflects whatever was new BEFORE this visit (so the
   page itself can still highlight who's new), but every other page's
   sidebar badge — and this one's own, next load — will read 0 until
   someone new registers. */
$_SESSION['admin_users_seen_at'] = date('Y-m-d H:i:s');
$new_users_count = 0; // cleared for this page's own sidebar render too

$admin_name = htmlspecialchars($_SESSION['admin']['full_name'], ENT_QUOTES, 'UTF-8');
$csrf       = htmlspecialchars($_SESSION['admin_csrf'], ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Users — Rewind Admin</title>
    <link rel="stylesheet" href="admin_dashboardv4.css?v=<?= @filemtime(__DIR__ . '/admin_dashboardv4.css') ?>">
    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .um-tabs { display: flex; gap: 10px; margin-bottom: 20px; flex-wrap: wrap; }
        .um-tab {
            padding: 8px 18px; border-radius: 30px;
            background: #ffffff; border: 1px solid #e4e4e7;
            color: #6b6b73; cursor: pointer; font-size: .85rem; font-weight: 600;
            text-decoration: none; display: inline-flex; align-items: center; gap: 7px;
            transition: .15s;
        }
        .um-tab:hover { background: #fafafa; border-color: #cfcfd4; }
        .um-tab.active { background: #1a1a1a; border-color: #1a1a1a; color: #ffffff; }

        .um-archived-badge {
            display: inline-flex; align-items: center; gap: 6px;
            font-size: .74rem; font-weight: 700; text-transform: uppercase;
            letter-spacing: .02em; color: #b45309; background: #fef3e2;
            border: 1px solid #f5dcac; border-radius: 999px;
            padding: 3px 10px; margin-bottom: 2px;
        }
        .um-archived-note { font-size: .78rem; color: #6b6b73; margin-top: 2px; }

        .actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .actions form { flex: 1; display: flex; }
        .actions .btn { width: 100%; }
        .btn.archive {
            background: #fef3e2; color: #b45309; border: 1px solid #f5dcac;
        }
        .btn.archive:hover { background: #fce9cc; }
        .btn.restore {
            background: #e9f8f0; color: #0f9d5c; border: 1px solid #bfe9d3;
        }
        .btn.restore:hover { background: #dcf3e6; }
    </style>
</head>
<body>

<div class="admin-layout">

    <!-- ═══ SIDEBAR ══════════════════════════════════════════════════════ -->
    <script src="nav-hover.js?v=<?= @filemtime(__DIR__ . '/nav-hover.js') ?>"></script>
    <aside class="sidebar" id="sidebar" aria-label="Admin navigation">
        <div class="brand">
            <img src="385319258_714193217393851_8500146797645932462_n (1).jpg"
                 alt="Rewind Studio logo">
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
            <a href="admin_users.php" class="active">
                <i class="fas fa-users" aria-hidden="true"></i><span>Users</span>
                <span class="badge" data-badge="new_users_count" aria-label="<?= $new_users_count ?> new"<?= $new_users_count > 0 ? '' : ' hidden' ?>>
                    <?= $new_users_count ?>
                </span>
            </a>
            <a href="admin_sales_report.php">
                <i class="fas fa-chart-pie" aria-hidden="true"></i><span>Sales Report</span>
            </a>
            <a href="admin_pricing.php">
                <i class="fas fa-tags" aria-hidden="true"></i><span>Pricing</span>
            </a>
            <a href="admin_services.php">
                <i class="fas fa-box-open" aria-hidden="true"></i><span>Services</span>
            </a>
            <a href="admin_contact_messages.php">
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

        <!-- Topbar -->
        <div class="topbar">
            <div class="topbar-left">
                <button class="sidebar-toggle" id="sidebarToggle"
                        aria-label="Toggle navigation" aria-expanded="false">
                    <i class="fas fa-bars" aria-hidden="true"></i>
                </button>
                <div>
                    <p class="topbar-eyebrow">Manage</p>
                    <h1 class="topbar-title">Users</h1>
                </div>
            </div>
            <div class="admin-chip">
                <div class="admin-avatar" aria-hidden="true">
                    <?= strtoupper(substr($_SESSION['admin']['full_name'], 0, 1)) ?>
                </div>
                <span><?= $admin_name ?></span>
            </div>
        </div>

        <!-- Flash message -->
        <?php if (isset($_SESSION['msg'])): ?>
            <?php $msg = $_SESSION['msg']; unset($_SESSION['msg']); ?>
            <div class="alert alert-<?= htmlspecialchars($msg['type'], ENT_QUOTES, 'UTF-8') ?>"
                 role="alert" aria-live="polite">
                <i class="fas <?= $msg['type'] === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"
                   aria-hidden="true"></i>
                <?= htmlspecialchars($msg['text'], ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <!-- Active / Archived tabs -->
        <div class="um-tabs">
            <a href="admin_users.php?view=active" class="um-tab <?= $view === 'active' ? 'active' : '' ?>">
                <i class="fas fa-user-check" aria-hidden="true"></i> Active (<?= $activeCount ?>)
            </a>
            <a href="admin_users.php?view=archived" class="um-tab <?= $view === 'archived' ? 'active' : '' ?>">
                <i class="fas fa-box-archive" aria-hidden="true"></i> Archived (<?= $archivedCount ?>)
            </a>
        </div>

        <!-- ── User cards ──────────────────────────────────────────────── -->
        <?php if ($users && $users->num_rows > 0): ?>

            <div class="bookings-summary">
                <span><?= $users->num_rows ?> <?= $view === 'archived' ? 'archived' : 'registered' ?> user<?= $users->num_rows !== 1 ? 's' : '' ?></span>
            </div>

            <div class="booking-grid">

            <?php while ($user = $users->fetch_assoc()):
                $uid = (int) $user['id'];
            ?>

                <article class="booking-card glass user-card"
                         aria-label="User <?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?>">

                    <!-- Card header -->
                    <div class="booking-header">
                        <div class="booking-id">
                            <span class="booking-id-label">User</span>
                            <span class="booking-id-num">#<?= $uid ?></span>
                        </div>
                        <div class="user-avatar-sm" aria-hidden="true">
                            <?= strtoupper(substr($user['full_name'], 0, 1)) ?>
                        </div>
                    </div>

                    <hr class="card-divider">

                    <?php if ($view === 'archived'): ?>
                        <span class="um-archived-badge">
                            <i class="fas fa-box-archive" aria-hidden="true"></i> Archived
                        </span>
                        <?php if (!empty($user['archived_at'])): ?>
                            <div class="um-archived-note">
                                Archived <?= htmlspecialchars(date('M j, Y', strtotime($user['archived_at'])), ENT_QUOTES, 'UTF-8') ?>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>

                    <!-- User info -->
                    <div class="booking-info">
                        <div class="info-row">
                            <i class="fas fa-user" aria-hidden="true"></i>
                            <span><?= htmlspecialchars($user['full_name'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="info-row">
                            <i class="fas fa-envelope" aria-hidden="true"></i>
                            <span><?= htmlspecialchars($user['email'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <div class="info-row">
                            <i class="fas fa-calendar-plus" aria-hidden="true"></i>
                            <span>Joined <?= htmlspecialchars(
                                date('M j, Y', strtotime($user['created_at'] ?? 'now')),
                                ENT_QUOTES, 'UTF-8'
                            ) ?></span>
                        </div>
                    </div>

                    <!-- Booking stats strip -->
                    <div class="pricing-strip">
                        <div class="price-item">
                            <span class="price-label">Bookings</span>
                            <strong class="price-value">
                                <?= (int) $user['total_bookings'] ?>
                            </strong>
                        </div>
                        <div class="price-divider"></div>
                        <div class="price-item">
                            <span class="price-label">Last booking</span>
                            <strong class="price-value" style="font-size:.78rem;">
                                <?= $user['last_booking']
                                    ? htmlspecialchars(date('M j, Y', strtotime($user['last_booking'])), ENT_QUOTES, 'UTF-8')
                                    : '—' ?>
                            </strong>
                        </div>
                    </div>

                    <!-- Actions -->
                    <?php if ($view === 'active'): ?>
                        <div class="actions">
                            <form method="POST"
                                  onsubmit="return confirm('Archive <?= htmlspecialchars(addslashes($user['full_name']), ENT_QUOTES, 'UTF-8') ?>?\n\nThey\'ll be moved out of the active list. Their data is kept and you can restore them anytime.')">
                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                <input type="hidden" name="archive_id" value="<?= $uid ?>">
                                <input type="hidden" name="view" value="active">
                                <button type="submit" class="btn archive">
                                    <i class="fas fa-box-archive" aria-hidden="true"></i>
                                    Archive User
                                </button>
                            </form>
                        </div>
                    <?php else: ?>
                        <div class="actions">
                            <form method="POST">
                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                <input type="hidden" name="restore_id" value="<?= $uid ?>">
                                <input type="hidden" name="view" value="archived">
                                <button type="submit" class="btn restore">
                                    <i class="fas fa-rotate-left" aria-hidden="true"></i>
                                    Restore
                                </button>
                            </form>
                            <?php if ($user['total_bookings'] > 0): ?>
                            <span class="price-label">Has bookings, so the account is kept in the archive.</span>
                            <?php else: ?>
                            <form method="POST"
                                  onsubmit="return confirm('Permanently delete <?= htmlspecialchars(addslashes($user['full_name']), ENT_QUOTES, 'UTF-8') ?>?\n\nAll their data will be removed. This cannot be undone.')">
                                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                                <input type="hidden" name="delete_id" value="<?= $uid ?>">
                                <input type="hidden" name="view" value="archived">
                                <button type="submit" class="btn reject">
                                    <i class="fas fa-trash-can" aria-hidden="true"></i>
                                    Delete Permanently
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                </article>

            <?php endwhile; ?>

            </div>

        <?php else: ?>
            <div class="empty">
                <i class="fas fa-users-slash" style="font-size:2.5rem;margin-bottom:14px;opacity:.3"></i>
                <p><?= $view === 'archived' ? 'No archived users.' : 'No registered users found.' ?></p>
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
<script>
/* Badges only, no auto-reload: this page already clears
   admin_users_seen_at on every load (see top of file), so an unrelated
   reload here (e.g. triggered by a new booking elsewhere) would silently
   mark any users who registered in the meantime as "seen" before the
   admin ever looked at them. Passing an empty field list keeps the
   sidebar badges (Bookings/Payments/Messages/Customer Service) live
   without ever reloading this page. */
startRealtimePoll([]);
</script>

</body>
</html>