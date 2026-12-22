<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';

// ── Already logged in → go to dashboard ──────────────────────────────────────
if (isset($_SESSION['user'])) {
    header("Location: dashboard.php");
    exit();
}

// ── Reviews query (limit to 6, with error handling) ──────────────────────────
$reviews     = null;
$reviewCount = 0;

$reviewQuery = mysqli_query($conn, "
    SELECT
        r.rating,
        r.feedback,
        u.full_name,
        b.service_name,
        r.created_at
    FROM reviews r
    INNER JOIN bookings b ON r.booking_id = b.id
    INNER JOIN users  u ON b.user_id    = u.id
    ORDER BY r.created_at DESC
    LIMIT 6
");

if (!$reviewQuery) {
    error_log("Reviews query failed: " . mysqli_error($conn));
} else {
    $reviews     = $reviewQuery;
    $reviewCount = mysqli_num_rows($reviewQuery);
}

$current = basename($_SERVER['PHP_SELF']);

// ── Photo galleries (read from gallery/event and gallery/studio) ────────────
require_once __DIR__ . '/gallery_helpers.php';
$galleries = rewind_galleries();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Rewind Studio and Print</title>
    <link rel="icon" type="image/jpeg" href="logo.jpg">
    <link rel="stylesheet" href="dashboard_v12.css?v=<?= @filemtime(__DIR__ . '/dashboard_v12.css') ?>">
    <?php rewind_gallery_styles(); ?>
    <link rel="stylesheet" href="index-extra.css?v=<?= @filemtime(__DIR__ . '/index-extra.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body class="photo-page home-page">
<svg width="0" height="0" style="position:absolute" aria-hidden="true"><filter id="clear-white" color-interpolation-filters="sRGB"><feColorMatrix values="0 0 0 0 0  0 0 0 0 0  0 0 0 0 0  -0.2126 -0.7152 -0.0722 1 0"/></filter></svg>

<div class="admin-layout">

<?php include 'public_sidebar.php'; ?>

<main class="main">

    <div class="topbar">
        <div class="topbar-left">
            <button class="sidebar-toggle" id="sidebarToggle"
                    aria-label="Toggle navigation" aria-expanded="false">
                <i class="fas fa-bars" aria-hidden="true"></i>
            </button>
            <div>
                <p class="topbar-eyebrow">Welcome to</p>
                <h1 class="topbar-title">Rewind Studio and Print</h1>
            </div>
        </div>
        <a href="login.php" class="hero-btn topbar-login-btn">Login</a>
    </div>

<!-- ═══════════════════════════ LOGOUT TOAST (if redirected after logout) ════ -->
<?php if (isset($_GET['logged_out']) && $_GET['logged_out'] === '1'): ?>
    <div class="logout-toast" id="logout-message">
        <i class="fas fa-check-circle" aria-hidden="true"></i>
        You have been logged out successfully.
    </div>
<?php endif; ?>

<!-- ═══════════════════════════ HERO ═════════════════════════════════════════ -->
<section class="hero">
    <div class="hero-container">

        <div class="hero-content">
            <h1>Wind Back Your Memories</h1>
            <p>
           Welcome to Rewind Studio — where unforgettable moments become timeless memories. We specialize in wedding and event photography and videography, along with professional studio portrait sessions, capturing every smile, emotion, and milestone with creativity and excellence.

            </p>
            <div class="hero-actions">
                <a href="services.php" class="hero-btn">Explore Services</a>
                <a href="login.php"    class="hero-btn hero-btn--outline">Book Now</a>
            </div>
        </div>

        <div class="hero-image">
            <img src="logo.jpg" alt="Rewind Studio and Print showcase">
        </div>

    </div>
</section>

<!-- ═══════════════════════════ SAMPLE WORKS ════════════════════════════════ -->
<section class="portfolio">
    <h2 class="section-title">Our Sample Works</h2>

    <div class="portfolio-container">

        <?php $eventCount = rewind_gallery_count($galleries, 'event'); ?>
        <div class="portfolio-item" data-gallery-open="event">
            <img src="wedding.png" alt="Wedding photography sample by Rewind Studio">
            <div class="portfolio-text">
                <h3>Wedding Video & Photography</h3>
                <p>
                    Timeless and cinematic wedding coverage that captures every emotional
                    and beautiful moment of your special day.
                </p>
                <div class="portfolio-actions">
                    <button type="button" class="portfolio-view-btn" data-gallery-open="event">
                        <i class="fas fa-images" aria-hidden="true"></i> View event gallery
                    </button>
                    <?php if ($eventCount): ?>
                    <span class="portfolio-count"><?= $eventCount ?> <?= $eventCount === 1 ? 'photo' : 'photos' ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <?php $studioCount = rewind_gallery_count($galleries, 'studio'); ?>
        <div class="portfolio-item" data-gallery-open="studio">
            <img src="sample.jpg" alt="Studio and event coverage sample by Rewind Studio">
            <div class="portfolio-text">
                <h3>Studio Photography Coverage</h3>
                <p>
                    High-quality portraits, debuts, graduations, and events professionally
                    captured and printed by Rewind Studio.
                </p>
                <div class="portfolio-actions">
                    <button type="button" class="portfolio-view-btn" data-gallery-open="studio">
                        <i class="fas fa-images" aria-hidden="true"></i> View studio gallery
                    </button>
                    <?php if ($studioCount): ?>
                    <span class="portfolio-count"><?= $studioCount ?> <?= $studioCount === 1 ? 'photo' : 'photos' ?></span>
                    <?php endif; ?>
                </div>
            </div>
        </div>

    </div>
</section>

<!-- ═══════════════════════════ WHY CHOOSE US ════════════════════════════════ -->
<section class="features">
    <h2 class="section-title">Why Choose Rewind Studio and Print?</h2>

    <div class="features-grid">

        <div class="feature-card">
            <div class="icon" aria-hidden="true">📸</div>
            <h3>Professional Team</h3>
            <p>Experienced photographers and editors dedicated to capturing your best moments.</p>
        </div>

        <div class="feature-card">
            <div class="icon" aria-hidden="true">⏰</div>
            <h3>Flexible Schedule</h3>
            <p>Book sessions at your most convenient time for events and photoshoots.</p>
        </div>

       

        <div class="feature-card">
            <div class="icon" aria-hidden="true">💎</div>
            <h3>Modern Equipment</h3>
            <p>Professional cameras, lighting, and gear for crystal-clear results.</p>
        </div>

        <div class="feature-card">
            <div class="icon" aria-hidden="true">🎨</div>
            <h3>Creative Editing</h3>
            <p>Stylish retouching and cinematic edits to make your photos stand out.</p>
        </div>

    </div>
</section>

<!-- ═══════════════════════════ REVIEWS ══════════════════════════════════════ -->
<section class="reviews-section">
    <h2 class="section-title">What Our Customers Say</h2>

    <div class="reviews-grid">

        <?php if ($reviews && $reviewCount > 0): ?>

            <?php while ($review = mysqli_fetch_assoc($reviews)): ?>
                <div class="review-card">

                    <!-- Star rating -->
                    <div class="review-stars"
                         aria-label="Rating: <?= (int)$review['rating'] ?> out of 5">
                        <?php
                        $rating = (int)$review['rating'];
                        echo str_repeat('<i class="fas fa-star" aria-hidden="true"></i>', $rating);
                        echo str_repeat('<i class="far fa-star" aria-hidden="true"></i>', 5 - $rating);
                        ?>
                    </div>

                    <!-- Feedback -->
                    <p class="review-feedback">
                        "<?php echo htmlspecialchars($review['feedback'], ENT_QUOTES, 'UTF-8'); ?>"
                    </p>

                    <!-- Reviewer name -->
                    <h4>— <?php echo htmlspecialchars($review['full_name'], ENT_QUOTES, 'UTF-8'); ?></h4>

                    <!-- Service booked -->
                    <p class="review-service">
                        <i class="fas fa-camera" aria-hidden="true"></i>
                        <?php echo htmlspecialchars($review['service_name'], ENT_QUOTES, 'UTF-8'); ?>
                    </p>

                </div>
            <?php endwhile; ?>

        <?php else: ?>
            <div class="review-empty">
                <h3>No Reviews Yet</h3>
                <p>Customer reviews will appear here after ratings are submitted.</p>
            </div>
        <?php endif; ?>

    </div>
</section>

<!-- ═══════════════════════════ CTA BANNER ═══════════════════════════════════ -->
<section class="cta-banner">
    <div class="cta-content">
        <h2>Ready to Book Your Session?</h2>
        <p>Create an account or log in to reserve your preferred date.</p>
        <div class="cta-actions">
            <a href="login.php" class="hero-btn">Create Account</a>
            <a href="login.php"    class="hero-btn hero-btn--outline">Log In</a>
        </div>
    </div>
</section>

<!-- ═══════════════════════════ FOOTER ═══════════════════════════════════════ -->
<footer class="footer">
    <div class="footer-container">

        <div class="footer-section">
            <h3>Contact Us</h3>
            <a class="footer-map-link" href="https://www.google.com/maps/search/?api=1&query=Rewind+Studio+and+Print&query_place_id=ChIJU1taa8NLqjMRYs7lX9gWUKQ" target="_blank" rel="noopener noreferrer" title="View on Google Maps">
                <p>📍 2F Elly Hill Rd, Manga District, Tagbilaran City, 6300 Bohol <span class="footer-map-hint">(view on Google Maps)</span></p>
            </a>
            <p>📞 0955-382-6475</p>
            <p>✉️ rewindstudio88@gmail.com</p>
        </div>

        <div class="footer-section center">
            <h2>Rewind Studio and Print</h2>
            <p>Wind Back Your Memories</p>
            <div class="social-icons">
                <a href="https://www.facebook.com/rewindstudioandprint"
                   target="_blank"
                   rel="noopener noreferrer"
                   aria-label="Visit our Facebook page">
                    <i class="fab fa-facebook-f"></i>
                </a>
            </div>
        </div>

        <div class="footer-section">
            <h3>Business Hours</h3>
            <p>Mon – Sat: 9:00 AM – 5:00 PM</p>
            <p>Including Sunday</p>
        </div>

    </div>

    <div class="footer-bottom">
        <p>© <?php echo date('Y'); ?> Rewind Studio and Print. All Rights Reserved.</p>
    </div>
</footer>

</main><!-- /.main -->

</div><!-- /.admin-layout -->

<!-- ═══════════════════════════ GALLERY POP-UP ══════════════════════════════ -->
<?php rewind_gallery_dialog($galleries); ?>

<!-- ═══════════════════════════ SCRIPTS ══════════════════════════════════════ -->
<script>
document.addEventListener('DOMContentLoaded', () => {

    // ── Auto-dismiss logout toast ──────────────────────────────────────────
    const msg = document.getElementById('logout-message');
    if (msg) {
        setTimeout(() => {
            msg.style.transition = 'opacity .5s ease';
            msg.style.opacity    = '0';
            setTimeout(() => msg.remove(), 500);
        }, 3000);
    }

});

// ── Sidebar toggle (mobile) ─────────────────────────────────────────────────
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});
</script>

</body>
</html> 