<?php
require_once __DIR__ . '/session_boot.php';
include 'db.php';
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/downpayment_helpers.php';
require_once __DIR__ . '/pricing_helpers.php';

// Free up dates held by Approved bookings that were never paid within 7 days
expire_overdue_downpayments($conn);
 
// ── Safe current page ─────────────────────────────────────────────────────────
$current = basename($_SERVER['PHP_SELF']);
 
// ── Services list ─────────────────────────────────────────────────────────────
// Services, sections, prices and promos all come from the database and are
// managed by admins on admin_services.php ("Services") and admin_pricing.php ("Pricing").
$extraPersonRate = get_extra_person_rate($conn);
$freePaxLimit    = PRICING_FREE_PAX_LIMIT;

$serviceSections = [];   // category => [section + 'items' => [...]]
foreach (get_service_sections($conn) as $sec) {
    if (!$sec['is_active']) {
        continue;
    }
    $sec['items'] = [];
    $serviceSections[$sec['category']][$sec['id']] = $sec;
}
foreach (get_service_prices($conn) as $svc) {   // bookable services only
    foreach ($serviceSections as $cat => $secs) {
        if (isset($secs[$svc['section_id']])) {
            $serviceSections[$cat][$svc['section_id']]['items'][] = $svc;
        }
    }
}
// Drop sections that have nothing to show (e.g. an empty Promos section).
foreach ($serviceSections as $cat => $secs) {
    $serviceSections[$cat] = array_filter($secs, fn($s) => !empty($s['items']));
}
$studioSections = $serviceSections['studio'] ?? [];

// Event sections with the same "accordion heading" share one accordion.
$eventAccordions = [];
foreach ($serviceSections['event'] ?? [] as $sec) {
    $heading = trim((string) $sec['group_title']) !== '' ? $sec['group_title'] : $sec['title'];
    $key = strtolower($heading);
    if (!isset($eventAccordions[$key])) {
        $eventAccordions[$key] = ['heading' => $heading, 'icon' => $sec['icon'], 'sections' => []];
    }
    $eventAccordions[$key]['sections'][] = $sec;
}
 
// ── Calendar / availability data ────────────────────────────────────────────
// Studio and Events are shown on two SEPARATE calendars here, because they
// don't share the same booking rules:
//   - Studio: up to 2 sessions/day, chosen from 5 fixed time slots. A date
//     can still have open slots even after one studio booking exists, so we
//     need per-slot availability, not just a booked/available flag.
//   - Events: up to 2 bookings/day, free-form time (no fixed slots), so a
//     simple day-level booked/available view (with the existing detail
//     modal) is enough.
// (Mirrors the same category-scoped logic used in book.php.)

$studio_slots = ['9:00-10:00 am', '10:30-11:30 am', '1:00-2:00 pm', '2:30-3:30 pm', '4:00-5:00 pm'];

$studioBookingsPerDate   = [];   // date => count of studio bookings, this pool only
$studioTakenSlotsPerDate = [];   // date => [slot, slot, ...]

