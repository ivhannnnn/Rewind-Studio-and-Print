<?php
/**
 * logout.php — ends the user's session.
 *
 * Clears all session data, destroys the session, then starts a fresh one
 * just long enough to carry a "logged out" flash message to login.php
 * (which already reads $_SESSION['logout_success']).
 */
require_once __DIR__ . '/session_boot.php';

require_once __DIR__ . '/guest_cookie.php';
guest_cookie_set('');   // the next person on this computer must not get back in
setcookie('rsp_contact_ids', '', ['expires' => 1, 'path' => '/']);   // or read the messages sent from it

$_SESSION = [];

if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params['path'],
        $params['domain'],
        $params['secure'],
        $params['httponly']
    );
}

session_destroy();

session_start();
$_SESSION['logout_success'] = "You have been logged out successfully.";

header("Location: login.php");
exit();