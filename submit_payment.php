<?php
require_once __DIR__ . '/session_boot.php';
include "db.php";
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/downpayment_helpers.php';
require_once __DIR__ . '/balance_helpers.php';

if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit();
}

$user_id    = (int) $_SESSION['user']['id'];
$booking_id = (int) ($_POST['booking_id'] ?? 0);
$amount     = (float) ($_POST['amount'] ?? 0);
$service    = trim($_POST['service'] ?? '');
$reference  = trim($_POST['reference_number'] ?? '');

// ── CSRF check ───────────────────────────────────────────────────────────
if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
    die("Your session expired. Please go back and try again.");
}
$_SESSION['csrf_token'] = bin2hex(random_bytes(32));

// ── Validate inputs ─────────────────────────────────────────────────────────
if ($booking_id <= 0 || $amount <= 0 || $reference === '') {
    die("Invalid submission. Please go back and try again.");
}

if (!preg_match('/^[A-Za-z0-9]{6,20}$/', $reference)) {
    die("Invalid reference number. Please go back and enter 6–20 letters/digits.");
}

// ── Enforce the down-payment deadline (server-side, can't be bypassed) ──────
expire_overdue_downpayments($conn);

$dpSecondsSql = downpayment_seconds_left_sql();
$dl = $conn->prepare("SELECT status, payment_status, {$dpSecondsSql} FROM bookings WHERE id = ? AND user_id = ?");
$dl->bind_param("ii", $booking_id, $user_id);
$dl->execute();
$dlRow = $dl->get_result()->fetch_assoc();
if ($dlRow && downpayment_was_expired($dlRow)) {
    die("Sorry, the " . DOWNPAYMENT_DEADLINE_DAYS . "-day deadline to pay the down payment has passed, so this booking was cancelled. Please make a new booking.");
}

// ── Verify the booking belongs to this user and is Approved ─────────────────
$stmt = $conn->prepare("
    SELECT id FROM bookings
    WHERE id = ? AND user_id = ? AND LOWER(status) = 'approved'
");
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
if (!$stmt->get_result()->fetch_assoc()) {
    die("Booking not found or not yet approved by admin.");
}
if (!in_array(strtolower(trim($dlRow['payment_status'] ?? '')), ['', 'unpaid'], true)) {
    die("We already have a receipt for this booking. Please check your booking status.");
}
if (reference_used_by($conn, $reference, $booking_id, 'reference_number') !== null) {
    die("This reference number was already used for another payment. Please go back and check it, or message us if it is correct.");
}

// ── Handle receipt upload ────────────────────────────────────────────────────
$upload_dir = __DIR__ . '/uploads/receipts/';
if (!is_dir($upload_dir)) {
    @mkdir($upload_dir, 0775, true);
}

// The directory can exist but still be owned by someone other than the web
// server user (common after unzipping a project) — that's what produces the
// "Permission denied" warnings instead of a clean error message.
if (!is_writable($upload_dir)) {
    error_log("submit_payment.php: uploads/receipts directory is not writable: $upload_dir");
    die("Server storage isn't writable right now. Please contact the studio — the uploads/receipts folder needs write permission for the web server.");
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

if (empty($_FILES['receipt_image']['tmp_name'])) {
    $err = $_FILES['receipt_image']['error'] ?? UPLOAD_ERR_NO_FILE;
    error_log("submit_payment.php: upload error code $err");
    die(upload_error_message((int) $err));
}

$file = $_FILES['receipt_image'];

// Map of accepted MIME types to a fixed, safe extension. The saved file's
// extension is derived ONLY from this verified MIME type — never from the
// user-supplied filename — so a file crafted to pass the MIME sniff (e.g.
// a valid image header with a ".php" name) can never be written out with
// an executable extension.
$allowedExtensions = [
    'image/jpeg' => 'jpg',
    'image/png'  => 'png',
    'image/webp' => 'webp',
    'image/gif'  => 'gif',
];
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime  = $finfo->file($file['tmp_name']);

if (!isset($allowedExtensions[$mime])) {
    die("Invalid file type. Only JPG, PNG, WEBP, or GIF are allowed.");
}

if ($file['size'] > 5 * 1024 * 1024) {
    die("File too large. Maximum size is 5 MB.");
}

$ext      = $allowedExtensions[$mime];
$filename = 'receipt_' . $booking_id . '_' . time() . '_' . bin2hex(random_bytes(8)) . '.' . strtolower($ext);
$dest     = $upload_dir . $filename;

if (!@move_uploaded_file($file['tmp_name'], $dest)) {
    error_log("submit_payment.php: move_uploaded_file failed for $dest");
    die("Failed to save receipt. Please try again, or contact the studio if this keeps happening.");
}

// ── Update booking — use EXACT casing that approve_payment.php checks for ───
$receipt_path = 'uploads/receipts/' . $filename;

$upd = $conn->prepare("
    UPDATE bookings
    SET payment_status   = 'Pending Verification',
        receipt_image    = ?,
        reference_number = ?
    WHERE id = ? AND user_id = ?
      AND LOWER(status) = 'approved'
      AND (payment_status IS NULL OR LOWER(TRIM(payment_status)) IN ('', 'unpaid'))
");
$upd->bind_param("ssii", $receipt_path, $reference, $booking_id, $user_id);

$upd->execute();

if ($upd->affected_rows > 0) {
    header("Location: success.php?booking_id=" . $booking_id);
    exit();
} else {
    @unlink($dest);
    die("We could not record this receipt. It may already be submitted, so please check your booking status.");
}
?>