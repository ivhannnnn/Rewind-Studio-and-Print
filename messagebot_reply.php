<?php
/**
 * messagebot_reply.php
 * Called via AJAX from user_chat.js when a user sends a message.
 * Acts as an instant AI first-responder — but only until a human admin
 * has personally joined the conversation. After that, the bot steps
 * aside so the customer experience stays clean and professional
 * (one clear voice at a time, no duplicate/competing replies).
 *
 * Security hardening:
 *  - CSRF token required (matches the token issued by save_message.php)
 *  - Session-based rate limiting (prevents API-cost abuse from rapid sends)
 *  - Booking ownership re-verified server-side
 *  - Idempotent: a given message_id can only ever get ONE bot reply,
 *    even if the endpoint is called twice (double submit / network retry)
 *  - API key loaded from config.php instead of being hardcoded here
 *
 * Now backed by Google's Gemini API (generativelanguage.googleapis.com)
 * instead of Anthropic's Claude API.
 */
require_once __DIR__ . '/session_boot.php';
include("db.php"); // already pulls in config.php via require_once — don't include it again here
require_once __DIR__ . '/customer_session.php';
include_once __DIR__ . "/message_helpers.php";
ensure_message_tables($conn);

header('Content-Type: application/json');
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");

/* ── Auth ─────────────────────────────────────────────────────────────── */
if (!isset($_SESSION['user'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized']);
    exit();
}

/* ── Input ────────────────────────────────────────────────────────────── */
$input      = json_decode(file_get_contents('php://input'), true);
$csrf       = $input['csrf_token']  ?? '';
$user_msg   = trim($input['message']       ?? '');
$booking_id = (int) ($input['booking_id'] ?? 0);
$message_id = (int) ($input['message_id'] ?? 0);  // the just-inserted message row id
$user_id    = (int) $_SESSION['user']['id'];

/* ── CSRF ─────────────────────────────────────────────────────────────── */
if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
    http_response_code(403);
    echo json_encode(['error' => 'Invalid token']);
    exit();
}

if (!$user_msg || !$booking_id || !$message_id) {
    http_response_code(400);
    echo json_encode(['error' => 'Missing parameters']);
    exit();
}

/* ── Rate limiting (max 1 bot call per 3 seconds per session) ──────────── */
$now = microtime(true);
if (!empty($_SESSION['chatbot_last_call']) && ($now - $_SESSION['chatbot_last_call']) < 3) {
    http_response_code(429);
    echo json_encode(['error' => 'Too many requests, please slow down.']);
    exit();
}
$_SESSION['chatbot_last_call'] = $now;

/* Release the session lock now that we're done reading/writing $_SESSION.
   PHP's default session handler holds an exclusive lock on the session
   file for the whole request — without closing it here, the upcoming
   curl call to Gemini (which can take up to CURLOPT_TIMEOUT = 20s) would
   keep that lock held the entire time. Every other request using this
   same session — including the customer's own chat poll that shows them
   their just-sent message — would queue up and wait behind it, making the
   chat look frozen/broken until this request finally finishes. Closing
   the session here (the values we've already set are still saved) lets
   those requests proceed immediately. */
session_write_close();

/* ── Verify booking ownership ─────────────────────────────────────────── */
$own = $conn->prepare("
    SELECT service_name, status, payment_status, event_date, package_price, down_payment
    FROM   bookings WHERE id=? AND user_id=? LIMIT 1
");
$own->bind_param("ii", $booking_id, $user_id);
$own->execute();
$booking = $own->get_result()->fetch_assoc();

if (!$booking) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit();
}

/* ── Verify this message actually belongs to this user/booking ─────────── */
$msgOwn = $conn->prepare("SELECT id FROM messages WHERE id=? AND user_id=? AND booking_id=? LIMIT 1");
$msgOwn->bind_param("iii", $message_id, $user_id, $booking_id);
$msgOwn->execute();
if ($msgOwn->get_result()->num_rows === 0) {
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden']);
    exit();
}

/* ── Idempotency: don't reply twice to the same message ───────────────────
   The lock (freed when this request ends) stops several requests for one
   message from each paying for a Gemini call. */
if (!$conn->query("SELECT GET_LOCK('bot_$message_id', 0)")->fetch_row()[0]) {
    http_response_code(429);
    echo json_encode(['error' => 'Too many requests, please slow down.']);
    exit();
}
$existing = $conn->prepare("SELECT reply, created_at FROM message_replies WHERE message_id=? LIMIT 1");
$existing->bind_param("i", $message_id);
$existing->execute();
if ($row = $existing->get_result()->fetch_assoc()) {
    echo json_encode([
        'success' => true,
        'reply'   => $row['reply'],
        'time'    => date('g:i A', strtotime($row['created_at'])),
    ]);
    exit();
}

/* ── Has a human admin already taken over this conversation? ────────────
   If so, the bot stays quiet — one professional voice replies at a time,
   instead of the AI continuing to chime in alongside the admin. A human
   admin's messages are stored directly in `messages` with sender='admin'
   (see admin_message.php), so that's what we check. ────────────────────── */
include_once __DIR__ . "/message_helpers.php";
if (admin_has_joined($conn, $user_id, $booking_id)) {
    echo json_encode(['success' => false, 'admin_active' => true]);
    exit();
}

/* ── Chatbot feature switch ──────────────────────────────────────────────
   Until billing/credits + a real GEMINI_API_KEY are configured, the
   bot stays off entirely. No API call is attempted, no fallback "we're
   offline" message is inserted — the chat just behaves as plain
   human-only messaging until this is turned on later. ───────────────── */
if (!CHATBOT_ENABLED || GEMINI_API_KEY === '') {
    echo json_encode(['success' => false, 'bot_disabled' => true]);
    exit();
}

/* ── Fetch recent conversation history (last 10 exchanges) ───────────── */
$hist_stmt = $conn->prepare("
    SELECT message AS content, 'user' AS role, created_at
    FROM   messages
    WHERE  user_id=? AND booking_id=?
    ORDER  BY created_at DESC
    LIMIT  10
");
$hist_stmt->bind_param("ii", $user_id, $booking_id);
$hist_stmt->execute();
$user_hist = array_reverse($hist_stmt->get_result()->fetch_all(MYSQLI_ASSOC));

$history = [];

if (!empty($user_hist)) {
    $rep_hist_stmt = $conn->prepare("
        SELECT mr.reply AS content, 'model' AS role, mr.created_at
        FROM   message_replies mr
        JOIN   messages m ON mr.message_id = m.id
        WHERE  m.user_id = ? AND m.booking_id = ?
        ORDER  BY mr.created_at DESC
        LIMIT  10
    ");
    $rep_hist_stmt->bind_param("ii", $user_id, $booking_id);
    $rep_hist_stmt->execute();
    $bot_hist = array_reverse($rep_hist_stmt->get_result()->fetch_all(MYSQLI_ASSOC));

    /* Interleave by timestamp */
    $combined = array_merge($user_hist, $bot_hist);
    usort($combined, fn($a, $b) => strtotime($a['created_at']) - strtotime($b['created_at']));

    foreach ($combined as $h) {
        /* Gemini's "contents" array uses role: "user" | "model", and each
           turn's text must be wrapped in a "parts" array. */
        $history[] = [
            'role'  => $h['role'],
            'parts' => [['text' => $h['content']]],
        ];
    }
} else {
    $history[] = ['role' => 'user', 'parts' => [['text' => $user_msg]]];
}

/* ── Build system prompt with booking context ─────────────────────────── */
$event_date = $booking['event_date']
    ? date('F j, Y', strtotime($booking['event_date']))
    : 'not yet set';

$safe_name = htmlspecialchars($_SESSION['user']['full_name'], ENT_QUOTES, 'UTF-8');

$system_prompt = <<<PROMPT
You are the AI assistant for Rewind Studio & Prints, a photography and printing studio in the Philippines. You are the first responder for new messages. Once a human admin personally joins a conversation, you no longer reply to that conversation.

You are helping {$safe_name} who has an active booking.

BOOKING DETAILS:
- Service: {$booking['service_name']}
- Booking Status: {$booking['status']}
- Payment Status: {$booking['payment_status']}
- Event Date: {$event_date}
- Package Price: ₱{$booking['package_price']}
- Down Payment Required: ₱{$booking['down_payment']}

BOOKING WORKFLOW (explain when relevant):
Pending → Admin Approves → Customer uploads GCash/bank receipt → Admin verifies payment → Confirmed → Event happens → Completed

YOUR ROLE:
- Give instant, helpful answers about this booking — status, payment steps, event date, what to bring, what to expect
- Guide payment: once Approved, the customer goes to their booking page and uploads their receipt
- For things requiring a human decision (reschedule, refund, custom add-ons, complaints), acknowledge the concern warmly, tell them the admin will personally follow up, and assure them their message is noted
- Be conversational and concise — 1 to 3 short paragraphs max
- Never fabricate prices, dates, or policies not given above
- You are an AI — do not claim to be human, but also don't keep reminding them you're a bot unless asked
- Do NOT prefix replies with "AI Assistant:" — just reply naturally

TONE: Warm, professional, and Filipino-friendly. Light use of "po" is natural if it fits.
PROMPT;

/* ── Call Gemini API ──────────────────────────────────────────────────────
   Gemini's generateContent endpoint differs from Anthropic's /v1/messages
   in a few structural ways:
     - No top-level "system" role message — the system prompt goes in its
       own "systemInstruction" field.
     - The conversation goes in "contents", where each turn is
       { role: "user"|"model", parts: [{ text: "..." }] } instead of
       { role: "user"|"assistant", content: "..." }.
     - Generation limits (max output tokens, etc.) live under
       "generationConfig" instead of a top-level "max_tokens".
     - Auth is a "key" query-string parameter, not an x-api-key header.
     - The reply text comes back at
       candidates[0].content.parts[0].text instead of content[0].text. ──── */
$payload = [
    'systemInstruction' => [
        'role'  => 'user',
        'parts' => [['text' => $system_prompt]],
    ],
    'contents'          => $history,
    'generationConfig'  => [
        'maxOutputTokens' => 400,
    ],
];

$model_path = rawurlencode(GEMINI_MODEL);
$endpoint   = "https://generativelanguage.googleapis.com/v1beta/models/{$model_path}:generateContent"
            . '?key=' . urlencode(GEMINI_API_KEY);

$ch = curl_init($endpoint);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/json',
    ],
    CURLOPT_POSTFIELDS     => json_encode($payload),
    CURLOPT_TIMEOUT        => 20,
]);

