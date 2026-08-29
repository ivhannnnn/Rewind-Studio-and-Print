<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
/* ── Auth guard ───────────────────────────────────────────────────────── */
if (!isset($_SESSION['admin']) || empty($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}
$admin_name = htmlspecialchars($_SESSION['admin']['full_name'], ENT_QUOTES, 'UTF-8');
/* ── Sidebar notification badges ($pending_bookings, $unread_messages,
   $new_contact_count) ─────────────────────────────────────────────────── */
include __DIR__ . "/notify_counts.php";
/* ── Which month are we looking at? ──────────────────────────────────────
   Accepts ?month=YYYY-MM. Falls back to the current month on anything
   malformed so a bad query string can't throw a date error. */
$month_param = $_GET['month'] ?? date('Y-m');
if (!preg_match('/^\d{4}-\d{2}$/', $month_param)) {
    $month_param = date('Y-m');
}
$first_of_month = $month_param . '-01';
$ts_first        = strtotime($first_of_month);
if ($ts_first === false) {
    $first_of_month = date('Y-m-01');
    $ts_first       = strtotime($first_of_month);
}
$days_in_month = (int) date('t', $ts_first);
$last_of_month = date('Y-m-t', $ts_first);
$month_label   = date('F Y', $ts_first);
$prev_month    = date('Y-m', strtotime('-1 month', $ts_first));
$next_month    = date('Y-m', strtotime('+1 month', $ts_first));
$is_current_month = ($month_param === date('Y-m'));
$year_start    = date('Y-01-01', $ts_first);
/* ── What counts as "revenue"? ───────────────────────────────────────────
   Paid       -> payment_status = 'Paid'                (money actually verified)
   Completed  -> status = 'Completed'                    (job fully delivered)
   All        -> every booking in range, no filter       (pipeline / booked value) */
$rev_mode = $_GET['rev'] ?? 'paid';
if (!in_array($rev_mode, ['paid', 'completed', 'all'], true)) {
    $rev_mode = 'paid';
}
$rev_labels = [
    'paid'      => 'Paid Bookings',
    'completed' => 'Completed Bookings',
    'all'       => 'All Bookings',
];
function counts_as_revenue(string $mode, array $row): bool {
    if ($mode === 'all') return true;
    if ($mode === 'paid') return strtolower(trim($row['payment_status'] ?? '')) === 'paid';
    if ($mode === 'completed') return strtolower(trim($row['status'] ?? '')) === 'completed';
    return false;
}
/* ── Pull every booking whose event falls in the selected month ─────────── */
$stmt = $conn->prepare("
    SELECT b.*, u.full_name, u.email
    FROM   bookings b
    JOIN   users    u ON b.user_id = u.id
    WHERE  b.event_date BETWEEN ? AND ?
    ORDER  BY b.event_date ASC, b.event_time ASC
");
$stmt->bind_param('ss', $first_of_month, $last_of_month);
$stmt->execute();
$month_rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
/* ── Bucket revenue per calendar day + build running totals ─────────────── */
$day_revenue = array_fill(1, $days_in_month, 0.0);
$day_count   = array_fill(1, $days_in_month, 0);
$total_revenue   = 0.0;
$total_down      = 0.0;
$counted_bookings = 0;
$all_bookings_in_month = count($month_rows);
foreach ($month_rows as $row) {
    $day = (int) date('j', strtotime($row['event_date']));
    if (counts_as_revenue($rev_mode, $row)) {
        $price = (float) $row['package_price'];
        $down  = (float) $row['down_payment'];
        $day_revenue[$day] += $price;
        $day_count[$day]   += 1;
        $total_revenue     += $price;
        $total_down        += $down;
        $counted_bookings  += 1;
    }
}
$avg_sale = $counted_bookings > 0 ? $total_revenue / $counted_bookings : 0.0;
/* ── Previous month, for the trend indicator ─────────────────────────────── */
$prev_first = $prev_month . '-01';
$prev_last  = date('Y-m-t', strtotime($prev_first));
$prev_stmt  = $conn->prepare("
    SELECT b.package_price, b.payment_status, b.status
    FROM   bookings b
    WHERE  b.event_date BETWEEN ? AND ?
");
$prev_stmt->bind_param('ss', $prev_first, $prev_last);
$prev_stmt->execute();
$prev_rows = $prev_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$prev_revenue = 0.0;
foreach ($prev_rows as $row) {
    if (counts_as_revenue($rev_mode, $row)) {
        $prev_revenue += (float) $row['package_price'];
    }
}
$trend_pct = null;
if ($prev_revenue > 0) {
    $trend_pct = (($total_revenue - $prev_revenue) / $prev_revenue) * 100;
} elseif ($total_revenue > 0) {
    $trend_pct = 100.0; // went from nothing to something
}
/* ── Year-to-date total (Jan 1 of the viewed year through end of month) ──── */
$ytd_stmt = $conn->prepare("
    SELECT b.package_price, b.payment_status, b.status
    FROM   bookings b
    WHERE  b.event_date BETWEEN ? AND ?
");
$ytd_stmt->bind_param('ss', $year_start, $last_of_month);
$ytd_stmt->execute();
$ytd_rows = $ytd_stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$ytd_revenue = 0.0;
foreach ($ytd_rows as $row) {
    if (counts_as_revenue($rev_mode, $row)) {
        $ytd_revenue += (float) $row['package_price'];
    }
}
/* ── Calendar grid math ───────────────────────────────────────────────────
   PHP's 'w' is 0 (Sun) .. 6 (Sat) — used to pad the first week. */
$leading_blanks = (int) date('w', $ts_first);
$today_day = $is_current_month ? (int) date('j') : 0;
$printed_at = date('F j, Y · g:i A');
$peso = fn($n) => '₱' . number_format((float) $n, 2);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<link rel="stylesheet" href="theme.css">
    <meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Sales Report — Rewind Admin</title>
<link rel="stylesheet" href="admin_dashboardv4.css">
<link rel="stylesheet"
      href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    /* ═══ Toolbar: month nav + revenue-mode filter ═══ */
    .report-toolbar {
        display: flex;
        flex-wrap: wrap;
        gap: 16px;
        align-items: flex-end;
        background: #ffffff;
        backdrop-filter: var(--blur);
        -webkit-backdrop-filter: var(--blur);
        border: 1px solid #000000;
        border-top: 2px solid #000000;
        border-radius: var(--radius-md);
        box-shadow: 0 1px 3px rgba(0,0,0,0.15);
        padding: 18px 22px;
        margin-bottom: 22px;
    }
    .field label {
        display: block;
        font-size: 0.7rem;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #000000;
        font-weight: 600;
        margin-bottom: 6px;
    }
    .field select, .field input[type="month"] {
        padding: 9px 12px;
        border-radius: var(--radius-sm);
        border: 1px solid #000000;
        background: #ffffff;
        color: #000000;
        font-family: 'Inter', sans-serif;
        font-size: 0.85rem;
    }
    .field select:focus, .field input:focus { outline: 2px solid var(--gold); outline-offset: 1px; }
    .month-nav { display: flex; align-items: center; gap: 10px; }
    .month-nav .nav-arrow {
        width: 38px; height: 38px; border-radius: 50%;
        display: flex; align-items: center; justify-content: center;
        background: #ffffff; border: 1px solid #000000;
        color: #000000; transition: border-color .2s, color .2s;
    }
    .month-nav .nav-arrow:hover { border-color: #000000; color: #000000; }
    .month-nav .month-title {
        font-family: 'Poppins', serif;
        font-size: 1.1rem;
        color: #000000;
        min-width: 150px;
        text-align: center;
    }
    .btn-gold  { background: #ffffff; color: #000000; }
    .btn-ghost { background: #ffffff; color: #000000; border: 1px solid #000000; }
    /* ═══ Trend chip ═══ */
    .trend-chip {
        display: inline-flex; align-items: center; gap: 5px;
        font-size: 0.78rem; font-weight: 700; padding: 3px 10px;
        border-radius: 30px; margin-top: 4px;
    }
    .trend-up   { color: #000000; background: #ffffff; border: 1px solid #000000; }
    .trend-down { color: #000000;   background: #ffffff; border: 1px solid #000000; }
    .trend-flat { color: #000000;   background: #ffffff; border: 1px solid #000000; }
    /* ═══ Calendar ═══ */
    .cal-shell {
        background: #ffffff;
        backdrop-filter: var(--blur);
        -webkit-backdrop-filter: var(--blur);
        border: 1px solid #000000;
        border-top: 2px solid #000000;
        border-radius: var(--radius-md);
        box-shadow: 0 1px 3px rgba(0,0,0,0.15);
        padding: 22px;
        margin-bottom: 24px;
    }
    .cal-weekdays, .cal-grid {
        display: grid;
        grid-template-columns: repeat(7, minmax(0, 1fr));
        gap: 8px;
        width: 100%;
    }
    .cal-weekdays {
        margin-bottom: 8px;
    }
    .cal-weekdays span {
        text-align: center;
        font-size: 0.7rem;
        letter-spacing: 0.08em;
        text-transform: uppercase;
        color: #000000;
        font-weight: 700;
    }
    .cal-cell {
        min-height: 78px;
        min-width: 0;
        border-radius: var(--radius-sm);
        border: 1px solid #000000;
        background: #ffffff;
        padding: 8px 9px;
        display: flex;
        flex-direction: column;
        gap: 4px;
        overflow: hidden;
        box-sizing: border-box;
    }
    .cal-cell.blank { background: #ffffff; border-color: #000000; }
    .cal-cell.today { border-color: #000000; box-shadow: 0 1px 3px rgba(0,0,0,0.15); }
    .cal-cell.has-revenue {
        background: #ffffff;
        border-color: #000000;
    }
    .cal-day-num {
        font-size: 0.78rem;
        font-weight: 700;
        color: #000000;
    }
    .cal-cell.today .cal-day-num { color: #000000; }
    .cal-amount {
        font-size: 0.76rem;
        font-weight: 700;
        color: #000000;
        line-height: 1.15;
        overflow-wrap: break-word;
        word-break: break-word;
    }
    .cal-booking-count {
        font-size: 0.65rem;
        color: #000000;
        overflow-wrap: break-word;
    }
    @media (max-width: 480px) {
        .cal-shell { padding: 14px 8px; }
        .cal-weekdays, .cal-grid { gap: 4px; }
        .cal-weekdays span { font-size: 0.58rem; letter-spacing: 0.02em; }
        .cal-cell { min-height: 56px; padding: 5px 4px; gap: 2px; }
        .cal-day-num { font-size: 0.68rem; }
        .cal-amount { font-size: 0.58rem; }
        .cal-booking-count { font-size: 0.5rem; }
    }
    /* ═══ Table ═══ */
    .table-shell {
        background: #ffffff;
        backdrop-filter: var(--blur);
        -webkit-backdrop-filter: var(--blur);
        border: 1px solid #000000;
        border-top: 2px solid #000000;
        border-radius: var(--radius-md);
        box-shadow: 0 1px 3px rgba(0,0,0,0.15);
        padding: 22px;
        overflow-x: auto;
    }
    table.sales-table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
    table.sales-table th, table.sales-table td {
        padding: 10px 12px;
        text-align: left;
        border-bottom: 1px solid #000000;
        white-space: nowrap;
    }
    table.sales-table th {
        font-size: 0.7rem;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        color: #000000;
        font-weight: 700;
    }
    table.sales-table tbody tr.not-counted { opacity: 0.45; }
    table.sales-table tfoot td {
        font-weight: 700;
        border-top: 2px solid #000000;
        border-bottom: none;
        color: #000000;
    }
    .pill {
        display: inline-block;
        padding: 3px 12px;
        border-radius: 30px;
        border: 1px solid;
        font-size: 0.66rem;
        font-weight: 700;
        letter-spacing: 0.03em;
        text-transform: uppercase;
        white-space: nowrap;
    }
    .pill-pending   { color: #000000; border-color: #000000; background: #ffffff; }
    .pill-approved,
    .pill-confirmed,
    .pill-paid      { color: #000000;  border-color: #000000;  background: #ffffff; }
    .pill-completed { color: #000000;   border-color: #000000;  background: #ffffff; }
    .pill-rejected,
    .pill-unpaid    { color: #000000;    border-color: #000000; background: #ffffff; }
    .empty-state {
        text-align: center;
        padding: 50px 20px;
        color: #000000;
        font-size: 0.9rem;
    }
    .sheet-title-row {
        display: none; /* only shown for print */
    }
    /* ═══ Print view ═══ */
    @media print {
        body { background: #ffffff; color: #000000; }
        .sidebar, .report-toolbar, .topbar, .admin-chip { display: none !important; }
        .main { width: 100% !important; padding: 0 !important; margin: 0 !important; }
        .sheet-title-row {
            display: flex;
            flex-direction: column;
            align-items: center;
            text-align: center;
            border-bottom: 3px solid #000000;
            padding-bottom: 10px;
            margin-bottom: 18px;
        }
        .sheet-title-row h1 { font-family: 'Poppins', serif; font-size: 1.5rem; color: #000000; }
        .sheet-title-row .sheet-sub { font-size: 0.8rem; color: #000000; margin-top: 4px; }
        .sheet-title-row .printed-at { font-size: 0.72rem; color: #000000; margin-top: 2px; }
        .stats { grid-template-columns: repeat(4, 1fr) !important; }
        .stat-card {
            background: #ffffff; border: 1px solid #000000;
            box-shadow: 0 1px 3px rgba(0,0,0,0.15); backdrop-filter: none !important;
        }
        .stat-value, .stat-label { color: #000000; }
        .stat-icon { display: none !important; }
        .trend-chip { border: 1px solid #000000; background: #ffffff; color: #000000; }
        .cal-shell, .table-shell {
            background: #ffffff; box-shadow: 0 1px 3px rgba(0,0,0,0.15);
            border: 1px solid #000000; backdrop-filter: none !important;
            break-inside: avoid;
        }
        .cal-cell { border-color: #000000; background: #ffffff; }
        .cal-cell.has-revenue { background: #ffffff; border-color: #000000; }
        .cal-cell.today { border-color: #000000; box-shadow: 0 1px 3px rgba(0,0,0,0.15); }
        .cal-day-num, .cal-amount, .cal-booking-count { color: #000000; }
        table.sales-table th, table.sales-table td { color: #000000; border-color: #000000; }
        table.sales-table tfoot td { border-top: 2px solid #000000; }
        .pill { border: 1px solid #000000; background: #ffffff; color: #000000; }
        @page { size: portrait; margin: 12mm; }
    }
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
            <a href="admin_sales_report.php"  class="active">
                <i class="fas fa-chart-pie" aria-hidden="true"></i><span>Sales Report</span>
            </a>
            <a href="admin_contact_messages.php">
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
        <!-- Screen-only topbar -->
        <div class="topbar">
            <div class="topbar-left">
                <button class="sidebar-toggle" id="sidebarToggle"
                        aria-label="Toggle navigation" aria-expanded="false">
                    <i class="fas fa-bars" aria-hidden="true"></i>
                </button>
                <div>
                    <p class="topbar-eyebrow">Analyze</p>
                    <h1 class="topbar-title">Sales Report</h1>
                </div>
            </div>
            <div class="admin-chip">
                <div class="admin-avatar" aria-hidden="true"><?= strtoupper(substr($_SESSION['admin']['full_name'], 0, 1)) ?></div>
                <span><?= $admin_name ?></span>
            </div>
        </div>
        <!-- Print-only header sheet -->
        <div class="sheet-title-row">
            <h1>Rewind Studio — Sales Report</h1>
            <p class="sheet-sub">
                <?= htmlspecialchars($month_label, ENT_QUOTES, 'UTF-8') ?>
                &nbsp;|&nbsp; Counting: <?= htmlspecialchars($rev_labels[$rev_mode], ENT_QUOTES, 'UTF-8') ?>
            </p>
            <p class="printed-at">Printed <?= htmlspecialchars($printed_at, ENT_QUOTES, 'UTF-8') ?></p>
        </div>
        <!-- Toolbar: month navigation + revenue mode filter -->
        <div class="report-toolbar">
            <div class="month-nav">
                <a class="nav-arrow" href="?month=<?= urlencode($prev_month) ?>&rev=<?= urlencode($rev_mode) ?>" aria-label="Previous month">
                    <i class="fas fa-chevron-left" aria-hidden="true"></i>
                </a>
                <span class="month-title"><?= htmlspecialchars($month_label, ENT_QUOTES, 'UTF-8') ?></span>
                <a class="nav-arrow" href="?month=<?= urlencode($next_month) ?>&rev=<?= urlencode($rev_mode) ?>" aria-label="Next month">
                    <i class="fas fa-chevron-right" aria-hidden="true"></i>
                </a>
            </div>
            <form method="GET" style="display:flex; gap:16px; flex-wrap:wrap; align-items:flex-end;">
                <input type="hidden" name="month" value="<?= htmlspecialchars($month_param, ENT_QUOTES, 'UTF-8') ?>">
                <div class="field">
                    <label for="jump">Jump to month</label>
                    <input type="month" name="month_picker" id="jump"
                           value="<?= htmlspecialchars($month_param, ENT_QUOTES, 'UTF-8') ?>"
                           onchange="document.getElementsByName('month')[0].value=this.value; this.form.submit();">
                </div>
                <div class="field">
                    <label for="rev">Count toward revenue</label>
                    <select name="rev" id="rev" onchange="this.form.submit();">
                        <?php foreach ($rev_labels as $val => $label): ?>
                            <option value="<?= $val ?>" <?= $rev_mode === $val ? 'selected' : '' ?>>
                                <?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <noscript><button type="submit" class="btn btn-ghost">Apply</button></noscript>
            </form>
            <div style="margin-left:auto; display:flex; gap:10px;">
                <a href="?month=<?= urlencode(date('Y-m')) ?>&rev=<?= urlencode($rev_mode) ?>" class="btn btn-ghost">
                    <i class="fas fa-calendar-day" aria-hidden="true"></i> This Month
                </a>
                <button type="button" class="btn btn-gold" onclick="window.print()">
                    <i class="fas fa-print" aria-hidden="true"></i> Print Report
                </button>
            </div>
        </div>
        <!-- ── Summary stats ───────────────────────────────────────────── -->
        <section aria-label="Sales summary">
            <p class="section-eyebrow">At a glance — <?= htmlspecialchars($month_label, ENT_QUOTES, 'UTF-8') ?></p>
            <div class="stats">
                <div class="stat-card">
                    <div class="stat-icon stat-icon--gold"><i class="fas fa-sack-dollar" aria-hidden="true"></i></div>
                    <div class="stat-body">
                        <span class="stat-label">Total Revenue</span>
                        <strong class="stat-value"><?= $peso($total_revenue) ?></strong>
                        <?php if ($trend_pct !== null): ?>
                            <span class="trend-chip <?= $trend_pct > 0 ? 'trend-up' : ($trend_pct < 0 ? 'trend-down' : 'trend-flat') ?>">
                                <i class="fas <?= $trend_pct > 0 ? 'fa-arrow-trend-up' : ($trend_pct < 0 ? 'fa-arrow-trend-down' : 'fa-minus') ?>" aria-hidden="true"></i>
                                <?= ($trend_pct > 0 ? '+' : '') . number_format($trend_pct, 1) ?>% vs last month
                            </span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon stat-icon--green"><i class="fas fa-hand-holding-dollar" aria-hidden="true"></i></div>
                    <div class="stat-body">
                        <span class="stat-label">Down Payments In</span>
                        <strong class="stat-value"><?= $peso($total_down) ?></strong>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon stat-icon--blue"><i class="fas fa-calendar-check" aria-hidden="true"></i></div>
                    <div class="stat-body">
                        <span class="stat-label"><?= htmlspecialchars($rev_labels[$rev_mode], ENT_QUOTES, 'UTF-8') ?></span>
                        <strong class="stat-value"><?= $counted_bookings ?> <span style="font-size:1rem;color: #000000;font-weight:500;">/ <?= $all_bookings_in_month ?></span></strong>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon stat-icon--purple"><i class="fas fa-chart-simple" aria-hidden="true"></i></div>
                    <div class="stat-body">
                        <span class="stat-label">Avg. Booking Value</span>
                        <strong class="stat-value"><?= $peso($avg_sale) ?></strong>
                    </div>
                </div>
                <div class="stat-card">
                    <div class="stat-icon stat-icon--yellow"><i class="fas fa-calendar-days" aria-hidden="true"></i></div>
                    <div class="stat-body">
                        <span class="stat-label">Year-to-Date (<?= date('Y', $ts_first) ?>)</span>
                        <strong class="stat-value"><?= $peso($ytd_revenue) ?></strong>
                    </div>
                </div>
            </div>
        </section>
        <!-- ── Calendar ─────────────────────────────────────────────────── -->
        <section aria-label="Revenue calendar" style="margin-top:24px;">
            <p class="section-eyebrow">Revenue by day</p>
            <div class="cal-shell">
                <div class="cal-weekdays">
                    <span>Sun</span><span>Mon</span><span>Tue</span><span>Wed</span>
                    <span>Thu</span><span>Fri</span><span>Sat</span>
                </div>
                <div class="cal-grid">
                    <?php for ($i = 0; $i < $leading_blanks; $i++): ?>
                        <div class="cal-cell blank"></div>
                    <?php endfor; ?>
                    <?php for ($d = 1; $d <= $days_in_month; $d++):
                        $rev  = $day_revenue[$d];
                        $cnt  = $day_count[$d];
                        $classes = 'cal-cell';
                        if ($rev > 0) $classes .= ' has-revenue';
                        if ($d === $today_day) $classes .= ' today';
                    ?>
                        <div class="<?= $classes ?>">
                            <span class="cal-day-num"><?= $d ?></span>
                            <?php if ($rev > 0): ?>
                                <span class="cal-amount"><?= $peso($rev) ?></span>
                                <span class="cal-booking-count"><?= $cnt ?> booking<?= $cnt === 1 ? '' : 's' ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endfor; ?>
                </div>
            </div>
        </section>
        <!-- ── Detail table ─────────────────────────────────────────────── -->
        <section aria-label="Booking detail" style="margin-top:24px;">
            <p class="section-eyebrow">Booking detail — <?= htmlspecialchars($month_label, ENT_QUOTES, 'UTF-8') ?></p>
            <?php if ($all_bookings_in_month > 0): ?>
            <div class="table-shell">
                <table class="sales-table">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Client</th>
                            <th>Service</th>
                            <th>Package Price</th>
                            <th>Down Payment</th>
                            <th>Payment</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($month_rows as $row):
                            $counted = counts_as_revenue($rev_mode, $row);
                            $pst = strtolower(str_replace(' ', '-', trim($row['payment_status'] ?? 'unpaid')));
                            $st  = strtolower($row['status'] ?? '');
                        ?>
                        <tr class="<?= $counted ? '' : 'not-counted' ?>">
                            <td><?= htmlspecialchars(date('M j, Y', strtotime($row['event_date'])), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($row['full_name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($row['service_name'], ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= $peso($row['package_price']) ?></td>
                            <td><?= $peso($row['down_payment']) ?></td>
                            <td><span class="pill pill-<?= htmlspecialchars($pst === 'pending-verification' ? 'pending' : $pst, ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($row['payment_status'] ?? 'Unpaid', ENT_QUOTES, 'UTF-8') ?>
                                </span></td>
                            <td><span class="pill pill-<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8') ?>
                                </span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3">Total (<?= htmlspecialchars($rev_labels[$rev_mode], ENT_QUOTES, 'UTF-8') ?>)</td>
                            <td><?= $peso($total_revenue) ?></td>
                            <td><?= $peso($total_down) ?></td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fas fa-calendar-xmark" style="font-size:2.2rem;margin-bottom:12px;opacity:.3;display:block;"></i>
                    No bookings scheduled in <?= htmlspecialchars($month_label, ENT_QUOTES, 'UTF-8') ?>.
                </div>
            <?php endif; ?>
        </section>
    </main>
</div>
<script>
/* ── Mobile sidebar toggle ───────────────────────────────────────────── */
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});
</script>
</body>
</html>