
<?php
session_start();

require_once "../../config/database.php";

// Check Login
if (!isset($_SESSION["user_id"])) {
    header("Location: ../../auth/login.php");
    exit;
}

// Check Admin Role
if (!in_array($_SESSION["role"], ["ADMIN", "SUPER_ADMIN"])) {
    die("Access Denied!");
}

$branchId = 1;
$error = "";
$success = "";

$tableNumber = "";
$capacity = 4;

// CSRF Token
if (empty($_SESSION["table_csrf"])) {
    $_SESSION["table_csrf"] = bin2hex(random_bytes(32));
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["table_csrf"], $token)) {
        $error = "Invalid request. Please try again.";
    } else {

        $tableNumber = trim($_POST["table_number"] ?? "");
        $capacity = filter_input(
            INPUT_POST,
            "capacity",
            FILTER_VALIDATE_INT
        );

        if ($tableNumber === "") {
            $error = "Please enter table number.";
        } elseif (strlen($tableNumber) > 20) {
            $error = "Table number must not exceed 20 characters.";
        } elseif ($capacity === false || $capacity === null || $capacity < 1 || $capacity > 50) {
            $error = "Capacity must be between 1 and 50.";
        } else {

            // Check duplicate table number
            $check = $conn->prepare("
                SELECT id
                FROM restaurant_tables
                WHERE branch_id = ?
                AND table_number = ?
                LIMIT 1
            ");

            $check->bind_param("is", $branchId, $tableNumber);
            $check->execute();

            if ($check->get_result()->num_rows > 0) {

                $error = "This table number already exists.";

            } else {

                // Insert new table
                $insert = $conn->prepare("
                    INSERT INTO restaurant_tables
                    (branch_id, table_number, capacity, status)
                    VALUES (?, ?, ?, 'AVAILABLE')
                ");

                $insert->bind_param(
                    "isi",
                    $branchId,
                    $tableNumber,
                    $capacity
                );

                if ($insert->execute()) {

                    unset($_SESSION["table_csrf"]);

                    $_SESSION["table_message"] = "New table added successfully.";
                    $_SESSION["table_message_type"] = "success";

                    header("Location: index.php");
                    exit;

                } else {
                    $error = "Failed to add table. Please try again.";
                }
            }
        }
    }
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Add New Table</title>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #f4f6fb;
    color: #263244;
}

.container {
    max-width: 700px;
    margin: 50px auto;
    padding: 0 20px;
}

.header {
    margin-bottom: 25px;
}

.header h1 {
    font-size: 27px;
    margin-bottom: 8px;
}

.header p {
    color: #7b8494;
    font-size: 14px;
}

.card {
    background: white;
    padding: 30px;
    border-radius: 13px;
    border: 1px solid #edf0f5;
    box-shadow: 0 4px 15px rgba(0,0,0,.04);
}

.form-group {
    margin-bottom: 22px;
}

label {
    display: block;
    font-weight: bold;
    font-size: 14px;
    margin-bottom: 9px;
}

input {
    width: 100%;
    padding: 13px;
    border: 1px solid #dce2eb;
    border-radius: 8px;
    font-size: 14px;
    outline: none;
}

input:focus {
    border-color: #2563eb;
}

small {
    display: block;
    color: #8791a1;
    margin-top: 7px;
    font-size: 12px;
}

.error {
    background: #fee2e2;
    color: #b91c1c;
    padding: 13px;
    border-radius: 8px;
    margin-bottom: 20px;
    font-size: 14px;
}

.info {
    background: #eff6ff;
    color: #1d4ed8;
    padding: 14px;
    border-radius: 8px;
    font-size: 13px;
    margin-bottom: 22px;
    line-height: 1.6;
}

.buttons {
    display: flex;
    gap: 10px;
    margin-top: 28px;
}

.btn {
    display: inline-block;
    padding: 12px 20px;
    border: none;
    border-radius: 8px;
    text-decoration: none;
    font-size: 14px;
    font-weight: bold;
    cursor: pointer;
}

.btn-primary {
    background: #2563eb;
    color: white;
}

.btn-secondary {
    background: #e8edf5;
    color: #344054;
}

@media(max-width: 500px) {
    .container {
        margin: 25px auto;
    }

    .card {
        padding: 20px;
    }
}
</style>
</head>

<body>

<div class="container">

    <div class="header">
        <h1>Add New Table</h1>
        <p>Create a new restaurant table.</p>
    </div>

    <div class="card">

        <div class="info">
            <strong>Restaurant:</strong> Main Branch (BR001)<br>
            New tables will automatically be assigned to this restaurant.
        </div>

        <?php if ($error !== ""): ?>
            <div class="error">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION["table_csrf"]) ?>"
            >

            <div class="form-group">
                <label>Table Number *</label>

                <input
                    type="text"
                    name="table_number"
                    placeholder="Example: 1"
                    maxlength="20"
                    value="<?= e($tableNumber) ?>"
                    required
                >

                <small>Enter a unique table number.</small>
            </div>

            <div class="form-group">
                <label>Seating Capacity *</label>

                <input
                    type="number"
                    name="capacity"
                    min="1"
                    max="50"
                    value="<?= e($capacity) ?>"
                    required
                >

                <small>Number of customers this table can accommodate.</small>
            </div>

            <div class="buttons">

                <button type="submit" class="btn btn-primary">
                    Save Table
                </button>

                <a href="index.php" class="btn btn-secondary">
                    Cancel
                </a>

            </div>

        </form>

    </div>

</div>

</body>
</html>
