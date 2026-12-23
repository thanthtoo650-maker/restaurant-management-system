
<?php
session_start();

echo "<h2>Customer Session Diagnostic</h2>";

echo "<p>PHP Session ID: " . htmlspecialchars(session_id()) . "</p>";

echo "<p>Session Save Path: " . htmlspecialchars(session_save_path()) . "</p>";

echo "<h3>Session Data</h3>";

echo "<pre>";
print_r($_SESSION);
echo "</pre>";

echo "<h3>Customer Cookie</h3>";

echo "<pre>";
echo htmlspecialchars(
    $_COOKIE["restaurant_customer_token"] ?? "Cookie Not Found"
);
echo "</pre>";
?>
