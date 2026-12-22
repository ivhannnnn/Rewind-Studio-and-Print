<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/admin_session.php';
require_once __DIR__ . '/downpayment_helpers.php';
require_once __DIR__ . '/reschedule_helpers.php';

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

/* Cancel Approved bookings that missed the 7-day down-payment deadline */
expire_overdue_downpayments($conn);

/* ── Handle POST action ───────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    /* CSRF check */
    if (!hash_equals($_SESSION['admin_csrf'], $_POST['csrf_token'] ?? '')) {
        $_SESSION['msg'] = ['type' => 'error', 'text' => 'Invalid request token.'];
        header("Location: admin_bookings.php");
        exit();
    }

    $id     = (int) ($_POST['id'] ?? 0);
    $action = $_POST['action'] ?? '';

    /* Reschedule: move the booking to a new date/time (needs a reason). */
    if ($action === 'reschedule' && $id > 0) {
        $result = reschedule_booking(
            $conn,
            $id,
            trim($_POST['new_date'] ?? ''),
            trim($_POST['new_time'] ?? ''),
            (string) ($_POST['reason'] ?? ''),
            (string) ($_SESSION['admin']['full_name'] ?? 'Admin')
        );
        $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
        $_SESSION['msg'] = ['type' => $result['ok'] ? 'success' : 'error', 'text' => $result['msg']];
        header("Location: admin_bookings.php");
        exit();
    }

    /* Whitelist actions — "confirm" added since it was missing from the original switch,
       "cancel" added for cancelling approved / confirmed bookings */
    $allowed = ['approve', 'reject', 'confirm', 'finish', 'cancel'];
    if ($id <= 0 || !in_array($action, $allowed, true)) {
        $_SESSION['msg'] = ['type' => 'error', 'text' => 'Invalid action.'];
        header("Location: admin_bookings.php");
        exit();
    }

    /* Each action only works on the status its button is shown for. A page left
       open must not bring back a booking that was cancelled in the meantime,
       because its date may belong to someone else by now.
       Cancel only works on Approved / Confirmed bookings. The down payment
       is NON-REFUNDABLE: payment_status is left untouched, so a verified
       down payment stays recorded in the Sales Report. */
    $map = [
        'approve' => "UPDATE bookings SET status='Approved', approved_at=NOW() WHERE id=? AND status='Pending'",
        'reject'  => "UPDATE bookings SET status='Rejected'                    WHERE id=? AND status='Pending'",
        'confirm' => "UPDATE bookings SET status='Confirmed'                   WHERE id=? AND status='Approved'",
        'finish'  => "UPDATE bookings SET status='Completed', completed_at=NOW() WHERE id=? AND status='Confirmed'",
        'cancel'  => "UPDATE bookings SET status='Cancelled' WHERE id=? AND status IN ('Approved','Confirmed')",
    ];

    $labels = [
        'approve' => 'Approved',
        'reject'  => 'Rejected',
        'confirm' => 'Confirmed',
        'finish'  => 'Completed',
        'cancel'  => 'Cancelled',
    ];

    $stmt = $conn->prepare($map[$action]);
    $stmt->bind_param("i", $id);
    $stmt->execute();

    /* Rotate token after every action */
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));

    if ($stmt->affected_rows === 0) {
        $_SESSION['msg'] = ['type' => 'error',
            'text' => 'Booking #' . $id . ' was not changed, because its status changed after you opened the page. Please check it again below.'];
    } else {
        $_SESSION['msg'] = ['type' => 'success',
            'text' => 'Booking #' . $id . ' updated to ' . $labels[$action] . '.'];
    }

    header("Location: admin_bookings.php");
    exit();
}

/* ── Fetch all bookings ───────────────────────────────────────────────────
   Ordered so the ones that actually need admin attention (Pending, then
   Approved awaiting payment/confirmation) surface first, rather than
   purely by recency — mirrors the same sort priority used on the
   Payments page. ─────────────────────────────────────────────────────── */
