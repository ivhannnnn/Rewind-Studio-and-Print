<?php
/**
 * cancel_booking.php — Customer: cancel their own booking
 *
 * Only allows cancellation while the booking is still 'Pending' or
 * 'Approved' AND no payment has been marked 'Paid' yet. Once a booking
 * is Confirmed/Completed, or the down payment has been verified, the
 * customer must reach out via Message Admin instead (money is already
 * involved at that point).
 */
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';

if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit();
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header("Location: booking_status.php");
    exit();
}

// CSRF
$csrf = $_POST['csrf_token'] ?? '';
if (!hash_equals($_SESSION['csrf_token'] ?? '', $csrf)) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => 'Security token mismatch. Please try again.'];
    header("Location: booking_status.php");
    exit();
}

$user_id    = (int) $_SESSION['user']['id'];
$booking_id = (int) ($_POST['booking_id'] ?? 0);

if ($booking_id <= 0) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => 'Invalid booking.'];
    header("Location: booking_status.php");
    exit();
}

// Fetch booking and confirm it belongs to this user
$stmt = $conn->prepare("
    SELECT status, payment_status
    FROM bookings
    WHERE id = ? AND user_id = ?
    LIMIT 1
");
$stmt->bind_param("ii", $booking_id, $user_id);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();

if (!$booking) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => "Booking #$booking_id not found."];
    header("Location: booking_status.php");
    exit();
}

$status  = $booking['status'];
$payment = strtolower(trim($booking['payment_status'] ?? ''));

$cancellable = in_array($status, ['Pending', 'Approved'], true) && $payment !== 'paid';

if (!$cancellable) {
    $_SESSION['msg'] = [
        'type' => 'error',
        'text' => "Booking #$booking_id can no longer be cancelled here — please message admin for help."
    ];
    header("Location: booking_status.php");
    exit();
}

$update = $conn->prepare("UPDATE bookings SET status = 'Cancelled' WHERE id = ? AND user_id = ?
    AND status IN ('Pending', 'Approved') AND LOWER(TRIM(COALESCE(payment_status, ''))) != 'paid'");
$update->bind_param("ii", $booking_id, $user_id);
$update->execute();

if ($update->affected_rows > 0) {
    $_SESSION['msg'] = ['type' => 'success', 'text' => "Booking #$booking_id has been cancelled."];
} else {
    $_SESSION['msg'] = ['type' => 'error', 'text' => "Could not cancel booking #$booking_id. Please try again."];
}

header("Location: booking_status.php");
exit();