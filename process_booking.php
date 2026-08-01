<?php
session_start();
include("db.php");

// ================= CHECK LOGIN =================

if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user']['id'];

// ================= SERVICE PRICES =================

$prices = [

    // Wedding photo & video packages
    "Silver Package"   => 29999,
    "Gold Package"     => 32999,
    "Platinum Package" => 38999,

    // Prenup / portrait packages
    "Diamond Package"  => 19999,
    "Pearl Package"    => 14499,
    "Amethyst Package" => 7999,

    // Other services
    "Debut" => 8000,

    "Graduation" => 3000,

    "Pre-Birthday" => 3500,

];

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

    $service_name = trim($_POST['service_name']);
    $event_date   = $_POST['event_date'];
    $event_time   = $_POST['event_time'];
    $location     = trim($_POST['location']);
    $notes        = trim($_POST['notes']);
    $phone        = trim($_POST['phone'] ?? '');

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

    $package_price = $prices[$service_name] ?? 0;

    $down_payment = $package_price * 0.30;

    // ================= LOCK THIS DATE =================
    // Two customers can otherwise both pass the "is it free?" check at the
    // same time and both get inserted (a race condition -> double booking).
    // A MySQL named lock keyed on the event_date makes booking a given date
    // mutually exclusive across all concurrent requests, so only one
    // request at a time can check-and-insert for that date.

    $lock_name = "booking_date_" . $event_date;

    $lock_stmt = $conn->prepare("SELECT GET_LOCK(?, 10) AS got_lock");
    $lock_stmt->bind_param("s", $lock_name);
    $lock_stmt->execute();
    $got_lock = $lock_stmt->get_result()->fetch_assoc()['got_lock'] ?? 0;

    if (!$got_lock) {
        // Someone else is booking this exact date right now; couldn't get
        // the lock within the timeout. Ask the user to retry rather than
        // risk a double booking.
        $_SESSION['booking_error'] =
            "⏳ This date is currently being booked by someone else. Please try again in a moment.";

        header("Location: book.php?service=" . urlencode($service_name));
        exit();
    }

    // From here on we hold the lock for this event_date, so we MUST release
    // it (via RELEASE_LOCK) before every exit() below.

    // ================= CHECK EXISTING BOOKING =================

    $check = $conn->prepare("
        SELECT id
        FROM bookings
        WHERE event_date = ?
        AND status != 'Cancelled'
    ");

    $check->bind_param("s", $event_date);

    $check->execute();

    $check->store_result();

    if ($check->num_rows > 0) {

        $_SESSION['booking_error'] =
        "❌ The selected date is already booked. Please choose another date.";

        $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");

        header("Location: book.php?service=" . urlencode($service_name));
        exit();

    }

    // ================= INSERT BOOKING =================

    $stmt = $conn->prepare("

        INSERT INTO bookings
        (

            user_id,

            service_name,

            package_price,

            down_payment,

            event_date,

            event_time,

            location,

            phone_number,

            notes,

            status,

            payment_status

        )

        VALUES

        (

            ?,

            ?,

            ?,

            ?,

            ?,

            ?,

            ?,

            ?,

            ?,

            'Pending',

            'Unpaid'

        )

    ");

    $stmt->bind_param(

        "isddsssss",

        $user_id,

        $service_name,

        $package_price,

        $down_payment,

        $event_date,

        $event_time,

        $location,

        $phone,

        $notes

    );

    if ($stmt->execute()) {

        $_SESSION['booking_success'] =

        "🎉 Booking request submitted successfully!

        Please wait for the administrator to approve your booking.

        Once approved, you can pay your required down payment.";

    } else {

        $_SESSION['booking_error'] =

        "Booking failed: " . $stmt->error;

    }

    // Release the date lock now that the insert (or failed attempt) is done.
    $conn->query("SELECT RELEASE_LOCK('" . $conn->real_escape_string($lock_name) . "')");

    header("Location: book.php?service=" . urlencode($service_name));

    exit();

}
?>