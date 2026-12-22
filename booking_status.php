<?php
require_once __DIR__ . '/session_boot.php';
include("db.php");
require_once __DIR__ . '/customer_session.php';
require_once __DIR__ . '/balance_helpers.php';
require_once __DIR__ . '/downpayment_helpers.php';

if (!isset($_SESSION['user'])) {
    header("Location: login.php");
    exit();
}

$user_id = $_SESSION['user']['id'];

// CSRF token (used by the Cancel Booking form)
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// Cancel any Approved booking whose 7-day down-payment window has lapsed
expire_overdue_downpayments($conn);

$dpSecondsSql = downpayment_seconds_left_sql('b');
$stmt = $conn->prepare("
    SELECT
        b.*,
        {$dpSecondsSql},
        r.rating,
        r.feedback
    FROM bookings b
    LEFT JOIN reviews r ON b.id = r.booking_id
    WHERE b.user_id = ?
    ORDER BY b.created_at DESC
");
$stmt->bind_param("i", $user_id);
$stmt->execute();
$result = $stmt->get_result();

$current = basename($_SERVER['PHP_SELF']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <link rel="stylesheet" href="theme.css?v=<?= @filemtime(__DIR__ . '/theme.css') ?>">
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Booking Status — Rewind Studio</title>
    <link rel="stylesheet" href="booking_status_v11.css?v=<?= @filemtime(__DIR__ . '/booking_status_v11.css') ?>">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <style>
        .btn-pay {
            display: block;
            text-align: center;
            text-decoration: none;
            background: #ffffff;
            color: #000000;
            font-weight: 700;
            padding: 12px;
            border-radius: 10px;
            margin-bottom: 10px;
            font-size: .95rem;
            transition: opacity .2s;
        }
        .btn-pay:hover { opacity: .85; }

        /* ── Payment-plan picker (down payment vs. pay in full) ──────── */
        /* One wrapper = one auto-placed grid cell, so it can't collide
           with the explicit grid-row slots used elsewhere on this card
           (rating-box: row 3, msg-form: row 4). */
        .plan-choice {
            grid-column: 1 / -1;
        }
        .plan-choice-label {
            font-size: .76rem;
            font-weight: 700;
            letter-spacing: .06em;
            text-transform: uppercase;
            color: rgba(0,0,0,.5);
            margin-bottom: 8px;
        }
        .plan-choice-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 12px;
            margin-bottom: 10px;
        }
        .plan-choice-card {
            position: relative;
            display: flex;
            flex-direction: column;
            gap: 8px;
            padding: 18px;
            text-align: left;
            text-decoration: none;
            background: #ffffff;
            color: #000000;
            border: 1px solid #000000;
            border-radius: 10px;
            transition: transform .2s ease, box-shadow .2s ease, background .2s ease, color .2s ease;
        }
        .plan-choice-card:hover {
            transform: translateY(-3px);
            box-shadow: 0 10px 22px rgba(0,0,0,.14);
        }
        .plan-choice-icon {
            width: 32px;
            height: 32px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #000000;
            color: #ffffff;
            font-size: .82rem;
        }
        .plan-choice-title {
            font-weight: 700;
            font-size: .88rem;
        }
        .plan-choice-price {
            font-weight: 800;
            font-size: 1.2rem;
        }
        .plan-choice-desc {
            font-size: .76rem;
            line-height: 1.4;
            opacity: .65;
        }
        .plan-choice-tag {
            position: absolute;
            top: 14px;
            right: 14px;
            font-size: 9px;
            font-weight: 700;
            letter-spacing: .05em;
            text-transform: uppercase;
            padding: 3px 9px;
            border-radius: 30px;
            background: #f2f2f2;
            border: 1px solid #000000;
        }
        .plan-choice-card--highlight {
            background: #000000;
            color: #ffffff;
        }
        .plan-choice-card--highlight .plan-choice-icon {
            background: #ffffff;
            color: #000000;
        }
        .plan-choice-card--highlight .plan-choice-desc {
            opacity: .72;
        }
        .plan-choice-card--highlight .plan-choice-tag {
            background: rgba(255,255,255,.15);
            border-color: rgba(255,255,255,.4);
            color: #ffffff;
        }
        .plan-choice-hint {
            text-align: center;
            font-size: .78rem;
            opacity: .6;
            margin-bottom: 14px;
        }
        @media (max-width: 480px) {
            .plan-choice-grid {
                grid-template-columns: 1fr;
            }
        }

        .payment-pending-notice {
            text-align: center;
            padding: 11px;
            background: #ffffff;
            border: 1px solid #000000;
            border-radius: 10px;
            color: #000000;
            font-size: .88rem;
            margin-bottom: 10px;
        }

        /* ── Payment deadline reminder ─────────────────────────────────── */
        .deadline-card {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 14px 18px;
            border-radius: 10px;
            background: #fff8e1;
            border: 1px solid #000000;
            text-align: left;
        }
        .deadline-icon {
            width: 34px;
            height: 34px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: #000000;
            color: #ffffff;
            font-size: .85rem;
            flex-shrink: 0;
        }
        .deadline-body {
            display: flex;
            flex-direction: column;
            gap: 2px;
        }
        .deadline-main {
            font-size: .88rem;
            font-weight: 600;
        }
        .deadline-tag {
            display: inline-block;
            margin-left: 8px;
            font-size: 10px;
            font-weight: 700;
            letter-spacing: .04em;
            text-transform: uppercase;
            padding: 3px 9px;
            border-radius: 30px;
            background: #000000;
            color: #ffffff;
            vertical-align: middle;
        }
        .deadline-sub {
            font-size: .76rem;
            opacity: .65;
        }
        @media (max-width: 480px) {
            .deadline-card { flex-direction: column; align-items: flex-start; }
        }

        .payment-paid-notice {
            text-align: center;
            padding: 11px;
            background: #ffffff;
            border: 1px solid #000000;
            border-radius: 10px;
            color: #000000;
            font-size: .88rem;
            margin-bottom: 10px;
        }

        .alert {
            display: flex;
            align-items: flex-start;
            gap: 10px;
            padding: 13px 16px;
            border-radius: 10px;
            font-size: .88rem;
            font-weight: 500;
            margin-bottom: 20px;
            line-height: 1.5;
            max-width: 920px;
        }
        .alert i { margin-top: 2px; flex-shrink: 0; }
        .alert-error   { background: #ffffff; border: 1px solid #000000; color: #000000; }
        .alert-success { background: #ffffff; border: 1px solid #000000; color: #000000; }

        .cancel-form {
            text-align: center;
            margin-top: 2px;
        }
        button.btn-cancel {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            background: none !important;
            border: none !important;
            color: rgba(0,0,0,.7) !important;
            font-weight: 600;
            padding: 6px 4px;
            font-size: .82rem;
            cursor: pointer;
            transition: color .2s ease;
        }
        button.btn-cancel:hover {
            color: #000000 !important;
            text-decoration: underline;
        }

        .cancelled-notice {
            text-align: center;
            padding: 11px;
            background: #ffffff;
            border: 1px solid #000000;
            border-radius: 10px;
            color: #000000;
            font-size: .88rem;
            margin-bottom: 10px;
        }
    </style>
</head>
<body>

<div class="admin-layout">

<?php include 'customer_sidebar.php'; ?>

<main class="main">

    <div class="topbar">
        <div class="topbar-left">
            <button class="sidebar-toggle" id="sidebarToggle"
                    aria-label="Toggle navigation" aria-expanded="false">
                <i class="fas fa-bars" aria-hidden="true"></i>
            </button>
            <div>
                <p class="topbar-eyebrow">Track your bookings</p>
                <h1 class="topbar-title">Booking Status</h1>
            </div>
        </div>
        <div class="admin-chip">
            <div class="admin-avatar" aria-hidden="true">
                <?= strtoupper(substr($_SESSION['user']['full_name'], 0, 1)) ?>
            </div>
            <span><?php echo htmlspecialchars($_SESSION['user']['full_name']); ?></span>
        </div>
    </div>

<!-- ── Content ── -->
<section class="hero">
<div class="booking-container">

    <h1>Your Bookings</h1>

    <?php if (isset($_SESSION['msg'])): ?>
        <?php $msg = $_SESSION['msg']; unset($_SESSION['msg']); ?>
        <div class="alert alert-<?= htmlspecialchars($msg['type'], ENT_QUOTES, 'UTF-8') ?>"
             role="alert" aria-live="polite">
            <i class="fas <?= $msg['type'] === 'success' ? 'fa-circle-check' : 'fa-triangle-exclamation' ?>"
               aria-hidden="true"></i>
            <?= htmlspecialchars($msg['text'], ENT_QUOTES, 'UTF-8') ?>
        </div>
    <?php endif; ?>

    <?php if ($result->num_rows === 0): ?>
        <p class="empty">You have no bookings yet.</p>

    <?php else: ?>
        <?php while ($row = $result->fetch_assoc()):
            $status       = strtolower(trim($row['status']         ?? 'unknown'));
            $payment      = strtolower(trim($row['payment_status'] ?? 'unknown'));
            $statusClass  = 'booking-'  . str_replace(' ', '-', $status);
            $paymentClass = 'payment-'  . str_replace(' ', '-', $payment);

            $dateFormatted = !empty($row['created_at'])
                ? date('F j, Y \a\t g:i A', strtotime($row['created_at']))
                : '—';
        ?>

        <div class="booking-card">

            <div class="booking-card-header">
                <!-- Details -->
                <div class="booking-info">
                    <p><strong>Booking ID:</strong> #<?= (int)$row['id']; ?></p>
                    <p><strong>Service:</strong> <?= htmlspecialchars($row['service_name']); ?></p>
                    <p><strong>Date:</strong> <?= $dateFormatted; ?></p>
                    <?php if (!empty($row['event_date'])): ?>
                        <p><strong>Event Date:</strong> <?= htmlspecialchars(date('F j, Y', strtotime($row['event_date']))); ?></p>
                    <?php endif; ?>
                    <?php if (!empty($row['phone_number'])): ?>
                        <p><strong>Contact Number:</strong> <?= htmlspecialchars($row['phone_number']); ?></p>
                    <?php endif; ?>
                </div>

                <!-- Badges -->
                <div class="status-wrapper">
                    <span class="badge <?= $statusClass; ?>">
                        <i class="fas fa-circle-dot" style="font-size:8px;vertical-align:1px;margin-right:5px;"></i>
                        <?= htmlspecialchars($row['status']); ?>
                    </span>
                    <span class="badge <?= $paymentClass; ?>">
                        <i class="fas fa-credit-card" style="font-size:8px;vertical-align:1px;margin-right:5px;"></i>
                        <?= htmlspecialchars($row['payment_status']); ?>
                    </span>
                </div>
            </div>

            <!-- ── DOWN PAYMENT SECTION ────────────────────────────── -->
            <?php if ($status === 'approved' && $payment === 'unpaid'): ?>

                <?php
                    $pkg_price_for_plan = (float) ($row['package_price'] ?? 0);
                    $down_amt_preview   = $pkg_price_for_plan * 0.30;
                ?>
                <div class="plan-choice">
                    <p class="plan-choice-label">Choose how to pay</p>
                    <div class="plan-choice-grid">
                        <a href="payment.php?booking_id=<?= (int)$row['id']; ?>&plan=down_payment" class="plan-choice-card">
                            <span class="plan-choice-icon"><i class="fas fa-wallet" aria-hidden="true"></i></span>
                            <span class="plan-choice-title">30% Down Payment</span>
                            <span class="plan-choice-price">₱<?= number_format($down_amt_preview, 2) ?></span>
                            <span class="plan-choice-desc">Secures your date now. Pay the remaining balance later, before your event.</span>
                        </a>
                        <a href="payment.php?booking_id=<?= (int)$row['id']; ?>&plan=full" class="plan-choice-card plan-choice-card--highlight">
                            <span class="plan-choice-tag">No balance later</span>
                            <span class="plan-choice-icon"><i class="fas fa-circle-check" aria-hidden="true"></i></span>
                            <span class="plan-choice-title">Pay in Full</span>
                            <span class="plan-choice-price">₱<?= number_format($pkg_price_for_plan, 2) ?></span>
                            <span class="plan-choice-desc">Settle everything upfront — nothing more to pay before your event.</span>
                        </a>
                    </div>
                    <p class="plan-choice-hint">Either option is non-refundable once paid — you can switch plans anytime before paying.</p>
                </div>
                <?php if (!empty($row['approved_at'])): ?>
                    <div class="deadline-card">
                        <span class="deadline-icon"><i class="fas fa-clock" aria-hidden="true"></i></span>
                        <div class="deadline-body">
                            <span class="deadline-main">
                                Pay by <strong><?= htmlspecialchars(downpayment_deadline_label($row['approved_at']), ENT_QUOTES, 'UTF-8'); ?></strong>
                                <span class="deadline-tag"><?= htmlspecialchars(downpayment_time_left_label($row['dp_seconds_left'] ?? null), ENT_QUOTES, 'UTF-8'); ?></span>
                            </span>
                            <span class="deadline-sub">Unpaid bookings are cancelled automatically after this date.</span>
                        </div>
                    </div>
                <?php endif; ?>

            <?php elseif ($status === 'approved' && $payment === 'pending verification'): ?>

                <div class="payment-pending-notice">
                    <i class="fas fa-hourglass-half" style="margin-right:6px;"></i>
                    Receipt submitted — waiting for admin to verify your payment
                </div>

            <?php elseif ($payment === 'paid'): ?>

                <div class="payment-paid-notice">
                    <i class="fas fa-circle-check" style="margin-right:6px;"></i>
                    <?= (($row['payment_plan'] ?? 'down_payment') === 'full')
                        ? 'Payment received in full! Your booking is fully confirmed — no balance due.'
                        : 'Down payment verified! Your booking is confirmed.' ?>
                </div>

            <?php endif; ?>
            <!-- ── END DOWN PAYMENT SECTION ───────────────────────── -->

            <!-- ── REMAINING BALANCE SECTION ───────────────────────── -->
            <?php
                $balStatus = strtolower(trim($row['balance_status'] ?? 'unpaid'));
                $balDue    = booking_balance_due($row);
                if ($status === 'confirmed' && $payment === 'paid' && $balDue > 0):
            ?>
                <?php if ($balStatus === 'paid'): ?>

                    <div class="payment-paid-notice">
                        <i class="fas fa-circle-check" style="margin-right:6px;"></i>
                        Remaining balance paid — you're fully paid for this booking.
                    </div>

                <?php elseif ($balStatus === 'pending verification'): ?>

                    <div class="payment-pending-notice">
                        <i class="fas fa-hourglass-half" style="margin-right:6px;"></i>
                        Balance receipt submitted — waiting for admin to verify
                    </div>

                <?php elseif (balance_payable($row)): ?>

                    <?php if (!empty($row['balance_reject_reason'])): ?>
                        <div class="payment-pending-notice">
                            <i class="fas fa-circle-exclamation" style="margin-right:6px;"></i>
                            Balance receipt rejected: <?= htmlspecialchars($row['balance_reject_reason']); ?>
                        </div>
                    <?php endif; ?>
                    <a href="pay_balance.php?booking_id=<?= (int)$row['id']; ?>" class="btn-pay">
                        <i class="fas fa-wallet" style="margin-right:6px;"></i>
                        Pay Remaining Balance (₱<?= number_format($balDue, 2); ?>)
                    </a>
                    <div class="payment-pending-notice">
                        <i class="fas fa-calendar-check" style="margin-right:6px;"></i>
                        Pay online until <?= htmlspecialchars(balance_deadline_label($row['event_date'])); ?> (before your event date)
                    </div>

                <?php else: ?>

                    <div class="payment-pending-notice">
                        <i class="fas fa-circle-info" style="margin-right:6px;"></i>
                        Online balance payment has closed — please message admin to settle ₱<?= number_format($balDue, 2); ?>.
                    </div>

                <?php endif; ?>
            <?php endif; ?>
            <!-- ── END REMAINING BALANCE SECTION ───────────────────── -->

            <!-- ── CANCEL BOOKING SECTION ──────────────────────────── -->
            <?php if ($status === 'cancelled'): ?>

                <div class="cancelled-notice">
                    <i class="fas fa-ban" style="margin-right:6px;"></i>
                    <?= downpayment_was_expired($row)
                        ? 'This booking was cancelled because the down payment was not received within ' . (int) DOWNPAYMENT_DEADLINE_DAYS . ' days of approval.'
                        : 'This booking has been cancelled.'; ?>
                </div>

            <?php elseif (in_array($row['status'], ['Pending', 'Approved'], true) && $payment !== 'paid'): ?>

                <form action="cancel_booking.php" method="POST" class="cancel-form"
                      onsubmit="return confirm('Cancel booking #<?= (int)$row['id']; ?>? This cannot be undone.');">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8'); ?>">
                    <input type="hidden" name="booking_id" value="<?= (int)$row['id']; ?>">
                    <button type="submit" class="btn-cancel">
                        <i class="fas fa-ban" style="margin-right:6px;"></i>
                        Cancel Booking
                    </button>
                </form>

            <?php endif; ?>
            <!-- ── END CANCEL BOOKING SECTION ─────────────────────── -->

            <!-- Review + Message Admin -->
            <div class="review-row">
                <div class="rating-box">
                    <?php if (!empty($row['rating'])): ?>
                        <p><strong>Your Rating</strong></p>
                        <div class="stars">
                            <?php
                                $rating = (int)$row['rating'];
                                for ($i = 1; $i <= 5; $i++) {
                                    echo $i <= $rating ? '⭐' : '☆';
                                }
                            ?>
                        </div>
                        <?php if (!empty($row['feedback'])): ?>
                            <p><strong>Feedback</strong></p>
                            <p><?= htmlspecialchars($row['feedback']); ?></p>
                        <?php endif; ?>

                    <?php else: ?>
                        <p class="no-rating">No review submitted yet.</p>
                        <?php if ($status === 'completed'): ?>
                            <a href="rate.php?booking_id=<?= (int)$row['id']; ?>" class="btn-rate">
                                <i class="fas fa-star"></i> Write a Review
                            </a>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>

                <form action="user_message.php" method="GET" class="msg-form">
                    <input type="hidden" name="booking_id" value="<?= (int)$row['id']; ?>">
                    <button type="submit" class="btn-message">Message Admin</button>
                </form>
            </div>

        </div>

        <?php endwhile; ?>
    <?php endif; ?>

</div>
</section>

</main><!-- /.main -->
</div><!-- /.admin-layout -->

<script>
const toggle  = document.getElementById('sidebarToggle');
const sidebar = document.getElementById('sidebar');
toggle?.addEventListener('click', () => {
    const open = sidebar.classList.toggle('open');
    toggle.setAttribute('aria-expanded', open);
});
</script>

<script src="realtime-poll.js?v=<?= @filemtime(__DIR__ . '/realtime-poll.js') ?>"></script>
<script>startRealtimePollUser();</script>

</body>
</html>