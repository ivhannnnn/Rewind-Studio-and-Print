<?php
/**
 * Remembers which browser created a guest account. Guests have no password,
 * so knowing their email must not be enough to open their account. Without
 * the cookie they get back in through "Forgot Password", which emails a link.
 */
require_once __DIR__ . '/contact_cookie_helpers.php';   // RSP_COOKIE_SECRET

const GUEST_COOKIE = 'rsp_guest';

function guest_cookie_value(int $userId, string $email): string
{
    return defined('RSP_COOKIE_SECRET')
        ? hash_hmac('sha256', "guest|$userId|" . strtolower($email), RSP_COOKIE_SECRET)
        : '';
}

function guest_cookie_matches(int $userId, string $email): bool
{
    $expected = guest_cookie_value($userId, $email);
    $given    = $_COOKIE[GUEST_COOKIE] ?? '';
    return $expected !== '' && is_string($given) && hash_equals($expected, $given);
}

function guest_cookie_set(string $value): void
{
    setcookie(GUEST_COOKIE, $value, [
        'expires'  => $value === '' ? 1 : time() + 180 * 86400,
        'path'     => '/',
        'secure'   => APP_IS_HTTPS,
        'httponly' => true,
        'samesite' => 'Strict',
    ]);
}
