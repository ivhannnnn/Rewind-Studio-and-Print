<?php
/* Prevents the "Allocation of JIT memory failed" PCRE warning some hosts
   throw on preg_match() — that warning was leaking into the printed sheet. */
ini_set('pcre.jit', '0');
date_default_timezone_set('Asia/Manila');
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/admin_session.php';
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

/* ── Letterhead info shown on the printed sheet ──────────────────────────
   Edit these three lines to match your business details. ──────────────── */
$biz_name    = "Rewind Studio Print";
$biz_address = "2F Elly Hill Rd, Manga District, Tagbilaran City, 6300 Bohol";
$biz_contact = "Tel: 0912-345-6789  |  rewindstudio@email.com";

/* ── Name printed under "prepared by" on the signature line ───────────── */
$prepared_by = "Ivhan Jedd A. Alias";

/* ── What counts as a sale, and WHEN? ────────────────────────────────────
   Money is recorded on the date it was actually approved by an admin, not
   on the booking's event_date — a shoot booked for next month but paid
   today is this month's sale. Each booking can produce up to two revenue
   entries, each dated by its own approval timestamp:
     Down payment  -> recognized on approved_at,      once payment_status = 'Paid'
     Remaining bal -> recognized on balance_paid_at,  once balance_status = 'Paid'
                      (or on completed_at if the admin hit "Finish Event"
                      without a formally verified balance receipt)
     Cancelled + Paid down payment -> down payment entry only (non-refundable)
     Rejected, or unpaid           -> no entries ──────────────────────────── */
function in_report_period(?string $datetime, string $period_start, string $period_end): bool {
    if (empty($datetime)) return false;
    $day = substr($datetime, 0, 10);
    return $day >= $period_start && $day <= $period_end;
}

/* Builds one entry per recognized payment (down payment and/or remaining
   balance), each carrying its own recognition date, so a single booking
   can land in two different reporting periods. */
function build_revenue_entries(array $rows, string $period_start, string $period_end): array {
    $entries = [];
    foreach ($rows as $row) {
        $status = strtolower(trim($row['status'] ?? ''));
        $pay    = strtolower(trim($row['payment_status'] ?? ''));
        $bal    = strtolower(trim($row['balance_status'] ?? ''));
        if ($status === 'rejected') continue;

        $down_payment = (float) ($row['down_payment'] ?? 0);
        $package      = (float) ($row['package_price'] ?? 0);

        if ($pay === 'paid' && in_report_period($row['approved_at'] ?? null, $period_start, $period_end)) {
            $entries[] = [
                'row'    => $row,
                'kind'   => 'down',
                'date'   => substr($row['approved_at'], 0, 10),
                'amount' => $down_payment,
            ];
        }

        if ($status === 'cancelled' || $pay !== 'paid') continue; // non-refundable down payment only, no balance leg

        if ($bal === 'paid') {
            if (in_report_period($row['balance_paid_at'] ?? null, $period_start, $period_end)) {
                $entries[] = [
                    'row'    => $row,
                    'kind'   => 'balance',
                    'date'   => substr($row['balance_paid_at'], 0, 10),
                    'amount' => max(0.0, $package - $down_payment),
                ];
            }
        } elseif ($status === 'completed') {
            if (in_report_period($row['completed_at'] ?? null, $period_start, $period_end)) {
                $entries[] = [
                    'row'    => $row,
                    'kind'   => 'balance',
                    'date'   => substr($row['completed_at'], 0, 10),
                    'amount' => max(0.0, $package - $down_payment),
                ];
            }
        }
    }
    usort($entries, fn($a, $b) => $a['date'] <=> $b['date']);
    return $entries;
}

/* ── Single month vs. custom date range ──────────────────────────────────
   Custom range wins whenever ?from= and ?to= are both present and valid
   (from <= to). Otherwise we fall back to the month picker (?month=YYYY-MM),
   which defaults to the current month on anything malformed. ─────────── */
$from_param = $_GET['from'] ?? '';
$to_param   = $_GET['to']   ?? '';
$valid_date = fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;

$is_range = $valid_date($from_param) && $valid_date($to_param) && strtotime($from_param) <= strtotime($to_param);

