<?php
/**
 * admin_services.php — Services & Pricing manager.
 *
 * Lists every section and service shown on the public Services page and
 * lets an admin add, edit, duplicate, reorder, hide/show and delete them,
 * and run promos. Plain price changes and the extra-person fee are on
 * admin_pricing.php. Add/edit forms live in
 * admin_service_edit.php and admin_section_edit.php.
 */
require __DIR__ . '/admin_services_layout.php';

/* ── Actions ──────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    svc_check_csrf('admin_services.php');

    $action = (string) ($_POST['action'] ?? '');
    $id     = (int) ($_POST['id'] ?? 0);

    try {
        pricing_ensure_tables($conn);

        switch ($action) {

            case 'toggle_service':
                $stmt = $conn->prepare("UPDATE service_packages SET is_active = 1 - is_active WHERE id = ?");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                svc_flash('success', 'Service visibility updated.');
                break;

            case 'delete_service':
                $stmt = $conn->prepare("DELETE FROM service_packages WHERE id = ?");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                svc_flash('success', 'Service deleted. Existing bookings for it are not affected.');
                break;

            case 'move_service':
                svc_move($conn, 'service_packages', $id, ($_POST['dir'] ?? '') === 'up' ? -1 : 1, 'section_id');
                break;

            case 'toggle_section':
                $stmt = $conn->prepare("UPDATE service_sections SET is_active = 1 - is_active WHERE id = ?");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                svc_flash('success', 'Section visibility updated.');
                break;

            case 'delete_section':
                $stmt = $conn->prepare("SELECT COUNT(*) AS c FROM service_packages WHERE section_id = ?");
                $stmt->bind_param('i', $id);
                $stmt->execute();
                if ((int) $stmt->get_result()->fetch_assoc()['c'] > 0) {
                    svc_flash('error', 'Move or delete the services in this section first.');
                } else {
                    $stmt = $conn->prepare("DELETE FROM service_sections WHERE id = ?");
                    $stmt->bind_param('i', $id);
                    $stmt->execute();
                    svc_flash('success', 'Section deleted.');
                }
                break;

            case 'move_section':
                svc_move($conn, 'service_sections', $id, ($_POST['dir'] ?? '') === 'up' ? -1 : 1, 'category');
                break;

            default:
                svc_flash('error', 'Unknown action.');
        }
    } catch (Throwable $e) {
        error_log('admin_pricing action failed: ' . $e->getMessage());
        svc_flash('error', 'Could not save the change. Please try again.');
    }

    $_SESSION['admin_csrf'] = bin2hex(random_bytes(32));
    $anchor = isset($_POST['anchor']) && preg_match('/^[a-z0-9-]+$/', $_POST['anchor']) ? '#' . $_POST['anchor'] : '';
    header("Location: admin_services.php$anchor");
    exit();
}

/**
 * Move a row up/down among its siblings (same $groupCol value). Renumbers
 * the siblings 10, 20, 30… first so the order is always clean.
 */
function svc_move(mysqli $conn, string $table, int $id, int $dir, string $groupCol): void
{
    $stmt = $conn->prepare("SELECT $groupCol AS g FROM $table WHERE id = ?");
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        return;
    }
    $stmt = $conn->prepare("SELECT id FROM $table WHERE $groupCol = ? ORDER BY sort_order, id");
    $g = (string) $row['g'];
    $stmt->bind_param('s', $g);
    $stmt->execute();
    $ids = array_map('intval', array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id'));

    $pos = array_search($id, $ids, true);
    $to  = $pos + $dir;
    if ($pos === false || $to < 0 || $to >= count($ids)) {
        return;
    }
    [$ids[$pos], $ids[$to]] = [$ids[$to], $ids[$pos]];

    $conn->begin_transaction();
    $upd = $conn->prepare("UPDATE $table SET sort_order = ? WHERE id = ?");
    foreach ($ids as $i => $rowId) {
        $order = ($i + 1) * 10;
        $upd->bind_param('ii', $order, $rowId);
        $upd->execute();
    }
    $conn->commit();
}

