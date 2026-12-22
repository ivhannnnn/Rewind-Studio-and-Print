<?php
/**
 * customer_sidebar.php — shared sidebar navigation for logged-in customer
 * pages, matching the admin panel's layout. Expects $current (basename of
 * the current script) to already be set by the including page.
 *
 * @var string $current
 */
if (!isset($current)) {
    $current = basename($_SERVER['PHP_SELF']);
}

require_once __DIR__ . '/contact_cookie_helpers.php';

/* ── Messages badge: unread admin replies across all of this customer's
   bookings. Field name matches realtime_status.php's my_unread_messages
   so realtime-poll.js can update it live via data-badge. ──────────────── */
$user_msg_notify_count = 0;
if (isset($conn) && isset($_SESSION['user']['id'])) {
    $uid = (int) $_SESSION['user']['id'];
    $stmt = $conn->prepare(
        "SELECT COUNT(*) as c FROM messages WHERE user_id=? AND sender='admin' AND status='unread'"
    );
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $user_msg_notify_count = (int) $stmt->get_result()->fetch_assoc()['c'];
}

/* ── Customer Service badge: same cookie-based "new reply" check used on
   public_sidebar.php, so it still works for a logged-in customer whose
   contact-message cookie was set before or after logging in. Safety-net
   column check so this never hard-fails on an install where
   migrations/add_customer_seen_to_contact_messages.sql hasn't run yet.
   Uses the signed cookie (rsp_verify_contact_ids) rather than trusting
   the raw rsp_contact_ids value, same as contact.php itself. ─────────── */
$cs_notify_count = 0;
if (isset($conn)) {
    $ids = rsp_verify_contact_ids($_COOKIE['rsp_contact_ids'] ?? null);
    if ($ids) {
        $hasSeenCol = $conn->query("SHOW COLUMNS FROM contact_messages LIKE 'customer_seen'");
        if ($hasSeenCol && $hasSeenCol->num_rows === 0) {
            $conn->query("ALTER TABLE contact_messages ADD COLUMN customer_seen TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $types = str_repeat('i', count($ids));
        $stmt = $conn->prepare(
            "SELECT COUNT(*) as c FROM contact_messages
              WHERE id IN ($placeholders) AND status='replied' AND customer_seen=0"
        );
        $stmt->bind_param($types, ...$ids);
        $stmt->execute();
        $cs_notify_count = (int) $stmt->get_result()->fetch_assoc()['c'];
    }
}
?>
<script src="nav-hover.js?v=<?= @filemtime(__DIR__ . '/nav-hover.js') ?>"></script>
<aside class="sidebar" id="sidebar" aria-label="Account navigation">

    <div class="brand">
        <img src="385319258_714193217393851_8500146797645932462_n (1).jpg"
             alt="Rewind Studio and Prints Logo">
        <h2>Rewind Studio</h2>
        <span>My Account</span>
    </div>

    <nav>
        <a href="dashboard.php"
           class="<?= $current === 'dashboard.php' ? 'active' : '' ?>"
           aria-current="<?= $current === 'dashboard.php' ? 'page' : 'false' ?>">
            <i class="fas fa-house" aria-hidden="true"></i>
            <span>Home</span>
        </a>
        <a href="services.php"
           class="<?= $current === 'services.php' ? 'active' : '' ?>"
           aria-current="<?= $current === 'services.php' ? 'page' : 'false' ?>">
            <i class="fas fa-camera" aria-hidden="true"></i>
            <span>Services</span>
        </a>
        <a href="user_messages.php"
           class="<?= $current === 'user_messages.php' ? 'active' : '' ?>"
           aria-current="<?= $current === 'user_messages.php' ? 'page' : 'false' ?>">
            <i class="fas fa-envelope" aria-hidden="true"></i>
            <span>Messages</span>
            <span class="badge" data-badge="my_unread_messages" aria-label="<?= $user_msg_notify_count ?> unread"<?= $user_msg_notify_count > 0 ? '' : ' hidden' ?>>
                <?= $user_msg_notify_count ?>
            </span>
        </a>
        <a href="booking_status.php"
           class="<?= $current === 'booking_status.php' ? 'active' : '' ?>"
           aria-current="<?= $current === 'booking_status.php' ? 'page' : 'false' ?>">
            <i class="fas fa-calendar-check" aria-hidden="true"></i>
            <span>Booking Status</span>
        </a>
        <a href="profile.php"
           class="<?= $current === 'profile.php' ? 'active' : '' ?>"
           aria-current="<?= $current === 'profile.php' ? 'page' : 'false' ?>">
            <i class="fas fa-user" aria-hidden="true"></i>
            <span>Profile</span>
        </a>
        <a href="contact.php"
           class="<?= $current === 'contact.php' ? 'active' : '' ?>"
           aria-current="<?= $current === 'contact.php' ? 'page' : 'false' ?>">
            <i class="fas fa-headset" aria-hidden="true"></i>
            <span>Customer Service</span>
            <span class="badge" data-badge="my_contact_replies_count" aria-label="<?= $cs_notify_count ?> new reply"<?= $cs_notify_count > 0 ? '' : ' hidden' ?>>
                <?= $cs_notify_count ?>
            </span>
        </a>
        <a href="logout.php" class="nav-logout">
            <i class="fas fa-right-from-bracket" aria-hidden="true"></i>
            <span>Logout</span>
        </a>
    </nav>

</aside>