if ($is_range) {
    $period_start = $from_param;
    $period_end   = $to_param;
    $period_label = date('M j, Y', strtotime($period_start)) . ' – ' . date('M j, Y', strtotime($period_end));
} else {
    $month_param = $_GET['month'] ?? date('Y-m');
    if (!preg_match('/^\d{4}-\d{2}$/', $month_param)) {
        $month_param = date('Y-m');
    }
    $period_start = $month_param . '-01';
    $ts_first     = strtotime($period_start);
    if ($ts_first === false) {
        $period_start = date('Y-m-01');
        $ts_first     = strtotime($period_start);
    }
    $days_in_month    = (int) date('t', $ts_first);
    $period_end       = date('Y-m-t', $ts_first);
    $period_label     = date('F Y', $ts_first);
    $prev_month       = date('Y-m', strtotime('-1 month', $ts_first));
    $next_month       = date('Y-m', strtotime('+1 month', $ts_first));
    $is_current_month = ($month_param === date('Y-m'));
}

/* ── Pull every booking with a payment approved in the selected period ───
   Candidates are widened with an OR per leg (down payment / balance /
   force-completed) so a booking approved on one date and balance-verified
   on another still surfaces for either period; build_revenue_entries()
   below does the exact per-leg date check. ─────────────────────────────── */
