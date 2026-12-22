<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/downpayment_helpers.php';
require_once __DIR__ . '/pricing_helpers.php';

// So one person cannot fill the calendar: requests waiting for the admin's answer.
const MAX_PENDING_BOOKINGS = 3;

// Free up dates held by Approved bookings that were never paid within 7 days
expire_overdue_downpayments($conn);

// ================= CHECK LOGIN (member OR guest) =================

if (!isset($_SESSION['user'])) {

    $is_guest_post = $_SERVER['REQUEST_METHOD'] === 'POST'
        && !empty($_SESSION['guest'])
        && !empty($_SESSION['guest_name'])
        && !empty($_SESSION['guest_email']);

    if (!$is_guest_post) {
        header("Location: login.php");
        exit();
    }

    $guest_name  = $_SESSION['guest_name'];
    $guest_email = $_SESSION['guest_email'];

    // Don't silently attach a guest booking to an existing member's email —
    // send them to log in properly instead.
    $existing = $conn->prepare("SELECT id FROM users WHERE email = ? LIMIT 1");
    $existing->bind_param("s", $guest_email);
    $existing->execute();
    $existing->store_result();

    if ($existing->num_rows > 0) {
        $existing->close();
        $_SESSION['login_error'] = "An account already exists with that email. Please log in to book.";
        header("Location: login.php");
        exit();
    }
    $existing->close();

    // Create a minimal account for this guest so the booking has a real user_id.
    $stmt_guest = $conn->prepare("INSERT INTO users (full_name, email) VALUES (?, ?)");
    $stmt_guest->bind_param("ss", $guest_name, $guest_email);

    if (!$stmt_guest->execute()) {
        $_SESSION['booking_error'] = "We couldn't set up your guest booking. Please try again.";
        header("Location: book.php?service=" . urlencode($_POST['service_name'] ?? ''));
        exit();
    }

    $new_user_id = $stmt_guest->insert_id;
    session_regenerate_id(true);

    $_SESSION['user'] = [
        'id'        => $new_user_id,
        'full_name' => $guest_name,
        'email'     => $guest_email,
        'is_guest'  => true,
        'key'       => customer_session_key($conn, (int) $new_user_id),
    ];
    unset($_SESSION['guest'], $_SESSION['guest_name'], $_SESSION['guest_email']);
}

$user_id = $_SESSION['user']['id'];

// ================= SERVICE PRICES + CATEGORY =================
// category drives which availability pool a booking counts against:
//   - Studio: many bookings per day, each in a DIFFERENT time slot (5 fixed slots).
//   - Event:  only 1 booking per day (no slot system).

// Current prices come from pricing_helpers.php (editable in admin_pricing.php).
$prices = get_service_prices($conn);

// The 5 fixed time slots studio bookings must choose from.
$studio_slots = ['9:00-10:00 am', '10:30-11:30 am', '1:00-2:00 pm', '2:30-3:30 pm', '4:00-5:00 pm'];

// EVERY studio service EXCEPT Studio Rental covers up to 5 pax; every
// additional person costs the admin-set rate (admin_pricing.php). This is the
// single source of truth for the fee.
$FAMILY_SHOOT_FREE_PAX_LIMIT = PRICING_FREE_PAX_LIMIT;
$FAMILY_SHOOT_EXTRA_PERSON_RATE = get_extra_person_rate($conn);

// ================= PROCESS FORM =================

