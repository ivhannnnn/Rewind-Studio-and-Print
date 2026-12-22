<?php
/**
 * Shows a payment receipt to the customer who sent it, or to the admin.
 *   receipt.php?booking_id=12&type=payment    (or type=balance)
 * .htaccess blocks the files themselves.
 */
require_once __DIR__ . '/session_boot.php';
$isAdmin = !empty($_SESSION['admin']);
$userId  = (int) ($_SESSION['user']['id'] ?? 0);
session_write_close();   // so several receipts can load at once

$types = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
$path  = '';
if ($isAdmin || $userId > 0) {
    require __DIR__ . '/db.php';
    require_once __DIR__ . '/customer_session.php';
    require_once __DIR__ . '/admin_session.php';
    $isAdmin = !empty($_SESSION['admin']);
    $userId = (int) ($_SESSION['user']['id'] ?? 0);
    $column = ($_GET['type'] ?? '') === 'balance' ? 'balance_receipt_image' : 'receipt_image';
    $stmt = $conn->prepare("SELECT $column, user_id FROM bookings WHERE id = ?");
    $id = (int) ($_GET['booking_id'] ?? 0);
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row && ($isAdmin || ($userId > 0 && (int) $row['user_id'] === $userId))) {
        $path = (string) $row[$column];
    }
}

$file = __DIR__ . "/$path";
if (!preg_match('~^uploads/receipts/[\w-]+\.(jpg|png|webp|gif)$~', $path, $m) || !is_file($file)) {
    http_response_code(404);
    exit('Receipt not found.');
}
while (ob_get_level() > 0) {
    ob_end_clean();   // blank lines printed by db.php would corrupt the image
}
header('Content-Type: ' . $types[$m[1]]);
header('Content-Length: ' . filesize($file));
readfile($file);
