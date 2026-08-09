<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");

if (!isset($_SESSION['user']) && empty($_SESSION['guest'])) {
    header("Location: login.php");
    exit();
}

// Works whether this visitor is a logged-in member or a guest (guests
// don't get a `users` row — and therefore no $_SESSION['user'] — until
// they actually submit a booking; see process_booking.php).
$displayName = $_SESSION['user']['full_name'] ?? $_SESSION['guest_name'] ?? 'Guest';

$service = htmlspecialchars($_GET['service'] ?? 'Selected Service');

$prices = [
    // Wedding photo & video packages
    "Silver Package"   => ['price' => 29999, 'category' => 'event'],
    "Gold Package"     => ['price' => 32999, 'category' => 'event'],
    "Platinum Package" => ['price' => 38999, 'category' => 'event'],

    // Prenup / portrait packages
    "Diamond Package"  => ['price' => 19999, 'category' => 'event'],
    "Pearl Package"    => ['price' => 14499, 'category' => 'event'],
    "Amethyst Package" => ['price' => 7999,  'category' => 'event'],

    // Debut (on-the-day) packages
    "Gen Z"     => ['price' => 27499, 'category' => 'event'],
    "Gen Alpha" => ['price' => 30499, 'category' => 'event'],
    "Gen Beta"  => ['price' => 36499, 'category' => 'event'],

    // Pre-Birthday (pre-debut) studio & outdoor sessions
    "Photo Studio Only — Package 1" => ['price' => 3500, 'category' => 'studio'],
    "Photo Studio Only — Package 2" => ['price' => 4500, 'category' => 'studio'],
    "Photo Studio Only — Package 3" => ['price' => 5500, 'category' => 'studio'],
    "Outdoor (Pre-Debut)"           => ['price' => 7500, 'category' => 'studio'],

    // Family shoot
    "Family Shoot — Quick Session" => ['price' => 2200, 'category' => 'studio'],
    "Family Shoot — Full Session"  => ['price' => 3500, 'category' => 'studio'],

    // Other services
    "Graduation"    => ['price' => 3000, 'category' => 'studio'],
    "Studio Rental" => ['price' => 1000, 'category' => 'studio'],
    "Maternity"     => ['price' => 3000, 'category' => 'studio'],
    "Newborn"       => ['price' => 3500, 'category' => 'studio'],
];

// The 5 fixed time slots studio bookings choose from.
$studio_slots = ['9:00-10:00', '10:30-11:30', '1:00-2:00', '2:30-3:30', '4:00-5:00'];

$service_key  = $_GET['service'] ?? '';
$service_info = $prices[$service_key] ?? ['price' => 0, 'category' => 'event'];
$price        = $service_info['price'];
$category     = $service_info['category'];
$is_studio    = ($category === 'studio');

// Only the Pre-Birthday / Pre-Debut sessions are actually tied to a
// celebrant's birthday — Studio Rental, Family Shoot, Graduation,
// Maternity, and Newborn have no birthday to record.
$birthdayRelatedServices = [
    'Photo Studio Only — Package 1',
    'Photo Studio Only — Package 2',
    'Photo Studio Only — Package 3',
    'Outdoor (Pre-Debut)',
];
$show_birthday_field = in_array($service_key, $birthdayRelatedServices, true);
$downPayment  = $price * 0.30;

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
   Studio and Events are tracked on separate calendars: up to 2 bookings
   per day are allowed in EACH pool (two different people handle studio
   vs. event bookings), enforced server-side in process_booking.php. A
   date shows as "fully booked" here only once this category has reached
   2 bookings on it — a date with 2 studio bookings can still be booked
   for a wedding, and vice versa. */
$horizon_start = date('Y-m-d');
$horizon_end   = date('Y-m-d', strtotime('+6 months'));