$studioQuery = mysqli_query($conn, "
    SELECT event_date, event_time
    FROM bookings
    WHERE category = 'studio' AND status NOT IN ('Cancelled', 'Rejected')
");

if (!$studioQuery) {
    error_log("Studio calendar query failed: " . mysqli_error($conn));
} else {
    while ($row = mysqli_fetch_assoc($studioQuery)) {
        $dateKey = date('Y-m-d', strtotime($row['event_date']));
        $studioBookingsPerDate[$dateKey] = ($studioBookingsPerDate[$dateKey] ?? 0) + 1;
        $studioTakenSlotsPerDate[$dateKey][] = $row['event_time'];
    }
}

// A studio date is fully booked once both daily sessions are taken.
$studioFullyBookedDates = array_keys(array_filter($studioBookingsPerDate, fn($c) => $c >= 2));

$eventsByDate = [];

$eventsQuery = mysqli_query($conn, "
    SELECT event_date, service_name, status
    FROM bookings
    WHERE category != 'studio'
    AND status IN ('Approved', 'Confirmed', 'Completed')
");

if (!$eventsQuery) {
    error_log("Bookings calendar query failed: " . mysqli_error($conn));
} else {
    while ($row = mysqli_fetch_assoc($eventsQuery)) {
        $dateKey = date('Y-m-d', strtotime($row['event_date']));
        $eventsByDate[$dateKey][] = [
            'title'  => htmlspecialchars($row['service_name'], ENT_QUOTES, 'UTF-8'),
            'status' => htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8'),
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Our Services – Rewind Studio and Prints</title>
    <link rel="icon" type="image/jpeg" href="logo.jpg">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="services_v11.css?v=<?= @filemtime(__DIR__ . '/services_v11.css') ?>">
 
    <style>
    /* ── Modal overlay ───────────────────────────────────────────────────── */
    .modal-overlay {
        display: none;
        position: fixed;
        inset: 0;
        background: rgba(0, 0, 0, 0.35);
        z-index: 9999;
        justify-content: center;
        align-items: center;
        padding: 1rem;
    }
    .modal-overlay.open { display: flex; }

    .modal-box {
        background: rgba(255, 255, 255, 0.85);
        backdrop-filter: var(--blur);
        -webkit-backdrop-filter: var(--blur);
        border: 1px solid var(--sv-border);
        border-top: 2px solid var(--sv-accent);
        border-radius: var(--radius-md);
        padding: 1.5rem 1.75rem;
        max-width: 360px;
        width: 100%;
        box-shadow: 0 16px 40px rgba(16,16,20,0.14);
        position: relative;
        animation: modalIn .18s ease;
        text-align: center;
    }
    @keyframes modalIn {
        from { transform: translateY(16px); opacity: 0; }
        to   { transform: translateY(0);    opacity: 1; }
    }

    .modal-close {
        position: absolute;
        top: .6rem; right: .75rem;
        background: transparent;
        border: none;
        font-size: 1.2rem;
        cursor: pointer;
        color: #000000;
        line-height: 1;
        transition: opacity 0.15s ease;
        opacity: 0.6;
    }
    .modal-close:hover { opacity: 1; }

    .modal-icon  { font-size: 1.7rem; margin-bottom: .35rem; }
    .modal-title {
        font-family: 'Poppins', serif;
        font-size: 1.1rem;
        font-weight: 700;
        margin: 0 0 .25rem;
        color: #000000;
    }
    .modal-date  { color: #000000; opacity: 0.65; margin-bottom: .65rem; font-size: .85rem; }
    .modal-status-badge {
        display: inline-block;
        padding: .22rem .7rem;
        border-radius: 20px;
        font-size: .7rem;
        font-weight: 700;
        letter-spacing: 0.02em;
        color: var(--sv-success, #0f9d5c);
        background: var(--sv-success-bg, #e6f7ee);
        border: none;
    }

    /* ── Category tabs ────────────────────────────────────────────────── */
    .category-tabs {
        display: flex;
        gap: 8px;
        margin: 0 0 20px;
        flex-wrap: wrap;
    }
    .category-tab {
        flex: 1 1 180px;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        gap: 7px;
        padding: 10px 16px;
        border-radius: var(--radius-sm);
        border: 1px solid var(--sv-border);
        background: rgba(255,255,255,0.6);
        backdrop-filter: var(--blur);
        -webkit-backdrop-filter: var(--blur);
        box-shadow: 0 1px 2px rgba(16,16,20,0.03);
        color: #000000;
        font-weight: 600;
        font-size: 0.85rem;
        cursor: pointer;
        transition: background var(--transition), color var(--transition), box-shadow var(--transition), border-color var(--transition);
    }
    .category-tab:hover {
        background: rgba(255,255,255,0.85);
        border-color: var(--sv-accent);
        box-shadow: 0 6px 16px rgba(16,16,20,0.08);
    }
    .category-tab.active {
        background: var(--sv-accent);
        border-color: var(--sv-accent);
        color: #ffffff;
        box-shadow: 0 6px 16px rgba(16,16,20,0.15);
    }

    /* ── Accordion (Wedding / Debut) ──────────────────────────────────── */
    .accordion-section { padding: 0; overflow: visible; margin-bottom: 14px; }
    .accordion-header {
        width: 100%;
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 14px;
        background: rgba(255, 255, 255, 0.6);
        backdrop-filter: var(--blur);
        -webkit-backdrop-filter: var(--blur);
        border: 1px solid var(--sv-border);
        border-top: 2px solid var(--sv-accent);
        border-radius: var(--radius-lg);
        box-shadow: 0 8px 24px rgba(16,16,20,0.05);
        cursor: pointer;
        padding: 16px 18px;
        text-align: left;
        transition: background var(--transition), box-shadow var(--transition);
    }
    .accordion-header:hover,
    .accordion-header:focus-visible {
        background: rgba(255, 255, 255, 0.85);
        box-shadow: 0 12px 28px rgba(16,16,20,0.09);
    }
    .accordion-header[aria-expanded="true"] {
        border-radius: var(--radius-lg) var(--radius-lg) 0 0;
        box-shadow: none;
    }

    .accordion-header-left {
        display: flex;
        align-items: center;
        gap: 12px;
    }
    .accordion-icon-badge {
        flex-shrink: 0;
        width: 38px;
        height: 38px;
        border-radius: 50%;
        border: 1px solid var(--sv-border);
        background: var(--sv-border-soft);
        display: flex;
        align-items: center;
        justify-content: center;
        font-size: 1rem;
    }
    .accordion-header .section-heading {
        margin: 0;
        padding: 0;
        text-align: left;
    }
    .accordion-header .section-heading h2 {
        font-size: 1rem;
        margin: 0;
        font-weight: 700;
        display: flex;
        align-items: center;
        gap: 6px;
        color: #000000;
    }
    .accordion-header .section-heading p {
        margin-top: 2px;
        font-size: 0.78rem;
        color: var(--sv-muted);
    }
    .accordion-tap-hint {
        font-weight: 500;
        font-size: 0.78rem;
        letter-spacing: 0.01em;
        color: var(--sv-muted);
    }

    .accordion-caret {
        font-size: 0.85rem;
        transition: transform 0.2s ease;
        flex-shrink: 0;
        width: 26px;
        height: 26px;
        border-radius: 50%;
        border: 1px solid var(--sv-border);
        display: flex;
        align-items: center;
        justify-content: center;
        color: #000000;
    }
    .accordion-header[aria-expanded="true"] .accordion-caret { transform: rotate(180deg); }

    .accordion-body {
        max-height: 0;
        overflow: hidden;
        background: rgba(255, 255, 255, 0.6);
        backdrop-filter: var(--blur);
        -webkit-backdrop-filter: var(--blur);
        border: 1px solid var(--sv-border);
        border-top: none;
        border-radius: 0 0 var(--radius-lg) var(--radius-lg);
        transition: max-height 0.3s ease;
    }
    .accordion-body.open { max-height: 20000px; box-shadow: 0 12px 28px rgba(16,16,20,0.07); }
    .accordion-body-inner { padding: 2px 18px 20px; }

    .package-group-title {
        font-family: 'Poppins', serif;
        font-size: 0.95rem;
        font-weight: 700;
        margin: 18px 0 10px;
        color: #000000;
    }
    .package-group-title:first-child { margin-top: 0; }

    /* ── Promo prices ───────────────────────────────────────────────────── */
    .price-card .price-was { margin: 6px 0 -4px; color: var(--sv-muted); font-size: .95rem; }
    .price-card .promo-ends { margin: 6px 0 0; font-size: .78rem; color: var(--sv-warning, #b45309); font-weight: 600; }

    /* ── Calendar: a date with 1 of 2 daily event slots taken ───────────── */
    .cal-cell.partial {
        border: 1px dashed var(--sv-warning, #b45309);
        background: var(--sv-warning-bg, #fef3e2);
    }
</style>
</head>
<body>

<?php $loggedInNow = isset($_SESSION['user']); ?>

<div class="admin-layout">

<?php if ($loggedInNow): ?>
    <?php include 'customer_sidebar.php'; ?>
<?php else: ?>
    <?php include 'public_sidebar.php'; ?>
<?php endif; ?>

<main class="main">

    <div class="topbar">
        <div class="topbar-left">
            <button class="sidebar-toggle" id="sidebarToggle"
                    aria-label="Toggle navigation" aria-expanded="false">
                <i class="fas fa-bars" aria-hidden="true"></i>
            </button>
            <div>
                <p class="topbar-eyebrow">Book a session</p>
                <h1 class="topbar-title">Services</h1>
            </div>
        </div>
        <?php if ($loggedInNow): ?>
            <div class="admin-chip">
                <div class="admin-avatar" aria-hidden="true">
                    <?= strtoupper(substr($_SESSION['user']['full_name'] ?? 'U', 0, 1)) ?>
                </div>
                <span><?= htmlspecialchars($_SESSION['user']['full_name'] ?? '', ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php else: ?>
            <a href="login.php" class="hero-btn topbar-login-btn">Login</a>
        <?php endif; ?>
    </div>

<?php if (!empty($_SESSION['booking_error'])): ?>
    <p class="fee-notice" role="alert"><i class="fas fa-circle-exclamation" aria-hidden="true"></i>
        <?= htmlspecialchars($_SESSION['booking_error'], ENT_QUOTES, 'UTF-8') ?></p>
    <?php unset($_SESSION['booking_error']); ?>
<?php endif; ?>

<!-- ═══════════════════════════ PACKAGE HELPERS ══════════════════════════════ -->
<?php
function sv_e($v): string { return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8'); }

/**
 * Renders one service card. Services with an inclusions list get the tiered
 * "package" layout; the rest get the simple description layout.
 */
function render_service_card(array $svc, bool $loggedIn): void {
    $downpayment = $svc['price'] * 0.30;
    $isPackage   = !empty($svc['features']);
    $badge       = trim((string) $svc['badge']);
    $bookUrl     = 'book.php?service=' . urlencode($svc['name']);
    ?>
    <div class="card<?= ($isPackage || $badge !== '') ? ' package-card' : '' ?><?= $badge !== '' ? ' popular' : '' ?>">

        <?php if ($badge !== ''): ?>
            <span class="popular-flag"><?= sv_e($badge) ?></span>
        <?php endif; ?>

        <div class="service-header">
            <div>
                <span class="service-icon" aria-hidden="true"></span>
                <h2><?= sv_e($svc['display_name']) ?></h2>
                <?php if (!empty($svc['tier'])): ?>
                    <span class="package-tier"><?= sv_e($svc['tier']) ?></span>
                <?php endif; ?>
                <span class="status-badge"><?= $svc['promo_active'] ? 'Promo' : 'Available' ?></span>
            </div>
        </div>

        <div class="service-body">
            <?php if (!empty($svc['description'])): ?>
                <p class="description"><?= nl2br(sv_e($svc['description'])) ?></p>
            <?php endif; ?>

            <?php if ($isPackage): ?>
            <ul class="feature-list">
                <?php foreach ($svc['features'] as $feature): ?>
                    <li><i class="fas fa-check" aria-hidden="true"></i> <?= sv_e($feature) ?></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>

            <?php if (!empty($svc['addons'])): ?>
                <div class="addon-box">
                    <small>Add-ons</small>
                    <?php foreach ($svc['addons'] as $addon): ?>
                        <p><?= sv_e($addon) ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?php if (!empty($svc['note'])): ?>
                <p class="package-note"><i class="fas fa-circle-info" aria-hidden="true"></i> <?= sv_e($svc['note']) ?></p>
            <?php endif; ?>

            <div class="price-card">
                <small><?= sv_e($svc['price_label']) ?></small>
                <?php if ($svc['promo_active']): ?>
                    <p class="price-was"><s>₱<?= number_format($svc['regular_price'], 2) ?></s></p>
                <?php endif; ?>
                <h3>₱<?= number_format($svc['price'], 2) ?></h3>
                <?php if ($svc['promo_active'] && $svc['promo_ends']): ?>
                    <p class="promo-ends"><i class="fas fa-clock" aria-hidden="true"></i> Promo until <?= sv_e(date('F j, Y', strtotime($svc['promo_ends']))) ?></p>
                <?php endif; ?>
                <div class="down-payment">
                    <span>Required Down Payment (30%)</span>
                    <strong>₱<?= number_format($downpayment, 2) ?></strong>
                </div>
                <p class="field-hint" style="margin:4px 0 0;opacity:.75;font-size:.8rem;">Once approved, you can also choose to pay in full instead.</p>
            </div>
        </div>

        <a href="<?= sv_e($bookUrl) ?>" class="btn" title="Book <?= sv_e($svc['display_name']) ?>">
            <?= $loggedIn ? 'Book Appointment' : 'Login to Book' ?>
        </a>
    </div>
    <?php
}

/** Section notice with {pax_limit} / {extra_rate} filled in. */
function render_section_notice(array $sec, float $extraRate): void {
    if (trim((string) $sec['notice']) === '') {
        return;
    }
    ?>
    <p class="fee-notice">
        <i class="fas fa-circle-info" aria-hidden="true"></i>
        <?= sv_e(pricing_fill_notice($sec['notice'], $extraRate)) ?>
    </p>
    <?php
}
$loggedIn = isset($_SESSION['user']);
?>
<!-- ═══════════════════════════ CATEGORY TABS ════════════════════════════════ -->
<div class="category-tabs" role="tablist" aria-label="Service categories">
    <button type="button" class="category-tab active" id="tabStudio" role="tab"
            aria-selected="true" aria-controls="panelStudio">
        <i class="fas fa-camera-retro" aria-hidden="true"></i> Studio Services
    </button>
    <button type="button" class="category-tab" id="tabEvents" role="tab"
            aria-selected="false" aria-controls="panelEvents">
        <i class="fas fa-champagne-glasses" aria-hidden="true"></i> Events Services
    </button>
</div>

<!-- ═══════════════════════════ STUDIO SERVICES PANEL ════════════════════════ -->
<div class="category-panel" id="panelStudio" role="tabpanel" aria-labelledby="tabStudio">
    <?php if (!$studioSections): ?>
        <p class="calendar-subtitle">No studio services are available right now.</p>
    <?php endif; ?>
    <?php foreach ($studioSections as $sec): ?>
    <section class="package-section">
        <div class="section-heading">
            <h2><?= sv_e($sec['title']) ?></h2>
            <?php if (!empty($sec['subtitle'])): ?><p><?= sv_e($sec['subtitle']) ?></p><?php endif; ?>
        </div>
        <div class="services">
            <?php foreach ($sec['items'] as $svc): render_service_card($svc, $loggedIn); endforeach; ?>
        </div>
        <?php render_section_notice($sec, $extraPersonRate); ?>
    </section>
    <?php endforeach; ?>
    <!-- ═══════════════════════ STUDIO AVAILABILITY CALENDAR ═══════════════════ -->
    <section class="calendar-section" id="studioCalendarSection">
        <h2>Studio Availability</h2>
        <p class="calendar-subtitle">
            Pick a date to see which time slots are still open. Up to 2 studio sessions can be booked per day.
        </p>

        <div class="cal-head">
            <button type="button" class="cal-nav" id="studioCalPrev" aria-label="Previous month">
                <i class="fas fa-chevron-left"></i>
            </button>
            <div class="cal-month" id="studioCalMonth"></div>
            <button type="button" class="cal-nav" id="studioCalNext" aria-label="Next month">
                <i class="fas fa-chevron-right"></i>
            </button>
        </div>

        <div class="day-labels">
            <span class="day-lbl">Sun</span>
            <span class="day-lbl">Mon</span>
            <span class="day-lbl">Tue</span>
            <span class="day-lbl">Wed</span>
            <span class="day-lbl">Thu</span>
            <span class="day-lbl">Fri</span>
            <span class="day-lbl">Sat</span>
        </div>

        <div class="cal-grid" id="studioCalGrid" role="grid" aria-label="Studio availability calendar"></div>

        <hr class="cal-divider">

        <div class="slot-availability" id="studioSlotAvailability">
            <p class="sel-label" id="studioSlotHint">Select an available date above to see open time slots.</p>

            <div class="slot-grid" id="studioSlotGrid" hidden>
                <?php foreach ($studio_slots as $slot): ?>
                    <div class="slot-btn slot-btn--display" data-slot="<?= htmlspecialchars($slot, ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars($slot, ENT_QUOTES, 'UTF-8') ?>
                    </div>
                <?php endforeach; ?>
            </div>

            <button type="button" class="cal-book-btn" id="studioCalBookBtn" hidden>
                Book This Date
            </button>
        </div>

        <div class="cal-legend" aria-label="Studio calendar colour legend">
            <div class="leg-item">
                <span class="leg-dot" style="background: #ffffff"></span>
                Open slot
            </div>
            <div class="leg-item">
                <span class="leg-dot" style="background: #000000"></span>
                Taken slot
            </div>
        </div>
    </section>

</div><!-- /#panelStudio -->

<!-- ═══════════════════════════ EVENTS SERVICES PANEL ════════════════════════ -->
<div class="category-panel" id="panelEvents" role="tabpanel" aria-labelledby="tabEvents" hidden>
    <?php if (!$eventAccordions): ?>
        <p class="calendar-subtitle">No event packages are available right now.</p>
    <?php endif; ?>
    <?php $accIndex = 0; foreach ($eventAccordions as $acc): $accIndex++; $accId = 'acc' . $accIndex; ?>
    <!-- <?= sv_e($acc['heading']) ?> — accordion, collapsed by default -->
    <section class="package-section accordion-section">
        <button type="button" class="accordion-header" id="<?= $accId ?>Btn"
                aria-expanded="false" aria-controls="<?= $accId ?>Body">
            <span class="accordion-header-left">
                <span class="accordion-icon-badge" aria-hidden="true"></span>
                <span class="section-heading">
                    <h2><?php if (!empty($acc['icon']) && preg_match('/^fa-[a-z0-9-]+$/', $acc['icon'])): ?><i class="fas <?= $acc['icon'] ?>" aria-hidden="true"></i> <?php endif; ?><?= sv_e($acc['heading']) ?></h2>
                    <p class="accordion-tap-hint">Click to view all packages</p>
                </span>
            </span>
            <span class="accordion-caret" aria-hidden="true"><i class="fas fa-chevron-down"></i></span>
        </button>

        <div class="accordion-body" id="<?= $accId ?>Body" aria-hidden="true">
            <div class="accordion-body-inner">
                <?php $multi = count($acc['sections']) > 1; foreach ($acc['sections'] as $sec): ?>
                    <?php if ($multi): ?>
                        <h3 class="package-group-title"><?= sv_e($sec['title']) ?></h3>
                    <?php endif; ?>
                    <?php if (!empty($sec['subtitle'])): ?><p class="calendar-subtitle"><?= sv_e($sec['subtitle']) ?></p><?php endif; ?>
                    <div class="services">
                        <?php foreach ($sec['items'] as $svc): render_service_card($svc, $loggedIn); endforeach; ?>
                    </div>
                    <?php render_section_notice($sec, $extraPersonRate); ?>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php endforeach; ?>
    <!-- ═══════════════════════ EVENTS BOOKING CALENDAR ═════════════════════════ -->
    <section class="calendar-section">
        <h2>Events Booking Calendar</h2>
        <p class="calendar-subtitle">
            Click any date to check availability. Click a booked date for details.
        </p>

    <div class="cal-head">
        <button type="button" class="cal-nav" id="calPrev" aria-label="Previous month">
            <i class="fas fa-chevron-left"></i>
        </button>
        <div class="cal-month" id="calMonth"></div>
        <button type="button" class="cal-nav" id="calNext" aria-label="Next month">
            <i class="fas fa-chevron-right"></i>
        </button>
    </div>

    <div class="day-labels">
        <span class="day-lbl">Sun</span>
        <span class="day-lbl">Mon</span>
        <span class="day-lbl">Tue</span>
        <span class="day-lbl">Wed</span>
        <span class="day-lbl">Thu</span>
        <span class="day-lbl">Fri</span>
        <span class="day-lbl">Sat</span>
    </div>

    <div class="cal-grid" id="calGrid" role="grid" aria-label="Booking availability calendar"></div>

    <hr class="cal-divider">

    <div class="selected-info" id="selectedInfo">
        <span class="sel-label">Select an available date to begin your booking</span>
    </div>

    <!-- Legend -->
    <div class="cal-legend" aria-label="Calendar colour legend">
        <div class="leg-item">
            <span class="leg-dot" style="background: #ffffff"></span>
            Available
        </div>
        <div class="leg-item">
            <span class="leg-dot" style="background: #ffffff"></span>
            Approved
        </div>
        <div class="leg-item">
            <span class="leg-dot" style="background: #ffffff"></span>
            Confirmed
        </div>
        <div class="leg-item">
            <span class="leg-dot" style="background: #ffffff"></span>
            Completed
        </div>
        <div class="leg-item">
            <span class="leg-dot" style="background: rgba(0,0,0,0.06); border: 1px dashed #000000;"></span>
            1 booking — 1 more slot open
        </div>
    </div>
    </section>

</div><!-- /#panelEvents -->

<!-- ═══════════════════════════ EVENT MODAL ══════════════════════════════════ -->
<div class="modal-overlay" id="eventModal" role="dialog" aria-modal="true" aria-labelledby="modalTitle">
    <div class="modal-box">
        <button class="modal-close" id="modalClose" aria-label="Close">&times;</button>
        <div class="modal-icon" id="modalIcon"></div>
        <h3 class="modal-title" id="modalTitle"></h3>
        <p class="modal-date"  id="modalDate"></p>
        <span class="modal-status-badge" id="modalStatus"></span>
    </div>
</div>

</main><!-- /.main -->
</div><!-- /.admin-layout -->

<!-- ═══════════════════════════ SCRIPTS ══════════════════════════════════════ -->
<script>
document.addEventListener('DOMContentLoaded', function () {

    // ── Data from PHP: { "2026-08-15": { title, status }, ... } ─────────────
    const eventsByDate = <?php echo json_encode($eventsByDate, JSON_HEX_TAG | JSON_HEX_AMP); ?>;

    // ── DOM refs ───────────────────────────────────────────────────────────
    const modal       = document.getElementById('eventModal');
    const modalClose  = document.getElementById('modalClose');
    const modalIcon   = document.getElementById('modalIcon');
    const modalTitle  = document.getElementById('modalTitle');
    const modalDate   = document.getElementById('modalDate');
    const modalStatus = document.getElementById('modalStatus');
    const calMonthEl  = document.getElementById('calMonth');
    const calGridEl   = document.getElementById('calGrid');
    const calPrevBtn  = document.getElementById('calPrev');
    const calNextBtn  = document.getElementById('calNext');
    const selectedInfoEl = document.getElementById('selectedInfo');

    // ── Status colour map ─────────────────────────────────────────────────
    const statusColors = {
        Approved:  '#000000',
        Confirmed: '#000000',
        Completed: '#000000',
    };

    const serviceIcons = {
        'Silver Package': '', 'Gold Package': '', 'Platinum Package': '',
        'Diamond Package': '', 'Pearl Package': '', 'Amethyst Package': '',
        'Gen Z': '', 'Gen Alpha': '', 'Gen Beta': '',
        'Graduation': '',
        'Photo Studio Only — Package 1': '', 'Photo Studio Only — Package 2': '',
        'Photo Studio Only — Package 3': '', 'Outdoor (Pre-Debut)': '',
        'Studio Rental': '', 'Maternity': '', 'Newborn': '',
    };
    const defaultServiceIcon = '';

    const monthNames = [
        'January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December',
    ];

    const today = new Date();
    today.setHours(0, 0, 0, 0);

    let viewYear  = today.getFullYear();
    let viewMonth = today.getMonth(); // 0-indexed
    let selectedDateStr = null;

    // ── Modal helpers ──────────────────────────────────────────────────────
    function openModal(title, dateStr, status) {
        const formatted = new Date(dateStr + 'T00:00:00').toLocaleDateString('en-PH', {
            weekday: 'long', year: 'numeric', month: 'long', day: 'numeric'
        });

        modalIcon.textContent   = serviceIcons[title] ?? '';
        modalTitle.textContent  = title;
        modalDate.textContent   = formatted;
        modalStatus.textContent = status;
        modalStatus.style.background = statusColors[status] ?? '#000000';
        modal.classList.add('open');
        modalClose.focus();
    }

    function closeModal() {
        modal.classList.remove('open');
    }

    modalClose.addEventListener('click', closeModal);

    modal.addEventListener('click', function (e) {
        if (e.target === modal) closeModal();
    });

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') closeModal();
    });

    // ── Selected-date panel ───────────────────────────────────────────────
    function showSelectedDate(dateStr) {
        selectedDateStr = dateStr;
        const formatted = new Date(dateStr + 'T00:00:00').toLocaleDateString('en-PH', {
            weekday: 'long', year: 'numeric', month: 'long', day: 'numeric'
        });

        selectedInfoEl.innerHTML = `
            <span class="sel-label">Available</span>
            <span class="sel-date">${formatted}</span>
        `;

        // Remember the chosen date so it carries over once a package is picked.
        sessionStorage.setItem('rewind_selected_date', dateStr);
    }

    function resetSelectedInfo() {
        selectedDateStr = null;
        selectedInfoEl.innerHTML = '<span class="sel-label">Select an available date to begin your booking</span>';
    }

    // ── Carry a previously-selected date into the "Book Appointment" links ──
    const rememberedDate = sessionStorage.getItem('rewind_selected_date');
    if (rememberedDate) {
        document.querySelectorAll('a.btn[href^="book.php"]').forEach(function (link) {
            const url = new URL(link.href, window.location.origin);
            url.searchParams.set('date', rememberedDate);
            link.href = url.toString();
        });
    }

    // ── Calendar rendering ────────────────────────────────────────────────
    function toDateStr(y, m, d) {
        return `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
    }

    function renderCalendar() {
        calMonthEl.textContent = `${monthNames[viewMonth]} ${viewYear}`;
        calGridEl.innerHTML = '';

        const firstDay      = new Date(viewYear, viewMonth, 1);
        const startWeekday  = firstDay.getDay();
        const daysInMonth   = new Date(viewYear, viewMonth + 1, 0).getDate();

        // Leading empty cells so the 1st lands on the correct weekday
        for (let i = 0; i < startWeekday; i++) {
            const empty = document.createElement('div');
            empty.className = 'cal-cell empty';
            calGridEl.appendChild(empty);
        }

        for (let day = 1; day <= daysInMonth; day++) {
            const dateStr = toDateStr(viewYear, viewMonth, day);
            const cellDate = new Date(viewYear, viewMonth, day);
            cellDate.setHours(0, 0, 0, 0);

            const cell = document.createElement('div');
            cell.className = 'cal-cell';
            cell.textContent = day;
            cell.setAttribute('role', 'gridcell');

            const bookingsToday = eventsByDate[dateStr] || [];
            const isPast  = cellDate < today;
            const isToday = cellDate.getTime() === today.getTime();

            if (bookingsToday.length >= 2) {
                // Both daily event slots are taken — no further booking possible.
                cell.classList.add('booked');
                const first = bookingsToday[0];
                const color = statusColors[first.status] ?? '#000000';
                cell.style.background   = color + '22';
                cell.style.borderColor  = color + '66';
                cell.style.color        = color;
                cell.title = bookingsToday.map(b => `${b.title} — ${b.status}`).join(' | ');

                cell.addEventListener('click', function () {
                    openModal(
                        bookingsToday.map(b => b.title).join(' & '),
                        dateStr,
                        bookingsToday.map(b => b.status).join(' / ')
                    );
                });
            } else if (isPast) {
                cell.classList.add('past');
            } else {
                if (isToday) cell.classList.add('today');
                if (dateStr === selectedDateStr) cell.classList.add('selected');

                // One event already booked this day — still selectable for the
                // second daily slot, but flagged so it's clear it's not empty.
                if (bookingsToday.length === 1) {
                    cell.classList.add('partial');
                    cell.title = `${bookingsToday[0].title} — ${bookingsToday[0].status} (1 more booking possible today)`;
                }

                cell.addEventListener('click', function () {
                    calGridEl.querySelectorAll('.cal-cell.selected').forEach(function (c) {
                        c.classList.remove('selected');
                    });
                    cell.classList.add('selected');
                    showSelectedDate(dateStr);
                });
            }

            calGridEl.appendChild(cell);
        }
    }

    calPrevBtn.addEventListener('click', function () {
        viewMonth--;
        if (viewMonth < 0) { viewMonth = 11; viewYear--; }
        resetSelectedInfo();
        renderCalendar();
    });

    calNextBtn.addEventListener('click', function () {
        viewMonth++;
        if (viewMonth > 11) { viewMonth = 0; viewYear++; }
        resetSelectedInfo();
        renderCalendar();
    });

    renderCalendar();
});

// ── Studio availability calendar (separate from the Events calendar above:
//    shows open/taken TIME SLOTS per date, not just booked/available) ───────
document.addEventListener('DOMContentLoaded', function () {
    const grid = document.getElementById('studioCalGrid');
    if (!grid) return; // studio panel not on this page

    const bookingsPerDate   = <?php echo json_encode($studioBookingsPerDate, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const takenSlotsPerDate = <?php echo json_encode($studioTakenSlotsPerDate, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const studioSlots       = <?php echo json_encode($studio_slots, JSON_HEX_TAG | JSON_HEX_AMP); ?>;
    const monthEl   = document.getElementById('studioCalMonth');
    const prevBtn   = document.getElementById('studioCalPrev');
    const nextBtn   = document.getElementById('studioCalNext');
    const slotHint  = document.getElementById('studioSlotHint');
    const slotGrid  = document.getElementById('studioSlotGrid');
    const bookBtn   = document.getElementById('studioCalBookBtn');
    const slotBtns  = Array.from(slotGrid.querySelectorAll('.slot-btn'));

    const monthNames = [
        'January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December',
    ];

    const today = new Date();
    today.setHours(0, 0, 0, 0);

    let viewYear  = today.getFullYear();
    let viewMonth = today.getMonth();
    let selectedDateStr = null;

    function toDateStr(y, m, d) {
        return `${y}-${String(m + 1).padStart(2, '0')}-${String(d).padStart(2, '0')}`;
    }

    // Show which of the 5 fixed slots are open vs. taken for a given date.
    function showSlotsForDate(dateStr) {
        selectedDateStr = dateStr;
        const taken = new Set(takenSlotsPerDate[dateStr] || []);

        slotHint.textContent = 'Slots for ' + new Date(dateStr + 'T00:00:00').toLocaleDateString('en-PH', {
            weekday: 'long', month: 'long', day: 'numeric',
        }) + ':';
        slotGrid.hidden = false;

        slotBtns.forEach((btn) => {
            const isTaken = taken.has(btn.dataset.slot);
            btn.classList.toggle('slot-btn--taken', isTaken);
        });

        bookBtn.hidden = false;
    }

    function resetSlots() {
        selectedDateStr = null;
        slotHint.textContent = 'Select an available date above to see open time slots.';
        slotGrid.hidden = true;
        bookBtn.hidden = true;
    }

    bookBtn.addEventListener('click', function () {
        if (!selectedDateStr) return;
        // Same hand-off pattern as the Events calendar: remember the date,
        // then scroll up so the visitor can pick a studio package.
        sessionStorage.setItem('rewind_selected_date', selectedDateStr);
        document.querySelector('#panelStudio .services')?.scrollIntoView({ behavior: 'smooth' });
    });

    function renderStudioCalendar() {
        monthEl.textContent = `${monthNames[viewMonth]} ${viewYear}`;
        grid.innerHTML = '';

        const firstDay     = new Date(viewYear, viewMonth, 1);
        const startWeekday = firstDay.getDay();
        const daysInMonth  = new Date(viewYear, viewMonth + 1, 0).getDate();

        for (let i = 0; i < startWeekday; i++) {
            const empty = document.createElement('div');
            empty.className = 'cal-cell empty';
            grid.appendChild(empty);
        }

        for (let day = 1; day <= daysInMonth; day++) {
            const dateStr  = toDateStr(viewYear, viewMonth, day);
            const cellDate = new Date(viewYear, viewMonth, day);
            cellDate.setHours(0, 0, 0, 0);

            const cell = document.createElement('div');
            cell.className = 'cal-cell';
            cell.textContent = day;
            cell.setAttribute('role', 'gridcell');

            const isPast        = cellDate < today;
            const isToday       = cellDate.getTime() === today.getTime();
            const bookedCount   = bookingsPerDate[dateStr] || 0;
            const isFullyBooked = bookedCount >= 2;

            if (isPast) {
                cell.classList.add('past');
            } else if (isFullyBooked) {
                cell.classList.add('booked');
                cell.title = 'Both studio sessions booked';
            } else {
                if (isToday) cell.classList.add('today');
                if (dateStr === selectedDateStr) cell.classList.add('selected');
                if (bookedCount > 0) {
                    cell.title = `${studioSlots.length - bookedCount} of ${studioSlots.length} slots still open`;
                }

                cell.addEventListener('click', function () {
                    grid.querySelectorAll('.cal-cell.selected').forEach((c) => c.classList.remove('selected'));
                    cell.classList.add('selected');
                    showSlotsForDate(dateStr);
                });
            }

            grid.appendChild(cell);
        }
    }

    prevBtn.addEventListener('click', function () {
        viewMonth--;
        if (viewMonth < 0) { viewMonth = 11; viewYear--; }
        resetSlots();
        renderStudioCalendar();
    });

    nextBtn.addEventListener('click', function () {
        viewMonth++;
        if (viewMonth > 11) { viewMonth = 0; viewYear++; }
        resetSlots();
        renderStudioCalendar();
    });

    renderStudioCalendar();
});

const sidebarToggle = document.getElementById('sidebarToggle');
const sidebarEl = document.getElementById('sidebar');
sidebarToggle?.addEventListener('click', () => {
    const open = sidebarEl.classList.toggle('open');
    sidebarToggle.setAttribute('aria-expanded', open);
});

// ── Category tabs (Studio Services / Events Services) ──────────────────────
(function () {
    const tabs = {
        tabStudio: document.getElementById('panelStudio'),
        tabEvents: document.getElementById('panelEvents'),
    };
    Object.keys(tabs).forEach((tabId) => {
        const btn = document.getElementById(tabId);
        btn?.addEventListener('click', () => {
            Object.keys(tabs).forEach((otherId) => {
                const otherBtn = document.getElementById(otherId);
                const panel = tabs[otherId];
                const isActive = otherId === tabId;
                otherBtn.classList.toggle('active', isActive);
                otherBtn.setAttribute('aria-selected', isActive ? 'true' : 'false');
                panel.hidden = !isActive;
            });
        });
    });
})();

// ── Accordions (Wedding / Debut) ────────────────────────────────────────────
(function () {
    document.querySelectorAll('.accordion-header').forEach((btn) => {
        btn.addEventListener('click', () => {
            const body = document.getElementById(btn.getAttribute('aria-controls'));
            const isOpen = btn.getAttribute('aria-expanded') === 'true';
            btn.setAttribute('aria-expanded', String(!isOpen));
            body.setAttribute('aria-hidden', String(isOpen));
            body.classList.toggle('open', !isOpen);
        });
    });
})();
</script>

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollUser();</script>

</body>
</html>