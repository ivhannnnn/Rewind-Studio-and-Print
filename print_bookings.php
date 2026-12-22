<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/admin_session.php';

/* ── Auth guard ───────────────────────────────────────────────────────── */
if (!isset($_SESSION['admin']) || empty($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}

/* ── Filters ──────────────────────────────────────────────────────────── */
$allowed_status = ['All', 'Pending', 'Approved', 'Confirmed', 'Completed', 'Rejected'];
$status = $_GET['status'] ?? 'Confirmed';
if (!in_array($status, $allowed_status, true)) {
    $status = 'Confirmed';
}

$date_from = $_GET['from'] ?? '';
$date_to   = $_GET['to'] ?? '';
$valid_date = fn($d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d);
if (!$valid_date($date_from)) $date_from = '';
if (!$valid_date($date_to))   $date_to   = '';

/* Jumping here from a single booking card (?id=123) shows just that one,
   pre-selected, and skips the status/date filters entirely. */
$single_id = (int) ($_GET['id'] ?? 0);

$sql = "
    SELECT b.*, u.full_name, u.email
    FROM   bookings b
    JOIN   users    u ON b.user_id = u.id
    WHERE  1=1
";
$params = [];
$types  = '';

if ($single_id > 0) {
    $sql .= " AND b.id = ? ";
    $params[] = $single_id;
    $types   .= 'i';
} else {
    if ($status !== 'All') {
        $sql .= " AND b.status = ? ";
        $params[] = $status;
        $types   .= 's';
    }
    if ($date_from !== '') {
        $sql .= " AND b.event_date >= ? ";
        $params[] = $date_from;
        $types   .= 's';
    }
    if ($date_to !== '') {
        $sql .= " AND b.event_date <= ? ";
        $params[] = $date_to;
        $types   .= 's';
    }
}

$sql .= " ORDER BY b.event_date ASC, b.event_time ASC ";

$stmt = $conn->prepare($sql);
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$bookings = $stmt->get_result();

$printed_at = date('F j, Y · g:i A');
$admin_name = htmlspecialchars($_SESSION['admin']['full_name'], ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Print Bookings — Rewind Admin</title>
<link rel="stylesheet" href="admin_dashboardv4.css?v=<?= @filemtime(__DIR__ . '/admin_dashboardv4.css') ?>">
<link rel="stylesheet"
      href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
    /* ═══ Screen chrome — same dark/gold system as the rest of the panel ═══ */

    .print-shell {
        max-width: 1200px;
        margin: 0 auto;
        padding: 28px 24px 60px;
    }

    .print-toolbar {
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

    .field select,
    .field input[type="date"] {
        padding: 9px 12px;
        border-radius: var(--radius-sm);
        border: 1px solid #000000;
        background: #ffffff;
        color: #000000;
        font-family: 'Inter', sans-serif;
        font-size: 0.85rem;
    }
    .field select:focus,
    .field input:focus { outline: 2px solid var(--gold); outline-offset: 1px; }

    .btn-gold  { background: #ffffff; color: #000000; }
    .btn-ghost { background: #ffffff; color: #000000; border: 1px solid #000000; }

    .single-note { font-size: 0.85rem; color: #000000; }
    .single-note a { color: #000000; text-decoration: underline; }

    .select-bar {
        display: flex;
        justify-content: center;
        align-items: center;
        gap: 14px;
        margin-bottom: 18px;
        font-size: 0.8rem;
        color: #000000;
        flex-wrap: wrap;
    }
    .select-bar .link-btn {
        background: #ffffff;
        border: 1px solid #000000;
        border-radius: 30px;
        padding: 6px 14px;
        font-size: 0.75rem;
        font-weight: 600;
        color: #000000;
        cursor: pointer;
        transition: border-color .2s ease, color .2s ease;
    }
    .select-bar .link-btn:hover { border-color: #000000; color: #000000; }
    .select-count { color: #000000; }
    .select-count strong { color: #000000; }

    /* ═══ Brand mark — shown in the sheet header, both on screen and in print ═══ */
    .brand-mark {
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 10px;
        margin-bottom: 6px;
    }
    .brand-mark .brand-badge {
        width: 34px;
        height: 34px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        font-family: 'Poppins', serif;
        font-weight: 700;
        font-size: 1.05rem;
        border: 2px solid #000000;
        color: #000000;
        background: #ffffff;
        flex-shrink: 0;
    }
    .brand-mark .brand-word {
        font-family: 'Poppins', serif;
        font-size: 0.85rem;
        letter-spacing: 0.18em;
        text-transform: uppercase;
        color: #000000;
        font-weight: 600;
    }

    .sheet-title-row {
        display: flex;
        justify-content: center;
        align-items: center;
        text-align: center;
        margin-bottom: 18px;
        flex-wrap: wrap;
        gap: 6px;
        flex-direction: column;
    }
    .sheet-title-row h1 {
        font-family: 'Poppins', serif;
        font-size: clamp(1.3rem, 3vw, 1.7rem);
        color: #000000;
    }
    .sheet-title-row .sheet-sub  { font-size: 0.78rem; color: #000000; margin-top: 2px; }
    .sheet-title-row .printed-at { font-size: 0.75rem; color: #000000; }

    .empty-state {
        text-align: center;
        padding: 60px 20px;
        color: #000000;
        font-size: 0.9rem;
        background: #ffffff;
        border: 1px solid #000000;
        border-radius: var(--radius-lg);
    }

    /* ═══ Reminder card grid — the actual thing that gets printed ═══ */
    .reminder-grid {
        display: flex;
        flex-wrap: wrap;
        justify-content: center;
        gap: 18px;
    }

    .reminder-card {
        position: relative;
        background: #ffffff;
        backdrop-filter: var(--blur);
        -webkit-backdrop-filter: var(--blur);
        border: 1px dashed #000000;
        border-radius: var(--radius-md);
        padding: 18px 20px 16px;
        display: flex;
        flex-direction: column;
        gap: 10px;
        transition: opacity .2s ease;
        width: calc(50% - 9px);
    }

    .reminder-card.not-selected { opacity: .28; }

    .reminder-card .rc-check {
        position: absolute;
        top: 14px;
        right: 14px;
        width: 18px;
        height: 18px;
        cursor: pointer;
        accent-color: var(--gold);
        z-index: 2;
    }

    /* Small brand tag pinned to each card corner, so a single cut-apart
       card still reads as Rewind Studio once it's off the sheet. */
    .rc-brand-tag {
        position: absolute;
        top: 14px;
        left: 18px;
        font-family: 'Poppins', serif;
        font-size: 0.62rem;
        letter-spacing: 0.14em;
        text-transform: uppercase;
        color: #000000;
        font-weight: 700;
    }

    .rc-date {
        display: flex;
        align-items: baseline;
        gap: 10px;
        margin-top: 10px;
    }
    .rc-date .rc-day {
        font-family: 'Poppins', serif;
        font-size: 2rem;
        font-weight: 700;
        color: #000000;
        line-height: 1;
    }
    .rc-date .rc-month-year {
        font-size: 0.78rem;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: #000000;
        font-weight: 600;
    }
    .rc-date .rc-time {
        margin-left: auto;
        font-size: 0.85rem;
        font-weight: 700;
        color: #000000;
        background: #ffffff;
        border: 1px solid #000000;
        border-radius: 30px;
        padding: 3px 12px;
    }

    .rc-client {
        font-family: 'Poppins', serif;
        font-size: 1.25rem;
        font-weight: 700;
        color: #000000;
        border-top: 1px solid #000000;
        border-bottom: 1px solid #000000;
        padding: 10px 0;
    }

    .rc-rows { display: flex; flex-direction: column; gap: 6px; font-size: 0.85rem; color: #000000; }
    .rc-rows .rc-row { display: flex; align-items: flex-start; gap: 9px; }
    .rc-rows i { width: 16px; color: #000000; margin-top: 2px; }

    .rc-footer {
        display: flex;
        justify-content: space-between;
        align-items: center;
        margin-top: 4px;
        gap: 8px;
        flex-wrap: wrap;
    }

    .rc-id { font-size: 0.7rem; color: #000000; }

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
    .pill-confirmed { color: #000000;  border-color: #000000;  background: #ffffff; }
    .pill-completed { color: #000000;   border-color: #000000;  background: #ffffff; }
    .pill-rejected  { color: #000000;    border-color: #000000; background: #ffffff; }

    @media (max-width: 760px) {
        .reminder-card { width: 100%; }
    }

    /* ═══ Print view — ink-friendly reminder cards, cut-and-pin ready ═══ */
    @media print {
        body { background: #ffffff; color: #000000; }
        .sidebar, .print-toolbar, .select-bar, .topbar,
        .admin-chip, .rc-check, .sheet-title-row .printed-at { display: none !important; }

        .print-shell { max-width: 100%; padding: 0; margin: 0; }

        .brand-mark .brand-badge { border-color: #000000; color: #000000; background: #ffffff; }
        .brand-mark .brand-word  { color: #000000; }

        .sheet-title-row {
            border-bottom: 3px solid #000000;
            padding-bottom: 10px;
            margin-bottom: 16px;
        }
        .sheet-title-row h1, .sheet-title-row .sheet-sub { color: #000000; }

        .reminder-grid {
            justify-content: center;
            gap: 10mm;
        }

        .reminder-card {
            width: calc(50% - 5mm);
            background: #ffffff;
            backdrop-filter: none !important;
            border: 2px dashed #000000;
            color: #000000;
            break-inside: avoid;
            page-break-inside: avoid;
            padding: 14px 16px 12px;
        }
        .reminder-card.not-selected { display: none !important; }

        .rc-brand-tag { color: #000000; }

        .rc-date .rc-day        { color: #000000; }
        .rc-date .rc-month-year { color: #000000; }
        .rc-date .rc-time       { background: #ffffff; color: #000000; border: none !important;
                                   -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        .rc-client { color: #000000; border-color: #000000; }
        .rc-rows   { color: #000000; }
        .rc-rows i { color: #000000; }
        .rc-id     { color: #000000; }

        .pill { border: 1px solid #000000; background: #ffffff; color: #000000; }

        @page { size: portrait; margin: 12mm; }
    }
</style>
</head>
<body>

<div class="admin-layout">
    <main class="main" style="width:100%;">

        <div class="print-shell">

            <!-- Topbar -->
            <div class="topbar" style="margin-bottom:22px;">
                <div class="topbar-left">
                    <div>
                        <p class="topbar-eyebrow">Manage</p>
                        <h1 class="topbar-title">Print Bookings</h1>
                    </div>
                </div>
                <div class="admin-chip">
                    <div class="admin-avatar" aria-hidden="true">
                        <?= strtoupper(substr($_SESSION['admin']['full_name'], 0, 1)) ?>
                    </div>
                    <span><?= $admin_name ?></span>
                </div>
            </div>

            <!-- Filter / actions toolbar -->
            <div class="print-toolbar">
                <?php if ($single_id > 0): ?>
                    <p class="single-note">
                        Showing booking <strong>#<?= $single_id ?></strong> only.
                        <a href="print_bookings.php">View all bookings instead</a>
                    </p>
                <?php else: ?>
                    <form method="GET" style="display:flex; gap:16px; flex-wrap:wrap; align-items:flex-end;">
                        <div class="field">
                            <label for="status">Status</label>
                            <select name="status" id="status">
                                <?php foreach ($allowed_status as $s): ?>
                                    <option value="<?= htmlspecialchars($s, ENT_QUOTES, 'UTF-8') ?>"
                                        <?= $status === $s ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($s, ENT_QUOTES, 'UTF-8') ?>
                                    </option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div class="field">
                            <label for="from">Event date from</label>
                            <input type="date" name="from" id="from" value="<?= htmlspecialchars($date_from, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <div class="field">
                            <label for="to">Event date to</label>
                            <input type="date" name="to" id="to" value="<?= htmlspecialchars($date_to, ENT_QUOTES, 'UTF-8') ?>">
                        </div>
                        <button type="submit" class="btn btn-ghost">
                            <i class="fas fa-filter" aria-hidden="true"></i> Apply
                        </button>
                    </form>
                <?php endif; ?>

                <div style="margin-left:auto; display:flex; gap:10px;">
                    <a href="admin_bookings.php" class="btn btn-ghost">
                        <i class="fas fa-arrow-left" aria-hidden="true"></i> Back to Bookings
                    </a>
                    <button type="button" class="btn btn-gold" onclick="printSelected()">
                        <i class="fas fa-print" aria-hidden="true"></i> Print Selected
                    </button>
                </div>
            </div>

            <div class="sheet-title-row">
                <div class="brand-mark">
                    <span class="brand-badge" aria-hidden="true">R</span>
                    <span class="brand-word">Rewind Studio</span>
                </div>
                <div>
                    <h1>Event Reminders</h1>
                    <p class="sheet-sub">
                        Filter: <?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>
                        <?php if ($date_from || $date_to): ?>
                            &nbsp;|&nbsp;
                            <?= htmlspecialchars($date_from ?: '…', ENT_QUOTES, 'UTF-8') ?>
                            to
                            <?= htmlspecialchars($date_to ?: '…', ENT_QUOTES, 'UTF-8') ?>
                        <?php endif; ?>
                    </p>
                </div>
                <p class="printed-at">Printed <?= htmlspecialchars($printed_at, ENT_QUOTES, 'UTF-8') ?></p>
            </div>

            <?php if ($bookings->num_rows > 0): ?>
            <div class="select-bar">
                <button type="button" class="link-btn" onclick="setAll(true)">Select all</button>
                <button type="button" class="link-btn" onclick="setAll(false)">Deselect all</button>
                <span class="select-count"><strong id="selCount">0</strong> of <?= $bookings->num_rows ?> selected</span>
            </div>

            <div class="reminder-grid">
                <?php while ($row = $bookings->fetch_assoc()):
                    $st   = strtolower($row['status']);
                    $pst  = strtolower($row['payment_status'] ?? 'unpaid');
                    $ts   = strtotime($row['event_date']);
                    $day  = date('d', $ts);
                    $mon  = date('M', $ts);
                    $year = date('Y', $ts);
                    $raw_time = $row['event_time'] ?? '';
                    if ($raw_time === '') {
                        $time = null;
                    } elseif (strpos($raw_time, '-') !== false) {
                        // Studio booking: stored as a slot range, e.g. "9:00-10:00".
                        // Format each side individually instead of passing the
                        // whole range to strtotime(), which can't parse it.
                        [$slot_start, $slot_end] = array_map('trim', explode('-', $raw_time, 2));
                        $time = date('g:i A', strtotime($slot_start)) . ' - ' . date('g:i A', strtotime($slot_end));
                    } else {
                        $time = date('g:i A', strtotime($raw_time));
                    }
                ?>
                <div class="reminder-card booking-row" data-id="<?= (int) $row['id'] ?>">
                    <input type="checkbox" class="rc-check row-check" checked onchange="updateCount()"
                           aria-label="Include booking #<?= (int) $row['id'] ?> in print">

                    <span class="rc-brand-tag">Rewind Studio</span>

                    <div class="rc-date">
                        <span class="rc-day"><?= htmlspecialchars($day, ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="rc-month-year"><?= htmlspecialchars($mon . ' ' . $year, ENT_QUOTES, 'UTF-8') ?></span>
                        <?php if ($time): ?>
                            <span class="rc-time"><i class="fas fa-clock" aria-hidden="true"></i> <?= htmlspecialchars($time, ENT_QUOTES, 'UTF-8') ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="rc-client"><?= htmlspecialchars($row['full_name'], ENT_QUOTES, 'UTF-8') ?></div>

                    <div class="rc-rows">
                        <div class="rc-row">
                            <i class="fas fa-briefcase" aria-hidden="true"></i>
                            <span><?= htmlspecialchars($row['service_name'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <?php if (!empty($row['location'])): ?>
                        <div class="rc-row">
                            <i class="fas fa-location-dot" aria-hidden="true"></i>
                            <span><?= htmlspecialchars($row['location'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($row['phone_number'])): ?>
                        <div class="rc-row">
                            <i class="fas fa-phone" aria-hidden="true"></i>
                            <span><?= htmlspecialchars($row['phone_number'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <?php endif; ?>
                        <?php if (!empty($row['notes'])): ?>
                        <div class="rc-row">
                            <i class="fas fa-note-sticky" aria-hidden="true"></i>
                            <span><?= htmlspecialchars($row['notes'], ENT_QUOTES, 'UTF-8') ?></span>
                        </div>
                        <?php endif; ?>
                    </div>

                    <div class="rc-footer">
                        <span class="rc-id">Booking #<?= (int) $row['id'] ?></span>
                        <span class="pill pill-<?= htmlspecialchars($st, ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8') ?>
                        </span>
                        <span class="pill <?= $pst === 'paid' ? 'pill-confirmed' : ($pst === 'pending verification' ? 'pill-pending' : 'pill-rejected') ?>">
                            <?= htmlspecialchars($row['payment_status'] ?? 'Unpaid', ENT_QUOTES, 'UTF-8') ?>
                        </span>
                    </div>
                </div>
                <?php endwhile; ?>
            </div>
            <?php else: ?>
                <div class="empty-state">
                    <i class="fas fa-calendar-xmark" style="font-size:2.2rem;margin-bottom:12px;opacity:.3;display:block;"></i>
                    No bookings match this filter.
                </div>
            <?php endif; ?>

        </div>
    </main>
</div>

<script>
function rowChecks() {
    return Array.from(document.querySelectorAll('.row-check'));
}

function updateCount() {
    const checks = rowChecks();
    const checked = checks.filter(c => c.checked).length;
    const countEl = document.getElementById('selCount');
    if (countEl) countEl.textContent = checked;

    checks.forEach(c => {
        const card = c.closest('.reminder-card');
        card.classList.toggle('not-selected', !c.checked);
    });
}

function setAll(checked) {
    rowChecks().forEach(c => c.checked = checked);
    updateCount();
}

function printSelected() {
    const checked = rowChecks().filter(c => c.checked).length;
    if (checked === 0) {
        alert('Select at least one booking to print.');
        return;
    }
    window.print();
}

document.addEventListener('DOMContentLoaded', updateCount);
</script>

</body>
</html>