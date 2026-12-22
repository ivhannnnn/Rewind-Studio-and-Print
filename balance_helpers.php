<?php
/**
 * balance_helpers.php — shared rules for paying the remaining balance online.
 *
 * Rule: the remaining balance (package price − down payment) can be paid
 * online any time AFTER the down payment is verified and up to the day
 * BEFORE the event date. On/after the event date the online option closes
 * (customer settles with the studio directly / via Message Admin).
 */

if (!defined('BALANCE_TZ')) {
    define('BALANCE_TZ', 'Asia/Manila');
}

/** Remaining balance for a booking row (same 30 % fallback as payment.php). */
function booking_balance_due(array $b): float {
    $package = (float) ($b['package_price'] ?? 0);
    $down    = (float) ($b['down_payment'] ?? 0);
    if ($down <= 0 && $package > 0) {
        $down = $package * 0.30;
    }
    return max(0.0, round($package - $down, 2));
}

/** True while "today" is strictly before the event date. */
function balance_window_open(?string $event_date): bool {
    if (empty($event_date)) return false;
    $tz    = new DateTimeZone(BALANCE_TZ);
    $today = new DateTimeImmutable('today', $tz);
    $event = DateTimeImmutable::createFromFormat('!Y-m-d', substr($event_date, 0, 10), $tz);
    return $event instanceof DateTimeImmutable && $today < $event;
}

/** Last day the customer can pay online (event date − 1 day), for display. */
function balance_deadline_label(?string $event_date): string {
    $ts = strtotime(substr((string) $event_date, 0, 10) . ' -1 day');
    return $ts ? date('F j, Y', $ts) : '—';
}

/** Can this booking row take a balance payment right now? */
function balance_payable(array $b): bool {
    return strtolower(trim($b['status'] ?? '')) === 'confirmed'
        && strtolower(trim($b['payment_status'] ?? '')) === 'paid'
        && strtolower(trim($b['balance_status'] ?? 'unpaid')) === 'unpaid'
        && booking_balance_due($b) > 0
        && balance_window_open($b['event_date'] ?? null);
}

/**
 * The booking that already uses this payment reference number, or null.
 * $column is where the number is about to be saved, so that the same booking
 * can send the same payment again after a rejection.
 */
function reference_used_by(mysqli $conn, string $reference, int $bookingId, string $column): ?int {
    $other = $column === 'reference_number' ? 'balance_reference_number' : 'reference_number';
    $stmt = $conn->prepare("SELECT id FROM bookings WHERE (id != ? AND $column = ?) OR $other = ? ORDER BY id LIMIT 1");
    $stmt->bind_param('iss', $bookingId, $reference, $reference);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    return $row ? (int) $row['id'] : null;
}
