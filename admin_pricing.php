<?php
/**
 * admin_pricing.php — quick price editor (the "Pricing" link in the admin
 * sidebar).
 *
 * One price box per service plus the extra-person fee, saved all at once.
 * Adding services, editing inclusions, promos, sections and visibility live
 * on admin_services.php ("Services").
 */
require __DIR__ . '/admin_services_layout.php';

/* ── Save ─────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    svc_check_csrf('admin_pricing.php');

    $services  = get_all_services($conn);
    $byId      = [];
    foreach ($services as $svc) {
        $byId[$svc['id']] = $svc;
    }
    $submitted = $_POST['price'] ?? [];
    $errors    = [];
    $toSave    = [];

    foreach ((array) $submitted as $id => $raw) {
        $id = (int) $id;
        if (!isset($byId[$id])) {
            continue;   // deleted meanwhile — ignore
        }
        $price = svc_parse_amount($raw);
        if ($price === null) {
            $errors[] = $byId[$id]['display_name'];
            continue;
        }
        $toSave[$id] = $price;
    }

    $rate = svc_parse_amount($_POST['extra_person_rate'] ?? '');
    if ($rate === null) {
        $errors[] = 'Extra person fee';
    }

    if ($errors) {
        svc_flash('error', 'Nothing was saved. Enter a valid amount (0 – ₱1,000,000) for: ' . implode(', ', $errors) . '.');
    } else {
        try {
            $conn->begin_transaction();
            $stmt = $conn->prepare("UPDATE service_packages SET price = ? WHERE id = ?");
            foreach ($toSave as $id => $price) {
                $stmt->bind_param('di', $price, $id);
                $stmt->execute();
            }
            save_extra_person_rate($conn, $rate);
            $conn->commit();
            svc_flash('success', 'Prices saved. New bookings will use the updated prices.');
        } catch (Throwable $e) {
            $conn->rollback();
            error_log('admin_pricing save failed: ' . $e->getMessage());
            svc_flash('error', 'Could not save prices. Please try again.');
        }
    }

    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    header("Location: admin_pricing.php");
    exit();
}

/* ── Current values ───────────────────────────────────────────────────── */
$sections  = get_service_sections($conn);
$services  = get_all_services($conn);
$extraRate = get_extra_person_rate($conn);

$bySection = [];
foreach ($services as $svc) {
    $bySection[$svc['section_id']][] = $svc;
}

$csrf = svc_e($_SESSION['admin_csrf']);

svc_admin_page_start('Pricing', 'Manage', 'pricing');
?>

<p class="sv-intro">
    Change a price and click <strong>Save Prices</strong>. The Services page, the booking form and new bookings
    use the new amounts right away. Bookings that already exist keep the price they were booked at. The 30% down
    payment is calculated automatically; once a booking is approved, the client can choose to pay that or the full amount instead. To add a
    service, change what’s included or run a promo, go to
    <a href="admin_services.php">Services</a>.
</p>

<form method="post" action="admin_pricing.php" novalidate>
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

    <section class="sv-card sv-card--feature">
        <div class="sv-rate-row" style="grid-template-columns: 1fr 190px;">
            <label for="extra_person_rate">
                <h2><i class="fas fa-user-plus" aria-hidden="true"></i> Extra Person Fee (₱)</h2>
                <div class="sv-sub">Per person beyond <?= (int) PRICING_FREE_PAX_LIMIT ?> pax, for studio sessions (not studio rentals) · Default <?= pricing_peso(PRICING_DEFAULT_EXTRA_PERSON_RATE) ?></div>
            </label>
            <div class="sv-money">
                <input type="number" id="extra_person_rate" name="extra_person_rate" min="0" max="<?= PRICING_MAX_AMOUNT ?>" step="0.01" required
                       value="<?= svc_e(svc_input_amount($extraRate)) ?>">
            </div>
        </div>
    </section>

    <?php foreach ($sections as $sec):
        $items = $bySection[$sec['id']] ?? [];
        if (!$items) continue;
    ?>
    <section class="sv-card">
        <h2 style="margin-bottom:8px;">
            <?= svc_e($sec['title']) ?>
            <span class="sv-chip"><?= $sec['category'] === 'event' ? 'Events' : 'Studio' ?></span>
            <?php if (!$sec['is_active']): ?><span class="sv-chip off">Hidden section</span><?php endif; ?>
        </h2>
        <?php foreach ($items as $svc): $fid = 'price-' . $svc['id']; ?>
        <div class="sv-rate-row sv-price-row" style="grid-template-columns: 1fr 190px;">
            <label for="<?= $fid ?>">
                <span class="sv-name" style="font-weight:600;font-size:.9rem;"><?= svc_e($svc['display_name']) ?></span>
                <?php if (!$svc['is_active']): ?><span class="sv-chip off">Hidden</span><?php endif; ?>
                <?php if ($svc['promo_active']): ?>
                    <span class="sv-chip ok">Promo <?= pricing_peso($svc['promo_price']) ?> running</span>
                <?php endif; ?>
                <?php if ($svc['display_name'] !== $svc['name']): ?>
                    <div class="sv-sub"><?= svc_e($svc['name']) ?></div>
                <?php endif; ?>
            </label>
            <div class="sv-money">
                <input type="number" id="<?= $fid ?>" name="price[<?= $svc['id'] ?>]" min="0" max="<?= PRICING_MAX_AMOUNT ?>" step="0.01" required
                       aria-label="Price of <?= svc_e($svc['display_name']) ?> in pesos"
                       value="<?= svc_e(svc_input_amount($svc['regular_price'])) ?>">
            </div>
        </div>
        <?php endforeach; ?>
    </section>
    <?php endforeach; ?>

    <div class="sv-form-actions">
        <button type="submit" class="btn"><i class="fas fa-floppy-disk" aria-hidden="true"></i> Save Prices</button>
    </div>
</form>

<?php svc_admin_page_end(); ?>