/* ── Data ─────────────────────────────────────────────────────────────── */
$sections  = get_service_sections($conn);
$services  = get_all_services($conn);
$formTypes = service_form_types();
$today     = date('Y-m-d');

$bySection = [];
foreach ($services as $svc) {
    $bySection[$svc['section_id']][] = $svc;
}
$byCategory = ['studio' => [], 'event' => []];
foreach ($sections as $sec) {
    $byCategory[$sec['category'] === 'event' ? 'event' : 'studio'][] = $sec;
}

$csrf = svc_e($_SESSION['admin_csrf']);

/** Short status chips for one service. */
function svc_status_chips(array $svc, string $today): string
{
    $chips = [];
    if (!$svc['is_active']) {
        $chips[] = '<span class="sv-chip off">Hidden</span>';
    } elseif ($svc['show_from'] !== null && $today < $svc['show_from']) {
        $chips[] = '<span class="sv-chip warn">Shows from ' . svc_e(date('M j', strtotime($svc['show_from']))) . '</span>';
    } elseif ($svc['show_until'] !== null && $today > $svc['show_until']) {
        $chips[] = '<span class="sv-chip off">Ended ' . svc_e(date('M j', strtotime($svc['show_until']))) . '</span>';
    } elseif ($svc['show_until'] !== null) {
        $chips[] = '<span class="sv-chip">Until ' . svc_e(date('M j', strtotime($svc['show_until']))) . '</span>';
    }
    if ($svc['promo_price'] !== null) {
        if ($svc['promo_active']) {
            $chips[] = '<span class="sv-chip ok">Promo on</span>';
        } elseif ($svc['promo_starts'] !== null && $today < $svc['promo_starts']) {
            $chips[] = '<span class="sv-chip warn">Promo from ' . svc_e(date('M j', strtotime($svc['promo_starts']))) . '</span>';
        } else {
            $chips[] = '<span class="sv-chip off">Promo ended</span>';
        }
    }
    if (trim((string) $svc['badge']) !== '') {
        $chips[] = '<span class="sv-chip">' . svc_e($svc['badge']) . '</span>';
    }
    return implode('', $chips);
}

/** Small POST button (CSRF-protected). */
function svc_post_btn(string $csrf, string $action, int $id, string $icon, string $label, array $extra = [], string $confirm = '', bool $disabled = false, string $class = ''): string
{
    $html = '<form method="post" action="admin_services.php"' . ($confirm !== '' ? ' data-confirm="' . svc_e($confirm) . '"' : '') . '>'
          . '<input type="hidden" name="csrf_token" value="' . $csrf . '">'
          . '<input type="hidden" name="action" value="' . svc_e($action) . '">'
          . '<input type="hidden" name="id" value="' . $id . '">';
    foreach ($extra as $k => $v) {
        $html .= '<input type="hidden" name="' . svc_e($k) . '" value="' . svc_e($v) . '">';
    }
    $html .= '<button type="submit" class="sv-icon-btn ' . svc_e($class) . '" title="' . svc_e($label) . '" aria-label="' . svc_e($label) . '"'
           . ($disabled ? ' disabled' : '') . '><i class="fas ' . svc_e($icon) . '" aria-hidden="true"></i></button></form>';
    return $html;
}

svc_admin_page_start('Services', 'Manage', 'services');
?>

<p class="sv-intro">
    Everything on the public <a href="services.php" target="_blank" rel="noopener">Services page</a> comes from here.
    Add a service or promo package, edit what’s included, run a promo price for a date range, reorder or hide items. Quick price changes and the extra-person fee are on the <a href="admin_pricing.php">Pricing</a> page.
    Changes show up right away. Bookings that already exist keep the name and price they were booked at.
</p>

<div class="sv-toolbar">
    <a class="btn" href="admin_service_edit.php"><i class="fas fa-plus" aria-hidden="true"></i> Add Service / Promo</a>
    <a class="btn" href="admin_section_edit.php"><i class="fas fa-layer-group" aria-hidden="true"></i> Add Section</a>
