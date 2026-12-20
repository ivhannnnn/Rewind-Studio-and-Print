<?php
/**
 * security_headers.php — baseline browser-protection headers, sent from PHP.
 *
 * The same headers are also set site-wide in .htaccess (mod_headers), which
 * covers static files (CSS, JS, images) and error pages too. This file is the
 * fallback for hosts that ignore or strip .htaccess headers, so every PHP page
 * that requires session_boot.php (or this file directly) still sends them.
 *
 * Keep the values here in sync with .htaccess.
 *
 *   X-Frame-Options / frame-ancestors  — nothing may frame the site (clickjacking).
 *                                        DENY matches what the admin and chat
 *                                        pages already sent; no page frames
 *                                        another page of this site.
 *   X-Content-Type-Options: nosniff    — no MIME-type guessing.
 *   Referrer-Policy                    — send only the origin to other sites.
 *   Permissions-Policy                 — turn off browser features the site
 *                                        never uses (camera, mic, location...).
 *   Strict-Transport-Security          — only over HTTPS (browsers ignore it on
 *                                        HTTP anyway). No includeSubDomains or
 *                                        preload, so a lapsed certificate on a
 *                                        subdomain can't lock visitors out.
 *
 * The CSP is deliberately only `frame-ancestors`: the pages use inline
 * <script>/<style> blocks, inline event handlers and assets from
 * cdnjs.cloudflare.com, fonts.googleapis.com and fonts.gstatic.com, so a
 * script/style-restricting CSP would break pages without a larger refactor.
 *
 * Safe to require more than once; headers are only sent if output hasn't
 * started yet.
 */

if (!function_exists('rsp_send_security_headers')) {
    function rsp_send_security_headers(): void
    {
        if (headers_sent()) {
            return;
        }

        header("X-Frame-Options: DENY");
        header("Content-Security-Policy: frame-ancestors 'none'");
        header("X-Content-Type-Options: nosniff");
        header("Referrer-Policy: strict-origin-when-cross-origin");
        header("Permissions-Policy: camera=(), microphone=(), geolocation=(), payment=(), usb=()");

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        if ($isHttps) {
            header("Strict-Transport-Security: max-age=31536000");
        }
    }
}

rsp_send_security_headers();
