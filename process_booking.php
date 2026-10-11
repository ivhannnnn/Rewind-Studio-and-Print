<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/downpayment_helpers.php';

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
    // send them to log in properly instead (mirrors the check already done
    // when the guest session was created, re-checked here in case an
    // account was registered with this email in the meantime).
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

    // Create a minimal account for this guest so the booking has a real
    // user_id to point at (same shape as the Google/Facebook login flow,
    // which also inserts without a username or password).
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
    ];
    unset($_SESSION['guest'], $_SESSION['guest_name'], $_SESSION['guest_email']);

    // Rotate CSRF token to match the fresh session id, and re-issue it as
    // part of the same response the booking form's token check expects
    // below (it was already validated against the pre-regeneration
    // session further down via $_SESSION['csrf_token'], which persists
    // across session_regenerate_id(true) since we didn't unset it).
}

$user_id = $_SESSION['user']['id'];

// ================= SERVICE PRICES + CATEGORY =================
// category drives which availability pool a booking counts against:
// Studio Services (studio) and Events Services (event) are tracked
// SEPARATELY, since two different people handle studio vs. event bookings.
//   - Studio: many bookings per day are allowed, as long as each one uses
//     a DIFFERENT time slot (5 fixed slots per day).
//   - Event:  only 1 booking per day (no slot system).

$prices = [

    // Wedding photo & video packages
    "Silver Package"   => ['price' => 29999, 'category' => 'event'],
    "Gold Package"     => ['price' => 32999, 'category' => 'event'],
    "Platinum Package" => ['price' => 38999, 'category' => 'event'],

    // Prenup / portrait packages
    "Diamond Package"  => ['price' => 19999, 'category' => 'event'],
    "Pearl Package"    => ['price' => 14499, 'category' => 'event'],
    "Amethyst Package" => ['price' => 7999,  'category' => 'event'],

    // Debut (on-the-day) packages
    "Gen Z"     => ['price' => 27499, 'category' => 'event'],
    "Gen Alpha" => ['price' => 30499, 'category' => 'event'],
    "Gen Beta"  => ['price' => 36499, 'category' => 'event'],

    // Pre-Birthday (pre-debut) studio & outdoor sessions
    "Photo Studio Only — Package 1" => ['price' => 3500, 'category' => 'studio'],
    "Photo Studio Only — Package 2" => ['price' => 4500, 'category' => 'studio'],
    "Photo Studio Only — Package 3" => ['price' => 5500, 'category' => 'studio'],
    "Outdoor (Pre-Debut)"           => ['price' => 7500, 'category' => 'studio'],

    // Family shoot
    "Family Shoot — Quick Session" => ['price' => 2200, 'category' => 'studio'],
    "Family Shoot — Full Session"  => ['price' => 3500, 'category' => 'studio'],

    // Other services
    "Graduation"    => ['price' => 3500, 'category' => 'studio'],
    "Studio Rental" => ['price' => 1000, 'category' => 'studio'],
    "Maternity"     => ['price' => 4500, 'category' => 'studio'],
    "Newborn"       => ['price' => 6500, 'category' => 'studio'],

];

// The 5 fixed time slots studio bookings must choose from.
$studio_slots = ['9:00-10:00 am', '10:30-11:30 am', '1:00-2:00 pm', '2:30-3:30 pm', '4:00-5:00 pm'];

