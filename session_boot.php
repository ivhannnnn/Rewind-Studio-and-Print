<?php
/**
 * session_boot.php
 *
 * Central session-hardening bootstrap. Every page that needs a PHP session
 * should do:
 *
 *     require_once __DIR__ . '/session_boot.php';
 *
 * instead of calling session_start() directly.
 *
 * Why this exists: session_set_cookie_params() MUST run before
 * session_start(), so the correct pattern (Secure/HttpOnly/SameSite) was
 * being hand-copied into every login/auth-adjacent file. An audit found
 * over 30 pages that called session_start() directly with no hardening at
 * all — meaning the session cookie's actual attributes on those requests
 * depended on whichever page the browser happened to hit first, since
 * PHP's session cookie params are a per-request ini setting, not something
 * that sticks once set. Centralizing it here means there's exactly one
 * place to get this right, and every page automatically gets it.
 *
 * Safe to require_once from multiple places (e.g. a page that requires
 * this AND later happens to be required again indirectly) — the
 * session_status() guard means it only ever configures + starts the
 * session once per request.
 *
 * Also sends two baseline security headers on every page that requires
 * this file. Previously these were hand-copied into about a third of the
 * pages that render HTML or JSON (admin_bookings.php, save_message.php,
 * etc.) and simply missing from the rest (dashboard.php, index.php,
 * booking_status.php, admin_dashboard.php, login pages, ...). Both
 * headers are safe defaults with no behavioral downside for this site:
 *   X-Frame-Options: DENY        — stops the site being framed for clickjacking
 *   X-Content-Type-Options: nosniff — stops the browser guessing content-types
 * A specific page can still add page-specific headers (Content-Type,
 * Cache-Control, etc.) after requiring this file as normal.
 */

header("X-Frame-Options: DENY");
header("X-Content-Type-Options: nosniff");

if (session_status() === PHP_SESSION_NONE) {
    require_once __DIR__ . '/config.php';

    session_set_cookie_params([
        'lifetime' => 0,           // expires when the browser closes
        'path'     => '/',
        'httponly' => true,        // JS cannot read the session cookie
        'samesite' => 'Strict',    // blocks the cookie being sent on cross-site requests
        'secure'   => defined('APP_IS_HTTPS')
            ? APP_IS_HTTPS
            : (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off'), // safe fallback if config.php's constant is ever missing
    ]);

    session_start();
}