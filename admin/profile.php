<?php
session_start();

require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

// Check Login
if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

// Check Admin Role
if (!in_array($_SESSION["role"] ?? "", ["ADMIN", "SUPER_ADMIN"], true)) {
    die("Access Denied!");
}

$userId = (int)$_SESSION["user_id"];

$error = "";
$success = "";

// CSRF Token
if (empty($_SESSION["profile_csrf"])) {
    $_SESSION["profile_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["profile_csrf"];

// Get Current User
$stmt = $conn->prepare("
    SELECT id, name, email, password
    FROM users
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param("i", $userId);
$stmt->execute();

$user = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$user) {
    session_destroy();
    header("Location: ../auth/login.php");
    exit;
}

// Update Profile
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrfToken, $token)) {

        $error = "Invalid request. Please refresh and try again.";

    } else {

        $name = trim($_POST["name"] ?? "");
        $email = trim($_POST["email"] ?? "");

        $currentPassword = $_POST["current_password"] ?? "";
        $newPassword = $_POST["new_password"] ?? "";
        $confirmPassword = $_POST["confirm_password"] ?? "";

        // Validate Name
        if ($name === "") {

            $error = "Name is required.";

        } elseif (strlen($name) > 100) {

            $error = "Name must not exceed 100 characters.";

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {

            $error = "Please enter a valid email address.";

        } else {

            // Check duplicate email
            $checkStmt = $conn->prepare("
                SELECT id
                FROM users
                WHERE email = ?
                AND id != ?
                LIMIT 1
            ");

            $checkStmt->bind_param("si", $email, $userId);
            $checkStmt->execute();

            $emailExists = $checkStmt->get_result()->num_rows > 0;

            $checkStmt->close();

            if ($emailExists) {

                $error = "This email address is already used by another account.";

            } else {

                // Password change is optional
                if ($newPassword !== "") {

                    if (!password_verify($currentPassword, $user["password"])) {

                        $error = "Current password is incorrect.";

                    } elseif (strlen($newPassword) < 8) {

                        $error = "New password must be at least 8 characters.";

                    } elseif ($newPassword !== $confirmPassword) {

                        $error = "New password and confirmation do not match.";

                    }

                } elseif ($currentPassword !== "" || $confirmPassword !== "") {

                    $error = "Please enter a new password to change your password.";

                }

                if ($error === "") {

                    if ($newPassword !== "") {

                        $hashedPassword = password_hash(
                            $newPassword,
                            PASSWORD_DEFAULT
                        );

                        $updateStmt = $conn->prepare("
                            UPDATE users
                            SET name = ?, email = ?, password = ?
                            WHERE id = ?
                        ");

                        $updateStmt->bind_param(
                            "sssi",
                            $name,
                            $email,
                            $hashedPassword,
                            $userId
                        );

                    } else {

                        $updateStmt = $conn->prepare("
                            UPDATE users
                            SET name = ?, email = ?
                            WHERE id = ?
                        ");

                        $updateStmt->bind_param(
                            "ssi",
                            $name,
                            $email,
                            $userId
                        );
                    }

                    $updateStmt->execute();
                    $updateStmt->close();

                    // Update Session
                    $_SESSION["name"] = $name;
                    $_SESSION["email"] = $email;

                    // Refresh User Data
                    $user["name"] = $name;
                    $user["email"] = $email;

                    if ($newPassword !== "") {
                        $user["password"] = $hashedPassword;
                    }

                    $success = "Profile updated successfully!";
                }
            }
        }
    }
}

// Escape HTML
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

<title>My Profile | Restaurant Management</title>

<style>

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: "Segoe UI", Arial, sans-serif;
}

body {
    background: #f4f6fb;
    color: #202b3c;
}

.container {
    max-width: 850px;
    margin: 45px auto;
    padding: 20px;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 25px;
    flex-wrap: wrap;
}

.header h1 {
    font-size: 27px;
}

.header p {
    color: #8290a4;
    font-size: 13px;
    margin-top: 5px;
}

.back-btn {
    display: inline-block;
    padding: 11px 17px;
    background: #e8eef8;
    color: #29466d;
    border-radius: 7px;
    text-decoration: none;
    font-size: 14px;
    font-weight: bold;
}

.card {
    background: white;
    border-radius: 14px;
    padding: 30px;
    box-shadow: 0 3px 15px rgba(20,40,80,.05);
}

.section-title {
    font-size: 18px;
    margin-bottom: 22px;
}

.form-group {
    margin-bottom: 20px;
}

label {
    display: block;
    font-size: 14px;
    font-weight: 600;
    margin-bottom: 8px;
}

input {
    width: 100%;
    padding: 13px;
    border: 1px solid #dce2ec;
    border-radius: 7px;
    font-size: 14px;
    outline: none;
}

input:focus {
    border-color: #2563eb;
}

.password-note {
    color: #8290a4;
    font-size: 12px;
    margin-top: 6px;
}

.divider {
    border: 0;
    border-top: 1px solid #edf0f5;
    margin: 30px 0;
}

.alert {
    padding: 14px;
    border-radius: 8px;
    margin-bottom: 20px;
    font-size: 14px;
    font-weight: 600;
}

.success {
    background: #dcfce7;
    color: #166534;
}

.error {
    background: #fee2e2;
    color: #991b1b;
}

.save-btn {
    background: #2563eb;
    color: white;
    border: none;
    border-radius: 7px;
    padding: 13px 23px;
    font-size: 14px;
    font-weight: bold;
    cursor: pointer;
}

.save-btn:hover {
    background: #1d4ed8;
}

@media(max-width: 550px) {
    .container {
        margin: 15px auto;
    }

    .card {
        padding: 20px;
    }

    .header h1 {
        font-size: 23px;
    }
}

</style>

</head>

<body>

<div class="container">

    <div class="header">

        <div>
            <h1>My Profile</h1>
            <p>Manage your administrator account information.</p>
        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>

    </div>

    <div class="card">

        <?php if ($success !== ""): ?>

            <div class="alert success">
                <?= e($success) ?>
            </div>

        <?php endif; ?>

        <?php if ($error !== ""): ?>

            <div class="alert error">
                <?= e($error) ?>
            </div>

        <?php endif; ?>

        <form method="POST">

            <input
                type="hidden"
                name="csrf_token"
                value="<?= e($csrfToken) ?>"
            >

            <h2 class="section-title">
                Account Information
            </h2>

            <div class="form-group">

                <label>Admin Name</label>

                <input
                    type="text"
                    name="name"
                    maxlength="100"
                    value="<?= e($user["name"]) ?>"
                    required
                >

            </div>

            <div class="form-group">

                <label>Email Address</label>

                <input
                    type="email"
                    name="email"
                    value="<?= e($user["email"]) ?>"
                    required
                >

            </div>

            <hr class="divider">

            <h2 class="section-title">
                Change Password
            </h2>

            <p class="password-note" style="margin-bottom:20px;">
                Leave password fields empty if you do not want to change your password.
            </p>

            <div class="form-group">

                <label>Current Password</label>

                <input
                    type="password"
                    name="current_password"
                    autocomplete="current-password"
                >

            </div>

            <div class="form-group">

                <label>New Password</label>

                <input
                    type="password"
                    name="new_password"
                    minlength="8"
                    autocomplete="new-password"
                >

                <p class="password-note">
                    Minimum 8 characters.
                </p>

            </div>

            <div class="form-group">

                <label>Confirm New Password</label>

                <input
                    type="password"
                    name="confirm_password"
                    autocomplete="new-password"
                >

            </div>

            <button type="submit" class="save-btn">
                Save Changes
            </button>

        </form>

    </div>

</div>

</body>
</html>
