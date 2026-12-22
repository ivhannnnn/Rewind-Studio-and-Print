<?php
/**
 * contact_cookie_helpers.php
 *
 * The public Customer Service widget lets anonymous (not-logged-in)
 * visitors see replies to their own contact_messages rows later, without
 * an account. That "which rows are mine?" question is answered by the
 * rsp_contact_ids cookie.
 *
 * SECURITY FIX: previously that cookie just held a plain comma-separated
 * list of contact_messages.id values (e.g. "41,39,22"), which are
 * sequential auto-increment integers. Because the cookie was never signed,
 * anyone could open devtools and set
 *   document.cookie = "rsp_contact_ids=1,2,3,4,5,...,9999"
 * and contact_updates.php (the polling endpoint) — and contact.php itself
 * for anonymous visitors — would happily return every matching thread,
 * including replies, for every one of those IDs. That's a full IDOR: any
 * visitor to the public homepage could read every other visitor's
 * customer-service conversation.
 *
 * Fix: the cookie value is now signed with an HMAC using a server-side
 * secret. The ID list can still be read by the visitor (it's not
 * confidential — it's just row numbers), but it can no longer be *edited*
 * or *extended*, because any tampering invalidates the signature and the
 * whole cookie is treated as empty.
 *
 * This does NOT need a real login/account system — it just stops a
 * visitor from claiming ownership of rows they were never actually handed
 * an ID for.
 */

/*
 * RSP_COOKIE_SECRET must be defined in config.php (which is NOT checked
 * into version control) — generate a real value for production with:
 *   php -r "echo bin2hex(random_bytes(32));"
 *
 * SECURITY FIX: this used to fall back to a hardcoded secret if
 * config.php hadn't defined one yet. A hardcoded secret sitting in the
 * repo/zip is not a secret at all — anyone with the source could forge
 * signed rsp_contact_ids cookies and read other visitors' contact-form
 * threads, defeating the whole point of signing them.
 *
 * Instead: if the real secret isn't configured, fail SAFE, not open. The
 * "remember my thread so I can see replies later" convenience feature is
 * simply disabled (every cookie is treated as invalid/empty) until
 * config.php is fixed — the contact form itself still works fine. This is
 * logged so it gets noticed and fixed rather than silently trusting a
 * known value.
 */
if (!defined('RSP_COOKIE_SECRET') && function_exists('env_or') && strlen(env_or('RSP_COOKIE_SECRET', '')) >= 32) {
    define('RSP_COOKIE_SECRET', env_or('RSP_COOKIE_SECRET', ''));   // from .env
}
if (!defined('RSP_COOKIE_SECRET')) {
    if (!defined('RSP_COOKIE_SECRET_MISSING')) {
        define('RSP_COOKIE_SECRET_MISSING', true);
        error_log('contact_cookie_helpers.php: RSP_COOKIE_SECRET is not defined in config.php — the "see my contact replies later" cookie feature is disabled until this is fixed. Generate a value with: php -r "echo bin2hex(random_bytes(32));"');
    }
}

/**
 * Turn a list of contact_messages IDs into a signed cookie value.
 * Format: "id1,id2,id3|hmac"
 */
function rsp_sign_contact_ids(array $ids): string {
    // Fail safe: without a real secret we cannot sign anything trustworthy,
    // so don't hand back a value that looks signed. Callers get an empty
    // cookie value and the convenience feature simply no-ops.
    if (!defined('RSP_COOKIE_SECRET')) {
        return '';
    }

    $clean = array_values(array_unique(array_filter(
        array_map('intval', $ids),
        fn($i) => $i > 0
    )));
    sort($clean, SORT_NUMERIC);

    $csv = implode(',', $clean);
    $mac = hash_hmac('sha256', $csv, RSP_COOKIE_SECRET);

    return $csv . '|' . $mac;
}

/**
 * Verify a cookie value produced by rsp_sign_contact_ids() and return the
 * validated list of IDs. Returns [] for a missing, malformed, or tampered
 * cookie — never trusts an unsigned or mismatched value.
 */
function rsp_verify_contact_ids(?string $cookieVal): array {
    // Fail safe: with no real secret configured, we have no way to tell a
    // legitimately-signed cookie from a forged one, so trust nothing.
    if (!defined('RSP_COOKIE_SECRET')) {
        return [];
    }

    if (!$cookieVal || !str_contains($cookieVal, '|')) {
        return [];
    }

    [$csv, $mac] = explode('|', $cookieVal, 2);

    $expectedMac = hash_hmac('sha256', $csv, RSP_COOKIE_SECRET);
    if (!hash_equals($expectedMac, $mac)) {
        return []; // tampered or forged — do not trust any IDs in it
    }

    if ($csv === '') {
        return [];
    }

    return array_values(array_unique(array_filter(
        array_map('intval', explode(',', $csv)),
        fn($i) => $i > 0
    )));
}

/**
 * Set the signed rsp_contact_ids cookie for this visitor.
 */
function rsp_set_contact_cookie(array $ids): void {
    $value = rsp_sign_contact_ids($ids);
    setcookie('rsp_contact_ids', $value, [
        'expires'  => time() + 60 * 60 * 24 * 180,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,   // JS never needs to read this cookie itself
        'samesite' => 'Lax',
    ]);
}