<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/downpayment_helpers.php';
require_once __DIR__ . '/pricing_helpers.php';

// Free up dates held by Approved bookings that were never paid within 7 days
expire_overdue_downpayments($conn);

if (!isset($_SESSION['user']) && empty($_SESSION['guest'])) {
    // Remember exactly which service (and date) they asked for, so that after
    // they log in / sign up / continue as guest we send them straight back here.
    require_once __DIR__ . '/auth_redirect.php';
    remember_post_login_redirect($_SERVER['REQUEST_URI'] ?? 'book.php');
    header("Location: login.php");
    exit();
}

// Works whether this visitor is a logged-in member or a guest (guests
// don't get a `users` row — and therefore no $_SESSION['user'] — until
// they actually submit a booking; see process_booking.php).
$displayName = $_SESSION['user']['full_name'] ?? $_SESSION['guest_name'] ?? 'Guest';

$service = htmlspecialchars($_GET['service'] ?? 'Selected Service');

// Current prices come from pricing_helpers.php (editable in admin_pricing.php).
$prices = get_service_prices($conn);

// The 5 fixed time slots studio bookings choose from.
$studio_slots = ['9:00-10:00 am', '10:30-11:30 am', '1:00-2:00 pm', '2:30-3:30 pm', '4:00-5:00 pm'];


$service_key  = $_GET['service'] ?? '';
$service_info = $prices[$service_key] ?? null;

// Unknown, hidden or expired service — send them back to pick one.
if ($service_info === null) {
    header("Location: services.php");
    exit();
}

$price        = $service_info['price'];
$category     = $service_info['category'];
$is_studio    = ($category === 'studio');
$bookingForm  = $service_info['booking_form'];

// Which fields to ask for is set per service on admin_services.php:
//   studio_birthday — studio session that also records the celebrant's birthday
//   studio_rental   — studio space only, no per-person fee
//   prenup          — event without required church / reception
//   debut           — event that only needs date, time, location, phone, notes
$show_birthday_field = ($bookingForm === 'studio_birthday');
$isDebut             = ($bookingForm === 'debut');
$needsChurchRecept   = ($bookingForm === 'wedding');
$downPayment  = $price * 0.30;

// Every studio service covers up to $freePaxLimit pax; every additional
// person costs $extraPersonRate (this mirrors the same rate process_booking.php enforces
// server-side — see there for the authoritative calculation).
$appliesExtraFee = $is_studio && $bookingForm !== 'studio_rental'; // studio rentals are not charged per person
$freePaxLimit    = PRICING_FREE_PAX_LIMIT;
$extraPersonRate = get_extra_person_rate($conn);

