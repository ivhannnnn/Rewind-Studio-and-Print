<?php
/**
 * reschedule_helpers.php
 *
 * Lets an admin move a booking to a new date/time when the customer has a
 * valid reason. It applies the SAME availability rules as a new booking
 * (process_booking.php):
 *
 *   - Studio: 5 fixed slots per day; a slot can only be held once.
 *   - Events (wedding/debut/prenup...): only ONE booking per day.
 *   - Studio and Event calendars are separate (scoped by `category`).
 *   - Cancelled bookings don't hold a date.
 *
 * The booking itself (status, price, down payment, payment status) is left
 * untouched - only the schedule changes - so a paid down payment stays valid.
 * Every reschedule is saved in `booking_reschedules` (old -> new + reason +
 * which admin) and the customer is told in the booking chat (and by email
 * when SMTP is configured).
 */

require_once __DIR__ . '/message_helpers.php';
require_once __DIR__ . '/mail_helpers.php';

const RESCHEDULABLE_STATUSES = ['Pending', 'Approved', 'Confirmed'];

function studio_time_slots(): array
{
    return ['9:00-10:00 am', '10:30-11:30 am', '1:00-2:00 pm', '2:30-3:30 pm', '4:00-5:00 pm'];
}

function ensure_reschedule_table(mysqli $conn): void
{
    $conn->query("
        CREATE TABLE IF NOT EXISTS booking_reschedules (
            id           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            booking_id   INT UNSIGNED NOT NULL,
            old_date     DATE         NOT NULL,
            old_time     VARCHAR(50)  NULL,
            new_date     DATE         NOT NULL,
            new_time     VARCHAR(50)  NULL,
            reason       TEXT         NOT NULL,
            admin_name   VARCHAR(100) NOT NULL DEFAULT 'Admin',
            created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_booking (booking_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

/** Latest reschedule per booking: [booking_id => row]. */
function latest_reschedules(mysqli $conn): array
{
    ensure_reschedule_table($conn);
    $out = [];
    $res = $conn->query("
        SELECT r.*
        FROM   booking_reschedules r
        JOIN  (SELECT booking_id, MAX(id) AS max_id FROM booking_reschedules GROUP BY booking_id) m
              ON m.max_id = r.id
    ");
    while ($row = $res->fetch_assoc()) {
        $out[(int)$row['booking_id']] = $row;
    }
    return $out;
}

function reschedule_error_response(string $msg): array
{
    return ['ok' => false, 'msg' => $msg];
}

/**
 * @return array{ok: bool, msg: string}
 */
function reschedule_booking(mysqli $conn, int $bookingId, string $newDate, string $newTime, string $reason, string $adminName): array
{
    ensure_reschedule_table($conn);
    ensure_message_tables($conn);

    $reason    = trim($reason);
    $newTime   = trim($newTime);
    $adminName = trim($adminName) !== '' ? trim($adminName) : 'Admin';

    // ── Input checks ────────────────────────────────────────────────────
    if ($reason === '') {
        return reschedule_error_response('Please enter the reason for rescheduling.');
    }
    if (mb_strlen($reason) > 500) {
        $reason = mb_substr($reason, 0, 500);
    }

    $d = DateTime::createFromFormat('Y-m-d', $newDate);
    if (!$d || $d->format('Y-m-d') !== $newDate) {
        return reschedule_error_response('Please choose a valid new date.');
    }
    if ($newDate < date('Y-m-d')) {
        return reschedule_error_response('The new date cannot be in the past.');
    }

    // ── Load the booking ────────────────────────────────────────────────
    $stmt = $conn->prepare("
        SELECT b.id, b.user_id, b.service_name, b.category, b.event_date, b.event_time, b.status,
               u.full_name, u.email
        FROM   bookings b
        JOIN   users u ON u.id = b.user_id
        WHERE  b.id = ?
    ");
    $stmt->bind_param('i', $bookingId);
    $stmt->execute();
    $b = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$b) {
        return reschedule_error_response('Booking not found.');
    }
    if (!in_array($b['status'], RESCHEDULABLE_STATUSES, true)) {
        return reschedule_error_response('Only Pending, Approved or Confirmed bookings can be rescheduled.');
    }

    $category = ($b['category'] ?? 'event') === 'studio' ? 'studio' : 'event';
    $isStudio = ($category === 'studio');

    if ($isStudio) {
        if (!in_array($newTime, studio_time_slots(), true)) {
            return reschedule_error_response('Please choose one of the studio time slots.');
        }
    } else {
        if ($newTime === '' || !preg_match('/^\d{2}:\d{2}$/', $newTime)) {
            return reschedule_error_response('Please choose a valid event time.');
        }
        // Keep the same 12-hour style customers see elsewhere (e.g. 2:30 PM).
        $newTime = date('g:i A', strtotime($newTime));
    }

    $oldDate = $b['event_date'];
    $oldTime = $b['event_time'];
    if ($oldDate === $newDate && (string)$oldTime === $newTime) {
        return reschedule_error_response('That is already the current schedule.');
    }

    // ── Lock the target date+category (same lock process_booking uses) ───
    $lockName = 'booking_' . $category . '_' . $newDate;
    $ls = $conn->prepare('SELECT GET_LOCK(?, 10) AS got_lock');
    $ls->bind_param('s', $lockName);
    $ls->execute();
    $got = (int)($ls->get_result()->fetch_assoc()['got_lock'] ?? 0);
    $ls->close();
    if (!$got) {
        return reschedule_error_response('That date is being booked right now. Please try again in a moment.');
    }
    $release = function () use ($conn, $lockName) {
        $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lockName) . "')");
    };

    try {
        // ── Availability on the new date (ignoring THIS booking) ─────────
        $cs = $conn->prepare("
            SELECT event_time FROM bookings
            WHERE  event_date = ? AND category = ? AND status NOT IN ('Cancelled', 'Rejected') AND id != ?
        ");
        $cs->bind_param('ssi', $newDate, $category, $bookingId);
        $cs->execute();
        $others = $cs->get_result()->fetch_all(MYSQLI_ASSOC);
        $cs->close();

        if ($isStudio) {
            $taken = array_column($others, 'event_time');
            if (in_array($newTime, $taken, true)) {
                $release();
                return reschedule_error_response('That time slot is already booked on the new date. Choose another slot or date.');
            }
        } elseif (count($others) >= 1) {
            $release();
            return reschedule_error_response('The new date already has an event booked (only one event per day). Choose another date.');
        }

        // ── Apply + log, atomically ──────────────────────────────────────
        $conn->begin_transaction();

        $up = $conn->prepare("UPDATE bookings SET event_date = ?, event_time = ? WHERE id = ?");
        $up->bind_param('ssi', $newDate, $newTime, $bookingId);
        $up->execute();
        $up->close();

        $log = $conn->prepare("
            INSERT INTO booking_reschedules (booking_id, old_date, old_time, new_date, new_time, reason, admin_name)
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");
        $log->bind_param('issssss', $bookingId, $oldDate, $oldTime, $newDate, $newTime, $reason, $adminName);
        $log->execute();
        $log->close();

        // Tell the customer in the booking chat.
        $oldLabel = date('F j, Y', strtotime($oldDate)) . ($oldTime ? ' · ' . $oldTime : '');
        $newLabel = date('F j, Y', strtotime($newDate)) . ' · ' . $newTime;
        $chat = "📅 Your booking for {$b['service_name']} has been rescheduled.\n"
              . "From: {$oldLabel}\nTo: {$newLabel}\nReason: {$reason}";

        $uid = (int)$b['user_id'];
        $m = $conn->prepare("
            INSERT INTO messages (user_id, booking_id, message, sender, status, created_at)
            VALUES (?, ?, ?, 'admin', 'unread', NOW())
        ");
        $m->bind_param('iis', $uid, $bookingId, $chat);
        $m->execute();
        $m->close();

        $conn->commit();
    } catch (Throwable $e) {
        try { $conn->rollback(); } catch (Throwable $ignored) {}
        $release();
        error_log('reschedule_booking() failed: ' . $e->getMessage());
        return reschedule_error_response('Something went wrong while rescheduling. Nothing was changed.');
    }

    $release();

    // Email is best-effort: the reschedule is already saved either way.
    try {
        if (!empty($b['email'])) {
            $safe = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
            send_studio_email(
                $b['email'],
                $b['full_name'] ?? '',
                'Your Rewind Studio booking has been rescheduled',
                '<p>Hi ' . $safe($b['full_name']) . ',</p>'
                . '<p>Your booking for <strong>' . $safe($b['service_name']) . '</strong> has been rescheduled.</p>'
                . '<p><strong>From:</strong> ' . $safe($oldLabel) . '<br><strong>To:</strong> ' . $safe($newLabel)
                . '<br><strong>Reason:</strong> ' . $safe($reason) . '</p>'
                . '<p>If this doesn\'t work for you, please message us from your Booking Status page.</p>',
                "Your booking for {$b['service_name']} has been rescheduled.\nFrom: {$oldLabel}\nTo: {$newLabel}\nReason: {$reason}"
            );
        }
    } catch (Throwable $e) {
        error_log('reschedule email failed: ' . $e->getMessage());
    }

    return ['ok' => true, 'msg' => 'Booking #' . $bookingId . ' rescheduled to ' . date('F j, Y', strtotime($newDate)) . ' · ' . $newTime . '.'];
}