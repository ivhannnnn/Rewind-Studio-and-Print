<?php
/**
 * pricing_helpers.php — single source of truth for services, prices,
 * promos and the extra-person rate.
 *
 * Services and their sections now live in the database:
 *   - service_sections : the headings shown on the Services page
 *                        (e.g. "Family Shoot", "Photo & Video Wedding Packages")
 *   - service_packages : every bookable service / package / promo
 *                        (named so it doesn't clash with an older, unused
 *                        `services` table some copies of the database have)
 * Admins manage both from admin_services.php ("Services"); quick price edits
 * are on admin_pricing.php ("Pricing").
 *
 * The tables are created automatically on first use and filled with the
 * original hard-coded services (keeping any prices an admin had already
 * changed in the old `service_prices` table), so nothing has to be run by
 * hand. migrations/create_services_tables.sql has the same SQL if you prefer
 * to run it yourself.
 *
 * Existing bookings are NOT affected by any change here: each booking stores
 * its own service_name, category, package_price and down_payment at the time
 * it was made.
 */

if (defined('REWIND_PRICING_HELPERS_LOADED')) {
    return;
}
define('REWIND_PRICING_HELPERS_LOADED', true);

/** Default free-pax limit for studio services (not editable here). */
const PRICING_FREE_PAX_LIMIT = 5;
const PRICING_MAX_PAX = 50;   // most people in one studio booking

/** Default extra-person rate, used until an admin sets a different one. */
const PRICING_DEFAULT_EXTRA_PERSON_RATE = 100;

/** Sanity cap for any amount an admin can type in: ₱1,000,000. */
const PRICING_MAX_AMOUNT = 1000000;

/**
 * Booking form types. This decides which fields book.php asks for, which
 * calendar (studio slots or event days) the booking uses, and whether the
 * extra-person fee applies.
 */
function service_form_types(): array
{
    return [
        'studio'          => ['label' => 'Studio session (counts people, extra-person fee applies)',         'category' => 'studio'],
        'studio_birthday' => ['label' => 'Studio session with celebrant birthday (e.g. Pre-Debut)',           'category' => 'studio'],
        'studio_rental'   => ['label' => 'Studio rental (no extra-person fee)',                               'category' => 'studio'],
        'wedding'         => ['label' => 'Event: wedding (asks for church, reception, prenup details)',       'category' => 'event'],
        'prenup'          => ['label' => 'Event: prenup / portrait (church & reception optional)',            'category' => 'event'],
        'debut'           => ['label' => 'Event: debut / other event (date, time, location only)',            'category' => 'event'],
    ];
}

/** Category ('studio' or 'event') for a booking form type. */
function service_form_category(string $formType): string
{
    $types = service_form_types();
    return $types[$formType]['category'] ?? 'event';
}

/* ═══════════════════════════════════════════════════════════════════════
 * Original services — only used to fill the tables the first time.
 * ═══════════════════════════════════════════════════════════════════════ */

