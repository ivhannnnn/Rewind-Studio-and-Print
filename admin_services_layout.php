<?php
/**
 * admin_services_layout.php — shared bootstrap + page chrome for the
 * Pricing and Services admin pages (admin_pricing.php, admin_services.php,
 * admin_service_edit.php, admin_section_edit.php).
 *
 * Usage:
 *   require __DIR__ . '/admin_services_layout.php';   // auth, CSRF, helpers
 *   ... handle POST ...
 *   svc_admin_page_start('Page title', 'Eyebrow');
 *   ... page body ...
 *   svc_admin_page_end();
 */

require_once __DIR__ . '/session_boot.php';
include __DIR__ . '/db.php';
require_once __DIR__ . '/pricing_helpers.php';

/* ── Auth guard ───────────────────────────────────────────────────────── */
if (!isset($_SESSION['admin']) || empty($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}

/* ── CSRF token ───────────────────────────────────────────────────────── */
if (empty($_SESSION['admin_csrf'])) {
    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
}

function svc_e($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

/** Stop unless the POST carries this session's admin CSRF token. */
function svc_check_csrf(string $backTo): void
{
    if (!hash_equals($_SESSION['admin_csrf'], (string) ($_POST['csrf_token'] ?? ''))) {
        svc_flash('error', 'Invalid request token. Please try again.');
        header("Location: $backTo");
        exit();
    }
}

function svc_flash(string $type, string $text): void
{
    $_SESSION['msg'] = ['type' => $type, 'text' => $text];
}

/** Amount typed by an admin → float, or null if it isn't a valid amount. */
function svc_parse_amount($raw): ?float
{
    $raw = str_replace(',', '', trim((string) $raw));
    if ($raw === '' || !is_numeric($raw)) {
        return null;
    }
    $v = (float) $raw;
    if ($v < 0 || $v > PRICING_MAX_AMOUNT) {
        return null;
    }
    return round($v, 2);
}

/** 'YYYY-MM-DD' → same string, '' → null, anything else → false. */
function svc_parse_date($raw)
{
    $raw = trim((string) $raw);
    if ($raw === '') {
        return null;
    }
    $d = DateTime::createFromFormat('Y-m-d', $raw);
    return ($d && $d->format('Y-m-d') === $raw) ? $raw : false;
}

/** Number for an <input type=number> without pointless ".00". */
function svc_input_amount($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    $v = (float) $v;
    return (floor($v) == $v) ? (string) (int) $v : number_format($v, 2, '.', '');
}

function svc_admin_page_start(string $title, string $eyebrow = 'Manage', string $active = 'services'): void
{
    global $conn;
    include __DIR__ . '/notify_counts.php';
    $admin_name = svc_e($_SESSION['admin']['full_name'] ?? 'Admin');
    $initial    = svc_e(strtoupper(substr($_SESSION['admin']['full_name'] ?? 'A', 0, 1)));
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= svc_e($title) ?> — Rewind Admin</title>
    <link rel="stylesheet" href="admin_dashboardv4.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .sv-intro { color: #6b6b73; font-size: .88rem; margin: 0 0 20px; max-width: 760px; line-height: 1.5; }
        .sv-card { background: #fff; border: 1px solid #e4e4e7; border-radius: 14px; padding: 18px 20px; margin-bottom: 18px; }
        .sv-card.dim { opacity: .65; }
        .sv-card h2 { font-size: 1rem; margin: 0; }
        .sv-card-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 10px; }
        .sv-sub { color: #8a8a93; font-size: .78rem; margin-top: 2px; }
        .sv-chip { display: inline-block; font-size: .7rem; font-weight: 700; padding: 2px 8px; border-radius: 20px; border: 1px solid #d4d4d8; color: #52525b; background: #fafafa; margin-left: 6px; vertical-align: middle; white-space: nowrap; }
        .sv-chip.warn { border-color: #f59e0b; color: #92400e; background: #fffbeb; }
        .sv-chip.ok { border-color: #10b981; color: #065f46; background: #ecfdf5; }
        .sv-chip.off { border-color: #a1a1aa; color: #3f3f46; background: #f4f4f5; }
        .sv-table { width: 100%; border-collapse: collapse; font-size: .88rem; }
        .sv-table th { text-align: left; font-size: .72rem; text-transform: uppercase; letter-spacing: .04em; color: #8a8a93; padding: 6px 8px; border-bottom: 1px solid #e4e4e7; }
        .sv-table td { padding: 10px 8px; border-top: 1px solid #f0f0f2; vertical-align: middle; }
        .sv-table tr.dim td { color: #a1a1aa; }
        .sv-table .sv-name { font-weight: 600; }
        .sv-price s { color: #a1a1aa; font-weight: 400; margin-right: 4px; }
        .sv-actions { display: flex; gap: 4px; flex-wrap: wrap; justify-content: flex-end; }
        .sv-actions form { margin: 0; }
        .sv-icon-btn { display: inline-flex; align-items: center; justify-content: center; gap: 5px; min-width: 32px; height: 32px; padding: 0 9px; border-radius: 8px; border: 1px solid #d4d4d8; background: #fff; color: #18181b; cursor: pointer; font: inherit; font-size: .8rem; text-decoration: none; }
        .sv-icon-btn:hover { border-color: #18181b; }
        .sv-icon-btn.danger:hover { border-color: #b91c1c; color: #b91c1c; }
        .sv-icon-btn[disabled] { opacity: .35; cursor: default; }
        /* theme.css paints every submit button black; keep the small list buttons plain. */
        button.sv-icon-btn[type="submit"] {
            background: #fff !important; color: #18181b !important; border: 1px solid #d4d4d8 !important;
            border-radius: 8px !important; font-weight: 400; box-shadow: none !important; transform: none !important;
        }
        button.sv-icon-btn[type="submit"]::before { display: none; }
        button.sv-icon-btn[type="submit"]:hover:not([disabled]) { border-color: #18181b !important; }
        button.sv-icon-btn.danger[type="submit"]:hover:not([disabled]) { border-color: #b91c1c !important; color: #b91c1c !important; }
        .sv-toolbar { display: flex; gap: 10px; flex-wrap: wrap; margin: 0 0 18px; }
        .sv-tabs { display: flex; gap: 8px; margin: 26px 0 12px; align-items: center; }
        .sv-tabs h2 { font-size: 1.05rem; margin: 0; }
        .sv-empty { color: #8a8a93; font-size: .85rem; padding: 8px 0; }
        .sv-form { display: grid; gap: 16px; max-width: 860px; }
        .sv-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px 18px; }
        .sv-grid.three { grid-template-columns: 1fr 1fr 1fr; }
        .sv-field label { display: block; font-weight: 600; font-size: .85rem; margin-bottom: 5px; }
        .sv-field small { display: block; color: #8a8a93; font-size: .76rem; margin-top: 4px; line-height: 1.4; }
        .sv-field input[type=text], .sv-field input[type=number], .sv-field input[type=date], .sv-field select, .sv-field textarea {
            width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1px solid #d4d4d8; border-radius: 10px; font: inherit; background: #fff;
        }
        .sv-field textarea { min-height: 90px; resize: vertical; }
        .sv-field input:focus, .sv-field select:focus, .sv-field textarea:focus { outline: 2px solid #1a1a1a; outline-offset: 1px; }
        .sv-check { display: flex; gap: 8px; align-items: center; font-weight: 600; font-size: .88rem; }
        .sv-req { color: #b91c1c; }
        .sv-form-actions { display: flex; gap: 10px; justify-content: flex-end; position: sticky; bottom: 0; background: linear-gradient(transparent, #f6f6f7 30%); padding: 16px 0 6px; }
        .sv-rate-row { display: grid; grid-template-columns: 1fr 180px auto; gap: 14px; align-items: center; }
        .sv-money { position: relative; }
        .sv-money span { position: absolute; left: 12px; top: 50%; transform: translateY(-50%); color: #6b6b73; font-weight: 600; pointer-events: none; }
        .sv-money input { text-align: right; width: 100%; box-sizing: border-box; padding: 10px 12px; border: 1px solid #d4d4d8; border-radius: 10px; font: inherit; }
        @media (max-width: 720px) {
            .sv-grid, .sv-grid.three, .sv-rate-row { grid-template-columns: 1fr; }
            .sv-table thead { display: none; }
            .sv-table tr { display: block; border-top: 1px solid #f0f0f2; padding: 8px 0; }
            .sv-table td { display: block; border: 0; padding: 3px 0; }
            .sv-actions { justify-content: flex-start; }
        }
    </style>
</head>
<body>

<div class="admin-layout">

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
                <span class="badge" data-badge="pending_bookings"<?= $pending_bookings > 0 ? '' : ' hidden' ?>><?= $pending_bookings ?></span>
            </a>
            <a href="admin_payments.php">
                <i class="fas fa-credit-card" aria-hidden="true"></i><span>Payments</span>
                <span class="badge" data-badge="pending_payments"<?= $pending_payments > 0 ? '' : ' hidden' ?>><?= $pending_payments ?></span>
            </a>
            <a href="admin_messages.php">
                <i class="fas fa-envelope" aria-hidden="true"></i><span>Messages</span>
                <span class="badge" data-badge="unread_messages"<?= $unread_messages > 0 ? '' : ' hidden' ?>><?= $unread_messages ?></span>
            </a>
            <a href="admin_users.php">
                <i class="fas fa-users" aria-hidden="true"></i><span>Users</span>
                <span class="badge" data-badge="new_users_count"<?= $new_users_count > 0 ? '' : ' hidden' ?>><?= $new_users_count ?></span>
            </a>
            <a href="admin_sales_report.php"><i class="fas fa-chart-pie" aria-hidden="true"></i><span>Sales Report</span></a>
            <a href="admin_pricing.php"<?= $active === 'pricing' ? ' class="active"' : '' ?>><i class="fas fa-tags" aria-hidden="true"></i><span>Pricing</span></a>
            <a href="admin_services.php"<?= $active === 'services' ? ' class="active"' : '' ?>><i class="fas fa-box-open" aria-hidden="true"></i><span>Services</span></a>
            <a href="admin_contact_messages.php">
                <i class="fas fa-headset" aria-hidden="true"></i><span>Customer Service</span>
                <span class="badge" data-badge="new_contact_count"<?= $new_contact_count > 0 ? '' : ' hidden' ?>><?= $new_contact_count ?></span>
            </a>
            <a href="logout.php" class="nav-logout"><i class="fas fa-right-from-bracket" aria-hidden="true"></i><span>Log Out</span></a>
        </nav>
    </aside>

    <main class="main">

        <div class="topbar">
            <div class="topbar-left">
                <button class="sidebar-toggle" id="sidebarToggle" aria-label="Toggle navigation" aria-expanded="false">
                    <i class="fas fa-bars" aria-hidden="true"></i>
                </button>
                <div>
                    <p class="topbar-eyebrow"><?= svc_e($eyebrow) ?></p>
                    <h1 class="topbar-title"><?= svc_e($title) ?></h1>
                </div>
            </div>
            <div class="admin-chip">
                <div class="admin-avatar" aria-hidden="true"><?= $initial ?></div>
                <span><?= $admin_name ?></span>
            </div>
        </div>

        <?php if (isset($_SESSION['msg'])): ?>
            <?php $msg = $_SESSION['msg']; unset($_SESSION['msg']); ?>
            <div class="alert alert-<?= svc_e($msg['type']) ?>" role="alert" aria-live="polite" style="margin-bottom:18px;">
                <i class="fas <?= $msg['type'] === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>" aria-hidden="true"></i>
                <?= svc_e($msg['text']) ?>
            </div>
        <?php endif; ?>
    <?php
}

function svc_admin_page_end(string $extraJs = ''): void
{
    ?>
    </main>
</div>

<script>
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});
document.querySelectorAll('form[data-confirm]').forEach((f) => {
    f.addEventListener('submit', (e) => {
        if (!window.confirm(f.dataset.confirm)) e.preventDefault();
    });
});
<?= $extraJs ?>
</script>
<script src="realtime-poll.js"></script>
<script>
/* Badges only — never auto-reload these pages, or unsaved edits would be lost. */
startRealtimePoll([]);
</script>
</body>
</html>
    <?php
}
