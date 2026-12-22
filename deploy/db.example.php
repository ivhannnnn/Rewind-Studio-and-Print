<?php
// Copy to db.php in the web root. Credentials come from config.php.
require_once __DIR__ . '/config.php';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {
    $conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME, DB_PORT);
} catch (mysqli_sql_exception $e) {
    error_log('DB connection failed: ' . $e->getMessage());
    if (PHP_SAPI === 'cli') {
        throw $e;
    }
    http_response_code(500);
    die(APP_DEBUG
        ? 'Connection failed: ' . $e->getMessage()
        : "We're experiencing a technical issue. Please try again shortly.");
}