function pricing_seed_sections(): array
{
    // slug => section
    return [
        'studio-alacarte' => [
            'title' => 'Studio Rental, Maternity & Newborn', 'subtitle' => 'Studio sessions.',
            'category' => 'studio', 'group_title' => null, 'icon' => null,
            'notice' => 'Maternity & Newborn cover up to {pax_limit} pax. Extra person: +{extra_rate} each. Children 3 years old and below shoot free of charge. No extra-person fee for Studio Rental.',
            'sort_order' => 10,
        ],
        'studio-predebut' => [
            'title' => 'Debut Package', 'subtitle' => 'Studio and outdoor portrait sessions ahead of the big day.',
            'category' => 'studio', 'group_title' => null, 'icon' => null,
            'notice' => 'Studio packages cover up to {pax_limit} pax. Extra person: +{extra_rate} each. Children 3 years old and below shoot free of charge.',
            'sort_order' => 20,
        ],
        'studio-family' => [
            'title' => 'Family Shoot', 'subtitle' => 'Simple, relaxed portraits with the whole family.',
            'category' => 'studio', 'group_title' => null, 'icon' => null,
            'notice' => 'Studio packages cover up to {pax_limit} pax. Extra person: +{extra_rate} each. Children 3 years old and below shoot free of charge.',
            'sort_order' => 30,
        ],
        'studio-promos' => [
            'title' => 'Promos & Special Offers', 'subtitle' => 'Limited-time studio deals.',
            'category' => 'studio', 'group_title' => null, 'icon' => null,
            'notice' => null,
            'sort_order' => 5,
        ],
        'event-wedding' => [
            'title' => 'Photo & Video Wedding Packages', 'subtitle' => null,
            'category' => 'event', 'group_title' => 'Wedding', 'icon' => 'fa-heart',
            'notice' => "We charge an out-of-town fee (OOTF) based on location distance. Transportation and OOTF are separate charges, as the OOTF serves as compensation for the shooters' travel time. Transportation, food entrances, and similar costs are not included in the package.",
            'sort_order' => 10,
        ],
        'event-prenup' => [
            'title' => 'Prenup & Portrait Packages', 'subtitle' => null,
            'category' => 'event', 'group_title' => 'Wedding', 'icon' => 'fa-heart',
            'notice' => null,
            'sort_order' => 20,
        ],
        'event-debut' => [
            'title' => 'Debut Packages', 'subtitle' => null,
            'category' => 'event', 'group_title' => 'Debut (All Enhanced Soft Copies)', 'icon' => 'fa-champagne-glasses',
            'notice' => null,
            'sort_order' => 30,
        ],
        'event-promos' => [
            'title' => 'Event Promos', 'subtitle' => null,
            'category' => 'event', 'group_title' => 'Promos & Special Offers', 'icon' => 'fa-tags',
            'notice' => null,
            'sort_order' => 5,
        ],
    ];
}

