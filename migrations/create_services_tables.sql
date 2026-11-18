-- Services & Pricing tables (used by pricing_helpers.php / admin_pricing.php).
-- You don't have to run this: pricing_helpers.php creates these tables and
-- fills them with the original services automatically the first time any
-- page loads. It's here for reference or if you prefer to create them by hand.

CREATE TABLE IF NOT EXISTS service_sections (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    slug        VARCHAR(100) NOT NULL,
    title       VARCHAR(150) NOT NULL,
    subtitle    VARCHAR(255) NULL,
    category    VARCHAR(10)  NOT NULL DEFAULT 'studio',   -- 'studio' or 'event' (which tab)
    group_title VARCHAR(150) NULL,                        -- events: accordion heading shared by sections
    icon        VARCHAR(50)  NULL,                        -- Font Awesome class, e.g. fa-heart
    notice      TEXT         NULL,                        -- supports {pax_limit} and {extra_rate}
    sort_order  INT          NOT NULL DEFAULT 0,
    is_active   TINYINT(1)   NOT NULL DEFAULT 1,
    created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_service_sections_slug (slug)
) DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS service_packages (
    id           INT UNSIGNED  NOT NULL AUTO_INCREMENT PRIMARY KEY,
    section_id   INT UNSIGNED  NOT NULL,
    name         VARCHAR(150)  NOT NULL,                  -- stored on bookings.service_name
    display_name VARCHAR(150)  NULL,
    booking_form VARCHAR(20)   NOT NULL DEFAULT 'studio', -- studio | studio_birthday | studio_rental | wedding | prenup | debut
    tier         VARCHAR(150)  NULL,
    description  TEXT          NULL,
    features     TEXT          NULL,                      -- one inclusion per line
    addons       TEXT          NULL,                      -- one add-on per line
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
) DEFAULT CHARSET=utf8mb4;
