<?php
/**
 * admin_service_edit.php — add, edit or duplicate one service / promo package.
 *
 *   admin_service_edit.php            → new service
 *   admin_service_edit.php?section=3  → new service in section 3
 *   admin_service_edit.php?id=7       → edit service 7
 *   admin_service_edit.php?copy=7     → new service pre-filled from service 7
 */
require __DIR__ . '/admin_services_layout.php';

pricing_ensure_tables($conn);
$sections  = get_service_sections($conn);
$formTypes = service_form_types();

if (!$sections) {
    svc_flash('error', 'Add a section first — every service belongs to a section.');
    header("Location: admin_section_edit.php");
    exit();
}

function svc_load_row(mysqli $conn, int $id): ?array
{
    $stmt = $conn->prepare("SELECT * FROM service_packages WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    return $stmt->get_result()->fetch_assoc() ?: null;
}

$editId = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$copyId = (int) ($_GET['copy'] ?? 0);
$errors = [];

$blank = [
    'id' => 0, 'section_id' => (int) ($_GET['section'] ?? array_key_first($sections)), 'name' => '', 'display_name' => '',
    'booking_form' => '', 'tier' => '', 'description' => '', 'features' => '', 'addons' => '',
    'note' => '', 'badge' => '', 'price_label' => 'Package Price', 'price' => '',
    'promo_price' => '', 'promo_starts' => '', 'promo_ends' => '', 'show_from' => '', 'show_until' => '',
    'is_active' => 1, 'sort_order' => '',
];

if ($editId) {
    $row = svc_load_row($conn, $editId);
    if (!$row) {
        svc_flash('error', 'That service no longer exists.');
        header("Location: admin_services.php");
        exit();
    }
    $original = $row;
} elseif ($copyId && ($src = svc_load_row($conn, $copyId))) {
    $row = $src;
    $row['id']         = 0;
    $row['name']       = $src['name'] . ' (Promo)';
    $row['sort_order'] = '';
    $original          = null;
} else {
    $row      = $blank;
    $original = null;
}
if (!isset($sections[(int) $row['section_id']])) {
    $row['section_id'] = array_key_first($sections);
}

/* ── Save ─────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    svc_check_csrf('admin_service_edit.php' . ($editId ? "?id=$editId" : ''));

    $str = function (string $key, int $max) use (&$errors) {
        $v = trim((string) ($_POST[$key] ?? ''));
        if (mb_strlen($v) > $max) {
            $v = mb_substr($v, 0, $max);
        }
        return $v;
    };

    $in = [
        'section_id'   => (int) ($_POST['section_id'] ?? 0),
        'name'         => $str('name', 150),
        'display_name' => $str('display_name', 150),
        'booking_form' => (string) ($_POST['booking_form'] ?? ''),
        'tier'         => $str('tier', 150),
        'description'  => $str('description', 2000),
        'features'     => $str('features', 4000),
        'addons'       => $str('addons', 2000),
        'note'         => $str('note', 1000),
        'badge'        => $str('badge', 40),
        'price_label'  => $str('price_label', 40),
        'price'        => $_POST['price'] ?? '',
        'promo_price'  => $_POST['promo_price'] ?? '',
        'promo_starts' => $_POST['promo_starts'] ?? '',
        'promo_ends'   => $_POST['promo_ends'] ?? '',
        'show_from'    => $_POST['show_from'] ?? '',
        'show_until'   => $_POST['show_until'] ?? '',
        'is_active'    => !empty($_POST['is_active']) ? 1 : 0,
        'sort_order'   => trim((string) ($_POST['sort_order'] ?? '')),
    ];
    // Keep what was typed if we have to show the form again.
    $row = array_merge($row, $in);

    $section = $sections[$in['section_id']] ?? null;
    if (!$section) {
        $errors[] = 'Choose a section.';
    }
    if ($in['name'] === '') {
        $errors[] = 'Enter the service name.';
    }
    if (!isset($formTypes[$in['booking_form']])) {
        $errors[] = 'Choose a booking form.';
    } elseif ($section && service_form_category($in['booking_form']) !== $section['category']) {
        $errors[] = 'The booking form must match the section’s tab: pick a '
            . ($section['category'] === 'studio' ? 'Studio' : 'Event') . ' booking form, or move it to another section.';
    }

    $price = svc_parse_amount($in['price']);
    if ($price === null) {
        $errors[] = 'Enter a valid price (0 – ₱1,000,000).';
    }

    $promoPrice = null;
    if (trim((string) $in['promo_price']) !== '') {
        $promoPrice = svc_parse_amount($in['promo_price']);
        if ($promoPrice === null) {
            $errors[] = 'Enter a valid promo price, or leave it blank for no promo.';
        } elseif ($price !== null && $promoPrice >= $price) {
            $errors[] = 'The promo price should be lower than the regular price.';
        }
    }

    $dates = [];
    foreach (['promo_starts' => 'Promo start', 'promo_ends' => 'Promo end', 'show_from' => 'Show from', 'show_until' => 'Show until'] as $k => $label) {
        $dates[$k] = svc_parse_date($in[$k]);
        if ($dates[$k] === false) {
            $errors[] = "$label is not a valid date.";
            $dates[$k] = null;
        }
    }
    if ($dates['promo_starts'] && $dates['promo_ends'] && $dates['promo_ends'] < $dates['promo_starts']) {
        $errors[] = 'The promo end date is before its start date.';
    }
    if ($dates['show_from'] && $dates['show_until'] && $dates['show_until'] < $dates['show_from']) {
        $errors[] = '“Show until” is before “Show from”.';
    }
    if ($promoPrice === null && ($dates['promo_starts'] || $dates['promo_ends'])) {
        $errors[] = 'Promo dates are set but there is no promo price.';
    }

    if ($in['sort_order'] !== '' && !preg_match('/^-?\d{1,6}$/', $in['sort_order'])) {
        $errors[] = 'Order must be a whole number.';
    }

    // Name must be unique — it's what bookings store and what book.php looks up.
    if ($in['name'] !== '') {
        $stmt = $conn->prepare("SELECT id FROM service_packages WHERE name = ? AND id <> ?");
        $stmt->bind_param('si', $in['name'], $editId);
        $stmt->execute();
        if ($stmt->get_result()->fetch_assoc()) {
            $errors[] = 'Another service already uses the name “' . $in['name'] . '”. Names must be unique.';
        }
    }

    if (!$errors) {
        $nullIfEmpty = fn($v) => ($v === '' ? null : $v);
        $displayName = $nullIfEmpty($in['display_name'] === $in['name'] ? '' : $in['display_name']);
        $tier        = $nullIfEmpty($in['tier']);
        $desc        = $nullIfEmpty($in['description']);
        $features    = $nullIfEmpty($in['features']);
        $addons      = $nullIfEmpty($in['addons']);
        $note        = $nullIfEmpty($in['note']);
        $badge       = $nullIfEmpty($in['badge']);
        $priceLabel  = $in['price_label'] !== '' ? $in['price_label'] : 'Package Price';

        if ($in['sort_order'] !== '') {
            $sort = (int) $in['sort_order'];
        } elseif ($editId && (int) $original['section_id'] === $in['section_id']) {
            $sort = (int) $original['sort_order'];
        } else {
            $stmt = $conn->prepare("SELECT COALESCE(MAX(sort_order), 0) + 10 AS n FROM service_packages WHERE section_id = ?");
            $stmt->bind_param('i', $in['section_id']);
            $stmt->execute();
            $sort = (int) $stmt->get_result()->fetch_assoc()['n'];
        }

        try {
            if ($editId) {
                $stmt = $conn->prepare("
                    UPDATE service_packages SET
                        section_id = ?, name = ?, display_name = ?, booking_form = ?, tier = ?, description = ?,
                        features = ?, addons = ?, note = ?, badge = ?, price_label = ?, price = ?,
                        promo_price = ?, promo_starts = ?, promo_ends = ?, show_from = ?, show_until = ?,
                        is_active = ?, sort_order = ?
                    WHERE id = ?
                ");
                $stmt->bind_param('issssssssssddssssiii',
                    $in['section_id'], $in['name'], $displayName, $in['booking_form'], $tier, $desc,
                    $features, $addons, $note, $badge, $priceLabel, $price,
                    $promoPrice, $dates['promo_starts'], $dates['promo_ends'], $dates['show_from'], $dates['show_until'],
                    $in['is_active'], $sort, $editId);
            } else {
                $stmt = $conn->prepare("
                    INSERT INTO service_packages
                        (section_id, name, display_name, booking_form, tier, description,
                         features, addons, note, badge, price_label, price,
                         promo_price, promo_starts, promo_ends, show_from, show_until,
                         is_active, sort_order)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->bind_param('issssssssssddssssii',
                    $in['section_id'], $in['name'], $displayName, $in['booking_form'], $tier, $desc,
                    $features, $addons, $note, $badge, $priceLabel, $price,
                    $promoPrice, $dates['promo_starts'], $dates['promo_ends'], $dates['show_from'], $dates['show_until'],
                    $in['is_active'], $sort);
            }
            $stmt->execute();

            $msg = $editId ? 'Service saved.' : 'Service added.';
            if ($editId && $original['name'] !== $in['name']) {
                $msg .= ' Bookings made before the rename keep the old name “' . $original['name'] . '”.';
            }
            svc_flash('success', $msg);
            $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
            header("Location: admin_services.php#sec-" . $in['section_id']);
            exit();
        } catch (Throwable $e) {
            error_log('admin_service_edit save failed: ' . $e->getMessage());
            $errors[] = 'Could not save the service. Please try again.';
        }
    }
}

/* ── How many bookings use this name (shown as a rename warning) ──────── */
$bookingCount = 0;
if ($editId && $original) {
    try {
        $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM bookings WHERE service_name = ?");
        $stmt->bind_param('s', $original['name']);
        $stmt->execute();
        $bookingCount = (int) $stmt->get_result()->fetch_assoc()['c'];
    } catch (Throwable $e) {
        $bookingCount = 0;
    }
}

$csrf  = svc_e($_SESSION['admin_csrf']);
$title = $editId ? 'Edit Service' : ($copyId ? 'Duplicate Service' : 'Add Service');
$val   = fn(string $k) => svc_e($row[$k] ?? '');

svc_admin_page_start($title, 'Services', 'services');
?>

<p class="sv-intro"><a href="admin_services.php"><i class="fas fa-arrow-left" aria-hidden="true"></i> Back to Services</a></p>

<?php if ($errors): ?>
    <div class="alert alert-error" role="alert" style="margin-bottom:18px;display:block;">
        <strong><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> Nothing was saved yet:</strong>
        <ul style="margin:6px 0 0 18px;padding:0;">
            <?php foreach ($errors as $err): ?><li><?= svc_e($err) ?></li><?php endforeach; ?>
        </ul>
    </div>
<?php endif; ?>

<form method="post" action="admin_service_edit.php<?= $editId ? '?id=' . $editId : '' ?>" class="sv-form" novalidate>
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <input type="hidden" name="id" value="<?= (int) $editId ?>">

    <section class="sv-card">
        <h2 style="margin-bottom:14px;">Basics</h2>
        <div class="sv-grid">
            <div class="sv-field">
                <label for="name">Service name <span class="sv-req">*</span></label>
                <input type="text" id="name" name="name" maxlength="150" required value="<?= $val('name') ?>">
                <small>Must be unique. This is saved on each booking and shown to admins.
                    <?php if ($bookingCount > 0): ?><br><strong><?= $bookingCount ?> booking(s)</strong> use this name — renaming won’t change them.<?php endif; ?>
                </small>
            </div>
            <div class="sv-field">
                <label for="display_name">Title on the card</label>
                <input type="text" id="display_name" name="display_name" maxlength="150" value="<?= $val('display_name') ?>" placeholder="Same as service name">
                <small>Optional shorter title, e.g. “Quick Session” for “Family Shoot — Quick Session”.</small>
            </div>
            <div class="sv-field">
                <label for="section_id">Section <span class="sv-req">*</span></label>
                <select id="section_id" name="section_id" required>
                    <?php foreach (['studio' => 'Studio Services tab', 'event' => 'Events Services tab'] as $cat => $catLabel): ?>
                        <optgroup label="<?= $catLabel ?>">
                        <?php foreach ($sections as $sec): if ($sec['category'] !== $cat) continue; ?>
                            <option value="<?= $sec['id'] ?>" data-category="<?= $cat ?>"<?= (int) $row['section_id'] === $sec['id'] ? ' selected' : '' ?>>
                                <?= svc_e($sec['title']) ?><?= $sec['is_active'] ? '' : ' (hidden)' ?>
                            </option>
                        <?php endforeach; ?>
                        </optgroup>
                    <?php endforeach; ?>
                </select>
                <small>Where it appears on the Services page. <a href="admin_section_edit.php">New section</a></small>
            </div>
            <div class="sv-field">
                <label for="booking_form">Booking form <span class="sv-req">*</span></label>
                <select id="booking_form" name="booking_form" required>
                    <option value="">Choose…</option>
                    <?php foreach ($formTypes as $key => $ft): ?>
                        <option value="<?= $key ?>" data-category="<?= $ft['category'] ?>"<?= $row['booking_form'] === $key ? ' selected' : '' ?>><?= svc_e($ft['label']) ?></option>
                    <?php endforeach; ?>
                </select>
                <small>Decides what customers fill in when booking and which calendar it uses (studio time slots or event days).</small>
            </div>
            <div class="sv-field">
                <label for="tier">Subtitle / tier</label>
                <input type="text" id="tier" name="tier" maxlength="150" value="<?= $val('tier') ?>" placeholder="e.g. Prenup + Wedding Day">
            </div>
            <div class="sv-field">
                <label for="badge">Ribbon badge</label>
                <input type="text" id="badge" name="badge" maxlength="40" value="<?= $val('badge') ?>" placeholder="e.g. Most Booked, Promo, New">
                <small>Optional corner ribbon on the card. Leave blank for none.</small>
            </div>
        </div>
    </section>

    <section class="sv-card">
        <h2 style="margin-bottom:14px;">What’s included</h2>
        <div class="sv-field">
            <label for="description">Short description</label>
            <textarea id="description" name="description" maxlength="2000" placeholder="e.g. 1-hour studio session with 80–100 enhanced photos."><?= $val('description') ?></textarea>
        </div>
        <div class="sv-grid" style="margin-top:14px;">
            <div class="sv-field">
                <label for="features">Inclusions <span style="font-weight:400">(one per line)</span></label>
                <textarea id="features" name="features" maxlength="4000" style="min-height:150px" placeholder="Prenup Photoshoot&#10;2 Photographers&#10;USB Flash Drive"><?= $val('features') ?></textarea>
                <small>Shown as a checklist. Leave empty for a simple card with just the description.</small>
            </div>
            <div class="sv-field">
                <label for="addons">Add-ons <span style="font-weight:400">(one per line)</span></label>
                <textarea id="addons" name="addons" maxlength="2000" style="min-height:150px" placeholder="Makeup at our studio — +₱300"><?= $val('addons') ?></textarea>
                <small>Optional extras listed under “Add-ons”. For display only — not added to the price.</small>
            </div>
        </div>
        <div class="sv-field" style="margin-top:14px;">
            <label for="note">Note</label>
            <input type="text" id="note" name="note" maxlength="1000" value="<?= $val('note') ?>" placeholder="e.g. Must be booked at least 20–30 days before the shoot.">
        </div>
    </section>

    <section class="sv-card">
        <h2 style="margin-bottom:14px;">Price &amp; promo</h2>
        <div class="sv-grid three">
            <div class="sv-field">
                <label for="price">Regular price (₱) <span class="sv-req">*</span></label>
                <div class="sv-money">
                    <input type="number" id="price" name="price" min="0" max="<?= PRICING_MAX_AMOUNT ?>" step="0.01" required value="<?= svc_e(svc_input_amount($row['price'])) ?>">
                </div>
            </div>
            <div class="sv-field">
                <label for="price_label">Price label</label>
                <input type="text" id="price_label" name="price_label" maxlength="40" value="<?= $val('price_label') ?>" placeholder="Package Price">
                <small>e.g. “Package Price” or “Starting Price”.</small>
            </div>
            <div class="sv-field">
                <label for="promo_price">Promo price (₱)</label>
                <div class="sv-money">
                    <input type="number" id="promo_price" name="promo_price" min="0" max="<?= PRICING_MAX_AMOUNT ?>" step="0.01" value="<?= svc_e(svc_input_amount($row['promo_price'])) ?>">
                </div>
                <small>Leave blank for no promo. Customers see the regular price crossed out.</small>
            </div>
            <div class="sv-field">
                <label for="promo_starts">Promo starts</label>
                <input type="date" id="promo_starts" name="promo_starts" value="<?= $val('promo_starts') ?>">
                <small>Blank = starts now.</small>
            </div>
            <div class="sv-field">
                <label for="promo_ends">Promo ends</label>
                <input type="date" id="promo_ends" name="promo_ends" value="<?= $val('promo_ends') ?>">
                <small>Blank = runs until you remove it. After this date the regular price comes back by itself.</small>
            </div>
        </div>
        <p class="sv-sub" style="margin:12px 0 0;">The 30% down payment is calculated from the current price (clients can also choose to pay in full instead, once their booking is approved). Bookings already made keep their price.</p>
    </section>

    <section class="sv-card">
        <h2 style="margin-bottom:14px;">Visibility</h2>
        <div class="sv-grid three">
            <div class="sv-field">
                <label for="show_from">Show from</label>
                <input type="date" id="show_from" name="show_from" value="<?= $val('show_from') ?>">
                <small>Blank = show now.</small>
            </div>
            <div class="sv-field">
                <label for="show_until">Show until</label>
                <input type="date" id="show_until" name="show_until" value="<?= $val('show_until') ?>">
                <small>For limited promo packages: hidden and not bookable after this date.</small>
            </div>
            <div class="sv-field">
                <label for="sort_order">Order</label>
                <input type="number" id="sort_order" name="sort_order" step="1" value="<?= $val('sort_order') ?>" placeholder="Last">
                <small>Lower numbers show first. You can also use the arrows on the list.</small>
            </div>
        </div>
        <label class="sv-check" style="margin-top:14px;">
            <input type="checkbox" name="is_active" value="1"<?= !empty($row['is_active']) ? ' checked' : '' ?>>
            Show this service to customers
        </label>
    </section>

    <div class="sv-form-actions">
        <a class="btn-danger" href="admin_services.php">Cancel</a>
        <button type="submit" class="btn"><i class="fas fa-floppy-disk" aria-hidden="true"></i> <?= $editId ? 'Save Changes' : 'Add Service' ?></button>
    </div>
</form>

<?php
svc_admin_page_end(<<<'JS'
// Only offer booking forms that match the chosen section's tab (studio / event).
(function () {
    const section = document.getElementById('section_id');
    const form    = document.getElementById('booking_form');
    function sync() {
        const cat = section.selectedOptions[0]?.dataset.category;
        let keep = false;
        [...form.options].forEach((o) => {
            if (!o.value) return;
            const ok = o.dataset.category === cat;
            o.hidden = !ok; o.disabled = !ok;
            if (ok && o.selected) keep = true;
        });
        if (!keep) form.value = '';
    }
    section.addEventListener('change', sync);
    sync();
})();
JS);
