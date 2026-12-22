<?php
/**
 * submit_balance_payment.php — Customer: upload receipt for the REMAINING
 * balance (package_price − down_payment). Must be before the event date.
 *
 * The amount is always recomputed server-side; nothing money-related is
 * trusted from the form.
 */
require_once __DIR__ . '/session_boot.php';
include "db.php";
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/balance_helpers.php';

if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: booking_status.php");
    exit();
}

function balance_fail(string $text, int $booking_id = 0): void {
    $_SESSION['msg'] = ['type' => 'error', 'text' => $text];
    header($booking_id > 0
        ? "Location: pay_balance.php?booking_id=" . $booking_id
        : "Location: booking_status.php");
    exit();
}

$user_id    = (int) $_SESSION['user']['id'];
$booking_id = (int) ($_POST['booking_id'] ?? 0);
$reference  = trim($_POST['reference_number'] ?? '');

// ── CSRF ────────────────────────────────────────────────────────────────────
if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
    die("Your session expired. Please go back and try again.");
}
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));

if ($booking_id <= 0) {
    balance_fail('Invalid submission.');
}
if (!preg_match('/^[A-Za-z0-9]{6,20}$/', $reference)) {
    balance_fail('Please enter a valid reference number (6–20 letters/digits).', $booking_id);
}

// ── Booking must belong to the user and be eligible right now ──────────────
$stmt = $conn->prepare("
    SELECT id, status, payment_status, balance_status, package_price,
           down_payment, event_date, balance_receipt_image
    FROM   bookings
    WHERE  id = ? AND user_id = ?
");
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();

if (!$booking) {
    balance_fail('Booking not found.');
}
if (!balance_window_open($booking['event_date'])) {
    balance_fail('The event date has arrived — online balance payment is closed. Please message admin.');
}
if (!balance_payable($booking)) {
    balance_fail('This booking is not eligible for a balance payment right now.');
}
if (reference_used_by($conn, $reference, $booking_id, 'balance_reference_number') !== null) {
    balance_fail('This reference number was already used for another payment. Please check it, or message us if it is correct.', $booking_id);
}

// ── Receipt upload ──────────────────────────────────────────────────────────
$upload_dir = __DIR__ . '/uploads/receipts/';
if (!is_dir($upload_dir)) {
    @mkdir($upload_dir, 0775, true);
}
if (!is_writable($upload_dir)) {
    error_log("submit_balance_payment.php: uploads/receipts not writable: $upload_dir");
    die("Server storage isn't writable right now. Please contact the studio.");
}

function upload_error_message(int $code): string {
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE:
        case UPLOAD_ERR_FORM_SIZE: return "That image is too large for the server (PHP upload limit). Please upload a smaller screenshot.";
        case UPLOAD_ERR_PARTIAL:   return "The upload was interrupted. Please try again.";
        case UPLOAD_ERR_NO_FILE:   return "Please upload your payment receipt screenshot.";
        case UPLOAD_ERR_NO_TMP_DIR:
        case UPLOAD_ERR_CANT_WRITE: return "Server could not store the upload (temp folder problem). Please contact the studio.";
        default:                   return "Upload failed (error code $code). Please try again.";
    }
}

if (empty($_FILES['receipt_image']['tmp_name']) || !is_uploaded_file($_FILES['receipt_image']['tmp_name'])) {
    $err = $_FILES['receipt_image']['error'] ?? UPLOAD_ERR_NO_FILE;
    error_log("submit_balance_payment.php: upload error code $err");
    balance_fail(upload_error_message((int) $err), $booking_id);
}
$file = $_FILES['receipt_image'];

// Extension comes ONLY from the sniffed MIME type, never the client filename.
$allowedExtensions = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
    'image/gif'  => 'gif',
];
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime  = $finfo->file($file['tmp_name']);
if (!isset($allowedExtensions[$mime])) {
    balance_fail('Invalid file type. Only JPG, PNG, WEBP, or GIF are allowed.', $booking_id);
}
if ($file['size'] > 5 * 1024 * 1024) {
    balance_fail('File too large. Maximum size is 5 MB.', $booking_id);
}

$filename = 'balance_' . $booking_id . '_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . $allowedExtensions[$mime];
$dest     = $upload_dir . $filename;
if (!@move_uploaded_file($file['tmp_name'], $dest)) {
    error_log("submit_balance_payment.php: move_uploaded_file failed for $dest");
    balance_fail('Failed to save receipt. Please try again.', $booking_id);
}

// ── Update — guarded so it only fires while the balance is still Unpaid ────
$receipt_path = 'uploads/receipts/' . $filename;
$upd = $conn->prepare("
    UPDATE bookings
    SET balance_status           = 'Pending Verification',
        balance_receipt_image    = ?,
        balance_reference_number = ?,
        balance_reject_reason    = NULL
    WHERE id = ? AND user_id = ?
      AND LOWER(TRIM(balance_status)) = 'unpaid'
      AND LOWER(TRIM(payment_status)) = 'paid'
      AND LOWER(TRIM(status)) = 'confirmed'
");
$upd->bind_param("ssii", $receipt_path, $reference, $booking_id, $user_id);
$upd->execute();

if ($upd->affected_rows > 0) {
    $_SESSION['msg'] = [
        'type' => 'success',
        'text' => "Balance receipt for Booking #$booking_id submitted — waiting for admin to verify.",
    ];
    header("Location: booking_status.php");
    exit();
}

@unlink($dest);
balance_fail('Could not record your payment. It may already be submitted — please check your booking status.');