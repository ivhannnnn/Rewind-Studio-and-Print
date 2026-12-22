<?php
/**
 * public_sidebar.php — shared sidebar navigation for logged-out visitors.
 * Mirrors customer_sidebar.php's markup exactly (same .sidebar/.brand/.nav
 * classes from theme.css) so every public page uses the same side-nav
 * layout as the logged-in dashboard, instead of a separate top header.
 * Expects $current (basename of the current script) to already be set by
 * the including page.
 *
 * Links to contact.php — Customer Service (the Contact + FAQ page) accepts
 * messages from logged-out visitors too, so it belongs here as well as on
 * customer_sidebar.php.
 *
 * @var string $current
 */
if (!isset($current)) {
    $current = basename($_SERVER['PHP_SELF']);
}

/* ── "New reply" badge for Customer Service, via the same cookie contact.php
   uses to show a visitor their own messages — works whether logged in or
   not. Safety-net column check so this never hard-fails on an install
   where migrations/add_customer_seen_to_contact_messages.sql hasn't run
   yet. ─────────────────────────────────────────────────────────────────── */
$cs_notify_count = 0;
if (isset($conn) && !empty($_COOKIE['rsp_contact_ids'])) {
    $hasSeenCol = $conn->query("SHOW COLUMNS FROM contact_messages LIKE 'customer_seen'");
    if ($hasSeenCol && $hasSeenCol->num_rows === 0) {
        $conn->query("ALTER TABLE contact_messages ADD COLUMN customer_seen TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
    }
    $ids = array_filter(array_map('intval', explode(',', $_COOKIE['rsp_contact_ids'])));
    if ($ids) {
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
<aside class="sidebar" id="sidebar" aria-label="Site navigation">

    <div class="brand">
        <img src="385319258_714193217393851_8500146797645932462_n (1).jpg"
             alt="Rewind Studio and Print Logo">
        <h2>Rewind Studio</h2>
        <span>Wind Back Your Memories</span>
    </div>

    <nav>
        <a href="index.php"
           class="<?= $current === 'index.php' ? 'active' : '' ?>"
           aria-current="<?= $current === 'index.php' ? 'page' : 'false' ?>">
            <i class="fas fa-house" aria-hidden="true"></i>
            <span>Home</span>
        </a>
        <a href="services.php"
           class="<?= $current === 'services.php' ? 'active' : '' ?>"
           aria-current="<?= $current === 'services.php' ? 'page' : 'false' ?>">
            <i class="fas fa-camera" aria-hidden="true"></i>
            <span>Services</span>
        </a>
        <a href="contact.php"
           class="<?= $current === 'contact.php' ? 'active' : '' ?>"
           aria-current="<?= $current === 'contact.php' ? 'page' : 'false' ?>">
            <i class="fas fa-headset" aria-hidden="true"></i>
            <span>Customer Service</span>
            <?php if ($cs_notify_count > 0): ?>
                <span class="badge" aria-label="<?= $cs_notify_count ?> new reply">
                    <?= $cs_notify_count ?>
                </span>
            <?php endif; ?>
        </a>
        <a href="login.php" class="nav-logout">
            <i class="fas fa-right-to-bracket" aria-hidden="true"></i>
            <span>Login</span>
        </a>
    </nav>

</aside>