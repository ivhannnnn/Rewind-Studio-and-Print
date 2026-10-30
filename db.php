
<?php
require_once __DIR__ . '/config.php';

// Make mysqli throw exceptions for database errors
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$servername = "localhost";
$username   = "ivhan";
$password   = "060405";
$dbname     = "Rewind_studio";

$conn = new mysqli($servername, $username, $password, $dbname);

if ($conn->connect_error) {
    // Don't leak DB internals to visitors in production
    if (APP_DEBUG) {
        die("Connection failed: " . $conn->connect_error);
    } else {
        error_log("DB connection failed: " . $conn->connect_error);
        die("We're experiencing a technical issue. Please try again shortly.");
    }
}
?>