$booked_stmt = $conn->prepare("
    SELECT event_date, event_time
    FROM   bookings
    WHERE  event_date BETWEEN ? AND ?
    AND    category = ?
    AND    status != 'Cancelled'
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

// A date is "fully booked" on the calendar once this category has 2.
$booked_dates = array_keys(array_filter($bookings_per_date, fn($c) => $c >= 2));
$booked_dates_json     = json_encode(array_values($booked_dates));
$taken_slots_json      = json_encode($taken_slots_per_date);
$studio_slots_json     = json_encode($studio_slots);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Book a Session — Rewind Studio</title>
    <link rel="stylesheet" href="bookingv2.css?v=2">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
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

        <!-- ═══ LEFT: calendar + time ═══ -->
        <div class="booking-col booking-col--left">

            <div class="calendar-card">
                <div class="cal-card-head">
                    <h3>Choose your date</h3>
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
                    <i class="fas fa-clock" style="color: #000000;margin-right:6px;"></i>Time to Book — choose your time slot
                </label>
                <div class="slot-grid" id="slotGrid">
                    <?php foreach ($studio_slots as $slot): ?>
                        <button type="button" class="slot-btn" data-slot="<?= htmlspecialchars($slot, ENT_QUOTES, 'UTF-8') ?>">
                            <?= htmlspecialchars($slot, ENT_QUOTES, 'UTF-8') ?>
                        </button>
                    <?php endforeach; ?>
                </div>
                <small class="field-hint">Slots already taken on your selected date are grayed out. Two studio sessions can be booked per day.</small>
                <input type="hidden" id="event_time" name="event_time" required>
                <p class="cal-error" id="slotError" hidden>Please select a date and an available time slot.</p>
            </div>
            <?php else: ?>
            <div class="form-group">
                <label for="event_time">
                    <i class="fas fa-clock" style="color: #000000;margin-right:6px;"></i>Wedding Time
                </label>
                <input
                    type="time"
                    id="event_time"
                    name="event_time"
                    required>
                <small class="field-hint">Up to 2 events can be booked per day.</small>
            </div>
            <?php endif; ?>

        </div>

        <!-- ═══ RIGHT: summary, process, details ═══ -->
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

                <div class="summary-row">
                    <span>Required Down Payment (30%)</span>
                    <strong class="highlight">₱<?php echo number_format($downPayment, 2); ?></strong>
                </div>
            </div>

            <div class="process-card">
                <h3>How it works</h3>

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
                    Pay the required 30% down payment
                </div>
                <div class="step">
                    <div class="step-num">4</div>
                    Your session is confirmed — we'll see you there!
                </div>
            </div>

            <?php if ($is_studio): ?>
            <!-- ═══ STUDIO SHOOT FIELDS ═══ -->
            <input type="hidden" id="location" name="location" value="Rewind Studio and Prints — main studio">

            <div class="form-row">
                <div class="form-group">
                    <label for="phone_display">
                        <i class="fas fa-phone" style="color: #000000;margin-right:6px;"></i>Contact Number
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

                <div class="form-group">
                    <label for="shoot_type"><i class="fas fa-camera" style="color:#000000;margin-right:6px;"></i>Shoot Type</label>
                    <input type="text" id="shoot_type" name="shoot_type" placeholder="e.g. Pre-Debut, Family, Maternity" required>
                </div>
            </div>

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

            <div class="form-row">
                <div class="form-group">
                    <label for="family_count">Total # of Family (max 5 pax)</label>
                    <input type="number" id="family_count" name="family_count" min="1" placeholder="e.g. 4">
                    <small class="field-hint">Extra person: +₱100 each. 3 years old and below shoot free.</small>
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

            <?php else: ?>
            <!-- ═══ WEDDING / EVENT FIELDS ═══ -->
            <div class="form-row">
                <div class="form-group">
                    <label for="location">
                        <i class="fas fa-location-dot" style="color: #000000;margin-right:6px;"></i>Venue / Address
                    </label>
                    <input type="text" id="location" name="location" placeholder="Enter the venue or address" required>
                </div>

                <div class="form-group">
                    <label for="phone_display">
                        <i class="fas fa-phone" style="color: #000000;margin-right:6px;"></i>Contact Number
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
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="client_address">Address</label>
                    <input type="text" id="client_address" name="client_address" placeholder="Your home address">
                </div>
                <div class="form-group">
                    <label for="coordination_name">Coordination Name <span style="font-weight:400;">(if booked through a coordinator)</span></label>
                    <input type="text" id="coordination_name" name="coordination_name" placeholder="Optional">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="event_type">Event</label>
                    <input type="text" id="event_type" name="event_type" placeholder="e.g. Ceremony &amp; Reception">
                </div>
                <div class="form-group">
                    <label for="church">Church</label>
                    <input type="text" id="church" name="church" placeholder="Church name">
                </div>
            </div>

            <div class="form-row">
                <div class="form-group">
                    <label for="reception">Reception</label>
                    <input type="text" id="reception" name="reception" placeholder="Reception venue">
                </div>
                <div class="form-group">
                    <label for="prenup_info">Prenup (if any)</label>
                    <input type="text" id="prenup_info" name="prenup_info" placeholder="Date/location, if you have one booked">
                </div>
            </div>
            <?php endif; ?>

            <div class="form-group">
                <label for="notes">
                    <i class="fas fa-pen-to-square" style="color: #000000;margin-right:6px;"></i>Additional Notes
                </label>
                <textarea
                    id="notes"
                    name="notes"
                    rows="4"
                    placeholder="Tell us more about your event — theme, special requests, etc."></textarea>
            </div>

            <button type="submit" class="glass-btn">
                <i class="fas fa-paper-plane" style="margin-right:8px;"></i>Submit Booking Request
            </button>

        </div>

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
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});
</script>

</main><!-- /.main -->
</div><!-- /.admin-layout -->

</body>
</html>