</div>

<?php foreach (['studio' => 'Studio Services', 'event' => 'Events Services'] as $cat => $catLabel): ?>
    <div class="sv-tabs">
        <h2><i class="fas <?= $cat === 'studio' ? 'fa-camera-retro' : 'fa-champagne-glasses' ?>" aria-hidden="true"></i> <?= $catLabel ?> tab</h2>
    </div>

    <?php if (!$byCategory[$cat]): ?>
        <p class="sv-empty">No sections yet. <a href="admin_section_edit.php?category=<?= $cat ?>">Add one</a>.</p>
    <?php endif; ?>

    <?php $secList = $byCategory[$cat]; foreach ($secList as $si => $sec):
        $items  = $bySection[$sec['id']] ?? [];
        $anchor = 'sec-' . $sec['id'];
    ?>
    <section class="sv-card sv-section<?= $sec['is_active'] ? '' : ' dim' ?>" id="<?= $anchor ?>">
        <div class="sv-card-head">
            <div>
                <h2>
                    <button type="button" class="sv-toggle" aria-expanded="false" aria-controls="<?= $anchor ?>-list">
                        <i class="fas fa-chevron-down" aria-hidden="true"></i>
                        <?= svc_e($sec['title']) ?>
                    </button>
                    <span class="sv-chip"><?= count($items) ?> service<?= count($items) === 1 ? '' : 's' ?></span>
                    <?php if (!$sec['is_active']): ?><span class="sv-chip off">Hidden section</span><?php endif; ?>
                    <?php if ($cat === 'event' && trim((string) $sec['group_title']) !== ''): ?>
                        <span class="sv-chip">in “<?= svc_e($sec['group_title']) ?>”</span>
                    <?php endif; ?>
                </h2>
                <?php if (!empty($sec['subtitle'])): ?><div class="sv-sub"><?= svc_e($sec['subtitle']) ?></div><?php endif; ?>
            </div>
            <div class="sv-actions">
                <a class="sv-icon-btn" href="admin_service_edit.php?section=<?= $sec['id'] ?>" title="Add a service to this section"><i class="fas fa-plus" aria-hidden="true"></i> Service</a>
                <a class="sv-icon-btn" href="admin_section_edit.php?id=<?= $sec['id'] ?>" title="Edit section" aria-label="Edit section"><i class="fas fa-pen" aria-hidden="true"></i></a>
                <?= svc_post_btn($csrf, 'move_section', $sec['id'], 'fa-arrow-up', 'Move section up', ['dir' => 'up', 'anchor' => $anchor], '', $si === 0) ?>
                <?= svc_post_btn($csrf, 'move_section', $sec['id'], 'fa-arrow-down', 'Move section down', ['dir' => 'down', 'anchor' => $anchor], '', $si === count($secList) - 1) ?>
                <?= svc_post_btn($csrf, 'toggle_section', $sec['id'], $sec['is_active'] ? 'fa-eye-slash' : 'fa-eye', $sec['is_active'] ? 'Hide section' : 'Show section', ['anchor' => $anchor]) ?>
                <?= svc_post_btn($csrf, 'delete_section', $sec['id'], 'fa-trash', $items ? 'Delete section (empty it first)' : 'Delete section', [], 'Delete the section “' . $sec['title'] . '”?', (bool) $items, 'danger') ?>
            </div>
        </div>

        <div class="sv-body" id="<?= $anchor ?>-list"><div>
        <?php if (!$items): ?>
            <p class="sv-empty">No services in this section<?= $sec['is_active'] ? ' — it won’t show on the Services page until you add one' : '' ?>.</p>
        <?php else: ?>
        <table class="sv-table">
            <thead>
                <tr><th>Service</th><th>Booking form</th><th>Price</th><th style="text-align:right">Actions</th></tr>
            </thead>
            <tbody>
            <?php foreach ($items as $ii => $svc): ?>
                <tr class="<?= $svc['bookable'] ? '' : 'dim' ?>">
                    <td>
                        <span class="sv-name"><?= svc_e($svc['display_name']) ?></span>
                        <?= svc_status_chips($svc, $today) ?>
                        <?php if ($svc['display_name'] !== $svc['name']): ?>
                            <div class="sv-sub">Booked as “<?= svc_e($svc['name']) ?>”</div>
                        <?php endif; ?>
                    </td>
                    <td class="sv-sub"><?= svc_e(strtok($formTypes[$svc['booking_form']]['label'] ?? $svc['booking_form'], '(')) ?></td>
                    <td class="sv-price">
                        <?php if ($svc['promo_active']): ?>
                            <s><?= pricing_peso($svc['regular_price']) ?></s><strong><?= pricing_peso($svc['price']) ?></strong>
                        <?php else: ?>
                            <strong><?= pricing_peso($svc['regular_price']) ?></strong>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="sv-actions">
                            <a class="sv-icon-btn" href="admin_service_edit.php?id=<?= $svc['id'] ?>" title="Edit" aria-label="Edit <?= svc_e($svc['display_name']) ?>"><i class="fas fa-pen" aria-hidden="true"></i></a>
                            <a class="sv-icon-btn" href="admin_service_edit.php?copy=<?= $svc['id'] ?>" title="Duplicate (e.g. to make a promo version)" aria-label="Duplicate"><i class="fas fa-copy" aria-hidden="true"></i></a>
                            <?= svc_post_btn($csrf, 'move_service', $svc['id'], 'fa-arrow-up', 'Move up', ['dir' => 'up', 'anchor' => $anchor], '', $ii === 0) ?>
                            <?= svc_post_btn($csrf, 'move_service', $svc['id'], 'fa-arrow-down', 'Move down', ['dir' => 'down', 'anchor' => $anchor], '', $ii === count($items) - 1) ?>
                            <?= svc_post_btn($csrf, 'toggle_service', $svc['id'], $svc['is_active'] ? 'fa-eye-slash' : 'fa-eye', $svc['is_active'] ? 'Hide from customers' : 'Show to customers', ['anchor' => $anchor]) ?>
                            <?= svc_post_btn($csrf, 'delete_service', $svc['id'], 'fa-trash', 'Delete', ['anchor' => $anchor], 'Delete “' . $svc['display_name'] . '”? Existing bookings keep their details. To keep it for later, use Hide instead.', false, 'danger') ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        </div></div>
    </section>
    <?php endforeach; ?>
