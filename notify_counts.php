<?php
/**
 * notify_counts.php — shared sidebar notification counts for the
 * admin panel.
 *
 * Include this AFTER db.php and AFTER the admin auth guard in any
 * admin_*.php page that renders the shared sidebar nav, so all three
 * notification badges (Bookings, Messages, Customer Service) stay in
 * sync everywhere instead of drifting page by page.
 *
 * Provides:
 *   $pending_bookings  - bookings awaiting admin action (status = 'Pending')
 *   $unread_messages   - unread user <-> admin per-booking chat messages
 *   $new_contact_count - new public Contact Us / Customer Service submissions
 */

$pending_bookings = (int) $conn->query(
    "SELECT COUNT(*) as c FROM bookings WHERE status='Pending'"
)->fetch_assoc()['c'];

$unread_messages = (int) $conn->query(
    "SELECT COUNT(*) as c FROM messages WHERE status='unread'"
)->fetch_assoc()['c'];

$new_contact_count = (int) $conn->query(
    "SELECT COUNT(*) as c FROM contact_messages WHERE status='new'"
)->fetch_assoc()['c'];