$response  = curl_exec($ch);
$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curl_err  = curl_error($ch);
curl_close($ch);

if (!$response || $http_code !== 200) {
    error_log("messagebot_reply.php: Gemini API failure (HTTP {$http_code}) {$curl_err}");
    /* Graceful fallback — don't expose API errors to user */
    $bot_reply = "Thank you for your message! Our team is currently offline but will get back to you as soon as possible. Your booking details have been noted and you'll receive a response shortly.";
} else {
    $data      = json_decode($response, true);
    $bot_reply = trim($data['candidates'][0]['content']['parts'][0]['text'] ?? '');
    if ($bot_reply === '') {
        $bot_reply = "Thanks for reaching out! Our admin team will follow up with you soon regarding your booking.";
    }
}

/* ── Store bot reply in message_replies (idempotent insert) ────────────── */
$admin_name = 'AI Assistant';
$ins = $conn->prepare("
    INSERT INTO message_replies (message_id, admin_id, admin_name, reply, created_at)
    SELECT ?, 0, ?, ?, NOW()
    WHERE NOT EXISTS (SELECT 1 FROM message_replies WHERE message_id = ?)
");
$ins->bind_param("issi", $message_id, $admin_name, $bot_reply, $message_id);
$ins->execute();

/* ── Return reply to frontend ─────────────────────────────────────────── */
echo json_encode([
    'success' => true,
    'reply'   => $bot_reply,
    'time'    => date('g:i A'),
]);
exit();