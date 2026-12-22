<?php
/**
 * approve_payment.php — Admin: mark payment as Paid + booking as Confirmed
 *
 * Fixed: raw $booking_id interpolated into $conn->query() string → SQL injection
 *        Now uses a prepare() for the check query too.
 * Fixed: no CSRF token validation added.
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

$booking_id = (int) ($_POST['booking_id'] ?? 0);

if ($booking_id <= 0) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => 'Invalid booking ID.'];
    header("Location: admin_payments.php");
    exit();
}

// Check current payment_status — now uses prepared statement (no raw interpolation)
$check = $conn->prepare("SELECT payment_status, status FROM bookings WHERE id = ?");
$check->bind_param("i", $booking_id);
$check->execute();
$current = $check->get_result()->fetch_assoc();

if (!$current) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => "Booking #$booking_id not found."];
    header("Location: admin_payments.php");
    exit();
}

$stmt = $conn->prepare("
    UPDATE bookings
    SET payment_status = 'Paid',
        status         = IF(status = 'Approved', 'Confirmed', status),
        approved_at    = NOW()
    WHERE id = ?
    AND LOWER(TRIM(payment_status)) = 'pending verification'
");
$stmt->bind_param("i", $booking_id);
$stmt->execute();

if ($stmt->affected_rows > 0) {
    // A cancelled booking stays cancelled: its date may be someone else's now.
    $_SESSION['msg'] = ['type' => 'success', 'text' => in_array($current['status'], ['Cancelled', 'Rejected'], true)
        ? "Payment for Booking #$booking_id was recorded, but the booking stays {$current['status']}."
        : "Payment for Booking #$booking_id approved! Booking is now Confirmed."];
} else {
    $current_status = htmlspecialchars($current['payment_status']);
    $_SESSION['msg'] = [
        'type' => 'error',
        'text' => "Could not approve Booking #$booking_id. Current payment status is: \"$current_status\". It must be \"Pending Verification\".",
    ];
}

header("Location: admin_payments.php");
exit();