$stmt = $conn->prepare("
    SELECT b.*, u.full_name, u.email
    FROM   bookings b
    JOIN   users    u ON b.user_id = u.id
    WHERE  (LOWER(TRIM(b.payment_status)) = 'paid' AND DATE(b.approved_at) BETWEEN ? AND ?)
       OR  (LOWER(TRIM(b.balance_status)) = 'paid' AND DATE(b.balance_paid_at) BETWEEN ? AND ?)
       OR  (LOWER(TRIM(b.status)) = 'completed'    AND DATE(b.completed_at) BETWEEN ? AND ?)
    ORDER  BY b.event_date ASC, b.event_time ASC
");
$stmt->bind_param('ssssss', $period_start, $period_end, $period_start, $period_end, $period_start, $period_end);
$stmt->execute();
$period_rows     = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$revenue_entries = build_revenue_entries($period_rows, $period_start, $period_end);
$entry_count     = count($revenue_entries);

/* ── Bucket revenue per calendar day (month mode only) + running totals ─── */
if (!$is_range) {
    $day_revenue = array_fill(1, $days_in_month, 0.0);
    $day_count   = array_fill(1, $days_in_month, 0);
}
$total_revenue    = 0.0;
$total_down       = 0.0;
$counted_bookings = count(array_unique(array_map(fn($e) => $e['row']['id'], $revenue_entries)));
foreach ($revenue_entries as $entry) {
    $total_revenue += $entry['amount'];
    if ($entry['kind'] === 'down') {
        $total_down += $entry['amount'];
    }
    if (!$is_range) {
        $day = (int) substr($entry['date'], 8, 2);
        $day_revenue[$day] += $entry['amount'];
        $day_count[$day]   += 1;
    }
}

/* ── Calendar grid math (month mode only) ─────────────────────────────────
   PHP's 'w' is 0 (Sun) .. 6 (Sat) — used to pad the first week. */
if (!$is_range) {
    $leading_blanks = (int) date('w', $ts_first);
    $today_day = $is_current_month ? (int) date('j') : 0;
}
$peso = fn($n) => '₱' . number_format((float) $n, 2);

/* ── Booking "type" label ─────────────────────────────────────────────────
   service_name is often blank, so fall back to the category-specific field:
   studio bookings  -> shoot_type   (e.g. "Portrait", "Graduation")
   event bookings   -> event_type   (e.g. "Wedding", "Birthday")
   If everything is empty, fall back to just the category. ───────────────── */
$booking_type_label = function (array $row): string {
    $name = trim($row['service_name'] ?? '');
    if ($name !== '') return $name;
    $category = strtolower(trim($row['category'] ?? ''));
    if ($category === 'studio') {
        $shoot = trim($row['shoot_type'] ?? '');
        if ($shoot !== '') return $shoot;
    } elseif ($category === 'event') {
        $evt = trim($row['event_type'] ?? '');
        if ($evt !== '') return $evt;
    }
    return $category !== '' ? ucfirst($category) : '—';
};

/* ── Type cell text: same label, plus a note for full-upfront payments and
   for cancelled bookings whose non-refundable payment is still counted as
   a sale. ────────────────────────────────────────────────────────────── */
$type_cell = function (array $row) use ($booking_type_label): string {
    $label   = $booking_type_label($row);
    $is_full = (($row['payment_plan'] ?? 'down_payment') === 'full');
    if ($is_full) {
        $label .= ' (Full Payment)';
    }
    if (strtolower(trim($row['status'] ?? '')) === 'cancelled') {
        $label .= $is_full ? ' (Cancelled – payment kept)' : ' (Cancelled – down payment kept)';
    }
    return $label;
};

/* ── Formatted from / to dates, reused in the Booking Detail heading ───── */
$from_label = date('M j, Y', strtotime($period_start));
$to_label   = date('M j, Y', strtotime($period_end));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Rewind Studio Print</title>
<link rel="stylesheet" href="admin_dashboardv4.css?v=<?= @filemtime(__DIR__ . '/admin_dashboardv4.css') ?>">
<link rel="stylesheet"
      href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    /* ═══ Toolbar: month nav + custom date range picker ═══ */
    .report-toolbar {
        display: flex;
        flex-wrap: wrap;
        gap: 16px;
        align-items: flex-end;
        background: rgba(255, 255, 255, 0.35);
        backdrop-filter: blur(20px);
        -webkit-backdrop-filter: blur(20px);
        border: 1px solid rgba(255, 255, 255, 0.6);
        border-radius: var(--radius-md);
        box-shadow: 0 8px 32px rgba(0,0,0,0.08);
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
    .field select, .field input[type="month"], .field input[type="date"] {
        padding: 9px 12px;
        border-radius: var(--radius-sm);
        border: 1px solid #000000;
        background: rgba(255, 255, 255, 0.6);
        color: #000000;
        font-family: 'Inter', sans-serif;
        font-size: 0.85rem;
    }
    .field select:focus, .field input:focus { outline: 2px solid var(--gold); outline-offset: 1px; }
    .toolbar-divider {
        width: 1px;
        align-self: stretch;
        background: #000000;
        opacity: 0.15;
        margin: 0 2px;
    }
    .month-nav { display: flex; align-items: center; gap: 10px; }
    .month-nav .nav-arrow {
        width: 38px; height: 38px; border-radius: 50%;
        display: flex; align-items: center; justify-content: center;
        background: rgba(255, 255, 255, 0.6); border: 1px solid #000000;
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
    .range-form { display: flex; gap: 16px; flex-wrap: wrap; align-items: flex-end; }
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
        background: rgba(255, 255, 255, 0.35);
        backdrop-filter: blur(20px);
        -webkit-backdrop-filter: blur(20px);
        border: 1px solid rgba(255, 255, 255, 0.6);
        border-radius: var(--radius-md);
        box-shadow: 0 8px 32px rgba(0,0,0,0.08);
        padding: 22px;
        margin-bottom: 24px;
    }
    .cal-shell.cal-unavailable {
        text-align: center;
        color: #000000;
        padding: 40px 22px;
        font-size: 0.85rem;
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
        border: 1px solid rgba(0, 0, 0, 0.12);
        background: rgba(255, 255, 255, 0.35);
        padding: 8px 9px;
        display: flex;
        flex-direction: column;
        gap: 4px;
        overflow: hidden;
        box-sizing: border-box;
    }
    .cal-cell.blank { background: transparent; border-color: transparent; }
    .cal-cell.today { border-color: #000000; box-shadow: 0 1px 3px rgba(0,0,0,0.15); }
    .cal-cell.has-revenue {
        background: rgba(255, 255, 255, 0.6);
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
        /* Amounts don't fit in a seventh of a phone, so the month scrolls sideways */
        .cal-shell { padding: 14px; overflow-x: auto; }
        .cal-weekdays, .cal-grid { gap: 6px; min-width: 760px; }
    }
    /* ═══ Table ═══ */
    .table-shell {
        background: rgba(255, 255, 255, 0.35);
        backdrop-filter: blur(20px);
        -webkit-backdrop-filter: blur(20px);
        border: 1px solid rgba(255, 255, 255, 0.6);
        border-radius: var(--radius-md);
        box-shadow: 0 8px 32px rgba(0,0,0,0.08);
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
    .print-summary { display: none; }
    .print-detail-list { display: none; }
    .sheet-signature-row { display: none; }

    /* ═══ Print view — plain letterhead sheet, no boxes / cards / badges ═══ */
    @media print {
        * { box-shadow: none !important; border-radius: 0 !important; backdrop-filter: none !important; }
        body { background: #ffffff; color: #000000; font-family: 'Times New Roman', Times, serif; font-size: 11pt; }
        .sidebar, .report-toolbar, .topbar, .admin-chip, .sales-note { display: none !important; }
        .main { width: 100% !important; padding: 0 !important; margin: 0 !important; }

        /* Hide every GUI element built for the on-screen dashboard */
        .stats, .stat-card, .stat-icon,
        .cal-shell, section[aria-label="Revenue calendar"],
        .table-shell, .empty-state { display: none !important; }

        /* ── Letterhead: centered stacked lines ── */
        .sheet-title-row {
            display: block;
            text-align: center;
            margin-bottom: 24px;
        }
        .sheet-title-row .biz-name {
            font-size: 14pt;
            font-weight: bold;
            margin: 0;
            line-height: 1.5;
        }
        .sheet-title-row .biz-address,
        .sheet-title-row .biz-contact {
            font-size: 11pt;
            margin: 0;
            line-height: 1.5;
        }
        .sheet-title-row h1 {
            font-size: 12pt;
            font-weight: bold;
            letter-spacing: 0.06em;
            margin: 22px 0 0 0;
        }

        /* ── Booking detail heading (month + from / to dates) ── */
        section[aria-label="Booking detail"] { margin-top: 10px !important; }
        section[aria-label="Booking detail"] .section-eyebrow {
            font-size: 11pt;
            font-weight: bold;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            margin: 0;
        }

        /* ── Simple DATE / payments table, no borders, matching the plain sheet ── */
        .print-detail-list { display: block; margin: 16px 0 0 0; }
        table.print-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 11pt;
        }
        table.print-table th, table.print-table td {
            border: none;
            border-bottom: 1px solid #000000;
            padding: 6px 4px;
            text-align: left;
        }
        table.print-table th {
            font-weight: normal;
            text-transform: uppercase;
            border-bottom: 1px solid #000000;
        }
        table.print-table td.amount-col,
        table.print-table th.amount-col { text-align: left; }
        table.print-table tfoot td {
            font-weight: bold;
            border-bottom: none;
            border-top: 1px solid #000000;
        }

        /* ── Signature: "prepared by" then a blank line for the name ── */
        .sheet-signature-row {
            display: block;
            text-align: left;
            margin-top: 50px;
            break-inside: avoid;
        }
        .sheet-signature-row .sig-role { font-size: 11pt; margin: 0 0 30px 0; }
        .sheet-signature-row .sig-line { border-top: 1px solid #000000; width: 260px; margin-bottom: 4px; }
        .sheet-signature-row .sig-caption { font-size: 11pt; margin: 0; }

        @page { size: portrait; margin: 16mm; }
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
            <a href="admin_sales_report.php"  class="active">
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
                <div class="admin-avatar" aria-hidden="true"><?= htmlspecialchars(mb_strtoupper(mb_substr($_SESSION['admin']['full_name'], 0, 1)), ENT_QUOTES, 'UTF-8') ?></div>
                <span><?= $admin_name ?></span>
            </div>
        </div>
        <!-- Print-only letterhead header sheet -->
        <div class="sheet-title-row">
            <p class="biz-name"><?= htmlspecialchars($biz_name, ENT_QUOTES, 'UTF-8') ?></p>
            <p class="biz-address"><?= htmlspecialchars($biz_address, ENT_QUOTES, 'UTF-8') ?></p>
            <p class="biz-contact"><?= htmlspecialchars($biz_contact, ENT_QUOTES, 'UTF-8') ?></p>
            <h1>SALES REPORT</h1>
        </div>
        <!-- Toolbar: month navigation + custom date range -->
        <div class="report-toolbar">
            <?php if (!$is_range): ?>
            <div class="month-nav">
                <a class="nav-arrow" href="?month=<?= urlencode($prev_month) ?>" aria-label="Previous month">
                    <i class="fas fa-chevron-left" aria-hidden="true"></i>
                </a>
                <span class="month-title"><?= htmlspecialchars($period_label, ENT_QUOTES, 'UTF-8') ?></span>
                <a class="nav-arrow" href="?month=<?= urlencode($next_month) ?>" aria-label="Next month">
                    <i class="fas fa-chevron-right" aria-hidden="true"></i>
                </a>
            </div>
            <?php else: ?>
            <div class="month-nav">
                <span class="month-title" style="min-width:auto;"><?= htmlspecialchars($period_label, ENT_QUOTES, 'UTF-8') ?></span>
                <a href="?month=<?= urlencode(date('Y-m')) ?>" class="btn btn-ghost" style="font-size:0.75rem; padding:6px 12px;">
                    <i class="fas fa-xmark" aria-hidden="true"></i> Clear Range
                </a>
            </div>
            <?php endif; ?>

            <?php if (!$is_range): ?>
            <form method="GET" style="display:flex; gap:16px; flex-wrap:wrap; align-items:flex-end;">
                <input type="hidden" name="month" value="<?= htmlspecialchars($month_param, ENT_QUOTES, 'UTF-8') ?>">
                <div class="field">
                    <label for="jump">Jump to month</label>
                    <input type="month" name="month_picker" id="jump"
                           value="<?= htmlspecialchars($month_param, ENT_QUOTES, 'UTF-8') ?>"
                           onchange="document.getElementsByName('month')[0].value=this.value; this.form.submit();">
                </div>
            </form>
            <?php endif; ?>

            <div class="toolbar-divider"></div>

            <form method="GET" class="range-form" id="rangeForm">
                <div class="field">
                    <label for="from">From date</label>
                    <input type="date" name="from" id="from" required value="<?= $is_range ? htmlspecialchars($period_start, ENT_QUOTES, 'UTF-8') : '' ?>" onchange="rsrAutoFilter()">
                </div>
                <div class="field">
                    <label for="to">To date</label>
                    <input type="date" name="to" id="to" required value="<?= $is_range ? htmlspecialchars($period_end, ENT_QUOTES, 'UTF-8') : '' ?>" onchange="rsrAutoFilter()">
                </div>
                <button type="submit" class="btn btn-ghost">
                    <i class="fas fa-filter" aria-hidden="true"></i> Apply Range
                </button>
            </form>

            <div style="margin-left:auto; display:flex; gap:10px;">
                <a href="?month=<?= urlencode(date('Y-m')) ?>" class="btn btn-ghost">
                    <i class="fas fa-calendar-day" aria-hidden="true"></i> This Month
                </a>
                <button type="button" class="btn btn-gold" onclick="window.print()">
                    <i class="fas fa-print" aria-hidden="true"></i> Print Report
                </button>
            </div>
        </div>
        <!-- ── Calendar (screen only — hidden on print; month mode only) ── -->
        <section aria-label="Revenue calendar" style="margin-top:24px;">
            <p class="section-eyebrow">Revenue by day</p>
            <?php if (!$is_range): ?>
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
            <?php else: ?>
            <div class="cal-shell cal-unavailable">
                Calendar view is available for single-month reports only. Use the booking detail list below to see every date in this custom range.
            </div>
            <?php endif; ?>
        </section>
        <!-- ── Detail table (screen) ───────────────────────────────────── -->
        <section aria-label="Booking detail" style="margin-top:24px;">
            <p class="section-eyebrow">
                Booking detail<?= $is_range ? '' : ' — ' . htmlspecialchars($period_label, ENT_QUOTES, 'UTF-8') ?>
                &nbsp;·&nbsp; From: <?= htmlspecialchars($from_label, ENT_QUOTES, 'UTF-8') ?>
                &nbsp; To: <?= htmlspecialchars($to_label, ENT_QUOTES, 'UTF-8') ?>
            </p>
            <p class="sales-note" style="font-size:0.78rem; margin:0 0 10px 0; color:#000000;">
                Each row is money as of the date an admin approved it, not the event date:
                the down payment on the date it was verified, and the remaining balance on the
                date that receipt was verified (or on the date the event was marked Completed, if
                the balance was never formally verified). A booking can appear twice if its down
                payment and balance were approved in different periods.
                Cancelled bookings keep their verified down payment, since it is non-refundable.
            </p>
            <?php if ($entry_count > 0): ?>
            <div class="table-shell">
                <table class="sales-table">
                    <thead>
                        <tr>
                            <th>Date Approved</th>
                            <th>Type</th>
                            <th style="text-align:right;">Package Price</th>
                            <th style="text-align:right;">Down Payment</th>
                            <th style="text-align:right;">Balance Paid</th>
                            <th style="text-align:right;">Payments</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($revenue_entries as $entry): $row = $entry['row']; ?>
                        <tr>
                            <td><?= htmlspecialchars(date('M j, Y', strtotime($entry['date'])), ENT_QUOTES, 'UTF-8') ?></td>
                            <td><?= htmlspecialchars($type_cell($row), ENT_QUOTES, 'UTF-8') ?></td>
                            <td style="text-align:right;"><?= $peso($row['package_price']) ?></td>
                            <td style="text-align:right;"><?= $entry['kind'] === 'down' ? $peso($entry['amount']) : '—' ?></td>
                            <td style="text-align:right;"><?= $entry['kind'] === 'balance' ? $peso($entry['amount']) : '—' ?></td>
                            <td style="text-align:right;"><?= $peso($entry['amount']) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="5">Total</td>
                            <td style="text-align:right;"><?= $peso($total_revenue) ?></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fas fa-calendar-xmark" style="font-size:2.2rem;margin-bottom:12px;opacity:.3;display:block;"></i>
                    No sales approved in <?= htmlspecialchars($period_label, ENT_QUOTES, 'UTF-8') ?>.
                </div>
            <?php endif; ?>
        </section>
        <!-- Print-only plain DATE / DOWN PAYMENT / PAYMENTS table -->
        <div class="print-detail-list">
            <?php if ($entry_count > 0): ?>
            <table class="print-table">
                <thead>
                    <tr>
                        <th>DATE APPROVED</th>
                        <th>TYPE</th>
                        <th class="amount-col">package price</th>
                        <th class="amount-col">down payment</th>
                        <th class="amount-col">balance paid</th>
                        <th class="amount-col">payments</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($revenue_entries as $entry): $row = $entry['row']; ?>
                    <tr>
                        <td><?= htmlspecialchars(date('M j, Y', strtotime($entry['date'])), ENT_QUOTES, 'UTF-8') ?></td>
                        <td><?= htmlspecialchars($type_cell($row), ENT_QUOTES, 'UTF-8') ?></td>
                        <td class="amount-col"><?= $peso($row['package_price']) ?></td>
                        <td class="amount-col"><?= $entry['kind'] === 'down' ? $peso($entry['amount']) : '—' ?></td>
                        <td class="amount-col"><?= $entry['kind'] === 'balance' ? $peso($entry['amount']) : '—' ?></td>
                        <td class="amount-col"><?= $peso($entry['amount']) ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="5">TOTAL</td>
                        <td class="amount-col"><?= $peso($total_revenue) ?></td>
                    </tr>
                </tfoot>
            </table>
            <?php else: ?>
                <p>No sales recorded in <?= htmlspecialchars($period_label, ENT_QUOTES, 'UTF-8') ?>.</p>
            <?php endif; ?>
        </div>
        <!-- Print-only signature block -->
        <div class="sheet-signature-row">
            <p class="sig-role">Prepared by:</p>
            <div class="sig-line"></div>
            <p class="sig-caption"><?= htmlspecialchars($prepared_by, ENT_QUOTES, 'UTF-8') ?></p>
        </div>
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

/* ── Auto-apply the custom date range the moment both dates are picked —
   no need to click "Apply Range". Submits once "from" and "to" are both
   set and "from" <= "to"; otherwise waits for the other field. ────────── */
function rsrAutoFilter() {
    const form = document.getElementById('rangeForm');
    const from = document.getElementById('from').value;
    const to   = document.getElementById('to').value;
    if (from && to && from <= to) {
        form.submit();
    }
}
</script>
<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollAdmin();</script>
</body>
</html>