<?php
/**
 * reject_payment.php — Admin: reject a submitted payment
 *
 * Fixed: raw $booking_id interpolated into $conn->query() → SQL injection
 *        Now uses a prepared statement for the receipt lookup.
 * Fixed: added CSRF validation.
 */
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/admin_session.php';

if (!isset($_SESSION['admin']) || empty($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}

// CSRF
$csrf = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => 'Security token mismatch.'];
    header("Location: admin_payments.php");
    exit();
}

$booking_id    = (int)   ($_POST['booking_id']    ?? 0);
$reject_reason = trim($_POST['reject_reason'] ?? '');

if ($booking_id <= 0) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => 'Invalid booking ID.'];
    header("Location: admin_payments.php");
    exit();
}

// Fetch receipt path safely — no raw interpolation. Only a payment still
// waiting can be rejected, so an old open page cannot undo an approved one.
$row_stmt = $conn->prepare("SELECT receipt_image FROM bookings WHERE id = ? AND LOWER(TRIM(payment_status)) = 'pending verification'");
$row_stmt->bind_param("i", $booking_id);
$row_stmt->execute();
$row = $row_stmt->get_result()->fetch_assoc();

$stmt = $conn->prepare("
    UPDATE bookings
    SET payment_status   = 'Unpaid',
        receipt_image    = NULL,
        reference_number = NULL,
        reject_reason    = ?,
        approved_at      = NOW()   -- restart the 7-day window so the customer can re-submit
    WHERE id = ? AND LOWER(TRIM(payment_status)) = 'pending verification'
");
$stmt->bind_param("si", $reject_reason, $booking_id);
$stmt->execute();

if ($row && $stmt->affected_rows > 0) {
    if (!empty($row['receipt_image']) && is_file(__DIR__ . '/' . $row['receipt_image'])) {
        @unlink(__DIR__ . '/' . $row['receipt_image']);
    }
    $_SESSION['msg'] = ['type' => 'success', 'text' => "Payment for Booking #$booking_id rejected. Customer can re-submit."];
} else {
    $_SESSION['msg'] = ['type' => 'error', 'text' => "Could not reject Booking #$booking_id — its payment is not awaiting verification."];
}

header("Location: admin_payments.php");
exit();