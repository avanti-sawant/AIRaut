<?php
require_once __DIR__ . '/app.php';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$host = (string) airaut_config('host', '');
$dbname = (string) airaut_config('dbname', '');
$username = (string) airaut_config('username', '');
$password = (string) airaut_config('password', '');

$serverName = $_SERVER['SERVER_NAME'] ?? '';
if ($host === '' && $dbname === '' && in_array($serverName, ['localhost', '127.0.0.1'], true)) {
    $host = '127.0.0.1';
    $dbname = 'airaut_dev';
    $username = 'root';
    $password = '';
}

if ($host === '' || $dbname === '' || $username === '') {
    error_log('AIraut: Database configuration is missing required values.');
    http_response_code(500);
    exit('Service temporarily unavailable.');
}

try {
    $conn = new mysqli($host, $username, $password, $dbname);
    $conn->set_charset('utf8mb4');
    // Token/code expiry times are written in UTC (gmdate), so NOW() must be UTC too.
    $conn->query("SET time_zone = '+00:00'");
} catch (mysqli_sql_exception $e) {
    error_log('AIraut database connection failed: ' . $e->getMessage());
    http_response_code(500);
    exit('Service temporarily unavailable.');
}

if (function_exists('end_session_if_account_inactive')) {
    end_session_if_account_inactive($conn);
}
