<?php
/**
 * reviews.php — Public "Customer Reviews" page
 *
 * Rebuilt to reuse the exact same reviews-section / review-card markup and
 * stylesheet (dashboard_v12.css) as index.php and dashboard.php, plus the
 * standard site header/footer from theme.css — instead of a bespoke layout
 * that depended on a reviews.css file that wasn't present in this project,
 * leaving the page unstyled.
 */
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';

$loggedInNow = isset($_SESSION['user']);
$userName    = $_SESSION['user']['full_name'] ?? '';
$current     = basename($_SERVER['PHP_SELF']);

$query = "
    SELECT
        r.rating,
        r.feedback,
        r.created_at,
        u.full_name,
        b.service_name
    FROM reviews r
    JOIN users u    ON r.user_id    = u.id
    LEFT JOIN bookings b ON r.booking_id = b.id
    ORDER BY r.created_at DESC
";

$result      = mysqli_query($conn, $query);
$reviewCount = $result ? mysqli_num_rows($result) : 0;

if (!$result) {
    error_log("Reviews query failed: " . mysqli_error($conn));
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Customer Reviews — Rewind Studio and Prints</title>
    <link rel="icon" type="image/jpeg" href="logo.jpg">
    <link rel="stylesheet" href="dashboard_v12.css?v=<?= @filemtime(__DIR__ . '/dashboard_v12.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
</head>
<body class="photo-page">

<?php if ($loggedInNow): ?>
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
                    <a href="dashboard.php" style="color:inherit;text-decoration:none;">
                        <i class="fas fa-arrow-left" style="font-size:0.75rem;"></i> Back to Home
                    </a>
                </p>
                <h1 class="topbar-title">Customer Reviews</h1>
            </div>
        </div>
        <div class="admin-chip">
            <div class="admin-avatar" aria-hidden="true">
                <?= strtoupper(substr($userName, 0, 1)) ?>
            </div>
            <span><?= htmlspecialchars($userName, ENT_QUOTES, 'UTF-8') ?></span>
        </div>
    </div>
<?php else: ?>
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
                <p class="topbar-eyebrow">
                    <a href="index.php" style="color:inherit;text-decoration:none;">
                        <i class="fas fa-arrow-left" style="font-size:0.75rem;"></i> Back to Home
                    </a>
                </p>
                <h1 class="topbar-title">Customer Reviews</h1>
            </div>
        </div>
        <a href="login.php" class="hero-btn topbar-login-btn">Login</a>
    </div>
<?php endif; ?>

<!-- ═══════════════════════════ REVIEWS ══════════════════════════════════════ -->
<section class="reviews-section">
    <h2 class="section-title">What Our Customers Say</h2>

    <div class="reviews-grid">
        <?php if ($result && $reviewCount > 0): ?>
            <?php while ($review = mysqli_fetch_assoc($result)): ?>
                <div class="review-card">

                    <div class="review-stars"
                         aria-label="Rating: <?= (int) $review['rating'] ?> out of 5">
                        <?php
                        $rating = (int) $review['rating'];
                        echo str_repeat('<i class="fas fa-star" aria-hidden="true"></i>', $rating);
                        echo str_repeat('<i class="far fa-star" aria-hidden="true"></i>', 5 - $rating);
                        ?>
                    </div>

                    <p class="review-feedback">
                        "<?= htmlspecialchars($review['feedback'], ENT_QUOTES, 'UTF-8') ?>"
                    </p>

                    <h4>— <?= htmlspecialchars($review['full_name'], ENT_QUOTES, 'UTF-8') ?></h4>

                    <?php if (!empty($review['service_name'])): ?>
                        <p class="review-service">
                            <i class="fas fa-camera" aria-hidden="true"></i>
                            <?= htmlspecialchars($review['service_name'], ENT_QUOTES, 'UTF-8') ?>
                        </p>
                    <?php endif; ?>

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

<?php if ($loggedInNow): ?>
</main><!-- /.main -->
</div><!-- /.admin-layout -->
<?php else: ?>

<footer class="footer">
    <div class="footer-container">
        <div class="footer-section">
            <h3>Contact Us</h3>
            <p>📍 2F Building, Manga District, Tagbilaran City, Bohol, Philippines, 6343</p>
            <p>📞 0955-382-6475</p>
            <p>✉️ rewindstudio88@gmail.com</p>
        </div>
        <div class="footer-section center">
            <h2>Rewind Studio and Prints</h2>
            <p>Turning Your Moments Into Beautiful Prints.</p>
            <div class="social-icons">
                <a href="https://www.facebook.com/rewindstudioandprint"
                   target="_blank" rel="noopener noreferrer"
                   aria-label="Visit our Facebook page">
                    <i class="fab fa-facebook-f"></i>
                </a>
            </div>
        </div>
        <div class="footer-section">
            <h3>Business Hours</h3>
            <p>Mon – Sat: 9:00 AM – 5:00 PM</p>
            <p>Sunday: Closed</p>
        </div>
    </div>
    <div class="footer-bottom">
        <p>© <?php echo date('Y'); ?> Rewind Studio Prints. All Rights Reserved.</p>
    </div>
</footer>

</main><!-- /.main -->
</div><!-- /.admin-layout -->
<?php endif; ?>

<script>
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});
</script>

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollUser();</script>

</body>
</html>