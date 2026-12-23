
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

// Validate Table ID
$tableId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$tableId || $tableId <= 0) {
    header("Location: index.php");
    exit;
}

// Get Existing Table
$stmt = $conn->prepare("
    SELECT id, table_number, capacity, status
    FROM restaurant_tables
    WHERE id = ? AND branch_id = ?
    LIMIT 1
");

$stmt->bind_param("ii", $tableId, $branchId);
$stmt->execute();

$table = $stmt->get_result()->fetch_assoc();

if (!$table) {
    header("Location: index.php");
    exit;
}

$tableNumber = $table["table_number"];
$capacity = (int)$table["capacity"];
$status = $table["status"];

// CSRF Token
if (empty($_SESSION["table_edit_csrf"])) {
    $_SESSION["table_edit_csrf"] = bin2hex(random_bytes(32));
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (
        !is_string($token) ||
        !hash_equals($_SESSION["table_edit_csrf"], $token)
    ) {
        $error = "Invalid request. Please try again.";

    } else {

        $tableNumber = trim($_POST["table_number"] ?? "");
        $capacityInput = filter_input(
            INPUT_POST,
            "capacity",
            FILTER_VALIDATE_INT
        );

        $newStatus = $_POST["status"] ?? "";

        if ($tableNumber === "") {
            $error = "Please enter table number.";

        } elseif (strlen($tableNumber) > 20) {
            $error = "Table number must not exceed 20 characters.";

        } elseif (
            $capacityInput === false ||
            $capacityInput === null ||
            $capacityInput < 1 ||
            $capacityInput > 50
        ) {
            $error = "Capacity must be between 1 and 50.";

        } elseif (!in_array(
            $newStatus,
            ["AVAILABLE", "OCCUPIED", "CLEANING"],
            true
        )) {
            $error = "Invalid table status.";

        } else {

            $capacity = $capacityInput;
            $status = $newStatus;

            // Check Duplicate Table Number
            $check = $conn->prepare("
                SELECT id
                FROM restaurant_tables
                WHERE branch_id = ?
                AND table_number = ?
                AND id != ?
                LIMIT 1
            ");

            $check->bind_param(
                "isi",
                $branchId,
                $tableNumber,
                $tableId
            );

            $check->execute();

            if ($check->get_result()->num_rows > 0) {

                $error = "This table number already exists.";

            } else {

                // Update Table
                $update = $conn->prepare("
                    UPDATE restaurant_tables
                    SET table_number = ?,
                        capacity = ?,
                        status = ?
                    WHERE id = ?
                    AND branch_id = ?
                ");

                $update->bind_param(
                    "sisii",
                    $tableNumber,
                    $capacity,
                    $status,
                    $tableId,
                    $branchId
                );

                if ($update->execute()) {

                    unset($_SESSION["table_edit_csrf"]);

                    $_SESSION["table_message"] =
                        "Table updated successfully.";

                    $_SESSION["table_message_type"] = "success";

                    header("Location: index.php");
                    exit;

                } else {
                    $error = "Failed to update table.";
                }
            }
        }
    }
}

function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        "UTF-8"
    );
}
?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Edit Table | Restaurant System</title>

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

input, select {
    width: 100%;
    padding: 13px;
    border: 1px solid #dce2eb;
    border-radius: 8px;
    font-size: 14px;
    outline: none;
    background: white;
}

input:focus, select:focus {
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
        <h1>Edit Table</h1>
        <p>Update restaurant table information.</p>
    </div>

    <div class="card">

        <?php if ($error !== ""): ?>
            <div class="error">
                <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($_SESSION["table_edit_csrf"]) ?>"
            >

            <div class="form-group">

                <label>Table Number *</label>

                <input
                    type="text"
                    name="table_number"
                    maxlength="20"
                    value="<?= e($tableNumber) ?>"
                    required
                >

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

                <small>Maximum seating capacity: 50 persons.</small>

            </div>

            <div class="form-group">

                <label>Table Status *</label>

                <select name="status" required>

                    <option value="AVAILABLE"
                        <?= $status === "AVAILABLE" ? "selected" : "" ?>>
                        Available
                    </option>

                    <option value="OCCUPIED"
                        <?= $status === "OCCUPIED" ? "selected" : "" ?>>
                        Occupied
                    </option>

                    <option value="CLEANING"
                        <?= $status === "CLEANING" ? "selected" : "" ?>>
                        Cleaning
                    </option>

                </select>

                <small>
                    Select the current condition of this table.
                </small>

            </div>

            <div class="buttons">

                <button type="submit" class="btn btn-primary">
                    Update Table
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
