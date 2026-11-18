<?php
/**
 * admin_section_edit.php — add or edit a section (a heading on the
 * Services page that groups services, e.g. "Family Shoot").
 *
 *   admin_section_edit.php                 → new section
 *   admin_section_edit.php?category=event  → new section on the Events tab
 *   admin_section_edit.php?id=4            → edit section 4
 */
require __DIR__ . '/admin_services_layout.php';

pricing_ensure_tables($conn);
$sections = get_service_sections($conn);

$icons = [
    ''                    => 'No icon',
    'fa-heart'            => 'Heart (wedding)',
    'fa-champagne-glasses'=> 'Glasses (debut / party)',
    'fa-tags'             => 'Tag (promo)',
    'fa-star'             => 'Star',
    'fa-camera'           => 'Camera',
    'fa-gift'             => 'Gift',
    'fa-cake-candles'     => 'Cake (birthday)',
    'fa-graduation-cap'   => 'Graduation cap',
    'fa-baby'             => 'Baby',
    'fa-people-group'     => 'Group / family',
];

$editId = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$errors = [];

if ($editId) {
    if (!isset($sections[$editId])) {
        svc_flash('error', 'That section no longer exists.');
        header("Location: admin_services.php");
        exit();
    }
    $row = $sections[$editId];
} else {
    $row = [
        'id' => 0, 'title' => '', 'subtitle' => '',
        'category' => ($_GET['category'] ?? '') === 'event' ? 'event' : 'studio',
        'group_title' => '', 'icon' => '', 'notice' => '', 'sort_order' => '', 'is_active' => 1,
    ];
}

