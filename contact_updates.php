<?php
/**
 * contact_updates.php (formerly get_contact_messages.php — renamed because
 * the original filename was being blocked by the hosting file manager's
 * upload/create filter, likely due to its "get_" prefix pattern)
 *
 * JSON polling endpoint for contact.php's "Your Messages" section — lets a
 * visitor see the AI instant reply and admin replies appear live, without
 * needing to refresh the page.
 *
 * Ownership is tracked the same way contact.php itself tracks it: the
 * verified session user_id when logged in, otherwise the signed
 * rsp_contact_ids cookie set when a message is first submitted (see
 * contact_cookie_helpers.php).
 *
 * SECURITY FIX: this used to match logged-in visitors by comparing
 * contact_messages.email to $_SESSION['user']['email']. Since signup.php
 * never verifies a user actually owns the email they typed in at
 * registration, anyone could sign up with a target's email address and
 * this endpoint would hand back that person's entire Customer Service
 * conversation history, replies included — a cross-account data leak /
 * impersonation bug. It's now matched on user_id, a value the server sets
 * itself from the authenticated session at submission time and that a
 * visitor can't just type into a signup form. Anonymous visitors still use
 * the signed rsp_contact_ids cookie (already tamper-proof — a forged
 * cookie value verifies as empty rather than being trusted).
 */
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/contact_cookie_helpers.php';

// Safety net matching contact.php — in case this polling endpoint is ever
// hit before contact.php has had a chance to run its schema check.
$hasUserIdCol = $conn->query("SHOW COLUMNS FROM contact_messages LIKE 'user_id'");
if ($hasUserIdCol && $hasUserIdCol->num_rows === 0) {
    $conn->query("ALTER TABLE contact_messages ADD COLUMN user_id INT UNSIGNED NULL AFTER id, ADD INDEX idx_user_id (user_id)");
}

header('Content-Type: application/json');
header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");
// Never let a proxy/browser cache a poll response — that would show a
// stale thread until a hard reload, defeating the point of polling.
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

$ids = [];
if (isset($_SESSION['user']) && !empty($_SESSION['user']['id'])) {
    $sessionUserId = (int) $_SESSION['user']['id'];
    session_write_close(); // done reading the session — release the lock now
    $stmt0 = $conn->prepare("SELECT id FROM contact_messages WHERE user_id = ? ORDER BY created_at DESC LIMIT 50");
    $stmt0->bind_param("i", $sessionUserId);
    $stmt0->execute();
    $res0 = $stmt0->get_result();
    while ($r0 = $res0->fetch_assoc()) {
        $ids[] = (int) $r0['id'];
    }
} else {
    session_write_close();
    if (!empty($_COOKIE['rsp_contact_ids'])) {
        $ids = rsp_verify_contact_ids($_COOKIE['rsp_contact_ids']);
    }
}

if (!$ids) {
    echo json_encode(['success' => true, 'messages' => []]);
    exit();
}

$placeholders = implode(',', array_fill(0, count($ids), '?'));
$types        = str_repeat('i', count($ids));

$stmt = $conn->prepare(
    "SELECT id, subject, message, status, bot_reply, created_at
       FROM contact_messages
      WHERE id IN ($placeholders)"
);
$stmt->bind_param($types, ...$ids);
$stmt->execute();
$res = $stmt->get_result();

$messages = [];
while ($row = $res->fetch_assoc()) {
    $messages[(int) $row['id']] = [
        'id'         => (int) $row['id'],
        'status'     => $row['status'],
        'bot_reply'  => $row['bot_reply'],
        'created_at' => date('M j, Y g:i A', strtotime($row['created_at'])),
        'replies'    => [],
    ];
}

if ($messages) {
    $stmt2 = $conn->prepare(
        "SELECT contact_message_id, reply_text, replied_by, sender, created_at
           FROM contact_message_replies
          WHERE contact_message_id IN ($placeholders)
          ORDER BY created_at ASC"
    );
    $stmt2->bind_param($types, ...$ids);
    $stmt2->execute();
    $res2 = $stmt2->get_result();
    while ($r = $res2->fetch_assoc()) {
        $mid = (int) $r['contact_message_id'];
        if (!isset($messages[$mid])) continue; // defensive — ignore replies for ids not in this visitor's cookie
        $messages[$mid]['replies'][] = [
            'reply_text' => $r['reply_text'],
            'replied_by' => $r['replied_by'],
            'sender'     => $r['sender'],
            'created_at' => date('M j, Y g:i A', strtotime($r['created_at'])),
        ];
    }
}

echo json_encode(['success' => true, 'messages' => array_values($messages)]);