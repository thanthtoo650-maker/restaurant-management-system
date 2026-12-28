<?php
session_start();
require_once "../config/database.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (!in_array($_SESSION["role"] ?? "", ["ADMIN", "SUPER_ADMIN"], true)) {
    die("Access Denied");
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

$error = "";
$staffId = (int)($_GET["id"] ?? $_POST["staff_id"] ?? 0);

if ($staffId <= 0) {
    die("Invalid staff ID.");
}

// Get staff account. Only COUNTER, KITCHEN and WAITER can be edited.
$stmt = $conn->prepare("
    SELECT u.id, u.name, u.email, u.status, r.role_name
    FROM users u
    INNER JOIN user_roles ur ON ur.user_id = u.id
    INNER JOIN roles r ON r.id = ur.role_id
    WHERE u.id = ?
    AND r.role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
    LIMIT 1
");
$stmt->bind_param("i", $staffId);
$stmt->execute();

$staff = $stmt->get_result()->fetch_assoc();

if (!$staff) {
    die("Staff account not found.");
}

// CSRF token
if (empty($_SESSION["staff_edit_csrf"])) {
    $_SESSION["staff_edit_csrf"] = bin2hex(random_bytes(32));
}

// Update staff account
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $name = trim($_POST["name"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $password = $_POST["password"] ?? "";
    $confirmPassword = $_POST["confirm_password"] ?? "";
    $csrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["staff_edit_csrf"], $csrf)) {
        $error = "Invalid security token. Please refresh the page.";
    } elseif ($name === "" || $email === "") {
        $error = "Name and email are required.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Invalid email address.";
    } elseif ($password !== "" && strlen($password) < 8) {
        $error = "Password must contain at least 8 characters.";
    } elseif ($password !== "" && $password !== $confirmPassword) {
        $error = "Password confirmation does not match.";
    } else {

        // Check duplicate email excluding current staff
        $checkEmail = $conn->prepare("
            SELECT id FROM users
            WHERE email = ? AND id != ?
            LIMIT 1
        ");
        $checkEmail->bind_param("si", $email, $staffId);
        $checkEmail->execute();

        if ($checkEmail->get_result()->num_rows > 0) {
            $error = "This email address is already used by another account.";
        } else {

            try {
                if ($password !== "") {

                    $hashedPassword = password_hash(
                        $password,
                        PASSWORD_DEFAULT
                    );

                    $update = $conn->prepare("
                        UPDATE users
                        SET name = ?, email = ?, password = ?
                        WHERE id = ?
                    ");
                    $update->bind_param(
                        "sssi",
                        $name,
                        $email,
                        $hashedPassword,
                        $staffId
                    );

                } else {

                    $update = $conn->prepare("
                        UPDATE users
                        SET name = ?, email = ?
                        WHERE id = ?
                    ");
                    $update->bind_param(
                        "ssi",
                        $name,
                        $email,
                        $staffId
                    );
                }

                $update->execute();

                header("Location: staff.php?edit_success=1");
                exit;

            } catch (Throwable $e) {
                error_log("STAFF_EDIT_ERROR: " . $e->getMessage());
                $error = "Unable to update staff account. Please try again.";
            }
        }
    }

    // Keep submitted name and email on the form after validation error
    $staff["name"] = $name;
    $staff["email"] = $email;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Edit Staff Account | Restaurant</title>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: "Segoe UI", Arial, sans-serif;
    background: #f4f6fb;
    color: #202b3c;
}

.container {
    max-width: 760px;
    margin: 50px auto;
    padding: 20px;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 25px;
}

.header h1 {
    font-size: 25px;
    color: #1d293d;
}

.header p {
    margin-top: 7px;
    color: #8290a4;
    font-size: 13px;
}

.back-btn {
    text-decoration: none;
    color: #3156a3;
    background: white;
    border: 1px solid #e1e7f0;
    padding: 11px 16px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 600;
    white-space: nowrap;
}

.panel {
    background: white;
    border: 1px solid #e9edf4;
    border-radius: 13px;
    padding: 30px;
    box-shadow: 0 3px 12px rgba(20,40,80,.035);
}

.role {
    display: inline-block;
    padding: 7px 13px;
    border-radius: 20px;
    background: #e9eaff;
    color: #5654b5;
    font-size: 11px;
    font-weight: 800;
    margin-bottom: 25px;
}

.form-group {
    margin-bottom: 20px;
}

label {
    display: block;
    font-size: 13px;
    font-weight: 700;
    color: #526078;
    margin-bottom: 9px;
}

input {
    width: 100%;
    height: 46px;
    border: 1px solid #dfe5ee;
    background: #fbfcfe;
    border-radius: 8px;
    padding: 0 13px;
    font-size: 14px;
    outline: none;
}

input:focus {
    border-color: #5278d5;
    box-shadow: 0 0 0 3px rgba(82,120,213,.10);
}

.help {
    color: #8290a4;
    font-size: 12px;
    margin-top: 7px;
}

.alert {
    padding: 14px 17px;
    border-radius: 9px;
    margin-bottom: 20px;
    font-size: 13px;
}

.error {
    background: #fff0ef;
    color: #bd3838;
    border: 1px solid #ffd0cc;
}

.buttons {
    display: flex;
    justify-content: flex-end;
    gap: 10px;
    margin-top: 25px;
}

.cancel-btn {
    text-decoration: none;
    color: #526078;
    background: #eef1f6;
    padding: 13px 20px;
    border-radius: 8px;
    font-size: 13px;
    font-weight: 700;
}

.save-btn {
    background: #3156a3;
    color: white;
    border: none;
    border-radius: 8px;
    padding: 13px 23px;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
}

.save-btn:hover {
    background: #244483;
}

@media(max-width: 600px) {
    .container {
        margin: 20px auto;
    }

    .header {
        align-items: flex-start;
        flex-direction: column;
    }

    .panel {
        padding: 20px;
    }
}
</style>
</head>

<body>

<div class="container">

    <div class="header">
        <div>
            <h1>Edit Staff Account</h1>
            <p>Update staff name, email and password.</p>
        </div>

        <a href="staff.php" class="back-btn">
            ← Back to Staff
        </a>
    </div>

    <div class="panel">

        <span class="role">
            <?= e($staff["role_name"]) ?>
        </span>

        <?php if ($error): ?>
            <div class="alert error">
                ⚠ <?= e($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" autocomplete="off">

            <input type="hidden" name="staff_id"
                   value="<?= (int)$staff["id"] ?>">

            <input type="hidden" name="csrf_token"
                   value="<?= e($_SESSION["staff_edit_csrf"]) ?>">

            <div class="form-group">
                <label>Staff Name</label>
                <input type="text"
                       name="name"
                       value="<?= e($staff["name"]) ?>"
                       required>
            </div>

            <div class="form-group">
                <label>Email Address</label>
                <input type="email"
                       name="email"
                       value="<?= e($staff["email"]) ?>"
                       required>
            </div>

            <div class="form-group">
                <label>New Password</label>
                <input type="password"
                       name="password"
                       minlength="8"
                       placeholder="Leave blank to keep current password">
                <p class="help">
                    Password အသစ်မပြောင်းလိုပါက အလွတ်ထားပါ။
                    ပြောင်းမည်ဆိုလျှင် အနည်းဆုံး 8 characters ရှိရပါမည်။
                </p>
            </div>

            <div class="form-group">
                <label>Confirm New Password</label>
                <input type="password"
                       name="confirm_password"
                       minlength="8"
                       placeholder="Enter new password again">
            </div>

            <div class="buttons">
                <a href="staff.php" class="cancel-btn">
                    Cancel
                </a>

                <button type="submit" class="save-btn">
                    Save Changes
                </button>
            </div>

        </form>

    </div>

</div>

</body>
</html>
