<?php
/**
 * realtime_status.php
 * Shared "has anything changed?" endpoint polled every few seconds by the
 * admin and customer list pages (bookings, payments, messages, contact
 * inbox) so they refresh themselves automatically instead of requiring a
 * manual browser refresh to see updates made elsewhere (e.g. an admin
 * approving a booking while the customer has booking_status.php open).
 *
 * Design: rather than shipping full row data (which would duplicate each
 * page's own rendering logic here), this returns small MD5 "signatures" of
 * the relevant data. Each page's JS remembers the signature it saw on its
 * own first poll and compares later polls against that baseline — if it
 * differs, something changed server-side and the page reloads itself.
 *
 * It also returns plain counts (pending_bookings, unread_messages,
 * new_contact_count) that realtime-poll.js uses to update the sidebar
 * badges live, without needing a reload.
 *
 * IMPORTANT (NULL safety): GROUP_CONCAT silently SKIPS any row whose
 * concatenated value is NULL. Every nullable column below is wrapped in
 * IFNULL() so a NULL never makes a row invisible to the signature —
 * otherwise changes to that row would go undetected.
 *
 * Returns only the sections relevant to who's logged in: admins get the
 * admin-wide signatures, logged-in customers get their own-booking
 * signatures. No login (e.g. someone hitting this URL directly while
 * logged out) gets 401.
 */
require_once __DIR__ . '/session_boot.php';
session_write_close(); // read-only — release the session lock immediately
include("db.php");

header('Content-Type: application/json');
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

$is_admin = isset($_SESSION['admin']) && !empty($_SESSION['admin']);
$is_user  = isset($_SESSION['user']);

if (!$is_admin && !$is_user) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

$data = ['success' => true];

// GROUP_CONCAT defaults to truncating at 1024 bytes, which could make two
// genuinely different states hash the same once there are enough rows.
// Raised here (session-scoped only) so signatures stay accurate as the
// bookings/messages/contact tables grow.
$conn->query("SET SESSION group_concat_max_len = 1000000");

if ($is_admin) {
    // Covers admin_bookings.php + admin_payments.php — any status, payment
    // status, or receipt upload change on any booking flips this.
    $row = $conn->query("
        SELECT COUNT(*) AS c,
               MD5(GROUP_CONCAT(id, ':', IFNULL(status, ''), ':', IFNULL(payment_status, ''), ':', IFNULL(receipt_image, ''), ':', IFNULL(balance_status, ''), ':', IFNULL(balance_receipt_image, '')
                                 ORDER BY id SEPARATOR '|')) AS sig
        FROM bookings
    ")->fetch_assoc();
    $data['bookings_signature'] = $row['sig'] ?? ('empty-' . $row['c']);

    // Sidebar "Bookings" badge — bookings waiting for admin review.
    // (Keep this in sync with $pending_bookings in notify_counts.php.)
    $data['pending_bookings'] = (int) $conn->query(
        "SELECT COUNT(*) AS c FROM bookings WHERE status = 'Pending'"
    )->fetch_assoc()['c'];

    // Booking-chat unread badge shown in the admin nav on several pages.
    $data['unread_messages'] = (int) $conn->query(
        "SELECT COUNT(*) AS c FROM messages WHERE status = 'unread'"
    )->fetch_assoc()['c'];

    // admin_messages.php conversation list — changes on any new message or
    // reply in any (user, booking) thread.
    $row2 = $conn->query("
        SELECT COUNT(*) AS c,
               MD5(GROUP_CONCAT(user_id, ':', IFNULL(booking_id, 0), ':', cnt, ':', IFNULL(last, '')
                                 ORDER BY user_id, IFNULL(booking_id, 0) SEPARATOR '|')) AS sig
        FROM (
            SELECT user_id, booking_id, COUNT(*) AS cnt, MAX(created_at) AS last
            FROM messages
            GROUP BY user_id, booking_id
        ) t
    ")->fetch_assoc();
    $data['conversations_signature'] = $row2['sig'] ?? ('empty-' . $row2['c']);

    // admin_contact_messages.php — new-count badge plus a signature that
    // also changes when a customer replies to an existing thread (not just
    // when a brand-new message arrives).
    $data['new_contact_count'] = (int) $conn->query(
        "SELECT COUNT(*) AS c FROM contact_messages WHERE status = 'new'"
    )->fetch_assoc()['c'];

    $row3 = $conn->query("
        SELECT COUNT(*) AS c,
               MD5(GROUP_CONCAT(cm.id, ':', IFNULL(cm.status, ''), ':', IFNULL(reply_counts.rc, 0)
                                 ORDER BY cm.id SEPARATOR '|')) AS sig
        FROM contact_messages cm
        LEFT JOIN (
            SELECT contact_message_id, COUNT(*) AS rc
            FROM contact_message_replies
            GROUP BY contact_message_id
        ) reply_counts ON reply_counts.contact_message_id = cm.id
    ")->fetch_assoc();
    $data['contact_signature'] = $row3['sig'] ?? ('empty-' . $row3['c']);
}

if ($is_user) {
    $uid = (int) $_SESSION['user']['id'];

    // booking_status.php — this customer's own bookings only.
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS c,
               MD5(GROUP_CONCAT(id, ':', IFNULL(status, ''), ':', IFNULL(payment_status, ''), ':', IFNULL(balance_status, '') ORDER BY id SEPARATOR '|')) AS sig
        FROM bookings
        WHERE user_id = ?
    ");
    $stmt->bind_param("i", $uid);
    $stmt->execute();
    $r = $stmt->get_result()->fetch_assoc();
    $data['my_bookings_signature'] = $r['sig'] ?? ('empty-' . $r['c']);

    // user_messages.php — unread-from-admin count across this customer's threads.
    $stmt2 = $conn->prepare("
        SELECT COUNT(*) AS c
        FROM messages
        WHERE user_id = ? AND sender = 'admin' AND status = 'unread'
    ");
    $stmt2->bind_param("i", $uid);
    $stmt2->execute();
    $data['my_unread_messages'] = (int) $stmt2->get_result()->fetch_assoc()['c'];
}

echo json_encode($data);