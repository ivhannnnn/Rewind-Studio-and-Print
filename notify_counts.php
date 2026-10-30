<?php
/**
 * notify_counts.php — shared sidebar notification counts for the
 * admin panel.
 *
 * Include this AFTER db.php and AFTER the admin auth guard in any
 * admin_*.php page that renders the shared sidebar nav, so all five
 * notification badges (Bookings, Payments, Messages, Users, Customer
 * Service) stay in sync everywhere instead of drifting page by page.
 *
 * Provides:
 *   $pending_bookings  - bookings awaiting admin action (status = 'Pending')
 *   $pending_payments  - down payments / balances awaiting verification
 *   $unread_messages   - unread user <-> admin per-booking chat messages
 *   $new_users_count   - accounts registered since the admin last opened
 *                        the Users page (see $_SESSION['admin_users_seen_at'])
 *   $new_contact_count - new public Contact Us / Customer Service submissions
 */

$pending_bookings = (int) $conn->query(
    "SELECT COUNT(*) as c FROM bookings WHERE status='Pending'"
)->fetch_assoc()['c'];

$pending_payments = (int) $conn->query(
    "SELECT COUNT(*) as c FROM bookings
     WHERE payment_status = 'Pending Verification'
        OR balance_status = 'Pending Verification'"
)->fetch_assoc()['c'];

// Only messages FROM the customer count as "unread" for the admin —
// an admin-sent message stays status='unread' until the customer reads
// it, which isn't something the admin needs a badge for.
$unread_messages = (int) $conn->query(
    "SELECT COUNT(*) as c FROM messages WHERE status='unread' AND sender='user'"
)->fetch_assoc()['c'];

// "New" users are counted relative to the last time this admin actually
// opened admin_users.php (see the bottom of that file) — not a fixed
// time window — so the badge clears the moment they look, the same way
// opening a conversation clears its unread dot.
$usersSeenAt = $_SESSION['admin_users_seen_at'] ?? '1970-01-01 00:00:00';
$stmt = $conn->prepare("SELECT COUNT(*) as c FROM users WHERE created_at > ?");
$stmt->bind_param("s", $usersSeenAt);
$stmt->execute();
$new_users_count = (int) $stmt->get_result()->fetch_assoc()['c'];

$new_contact_count = (int) $conn->query(
    "SELECT COUNT(*) as c FROM contact_messages WHERE status='new'"
)->fetch_assoc()['c'];