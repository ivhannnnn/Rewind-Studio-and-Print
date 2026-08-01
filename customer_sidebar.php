<?php
/**
 * customer_sidebar.php — shared sidebar navigation for logged-in customer
 * pages, matching the admin panel's layout. Expects $current (basename of
 * the current script) to already be set by the including page.
 */
?>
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
        </a>
        <a href="logout.php" class="nav-logout">
            <i class="fas fa-right-from-bracket" aria-hidden="true"></i>
            <span>Logout</span>
        </a>
    </nav>

</aside>
