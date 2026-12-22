<?php
// Copy to config.php in the web root and fill in the values on the server.
// Never commit the real file. Shared hosting usually has no environment
// variables, so replace the second argument of env_or() instead.
if (defined('RSP_CONFIG_LOADED')) {
    return;
}
define('RSP_CONFIG_LOADED', true);

if (!function_exists('env_or')) {
    function env_or(string $key, string $default): string {
        $val = getenv($key);
        return ($val === false || $val === '') ? $default : $val;
    }
}

// Use 'production' on staging too, so errors are never shown to visitors.
define('APP_ENV', env_or('APP_ENV', 'production'));
define('APP_DEBUG', APP_ENV !== 'production');
define('APP_URL', env_or('APP_URL', ''));   // https://your-domain, no trailing slash

error_reporting(E_ALL);
ini_set('display_errors', APP_DEBUG ? '1' : '0');
ini_set('log_errors', '1');

define('DB_HOST', env_or('DB_HOST', 'localhost'));
define('DB_PORT', (int) env_or('DB_PORT', '3306'));
define('DB_USER', env_or('DB_USER', ''));
define('DB_PASS', env_or('DB_PASS', ''));
define('DB_NAME', env_or('DB_NAME', ''));

define('GOOGLE_CLIENT_ID',     env_or('GOOGLE_CLIENT_ID', 'YOUR_GOOGLE_CLIENT_ID_HERE'));
define('GOOGLE_CLIENT_SECRET', env_or('GOOGLE_CLIENT_SECRET', 'YOUR_GOOGLE_CLIENT_SECRET_HERE'));
define('GOOGLE_REDIRECT_URI',  env_or('GOOGLE_REDIRECT_URI', APP_URL . '/google_auth.php'));

define('SMTP_HOST',       env_or('SMTP_HOST', 'smtp.gmail.com'));
define('SMTP_USERNAME',   env_or('SMTP_USERNAME', 'your_email@gmail.com'));
define('SMTP_PASSWORD',   env_or('SMTP_PASSWORD', 'your_app_password'));
define('SMTP_PORT',       (int) env_or('SMTP_PORT', '587'));
define('SMTP_FROM_EMAIL', env_or('SMTP_FROM_EMAIL', 'noreply@rewindstudio.com'));
define('SMTP_FROM_NAME',  env_or('SMTP_FROM_NAME', 'Rewind Studio'));

// The chatbot stays off while the key is empty.
define('GEMINI_API_KEY', env_or('GEMINI_API_KEY', ''));
define('GEMINI_MODEL', env_or('GEMINI_MODEL', 'gemini-2.5-flash'));
define('CHATBOT_ENABLED', true);

// Needed to create an admin account. Empty means nobody can register one.
define('ADMIN_REGISTRATION_CODE', env_or('ADMIN_REGISTRATION_CODE', ''));

define('APP_IS_HTTPS',
    (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
);
