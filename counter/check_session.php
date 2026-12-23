
<?php
session_start();

header("Content-Type: text/plain; charset=UTF-8");

echo "========== LOGIN SESSION CHECK ==========\n\n";

echo "Session Status: " . session_status() . "\n";
echo "Session ID: " . session_id() . "\n\n";

echo "Relevant Session Values:\n";
echo "------------------------------------------\n";

$found = false;

foreach ($_SESSION as $key => $value) {

    if (preg_match(
        '/role|user|staff|admin|counter|login|auth/i',
        $key
    )) {

        $found = true;

        if (is_scalar($value) || $value === null) {
            echo $key . " = " . var_export($value, true) . "\n";
        } else {
            echo $key . " = [NON-SCALAR VALUE]\n";
        }
    }
}

if (!$found) {
    echo "No relevant session values found.\n";
}

echo "\n==========================================\n";
