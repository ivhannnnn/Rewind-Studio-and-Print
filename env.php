<?php
/**
 * Reads settings from a .env file, so passwords stay out of the code.
 * config.php calls load_env() with the path, then env_or() for each setting.
 * A real environment variable wins over the file.
 */
function load_env(string $path): void
{
    if (!is_readable($path)) {
        // Never print the path to visitors; the log says what is wrong.
        error_log("load_env: cannot read $path");
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        if (!preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=\s*(.*?)\s*$/', $line, $m)) {
            continue; // comments and anything that is not NAME=value
        }
        $value = $m[2];
        if (preg_match('/^(["\'])(.*)\1$/', $value, $quoted)) {
            $value = $quoted[2];
        }
        $GLOBALS['RSP_ENV'][$m[1]] = $value;
    }
}

if (!function_exists('env_or')) {
    function env_or(string $key, string $default): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            $value = $GLOBALS['RSP_ENV'][$key] ?? '';
        }
        return $value === '' ? $default : $value;
    }
}
