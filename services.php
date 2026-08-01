<?php
session_start();
include 'db.php';
 
// ── Safe current page ─────────────────────────────────────────────────────────
$current = basename($_SERVER['PHP_SELF']);
 
// ── Services list ─────────────────────────────────────────────────────────────
// NOTE: Move this to a `services` DB table and replace with mysqli_query()
//       to let admins manage services without editing code.

// Wedding photo + video packages (see wedding-packages-reference.jpg)
$weddingPackages = [
    [
        'name'     => 'Silver Package',
        'tier'     => 'Wedding Day Only',
        'icon'     => '💍',
        'price'    => 29999,
        'features' => [
            'Wedding Day Photoshoot',
            'Wedding Video — Same Day Edit Highlights',
            'Full Video, Ceremony to Reception',
            '2 Photographers on wedding day',
            'USB Flash Drive',
        ],
        'note' => 'LED screen / LCD projector not included. Highlights posted on FB, max 5 days.',
    ],
    [
        'name'     => 'Gold Package',
        'tier'     => 'Prenup + Wedding Day',
        'icon'     => '💛',
        'price'    => 32999,
        'popular'  => true,
        'features' => [
            'Prenup Photoshoot',
            'Wedding Day Photoshoot',
            'Wedding Video — Same Day Edit Highlights',
            'Full Video, Ceremony to Reception',
            '2 Photographers on wedding day',
            'USB Flash Drive',
        ],
        'note' => 'LED screen / LCD projector not included. Highlights posted on FB, max 5 days.',
    ],
    [
        'name'     => 'Platinum Package',
        'tier'     => 'Prenup + Wedding Day + Video',
        'icon'     => '👑',
        'price'    => 38999,
        'features' => [
            'Prenup Photoshoot',
            'Prenup Video',
            'Wedding Day Photoshoot',
            'Wedding Video — Same Day Edit Highlights',
            'Full Video, Ceremony to Reception',
            '2 Photographers on wedding day',
            'USB Flash Drive',
        ],
        'note' => 'LED screen / LCD projector not included. Highlights posted on FB, max 5 days.',
    ],
];

// Prenup / portrait photo packages (see portrait-packages-reference.jpg)
$portraitPackages = [
    [
        'name'     => 'Diamond Package',
        'tier'     => 'Prenup and Wedding Day',
        'icon'     => '💎',
        'price'    => 19999,
        'features' => [
            'Prenup Photoshoot',
            'Wedding Photo Coverage',
            '2 Photographers',
            'Photo Highlights within 5 days',
            'Full Photos in 12–15 weeks',
            'All Enhanced Soft Copies',
            'Flashdrive for Soft Copies',
        ],
    ],
    [
        'name'     => 'Pearl Package',
        'tier'     => 'On The Day',
        'icon'     => '🤍',
        'price'    => 14499,
        'popular'  => true,
        'features' => [
            'Wedding Photo Coverage',
            '2 Photographers',
            'Photo Highlights within 5 days',
            'Full Photos in 12–15 weeks',
            'All Enhanced Soft Copies',
            'Flashdrive for Soft Copies',
        ],
    ],
    [
        'name'     => 'Amethyst Package',
        'tier'     => 'Prenup Only',
        'icon'     => '💜',
        'price'    => 7999,
        'features' => [
            'Prenup Photoshoot',
            'All Enhanced Soft Copies (via link)',
        ],
        'addons' => [
            'Studio, per hour — +₱1,000',
            'Makeup at our studio — +₱300',
        ],
    ],
];

// Other à la carte services
$services = [
    [
        'name'  => 'Debut',
        'desc'  => 'Celebrate your 18th birthday with elegant portraits and a personalised highlight reel.',
        'price' => 8000,
        'icon'  => '🌸',
    ],
    [
        'name'  => 'Graduation',
        'desc'  => 'Professional graduation photoshoot and coverage to mark your milestone.',
        'price' => 3000,
        'icon'  => '🎓',
    ],
    [
        'name'  => 'Pre-Birthday',
        'desc'  => 'Creative themed photoshoots tailored to your personality and style.',
        'price' => 3500,
        'icon'  => '🎂',
    ],
];
 
// ── Calendar events query ─────────────────────────────────────────────────────
// Keyed by date (Y-m-d) since the booking rules only ever allow one active
// booking per date — this is what the custom calendar grid below reads from.
$eventsByDate = [];

