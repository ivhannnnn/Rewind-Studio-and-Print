<?php
/**
 * downpayment_helpers.php — shared rules for the down-payment deadline.
 *
 * Rule: once an admin APPROVES a booking, the customer has
 * DOWNPAYMENT_DEADLINE_DAYS (7) days to pay the down payment. The clock
 * starts at bookings.approved_at. If no receipt has been submitted by then,
 * the booking is automatically Cancelled and its date/slot is released
 * (the availability checks already ignore 'Cancelled' bookings).
 *
 * A receipt that is "Pending Verification" is NOT expired — the customer
 * paid in time; the delay is on the admin's side.
 *
 * There is no cron on the hosting plan, so expiry runs "lazily": every page
 * that reads or acts on bookings calls expire_overdue_downpayments() first.
 *
 * All time comparisons are done by MySQL (NOW()) so they are always in the
 * same timezone as bookings.approved_at.
 */

if (!defined('DOWNPAYMENT_DEADLINE_DAYS')) {
    define('DOWNPAYMENT_DEADLINE_DAYS', 7);
}

/**
 * SQL fragment that yields seconds remaining until the deadline (negative
 * once overdue, NULL if the booking was never approved). Add it to a SELECT.
 * $alias is the bookings table alias, e.g. 'b' (or '' for none).
 */
function downpayment_seconds_left_sql(string $alias = ''): string {
    $col  = ($alias !== '' ? $alias . '.' : '') . 'approved_at';
    $days = (int) DOWNPAYMENT_DEADLINE_DAYS;
    return "TIMESTAMPDIFF(SECOND, NOW(), DATE_ADD($col, INTERVAL $days DAY)) AS dp_seconds_left";
}

/**
 * Cancel every Approved booking whose down payment was not submitted within
 * the deadline. Returns the number of bookings cancelled. Never throws —
 * a failure here must not take the calling page down.
 */
function expire_overdue_downpayments(mysqli $conn): int {
    try {
        $days = (int) DOWNPAYMENT_DEADLINE_DAYS;
        $stmt = $conn->prepare("
            UPDATE bookings
            SET    status = 'Cancelled'
            WHERE  status = 'Approved'
            AND    (payment_status IS NULL OR LOWER(TRIM(payment_status)) IN ('', 'unpaid'))
            AND    approved_at IS NOT NULL
            AND    approved_at < (NOW() - INTERVAL ? DAY)
        ");
        $stmt->bind_param('i', $days);
        $stmt->execute();
        return max(0, (int) $stmt->affected_rows);
    } catch (Throwable $e) {
        error_log('expire_overdue_downpayments failed: ' . $e->getMessage());
        return 0;
    }
}

/** Deadline for display, e.g. "October 14, 2026, 3:45 PM" (no TZ shifting). */
function downpayment_deadline_label(?string $approved_at): string {
    if (empty($approved_at)) return '—';
    try {
        $dt = (new DateTimeImmutable($approved_at))
            ->modify('+' . (int) DOWNPAYMENT_DEADLINE_DAYS . ' days');
        return $dt->format('F j, Y, g:i A');
    } catch (Throwable $e) {
        return '—';
    }
}

/** "6 days left" / "5 hours left" / "less than an hour left" / "overdue". */
function downpayment_time_left_label($seconds_left): string {
    if ($seconds_left === null) return '';
    $s = (int) $seconds_left;
    if ($s <= 0)      return 'overdue';
    if ($s >= 86400)  { $d = (int) floor($s / 86400); return $d . ' day' . ($d === 1 ? '' : 's') . ' left'; }
    if ($s >= 3600)   { $h = (int) floor($s / 3600);  return $h . ' hour' . ($h === 1 ? '' : 's') . ' left'; }
    return 'less than an hour left';
}

/** True when this row was auto-cancelled by the deadline (for messaging). */
function downpayment_was_expired(array $b): bool {
    return strtolower(trim($b['status'] ?? '')) === 'cancelled'
        && in_array(strtolower(trim($b['payment_status'] ?? '')), ['', 'unpaid'], true)
        && isset($b['dp_seconds_left'])
        && (int) $b['dp_seconds_left'] <= 0;
}