// EVERY studio service EXCEPT Studio Rental (Photo Studio, Outdoor, Family
// Shoot, Graduation, Maternity, Newborn) covers up to 5 pax; every additional
// person is +₱100. This is the single source of truth for the fee —
// book.php only shows a client-side preview of the same rate.
// (Constant names kept as-is so the rest of the file doesn't change.)
$FAMILY_SHOOT_FREE_PAX_LIMIT = 5;
$FAMILY_SHOOT_EXTRA_PERSON_RATE = 100;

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
    // The booking form has a required checkbox, but browser-side "required"
    // can be bypassed, so it is enforced here as well.

    if (empty($_POST['agree_nonrefundable'])) {
        $_SESSION['booking_error'] =
            "❌ Please acknowledge that the down payment is non-refundable before submitting.";
        header("Location: book.php?service=" . urlencode($_POST['service_name'] ?? ''));
        exit();
    }

    $service_name = trim($_POST['service_name'] ?? '');
    $event_date   = $_POST['event_date'] ?? '';
    $event_time   = trim($_POST['event_time'] ?? '');
    $phone        = trim($_POST['phone'] ?? '');
    $notes        = trim($_POST['notes'] ?? '');

    $service_info = $prices[$service_name] ?? ['price' => 0, 'category' => 'event'];
    $category     = $service_info['category'];
    $is_studio    = ($category === 'studio');

    // ================= CATEGORY-SPECIFIC FIELDS =================

    if ($is_studio) {
        $shoot_type         = trim($_POST['shoot_type'] ?? '');
        $celebrant_name     = trim($_POST['celebrant_name'] ?? '');
        $celebrant_nickname = trim($_POST['celebrant_nickname'] ?? '');
        $family_count_raw   = trim($_POST['family_count'] ?? '');
        $family_count       = ($family_count_raw !== '') ? (int) $family_count_raw : null;

        // The head count drives the extra-person fee on every studio service
        // except Studio Rental (a rental isn't priced per person), so it can't
        // be left blank there (browser "required" can be bypassed).
        if ($service_name !== 'Studio Rental' && ($family_count === null || $family_count < 1)) {
            $_SESSION['booking_error'] = "❌ Please enter the total number of people for the shoot.";
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }
        $celebrant_birthday = trim($_POST['celebrant_birthday'] ?? '') ?: null;
        $theme              = trim($_POST['theme'] ?? '');
        $location           = trim($_POST['location'] ?? ''); // studio venue is always our studio, but keep field for consistency

        $client_address = null; $coordination_name = null; $event_type = null;
        $church = null; $reception = null; $prenup_info = null;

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
        $prenup_info        = trim($_POST['prenup_info'] ?? '');

        // Address is required for wedding/event bookings (browser "required"
        // can be bypassed, so it is enforced here too).
        $needs_church_recept = !in_array($service_name, ['Diamond Package', 'Pearl Package', 'Amethyst Package'], true);
        $is_debut = in_array($service_name, ['Gen Z', 'Gen Alpha', 'Gen Beta'], true);
        if ($is_debut) {
            // Debut bookings only collect date, time, location, phone and notes.
            $client_address = null; $coordination_name = null; $event_type = null;
            $church = null; $reception = null; $prenup_info = null;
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

        // Wedding/event time is a normal free time-of-day pick, not a fixed slot.
        if ($event_time === '') {
            $_SESSION['booking_error'] = "❌ Please choose an event time.";
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }
    }

    // ================= VALIDATE PHONE =================
    // Accept PH mobile formats: 09XXXXXXXXX or +639XXXXXXXXX

    if (!preg_match('/^(09\d{9}|\+639\d{9})$/', $phone)) {

        $_SESSION['booking_error'] =
            "❌ Please enter a valid contact number (e.g. 09171234567).";

        header("Location: book.php?service=" . urlencode($service_name));
        exit();

    }

    // ================= VALIDATE DATE =================

    if ($event_date < date("Y-m-d")) {

        $_SESSION['booking_error'] =
            "❌ You cannot book a past date.";

        header("Location: book.php?service=" . urlencode($service_name));
        exit();

    }

    // ================= PRICE =================
    // Every studio service covers up to 5 pax; every pax beyond that adds
    // ₱100 to the package price (and therefore to the 30% down payment).
    // This is computed here from the submitted family_count — never from
    // a client-supplied total — so it can't be tampered with in the form.

    $package_price = $service_info['price'];

    $extra_person_fee = 0;

    if ($is_studio && $service_name !== 'Studio Rental' && $family_count !== null && $family_count > $FAMILY_SHOOT_FREE_PAX_LIMIT) {
        $extra_pax = $family_count - $FAMILY_SHOOT_FREE_PAX_LIMIT;
        $extra_person_fee = $extra_pax * $FAMILY_SHOOT_EXTRA_PERSON_RATE;
        $package_price += $extra_person_fee;
    }

    $down_payment = $package_price * 0.30;

    // ================= LOCK THIS DATE + CATEGORY =================
    // Two customers can otherwise both pass the "is it free?" check at the
    // same time and both get inserted (a race condition -> overbooking).
    // A MySQL named lock keyed on (event_date, category) makes booking a
    // given date+category mutually exclusive across concurrent requests —
    // studio and event bookings use SEPARATE locks, so they never block
    // each other.

    $lock_name = "booking_" . $category . "_" . $event_date;

    $lock_stmt = $conn->prepare("SELECT GET_LOCK(?, 10) AS got_lock");
    $lock_stmt->bind_param("s", $lock_name);
    $lock_stmt->execute();
    $got_lock = $lock_stmt->get_result()->fetch_assoc()['got_lock'] ?? 0;

    if (!$got_lock) {
        // Someone else is booking this exact date+category right now;
        // couldn't get the lock within the timeout. Ask the user to retry
        // rather than risk an overbooking.
        $_SESSION['booking_error'] =
            "⏳ This date is currently being booked by someone else. Please try again in a moment.";

        header("Location: book.php?service=" . urlencode($service_name));
        exit();
    }

    // From here on we hold the lock for this event_date+category, so we
    // MUST release it (via RELEASE_LOCK) before every exit() below.

    // ================= CHECK EXISTING BOOKINGS (per category) =================

    $check = $conn->prepare("
        SELECT id, event_time
        FROM bookings
        WHERE event_date = ?
        AND category = ?
        AND status != 'Cancelled'
    ");
    $check->bind_param("ss", $event_date, $category);
    $check->execute();
    $existing_rows = $check->get_result()->fetch_all(MYSQLI_ASSOC);

    if ($is_studio) {

        // Studio: the same DATE can be booked by many people — only the
        // same TIME SLOT is blocked.
        $taken_slots = array_unique(array_column($existing_rows, 'event_time'));

        if (in_array($event_time, $taken_slots, true)) {
            $_SESSION['booking_error'] =
                "❌ That time slot is already booked on this date. Please choose another slot.";
            $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }

        // Safety net: every slot on this date is already taken.
        if (count($taken_slots) >= count($studio_slots)) {
            $_SESSION['booking_error'] =
                "❌ All studio time slots for this date are already booked. Please choose another date.";
            $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }

    } else {

        // Events: only ONE booking per day (no slot system).
        if (count($existing_rows) >= 1) {
            $_SESSION['booking_error'] =
                "❌ This date is already booked for an event. Only one event booking is allowed per day, please choose another date.";
            $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");
            header("Location: book.php?service=" . urlencode($service_name));
            exit();
        }
    }

    // ================= INSERT BOOKING =================
    // Wrapped in try/catch: on PHP 8.1+ mysqli throws exceptions instead of
    // returning false, and without this the lock above would stay held and
    // the visitor would see a raw fatal error.

    try {

        $stmt = $conn->prepare("
            INSERT INTO bookings
            (
                user_id, service_name, category, package_price, down_payment,
                event_date, event_time, location, phone_number, notes,
                shoot_type, celebrant_name, celebrant_nickname, family_count,
                celebrant_birthday, theme,
                client_address, coordination_name, event_type, church, reception, prenup_info,
                status, payment_status
            )
            VALUES
            (
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                ?, ?,
                ?, ?, ?, ?, ?, ?,
                'Pending', 'Unpaid'
            )
        ");

        $stmt->bind_param(
            "issddssssssssissssssss",
            $user_id, $service_name, $category, $package_price, $down_payment,
            $event_date, $event_time, $location, $phone, $notes,
            $shoot_type, $celebrant_name, $celebrant_nickname, $family_count,
            $celebrant_birthday, $theme,
            $client_address, $coordination_name, $event_type, $church, $reception, $prenup_info
        );

        if ($stmt->execute()) {

            $success_msg = "🎉 Booking request submitted successfully!

            Please wait for the administrator to approve your booking.
            Once approved, you can pay your required down payment.
            Please remember that the down payment is non-refundable.";

            if ($extra_person_fee > 0) {
                $success_msg .= "

                Note: an extra-person fee of ₱" . number_format($extra_person_fee, 2)
                    . " was added for " . ($family_count - $FAMILY_SHOOT_FREE_PAX_LIMIT)
                    . " pax beyond the included 5, bringing your package total to ₱"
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

    // Release the date+category lock now that the insert (or failed
    // attempt) is done.
    $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");

    header("Location: book.php?service=" . urlencode($service_name));

    exit();

}