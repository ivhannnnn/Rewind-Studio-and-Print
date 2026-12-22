<?php
/**
 * approve_balance_payment.php — Admin: verify the remaining-balance receipt.
 * Sets balance_status = 'Paid'. The booking's own status is untouched
 * (it stays Confirmed until the admin hits "Finish Event").
 */
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/admin_session.php';

if (!isset($_SESSION['admin']) || empty($_SESSION['admin'])) {
    header("Location: admin_login.php");
    exit();
}

if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => 'Security token mismatch.'];
    header("Location: admin_payments.php");
    exit();
}

$booking_id = (int) ($_POST['booking_id'] ?? 0);
if ($booking_id <= 0) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => 'Invalid booking ID.'];
    header("Location: admin_payments.php");
    exit();
}

$stmt = $conn->prepare("
    UPDATE bookings
    SET balance_status = 'Paid',
        balance_paid_at = NOW()
    WHERE id = ?
      AND LOWER(TRIM(balance_status)) = 'pending verification'
");
$stmt->bind_param("i", $booking_id);
$stmt->execute();

$_SESSION['msg'] = $stmt->affected_rows > 0
    ? ['type' => 'success', 'text' => "Balance payment for Booking #$booking_id approved. Booking is fully paid."]
    : ['type' => 'error',   'text' => "Could not approve Booking #$booking_id — its balance is not awaiting verification."];

header("Location: admin_payments.php");
exit();