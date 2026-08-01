<?php
/**
 * public_sidebar.php — shared sidebar navigation for logged-out visitors.
 * Mirrors customer_sidebar.php's markup exactly (same .sidebar/.brand/.nav
 * classes from theme.css) so every public page uses the same side-nav
 * layout as the logged-in dashboard, instead of a separate top header.
 * Expects $current (basename of the current script) to already be set by
 * the including page.
 *
 * Intentionally does NOT link to contact.php — Customer Service is a
 * logged-in feature (see customer_sidebar.php); visitors can still reach
 * the studio via the contact details in the footer.
 */
?>
<aside class="sidebar" id="sidebar" aria-label="Site navigation">

    <div class="brand">
        <img src="385319258_714193217393851_8500146797645932462_n (1).jpg"
             alt="Rewind Studio and Prints Logo">
        <h2>Rewind Studio</h2>
        <span>Photography &amp; Prints</span>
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
        <a href="login.php" class="nav-logout">
            <i class="fas fa-right-to-bracket" aria-hidden="true"></i>
            <span>Login</span>
        </a>
    </nav>

</aside>
