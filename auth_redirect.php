<?php
/**
 * auth_redirect.php
 *
 * "Send the visitor back to what they were doing after they log in."
 *
 * Flow:
 *   1. A visitor who is not logged in clicks "Book Appointment" for a service.
 *   2. book.php calls remember_post_login_redirect() with that exact URL
 *      (e.g. book.php?service=Gold%20Package&date=2026-11-02) and sends the
 *      visitor to login.php.
 *   3. Whichever way they sign in (password, Google, guest) the handler calls
 *      pop_post_login_redirect($fallback) and sends them there instead of the
 *      default page. Signing up first also works, because the saved target
 *      stays in the session until they log in.
 *
 * The target lives in the server-side session, not in a ?next= URL, so it
 * can't be tampered with, and it survives the round trip to Google.
 *
 * Only a short allowlist of internal pages is accepted, which prevents open
 * redirects (e.g. ?service=... being turned into a link to another site).
 */

require_once __DIR__ . '/session_boot.php';

const POST_LOGIN_REDIRECT_TTL = 1800; // 30 minutes

/** Pages a visitor may be sent back to after logging in. */
function post_login_allowed_pages(): array
{
    return ['book.php'];
}

/** True only for a relative link to an allowlisted page of this site. */
function is_safe_internal_redirect(string $url): bool
{
    if ($url === '' || strlen($url) > 500) return false;
    if (preg_match('/[\x00-\x1F\x7F\\\\]/', $url)) return false;   // control chars, backslash
    if (strpos($url, '//') !== false || strpos($url, ':') !== false) {
        // "//evil.com" or "https:", "javascript:" etc. A ':' inside the query
        // string is fine, so only reject it when it appears before any '?'.
        $beforeQuery = explode('?', $url, 2)[0];
        if (strpos($url, '//') !== false || strpos($beforeQuery, ':') !== false) return false;
    }
    $path = parse_url($url, PHP_URL_PATH);
    if ($path === null || $path === false) return false;
    // Compare the file name only: REQUEST_URI includes the site's folder when
    // it isn't hosted at the web root (e.g. /Rewind_Studio_And_Prints/book.php).
    return in_array(basename($path), post_login_allowed_pages(), true);
}

function remember_post_login_redirect(string $url): void
{
    if (!is_safe_internal_redirect($url)) return;
    $_SESSION['post_login_redirect'] = ['url' => $url, 'at' => time()];
}

/**
 * Returns the saved destination (and forgets it), or $default if there is
 * none, it expired, or it is no longer considered safe.
 */
function pop_post_login_redirect(string $default): string
{
    $saved = $_SESSION['post_login_redirect'] ?? null;
    unset($_SESSION['post_login_redirect']);

    if (
        is_array($saved)
        && isset($saved['url'], $saved['at'])
        && (time() - (int)$saved['at']) <= POST_LOGIN_REDIRECT_TTL
        && is_safe_internal_redirect((string)$saved['url'])
    ) {
        return (string)$saved['url'];
    }
    return $default;
}