<?php endforeach; ?>

<noscript><style>.sv-body { grid-template-rows: 1fr; visibility: visible; }</style></noscript>
<?php
/* Drop-down sections. The buttons in a section reload the page, so the open
   sections are remembered for this browser tab. */
svc_admin_page_end(<<<'JS'
(() => {
    const KEY = 'sv_open_sections', SKIP = 'sv_skip_anchor';
    const read = (k) => { try { return sessionStorage.getItem(k); } catch (e) { return null; } };
    const save = (k, v) => { try { sessionStorage.setItem(k, v); } catch (e) { /* storage blocked */ } };
    const sections = [...document.querySelectorAll('.sv-section')];
    const setOpen = (sec, open) => {
        sec.classList.toggle('open', open);
        sec.querySelector('.sv-toggle').setAttribute('aria-expanded', open);
    };
    const remember = () => save(KEY, sections.filter((s) => s.classList.contains('open')).map((s) => s.id).join(' '));

    const open = (read(KEY) || '').split(' ');
    // Coming back from adding or editing a service: open its section. Not after
    // moving or hiding a whole section, which should stay as it was.
    if (read(SKIP) !== '1') open.push(location.hash.slice(1));
    save(SKIP, '');

    sections.forEach((sec) => {
        const head = sec.querySelector('.sv-card-head');
        setOpen(sec, open.includes(sec.id));
        head.addEventListener('click', (e) => {
            if (e.target.closest('.sv-actions')) return;
            setOpen(sec, !sec.classList.contains('open'));
            remember();
        });
        head.addEventListener('submit', () => save(SKIP, '1'));
    });
    remember();
})();
JS); ?>