// Pre-fill the date if the user picked one on the homepage first.
$prefillDate = '';
if (!empty($_GET['date'])) {
    $d = DateTime::createFromFormat('Y-m-d', $_GET['date']);
    if ($d && $d->format('Y-m-d') === $_GET['date'] && $_GET['date'] >= date('Y-m-d')) {
        $prefillDate = $_GET['date'];
    }
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

/* ── Real availability for the calendar, scoped to THIS category ─────────
   Studio and Events are tracked on separate calendars (two different
   people handle studio vs. event bookings), enforced server-side in
   process_booking.php:

     - Studio bookings run on 5 fixed time slots per day. A date is only
       "fully booked" on the calendar once ALL 5 slots are taken — with
       2, 3, or 4 slots taken, the date stays open and the slot picker
       just grays out the individual slots that are already reserved.
       This lets multiple studio sessions land on the same date as long
       as they're in different slots.
     - Event/wedding bookings have no slot system (just a free-text
       event_time), so only ONE event can be booked per day. */
$horizon_start = date('Y-m-d');
$horizon_end   = date('Y-m-d', strtotime('+6 months'));

$booked_stmt = $conn->prepare("
    SELECT event_date, event_time
    FROM   bookings
    WHERE  event_date BETWEEN ? AND ?
    AND    category = ?
    AND    status NOT IN ('Cancelled', 'Rejected')
");
$booked_stmt->bind_param('sss', $horizon_start, $horizon_end, $category);
$booked_stmt->execute();
$booked_result = $booked_stmt->get_result();

$bookings_per_date = [];   // date => count, this category only
$taken_slots_per_date = [];  // date => [slot, slot, ...] — studio only
while ($row = $booked_result->fetch_assoc()) {
    $d = $row['event_date'];
    $bookings_per_date[$d] = ($bookings_per_date[$d] ?? 0) + 1;
    if ($is_studio) {
        $taken_slots_per_date[$d][] = $row['event_time'];
    }
}

// A date is "fully booked" on the calendar:
//   - Studio bookings: only once ALL 5 fixed time slots on that date are
//     taken. Two bookings on the same day is fine as long as they're in
//     different slots — that's the whole point of having slots.
//   - Event bookings: as soon as ONE event is booked on that date
//     (no slot system here, just a free-text event_time).
if ($is_studio) {
    $total_slots = count($studio_slots);
    $booked_dates = array_keys(array_filter(
        $taken_slots_per_date,
        fn($slots) => count(array_unique($slots)) >= $total_slots
    ));
} else {
    $booked_dates = array_keys(array_filter($bookings_per_date, fn($c) => $c >= 1));
}

$booked_dates_json     = json_encode(array_values($booked_dates));
$taken_slots_json      = json_encode($taken_slots_per_date);
$studio_slots_json     = json_encode($studio_slots);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Book a Session — Rewind Studio</title>
    <link rel="stylesheet" href="bookingv2.css?v=<?= @filemtime(__DIR__ . '/bookingv2.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        /* ── Non-refundable down payment notice ── */
        .refund-notice {
            display: flex;
            gap: 10px;
            align-items: flex-start;
            padding: 14px 16px;
            margin: 0;
            background: #fff8e1;
            border: 1px solid #f0dca0;
            border-radius: 12px;
            box-shadow: 0 1px 2px rgba(16,16,20,0.03);
            font-size: .88rem;
            line-height: 1.4;
        }
        .refund-notice i { margin-top: 3px; }
        .refund-agree {
            display: flex;
            gap: 8px;
            align-items: flex-start;
            margin: 0;
            font-size: .9rem;
            cursor: pointer;
        }
        .refund-agree input { margin-top: 3px; }

        /* ── Required-field marker ── */
        .req { color: #d00000; font-weight: 700; }
        .req-legend { font-size: .85rem; margin: 0; opacity: .8; }
    </style>
</head>
<body>

<div class="admin-layout">

<?php include 'customer_sidebar.php'; ?>

<main class="main">

    <div class="topbar">
        <div class="topbar-left">
            <button class="sidebar-toggle" id="sidebarToggle"
                    aria-label="Toggle navigation" aria-expanded="false">
                <i class="fas fa-bars" aria-hidden="true"></i>
            </button>
            <div>
                <p class="topbar-eyebrow">
                    <a href="services.php" style="color:inherit;text-decoration:none;">
                        <i class="fas fa-arrow-left" style="font-size:0.75rem;"></i> Back to Services
                    </a>
                </p>
                <h1 class="topbar-title">Book Appointment</h1>
            </div>
        </div>
        <div class="admin-chip">
            <div class="admin-avatar" aria-hidden="true">
                <?= strtoupper(substr($displayName, 0, 1)) ?>
            </div>
            <span><?php echo htmlspecialchars($displayName); ?></span>
        </div>
    </div>

<!-- ── Booking form ── -->
<section class="booking-section">
<div class="booking-card booking-card--wide">

    <h2>Book Your Session</h2>
    <p class="subtitle">
        Pick an open date on the calendar, fill in your details, and our team will review your request before payment is required.
    </p>

    <?php if (isset($_SESSION['booking_success'])): ?>
        <div class="glass-message success">
            <i class="fas fa-circle-check"></i>
            <?php echo $_SESSION['booking_success']; unset($_SESSION['booking_success']); ?>
        </div>
    <?php endif; ?>

    <?php if (isset($_SESSION['booking_error'])): ?>
        <div class="glass-message error">
            <i class="fas fa-circle-exclamation"></i>
            <?php echo $_SESSION['booking_error']; unset($_SESSION['booking_error']); ?>
        </div>
    <?php endif; ?>

<form action="process_booking.php" method="POST" id="bookingForm">
    <input type="hidden" name="service_name" value="<?php echo $service; ?>">
    <input type="hidden" name="csrf_token" value="<?php echo htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
    <input type="hidden" name="event_date" id="event_date" value="<?php echo htmlspecialchars($prefillDate, ENT_QUOTES, 'UTF-8'); ?>">

    <div class="booking-shell">

        <!-- ═══ LEFT: calendar + time + process + notes ═══ -->
        <div class="booking-col booking-col--left">

            <p class="req-legend"><span class="req" aria-hidden="true">*</span> Required field</p>

            <div class="calendar-card">
                <div class="cal-card-head">
                    <h3>Choose your date<span class="req" aria-hidden="true"> *</span></h3>
                    <div class="cal-nav">
                        <button type="button" class="cal-nav-btn" id="calPrev" aria-label="Previous month">
                            <i class="fas fa-chevron-left" aria-hidden="true"></i>
                        </button>
                        <span class="cal-month-label" id="calMonthLabel"></span>
                        <button type="button" class="cal-nav-btn" id="calNext" aria-label="Next month">
                            <i class="fas fa-chevron-right" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div class="cal-weekdays">
                    <span>S</span><span>M</span><span>T</span><span>W</span><span>T</span><span>F</span><span>S</span>
                </div>
                <div class="cal-grid" id="calGrid"></div>

                <div class="cal-legend">
                    <span><i class="cal-dot cal-dot--selected"></i> Selected</span>
                    <span><i class="cal-dot cal-dot--booked"></i> Fully booked</span>
                </div>

                <p class="cal-selected-readout" id="calSelectedReadout">No date selected yet.</p>
                <p class="cal-error" id="calError" hidden>Please select an available date.</p>
            </div>

            <?php if ($is_studio): ?>
            <div class="form-group">
                <label>
                    <i class="fas fa-clock" style="color: #000000;margin-right:6px;"></i>Time to Book — choose your time slot<span class="req" aria-hidden="true"> *</span>
                </label>
                <div class="slot-grid" id="slotGrid">
                    <?php foreach ($studio_slots as $slot): ?>
                        <button type="button" class="slot-btn" data-slot="<?= htmlspecialchars($slot, ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($slot, ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    <?php endforeach; ?>
                </div>
                <small class="field-hint">Slots already taken on your selected date are grayed out. As long as a slot is free, you can still book that date.</small>
                <input type="hidden" id="event_time" name="event_time" required>
                <p class="cal-error" id="slotError" hidden>Please select a date and an available time slot.</p>
            </div>
            <?php else: ?>
            <div class="form-group">
                <label for="event_time">
                    <i class="fas fa-clock" style="color: #000000;margin-right:6px;"></i><?= $isDebut ? 'Event Time' : 'Wedding Time' ?><span class="req" aria-hidden="true"> *</span>
                </label>
                <input
                    type="time"
                    id="event_time"
                    name="event_time"
                    required>
                <small class="field-hint">Only 1 event can be booked per day.</small>
            </div>
            <?php endif; ?>

            <!-- ═══ Booking process (moved from right column) ═══ -->
            <div class="process-card">
                <h3>Booking process</h3>

                <div class="step">
                    <div class="step-num">1</div>
                    Submit your booking request below
                </div>
                <div class="step">
                    <div class="step-num">2</div>
                    Wait for admin review and approval
                </div>
                <div class="step">
                    <div class="step-num">3</div>
                    Pay your required payment (non-refundable)
                </div>
                <div class="step">
                    <div class="step-num">4</div>
                    Your session is confirmed — we'll see you there!
                </div>
            </div>

            <!-- ═══ Additional notes (moved from right column) ═══ -->
            <div class="form-group notes-group">
                <label for="notes">
                    <i class="fas fa-pen-to-square" style="color: #000000;margin-right:6px;"></i>Additional Notes
                </label>
                <textarea
                    id="notes"
                    name="notes"
                    rows="4"
                    placeholder="Tell us more about your event — theme, special requests, etc."></textarea>
            </div>

        </div><!-- /.booking-col--left -->

        <!-- ═══ RIGHT: summary + details ═══ -->
        <div class="booking-col booking-col--right">

            <div class="summary-card">
                <h3>Selected Package</h3>

                <div class="summary-row">
                    <span>Package</span>
                    <strong><?php echo $service; ?></strong>
                </div>

                <div class="summary-row">
                    <span>Starting Price</span>
                    <strong>₱<?php echo number_format($price, 2); ?></strong>
                </div>

                <div class="summary-row" id="extraFeeRow" hidden>
                    <span>Extra Person Fee</span>
                    <strong id="extraFeeValue">₱0.00</strong>
                </div>

                <div class="summary-row">
                    <span>Required Down Payment (30%)</span>
                    <strong class="highlight" id="downPaymentValue">₱<?php echo number_format($downPayment, 2); ?></strong>
                </div>
                <small class="field-hint" style="display:block;margin-top:6px;">
                    <i class="fas fa-circle-info" aria-hidden="true"></i> This is a preview only — once your booking is approved, you can choose to pay this 30% down payment or pay the full package price instead. Payment is non-refundable and must be made within <?php echo (int) DOWNPAYMENT_DEADLINE_DAYS; ?> days of approval, otherwise the booking is cancelled automatically.
                </small>
            </div>

            <h3 class="section-title">Your Details</h3>

            <?php
            // Contact number field (same markup for every booking type).
            ob_start(); ?>
                <div class="form-group">
                    <label for="phone_display">
                        <i class="fas fa-phone" style="color: #000000;margin-right:6px;"></i>Contact Number<span class="req" aria-hidden="true"> *</span>
                    </label>
                    <div class="phone-field" id="phoneField">
                        <span class="phone-prefix"><i class="fas fa-phone-flip" aria-hidden="true"></i>+63</span>
                        <input type="tel" id="phone_display" class="phone-input" inputmode="numeric"
                               autocomplete="tel-national" maxlength="12" placeholder="917 123 4567"
                               aria-describedby="phoneHint" required>
                        <i class="fas phone-status-icon" id="phoneStatusIcon" aria-hidden="true"></i>
                    </div>
                    <small class="field-hint" id="phoneHint">We'll only use this to reach you about your booking.</small>
                    <input type="hidden" id="phone" name="phone">
                </div>
            <?php $phoneGroup = ob_get_clean(); ?>

            <?php if ($is_studio): ?>
            <!-- ═══ STUDIO SHOOT FIELDS ═══ -->
            <input type="hidden" id="location" name="location" value="Rewind Studio and Prints — main studio">

            <div class="field-section">
                <h4 class="field-section-title">Contact &amp; Session</h4>
                <div class="form-row">
                    <?= $phoneGroup ?>
                    <div class="form-group">
                        <label for="shoot_type"><i class="fas fa-camera" style="color:#000000;margin-right:6px;"></i>Shoot Type<span class="req" aria-hidden="true"> *</span></label>
                        <input type="text" id="shoot_type" name="shoot_type" placeholder="e.g. Pre-Debut, Family, Maternity" required>
                    </div>
                </div>
            </div>

            <div class="field-section">
                <h4 class="field-section-title">Celebrant</h4>
                <div class="form-row">
                    <div class="form-group">
                        <label for="celebrant_name">Name of Celebrant</label>
                        <input type="text" id="celebrant_name" name="celebrant_name" placeholder="Full name (if applicable)">
                    </div>
                    <div class="form-group">
                        <label for="celebrant_nickname">Nickname of Celebrant</label>
                        <input type="text" id="celebrant_nickname" name="celebrant_nickname" placeholder="Nickname">
                    </div>
                </div>
            </div>

            <div class="field-section">
                <h4 class="field-section-title">Session Details</h4>
                <div class="form-row">
                    <div class="form-group">
                        <label for="family_count">Total # of People<?= $appliesExtraFee ? '<span class="req" aria-hidden="true"> *</span>' : '' ?></label>
                        <input type="number" id="family_count" name="family_count" min="1" max="<?= PRICING_MAX_PAX ?>" placeholder="e.g. 4"<?= $appliesExtraFee ? ' required' : '' ?>>
                        <?php if ($appliesExtraFee): ?>
                        <small class="field-hint">Up to <?= (int) $freePaxLimit ?> included. Extra person: +<?= htmlspecialchars(pricing_peso($extraPersonRate), ENT_QUOTES, 'UTF-8') ?> each beyond <?= (int) $freePaxLimit ?>. 3 years old and below shoot free.</small>
                        <?php else: ?>
                        <small class="field-hint">No extra-person fee for this service.</small>
                        <?php endif; ?>
                    </div>
                    <?php if ($show_birthday_field): ?>
                    <div class="form-group">
                        <label for="celebrant_birthday">Birthday</label>
                        <input type="date" id="celebrant_birthday" name="celebrant_birthday">
                    </div>
                    <?php endif; ?>
                </div>
                <div class="form-group">
                    <label for="theme"><i class="fas fa-palette" style="color:#000000;margin-right:6px;"></i>Theme</label>
                    <input type="text" id="theme" name="theme" placeholder="e.g. Rustic, Pastel, Studio Classic">
                </div>
            </div>

            <?php else: ?>
            <!-- ═══ WEDDING / DEBUT / EVENT FIELDS ═══ -->
            <div class="field-section">
                <h4 class="field-section-title">Venue &amp; Contact</h4>
                <div class="form-row">
                    <div class="form-group">
                        <label for="location">
                            <i class="fas fa-location-dot" style="color: #000000;margin-right:6px;"></i><?= $isDebut ? 'Event Location' : 'Venue / Address' ?><span class="req" aria-hidden="true"> *</span>
                        </label>
                        <input type="text" id="location" name="location" placeholder="Enter the venue or address" required>
                    </div>
                    <?= $phoneGroup ?>
                </div>
            </div>

            <?php if (!$isDebut): ?>
            <div class="field-section">
                <h4 class="field-section-title">Client Details</h4>
                <div class="form-row">
                    <div class="form-group">
                        <label for="client_address">Address<span class="req" aria-hidden="true"> *</span></label>
                        <input type="text" id="client_address" name="client_address" placeholder="Your home address" maxlength="255" required>
                    </div>
                    <div class="form-group">
                        <label for="coordination_name">Coordination Name</label>
                        <input type="text" id="coordination_name" name="coordination_name" placeholder="Coordinator's name (optional)" maxlength="255">
                        <small class="field-hint">If you already have a wedding coordinator</small>
                    </div>
                </div>
            </div>

            <div class="field-section">
                <h4 class="field-section-title">Event Details</h4>
                <div class="form-row">
                    <div class="form-group">
                        <label for="event_type">Event<span class="req" aria-hidden="true"> *</span></label>
                        <input type="text" id="event_type" name="event_type" placeholder="e.g. Ceremony &amp; Reception" maxlength="255" required>
                    </div>
                    <div class="form-group">
                        <label for="church">Church<?= $needsChurchRecept ? '<span class="req" aria-hidden="true"> *</span>' : '' ?></label>
                        <input type="text" id="church" name="church" placeholder="Church name" maxlength="255"<?= $needsChurchRecept ? ' required' : '' ?>>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group">
                        <label for="reception">Reception<?= $needsChurchRecept ? '<span class="req" aria-hidden="true"> *</span>' : '' ?></label>
                        <input type="text" id="reception" name="reception" placeholder="Reception venue" maxlength="255"<?= $needsChurchRecept ? ' required' : '' ?>>
                    </div>
                </div>

                <!-- Prenup: date picker + location (both optional) -->
                <div class="form-row">
                    <div class="form-group">
                        <label for="prenup_date">
                            <i class="fas fa-calendar-days" style="color:#000000;margin-right:6px;"></i>Prenup Date <span style="font-weight:400;">(if any)</span>
                        </label>
                        <input type="date" id="prenup_date" name="prenup_date" min="<?= date('Y-m-d') ?>">
                    </div>
                    <div class="form-group">
                        <label for="prenup_location">
                            <i class="fas fa-location-dot" style="color:#000000;margin-right:6px;"></i>Prenup Location <span style="font-weight:400;">(if any)</span>
                        </label>
                        <input type="text" id="prenup_location" name="prenup_location" placeholder="Where is the prenup shoot?" maxlength="200">
                    </div>
                </div>
            </div>
            <?php endif; /* !$isDebut */ ?>
            <?php endif; ?>

            <!-- ═══ Non-refundable payment notice + acknowledgment ═══ -->
            <div class="submit-block">
            <div class="refund-notice" role="note">
                <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
                <div>
                    <strong>Payment is non-refundable.</strong>
                    Once you pay for an approved booking — whether the 30% down payment or the full amount — it cannot be refunded.
                </div>
            </div>

            <label class="refund-agree" for="agreeNonRefundable">
                <input type="checkbox" name="agree_nonrefundable" value="1" id="agreeNonRefundable" required>
                <span>I understand that my payment is non-refundable.<span class="req" aria-hidden="true"> *</span></span>
            </label>

            <button type="submit" class="glass-btn">
                <i class="fas fa-paper-plane" style="margin-right:8px;"></i>Submit Booking Request
            </button>
            </div><!-- /.submit-block -->

        </div><!-- /.booking-col--right -->

    </div>
</form>

</div>
</section>

<script>
    // The homepage may have stashed a chosen date in sessionStorage;
    // it's already been applied to the form above, so clear it now.
    sessionStorage.removeItem('rewind_selected_date');

    // ── Calendar: real availability, driven by the server ──────────────
    (function () {
        const bookedDates = <?php echo $booked_dates_json; ?>;
        const bookedSet = new Set(bookedDates);

        const hiddenDate    = document.getElementById('event_date');
        const grid          = document.getElementById('calGrid');
        const monthLabel    = document.getElementById('calMonthLabel');
        const readout       = document.getElementById('calSelectedReadout');
        const errorMsg      = document.getElementById('calError');
        const prevBtn       = document.getElementById('calPrev');
        const nextBtn       = document.getElementById('calNext');

        const todayStr = new Date().toISOString().slice(0, 10);
        let viewDate = hiddenDate.value ? new Date(hiddenDate.value + 'T00:00:00') : new Date();
        viewDate.setDate(1);

        const monthNames = ['January','February','March','April','May','June',
                             'July','August','September','October','November','December'];

        function toDateStr(y, m, d) {
            const mm = String(m + 1).padStart(2, '0');
            const dd = String(d).padStart(2, '0');
            return `${y}-${mm}-${dd}`;
        }

        function render() {
            const y = viewDate.getFullYear();
            const m = viewDate.getMonth();
            monthLabel.textContent = `${monthNames[m]} ${y}`;

            const firstDay = new Date(y, m, 1).getDay();
            const daysInMonth = new Date(y, m + 1, 0).getDate();

            grid.innerHTML = '';

            for (let i = 0; i < firstDay; i++) {
                const blank = document.createElement('div');
                blank.className = 'cal-cell cal-cell--blank';
                grid.appendChild(blank);
            }

            for (let d = 1; d <= daysInMonth; d++) {
                const dateStr = toDateStr(y, m, d);
                const cell = document.createElement('button');
                cell.type = 'button';
                cell.className = 'cal-cell';
                cell.textContent = d;

                const isPast   = dateStr < todayStr;
                const isBooked = bookedSet.has(dateStr);
                const isSelected = dateStr === hiddenDate.value;

                if (isPast) {
                    cell.classList.add('cal-cell--past');
                    cell.disabled = true;
                    cell.setAttribute('aria-disabled', 'true');
                } else if (isBooked) {
                    cell.classList.add('cal-cell--booked');
                    cell.disabled = true;
                    cell.title = 'Booked — not available';
                    cell.setAttribute('aria-label', `${dateStr} — Booked, not available`);
                    cell.setAttribute('aria-disabled', 'true');
                } else {
                    cell.classList.add('cal-cell--open');
                    cell.addEventListener('click', () => {
                        hiddenDate.value = dateStr;
                        errorMsg.hidden = true;
                        render();
                        window.refreshSlotAvailability?.(dateStr);
                    });
                }

                if (isSelected) cell.classList.add('cal-cell--selected');

                grid.appendChild(cell);
            }
        }

        function updateReadout() {
            if (!hiddenDate.value) {
                readout.textContent = 'No date selected yet.';
                return;
            }
            const d = new Date(hiddenDate.value + 'T00:00:00');
            readout.textContent = 'Selected: ' + d.toLocaleDateString('en-US', {
                weekday: 'long', month: 'long', day: 'numeric', year: 'numeric'
            });
        }

        prevBtn.addEventListener('click', () => {
            viewDate.setMonth(viewDate.getMonth() - 1);
            render();
        });
        nextBtn.addEventListener('click', () => {
            viewDate.setMonth(viewDate.getMonth() + 1);
            render();
        });

        const originalRender = render;
        render = function () {
            originalRender();
            updateReadout();
        };

        render();

        document.getElementById('bookingForm').addEventListener('submit', (e) => {
            if (!hiddenDate.value) {
                e.preventDefault();
                errorMsg.hidden = false;
                document.querySelector('.calendar-card').scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            const slotHidden = document.getElementById('event_time');
            const slotErrorEl = document.getElementById('slotError');
            if (slotErrorEl && slotHidden && !slotHidden.value) {
                e.preventDefault();
                slotErrorEl.hidden = false;
                document.getElementById('slotGrid')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            }
        });
    })();

    // ── Time slot picker (studio bookings only) ─────────────────────────
    (function () {
        const slotGrid = document.getElementById('slotGrid');
        if (!slotGrid) return; // this is a wedding/event booking — no fixed slots

        const takenSlotsPerDate = <?= $taken_slots_json ?: '{}' ?>;
        const hiddenTime = document.getElementById('event_time');
        const hiddenDateEl = document.getElementById('event_date');
        const slotError = document.getElementById('slotError');
        const buttons = Array.from(slotGrid.querySelectorAll('.slot-btn'));

        function refresh(dateStr) {
            const taken = new Set(takenSlotsPerDate[dateStr] || []);
            buttons.forEach((btn) => {
                const slot = btn.dataset.slot;
                const isTaken = taken.has(slot);
                btn.disabled = isTaken;
                btn.classList.toggle('slot-btn--taken', isTaken);
                if (isTaken && btn.classList.contains('slot-btn--selected')) {
                    btn.classList.remove('slot-btn--selected');
                    hiddenTime.value = '';
                }
            });
        }

        buttons.forEach((btn) => {
            btn.addEventListener('click', () => {
                if (btn.disabled) return;
                buttons.forEach((b) => b.classList.remove('slot-btn--selected'));
                btn.classList.add('slot-btn--selected');
                hiddenTime.value = btn.dataset.slot;
                if (slotError) slotError.hidden = true;
            });
        });

        window.refreshSlotAvailability = refresh;
        if (hiddenDateEl.value) refresh(hiddenDateEl.value);
    })();

    // ── Phone field: live formatting + validation ──────────────────────
    // Visible field only ever holds the 10-digit local part (9XXXXXXXXX).
    // The hidden #phone field carries the full "+639XXXXXXXXX" value that
    // process_booking.php validates and stores.
    (function () {
        const display  = document.getElementById('phone_display');
        const hidden   = document.getElementById('phone');
        const wrap     = document.getElementById('phoneField');
        const hint     = document.getElementById('phoneHint');
        const icon     = document.getElementById('phoneStatusIcon');
        const form     = display.closest('form');

        const defaultHint = hint.textContent;

        function digitsOnly(value) {
            return value.replace(/\D/g, '').slice(0, 10);
        }

        function formatGrouped(digits) {
            // 917 123 4567
            return digits.replace(/(\d{3})(\d{0,3})(\d{0,4})/, (m, a, b, c) => {
                return [a, b, c].filter(Boolean).join(' ');
            });
        }

        function setState(state) {
            wrap.classList.remove('is-valid', 'is-invalid');
            icon.classList.remove('fa-circle-check', 'fa-circle-exclamation');
            icon.style.display = 'none';

            if (state === 'valid') {
                wrap.classList.add('is-valid');
                icon.classList.add('fa-circle-check');
                icon.style.display = 'block';
                hint.textContent = defaultHint;
                hint.classList.remove('field-hint--error');
            } else if (state === 'invalid') {
                wrap.classList.add('is-invalid');
                icon.classList.add('fa-circle-exclamation');
                icon.style.display = 'block';
                hint.textContent = 'Enter a valid 10-digit mobile number starting with 9.';
                hint.classList.add('field-hint--error');
            } else {
                hint.textContent = defaultHint;
                hint.classList.remove('field-hint--error');
            }
        }

        function sync() {
            const digits = digitsOnly(display.value);
            display.value = formatGrouped(digits);

            const isComplete = digits.length === 10;
            const isValid = isComplete && digits.charAt(0) === '9';

            hidden.value = isValid ? '+63' + digits : '';

            if (digits.length === 0) {
                setState('idle');
            } else if (isValid) {
                setState('valid');
            } else if (isComplete) {
                setState('invalid');
            } else {
                wrap.classList.remove('is-valid', 'is-invalid');
                icon.style.display = 'none';
                hint.textContent = defaultHint;
                hint.classList.remove('field-hint--error');
            }
        }

        display.addEventListener('input', sync);
        display.addEventListener('blur', () => {
            if (display.value && !hidden.value) setState('invalid');
        });

        form.addEventListener('submit', (e) => {
            sync();
            if (!hidden.value) {
                e.preventDefault();
                setState('invalid');
                display.focus();
            }
        });
    })();
</script>

<script>
    // ── Studio services: live extra-person fee (admin-set rate per pax beyond the limit) ────
    // This is a preview only — process_booking.php recalculates the real
    // fee server-side from the submitted family_count, so this can't be
    // tampered with to lower the actual down payment. The actual payment
    // plan (down payment vs. pay in full) is chosen later, at payment time.
    (function () {
        const familyCountInput = document.getElementById('family_count');
        if (!familyCountInput) return; // not a studio booking

        const appliesExtraFee = <?= $appliesExtraFee ? 'true' : 'false' ?>;
        const basePrice       = <?= json_encode((float) $price) ?>;
        const freePaxLimit    = <?= (int) $freePaxLimit ?>;
        const extraPersonRate = <?= json_encode((float) $extraPersonRate) ?>;

        if (!appliesExtraFee) return; // event/wedding packages don't charge per-head

        const extraFeeRow   = document.getElementById('extraFeeRow');
        const extraFeeValue = document.getElementById('extraFeeValue');
        const downPaymentEl = document.getElementById('downPaymentValue');

        function peso(n) {
            return '₱' + n.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        }

        function recalc() {
            const count = parseInt(familyCountInput.value, 10);
            const extraPax = (Number.isFinite(count) && count > freePaxLimit) ? count - freePaxLimit : 0;
            const extraFee = extraPax * extraPersonRate;
            const total = basePrice + extraFee;
            const downPayment = total * 0.30;

            if (extraFee > 0) {
                extraFeeRow.hidden = false;
                extraFeeValue.textContent = peso(extraFee);
            } else {
                extraFeeRow.hidden = true;
            }

            downPaymentEl.textContent = peso(downPayment);
        }

        familyCountInput.addEventListener('input', recalc);
        recalc();
    })();
</script>

<script>
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});
</script>

</main><!-- /.main -->
</div><!-- /.admin-layout -->

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollUser();</script>

</body>
</html>