if ($_SERVER['REQUEST_METHOD'] == "POST") {

    // ================= CSRF CHECK =================

    if (!hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'] ?? '')) {
        $_SESSION['booking_error'] = "❌ Your session expired. Please try submitting again.";
        header("Location: book.php?service=" . urlencode($_POST['service_name'] ?? ''));
        exit();
    }

    // Rotate the token after use
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));

    // ================= NON-REFUNDABLE ACKNOWLEDGMENT =================

    if (empty($_POST['agree_nonrefundable'])) {
        $_SESSION['booking_error'] =
            "❌ Please acknowledge that the down payment is non-refundable before submitting.";
        header("Location: book.php?service=" . urlencode($_POST['service_name'] ?? ''));
        exit();
    }

    $service_name = trim($_POST['service_name'] ?? '');
    $event_date   = (string) ($_POST['event_date'] ?? '');
    $event_time   = trim($_POST['event_time'] ?? '');
    $phone        = trim($_POST['phone'] ?? '');
    $notes        = trim($_POST['notes'] ?? '');

    $service_info = $prices[$service_name] ?? null;
    if ($service_info === null) {
        // Unknown, hidden or expired service — never book it (or at ₱0).
        $_SESSION['booking_error'] = "❌ That service is no longer available. Please choose another one.";
        header("Location: services.php");
        exit();
    }
    $category     = $service_info['category'];
    $is_studio    = ($category === 'studio');
    $booking_form = $service_info['booking_form'];
    $charges_pax  = $is_studio && $booking_form !== 'studio_rental';

    // ================= CATEGORY-SPECIFIC FIELDS =================

    if ($is_studio) {
        $shoot_type         = trim($_POST['shoot_type'] ?? '');
        $celebrant_name     = trim($_POST['celebrant_name'] ?? '');
        $celebrant_nickname = trim($_POST['celebrant_nickname'] ?? '');
        $family_count_raw   = trim($_POST['family_count'] ?? '');
        $family_count       = ($family_count_raw !== '') ? (int) $family_count_raw : null;

        if ($charges_pax && ($family_count === null || $family_count < 1)) {
            $_SESSION['booking_error'] = "❌ Please enter the total number of people for the shoot.";
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }
        if ($family_count > PRICING_MAX_PAX) {
            $_SESSION['booking_error'] = "❌ Studio bookings are for up to " . PRICING_MAX_PAX . " people. Please message us for a bigger group.";
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }
        $celebrant_birthday = trim($_POST['celebrant_birthday'] ?? '') ?: null;
        $theme              = trim($_POST['theme'] ?? '');
        $location           = trim($_POST['location'] ?? '');

        $client_address = null; $coordination_name = null; $event_type = null;
        $church = null; $reception = null; $prenup_info = null;
        $prenup_date = null; $prenup_location = null; // NEW

        // Studio bookings must use one of the 5 fixed time slots.
        if (!in_array($event_time, $studio_slots, true)) {
            $_SESSION['booking_error'] = "❌ Please choose one of the available time slots.";
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }

    } else {
        $location           = trim($_POST['location'] ?? '');
        $client_address     = trim($_POST['client_address'] ?? '');
        $coordination_name  = trim($_POST['coordination_name'] ?? '');
        $event_type         = trim($_POST['event_type'] ?? '');
        $church             = trim($_POST['church'] ?? '');
        $reception          = trim($_POST['reception'] ?? '');

        // NEW: prenup date + location are submitted separately.
        $prenup_date_raw = trim($_POST['prenup_date'] ?? '');
        $prenup_location = trim($_POST['prenup_location'] ?? '');
        $prenup_date     = null;

        if ($prenup_date_raw !== '') {
            $pd = DateTime::createFromFormat('Y-m-d', $prenup_date_raw);
            if (!$pd || $pd->format('Y-m-d') !== $prenup_date_raw) {
                $_SESSION['booking_error'] = "❌ Please enter a valid prenup date.";
                header("Location: book.php?service=" . urlencode($service_name));
                exit();
            }
            if ($prenup_date_raw < date('Y-m-d')) {
                $_SESSION['booking_error'] = "❌ The prenup date cannot be in the past.";
                header("Location: book.php?service=" . urlencode($service_name));
                exit();
            }
            $prenup_date = $prenup_date_raw;
        }

        if (mb_strlen($prenup_location) > 200) {
            $prenup_location = mb_substr($prenup_location, 0, 200);
        }
        if ($prenup_location === '') {
            $prenup_location = null;
        }

        // NEW: build the readable prenup_info text here (e.g. "November 5, 2026 — Tagaytay")
        // so existing admin pages that display prenup_info keep working.
        $prenup_parts = [];
        if ($prenup_date !== null) {
            $prenup_parts[] = (new DateTime($prenup_date))->format('F j, Y');
        }
        if ($prenup_location !== null) {
            $prenup_parts[] = $prenup_location;
        }
        $prenup_info = $prenup_parts ? implode(' — ', $prenup_parts) : null;

        $needs_church_recept = ($booking_form === 'wedding');
        $is_debut = ($booking_form === 'debut');
        if ($is_debut) {
            // Debut bookings only collect date, time, location, phone and notes.
            $client_address = null; $coordination_name = null; $event_type = null;
            $church = null; $reception = null; $prenup_info = null;
            $prenup_date = null; $prenup_location = null; // NEW
        }
        $missing = null;
        if ($is_debut) { /* nothing extra is required for debut */ }
        elseif ($client_address === '')                         $missing = 'your address';
        elseif ($event_type === '')                             $missing = 'the event';
        elseif ($needs_church_recept && $church === '')         $missing = 'the church';
        elseif ($needs_church_recept && $reception === '')      $missing = 'the reception venue';
        if ($missing !== null) {
            $_SESSION['booking_error'] = "❌ Please enter $missing.";
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }

        $shoot_type = null; $celebrant_name = null; $celebrant_nickname = null;
        $family_count = null; $celebrant_birthday = null; $theme = null;

        if ($event_time === '') {
            $_SESSION['booking_error'] = "❌ Please choose an event time.";
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }
        // 14:00 from the time picker, or 2:00 PM typed in a browser without one.
        if (!preg_match('/^(([01]\d|2[0-3]):[0-5]\d|(0?[1-9]|1[0-2]):[0-5]\d ?[AP]M)$/i', $event_time)) {
            $_SESSION['booking_error'] = "❌ Please choose a valid event time (e.g. 2:00 PM).";
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }
    }

    // ================= VALIDATE PHONE =================

    if (!preg_match('/^(09\d{9}|\+639\d{9})$/', $phone)) {

        $_SESSION['booking_error'] =
            "❌ Please enter a valid contact number (e.g. 09171234567).";

        header("Location: book.php?service=" . urlencode($service_name));
        exit();

    }

    // ================= VALIDATE DATE =================

    // Only the exact YYYY-MM-DD form can be compared as text below.
    $parsed_date = DateTime::createFromFormat('Y-m-d', $event_date);
    if (!$parsed_date || $parsed_date->format('Y-m-d') !== $event_date || $event_date > date('Y-m-d', strtotime('+2 years'))) {

        $_SESSION['booking_error'] =
            "❌ Please choose a valid date within the next 2 years.";

        header("Location: book.php?service=" . urlencode($service_name));
        exit();

    }

    if ($event_date < date("Y-m-d")) {

        $_SESSION['booking_error'] =
            "❌ You cannot book a past date.";

        header("Location: book.php?service=" . urlencode($service_name));
        exit();

    }

    // ================= REQUESTS STILL WAITING =================

    $waiting = $conn->prepare("SELECT COUNT(*) FROM bookings WHERE user_id = ? AND status = 'Pending' AND event_date >= CURDATE()");
    $waiting->bind_param("i", $user_id);
    $waiting->execute();
    if ($waiting->get_result()->fetch_row()[0] >= MAX_PENDING_BOOKINGS) {
        $_SESSION['booking_error'] = "❌ You already have " . MAX_PENDING_BOOKINGS
            . " bookings waiting for approval. Please wait for our answer, or cancel one of them first.";
        header("Location: book.php?service=" . urlencode($service_name));
        exit();
    }

    // ================= PRICE =================

    $package_price = $service_info['price'];

    $extra_person_fee = 0;

    if ($charges_pax && $family_count !== null && $family_count > $FAMILY_SHOOT_FREE_PAX_LIMIT) {
        $extra_pax = $family_count - $FAMILY_SHOOT_FREE_PAX_LIMIT;
        $extra_person_fee = $extra_pax * $FAMILY_SHOOT_EXTRA_PERSON_RATE;
        $package_price += $extra_person_fee;
    }

    // Payment plan (down payment vs. pay in full) is chosen later, at
    // payment time — see payment.php / booking_status.php. Every booking
    // starts out on the standard 30% down payment.
    $down_payment = $package_price * 0.30;

    // ================= LOCK THIS DATE + CATEGORY =================

    $lock_name = "booking_" . $category . "_" . $event_date;

    $lock_stmt = $conn->prepare("SELECT GET_LOCK(?, 10) AS got_lock");
    $lock_stmt->bind_param("s", $lock_name);
    $lock_stmt->execute();
    $got_lock = $lock_stmt->get_result()->fetch_assoc()['got_lock'] ?? 0;

    if (!$got_lock) {
        $_SESSION['booking_error'] =
            "⏳ This date is currently being booked by someone else. Please try again in a moment.";

        header("Location: book.php?service=" . urlencode($service_name));
        exit();
    }

    // From here on we hold the lock, so we MUST release it before every exit().

    // ================= CHECK EXISTING BOOKINGS (per category) =================

    $check = $conn->prepare("
        SELECT id, event_time
        FROM bookings
        WHERE event_date = ?
        AND category = ?
        AND status NOT IN ('Cancelled', 'Rejected')
    ");
    $check->bind_param("ss", $event_date, $category);
    $check->execute();
    $existing_rows = $check->get_result()->fetch_all(MYSQLI_ASSOC);

    if ($is_studio) {

        $taken_slots = array_unique(array_column($existing_rows, 'event_time'));

        if (in_array($event_time, $taken_slots, true)) {
            $_SESSION['booking_error'] =
                "❌ That time slot is already booked on this date. Please choose another slot.";
            $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }

        if (count($taken_slots) >= count($studio_slots)) {
            $_SESSION['booking_error'] =
                "❌ All studio time slots for this date are already booked. Please choose another date.";
            $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }

    } else {

        if (count($existing_rows) >= 1) {
            $_SESSION['booking_error'] =
                "❌ This date is already booked for an event. Only one event booking is allowed per day, please choose another date.";
            $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }
    }

    // ================= INSERT BOOKING =================

    try {

        $stmt = $conn->prepare("
            INSERT INTO bookings
            (
                user_id, service_name, category, package_price, down_payment,
                event_date, event_time, location, phone_number, notes,
                shoot_type, celebrant_name, celebrant_nickname, family_count,
                celebrant_birthday, theme,
                client_address, coordination_name, event_type, church, reception, prenup_info,
                prenup_date, prenup_location,
                status, payment_status
            )
            VALUES
            (
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?,
                ?, ?, ?, ?, ?, ?,
                ?, ?,
                'Pending', 'Unpaid'
            )
        ");

        // NEW: two extra "s" at the end for prenup_date and prenup_location (24 params total)
        // payment_plan is left at its DB default ('down_payment') — the client
        // picks a plan later, at payment time (see payment.php).
        $stmt->bind_param(
            "issddssssssssissssssssss",
            $user_id, $service_name, $category, $package_price, $down_payment,
            $event_date, $event_time, $location, $phone, $notes,
            $shoot_type, $celebrant_name, $celebrant_nickname, $family_count,
            $celebrant_birthday, $theme,
            $client_address, $coordination_name, $event_type, $church, $reception, $prenup_info,
            $prenup_date, $prenup_location
        );

        if ($stmt->execute()) {

            $success_msg = "🎉 Booking request submitted successfully!

            Please wait for the administrator to approve your booking.
            Once approved, you can pay your required down payment — or choose
            to pay in full instead when you're ready to pay.
            Please remember that this payment is non-refundable.";

            if ($extra_person_fee > 0) {
                $success_msg .= "

                Note: an extra-person fee of ₱" . number_format($extra_person_fee, 2)
                    . " was added for " . ($family_count - $FAMILY_SHOOT_FREE_PAX_LIMIT)
                    . " pax beyond the included " . $FAMILY_SHOOT_FREE_PAX_LIMIT . ", bringing your package total to ₱"
                    . number_format($package_price, 2) . ".";
            }

            $_SESSION['booking_success'] = $success_msg;

        } else {

            error_log("Booking insert failed: " . $stmt->error);
            $_SESSION['booking_error'] =
                "❌ Booking failed. Please try again in a moment.";

        }

    } catch (mysqli_sql_exception $e) {

        error_log("Booking insert exception: " . $e->getMessage());
        $_SESSION['booking_error'] =
            "❌ Booking failed. Please try again in a moment.";

    }

    // Release the date+category lock.
    $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");

    header("Location: book.php?service=" . urlencode($service_name));

    exit();

}