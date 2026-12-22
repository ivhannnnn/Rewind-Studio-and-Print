<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/admin_session.php';
require_once __DIR__ . '/balance_helpers.php';
require_once __DIR__ . '/downpayment_helpers.php';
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
// Ensure CSRF token exists
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrf_token = $_SESSION['csrf_token'];
/* Cancel Approved bookings that missed the 7-day down-payment deadline */
expire_overdue_downpayments($conn);

/* ── Fetch bookings awaiting payment verification ──────────────────────── */
$pendingResult = $conn->query("
    SELECT b.*, u.full_name, u.email
    FROM   bookings b
    JOIN   users    u ON b.user_id = u.id
    WHERE  b.payment_status IN ('Pending Verification', 'Unpaid', 'Paid')
    ORDER  BY
        CASE WHEN b.balance_status = 'Pending Verification' THEN 0 ELSE 1 END,
        CASE b.payment_status
            WHEN 'Pending Verification' THEN 1
            WHEN 'Unpaid'              THEN 2
            WHEN 'Paid'               THEN 3
        END,
        b.created_at DESC
");

// Pulled into a plain array (rather than left as a mysqli result) because
// this page now needs to walk the booking set twice — once to build the
// left-hand list, once to build the right-hand detail panels.
$bookings = [];
while ($row = $pendingResult->fetch_assoc()) {
    $bookings[] = $row;
}

// How often each reference number appears. More than once means the same
// payment may have been sent for two bookings.
$reference_uses = array_count_values(array_map('strtoupper', array_filter(array_merge(
    array_column($bookings, 'reference_number'),
    array_column($bookings, 'balance_reference_number')
))));
$reference_warning = function (?string $reference) use ($reference_uses): string {
    if (($reference_uses[strtoupper((string) $reference)] ?? 0) < 2) return '';
    return '<span class="status-note warn"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> '
         . 'This reference number is used more than once. Check that the money really arrived twice before approving.</span>';
};

// The query already sorts "Pending Verification" first, so the first row
// is the most actionable one — that's what opens by default.
$initial_id = !empty($bookings) ? (int) $bookings[0]['id'] : null;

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
    <title>Payments — Rewind Admin</title>
    <link rel="stylesheet" href="admin_dashboardv4.css?v=<?= @filemtime(__DIR__ . '/admin_dashboardv4.css') ?>">
    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        :root {
            --pm-accent:      #1a1a1a;
            --pm-border:      #e4e4e7;
            --pm-border-soft: #ececef;
            --pm-muted:       #6b6b73;
            --pm-bg-subtle:   #fafafa;
            --pm-success:     #0f9d5c;
            --pm-success-bg:  #e9f8f0;
            --pm-warning:     #b45309;
            --pm-warning-bg:  #fef3e2;
            --pm-danger:      #d63847;
            --pm-danger-bg:   #fdecee;
            --pm-info:        #2563eb;
            --pm-info-bg:     #edf3ff;
        }

        /* ── Receipt lightbox ─────────────────────────────────────────── */
        .lightbox {
            display: none; position: fixed; inset: 0;
            background: rgba(20,20,22,0.92); z-index: 9999;
            justify-content: center; align-items: center;
        }
        .lightbox.open { display: flex; }
        .lightbox img  {
            max-width: 90vw; max-height: 88vh;
            border-radius: 14px;
            box-shadow: 0 1px 3px rgba(0,0,0,0.15);
        }
        .lightbox-close {
            position: absolute; top: 18px; right: 22px;
            background: #ffffff; border: none; color: #000000;
            width: 40px; height: 40px; border-radius: 50%;
            font-size: 1.6rem; line-height: 1; cursor: pointer;
        }

        /* ── Topbar ───────────────────────────────────────────────────── */
        .topbar {
            display: flex; justify-content: space-between;
            align-items: center; margin-bottom: 24px;
        }
        .topbar-left { display: flex; align-items: center; gap: 14px; }
        .topbar-eyebrow { font-size: .75rem; opacity: .55; text-transform: uppercase; margin: 0; }
        .topbar-title   { font-size: 1.5rem; font-weight: 700; margin: 0; }
        .admin-chip { display: flex; align-items: center; gap: 10px; }
        .admin-avatar {
            width: 36px; height: 36px; border-radius: 50%;
            background: var(--pm-accent); color: #fff;
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: .85rem;
        }

        /* ── Flash alert ─────────────────────────────────────────────── */
        .alert {
            padding: 13px 18px; border-radius: 12px;
            margin-bottom: 20px; display: flex; align-items: center; gap: 10px;
            font-size: .88rem;
        }
        .alert-success { background: var(--pm-success-bg); border: 1px solid #bfe9d3; color: var(--pm-success); }
        .alert-error   { background: var(--pm-danger-bg);  border: 1px solid #f3c7cc; color: var(--pm-danger); }

        /* ── Two-pane layout: a fast-scanning list on the left, full
           booking detail (info grid, receipt, actions) on the right. Only
           one booking's detail is visible at a time. ───────────────────── */
        .pm-layout {
            display: flex;
            gap: 20px;
            align-items: stretch;
            height: calc(100vh - 150px);
            min-height: 480px;
        }

        .pm-list-pane {
            width: 360px;
            flex-shrink: 0;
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
        .pm-list-header { padding: 16px 16px 12px; border-bottom: 1px solid var(--pm-border-soft); flex-shrink: 0; }
        .pm-list-title { font-weight: 700; font-size: 1rem; margin-bottom: 12px; }
        .pm-list-count { font-weight: 500; color: var(--pm-muted); }

        .pm-search { position: relative; display: flex; align-items: center; margin-bottom: 10px; }
        .pm-search i { position: absolute; left: 11px; color: var(--pm-muted); font-size: .8rem; }
        .pm-search input {
            width: 100%; padding: 8px 10px 8px 30px;
            border: 1px solid var(--pm-border); border-radius: 8px;
            font-size: .85rem; font-family: inherit;
            background: rgba(255, 255, 255, 0.6);
        }
        .pm-search input:focus { outline: none; border-color: var(--pm-accent); }

        .pm-filter-tabs { display: flex; gap: 6px; flex-wrap: wrap; }
        .pm-tab-btn {
            padding: 6px 12px; border-radius: 20px;
            background: rgba(255, 255, 255, 0.6); border: 1px solid var(--pm-border);
            color: var(--pm-muted); cursor: pointer; font-size: .76rem;
            font-weight: 600; font-family: inherit; transition: .15s;
            white-space: nowrap;
        }
        .pm-tab-btn.active { background: var(--pm-accent); border-color: var(--pm-accent); color: #fff; }
        .pm-tab-btn:hover:not(.active) { background: rgba(0, 0, 0, 0.04); border-color: #cfcfd4; }

        .pm-list {
            overflow-y: auto; flex: 1;
            display: flex; flex-direction: column; gap: 9px;
            padding: 12px;
        }
        .pm-row {
            width: 100%;
            display: flex;
            align-items: flex-start;
            gap: 11px;
            padding: 13px 14px;
            border: 1px solid var(--pm-border-soft);
            border-radius: 12px;
            background: #ffffff;
            cursor: pointer;
            text-align: left;
            font-family: inherit;
            position: relative;
            transition: background .12s ease, border-color .12s ease, box-shadow .12s ease;
        }
        .pm-row:hover { background: var(--pm-bg-subtle); border-color: #d8d8dc; }
        .pm-row.active {
            background: #f1f5ff;
            border-color: var(--pm-accent);
            box-shadow: inset 3px 0 0 0 var(--pm-accent);
        }
        .pm-row-avatar {
            width: 36px; height: 36px; border-radius: 50%; flex-shrink: 0;
            background: var(--pm-bg-subtle); border: 1px solid var(--pm-border);
            display: flex; align-items: center; justify-content: center;
            font-weight: 700; font-size: .74rem; color: var(--pm-accent);
            position: relative;
        }
        /* Needs-attention dot — receipts still waiting on admin review. */
        .pm-row-dot {
            position: absolute; top: -2px; right: -2px;
            width: 11px; height: 11px; border-radius: 50%;
            background: var(--pm-warning);
            border: 2px solid #fff;
            box-shadow: 0 0 0 2px rgba(180,83,9,.18);
        }
        .pm-row-info { min-width: 0; flex: 1; }
        .pm-row-line1 { display: flex; justify-content: space-between; gap: 8px; align-items: baseline; }
        .pm-row-name { font-weight: 700; font-size: .87rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pm-row-amount { font-size: .78rem; font-weight: 700; color: var(--pm-accent); flex-shrink: 0; }
        .pm-row-service {
            font-size: .8rem; color: #333338; margin-top: 2px;
            overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
        }
        .pm-row-line3 { display: flex; align-items: center; gap: 6px; margin-top: 4px; }
        .pm-row-date { font-size: .74rem; color: var(--pm-muted); }
        .pm-row-badge {
            font-size: .64rem; font-weight: 700; text-transform: uppercase;
            letter-spacing: .02em; padding: 2px 8px; border-radius: 999px;
        }
        .pm-row-badge.pending-verification { background: var(--pm-warning-bg); color: var(--pm-warning); }
        .pm-row-badge.unpaid               { background: #f1f1f3;             color: var(--pm-muted); }
        .pm-row-badge.paid                 { background: var(--pm-success-bg); color: var(--pm-success); }
        .pm-list-empty { text-align: center; padding: 40px 16px; color: var(--pm-muted); font-size: .85rem; }

        /* ── Detail pane ──────────────────────────────────────────────── */
        .pm-detail { flex: 1; min-width: 0; overflow-y: auto; }
        .pm-detail-panel { display: none; }
        .pm-detail-panel.active { display: block; }
        .pm-back-btn {
            display: none;
            align-items: center; gap: 7px;
            background: none; border: none; cursor: pointer;
            font-size: .85rem; font-weight: 600; color: var(--pm-accent);
            padding: 4px 0 14px; font-family: inherit;
        }

        .payment-card {
            background: var(--glass-bg-strong);
            backdrop-filter: var(--glass-blur);
            -webkit-backdrop-filter: var(--glass-blur);
            border: 1px solid var(--glass-border);
            border-radius: 18px;
            padding: 28px 28px 24px;
            box-shadow: var(--shadow-md);
        }
        .payment-card h3 { margin: 0 0 4px; font-size: 1.05rem; }
        .payment-card .meta { font-size: .85rem; color: var(--pm-muted); margin: 0 0 14px; }

        .info-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; margin-bottom: 16px; }
        .info-item {
            border: 1px solid var(--glass-border);
            border-radius: 10px;
            padding: 10px 12px;
            background: rgba(255,255,255,0.35);
        }
        .info-item label { display: block; font-size: .7rem; color: var(--pm-muted); text-transform: uppercase; letter-spacing: .03em; margin-bottom: 2px; }
        .info-item span  { font-size: .92rem; color: #222; }

        .receipt-thumb {
            width: 100%; border-radius: 12px; object-fit: contain; max-height: 320px;
            background: var(--pm-bg-subtle);
            border: 1px solid var(--pm-border); cursor: zoom-in;
            margin-bottom: 16px;
        }
        .no-receipt {
            background: var(--pm-bg-subtle);
            border: 1px dashed var(--pm-border);
            border-radius: 12px; padding: 22px;
            text-align: center; color: var(--pm-muted); font-size: .85rem;
            margin-bottom: 16px;
        }
        .no-receipt i { display: block; margin-bottom: 8px; font-size: 1.4rem; opacity: .5; }

        .pay-badge {
            display: inline-block; padding: 4px 12px;
            border-radius: 20px; font-size: .72rem; font-weight: 700;
            text-transform: uppercase; letter-spacing: .02em;
            margin-bottom: 16px;
        }
        .pay-badge.pending-verification { background: var(--pm-warning-bg); color: var(--pm-warning); }
        .pay-badge.unpaid               { background: #f1f1f3;             color: var(--pm-muted); }
        .pay-badge.paid                 { background: var(--pm-success-bg); color: var(--pm-success); }

        .card-actions { display: flex; gap: 10px; flex-wrap: wrap; }
        .btn {
            flex: 1; padding: 11px 14px; border-radius: 10px; cursor: pointer;
            font-size: .88rem; font-weight: 600; transition: opacity .2s, transform .2s, background .15s;
            border: 1px solid var(--pm-border); font-family: inherit;
        }
        .btn:hover { transform: translateY(-1px); box-shadow: 0 6px 16px rgba(16,16,20,0.1); }
        .btn-approve { background: var(--pm-success); color: #fff; border-color: var(--pm-success); }
        .btn-approve:hover { background: #0c8650; }
        .btn-reject  { background: #ffffff; color: var(--pm-danger); border-color: #f3c7cc; }
        .btn-reject:hover { background: var(--pm-danger-bg); }
        .btn-view    { background: #ffffff; color: var(--pm-accent); }
        .btn-view:hover { background: var(--pm-bg-subtle); }

        .status-note { font-size: .9rem; padding: 10px 0; }
        .status-note.ok  { color: var(--pm-success); }
        .status-note.wait { color: var(--pm-muted); }
        .status-note.warn { display: block; background: var(--pm-danger-bg); color: var(--pm-danger); border-radius: 8px; padding: 10px 12px; margin: 12px 0; }

        /* Reject modal */
        .modal-overlay { display: none; position: fixed; inset: 0; background: rgba(20,20,22,0.45); z-index: 9000; justify-content: center; align-items: center; }
        .modal-overlay.open { display: flex; }
        .modal-box { background: #ffffff; border: 1px solid var(--pm-border); border-radius: 18px; padding: 28px; width: 400px; max-width: 94vw; }
        .modal-box h3 { margin: 0 0 14px; font-size: 1.1rem; }
        .modal-box textarea {
            width: 100%; padding: 10px 13px; background: #ffffff;
            border: 1px solid var(--pm-border); border-radius: 10px;
            color: #222; font-size: .9rem; font-family: inherit;
            resize: vertical; min-height: 80px; margin-bottom: 14px;
        }
        .modal-box textarea:focus { outline: none; border-color: var(--pm-accent); }
        .modal-actions { display: flex; gap: 10px; }

        .empty { text-align: center; padding: 70px 20px; color: var(--pm-muted); }
        .empty i { display: block; margin-bottom: 14px; opacity: .3; }

        /* ── Narrow screens: stack list/detail, one visible at a time ────── */
        @media (max-width: 900px) {
            .pm-layout { height: auto; min-height: 0; flex-direction: column; }
            .pm-list-pane { width: 100%; }
            .pm-list { max-height: 60vh; }
            .pm-detail { display: none; }
            .pm-back-btn { display: inline-flex; }
            .pm-layout.pm-mobile-detail-open .pm-list-pane { display: none; }
            .pm-layout.pm-mobile-detail-open .pm-detail { display: block; }
        }
    </style>
</head>
<body>
<div class="admin-layout">
    <!-- ═══ SIDEBAR ══════════════════════════════════════════════════════ -->
    <script src="nav-hover.js?v=<?= @filemtime(__DIR__ . '/nav-hover.js') ?>"></script>
    <aside class="sidebar" id="sidebar" aria-label="Admin navigation">
        <div class="brand">
            <img src="385319258_714193217393851_8500146797645932462_n (1).jpg" alt="Logo">
            <h2>Rewind Studio</h2>
            <span>Admin Panel</span>
        </div>
        <nav>
            <a href="admin_dashboard.php"><i class="fas fa-chart-line" aria-hidden="true"></i> <span>Dashboard</span></a>
            <a href="admin_bookings.php">
                <i class="fas fa-calendar-check" aria-hidden="true"></i> <span>Bookings</span>
                <span class="badge" data-badge="pending_bookings"<?= $pending_bookings > 0 ? '' : ' hidden' ?>><?= $pending_bookings ?></span>
            </a>
            <a href="admin_payments.php" class="active">
                <i class="fas fa-credit-card" aria-hidden="true"></i> <span>Payments</span>
                <span class="badge" data-badge="pending_payments"<?= $pending_payments > 0 ? '' : ' hidden' ?>><?= $pending_payments ?></span>
            </a>
            <a href="admin_messages.php">
                <i class="fas fa-envelope" aria-hidden="true"></i> <span>Messages</span>
                <span class="badge" data-badge="unread_messages"<?= $unread_messages > 0 ? '' : ' hidden' ?>><?= $unread_messages ?></span>
            </a>
            <a href="admin_users.php">
                <i class="fas fa-users" aria-hidden="true"></i> <span>Users</span>
                <span class="badge" data-badge="new_users_count"<?= $new_users_count > 0 ? '' : ' hidden' ?>><?= $new_users_count ?></span>
            </a>
            <a href="admin_sales_report.php"><i class="fas fa-chart-pie" aria-hidden="true"></i> <span>Sales Report</span></a>
            <a href="admin_pricing.php"><i class="fas fa-tags" aria-hidden="true"></i> <span>Pricing</span></a>
            <a href="admin_services.php">
                <i class="fas fa-box-open" aria-hidden="true"></i><span>Services</span>
            </a>
            <a href="admin_contact_messages.php">
                <i class="fas fa-headset" aria-hidden="true"></i> <span>Customer Service</span>
                <span class="badge" data-badge="new_contact_count"<?= $new_contact_count > 0 ? '' : ' hidden' ?>><?= $new_contact_count ?></span>
            </a>
            <a href="logout.php" class="nav-logout"><i class="fas fa-right-from-bracket" aria-hidden="true"></i> <span>Log Out</span></a>
        </nav>
    </aside>
    <!-- ═══ MAIN ═════════════════════════════════════════════════════════ -->
    <main class="main">
        <div class="topbar">
            <div class="topbar-left">
                <button class="sidebar-toggle" id="sidebarToggle"
                        aria-label="Toggle navigation" aria-expanded="false">
                    <i class="fas fa-bars" aria-hidden="true"></i>
                </button>
                <div>
                    <p class="topbar-eyebrow">Verify</p>
                    <h1 class="topbar-title">Payments</h1>
                </div>
            </div>
            <div class="admin-chip">
                <div class="admin-avatar"><?= strtoupper(substr($_SESSION['admin']['full_name'], 0, 1)) ?></div>
                <span><?= $admin_name ?></span>
            </div>
        </div>

        <!-- Flash -->
        <?php if (isset($_SESSION['msg'])): ?>
            <?php $msg = $_SESSION['msg']; unset($_SESSION['msg']); ?>
            <div class="alert alert-<?= htmlspecialchars($msg['type'], ENT_QUOTES, 'UTF-8') ?>">
                <i class="fas <?= $msg['type'] === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"></i>
                <?= htmlspecialchars($msg['text'], ENT_QUOTES, 'UTF-8') ?>
            </div>
        <?php endif; ?>

        <?php if (empty($bookings)): ?>
            <div class="empty">
                <i class="fas fa-receipt" style="font-size:2.5rem"></i>
                <p>No payment records found.</p>
            </div>
        <?php else: ?>
            <div class="pm-layout" id="pmLayout">

                <!-- ── Left: scannable list of bookings ────────────────── -->
                <aside class="pm-list-pane">
                    <div class="pm-list-header">
                        <div class="pm-list-title">Bookings <span class="pm-list-count">(<?= count($bookings) ?>)</span></div>
                        <div class="pm-search">
                            <i class="fas fa-search" aria-hidden="true"></i>
                            <input type="text" id="pmSearch" placeholder="Search name, email, or reference no…" autocomplete="off">
                        </div>
                        <div class="pm-filter-tabs">
                            <button class="pm-tab-btn active" data-status="all" onclick="pmFilter('all', this)">All</button>
                            <button class="pm-tab-btn" data-status="pending-verification" onclick="pmFilter('pending-verification', this)">
                                <i class="fas fa-hourglass-half"></i> Pending Review
                            </button>
                            <button class="pm-tab-btn" data-status="unpaid" onclick="pmFilter('unpaid', this)">
                                <i class="fas fa-clock"></i> Unpaid
                            </button>
                            <button class="pm-tab-btn" data-status="paid" onclick="pmFilter('paid', this)">
                                <i class="fas fa-circle-check"></i> Paid
                            </button>
                        </div>
                    </div>
                    <div class="pm-list" id="pmList">
                        <?php foreach ($bookings as $row):
                            $rid      = (int) $row['id'];
                            $pstatus  = strtolower(trim($row['payment_status']));
                            $pclass   = str_replace(' ', '-', $pstatus);
                            $downpay  = (float) $row['down_payment'];
                            $balPending = strtolower(trim($row['balance_status'] ?? '')) === 'pending verification';
                            if ($balPending) { $pclass = 'pending-verification'; }
                            $searchBlob = mb_strtolower(
                                $row['full_name'] . ' ' . $row['email'] . ' ' . ($row['reference_number'] ?? '') . ' ' . ($row['balance_reference_number'] ?? '') . ' ' . $row['service_name']
                            );
                        ?>
                            <button
                                type="button"
                                class="pm-row<?= ($rid === $initial_id) ? ' active' : '' ?>"
                                data-id="<?= $rid ?>"
                                data-status="<?= htmlspecialchars($pclass, ENT_QUOTES, 'UTF-8') ?>"
                                data-search="<?= htmlspecialchars($searchBlob, ENT_QUOTES, 'UTF-8') ?>"
                                onclick="pmSelectBooking(<?= $rid ?>)"
                            >
                                <div class="pm-row-avatar">
                                    <?= htmlspecialchars($initials($row['full_name']), ENT_QUOTES, 'UTF-8') ?>
                                    <?php if ($pclass === 'pending-verification'): ?>
                                        <span class="pm-row-dot" title="Needs review"></span>
                                    <?php endif; ?>
                                </div>
                                <div class="pm-row-info">
                                    <div class="pm-row-line1">
                                        <span class="pm-row-name"><?= htmlspecialchars($row['full_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <span class="pm-row-amount">₱<?= number_format($downpay, 0) ?></span>
                                    </div>
                                    <div class="pm-row-service"><?= htmlspecialchars($row['service_name'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <div class="pm-row-line3">
                                        <span class="pm-row-badge <?= htmlspecialchars($pclass, ENT_QUOTES, 'UTF-8') ?>">
                                            <?= $balPending ? 'Balance · Pending Verification' : htmlspecialchars($row['payment_status'], ENT_QUOTES, 'UTF-8') ?>
                                        </span>
                                        <span class="pm-row-date">#<?= $rid ?> · <?= date('M j', strtotime($row['event_date'])) ?></span>
                                    </div>
                                </div>
                            </button>
                        <?php endforeach; ?>
                        <div class="pm-list-empty" id="pmListEmpty" style="display:none;">No bookings match your filters.</div>
                    </div>
                </aside>

                <!-- ── Right: full detail for the selected booking ─────── -->
                <section class="pm-detail" id="pmDetail">
                    <?php foreach ($bookings as $row):
                        $rid      = (int) $row['id'];
                        $pstatus  = strtolower(trim($row['payment_status']));
                        $pclass   = str_replace(' ', '-', $pstatus);
                        $downpay  = (float) $row['down_payment'];
                        $package  = (float) $row['package_price'];
                        $is_full_pay = (($row['payment_plan'] ?? 'down_payment') === 'full');
                    ?>
                        <div class="pm-detail-panel<?= ($rid === $initial_id) ? ' active' : '' ?>" id="pm-detail-<?= $rid ?>">
                            <button type="button" class="pm-back-btn" onclick="pmBackToList()">
                                <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to bookings
                            </button>

                            <div class="payment-card">
                                <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:14px;">
                                    <div>
                                        <h3><?= htmlspecialchars($row['full_name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                        <p class="meta"><?= htmlspecialchars($row['email'], ENT_QUOTES, 'UTF-8') ?></p>
                                    </div>
                                </div>

                                <span class="pay-badge <?= htmlspecialchars($pclass, ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($row['payment_status'], ENT_QUOTES, 'UTF-8') ?>
                                </span>

                                <div class="info-grid">
                                    <div class="info-item">
                                        <label>Booking #</label>
                                        <span>#<?= $rid ?></span>
                                    </div>
                                    <div class="info-item">
                                        <label>Service</label>
                                        <span><?= htmlspecialchars($row['service_name'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                    <div class="info-item">
                                        <label>Package Price</label>
                                        <span>₱<?= number_format($package, 2) ?></span>
                                    </div>
                                    <div class="info-item">
                                        <label><?= $is_full_pay ? 'Full Payment' : 'Down Payment (30%)' ?></label>
                                        <span style="font-weight:700;">₱<?= number_format($downpay, 2) ?></span>
                                    </div>
                                    <?php if (!empty($row['reference_number'])): ?>
                                    <div class="info-item">
                                        <label>GCash Reference</label>
                                        <span><?= htmlspecialchars($row['reference_number'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                    <?php endif; ?>
                                    <div class="info-item">
                                        <label>Event Date</label>
                                        <span><?= htmlspecialchars(date('M j, Y', strtotime($row['event_date'])), ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                </div>

                                <?php if (!empty($row['receipt_image'])): ?>
                                    <img class="receipt-thumb"
                                         src="receipt.php?booking_id=<?= $rid ?>&amp;type=payment"
                                         alt="GCash Receipt"
                                         onclick="openLightbox(this.src)">
                                <?php else: ?>
                                    <div class="no-receipt">
                                        <i class="fas fa-image"></i>No receipt uploaded yet
                                    </div>
                                <?php endif; ?>

                                <?php if ($pstatus === 'pending verification'): ?>
                                    <?= $reference_warning($row['reference_number']) ?>
                                    <?php if (in_array($row['status'], ['Cancelled', 'Rejected'], true)): ?>
                                        <span class="status-note warn"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                                            This booking is <?= htmlspecialchars(strtolower($row['status']), ENT_QUOTES, 'UTF-8') ?>. Approving only records the payment; the booking does not come back.</span>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <div class="card-actions">
                                    <?php if ($pstatus === 'pending verification'): ?>
                                        <form method="POST" action="approve_payment.php" style="flex:1;">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                                            <input type="hidden" name="booking_id" value="<?= $rid ?>">
                                            <button type="submit" class="btn btn-approve"
                                                    onclick="return confirm('Approve payment for Booking #<?= $rid ?>?')">
                                                <i class="fas fa-check"></i> Approve
                                            </button>
                                        </form>
                                        <button class="btn btn-reject" onclick="openRejectModal(<?= $rid ?>, 'down')">
                                            <i class="fas fa-times"></i> Reject
                                        </button>
                                    <?php elseif ($pstatus === 'paid'): ?>
                                        <span class="status-note ok">
                                            <i class="fas fa-circle-check"></i> Payment verified
                                        </span>
                                    <?php else: ?>
                                        <span class="status-note wait">
                                            <i class="fas fa-hourglass-half"></i> Waiting for customer payment
                                        </span>
                                    <?php endif; ?>
                                </div>

                                <?php
                                    // ── Remaining balance (shown once the down payment is verified) ──
                                    $balStatus = strtolower(trim($row['balance_status'] ?? 'unpaid'));
                                    $balClass  = str_replace(' ', '-', $balStatus);
                                    $balDue    = booking_balance_due($row);
                                ?>
                                <?php if ($pstatus === 'paid' && $is_full_pay): ?>
                                    <hr style="border:0;border-top:1px solid var(--pm-border);margin:18px 0;">
                                    <span class="status-note ok">
                                        <i class="fas fa-circle-check"></i> Paid in full at booking — no balance due.
                                    </span>
                                <?php endif; ?>
                                <?php if ($pstatus === 'paid' && $balDue > 0):
                                ?>
                                <hr style="border:0;border-top:1px solid var(--pm-border);margin:18px 0;">
                                <h4 style="margin:0 0 10px;">Remaining Balance</h4>
                                <span class="pay-badge <?= htmlspecialchars($balClass, ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($row['balance_status'] ?? 'Unpaid', ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <div class="info-grid">
                                    <div class="info-item">
                                        <label>Balance Due</label>
                                        <span style="font-weight:700;">₱<?= number_format($balDue, 2) ?></span>
                                    </div>
                                    <div class="info-item">
                                        <label>Pay Before</label>
                                        <span><?= htmlspecialchars(balance_deadline_label($row['event_date']), ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                    <?php if (!empty($row['balance_reference_number'])): ?>
                                    <div class="info-item">
                                        <label>Balance Reference</label>
                                        <span><?= htmlspecialchars($row['balance_reference_number'], ENT_QUOTES, 'UTF-8') ?></span>
                                    </div>
                                    <?php endif; ?>
                                </div>

                                <?php if (!empty($row['balance_receipt_image'])): ?>
                                    <img class="receipt-thumb"
                                         src="receipt.php?booking_id=<?= $rid ?>&amp;type=balance"
                                         alt="Balance Receipt"
                                         onclick="openLightbox(this.src)">
                                <?php endif; ?>

                                <?= $balStatus === 'pending verification' ? $reference_warning($row['balance_reference_number']) : '' ?>

                                <div class="card-actions">
                                    <?php if ($balStatus === 'pending verification'): ?>
                                        <form method="POST" action="approve_balance_payment.php" style="flex:1;">
                                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
                                            <input type="hidden" name="booking_id" value="<?= $rid ?>">
                                            <button type="submit" class="btn btn-approve"
                                                    onclick="return confirm('Approve balance payment for Booking #<?= $rid ?>?')">
                                                <i class="fas fa-check"></i> Approve Balance
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-reject" onclick="openRejectModal(<?= $rid ?>, 'balance')">
                                            <i class="fas fa-times"></i> Reject
                                        </button>
                                    <?php elseif ($balStatus === 'paid'): ?>
                                        <span class="status-note ok">
                                            <i class="fas fa-circle-check"></i> Balance verified — fully paid
                                        </span>
                                    <?php else: ?>
                                        <span class="status-note wait">
                                            <i class="fas fa-hourglass-half"></i> Waiting for customer to pay balance
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <?php endif; ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </section>
            </div>
        <?php endif; ?>
    </main>
</div>

<!-- ═══ Reject modal ══════════════════════════════════════════════════════ -->
<div class="modal-overlay" id="rejectModal">
    <div class="modal-box">
        <h3><i class="fas fa-times-circle" style="color: var(--pm-danger, #d63847);margin-right:8px;"></i>Reject Payment</h3>
        <p style="opacity:.7;font-size:.9rem;margin-bottom:14px;">
            The customer will be notified and can re-submit their receipt.
        </p>
        <form method="POST" action="reject_payment.php" id="rejectForm">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token) ?>">
            <input type="hidden" name="booking_id" id="rejectBookingId">
            <textarea name="reject_reason" placeholder="Reason for rejection (optional)…"></textarea>
            <div class="modal-actions">
                <button type="button" class="btn btn-view" onclick="closeRejectModal()">Cancel</button>
                <button type="submit" class="btn btn-reject">Confirm Reject</button>
            </div>
        </form>
    </div>
</div>

<!-- ═══ Lightbox ══════════════════════════════════════════════════════════ -->
<div class="lightbox" id="lightbox" onclick="closeLightbox()">
    <button class="lightbox-close" onclick="closeLightbox()">&times;</button>
    <img id="lightboxImg" src="" alt="Receipt full view">
</div>

<script>
/* ── List <-> detail switching ──────────────────────────────────────────
   Every booking's detail is already rendered in the DOM (so all the
   PHP-driven forms/CSRF tokens work exactly as before); we just show/hide
   which one is visible instead of navigating anywhere. */
function pmSelectBooking(id) {
    document.querySelectorAll('.pm-detail-panel').forEach(p => p.classList.remove('active'));
    document.querySelectorAll('.pm-row').forEach(r => r.classList.remove('active'));

    const panel = document.getElementById('pm-detail-' + id);
    const row   = document.querySelector('.pm-row[data-id="' + id + '"]');
    if (panel) panel.classList.add('active');
    if (row)   row.classList.add('active');

    document.getElementById('pmLayout')?.classList.add('pm-mobile-detail-open');
    panel?.scrollTo?.(0, 0);
}

function pmBackToList() {
    document.getElementById('pmLayout')?.classList.remove('pm-mobile-detail-open');
}

/* ── Status filter tabs ─────────────────────────────────────────────── */
let pmCurrentFilter = 'all';

function pmFilter(status, btn) {
    pmCurrentFilter = status;
    document.querySelectorAll('.pm-tab-btn').forEach(b => b.classList.remove('active'));
    btn.classList.add('active');
    pmApplyFilters();
}

/* ── Live search across name / email / reference / service ───────────── */
const pmSearchInput = document.getElementById('pmSearch');
pmSearchInput?.addEventListener('input', pmApplyFilters);

function pmApplyFilters() {
    const q = (pmSearchInput?.value || '').trim().toLowerCase();
    const rows = document.querySelectorAll('.pm-row');
    let visibleCount = 0;
    let firstVisibleId = null;
    let activeStillVisible = false;

    rows.forEach(row => {
        const statusOk = pmCurrentFilter === 'all' || row.dataset.status === pmCurrentFilter;
        const searchOk = !q || (row.dataset.search || '').includes(q);
        const visible  = statusOk && searchOk;

        row.style.display = visible ? '' : 'none';
        if (visible) {
            visibleCount++;
            if (firstVisibleId === null) firstVisibleId = row.dataset.id;
            if (row.classList.contains('active')) activeStillVisible = true;
        }
    });

    const emptyState = document.getElementById('pmListEmpty');
    if (emptyState) emptyState.style.display = visibleCount === 0 ? 'block' : 'none';

    // If the currently open booking got filtered out, fall back to the
    // first still-visible one so the detail pane never shows a stale item.
    if (!activeStillVisible && firstVisibleId !== null) {
        pmSelectBooking(firstVisibleId);
    }
}

/* ── Reject modal ──────────────────────────────────────────────────────── */
function openRejectModal(id, type) {
    // 'down' -> reject the down-payment receipt, 'balance' -> the remaining-balance receipt
    document.getElementById('rejectForm').action =
        (type === 'balance') ? 'reject_balance_payment.php' : 'reject_payment.php';
    document.getElementById('rejectBookingId').value = id;
    document.getElementById('rejectModal').classList.add('open');
}
function closeRejectModal() {
    document.getElementById('rejectModal').classList.remove('open');
}

/* ── Lightbox ──────────────────────────────────────────────────────────── */
function openLightbox(src) {
    document.getElementById('lightboxImg').src = src;
    document.getElementById('lightbox').classList.add('open');
}
function closeLightbox() {
    document.getElementById('lightbox').classList.remove('open');
}

/* ── Mobile sidebar toggle ───────────────────────────────────────────── */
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