function pricing_seed_services(): array
{
    $debutNote   = 'Food, transportation, and accommodation are not included in the package. Any other items or services not explicitly mentioned are also excluded from the package.';
    $weddingNote = 'LED screen / LCD projector not included. Highlights posted on FB, max 5 days.';

    $s = [];
    $add = function (string $section, string $form, array $row) use (&$s) {
        $s[] = $row + [
            'section' => $section, 'booking_form' => $form, 'display_name' => null,
            'tier' => null, 'description' => null, 'features' => [], 'addons' => [],
            'note' => null, 'badge' => null, 'price_label' => 'Package Price',
        ];
    };

    // Studio à la carte
    $add('studio-alacarte', 'studio_rental', ['name' => 'Studio Rental', 'price' => 1000, 'price_label' => 'Starting Price',
        'description' => 'Rent our studio space and lighting set-up for your own shoot.']);
    $add('studio-alacarte', 'studio', ['name' => 'Maternity', 'price' => 4500, 'price_label' => 'Starting Price',
        'description' => 'Gentle, elegant portraits celebrating this chapter before baby arrives.']);
    $add('studio-alacarte', 'studio', ['name' => 'Newborn', 'price' => 6500, 'price_label' => 'Starting Price',
        'description' => 'Soft, safe newborn portraits. Edited photos may take up to 1 month to release.']);
    $add('studio-alacarte', 'studio', ['name' => 'Graduation', 'price' => 3500, 'price_label' => 'Starting Price',
        'description' => 'Professional graduation photoshoot and coverage to mark your milestone.']);

    // Pre-debut studio / outdoor
    $add('studio-predebut', 'studio_birthday', ['name' => 'Photo Studio Only — Package 1', 'tier' => 'Pre-Debut · Studio', 'price' => 3500,
        'features' => ['1 Hour Session', '2 Plain Backdrops', '2 Outfits (provided by client)']]);
    $add('studio-predebut', 'studio_birthday', ['name' => 'Photo Studio Only — Package 2', 'tier' => 'Pre-Debut · Studio', 'price' => 4500,
        'features' => ['1 Hour Session', '1 Plain Backdrop', '1 Creative Shot (dark set with projection lights)', '2 Outfits (provided by client)']]);
    $add('studio-predebut', 'studio_birthday', ['name' => 'Photo Studio Only — Package 3', 'tier' => 'Pre-Debut · Studio', 'price' => 5500,
        'features' => ['1 Hour 30 Minute Session', '1 Plain + 1 Theme Backdrop (simple set-up only)', '2 Outfits (provided by client)'],
        'note' => 'Must be booked at least 20–30 days before the shoot.']);
    $add('studio-predebut', 'studio_birthday', ['name' => 'Outdoor (Pre-Debut)', 'price' => 7500,
        'features' => ['3 Locations and Outfits', '3–5 Hour Session (not a whole-day shoot)', 'USB Flash Drive']]);

    // Family shoot
    $add('studio-family', 'studio', ['name' => 'Family Shoot — Quick Session', 'display_name' => 'Quick Session', 'price' => 2200,
        'description' => '20-minute studio session with 20 enhanced photos.']);
    $add('studio-family', 'studio', ['name' => 'Family Shoot — Full Session', 'display_name' => 'Full Session', 'price' => 3500,
        'description' => '1-hour studio session with 80–100 enhanced photos.']);

    // Wedding photo + video
    $add('event-wedding', 'wedding', ['name' => 'Platinum Package', 'tier' => 'Prenup + Wedding Day + Video', 'price' => 38999, 'badge' => 'Most Booked',
        'features' => ['Prenup Photoshoot', 'Prenup Video', 'Wedding Day Photoshoot', 'Wedding Video — Same Day Edit Highlights', 'Full Video, Ceremony to Reception', '2 Photographers on wedding day', 'USB Flash Drive'],
        'note' => $weddingNote]);
    $add('event-wedding', 'wedding', ['name' => 'Gold Package', 'tier' => 'Prenup + Wedding Day', 'price' => 32999,
        'features' => ['Prenup Photoshoot', 'Wedding Day Photoshoot', 'Wedding Video — Same Day Edit Highlights', 'Full Video, Ceremony to Reception', '2 Photographers on wedding day', 'USB Flash Drive'],
        'note' => $weddingNote]);
    $add('event-wedding', 'wedding', ['name' => 'Silver Package', 'tier' => 'Wedding Day Only', 'price' => 29999,
        'features' => ['Wedding Day Photoshoot', 'Wedding Video — Same Day Edit Highlights', 'Full Video, Ceremony to Reception', '2 Photographers on wedding day', 'USB Flash Drive'],
        'note' => $weddingNote]);

    // Prenup / portrait
    $add('event-prenup', 'prenup', ['name' => 'Diamond Package', 'tier' => 'Prenup and Wedding Day', 'price' => 19999, 'badge' => 'Most Booked',
        'features' => ['Prenup Photoshoot', 'Wedding Photo Coverage', '2 Photographers', 'Photo Highlights within 5 days', 'Full Photos in 12–15 weeks', 'All Enhanced Soft Copies', 'Flashdrive for Soft Copies']]);
    $add('event-prenup', 'prenup', ['name' => 'Pearl Package', 'tier' => 'On The Day', 'price' => 14499,
        'features' => ['Wedding Photo Coverage', '2 Photographers', 'Photo Highlights within 5 days', 'Full Photos in 12–15 weeks', 'All Enhanced Soft Copies', 'Flashdrive for Soft Copies']]);
    $add('event-prenup', 'prenup', ['name' => 'Amethyst Package', 'tier' => 'Prenup Only', 'price' => 7999,
        'features' => ['Prenup Photoshoot', 'All Enhanced Soft Copies (via link)'],
        'addons' => ['Studio, per hour — +₱1,000', 'Makeup at our studio — +₱300']]);

    // Debut
    $add('event-debut', 'debut', ['name' => 'Gen Beta', 'tier' => 'Pre-Debut Photo & Video + On-the-Day', 'price' => 36499,
        'features' => ['Pre-Debut Photoshoot', 'Pre-Debut Video', 'On-the-Day Debut Photoshoot', '1 Plain Backdrop', 'Photo Highlights within 4 days', 'Video Highlights (SDE)', 'Full Video', '16GB Flashdrive'],
        'note' => $debutNote]);
    $add('event-debut', 'debut', ['name' => 'Gen Alpha', 'tier' => 'Pre-Debut Photo + On-the-Day', 'price' => 30499,
        'features' => ['Pre-Debut Photoshoot', 'On-the-Day Debut Photoshoot', '1 Plain Backdrop', 'Photo Highlights within 4 days', 'Video Highlights (SDE)', 'Full Video', '16GB Flashdrive'],
        'note' => $debutNote]);
    $add('event-debut', 'debut', ['name' => 'Gen Z', 'tier' => 'On-the-Day Only', 'price' => 27499,
        'features' => ['On-the-Day Debut Photoshoot', '1 Plain Backdrop', 'Photo Highlights within 4 days', 'Video Highlights (SDE)', 'Full Video', '16GB Flashdrive'],
        'note' => $debutNote]);

    return $s;
}

