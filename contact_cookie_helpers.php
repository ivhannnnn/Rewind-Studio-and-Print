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

if (!defined('RSP_COOKIE_SECRET')) {
    // TODO (Troy): move this into config.php (which already isn't checked
    // into version control) instead of leaving it here, and generate a
    // fresh random value for production with:
    //   php -r "echo bin2hex(random_bytes(32));"
    // Leaving a hardcoded fallback here only so the site doesn't hard-fail
    // if config.php hasn't been updated yet.
    define('RSP_COOKIE_SECRET', 'CHANGE_ME_' . 'a9f3c1e6b8d24f7091c5e3a2b6d8f104e7c9b1a3d5f2081c4e6a9b3d7f0182c5');
}

/**
 * Turn a list of contact_messages IDs into a signed cookie value.
 * Format: "id1,id2,id3|hmac"
 */
function rsp_sign_contact_ids(array $ids): string {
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