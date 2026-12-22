<?php
/**
 * mark_contact_seen.php
 *
 * Marks a single contact_messages row as customer_seen=1, so the
 * "Customer Service" sidebar badge no longer counts it. Called by
 * contact.php's IntersectionObserver once a specific reply has actually
 * scrolled into view in the visitor's browser — not just by loading the
 * page, which used to clear every reply's badge the instant the nav link
 * was clicked.
 *
 * Ownership is checked the same way contact.php itself checks it: the
 * verified session user_id when logged in, otherwise the signed
 * rsp_contact_ids cookie (see contact_cookie_helpers.php).
 */
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/contact_cookie_helpers.php';

header('Content-Type: application/json');
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false]);
    exit();
}

$token = $_POST['csrf_token'] ?? '';
if (empty($_SESSION['csrf_token']) || !hash_equals($_SESSION['csrf_token'], $token)) {
    http_response_code(403);
    echo json_encode(['success' => false]);
    exit();
}

// Safety net matching contact.php — in case this is ever hit before
// contact.php has had a chance to run its schema check.
$hasSeenCol = $conn->query("SHOW COLUMNS FROM contact_messages LIKE 'customer_seen'");
if ($hasSeenCol && $hasSeenCol->num_rows === 0) {
    $conn->query("ALTER TABLE contact_messages ADD COLUMN customer_seen TINYINT(1) NOT NULL DEFAULT 0 AFTER status");
}

$contactId = (int) ($_POST['contact_message_id'] ?? 0);

$myContactIds = [];
if (isset($_SESSION['user']) && !empty($_SESSION['user']['id'])) {
    $sessionUserId = (int) $_SESSION['user']['id'];
    $stmt0 = $conn->prepare("SELECT id FROM contact_messages WHERE user_id = ? ORDER BY created_at DESC LIMIT 50");
    $stmt0->bind_param("i", $sessionUserId);
    $stmt0->execute();
    $res0 = $stmt0->get_result();
    while ($r0 = $res0->fetch_assoc()) {
        $myContactIds[] = (int) $r0['id'];
    }
} elseif (!empty($_COOKIE['rsp_contact_ids'])) {
    $myContactIds = rsp_verify_contact_ids($_COOKIE['rsp_contact_ids']);
}

if (!in_array($contactId, $myContactIds, true)) {
    echo json_encode(['success' => false]);
    exit();
}

$stmt = $conn->prepare(
    "UPDATE contact_messages SET customer_seen=1 WHERE id=? AND status='replied'"
);
$stmt->bind_param("i", $contactId);
$stmt->execute();

echo json_encode(['success' => true]);
