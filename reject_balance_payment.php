<?php
/**
 * reject_balance_payment.php — Admin: reject a submitted balance receipt.
 * Resets balance_status to 'Unpaid' (customer can re-submit) and leaves the
 * down payment / booking status alone.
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

$booking_id    = (int) ($_POST['booking_id'] ?? 0);
$reject_reason = trim($_POST['reject_reason'] ?? '');

if ($booking_id <= 0) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => 'Invalid booking ID.'];
    header("Location: admin_payments.php");
    exit();
}

$row_stmt = $conn->prepare("
    SELECT balance_receipt_image FROM bookings
    WHERE id = ? AND LOWER(TRIM(balance_status)) = 'pending verification'
");
$row_stmt->bind_param("i", $booking_id);
$row_stmt->execute();
$row = $row_stmt->get_result()->fetch_assoc();

if (!$row) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => "Could not reject Booking #$booking_id — its balance is not awaiting verification."];
    header("Location: admin_payments.php");
    exit();
}

$stmt = $conn->prepare("
    UPDATE bookings
    SET balance_status           = 'Unpaid',
        balance_receipt_image    = NULL,
        balance_reference_number = NULL,
        balance_reject_reason    = ?
    WHERE id = ?
      AND LOWER(TRIM(balance_status)) = 'pending verification'
");
$stmt->bind_param("si", $reject_reason, $booking_id);
$stmt->execute();

if ($stmt->affected_rows > 0) {
    if (!empty($row['balance_receipt_image'])) {
        $filepath = __DIR__ . '/' . $row['balance_receipt_image'];
        if (is_file($filepath)) {
            @unlink($filepath);
        }
    }
    $_SESSION['msg'] = ['type' => 'success', 'text' => "Balance payment for Booking #$booking_id rejected. Customer can re-submit."];
} else {
    $_SESSION['msg'] = ['type' => 'error', 'text' => "Could not reject Booking #$booking_id."];
}

header("Location: admin_payments.php");
exit();