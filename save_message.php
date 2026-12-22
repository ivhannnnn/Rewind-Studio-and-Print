<?php
/**
 * save_message.php
 * Saves a user chat message and returns its ID (needed for the bot reply FK).
 * Called via fetch() from user_chat.js.
 */
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
include(__DIR__ . "/message_helpers.php");
ensure_message_tables($conn);

header('Content-Type: application/json');
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");

/* ── Auth ─────────────────────────────────────────────────────────────── */
if (!isset($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    exit();
}

/* ── Input ────────────────────────────────────────────────────────────── */
$input      = json_decode(file_get_contents('php://input'), true);
$csrf       = $input['csrf_token'] ?? '';
$booking_id = (int) ($input['booking_id'] ?? 0);
$message    = trim($input['message'] ?? '');
$user_id    = (int) $_SESSION['user']['id'];

/* ── CSRF ─────────────────────────────────────────────────────────────── */
if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Invalid token']);
    exit();
}

/* ── Validate ─────────────────────────────────────────────────────────── */
if ($booking_id <= 0 || strlen($message) < 1 || strlen($message) > 2000) {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid input']);
    exit();
}

/* Strip control/null characters (defense in depth — not a display trust
   boundary since output is always HTML-escaped, but keeps junk out of DB) */
$message = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $message);
if ($message === '') {
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Invalid input']);
    exit();
}

/* ── Rate limiting (basic flood/spam protection) ─────────────────────────
   Max 1 send per 1.5s, and no more than 20 messages in a rolling minute,
   per logged-in session. */
$now = microtime(true);
if (!empty($_SESSION['chat_last_send']) && ($now - $_SESSION['chat_last_send']) < 1.5) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'You are sending messages too quickly.']);
    exit();
}
$_SESSION['chat_last_send'] = $now;

$_SESSION['chat_send_log'] = array_filter(
    $_SESSION['chat_send_log'] ?? [],
    fn($t) => ($now - $t) < 60
);
if (count($_SESSION['chat_send_log']) >= 20) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'Too many messages — please slow down.']);
    exit();
}
$_SESSION['chat_send_log'][] = $now;

/* ── Verify booking ownership ─────────────────────────────────────────── */
$own = $conn->prepare("SELECT id FROM bookings WHERE id=? AND user_id=? LIMIT 1");
$own->bind_param("ii", $booking_id, $user_id);
$own->execute();
if ($own->get_result()->num_rows === 0) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'Forbidden']);
    exit();
}

// The limits above are per login. These are per customer, however many logins
// they open; the lock makes messages sent at the same moment wait in line.
$lock = "chat_$user_id";
$ls = $conn->prepare("SELECT GET_LOCK(?, 5)");
$ls->bind_param("s", $lock);
$ls->execute();
$locked = (int) $ls->get_result()->fetch_row()[0];
$recent = $conn->prepare("
    SELECT COUNT(*), COALESCE(SUM(created_at > NOW() - INTERVAL 1 SECOND), 0)
    FROM   messages
    WHERE  user_id=? AND sender='user' AND created_at > NOW() - INTERVAL 1 MINUTE
");
$recent->bind_param("i", $user_id);
$recent->execute();
[$last_minute, $last_second] = $recent->get_result()->fetch_row();
if (!$locked || $last_minute >= 20 || $last_second > 0) {
    http_response_code(429);
    echo json_encode(['success' => false, 'error' => 'Too many messages — please slow down.']);
    exit();
}

/* ── Insert message ───────────────────────────────────────────────────── */
$stmt = $conn->prepare("
    INSERT INTO messages (user_id, booking_id, message, sender, status, created_at)
    VALUES (?, ?, ?, 'user', 'unread', NOW())
");
$stmt->bind_param("iis", $user_id, $booking_id, $message);
$stmt->execute();

$message_id = (int) $conn->insert_id;
$conn->query("DO RELEASE_LOCK('$lock')");

/* Rotate CSRF token */
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));
session_write_close(); // done with the session — release the lock before responding

echo json_encode([
    'success'    => true,
    'message_id' => $message_id,
    'new_csrf'   => htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'),
]);