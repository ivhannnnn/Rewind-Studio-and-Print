<?php
/**
 * get_messages.php
 * JSON polling endpoint used by both user_message.php and admin_message.php to
 * refresh the conversation without a full page reload.
 *
 * - A logged-in customer may only read the thread for their own booking.
 * - A logged-in admin may read the thread for any booking.
 */
require_once __DIR__ . '/session_boot.php';
session_write_close(); // read-only here — release the lock immediately so we never block/queue behind another request on the same session
include("db.php");
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/admin_session.php';
include(__DIR__ . "/message_helpers.php");
ensure_message_tables($conn);

header('Content-Type: application/json');
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
// Belt-and-suspenders: make sure no proxy/browser ever caches a poll
// response, which would otherwise show a stale thread until a hard reload.
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

$booking_id = (int) ($_GET['booking_id'] ?? 0);

if ($booking_id <= 0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid booking']);
    exit();
}

/* Decide which mode this request is in by whether user_id was actually
   supplied, NOT just by which session keys happen to be set. A browser can
   easily end up with both $_SESSION['user'] and $_SESSION['admin'] present
   at once (e.g. an admin account also logged in as a customer in another
   tab, sharing the same session cookie) — checking isset($_SESSION['admin'])
   alone would then wrongly route every customer chat poll into the admin
   branch, which always fails with "Missing user_id" since the customer
   page never sends one. admin_message.php always passes user_id; the
   customer's own user_message.php never does — that's the real signal. */
$requested_user_id = $_GET['user_id'] ?? null;
$is_admin = isset($_SESSION['admin']) && $requested_user_id !== null;
$is_user  = isset($_SESSION['user']);

if (!$is_admin && !$is_user) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

if ($is_admin) {
    // Admin must supply which customer's thread they're viewing.
    $user_id = (int) $requested_user_id;
    if ($user_id <= 0) {
        http_response_code(400);
        echo json_encode(['success' => false, 'error' => 'Missing user_id']);
        exit();
    }
} else {
    // Customers can only ever see their own thread — verify ownership.
    $user_id = (int) $_SESSION['user']['id'];
    $own = $conn->prepare("SELECT id FROM bookings WHERE id=? AND user_id=? LIMIT 1");
    $own->bind_param("ii", $booking_id, $user_id);
    $own->execute();
    if ($own->get_result()->num_rows === 0) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Forbidden']);
        exit();
    }
}

$thread = get_chat_thread($conn, $user_id, $booking_id);

echo json_encode([
    'success' => true,
    'thread'  => array_map(function ($m) {
        return [
            'kind' => $m['kind'],
            'name' => $m['name'],
            'text' => $m['text'],
            'time' => date('g:i A · M j', strtotime($m['created_at'])),
        ];
    }, $thread),
]);