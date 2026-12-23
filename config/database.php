
<?php

/*
|--------------------------------------------------------------------------
| Database Configuration
|--------------------------------------------------------------------------
| Supports both:
| 1. Local XAMPP
| 2. Railway MySQL
*/

date_default_timezone_set("Asia/Yangon");

// Read environment variables
$host = getenv("DB_HOST") ?: getenv("MYSQLHOST");
$port = getenv("DB_PORT") ?: getenv("MYSQLPORT") ?: 3306;
$username = getenv("DB_USER") ?: getenv("MYSQLUSER");
$password = getenv("DB_PASSWORD") ?: getenv("MYSQLPASSWORD");
$database = getenv("DB_NAME") ?: getenv("MYSQLDATABASE");

// Local XAMPP fallback
if (!$host) {
    $host = "localhost";
}

if (!$username) {
    $username = "root";
}

if ($password === false) {
    $password = "";
}

if (!$database) {
    $database = "restaurant_management";
}

// Connect to MySQL
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

try {

    $conn = new mysqli(
        $host,
        $username,
        $password,
        $database,
        (int)$port
    );

    $conn->set_charset("utf8mb4");

} catch (mysqli_sql_exception $e) {

    error_log("Database Connection Error: " . $e->getMessage());

    http_response_code(500);

    die("Database connection failed. Please check database configuration.");

}

?>
