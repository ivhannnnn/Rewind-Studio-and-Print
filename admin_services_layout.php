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
require_once __DIR__ . '/admin_session.php';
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
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= svc_e($title) ?> — Rewind Admin</title>
    <link rel="stylesheet" href="admin_dashboardv4.css?v=<?= @filemtime(__DIR__ . '/admin_dashboardv4.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        /* Services & Pricing admin — glass design, matched to theme.css tokens
           (--glass-bg, --glass-blur, --glass-border, --radius-*, --accent). */
        .sv-intro {
            color: var(--text-secondary, #2b2b2b); font-size: .88rem; margin: 0 0 20px; max-width: 780px; line-height: 1.6;
            padding: 14px 18px; border-radius: var(--radius-md, 16px);
            background: var(--glass-bg, rgba(255,255,255,.55));
            backdrop-filter: var(--glass-blur, blur(26px)); -webkit-backdrop-filter: var(--glass-blur, blur(26px));
            border: 1px solid var(--glass-border, rgba(10,10,10,.12)); box-shadow: var(--shadow-sm);
        }

        /* Glass card */
        .sv-card {
            position: relative;
            background: var(--glass-bg, rgba(255,255,255,.55));
            backdrop-filter: var(--glass-blur, blur(26px)); -webkit-backdrop-filter: var(--glass-blur, blur(26px));
            border: 1px solid var(--glass-border, rgba(10,10,10,.12));
            border-radius: var(--radius-lg, 24px);
            box-shadow: var(--shadow-sm), inset 0 1px 0 rgba(255,255,255,.65);
            padding: 20px 22px; margin-bottom: 18px;
            transition: box-shadow .35s var(--ease-out), border-color .35s var(--ease-out);
            animation: fadeInUp .5s var(--ease-out) both;
        }
        .sv-card:hover, .sv-card:focus-within { box-shadow: var(--shadow-glow), inset 0 1px 0 rgba(255,255,255,.65); border-color: var(--accent-glow, rgba(138,141,145,.45)); }
        .sv-card.dim { opacity: .62; }
        .sv-card.sv-card--feature { background: var(--glass-bg-strong, rgba(255,255,255,.75)); border-left: 3px solid var(--ink, #0a0a0a); }
        .sv-card h2 { font-family: var(--font-display); font-size: 1rem; margin: 0; display: flex; align-items: center; flex-wrap: wrap; gap: 6px 8px; }
        .sv-card h2 > i { width: 30px; height: 30px; border-radius: 10px; display: inline-flex; align-items: center; justify-content: center; font-size: .85rem; background: rgba(255,255,255,.7); border: 1px solid var(--glass-border); }
        .sv-card-head { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 12px; padding-bottom: 12px; border-bottom: 1px solid var(--glass-border, rgba(10,10,10,.12)); }
        .sv-sub { color: var(--text-tertiary, #55555a); font-size: .78rem; margin-top: 2px; }

        /* Drop-down sections (admin_services.php) */
        .sv-section { margin-bottom: -10px; }
        .sv-section .sv-card-head { cursor: pointer; margin-bottom: 0; padding-bottom: 0; border-bottom-color: transparent; transition: padding .3s var(--ease-out), margin .3s var(--ease-out), border-color .3s var(--ease-out); }
        .sv-section.open .sv-card-head { margin-bottom: 12px; padding-bottom: 12px; border-bottom-color: var(--glass-border, rgba(10,10,10,.12)); }
        .sv-toggle { display: inline-flex; align-items: center; gap: 10px; padding: 0; border: 0; background: none; color: inherit; font: inherit; text-align: left; cursor: pointer; }
        .sv-toggle i { width: 28px; height: 28px; flex-shrink: 0; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; font-size: .72rem; background: rgba(255,255,255,.6); border: 1px solid var(--glass-border); transition: transform .3s var(--ease-out); }
        .sv-section.open .sv-toggle i { transform: rotate(180deg); }
        .sv-section .sv-card-head .sv-sub { margin-left: 38px; }
        .sv-body { display: grid; grid-template-rows: 0fr; visibility: hidden; transition: grid-template-rows .3s var(--ease-out), visibility .3s; }
        .sv-body > div { min-height: 0; overflow: hidden; }
        .sv-section.open .sv-body { grid-template-rows: 1fr; visibility: visible; }
        form > .sv-section { margin-bottom: 18px; }
        form > .sv-section .sv-body > div { margin: 0 -12px; padding: 0 12px; }   /* room for the row highlight */
        .sv-section:not(.changed) .sv-changed { display: none; }
        @media (prefers-reduced-motion: reduce) { .sv-section .sv-card-head, .sv-toggle i, .sv-body { transition: none; } }

        /* Chips */
        .sv-chip { display: inline-flex; align-items: center; font-size: .68rem; font-weight: 700; letter-spacing: .02em; text-transform: uppercase; padding: 3px 10px; border-radius: var(--radius-pill, 999px); border: 1px solid var(--glass-border); color: #2b2b2b; background: rgba(255,255,255,.7); backdrop-filter: blur(6px); margin-left: 4px; vertical-align: middle; white-space: nowrap; }
        .sv-chip.warn { border-color: rgba(180,83,9,.3);  color: var(--warning, #b45309); background: var(--warning-bg, #fef3e2); }
        .sv-chip.ok   { border-color: rgba(15,157,92,.3); color: var(--success, #0f9d5c); background: var(--success-bg, #e6f7ee); }
        .sv-chip.off  { border-color: rgba(10,10,10,.15); color: #55555a; background: rgba(240,240,242,.8); }

        /* Table */
        .sv-table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: .88rem; }
        .sv-table th { text-align: left; font-size: .7rem; text-transform: uppercase; letter-spacing: .06em; color: var(--text-tertiary, #55555a); padding: 8px 10px; border-bottom: 1px solid var(--glass-border); background: transparent; }
        .sv-table td { padding: 12px 10px; border-top: 1px solid rgba(10,10,10,.06); vertical-align: middle; background: transparent; }
        .sv-table tbody tr { transition: background .2s var(--ease-out); }
        .sv-table tbody tr:hover td { background: rgba(255,255,255,.55); }
        .sv-table tbody tr:hover td:first-child { border-radius: 12px 0 0 12px; }
        .sv-table tbody tr:hover td:last-child  { border-radius: 0 12px 12px 0; }
        .sv-table tr.dim td { color: #8a8a93; }
        .sv-table .sv-name { font-weight: 600; }
        .sv-price { white-space: nowrap; font-variant-numeric: tabular-nums; }
        .sv-price s { color: #8a8a93; font-weight: 400; margin-right: 6px; }

        /* Small glass icon buttons */
        .sv-actions { display: flex; gap: 5px; flex-wrap: wrap; justify-content: flex-end; }
        .sv-actions form { margin: 0; }
        .sv-icon-btn,
        button.sv-icon-btn[type="submit"] {
            display: inline-flex; align-items: center; justify-content: center; gap: 5px;
            min-width: 34px; height: 34px; padding: 0 10px;
            border-radius: var(--radius-pill, 999px) !important;
            border: 1px solid var(--glass-border) !important;
            background: rgba(255,255,255,.6) !important; color: #0a0a0a !important;
            backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px);
            cursor: pointer; font: inherit; font-size: .8rem; font-weight: 600; text-decoration: none;
            box-shadow: none !important; transform: none !important;
            transition: background .2s var(--ease-out), border-color .2s var(--ease-out), color .2s var(--ease-out), box-shadow .2s var(--ease-out) !important;
        }
        button.sv-icon-btn[type="submit"]::before { display: none; }
        .sv-icon-btn:hover:not([disabled]),
        button.sv-icon-btn[type="submit"]:hover:not([disabled]) { background: #0a0a0a !important; color: #fff !important; border-color: #0a0a0a !important; box-shadow: var(--shadow-glow) !important; }
        .sv-icon-btn.danger:hover:not([disabled]),
        button.sv-icon-btn.danger[type="submit"]:hover:not([disabled]) { background: var(--danger, #e0374b) !important; border-color: var(--danger, #e0374b) !important; color: #fff !important; }
        .sv-icon-btn[disabled] { opacity: .35; cursor: default; }

        .sv-toolbar { display: flex; gap: 10px; flex-wrap: wrap; margin: 0 0 18px; }
        .sv-toolbar .btn, .sv-form-actions .btn, .sv-form-actions .btn-danger { padding: 11px 22px; text-decoration: none; display: inline-flex; align-items: center; gap: 8px; }
        .sv-tabs { display: flex; gap: 8px; margin: 28px 0 14px; align-items: center; }
        .sv-tabs h2 { font-family: var(--font-display); font-size: 1.05rem; margin: 0; display: inline-flex; align-items: center; gap: 10px; padding: 8px 18px 8px 8px; border-radius: var(--radius-pill, 999px); background: var(--glass-bg-strong, rgba(255,255,255,.75)); backdrop-filter: var(--glass-blur); -webkit-backdrop-filter: var(--glass-blur); border: 1px solid var(--glass-border); box-shadow: var(--shadow-sm); }
        .sv-tabs h2 i { width: 32px; height: 32px; border-radius: 50%; display: inline-flex; align-items: center; justify-content: center; background: #0a0a0a; color: #fff; font-size: .85rem; }
        .sv-empty { color: var(--text-tertiary, #55555a); font-size: .85rem; padding: 10px 0; }

        /* Glass form */
        .sv-form { display: grid; gap: 16px; max-width: 880px; }
        .sv-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 14px 18px; }
        .sv-grid.three { grid-template-columns: 1fr 1fr 1fr; }
        .sv-field label { display: block; font-weight: 600; font-size: .84rem; margin-bottom: 6px; color: #0a0a0a; }
        .sv-field small { display: block; color: var(--text-tertiary, #55555a); font-size: .76rem; margin-top: 5px; line-height: 1.45; }
        .sv-field input[type=text], .sv-field input[type=number], .sv-field input[type=date],
        .sv-field select, .sv-field textarea, .sv-money input {
            width: 100%; box-sizing: border-box; padding: 11px 14px; font: inherit; color: #0a0a0a;
            background: rgba(255,255,255,.5);
            backdrop-filter: blur(10px); -webkit-backdrop-filter: blur(10px);
            border: 1px solid rgba(10,10,10,.16); border-radius: 12px;
            box-shadow: inset 0 1px 2px rgba(0,0,0,.04), inset 0 1px 0 rgba(255,255,255,.6);
            transition: border-color .25s var(--ease-out), box-shadow .25s var(--ease-out), background .25s var(--ease-out);
        }
        .sv-field input:hover, .sv-field select:hover, .sv-field textarea:hover, .sv-money input:hover { background: rgba(255,255,255,.68); border-color: rgba(10,10,10,.28); }
        .sv-field input:focus, .sv-field select:focus, .sv-field textarea:focus, .sv-money input:focus {
            outline: none; background: rgba(255,255,255,.88); border-color: var(--accent, #8a8d91);
            box-shadow: 0 0 0 4px var(--accent-glow-soft, rgba(138,141,145,.18));
        }
        .sv-field input::placeholder, .sv-field textarea::placeholder { color: #8a8a93; }
        .sv-field textarea { min-height: 90px; resize: vertical; line-height: 1.5; }
        .sv-check { display: flex; gap: 10px; align-items: center; font-weight: 600; font-size: .88rem; padding: 10px 14px; border-radius: 12px; background: rgba(255,255,255,.45); border: 1px solid var(--glass-border); cursor: pointer; width: fit-content; }
        .sv-check input[type=checkbox] { width: 18px; height: 18px; accent-color: #0a0a0a; }
        .sv-req { color: var(--danger, #e0374b); }

        /* Floating glass save bar */
        .sv-form-actions {
            display: flex; gap: 10px; justify-content: flex-end; align-items: center;
            position: sticky; bottom: 14px; z-index: 5;
            padding: 12px 14px; margin-top: 4px; border-radius: var(--radius-pill, 999px);
            background: var(--glass-bg-strong, rgba(255,255,255,.75));
            backdrop-filter: var(--glass-blur, blur(26px)); -webkit-backdrop-filter: var(--glass-blur, blur(26px));
            border: 1px solid var(--glass-border); box-shadow: var(--shadow-md);
        }
        .sv-form-actions .btn-danger { background: transparent !important; color: #0a0a0a !important; border: 1.5px solid rgba(10,10,10,.25) !important; }
        .sv-form-actions .btn-danger:hover { border-color: var(--danger, #e0374b) !important; color: var(--danger, #e0374b) !important; }

        /* Pricing rows */
        .sv-rate-row { display: grid; grid-template-columns: 1fr 190px auto; gap: 14px; align-items: center; }
        .sv-price-row { padding: 12px 12px; margin: 0 -12px; border-top: 1px solid rgba(10,10,10,.06); border-radius: 14px; transition: background .2s var(--ease-out); }
        .sv-price-row:first-of-type { border-top: 0; }
        .sv-price-row:hover, .sv-price-row:focus-within { background: rgba(255,255,255,.5); }
        .sv-money { position: relative; }
        .sv-money::before { content: '₱'; position: absolute; left: 14px; top: 50%; transform: translateY(-50%); color: #55555a; font-weight: 700; pointer-events: none; z-index: 1; }
        .sv-money input { text-align: right; font-weight: 600; font-variant-numeric: tabular-nums; padding-left: 30px; }
        .sv-money span { display: none; }

        @media (max-width: 720px) {
            .sv-grid, .sv-grid.three, .sv-rate-row { grid-template-columns: 1fr; }
            .sv-table thead { display: none; }
            .sv-table tr { display: block; border-top: 1px solid rgba(10,10,10,.06); padding: 8px 0; }
            .sv-table td { display: block; border: 0; padding: 3px 0; }
            .sv-actions { justify-content: flex-start; }
            .sv-form-actions { border-radius: var(--radius-md, 16px); }
        }
        @supports not ((backdrop-filter: blur(1px)) or (-webkit-backdrop-filter: blur(1px))) {
            .sv-card, .sv-intro, .sv-form-actions, .sv-tabs h2 { background: rgba(255,255,255,.92); }
        }
    </style>
    <noscript><style>.sv-body { grid-template-rows: 1fr; visibility: visible; }</style></noscript>
</head>
<body>

<div class="admin-layout">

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

/**
 * Script for the drop-down sections (.sv-section) on the Services and Pricing
 * pages. Saving or moving something reloads the page, so the open sections
 * are remembered for this browser tab.
 */
function svc_sections_js(): string
{
    return <<<'JS'
(() => {
    const KEY = 'sv_open:' + location.pathname, SKIP = 'sv_skip_anchor';
    const read = (k) => { try { return sessionStorage.getItem(k); } catch (e) { return null; } };
    const save = (k, v) => { try { sessionStorage.setItem(k, v); } catch (e) { /* storage blocked */ } };
    const sections = [...document.querySelectorAll('.sv-section')];
    const setOpen = (sec, open) => {
        sec.classList.toggle('open', open);
        sec.querySelector('.sv-toggle').setAttribute('aria-expanded', open);
    };
    const remember = () => save(KEY, sections.filter((s) => s.classList.contains('open')).map((s) => s.id).join(' '));

    const open = (read(KEY) || '').split(' ');
    // Coming back from adding or editing a service: open its section. Not after
    // moving or hiding a whole section, which should stay as it was.
    if (read(SKIP) !== '1') open.push(location.hash.slice(1));
    save(SKIP, '');

    sections.forEach((sec) => {
        const head = sec.querySelector('.sv-card-head');
        setOpen(sec, open.includes(sec.id));
        head.addEventListener('click', (e) => {
            if (e.target.closest('.sv-actions')) return;
            setOpen(sec, !sec.classList.contains('open'));
            remember();
        });
        head.addEventListener('submit', () => save(SKIP, '1'));
    });
    remember();
})();
JS;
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
<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>
/* Badges only — never auto-reload these pages, or unsaved edits would be lost. */
startRealtimePoll([]);
</script>
</body>
</html>
    <?php
}