$eventsQuery = mysqli_query($conn, "
    SELECT event_date, service_name, status
    FROM bookings
    WHERE status IN ('Approved', 'Confirmed', 'Completed')
");

if (!$eventsQuery) {
    error_log("Bookings calendar query failed: " . mysqli_error($conn));
} else {
    while ($row = mysqli_fetch_assoc($eventsQuery)) {
        $dateKey = date('Y-m-d', strtotime($row['event_date']));
        $eventsByDate[$dateKey] = [
            'title'  => htmlspecialchars($row['service_name'], ENT_QUOTES, 'UTF-8'),
            'status' => htmlspecialchars($row['status'], ENT_QUOTES, 'UTF-8'),
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Our Services – Rewind Studio and Prints</title>
    <link rel="icon" type="image/jpeg" href="logo.jpg">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="services_v11.css">
 
    <style>
        /* ── Modal overlay ───────────────────────────────────────────────────── */
        .modal-overlay {
            display: none;
            position: fixed;
            inset: 0;
            background: #ffffff;
            z-index: 9999;
            justify-content: center;
            align-items: center;
            padding: 1rem;
        }
        .modal-overlay.open { display: flex; }
 
        .modal-box {
            background: #ffffff;
            backdrop-filter: blur(14px);
            -webkit-backdrop-filter: blur(14px);
            border: 1px solid #000000;
            border-top: 2px solid #000000;
            border-radius: 18px;
            padding: 2rem 2.25rem;
            max-width: 420px;
            width: 100%;
            box-shadow: 0 1px 3px rgba(0,0,0,0.15);
            position: relative;
            animation: modalIn .22s ease;
            text-align: center;
        }
        @keyframes modalIn {
            from { transform: translateY(30px); opacity: 0; }
            to   { transform: translateY(0);    opacity: 1; }
        }
 
        .modal-close {
            position: absolute;
            top: .85rem; right: 1rem;
            background: #ffffff;
            border: none;
            font-size: 1.4rem;
            cursor: pointer;
            color: #000000;
            line-height: 1;
            transition: color 0.2s ease;
        }
        .modal-close:hover { color: #000000; }
 
        .modal-icon  { font-size: 2.2rem; margin-bottom: .5rem; }
        .modal-title {
            font-family: 'Playfair Display', serif;
            font-size: 1.35rem;
            font-weight: 700;
            margin: 0 0 .4rem;
            color: #000000;
        }
        .modal-date  { color: #000000; margin-bottom: .9rem; font-size: .95rem; }
        .modal-status-badge {
            display: inline-block;
            padding: .3rem .9rem;
            border-radius: 20px;
            font-size: .78rem;
            font-weight: 600;
            letter-spacing: 0.03em;
            color: #000000;
            background: #ffffff !important;
            border: 1px solid #000000;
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

<!-- ═══════════════════════════ PACKAGE HELPER ═══════════════════════════════ -->
<?php
/**
 * Renders one tiered package card (used for both wedding & portrait groups).
 */
function render_package_card(array $pkg, bool $loggedIn): void {
    $downpayment = $pkg['price'] * 0.30;
    ?>
    <div class="card package-card<?= !empty($pkg['popular']) ? ' popular' : '' ?>">

        <?php if (!empty($pkg['popular'])): ?>
            <span class="popular-flag">Most Booked</span>
        <?php endif; ?>

        <div class="service-header">
            <div>
                <span class="service-icon" aria-hidden="true"><?= $pkg['icon'] ?></span>
                <h2><?= htmlspecialchars($pkg['name'], ENT_QUOTES, 'UTF-8') ?></h2>
                <span class="package-tier"><?= htmlspecialchars($pkg['tier'], ENT_QUOTES, 'UTF-8') ?></span>
                <span class="status-badge">Available</span>
            </div>
        </div>

        <div class="service-body">
            <ul class="feature-list">
                <?php foreach ($pkg['features'] as $feature): ?>
                    <li><i class="fas fa-check" aria-hidden="true"></i> <?= htmlspecialchars($feature, ENT_QUOTES, 'UTF-8') ?></li>
                <?php endforeach; ?>
            </ul>

            <?php if (!empty($pkg['addons'])): ?>
                <div class="addon-box">
                    <small>Add-ons</small>
                    <?php foreach ($pkg['addons'] as $addon): ?>
                        <p><?= htmlspecialchars($addon, ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <div class="price-card">
                <small>Package Price</small>
                <h3>₱<?= number_format($pkg['price'], 2) ?></h3>
                <div class="down-payment">
                    <span>Required Down Payment (30%)</span>
                    <strong>₱<?= number_format($downpayment, 2) ?></strong>
                </div>
            </div>

            <?php if (!empty($pkg['note'])): ?>
                <p class="package-note"><i class="fas fa-circle-info" aria-hidden="true"></i> <?= htmlspecialchars($pkg['note'], ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
        </div>

        <?php if ($loggedIn): ?>
            <a href="book.php?service=<?= urlencode($pkg['name']) ?>"
               class="btn"
               title="Book <?= htmlspecialchars($pkg['name'], ENT_QUOTES, 'UTF-8') ?>">
                Book Appointment
            </a>
        <?php else: ?>
            <a href="login.php" class="btn">Login to Book</a>
        <?php endif; ?>

    </div>
    <?php
}
$loggedIn = isset($_SESSION['user']);
?>

<!-- ═══════════════════════════ WEDDING PACKAGES ════════════════════════════ -->
<section class="package-section">
    <div class="section-heading">
        <h2>Photo &amp; Video Wedding Packages</h2>
        <p>Choose the coverage that fits your big day.</p>
    </div>

    <div class="services">
        <?php foreach ($weddingPackages as $pkg): render_package_card($pkg, $loggedIn); endforeach; ?>
    </div>

    <p class="fee-notice">
        <i class="fas fa-circle-info" aria-hidden="true"></i>
        We charge an out-of-town fee (OOTF) based on location distance. Transportation and OOTF are
        separate charges, as the OOTF serves as compensation for the shooters' travel time.
        Transportation, food entrances, and similar costs are not included in the package.
    </p>
</section>

<!-- ═══════════════════════════ PRENUP / PORTRAIT PACKAGES ══════════════════ -->
<section class="package-section">
    <div class="section-heading">
        <h2>Prenup &amp; Portrait Packages</h2>
        <p>Diamond, Pearl, and Amethyst — photo-only coverage options.</p>
    </div>

    <div class="services">
        <?php foreach ($portraitPackages as $pkg): render_package_card($pkg, $loggedIn); endforeach; ?>
    </div>
</section>

<!-- ═══════════════════════════ OTHER SERVICES ══════════════════════════════ -->
<section class="package-section">
    <div class="section-heading">
        <h2>Other Services</h2>
        <p>À la carte shoots for every milestone.</p>
    </div>

    <div class="services">
        <?php foreach ($services as $service):
            $downpayment = $service['price'] * 0.30;
        ?>
        <div class="card">

            <div class="service-header">
                <div>
                    <span class="service-icon" aria-hidden="true"><?= $service['icon'] ?></span>
                    <h2><?= htmlspecialchars($service['name'], ENT_QUOTES, 'UTF-8') ?></h2>
                    <span class="status-badge">Available</span>
                </div>
            </div>

            <div class="service-body">
                <p class="description">
                    <?= htmlspecialchars($service['desc'], ENT_QUOTES, 'UTF-8') ?>
                </p>

                <div class="price-card">
                    <small>Starting Price</small>
                    <h3>₱<?= number_format($service['price'], 2) ?></h3>
                    <div class="down-payment">
                        <span>Required Down Payment (30%)</span>
                        <strong>₱<?= number_format($downpayment, 2) ?></strong>
                    </div>
                </div>

                <!-- Workflow steps — decorative/informational only, not user-specific -->
                <div class="workflow" aria-label="Booking process">
                    <div class="step">
                        <span aria-hidden="true">1.</span> Submit Booking
                    </div>
                    <div class="step">
                        <span aria-hidden="true">2.</span> Admin Approval
                    </div>
                    <div class="step">
                        <span aria-hidden="true">3.</span> Pay Down Payment
                    </div>
                    <div class="step">
                        <span aria-hidden="true">4.</span> Booking Confirmed
                    </div>
                </div>
            </div>

            <?php if ($loggedIn): ?>
                <a href="book.php?service=<?= urlencode($service['name']) ?>"
                   class="btn"
                   title="Book <?= htmlspecialchars($service['name'], ENT_QUOTES, 'UTF-8') ?>">
                    Book Appointment
                </a>
            <?php else: ?>
                <a href="login.php" class="btn">Login to Book</a>
            <?php endif; ?>

        </div>
        <?php endforeach; ?>
    </div>
</section>


 
<!-- ═══════════════════════════ CALENDAR ════════════════════════════════════ -->
<section class="calendar-section">
    <h2>Booking Calendar</h2>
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
    </div>
</section>
 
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
        'Silver Package': '💍', 'Gold Package': '💛', 'Platinum Package': '👑',
        'Diamond Package': '💎', 'Pearl Package': '🤍', 'Amethyst Package': '💜',
        Debut: '🌸', Graduation: '🎓', 'Pre-Birthday': '🎂',
    };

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

        modalIcon.textContent   = serviceIcons[title] ?? '📅';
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
            <span class="sel-label">✅ Available</span>
            <span class="sel-date">${formatted}</span>
            <button type="button" class="cal-book-btn" id="calBookBtn">
                Book This Date
            </button>
        `;

        document.getElementById('calBookBtn').addEventListener('click', function () {
            // Remember the chosen date so it carries over once a package is picked.
            sessionStorage.setItem('rewind_selected_date', dateStr);
            document.querySelector('.services').scrollIntoView({ behavior: 'smooth' });
        });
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

            const booking = eventsByDate[dateStr];
            const isPast  = cellDate < today;
            const isToday = cellDate.getTime() === today.getTime();

            if (booking) {
                cell.classList.add('booked');
                const color = statusColors[booking.status] ?? '#000000';
                cell.style.background   = color + '22';
                cell.style.borderColor  = color + '66';
                cell.style.color        = color;
                cell.title = `${booking.title} — ${booking.status}`;

                cell.addEventListener('click', function () {
                    openModal(booking.title, dateStr, booking.status);
                });
            } else if (isPast) {
                cell.classList.add('past');
            } else {
                if (isToday) cell.classList.add('today');
                if (dateStr === selectedDateStr) cell.classList.add('selected');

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

const sidebarToggle = document.getElementById('sidebarToggle');
const sidebarEl = document.getElementById('sidebar');
sidebarToggle?.addEventListener('click', () => {
    const open = sidebarEl.classList.toggle('open');
    sidebarToggle.setAttribute('aria-expanded', open);
});
</script>
 
</body>
</html>