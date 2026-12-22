<?php
require_once __DIR__ . '/session_boot.php';
include "db.php";
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/downpayment_helpers.php';

if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit();
}

$booking_id = (int) ($_GET['booking_id'] ?? 0);

if ($booking_id <= 0) {
    header("Location: booking_status.php");
    exit();
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Cancel any Approved booking whose 7-day down-payment window has lapsed
expire_overdue_downpayments($conn);

$dpSecondsSql = downpayment_seconds_left_sql();
// Fetch the booking — must belong to this user and be Approved + Unpaid
$stmt = $conn->prepare("
    SELECT id, service_name, package_price, down_payment, payment_plan, payment_status, status, approved_at, {$dpSecondsSql}
    FROM   bookings
    WHERE  id = ? AND user_id = ?
");
$stmt->bind_param("ii", $booking_id, $_SESSION['user']['id']);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();

if (!$booking) {
    header("Location: booking_status.php");
    exit();
}

// Deadline passed -> tell the customer why, instead of a silent redirect
if (downpayment_was_expired($booking)) {
    $_SESSION['msg'] = ['type' => 'error', 'text' => "Booking #{$booking_id} was cancelled because the down payment was not received within " . DOWNPAYMENT_DEADLINE_DAYS . " days of approval. You're welcome to make a new booking."];
    header("Location: booking_status.php");
    exit();
}

// Guard: only show payment page if booking is Approved and still Unpaid
if ($booking['status'] !== 'Approved' || strtolower($booking['payment_status']) !== 'unpaid') {
    header("Location: booking_status.php");
    exit();
}

$service       = htmlspecialchars($booking['service_name'], ENT_QUOTES, 'UTF-8');
$package_price = (float) $booking['package_price'];
$current_plan  = ($booking['payment_plan'] ?? 'down_payment') === 'full' ? 'full' : 'down_payment';

// ── Payment plan is chosen here, at payment time ────────────────────────
// A ?plan=down_payment / ?plan=full link from booking_status.php lets the
// client pick (or change their mind) before they've paid anything yet.
// Nothing has been charged, so it's safe to persist the choice on a GET.
$requested_plan = $_GET['plan'] ?? null;
if (($requested_plan === 'full' || $requested_plan === 'down_payment') && $requested_plan !== $current_plan) {
    $new_down_payment = ($requested_plan === 'full') ? $package_price : $package_price * 0.30;
    $update = $conn->prepare("
        UPDATE bookings
        SET payment_plan = ?, down_payment = ?
        WHERE id = ? AND user_id = ? AND status = 'Approved' AND payment_status = 'Unpaid'
    ");
    $update->bind_param("sdii", $requested_plan, $new_down_payment, $booking_id, $_SESSION['user']['id']);
    $update->execute();
    $current_plan = $requested_plan;
}

$is_full_payment = ($current_plan === 'full');
$down_payment     = ($is_full_payment) ? $package_price : $package_price * 0.30;

// Fallback: compute 30 % if down_payment was never saved
if ($down_payment <= 0 && $package_price > 0) {
    $down_payment = $package_price * 0.30;
}

$balance = $package_price - $down_payment;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $is_full_payment ? 'Pay in Full' : 'Pay Down Payment' ?> — Rewind Studio</title>
    <link rel="stylesheet" href="paymentv1.css?v=<?= @filemtime(__DIR__ . '/paymentv1.css') ?>">
    <link rel="stylesheet"
          href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        /* ── extras on top of payment.css ── */
        body { font-family: 'Inter', sans-serif; }

        .payment-container {
            width: 460px;
            margin: 60px auto;
            padding: 32px;
            background: rgba(255, 255, 255, 0.35);
            backdrop-filter: blur(22px);
            -webkit-backdrop-filter: blur(22px);
            border: 1px solid #000000;
            border-radius: 18px;
        }

        h2 { margin: 0 0 6px; font-size: 1.4rem; }
        .sub { opacity: .65; font-size: .9rem; margin-bottom: 24px; }

        /* Non-refundable notice + acknowledgment */
        .refund-notice {
            display: flex; gap: 10px; align-items: flex-start;
            padding: 12px 14px; margin-bottom: 20px;
            background: #fff8e1; border: 1px solid #000; border-radius: 10px;
            font-size: .85rem; line-height: 1.4;
        }
        .refund-notice i { margin-top: 3px; }
        .refund-agree {
            display: flex; gap: 8px; align-items: flex-start;
            margin-bottom: 16px; font-size: .88rem; cursor: pointer;
        }
        .refund-agree input { margin-top: 3px; }

        /* Pricing table */
       

        /* Payment method QR boxes */
        .pay-methods-label {
            font-size: .9rem;
            opacity: .85;
            margin-bottom: 10px;
        }
        .qr-methods {
            display: flex;
            gap: 14px;
            margin-bottom: 22px;
        }
        .qr-box {
            flex: 1;
            background: #ffffff;
            border: 1px solid #000000;
            border-radius: 12px;
            padding: 14px;
            text-align: center;
        }
        .qr-box {
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .qr-box img {
            display: block;
            width: 100%;
            max-width: 180px;
            aspect-ratio: 1 / 1;
            object-fit: contain;
            border-radius: 8px;
            margin: 0 auto 10px;
        }
        .qr-box .qr-bank-name {
            font-size: .9rem;
            font-weight: 700;
            color: #000000;
            margin-bottom: 2px;
        }
        .qr-box .qr-account-name {
            font-size: .78rem;
            opacity: .75;
            margin-bottom: 2px;
        }
        .qr-box .qr-account-number {
            font-size: .8rem;
            font-weight: 600;
            color: #000000;
            letter-spacing: .5px;
        }
        .qr-note {
            font-size: .75rem;
            opacity: .6;
            text-align: center;
            margin: -12px 0 22px;
        }

        /* Amount pill */
        .amount-pill {
            display: block;
            width: fit-content;
            margin: 0 auto 22px;
            background: #ffffff;
            border: 1px solid #000000;
            border-radius: 30px;
            padding: 6px 16px;
            font-size: .85rem;
            font-weight: 600;
            color: #000000;
            text-align: center;
        }

        @media (max-width: 500px) {
            .qr-methods { flex-direction: column; }
        }

        /* Upload area */
        .upload-label {
            display: block;
            margin-bottom: 6px;
            font-size: .9rem;
            opacity: .85;
        }
        .upload-box {
            border: 2px dashed #000000;
            border-radius: 12px;
            padding: 22px;
            text-align: center;
            cursor: pointer;
            transition: border-color .2s;
            margin-bottom: 18px;
            position: relative;
        }
        .upload-box:hover  { border-color: #000000; }
        .upload-box input  { position: absolute; inset: 0; opacity: 0; cursor: pointer; width: 100%; }
        .upload-box i      { font-size: 2rem; opacity: .5; margin-bottom: 8px; display: block; }
        .upload-box span   { font-size: .85rem; opacity: .6; }
        #preview-wrap      { margin-bottom: 18px; display: none; }
        #preview-wrap img  { width: 100%; border-radius: 10px; border: 1px solid #000000; }

        /* Ref input */
        .field-label { display: block; margin-bottom: 6px; font-size: .9rem; opacity: .85; }
        input[type=text] {
            width: 100%; padding: 12px 14px; border-radius: 10px;
            background: #ffffff; border: 1px solid #000000;
            color: #000000; font-size: .95rem; margin-bottom: 18px;
            outline: none; transition: border-color .2s;
        }
        input[type=text]:focus { border-color: #000000; }

        /* Submit */
        .btn-submit {
            width: 100%; padding: 14px; background: #ffffff;
            border: none; border-radius: 12px; color: #000000; font-size: 1rem;
            font-weight: 700; cursor: pointer; transition: opacity .2s;
        }
        .btn-submit:hover { opacity: .88; }

        .btn-back {
            display: inline-flex;
            align-items: center;
            padding: 9px 18px;
            background: #ffffff;
            border: 1px solid #000000;
            border-radius: 30px;
            color: #000000;
            text-decoration: none;
            font-size: .85rem;
            font-weight: 600;
            margin-bottom: 18px;
            transition: opacity .2s;
        }
        .btn-back:hover { opacity: .7; }

        @media (max-width: 500px) { .payment-container { width: 94%; margin: 30px auto; } }
    </style>
</head>
<body>

<div class="payment-container">

    <a href="booking_status.php" class="btn-back">
        <i class="fas fa-arrow-left" style="margin-right:6px;"></i>Back to Booking Status
    </a>

    <h2><i class="fas fa-credit-card" style="color: #000000;margin-right:8px;"></i><?= $is_full_payment ? 'Full Payment' : 'Down Payment' ?></h2>
    <p class="sub">Booking #<?= $booking_id ?> — <?= $service ?></p>

    <!-- Payment deadline -->
    <div class="refund-notice" role="note">
        <i class="fas fa-clock" aria-hidden="true"></i>
        <div>
            <strong>Pay within <?= (int) DOWNPAYMENT_DEADLINE_DAYS ?> days of approval.</strong>
            Deadline: <strong><?= htmlspecialchars(downpayment_deadline_label($booking['approved_at'] ?? null), ENT_QUOTES, 'UTF-8') ?></strong>
            (<?= htmlspecialchars(downpayment_time_left_label($booking['dp_seconds_left'] ?? null), ENT_QUOTES, 'UTF-8') ?>).
            Unpaid bookings are cancelled automatically and the date is released.
        </div>
    </div>

    <!-- Non-refundable notice -->
    <div class="refund-notice" role="note">
        <i class="fas fa-triangle-exclamation" aria-hidden="true"></i>
        <div>
            <strong>Please note:</strong> your payment is <strong>non-refundable</strong>.
            Make sure your date and package are final before paying.
        </div>
    </div>

    <!-- Pricing breakdown -->
    <table class="price-table">
        <tr>
            <td>Package Price</td>
            <td>₱<?= number_format($package_price, 2) ?></td>
        </tr>
        <?php if ($is_full_payment): ?>
        <tr class="divider highlight">
            <td>Full Payment Required</td>
            <td>₱<?= number_format($down_payment, 2) ?></td>
        </tr>
        <?php else: ?>
        <tr class="divider highlight">
            <td>Down Payment Required (30%)</td>
            <td>₱<?= number_format($down_payment, 2) ?></td>
        </tr>
        <tr class="balance">
            <td>Remaining Balance (pay before your event date)</td>
            <td>₱<?= number_format($balance, 2) ?></td>
        </tr>
        <?php endif; ?>
    </table>

    <p style="text-align:center;font-size:.85rem;margin:-6px 0 18px;">
        <?php if ($is_full_payment): ?>
            Prefer the 30% down payment instead?
            <a href="payment.php?booking_id=<?= $booking_id ?>&plan=down_payment">Switch to down payment</a>
        <?php else: ?>
            Prefer to settle everything now?
            <a href="payment.php?booking_id=<?= $booking_id ?>&plan=full">Switch to pay in full</a>
        <?php endif; ?>
    </p>

    <!-- Bank transfer QR codes -->
    <p class="pay-methods-label">
        <i class="fas fa-qrcode" style="margin-right:5px;"></i>Scan to pay via
    </p>
    <div class="qr-methods">
        <div class="qr-box">
            <img src="qr_maribank_square.jpg" alt="MariBank QR code">
            <div class="qr-bank-name">MariBank</div>
            <div class="qr-account-name">Lovely Cres Polbos</div>
            <div class="qr-account-number">****0332</div>
        </div>
        <div class="qr-box">
            <img src="qr_gotyme_square.jpg" alt="GoTyme Bank QR code">
            <div class="qr-bank-name">GoTyme Bank</div>
            <div class="qr-account-name">Lovely Cres Polbos</div>
            <div class="qr-account-number">••••••••1787</div>
        </div>
    </div>
    <p class="qr-note">Your bank or e-wallet may charge transfer fees.</p>

    <div class="amount-pill">Exact amount: ₱<?= number_format($down_payment, 2) ?></div>

    <!-- Upload form -->
    <form action="submit_payment.php" method="POST" enctype="multipart/form-data"
          onsubmit="return validateForm()">
        <input type="hidden" name="booking_id"   value="<?= $booking_id ?>">
        <input type="hidden" name="amount"        value="<?= $down_payment ?>">
        <input type="hidden" name="service"       value="<?= $service ?>">
        <input type="hidden" name="csrf_token"    value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">

        <!-- Receipt upload -->
        <label class="upload-label">
            <i class="fas fa-image" style="margin-right:5px;"></i>Payment Receipt Screenshot
        </label>
        <div class="upload-box" id="uploadBox">
            <input type="file" name="receipt_image" id="receiptInput"
                   accept="image/jpeg,image/png,image/webp,image/gif"
                   onchange="previewImage(this)" required>
            <i class="fas fa-cloud-upload-alt"></i>
            <span id="uploadText">Click or drag your receipt here<br>(JPG, PNG, WEBP)</span>
        </div>

        <!-- Image preview -->
        <div id="preview-wrap">
            <img id="previewImg" src="" alt="Receipt preview">
        </div>

        <!-- Reference number -->
        <label class="field-label" for="refInput">
            <i class="fas fa-hashtag" style="margin-right:4px;"></i>Reference Number
        </label>
        <input type="text" id="refInput" name="reference_number"
               placeholder="e.g. 1234567890" maxlength="20" required>

        <!-- Non-refundable acknowledgment -->
        <label class="refund-agree" for="agreeNonRefundable">
            <input type="checkbox" id="agreeNonRefundable" name="agree_nonrefundable" value="1" required>
            <span>I understand that my ₱<?= number_format($down_payment, 2) ?> <?= $is_full_payment ? 'full payment' : 'down payment' ?> is non-refundable.</span>
        </label>

        <button type="submit" class="btn-submit">
            <i class="fas fa-paper-plane" style="margin-right:6px;"></i><?= $is_full_payment ? 'Submit Full Payment' : 'Submit Down Payment' ?>
        </button>
    </form>

</div>

<script>
function previewImage(input) {
    const wrap = document.getElementById('preview-wrap');
    const img  = document.getElementById('previewImg');
    const text = document.getElementById('uploadText');

    if (input.files && input.files[0]) {
        // Show the filename immediately so the box feels instantly
        // responsive instead of looking frozen while the preview renders.
        text.textContent = input.files[0].name;

        const reader = new FileReader();
        reader.onload = e => {
            img.src = e.target.result;
            wrap.style.display = 'block';
        };
        reader.readAsDataURL(input.files[0]);
    }
}

function validateForm() {
    if (!document.getElementById('agreeNonRefundable').checked) {
        alert('Please acknowledge that your payment is non-refundable.');
        return false;
    }
    const ref = document.getElementById('refInput').value.trim();
    // Bank/e-wallet reference numbers vary in length and can include letters,
    // so this is a looser check than the old GCash-only 10–13 digit rule.
    if (!/^[A-Za-z0-9]{6,20}$/.test(ref)) {
        alert('Please enter a valid reference number (6–20 letters/digits).');
        return false;
    }
    return true;
}
</script>

</body>
</html>