/** ASCII-only key for a name (used for the old service_prices table and section slugs). */
function pricing_slug(string $name): string
{
    $s = strtolower($name);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s);
    return trim($s, '-');
}

/* ═══════════════════════════════════════════════════════════════════════
 * Tables
 * ═══════════════════════════════════════════════════════════════════════ */

/** Create the tables if they don't exist yet, and fill them the first time. */
function pricing_ensure_tables(mysqli $conn): void
{
    static $done = false;
    if ($done) {
        return;
    }

    $conn->query("
        CREATE TABLE IF NOT EXISTS app_settings (
            setting_key   VARCHAR(64)  NOT NULL PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL,
            updated_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) DEFAULT CHARSET=utf8mb4
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS service_sections (
            id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            slug        VARCHAR(100) NOT NULL,
            title       VARCHAR(150) NOT NULL,
            subtitle    VARCHAR(255) NULL,
            category    VARCHAR(10)  NOT NULL DEFAULT 'studio',
            group_title VARCHAR(150) NULL,
            icon        VARCHAR(50)  NULL,
            notice      TEXT         NULL,
            sort_order  INT          NOT NULL DEFAULT 0,
            is_active   TINYINT(1)   NOT NULL DEFAULT 1,
            created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_service_sections_slug (slug)
        ) DEFAULT CHARSET=utf8mb4
    ");
    $conn->query("
        CREATE TABLE IF NOT EXISTS service_packages (
            id           INT UNSIGNED  NOT NULL AUTO_INCREMENT PRIMARY KEY,
            section_id   INT UNSIGNED  NOT NULL,
            name         VARCHAR(150)  NOT NULL,
            display_name VARCHAR(150)  NULL,
            booking_form VARCHAR(20)   NOT NULL DEFAULT 'studio',
            tier         VARCHAR(150)  NULL,
            description  TEXT          NULL,
            features     TEXT          NULL,
            addons       TEXT          NULL,
            note         TEXT          NULL,
            badge        VARCHAR(40)   NULL,
            price_label  VARCHAR(40)   NOT NULL DEFAULT 'Package Price',
            price        DECIMAL(10,2) NOT NULL,
            promo_price  DECIMAL(10,2) NULL,
            promo_starts DATE          NULL,
            promo_ends   DATE          NULL,
            show_from    DATE          NULL,
            show_until   DATE          NULL,
            is_active    TINYINT(1)    NOT NULL DEFAULT 1,
            sort_order   INT           NOT NULL DEFAULT 0,
            created_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_services_name (name),
            KEY idx_services_section (section_id)
        ) DEFAULT CHARSET=utf8mb4
    ");

    $done = true;

    // Fill the tables with the original services once. The flag (rather than
    // "is the table empty?") means a half-finished first run is simply
    // completed next time, and an admin deleting every service later doesn't
    // bring the defaults back.
    $flag = $conn->query("SELECT setting_value FROM app_settings WHERE setting_key = 'services_seeded' LIMIT 1")->fetch_assoc();
    if (!$flag) {
        pricing_seed($conn);
        $conn->query("INSERT IGNORE INTO app_settings (setting_key, setting_value) VALUES ('services_seeded', '1')");
    }
}

/** Fill the tables with the original services (runs once, on an empty table). */
function pricing_seed(mysqli $conn): void
{
    // Keep prices an admin already changed on the old Pricing page.
    $oldPrices = [];
    try {
        $res = $conn->query("SHOW TABLES LIKE 'service_prices'");
        if ($res && $res->num_rows > 0) {
            $r = $conn->query("SELECT service_key, price FROM service_prices");
            while ($row = $r->fetch_assoc()) {
                $oldPrices[$row['service_key']] = (float) $row['price'];
            }
        }
    } catch (Throwable $e) {
        error_log('Pricing seed: could not read service_prices: ' . $e->getMessage());
    }

    $conn->begin_transaction();
    try {
        $secStmt = $conn->prepare("
            INSERT IGNORE INTO service_sections (slug, title, subtitle, category, group_title, icon, notice, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        foreach (pricing_seed_sections() as $slug => $sec) {
            $secStmt->bind_param('sssssssi', $slug, $sec['title'], $sec['subtitle'], $sec['category'],
                $sec['group_title'], $sec['icon'], $sec['notice'], $sec['sort_order']);
            $secStmt->execute();
        }

        $ids = [];
        $r = $conn->query("SELECT id, slug FROM service_sections");
        while ($row = $r->fetch_assoc()) {
            $ids[$row['slug']] = (int) $row['id'];
        }

        $svcStmt = $conn->prepare("
            INSERT IGNORE INTO service_packages
                (section_id, name, display_name, booking_form, tier, description, features, addons,
                 note, badge, price_label, price, sort_order)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $order = 0;
        foreach (pricing_seed_services() as $svc) {
            $order += 10;
            $sectionId = $ids[$svc['section']];
            $features  = $svc['features'] ? implode("\n", $svc['features']) : null;
            $addons    = $svc['addons'] ? implode("\n", $svc['addons']) : null;
            $slug      = pricing_slug($svc['name']);
            $price     = isset($oldPrices[$slug]) ? $oldPrices[$slug] : (float) $svc['price'];
            $svcStmt->bind_param('issssssssssdi', $sectionId, $svc['name'], $svc['display_name'],
                $svc['booking_form'], $svc['tier'], $svc['description'], $features, $addons,
                $svc['note'], $svc['badge'], $svc['price_label'], $price, $order);
            $svcStmt->execute();
        }
        $conn->commit();
    } catch (Throwable $e) {
        $conn->rollback();
        error_log('Pricing seed failed: ' . $e->getMessage());
        throw $e;
    }
}

/* ═══════════════════════════════════════════════════════════════════════
 * Reading
 * ═══════════════════════════════════════════════════════════════════════ */

/** Turn one DB row into the array the pages use, with promo/visibility worked out. */
function pricing_hydrate_service(array $row, ?string $today = null): array
{
    $today = $today ?? date('Y-m-d');

    $promoActive = $row['promo_price'] !== null
        && ($row['promo_starts'] === null || $today >= $row['promo_starts'])
        && ($row['promo_ends']   === null || $today <= $row['promo_ends']);

    $inWindow = ($row['show_from'] === null || $today >= $row['show_from'])
        && ($row['show_until'] === null || $today <= $row['show_until']);

    $lines = function ($text): array {
        if ($text === null || trim($text) === '') {
            return [];
        }
        return array_values(array_filter(array_map('trim', preg_split('/\R/', $text)), 'strlen'));
    };

    return [
        'id'            => (int) $row['id'],
        'section_id'    => (int) $row['section_id'],
        'name'          => $row['name'],
        'display_name'  => ($row['display_name'] !== null && $row['display_name'] !== '') ? $row['display_name'] : $row['name'],
        'booking_form'  => $row['booking_form'],
        'category'      => service_form_category($row['booking_form']),
        'tier'          => $row['tier'],
        'description'   => $row['description'],
        'features'      => $lines($row['features']),
        'addons'        => $lines($row['addons']),
        'note'          => $row['note'],
        'badge'         => $row['badge'],
        'price_label'   => $row['price_label'] ?: 'Package Price',
        'regular_price' => (float) $row['price'],
        'promo_price'   => $row['promo_price'] !== null ? (float) $row['promo_price'] : null,
        'promo_starts'  => $row['promo_starts'],
        'promo_ends'    => $row['promo_ends'],
        'promo_active'  => $promoActive,
        'price'         => $promoActive ? (float) $row['promo_price'] : (float) $row['price'],
        'show_from'     => $row['show_from'],
        'show_until'    => $row['show_until'],
        'is_active'     => (bool) $row['is_active'],
        'sort_order'    => (int) $row['sort_order'],
        'bookable'      => (bool) $row['is_active'] && $inWindow,
        'group'         => $row['section_title'] ?? '',
    ];
}

/**
 * Every service (including hidden ones), ordered as on the Services page.
 * Returns name => service array (see pricing_hydrate_service).
 */
function get_all_services(mysqli $conn): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    pricing_ensure_tables($conn);
    $res = $conn->query("
        SELECT s.*, sec.title AS section_title, sec.is_active AS section_active
        FROM service_packages s
        JOIN service_sections sec ON sec.id = s.section_id
        ORDER BY sec.category DESC, sec.sort_order, sec.id, s.sort_order, s.id
    ");
    $out = [];
    while ($row = $res->fetch_assoc()) {
        $svc = pricing_hydrate_service($row);
        if (!(int) $row['section_active']) {
            $svc['bookable'] = false;   // a hidden section hides its services too
        }
        $out[$svc['name']] = $svc;
    }
    return $cache = $out;
}

/** All sections, ordered. Returns id => section array. */
function get_service_sections(mysqli $conn): array
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }
    pricing_ensure_tables($conn);
    $res = $conn->query("SELECT * FROM service_sections ORDER BY category DESC, sort_order, id");
    $out = [];
    while ($row = $res->fetch_assoc()) {
        $row['id']         = (int) $row['id'];
        $row['sort_order'] = (int) $row['sort_order'];
        $row['is_active']  = (bool) $row['is_active'];
        $out[$row['id']]   = $row;
    }
    return $cache = $out;
}

/**
 * Bookable services only, with their CURRENT price (promo price while a promo
 * is running). Kept for book.php / process_booking.php.
 * Returns name => service array (has 'price', 'category', 'booking_form', ...).
 */
function get_service_prices(mysqli $conn): array
{
    return array_filter(get_all_services($conn), fn($s) => $s['bookable']);
}

/** Current price of one bookable service, or null if it isn't bookable. */
function get_service_price(mysqli $conn, string $name): ?float
{
    $all = get_service_prices($conn);
    return isset($all[$name]) ? $all[$name]['price'] : null;
}

/** Current extra-person rate (₱ per person beyond the free limit). */
function get_extra_person_rate(mysqli $conn): float
{
    static $rate = null;
    if ($rate !== null) {
        return $rate;
    }
    $rate = (float) PRICING_DEFAULT_EXTRA_PERSON_RATE;
    try {
        pricing_ensure_tables($conn);
        $stmt = $conn->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'extra_person_rate' LIMIT 1");
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        if ($row && is_numeric($row['setting_value'])) {
            $rate = (float) $row['setting_value'];
        }
    } catch (Throwable $e) {
        error_log('Pricing: could not read extra_person_rate: ' . $e->getMessage());
    }
    return $rate;
}

/** Save the extra-person rate (admin only — caller must check auth + CSRF). */
function save_extra_person_rate(mysqli $conn, float $rate): void
{
    pricing_ensure_tables($conn);
    $value = (string) $rate;
    $stmt  = $conn->prepare("
        INSERT INTO app_settings (setting_key, setting_value) VALUES ('extra_person_rate', ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    $stmt->bind_param('s', $value);
    $stmt->execute();
}

/** Replace {pax_limit} and {extra_rate} in a section notice. */
function pricing_fill_notice(string $text, float $extraRate): string
{
    return strtr($text, [
        '{pax_limit}'  => (string) PRICING_FREE_PAX_LIMIT,
        '{extra_rate}' => pricing_peso($extraRate),
    ]);
}

/** Format a peso amount without pointless ".00" (₱100, ₱150.50). */
function pricing_peso(float $amount): string
{
    $decimals = (floor($amount) == $amount) ? 0 : 2;
    return '₱' . number_format($amount, $decimals);
}