/* ── Save ─────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    svc_check_csrf('admin_section_edit.php' . ($editId ? "?id=$editId" : ''));

    $str = function (string $key, int $max): string {
        $v = trim((string) ($_POST[$key] ?? ''));
        return mb_strlen($v) > $max ? mb_substr($v, 0, $max) : $v;
    };
    $in = [
        'title'       => $str('title', 150),
        'subtitle'    => $str('subtitle', 255),
        'category'    => ($_POST['category'] ?? '') === 'event' ? 'event' : 'studio',
        'group_title' => $str('group_title', 150),
        'icon'        => (string) ($_POST['icon'] ?? ''),
        'notice'      => $str('notice', 2000),
        'sort_order'  => trim((string) ($_POST['sort_order'] ?? '')),
        'is_active'   => !empty($_POST['is_active']) ? 1 : 0,
    ];
    $row = array_merge($row, $in);

    if ($in['title'] === '') {
        $errors[] = 'Enter a section title.';
    }
    if (!isset($icons[$in['icon']])) {
        $in['icon'] = '';
    }
    if ($in['sort_order'] !== '' && !preg_match('/^-?\d{1,6}$/', $in['sort_order'])) {
        $errors[] = 'Order must be a whole number.';
    }

    // Moving a section to the other tab only works if its services fit there.
    if ($editId && $in['category'] !== $sections[$editId]['category']) {
        foreach (get_all_services($conn) as $svc) {
            if ($svc['section_id'] === $editId && service_form_category($svc['booking_form']) !== $in['category']) {
                $errors[] = 'This section has services with a ' . $sections[$editId]['category']
                    . ' booking form (e.g. “' . $svc['display_name'] . '”). Change or move them before switching tabs.';
                break;
            }
        }
    }

    if (!$errors) {
        $subtitle = $in['subtitle'] !== '' ? $in['subtitle'] : null;
        $group    = ($in['category'] === 'event' && $in['group_title'] !== '') ? $in['group_title'] : null;
        $icon     = $in['icon'] !== '' ? $in['icon'] : null;
        $notice   = $in['notice'] !== '' ? $in['notice'] : null;

        if ($in['sort_order'] !== '') {
            $sort = (int) $in['sort_order'];
        } elseif ($editId) {
            $sort = (int) $sections[$editId]['sort_order'];
        } else {
            $stmt = $conn->prepare("SELECT COALESCE(MAX(sort_order), 0) + 10 AS n FROM service_sections WHERE category = ?");
            $stmt->bind_param('s', $in['category']);
            $stmt->execute();
            $sort = (int) $stmt->get_result()->fetch_assoc()['n'];
        }

        try {
            if ($editId) {
                $stmt = $conn->prepare("
                    UPDATE service_sections
                    SET title = ?, subtitle = ?, category = ?, group_title = ?, icon = ?, notice = ?, sort_order = ?, is_active = ?
                    WHERE id = ?
                ");
                $stmt->bind_param('ssssssiii', $in['title'], $subtitle, $in['category'], $group, $icon, $notice, $sort, $in['is_active'], $editId);
                $stmt->execute();
                $id = $editId;
            } else {
                $slug = substr(pricing_slug($in['title']) ?: 'section', 0, 80) . '-' . bin2hex(random_bytes(3));
                $stmt = $conn->prepare("
                    INSERT INTO service_sections (slug, title, subtitle, category, group_title, icon, notice, sort_order, is_active)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmt->bind_param('sssssssii', $slug, $in['title'], $subtitle, $in['category'], $group, $icon, $notice, $sort, $in['is_active']);
                $stmt->execute();
                $id = $conn->insert_id;
            }
            svc_flash('success', $editId ? 'Section saved.' : 'Section added. Now add services to it.');
            $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
            header("Location: admin_services.php#sec-" . (int) $id);
            exit();
        } catch (Throwable $e) {
            error_log('admin_section_edit save failed: ' . $e->getMessage());
            $errors[] = 'Could not save the section. Please try again.';
        }
    }
}

// Existing accordion headings, offered as suggestions.
$groupTitles = [];
foreach ($sections as $sec) {
    if ($sec['category'] === 'event' && trim((string) $sec['group_title']) !== '') {
        $groupTitles[$sec['group_title']] = true;
    }
}

$csrf = svc_e($_SESSION['admin_csrf']);
$val  = fn(string $k) => svc_e($row[$k] ?? '');

svc_admin_page_start($editId ? 'Edit Section' : 'Add Section', 'Services', 'services');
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

<form method="post" action="admin_section_edit.php<?= $editId ? '?id=' . $editId : '' ?>" class="sv-form" novalidate>
    <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
    <input type="hidden" name="id" value="<?= (int) $editId ?>">

    <section class="sv-card">
        <div class="sv-grid">
            <div class="sv-field">
                <label for="title">Section title <span class="sv-req">*</span></label>
                <input type="text" id="title" name="title" maxlength="150" required value="<?= $val('title') ?>" placeholder="e.g. Holiday Promos">
            </div>
            <div class="sv-field">
                <label for="subtitle">Subtitle</label>
                <input type="text" id="subtitle" name="subtitle" maxlength="255" value="<?= $val('subtitle') ?>" placeholder="Optional one-liner under the title">
            </div>
            <div class="sv-field">
                <label for="category">Tab <span class="sv-req">*</span></label>
                <select id="category" name="category">
                    <option value="studio"<?= $row['category'] === 'studio' ? ' selected' : '' ?>>Studio Services</option>
                    <option value="event"<?= $row['category'] === 'event' ? ' selected' : '' ?>>Events Services</option>
                </select>
            </div>
            <div class="sv-field">
                <label for="sort_order">Order</label>
                <input type="number" id="sort_order" name="sort_order" step="1" value="<?= $val('sort_order') ?>" placeholder="Last">
                <small>Lower numbers show first on the tab.</small>
            </div>
            <div class="sv-field" data-events-only>
                <label for="group_title">Accordion heading <span style="font-weight:400">(Events tab)</span></label>
                <input type="text" id="group_title" name="group_title" maxlength="150" value="<?= $val('group_title') ?>" list="groupTitles" placeholder="Same as section title">
                <datalist id="groupTitles">
                    <?php foreach (array_keys($groupTitles) as $g): ?><option value="<?= svc_e($g) ?>"><?php endforeach; ?>
                </datalist>
                <small>Event sections with the same heading share one collapsible box — e.g. “Wedding” holds both the wedding and prenup sections.</small>
            </div>
            <div class="sv-field" data-events-only>
                <label for="icon">Accordion icon</label>
                <select id="icon" name="icon">
                    <?php foreach ($icons as $k => $label): ?>
                        <option value="<?= svc_e($k) ?>"<?= (string) $row['icon'] === $k ? ' selected' : '' ?>><?= svc_e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="sv-field" style="margin-top:14px;">
            <label for="notice">Notice under the section</label>
            <textarea id="notice" name="notice" maxlength="2000" placeholder="e.g. Transportation and out-of-town fees are not included."><?= $val('notice') ?></textarea>
            <small>Optional. Use <code>{pax_limit}</code> and <code>{extra_rate}</code> to insert the current pax limit (<?= (int) PRICING_FREE_PAX_LIMIT ?>) and extra-person fee.</small>
        </div>
        <label class="sv-check" style="margin-top:14px;">
            <input type="checkbox" name="is_active" value="1"<?= !empty($row['is_active']) ? ' checked' : '' ?>>
            Show this section to customers
        </label>
    </section>

    <div class="sv-form-actions">
        <a class="btn-danger" href="admin_services.php">Cancel</a>
        <button type="submit" class="btn"><i class="fas fa-floppy-disk" aria-hidden="true"></i> <?= $editId ? 'Save Changes' : 'Add Section' ?></button>
    </div>
</form>

<?php
svc_admin_page_end(<<<'JS'
(function () {
    const cat = document.getElementById('category');
    function sync() {
        document.querySelectorAll('[data-events-only]').forEach((el) => { el.hidden = cat.value !== 'event'; });
    }
    cat.addEventListener('change', sync);
    sync();
})();
JS);