$bookingsResult = $conn->query("
    SELECT b.*, u.full_name, u.email, " . downpayment_seconds_left_sql('b') . "
    FROM   bookings b
    JOIN   users    u ON b.user_id = u.id
    ORDER  BY
        CASE b.status
            WHEN 'Pending'   THEN 1
            WHEN 'Approved'  THEN 2
            WHEN 'Confirmed' THEN 3
            WHEN 'Completed' THEN 4
            WHEN 'Rejected'  THEN 5
            WHEN 'Cancelled' THEN 6
            ELSE 7
        END,
        b.created_at DESC
");

// Pulled into a plain array (rather than left as a mysqli result) because
// this page now needs to walk the booking set twice — once to build the
// left-hand list, once to build the right-hand detail panels.
$bookings = [];
while ($row = $bookingsResult->fetch_assoc()) {
    $bookings[] = $row;
}

// Most recent reschedule per booking (shown on the booking detail).
$latestReschedules = latest_reschedules($conn);

// The query already puts the most actionable status first, so the first
// row is what opens by default.
$initial_id = !empty($bookings) ? (int) $bookings[0]['id'] : null;

/* ── Sidebar notification badges ($pending_bookings, $unread_messages,
   $new_contact_count) ─────────────────────────────────────────────────── */
include __DIR__ . "/notify_counts.php";

$admin_name = htmlspecialchars($_SESSION['admin']['full_name'], ENT_QUOTES, 'UTF-8');

/* Helper: emit CSRF hidden + id + action in one line */
function csrf_fields(int $id, string $action): string {
    $token = htmlspecialchars($_SESSION['admin_csrf'], ENT_QUOTES, 'UTF-8');
    return '<input type="hidden" name="csrf_token" value="' . $token . '">'
         . '<input type="hidden" name="id"         value="' . $id    . '">'
         . '<input type="hidden" name="action"     value="' . $action . '">';
}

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
    <title>Bookings — Rewind Admin</title>
    <link rel="stylesheet" href="admin_dashboardv4.css?v=<?= @filemtime(__DIR__ . '/admin_dashboardv4.css') ?>">
    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --bk-accent:      #1a1a1a;
            --bk-border:      #e4e4e7;
            --bk-border-soft: #ececef;
            --bk-muted:       #6b6b73;
            --bk-bg-subtle:   #fafafa;
            --bk-success:     #0f9d5c;
            --bk-success-bg:  #e9f8f0;
            --bk-warning:     #b45309;
            --bk-warning-bg:  #fef3e2;
            --bk-danger:      #d63847;
            --bk-danger-bg:   #fdecee;
            --bk-info:        #2563eb;
            --bk-info-bg:     #edf3ff;
        }

        .topbar-right { display: flex; align-items: center; gap: 14px; }

        /* ── Two-pane layout: a fast-scanning list on the left, full
           booking detail on the right. Only one booking's detail is
           visible at a time, so nothing needs scrolling past. ─────────── */
        .bk-layout {
            display: flex;
            gap: 20px;
            align-items: stretch;
            height: calc(100vh - 150px);
            min-height: 480px;
        }

        .bk-list-pane {
              width: 340px;

    display: flex;
    flex-direction: column;
    background: rgba(255, 255, 255, 0.35);
    backdrop-filter: blur(20px);
    -webkit-backdrop-filter: blur(20px);
    border: 1px solid rgba(255, 255, 255, 0.6);
    border-radius: 14px;
    overflow: hidden;
    box-shadow: 0 8px 32px rgba(0,0,0,0.08);
        }
        .bk-list-header { padding: 16px 16px 12px; border-bottom: 1px solid var(--bk-border-soft); flex-shrink: 0; }
        .bk-list-title { font-weight: 700; font-size: 1rem; margin-bottom: 12px; }
        .bk-list-count { font-weight: 500; color: var(--bk-muted); }

        .bk-search { position: relative; display: flex; align-items: center; margin-bottom: 10px; }
        .bk-search i { position: absolute; left: 11px; color: var(--bk-muted); font-size: .8rem; }
        .bk-search input {
            width: 100%; padding: 8px 10px 8px 30px;
            border: 1px solid var(--bk-border); border-radius: 8px;
            font-size: .85rem; font-family: inherit;
        }
        .bk-search input:focus { outline: none; border-color: var(--bk-accent); }

        .bk-filter-tabs { display: flex; gap: 6px; flex-wrap: wrap; }
        .bk-tab-btn {
            padding: 6px 12px; border-radius: 20px;
            background: #ffffff; border: 1px solid var(--bk-border);
            color: var(--bk-muted); cursor: pointer; font-size: .76rem;
            font-weight: 600; font-family: inherit; transition: .15s;
            white-space: nowrap;
        }
        .bk-tab-btn.active { background: var(--bk-accent); border-color: var(--bk-accent); color: #fff; }
        .bk-tab-btn:hover:not(.active) { background: var(--bk-bg-subtle); border-color: #cfcfd4; }

        .bk-list {
            overflow-y: auto; flex: 1;
            display: flex; flex-direction: column; gap: 9px;
            padding: 12px;
        }
        .bk-row {
            width: 100%;
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 13px 14px;
            border: 1px solid var(--bk-border-soft);
            border-radius: 12px;
            background: #ffffff;
            cursor: pointer;
            text-align: left;
            font-family: inherit;
            position: relative;
            transition: background .12s ease, border-color .12s ease, box-shadow .12s ease;
        }
        .bk-row:hover { background: var(--bk-bg-subtle); border-color: #d8d8dc; }
        .bk-row.active {
            background: #f1f5ff;
            border-color: var(--bk-accent);
            box-shadow: inset 3px 0 0 0 var(--bk-accent);
        }
        .bk-row-avatar {
            width: 36px; height: 36px; border-radius: 50%; flex-shrink: 0;
            background: var(--bk-bg-subtle); border: 1px solid var(--bk-border);
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: .74rem; color: var(--bk-accent);
            position: relative;
        }
        /* Needs-attention dot — only on bookings still waiting on admin
           review (status = Pending), same visual language as the unread
           dots on Messages / Customer Service. */
        .bk-row-dot {
            position: absolute; top: -2px; right: -2px;
            width: 11px; height: 11px; border-radius: 50%;
            background: var(--bk-info);
            border: 2px solid #fff;
            box-shadow: 0 0 0 2px rgba(37,99,235,.18);
        }
        .bk-row-info { min-width: 0; flex: 1; }
        .bk-row-line1 { display: flex; justify-content: space-between; gap: 8px; align-items: baseline; }
        .bk-row-name { font-weight: 700; font-size: .87rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .bk-row-num { font-size: .72rem; color: var(--bk-muted); flex-shrink: 0; }
        .bk-row-service {
            font-size: .8rem; color: #333338; margin-top: 2px;
            overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        }
        .bk-row-date { font-size: .76rem; color: var(--bk-muted); margin-top: 1px; }
        .bk-row-badges { display: flex; align-items: center; gap: 6px; margin-top: 6px; flex-wrap: wrap; }
        .bk-row-badge {
            font-size: .64rem; font-weight: 700; text-transform: uppercase;
            letter-spacing: .02em; padding: 2px 8px; border-radius: 999px;
        }
        .bk-row-badge.pending    { background: var(--bk-info-bg);    color: var(--bk-info); }
        .bk-row-badge.approved   { background: var(--bk-warning-bg); color: var(--bk-warning); }
        .bk-row-badge.confirmed  { background: #ece8ff; color: #5b3fd6; }
        .bk-row-badge.completed  { background: var(--bk-success-bg); color: var(--bk-success); }
        .bk-row-badge.rejected   { background: var(--bk-danger-bg);  color: var(--bk-danger); }
        .bk-row-badge.cancelled  { background: #f1f1f3;              color: var(--bk-muted); }
        .bk-row-badge.pay {
            background: #f1f1f3; color: var(--bk-muted);
        }
        .bk-row-badge.pay.paid { background: var(--bk-success-bg); color: var(--bk-success); }
        .bk-row-badge.pay.pending-verification { background: var(--bk-warning-bg); color: var(--bk-warning); }
        .bk-list-empty { text-align: center; padding: 40px 16px; color: var(--bk-muted); font-size: .85rem; }

        /* Cancelled status pill in the detail card */
        .status.cancelled { background: #f1f1f3; color: var(--bk-muted); }

        /* ── Detail pane ──────────────────────────────────────────────── */
        .bk-detail { flex: 1; min-width: 0; overflow-y: auto; }
        .bk-detail-panel { display: none; }
        .bk-detail-panel.active { display: block; }
        .bk-back-btn {
            display: none;
            align-items: center; gap: 7px;
            background: none; border: none; cursor: pointer;
            font-size: .85rem; font-weight: 600; color: var(--bk-accent);
            padding: 4px 0 14px; font-family: inherit;
        }

        .booking-card.glass {
            background: #ffffff;
            border: 1px solid var(--bk-border);
            border-radius: 14px;
            padding: 22px;
            box-shadow: 0 1px 2px rgba(16,16,20,0.04);
        }

        .empty { text-align: center; padding: 70px 20px; color: var(--bk-muted); }
        .empty i { display: block; margin-bottom: 14px; opacity: .3; }

        /* ── Enhanced detail panel (scoped to .bk-detail only — list pane,
           sidebar and every other admin page are untouched) ─────────────── */
        .bk-detail { padding: 2px 2px 2px 4px; }

        .bk-detail .booking-card.glass {
            background: var(--glass-bg-strong);
            backdrop-filter: var(--glass-blur);
            -webkit-backdrop-filter: var(--glass-blur);
            border-radius: 18px;
            border: 1px solid var(--glass-border);
            box-shadow: var(--shadow-md);
            padding: 28px 28px 24px;
        }

        .bk-detail .booking-header { margin-bottom: 18px; }
        .bk-detail .booking-id-label { color: var(--bk-muted); letter-spacing: .12em; }
        .bk-detail .booking-id-num { font-size: 1.3rem; }

        .bk-detail .status {
            padding: 5px 14px;
            border-radius: 999px;
            font-weight: 700;
            border: none;
        }
        .bk-detail .status.pending   { background: var(--bk-info-bg);    color: var(--bk-info); }
        .bk-detail .status.approved  { background: var(--bk-warning-bg); color: var(--bk-warning); }
        .bk-detail .status.confirmed { background: #ece8ff; color: #5b3fd6; }
        .bk-detail .status.completed { background: var(--bk-success-bg); color: var(--bk-success); }
        .bk-detail .status.rejected  { background: var(--bk-danger-bg);  color: var(--bk-danger); }
        .bk-detail .status.cancelled { background: #f1f1f3; color: var(--bk-muted); }

        .bk-detail .card-divider { border-top: 1px solid var(--bk-border-soft); margin-bottom: 18px; }

        .bk-detail .booking-info { gap: 9px; margin-bottom: 20px; }
        .bk-detail .info-row {
            font-size: .88rem; color: #26262a; gap: 11px;
            border: 1px solid var(--glass-border);
            border-radius: 10px;
            padding: 10px 12px;
            background: rgba(255,255,255,0.35);
        }
        .bk-detail .info-row i {
            width: 28px; height: 28px; border-radius: 8px;
            background: var(--bk-bg-subtle); border: 1px solid var(--bk-border-soft);
            display: inline-flex; align-items: center; justify-content: center;
            color: var(--bk-accent); font-size: .74rem; opacity: 1; flex-shrink: 0;
        }

        .bk-detail .pricing-strip {
            background: linear-gradient(135deg, #fafafa, #f3f3f5);
            border: 1px solid var(--bk-border-soft);
            border-radius: 12px;
            padding: 16px 18px;
            margin-bottom: 16px;
        }
        .bk-detail .price-label       { color: var(--bk-muted); font-weight: 700; }
        .bk-detail .price-value       { font-size: 1rem; }
        .bk-detail .price-value--gold { color: #b45309; }
        .bk-detail .price-divider     { background: var(--bk-border); }
        .bk-detail .payment-status.unpaid                { color: var(--bk-muted); }
        .bk-detail .payment-status.paid                  { color: var(--bk-success); }
        .bk-detail .payment-status.pending-verification  { color: var(--bk-warning); }

        .bk-detail .booking-meta { color: var(--bk-muted); margin-bottom: 18px; }

        .bk-detail .actions {
            border-top: 1px solid var(--bk-border-soft);
            padding-top: 16px;
            margin-top: 4px;
            gap: 10px;
            align-items: stretch;
        }
        /* Every action — whether a bare <a>/<button> or one wrapped in its
           own <form> for the POST actions — grows/shrinks equally so the
           row reads as a tidy set of same-size buttons instead of each
           one being exactly as wide as its own label. */
        .bk-detail .actions > a.btn,
        .bk-detail .actions > button.btn,
        .bk-detail .actions > form {
            flex: 1 1 130px;
        }
        .bk-detail .actions > form { display: flex; }

        .bk-detail .btn {
            border-radius: 10px;
            padding: 10px 18px;
            font-size: .82rem;
            border: 1px solid var(--bk-border);
            box-shadow: none;
            width: 100%;
        }
        .bk-detail .btn:hover { transform: translateY(-1px); box-shadow: 0 6px 16px rgba(16,16,20,0.1); }

        .bk-detail .btn.approve { background: var(--bk-success); border-color: var(--bk-success); color: #fff; }
        .bk-detail .btn.reject  { background: #fff; border-color: var(--bk-danger);  color: var(--bk-danger); }
        .bk-detail .btn.verify  { background: var(--bk-info);    border-color: var(--bk-info);    color: #fff; }
        .bk-detail .btn.finish  { background: var(--bk-accent);  border-color: var(--bk-accent);  color: #fff; }
        .bk-detail .btn.message { background: #fff; border-color: var(--bk-border); color: var(--bk-accent); }
        .bk-detail .btn.print   { background: #fff; border-color: var(--bk-border); color: var(--bk-accent); }
        .bk-detail .btn.resched {
            background: #fff; border-color: var(--bk-border); color: var(--bk-accent);
        }
        .bk-detail .btn.resched i { color: var(--bk-warning); }

        .bk-detail .waiting-payment {
            background: var(--bk-warning-bg);
            border: 1px solid #f4dcb0;
            color: var(--bk-warning);
            border-radius: 10px;
        }

        /* ── Narrow screens: stack list/detail, one visible at a time ────── */
        @media (max-width: 960px) {
            .bk-layout { height: auto; min-height: 0; flex-direction: column; }
            .bk-list-pane { width: 100%; }
            .bk-list { max-height: 60vh; }
            .bk-detail { display: none; }
            .bk-back-btn { display: inline-flex; }
            .bk-layout.bk-mobile-detail-open .bk-list-pane { display: none; }
            .bk-layout.bk-mobile-detail-open .bk-detail { display: block; }
        }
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
            <a href="admin_bookings.php" class="active">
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
                    <h1 class="topbar-title">Bookings</h1>
                </div>
            </div>
            <div class="topbar-right">
                <a href="print_bookings.php" target="_blank" rel="noopener"
                   class="btn"
                   style="background: #ffffff;color: #000000;text-decoration:none;display:inline-flex;align-items:center;gap:8px;padding:9px 16px;border-radius:8px;">
                    <i class="fas fa-print" aria-hidden="true"></i> Print Bookings
                </a>
                <div class="admin-chip">
                    <div class="admin-avatar" aria-hidden="true">
                        <?= strtoupper(substr($_SESSION['admin']['full_name'], 0, 1)) ?>
                    </div>
                    <span><?= $admin_name ?></span>
                </div>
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

        <?php if (empty($bookings)): ?>
            <div class="empty">
                <i class="fas fa-calendar-xmark" style="font-size:2.5rem"></i>
                <p>No bookings found.</p>
            </div>
        <?php else: ?>
            <div class="bk-layout" id="bkLayout">

                <!-- ── Left: scannable list of bookings ────────────────── -->
                <aside class="bk-list-pane">
                    <div class="bk-list-header">
                        <div class="bk-list-title">Bookings <span class="bk-list-count">(<?= count($bookings) ?>)</span></div>
                        <div class="bk-search">
                            <i class="fas fa-search" aria-hidden="true"></i>
                            <input type="text" id="bkSearch" placeholder="Search name, email, or service…" autocomplete="off">
                        </div>
                        <div class="bk-filter-tabs">
                            <button class="bk-tab-btn active" data-status="all" onclick="bkFilter('all', this)">All</button>
                            <button class="bk-tab-btn" data-status="pending" onclick="bkFilter('pending', this)">Pending</button>
                            <button class="bk-tab-btn" data-status="approved" onclick="bkFilter('approved', this)">Approved</button>
                            <button class="bk-tab-btn" data-status="confirmed" onclick="bkFilter('confirmed', this)">Confirmed</button>
                            <button class="bk-tab-btn" data-status="completed" onclick="bkFilter('completed', this)">Completed</button>
                            <button class="bk-tab-btn" data-status="rejected" onclick="bkFilter('rejected', this)">Rejected</button>
                            <button class="bk-tab-btn" data-status="cancelled" onclick="bkFilter('cancelled', this)">Cancelled</button>
                        </div>
                    </div>
                    <div class="bk-list" id="bkList">
                        <?php foreach ($bookings as $row):
                            $rid      = (int) $row['id'];
                            $status   = strtolower($row['status']);
                            $pstatus  = strtolower($row['payment_status'] ?? '');
                            $pclass   = str_replace(' ', '-', $pstatus);
                            $searchBlob = mb_strtolower(
                                $row['full_name'] . ' ' . $row['email'] . ' ' . $row['service_name']
                            );
                        ?>
                            <button
                                type="button"
                                class="bk-row<?= ($rid === $initial_id) ? ' active' : '' ?>"
                                data-id="<?= $rid ?>"
                                data-status="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>"
                                data-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>"
                                onclick="bkSelectBooking(<?= $rid ?>)"
                            >
                                <div class="bk-row-avatar">
                                    <?= htmlspecialchars($initials($row['full_name']), ENT_QUOTES, 'UTF-8') ?>
                                    <?php if ($status === 'pending'): ?>
                                        <span class="bk-row-dot" title="Needs review"></span>
                                    <?php endif; ?>
                                </div>
                                <div class="bk-row-info">
                                    <div class="bk-row-line1">
                                        <span class="bk-row-name"><?= htmlspecialchars($row['full_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="bk-row-num">#<?= $rid ?></span>
                                    </div>
                                    <div class="bk-row-service"><?= htmlspecialchars($row['service_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="bk-row-date">
                                        <i class="fas fa-calendar-day" aria-hidden="true"></i>
                                        <?= htmlspecialchars(date('M j, Y', strtotime($row['event_date'])), ENT_QUOTES, 'UTF-8') ?>
                                    </div>
                                    <div class="bk-row-badges">
                                        <span class="bk-row-badge <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>">
                                            <?= htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <?php if (in_array($status, ['approved', 'cancelled'], true) && $pstatus !== ''): ?>
                                            <span class="bk-row-badge pay <?= htmlspecialchars($pclass, ENT_QUOTES, 'UTF-8') ?>">
                                                <?= htmlspecialchars($row['payment_status'], ENT_QUOTES, 'UTF-8') ?>
                                            </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </button>
                        <?php endforeach; ?>
                        <div class="bk-list-empty" id="bkListEmpty" style="display:none;">No bookings match your filters.</div>
                    </div>
                </aside>

                <!-- ── Right: full detail for the selected booking ─────── -->
                <section class="bk-detail" id="bkDetail">
                    <?php foreach ($bookings as $row):
                        $id        = (int) $row['id'];
                        $status    = strtolower($row['status']);
                        $pstatus   = strtolower($row['payment_status'] ?? '');
                        $is_full_pay = (($row['payment_plan'] ?? 'down_payment') === 'full');

                        // Confirmation text for the Cancel button — warns the admin
                        // when a verified payment is involved (non-refundable).
                        $cancel_msg = ($pstatus === 'paid')
                            ? 'Cancel booking #' . $id . '? The ' . ($is_full_pay ? 'full payment' : 'down payment') . ' is NON-REFUNDABLE and will stay recorded in the Sales Report.'
                            : 'Cancel booking #' . $id . '?';
                    ?>
                        <div class="bk-detail-panel<?= ($id === $initial_id) ? ' active' : '' ?>" id="bk-detail-<?= $id ?>">
                            <button type="button" class="bk-back-btn" onclick="bkBackToList()">
                                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to bookings
                            </button>

                            <article class="booking-card glass" aria-label="Booking #<?= $id ?>">

                                <!-- Card header -->
                                <div class="booking-header">
                                    <div class="booking-id">
                                        <span class="booking-id-label">Booking</span>
                                        <span class="booking-id-num">#<?= $id ?></span>
                                    </div>
                                    <span class="status <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>">
                                        <?= htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8') ?>
                                    </span>
                                </div>

                                <hr class="card-divider">

                                <!-- Client info -->
                                <div class="booking-info">

                                    <div class="info-row">
                                        <i class="fas fa-user" aria-hidden="true"></i>
                                        <span><?= htmlspecialchars($row['full_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>

                                    <div class="info-row">
                                        <i class="fas fa-envelope" aria-hidden="true"></i>
                                        <span><?= htmlspecialchars($row['email'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>

                                    <?php if (!empty($row['phone_number'])): ?>
                                    <div class="info-row">
                                        <i class="fas fa-phone" aria-hidden="true"></i>
                                        <span>
                                            <a href="tel:<?= htmlspecialchars($row['phone_number'], ENT_QUOTES, 'UTF-8') ?>"
                                               style="color: #000000;text-decoration:none;">
                                                <?= htmlspecialchars($row['phone_number'], ENT_QUOTES, 'UTF-8') ?>
                                            </a>
                                        </span>
                                    </div>
                                    <?php endif; ?>

                                    <div class="info-row">
                                        <i class="fas fa-briefcase" aria-hidden="true"></i>
                                        <span><?= htmlspecialchars($row['service_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>

                                    <div class="info-row">
                                        <i class="fas fa-calendar-day" aria-hidden="true"></i>
                                        <span>
                                            <?= htmlspecialchars(
                                                date('F j, Y', strtotime($row['event_date'])),
                                                ENT_QUOTES, 'UTF-8'
                                            ) ?>
                                            <?php if (!empty($row['event_time'])): ?>
                                                · <?= htmlspecialchars($row['event_time'], ENT_QUOTES, 'UTF-8') ?>
                                            <?php endif; ?>
                                        </span>
                                    </div>

                                    <?php if (!empty($latestReschedules[$id])): $rs = $latestReschedules[$id]; ?>
                                    <div class="info-row">
                                        <i class="fas fa-calendar-check" aria-hidden="true"></i>
                                        <span>
                                            Rescheduled from
                                            <?= htmlspecialchars(date('M j, Y', strtotime($rs['old_date'])) . (!empty($rs['old_time']) ? ' · ' . $rs['old_time'] : ''), ENT_QUOTES, 'UTF-8') ?>
                                            — <em><?= htmlspecialchars($rs['reason'], ENT_QUOTES, 'UTF-8') ?></em>
                                            <small style="color:var(--bk-muted);">(<?= htmlspecialchars(date('M j, Y', strtotime($rs['created_at'])), ENT_QUOTES, 'UTF-8') ?> by <?= htmlspecialchars($rs['admin_name'], ENT_QUOTES, 'UTF-8') ?>)</small>
                                        </span>
                                    </div>
                                    <?php endif; ?>

                                    <?php if (($row['category'] ?? 'event') === 'studio'): ?>
                                        <?php
                                        $studio_bits = array_filter([
                                            !empty($row['shoot_type'])         ? 'Shoot: ' . $row['shoot_type']                 : null,
                                            !empty($row['celebrant_name'])     ? 'Celebrant: ' . $row['celebrant_name']
                                                . (!empty($row['celebrant_nickname']) ? ' (' . $row['celebrant_nickname'] . ')' : '') : null,
                                            !empty($row['family_count'])       ? 'Family: ' . (int) $row['family_count'] . ' pax' : null,
                                            !empty($row['celebrant_birthday']) ? 'Birthday: ' . date('M j, Y', strtotime($row['celebrant_birthday'])) : null,
                                            !empty($row['theme'])              ? 'Theme: ' . $row['theme']                       : null,
                                        ]);
                                        ?>
                                        <?php foreach ($studio_bits as $bit): ?>
                                            <div class="info-row">
                                                <i class="fas fa-camera-retro" aria-hidden="true"></i>
                                                <span><?= htmlspecialchars($bit, ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php else: ?>
                                        <?php
                                        $event_bits = array_filter([
                                            !empty($row['event_type'])        ? 'Event: ' . $row['event_type']              : null,
                                            !empty($row['church'])            ? 'Church: ' . $row['church']                 : null,
                                            !empty($row['reception'])         ? 'Reception: ' . $row['reception']           : null,
                                            !empty($row['prenup_info'])       ? 'Prenup: ' . $row['prenup_info']            : null,
                                            !empty($row['coordination_name']) ? 'Coordinator: ' . $row['coordination_name'] : null,
                                            !empty($row['client_address'])    ? 'Address: ' . $row['client_address']        : null,
                                        ]);
                                        ?>
                                        <?php foreach ($event_bits as $bit): ?>
                                            <div class="info-row">
                                                <i class="fas fa-champagne-glasses" aria-hidden="true"></i>
                                                <span><?= htmlspecialchars($bit, ENT_QUOTES, 'UTF-8') ?></span>
                                            </div>
                                        <?php endforeach; ?>
                                    <?php endif; ?>

                                </div>

                                <!-- Pricing strip -->
                                <div class="pricing-strip">
                                    <div class="price-item">
                                        <span class="price-label">Package</span>
                                        <strong class="price-value">
                                            ₱<?= number_format($row['package_price'], 2) ?>
                                        </strong>
                                    </div>
                                    <div class="price-divider"></div>
                                    <div class="price-item">
                                        <span class="price-label"><?= $is_full_pay ? 'Full payment' : 'Down payment' ?></span>
                                        <strong class="price-value price-value--gold">
                                            ₱<?= number_format($row['down_payment'], 2) ?>
                                        </strong>
                                    </div>
                                    <div class="price-divider"></div>
                                    <div class="price-item">
                                        <span class="price-label">Payment</span>
                                        <strong class="price-value payment-status <?= htmlspecialchars(str_replace(' ', '-', $pstatus), ENT_QUOTES, 'UTF-8') ?>">
                                            <?= htmlspecialchars($row['payment_status'] ?? 'Unpaid', ENT_QUOTES, 'UTF-8') ?>
                                        </strong>
                                    </div>
                                </div>

                                <!-- Footer meta -->
                                <p class="booking-meta">
                                    <i class="fas fa-clock" aria-hidden="true"></i>
                                    Booked <?= htmlspecialchars(
                                        date('M j, Y · g:i A', strtotime($row['created_at'])),
                                        ENT_QUOTES, 'UTF-8'
                                    ) ?>
                                </p>

                                <!-- ── Actions ─────────────────────────────────────── -->
                                <div class="actions">

                                    <a class="btn print"
                                       href="print_bookings.php?id=<?= $id ?>"
                                       target="_blank" rel="noopener">
                                        <i class="fas fa-print" aria-hidden="true"></i> Print
                                    </a>

                                    <a class="btn message"
                                       href="admin_message.php?user_id=<?= (int)$row['user_id'] ?>&booking_id=<?= $id ?>">
                                        <i class="fas fa-message" aria-hidden="true"></i>
                                        Chat
                                    </a>

                                    <?php if (in_array($row['status'], RESCHEDULABLE_STATUSES, true)): ?>
                                        <button type="button" class="btn resched"
                                                data-id="<?= $id ?>"
                                                data-category="<?= htmlspecialchars(($row['category'] ?? 'event') === 'studio' ? 'studio' : 'event', ENT_QUOTES, 'UTF-8') ?>"
                                                data-service="<?= htmlspecialchars($row['service_name'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-date="<?= htmlspecialchars($row['event_date'], ENT_QUOTES, 'UTF-8') ?>"
                                                data-time="<?= htmlspecialchars((string)($row['event_time'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                                onclick="openReschedule(this)">
                                            <i class="fas fa-calendar-days" aria-hidden="true"></i> Reschedule
                                        </button>
                                    <?php endif; ?>

                                    <?php if ($row['status'] === 'Pending'): ?>

                                        <form method="POST">
                                            <?= csrf_fields($id, 'approve') ?>
                                            <button type="submit" class="btn approve">
                                                <i class="fas fa-check" aria-hidden="true"></i> Approve
                                            </button>
                                        </form>

                                        <form method="POST"
                                              onsubmit="return confirm('Reject booking #<?= $id ?>?')">
                                            <?= csrf_fields($id, 'reject') ?>
                                            <button type="submit" class="btn reject">
                                                <i class="fas fa-times" aria-hidden="true"></i> Reject
                                            </button>
                                        </form>

                                    <?php elseif ($row['status'] === 'Approved'): ?>

                                        <?php if ($pstatus === 'unpaid'): ?>

                                            <span class="waiting-payment">
                                                <i class="fas fa-hourglass-half" aria-hidden="true"></i>
                                                Waiting for customer payment…
                                                <?php if (!empty($row['approved_at'])): ?>
                                                    — due <?= htmlspecialchars(downpayment_deadline_label($row['approved_at']), ENT_QUOTES, 'UTF-8') ?>
                                                    (<?= htmlspecialchars(downpayment_time_left_label($row['dp_seconds_left'] ?? null), ENT_QUOTES, 'UTF-8') ?>)
                                                <?php endif; ?>
                                            </span>

                                        <?php elseif ($pstatus === 'pending verification'): ?>

                                            <a class="btn verify"
                                               href="admin_payments.php?id=<?= $id ?>">
                                                <i class="fas fa-magnifying-glass-dollar" aria-hidden="true"></i>
                                                Verify Payment
                                            </a>

                                        <?php elseif ($pstatus === 'paid'): ?>

                                            <form method="POST">
                                                <?= csrf_fields($id, 'confirm') ?>
                                                <button type="submit" class="btn approve">
                                                    <i class="fas fa-circle-check" aria-hidden="true"></i>
                                                    Confirm Booking
                                                </button>
                                            </form>

                                        <?php endif; ?>

                                        <form method="POST"
                                              onsubmit="return confirm(<?= htmlspecialchars(json_encode($cancel_msg), ENT_QUOTES, 'UTF-8') ?>)">
                                            <?= csrf_fields($id, 'cancel') ?>
                                            <button type="submit" class="btn reject">
                                                <i class="fas fa-ban" aria-hidden="true"></i> Cancel Booking
                                            </button>
                                        </form>

                                    <?php elseif ($row['status'] === 'Confirmed'): ?>

                                        <form method="POST">
                                            <?= csrf_fields($id, 'finish') ?>
                                            <button type="submit" class="btn finish">
                                                <i class="fas fa-flag-checkered" aria-hidden="true"></i>
                                                Finish Event
                                            </button>
                                        </form>

                                        <form method="POST"
                                              onsubmit="return confirm(<?= htmlspecialchars(json_encode($cancel_msg), ENT_QUOTES, 'UTF-8') ?>)">
                                            <?= csrf_fields($id, 'cancel') ?>
                                            <button type="submit" class="btn reject">
                                                <i class="fas fa-ban" aria-hidden="true"></i> Cancel Booking
                                            </button>
                                        </form>

                                    <?php elseif ($row['status'] === 'Completed'): ?>

                                        <span class="status completed" style="padding:9px 16px;">
                                            <i class="fas fa-circle-check"></i> Event Complete
                                        </span>

                                    <?php elseif ($row['status'] === 'Rejected'): ?>

                                        <span class="status rejected" style="padding:9px 16px;">
                                            <i class="fas fa-circle-xmark"></i> Rejected
                                        </span>

                                    <?php elseif ($row['status'] === 'Cancelled'): ?>

                                        <span class="status cancelled" style="padding:9px 16px;">
                                            <i class="fas fa-ban"></i> Cancelled
                                        </span>

                                        <?php if ($pstatus === 'paid'): ?>
                                            <span class="waiting-payment">
                                                <i class="fas fa-circle-info" aria-hidden="true"></i>
                                                <?= $is_full_pay ? 'Full payment kept (non-refundable)' : 'Down payment kept (non-refundable)' ?>
                                            </span>
                                        <?php endif; ?>

                                    <?php endif; ?>

                                </div><!-- /.actions -->

                            </article>
                        </div>
                    <?php endforeach; ?>
                </section>
            </div><!-- /.bk-layout -->

        <?php endif; ?>

    </main>

</div><!-- /.admin-layout -->

<!-- ── Reschedule dialog (one shared dialog, filled in per booking) ───── -->
<dialog id="reschedDialog" class="resched-dialog">
    <form method="POST" id="reschedForm">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['admin_csrf'], ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="id" id="reschedId">
        <input type="hidden" name="action" value="reschedule">

        <h3><i class="fas fa-calendar-days" aria-hidden="true"></i> Reschedule booking <span id="reschedNum"></span></h3>
        <p class="resched-sub" id="reschedService"></p>
        <p class="resched-current">Current: <strong id="reschedCurrent"></strong></p>

        <label for="reschedDate">New date <span class="req">*</span></label>
        <input type="date" id="reschedDate" name="new_date" required min="<?= date('Y-m-d') ?>">

        <div id="reschedSlotWrap" hidden>
            <label for="reschedSlot">New time slot <span class="req">*</span></label>
            <select id="reschedSlot" name="new_time">
                <?php foreach (studio_time_slots() as $slot): ?>
                    <option value="<?= htmlspecialchars($slot, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($slot, ENT_QUOTES, 'UTF-8') ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div id="reschedTimeWrap" hidden>
            <label for="reschedTime">New event time <span class="req">*</span></label>
            <input type="time" id="reschedTime" name="new_time">
        </div>

        <label for="reschedReason">Reason for rescheduling <span class="req">*</span></label>
        <textarea id="reschedReason" name="reason" rows="3" maxlength="500" required
                  placeholder="e.g. Customer is sick / family emergency / venue not available"></textarea>
        <small class="resched-note">The customer is notified in their booking chat (and by email if enabled). The down payment and booking status stay as they are.</small>

        <div class="resched-actions">
            <button type="button" class="btn" onclick="document.getElementById('reschedDialog').close()">Cancel</button>
            <button type="submit" class="btn approve"><i class="fas fa-check" aria-hidden="true"></i> Save new schedule</button>
        </div>
    </form>
</dialog>

<style>
    .resched-dialog { border: 1px solid #000; border-radius: 14px; padding: 22px 24px; width: min(460px, 92vw); }
    .resched-dialog::backdrop { background: rgba(0,0,0,.45); }
    .resched-dialog h3 { margin: 0 0 4px; font-size: 1.05rem; }
    .resched-dialog .resched-sub { margin: 0; color: var(--bk-muted); font-size: .85rem; }
    .resched-dialog .resched-current { margin: 8px 0 14px; font-size: .9rem; }
    .resched-dialog label { display: block; margin: 12px 0 6px; font-weight: 600; font-size: .85rem; }
    .resched-dialog input[type=date], .resched-dialog input[type=time], .resched-dialog select, .resched-dialog textarea {
        width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1px solid #000; border-radius: 8px; font: inherit; background: #fff;
    }
    .resched-dialog .req { color: #d00000; }
    .resched-dialog .resched-note { display: block; margin-top: 8px; color: var(--bk-muted); font-size: .78rem; }
    .resched-dialog .resched-actions { display: flex; justify-content: flex-end; gap: 10px; margin-top: 18px; }
</style>

<script>
/* ── Reschedule dialog ──────────────────────────────────────────────────── */
function openReschedule(btn) {
    const dlg   = document.getElementById('reschedDialog');
    const isStudio = btn.dataset.category === 'studio';

    document.getElementById('reschedId').value = btn.dataset.id;
    document.getElementById('reschedNum').textContent = '#' + btn.dataset.id;
    document.getElementById('reschedService').textContent = btn.dataset.service;
    document.getElementById('reschedCurrent').textContent =
        btn.dataset.date + (btn.dataset.time ? ' · ' + btn.dataset.time : '');
    document.getElementById('reschedDate').value = btn.dataset.date;
    document.getElementById('reschedReason').value = '';

    // Only one of the two "new_time" inputs may be enabled (and submitted).
    const slotWrap = document.getElementById('reschedSlotWrap');
    const timeWrap = document.getElementById('reschedTimeWrap');
    const slot = document.getElementById('reschedSlot');
    const time = document.getElementById('reschedTime');
    slotWrap.hidden = !isStudio;  slot.disabled = !isStudio;  slot.required = isStudio;
    timeWrap.hidden =  isStudio;  time.disabled =  isStudio;  time.required = !isStudio;
    if (isStudio && btn.dataset.time) slot.value = btn.dataset.time;

    dlg.showModal();
}

/* Mobile sidebar toggle */
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});

/* ── List <-> detail switching ──────────────────────────────────────────
   Every booking's detail is already rendered in the DOM (so all the
   PHP-driven forms/CSRF tokens work exactly as before); we just show/hide
   which one is visible instead of navigating anywhere. */
function bkSelectBooking(id) {
    document.querySelectorAll('.bk-detail-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.bk-row').forEach(r => r.classList.remove('active'));

    const panel = document.getElementById('bk-detail-' + id);
    const row   = document.querySelector('.bk-row[data-id="' + id + '"]');
    if (panel) panel.classList.add('active');
    if (row)   row.classList.add('active');

    document.getElementById('bkLayout')?.classList.add('bk-mobile-detail-open');
    panel?.scrollTo?.(0, 0);
}

function bkBackToList() {
    document.getElementById('bkLayout')?.classList.remove('bk-mobile-detail-open');
}

/* ── Status filter tabs ─────────────────────────────────────────────── */
let bkCurrentFilter = 'all';

function bkFilter(status, btn) {
    bkCurrentFilter = status;
    document.querySelectorAll('.bk-tab-btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    bkApplyFilters();
}

/* ── Live search across name / email / service ────────────────────────── */
const bkSearchInput = document.getElementById('bkSearch');
bkSearchInput?.addEventListener('input', bkApplyFilters);

function bkApplyFilters() {
    const q = (bkSearchInput?.value || '').trim().toLowerCase();
    const rows = document.querySelectorAll('.bk-row');
    let visibleCount = 0;
    let firstVisibleId = null;
    let activeStillVisible = false;

    rows.forEach(row => {
        const statusOk = bkCurrentFilter === 'all' || row.dataset.status === bkCurrentFilter;
        const searchOk = !q || (row.dataset.search || '').includes(q);
        const visible  = statusOk && searchOk;

        row.style.display = visible ? '' : 'none';
        if (visible) {
            visibleCount++;
            if (firstVisibleId === null) firstVisibleId = row.dataset.id;
            if (row.classList.contains('active')) activeStillVisible = true;
        }
    });

    const emptyState = document.getElementById('bkListEmpty');
    if (emptyState) emptyState.style.display = visibleCount === 0 ? 'block' : 'none';

    // If the currently open booking got filtered out, fall back to the
    // first still-visible one so the detail pane never shows a stale item.
    if (!activeStillVisible && firstVisibleId !== null) {
        bkSelectBooking(firstVisibleId);
    }
}
</script>

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollAdmin();</script>

</body>
</html>