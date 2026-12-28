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

$message = "";
$error = "";

// Create staff account
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $name = trim($_POST["name"] ?? "");
    $email = trim($_POST["email"] ?? "");
    $password = $_POST["password"] ?? "";
    $role_id = (int)($_POST["role_id"] ?? 0);

    if ($name === "" || $email === "" || $password === "" || $role_id <= 0) {
        $error = "Please fill in all fields.";
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = "Invalid email address.";
    } elseif (strlen($password) < 8) {
        $error = "Password must contain at least 8 characters.";
    } else {
        $checkRole = $conn->prepare("
            SELECT id FROM roles
            WHERE id = ?
            AND role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
        ");
        $checkRole->bind_param("i", $role_id);
        $checkRole->execute();

        if ($checkRole->get_result()->num_rows !== 1) {
            $error = "Invalid staff role.";
        } else {
            $checkEmail = $conn->prepare("
                SELECT id FROM users WHERE email = ?
            ");
            $checkEmail->bind_param("s", $email);
            $checkEmail->execute();

            if ($checkEmail->get_result()->num_rows > 0) {
                $error = "This email already exists.";
            } else {
                $conn->begin_transaction();

                try {
                    $hashedPassword = password_hash($password, PASSWORD_DEFAULT);

                    $insertUser = $conn->prepare("
                        INSERT INTO users (name, email, password, status)
                        VALUES (?, ?, ?, 'ACTIVE')
                    ");
                    $insertUser->bind_param("sss", $name, $email, $hashedPassword);
                    $insertUser->execute();

                    $newUserId = $conn->insert_id;

                    $insertRole = $conn->prepare("
                        INSERT INTO user_roles (user_id, role_id)
                        VALUES (?, ?)
                    ");
                    $insertRole->bind_param("ii", $newUserId, $role_id);
                    $insertRole->execute();

                    $conn->commit();

                    header("Location: staff.php?success=1");
                    exit;

                } catch (Throwable $e) {
                    $conn->rollback();
                    error_log("STAFF_CREATE_ERROR: " . $e->getMessage());
                    $error = "Unable to create staff account.";
                }
            }
        }
    }
}

if (isset($_GET["success"])) {
    $message = "Staff account created successfully!";
}

if (isset($_GET["edit_success"])) {
    $message = "Staff account updated successfully!";
}

// Search staff
$search = trim($_GET["search"] ?? "");
$searchLike = "%" . $search . "%";

$staffQuery = $conn->prepare("
    SELECT
        u.id,
        u.name,
        u.email,
        u.status,
        r.role_name
    FROM users u
    INNER JOIN user_roles ur ON u.id = ur.user_id
    INNER JOIN roles r ON ur.role_id = r.id
    WHERE r.role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
    AND (u.name LIKE ? OR u.email LIKE ?)
    ORDER BY u.id DESC
");

$staffQuery->bind_param("ss", $searchLike, $searchLike);
$staffQuery->execute();
$staffResult = $staffQuery->get_result();

$staffRows = [];
while ($row = $staffResult->fetch_assoc()) {
    $staffRows[] = $row;
}

$staffCount = count($staffRows);
$activeCount = 0;

foreach ($staffRows as $row) {
    if ($row["status"] === "ACTIVE") {
        $activeCount++;
    }
}

$roleQuery = $conn->query("
    SELECT id, role_name
    FROM roles
    WHERE role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
    ORDER BY id ASC
");

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Staff Management | Restaurant</title>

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

.layout {
    display: flex;
    min-height: 100vh;
}

.sidebar {
    width: 250px;
    background: #17243b;
    color: white;
    padding: 28px 18px;
    flex-shrink: 0;
}

.brand {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 0 10px 32px;
    border-bottom: 1px solid rgba(255,255,255,.12);
}

.brand-icon {
    width: 43px;
    height: 43px;
    border-radius: 12px;
    background: #f59e0b;
    display: grid;
    place-items: center;
    font-size: 23px;
}

.brand h2 {
    font-size: 17px;
}

.brand p {
    font-size: 11px;
    color: #aab7ca;
    margin-top: 4px;
}

.menu-label {
    color: #8291a8;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 1.2px;
    margin: 32px 10px 12px;
}

.nav-link {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 13px 14px;
    margin-bottom: 7px;
    border-radius: 9px;
    text-decoration: none;
    color: #c4cede;
    font-size: 14px;
}

.nav-link:hover,
.nav-link.active {
    background: #263b5c;
    color: white;
}

.nav-link.active {
    border-left: 3px solid #f59e0b;
}

.nav-icon {
    width: 22px;
    text-align: center;
    font-size: 17px;
}

.main {
    flex: 1;
    min-width: 0;
}

.topbar {
    height: 76px;
    background: white;
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0 38px;
    border-bottom: 1px solid #e8edf4;
}

.topbar-title {
    font-size: 14px;
    color: #718096;
}

.admin-info {
    display: flex;
    align-items: center;
    gap: 11px;
}

.avatar {
    width: 39px;
    height: 39px;
    background: #e9efff;
    color: #3156a3;
    display: grid;
    place-items: center;
    border-radius: 50%;
    font-weight: 700;
}

.admin-info strong {
    font-size: 13px;
    display: block;
}

.admin-info small {
    color: #8290a4;
    font-size: 11px;
}

.content {
    max-width: 1250px;
    margin: auto;
    padding: 35px 38px;
}

.page-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 28px;
}

.page-heading h1 {
    font-size: 27px;
    color: #1d293d;
}

.page-heading p {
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
}

.summary {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 18px;
    margin-bottom: 26px;
}

.summary-card,
.panel {
    background: white;
    border: 1px solid #e9edf4;
    border-radius: 13px;
    box-shadow: 0 3px 12px rgba(20,40,80,.035);
}

.summary-card {
    padding: 22px;
}

.summary-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
}

.summary-card p {
    color: #8290a4;
    font-size: 13px;
}

.summary-card h2 {
    font-size: 29px;
    margin-top: 13px;
}

.summary-icon {
    width: 43px;
    height: 43px;
    display: grid;
    place-items: center;
    border-radius: 11px;
    font-size: 20px;
    background: #edf2ff;
}

.alert {
    padding: 14px 17px;
    border-radius: 9px;
    margin-bottom: 20px;
    font-size: 13px;
}

.success {
    background: #e5f8ef;
    color: #167447;
    border: 1px solid #bcebd0;
}

.error {
    background: #fff0ef;
    color: #bd3838;
    border: 1px solid #ffd0cc;
}

.panel {
    padding: 26px;
    margin-bottom: 24px;
}

.panel-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 23px;
}

.panel-heading h2 {
    font-size: 17px;
}

.panel-heading p {
    color: #8290a4;
    font-size: 12px;
    margin-top: 5px;
}

.form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 20px;
}

.form-group label {
    display: block;
    font-size: 12px;
    font-weight: 700;
    color: #526078;
    margin-bottom: 9px;
}

.form-group input,
.form-group select {
    width: 100%;
    height: 46px;
    border: 1px solid #dfe5ee;
    background: #fbfcfe;
    border-radius: 8px;
    padding: 0 13px;
    font-size: 13px;
    outline: none;
    color: #25334a;
}

.form-group input:focus,
.form-group select:focus {
    border-color: #5278d5;
    box-shadow: 0 0 0 3px rgba(82,120,213,.10);
}

.form-footer {
    margin-top: 22px;
    display: flex;
    justify-content: flex-end;
}

.primary-btn {
    background: #3156a3;
    color: white;
    border: none;
    border-radius: 8px;
    padding: 13px 23px;
    font-size: 13px;
    font-weight: 700;
    cursor: pointer;
}

.primary-btn:hover {
    background: #244483;
}

.table-toolbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 20px;
}

.search-box {
    width: 290px;
    max-width: 100%;
}

.search-box input {
    width: 100%;
    height: 42px;
    padding: 0 13px;
    border: 1px solid #dfe5ee;
    border-radius: 8px;
    outline: none;
    font-size: 13px;
}

.table-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 760px;
}

thead {
    background: #f7f9fc;
}

th {
    color: #78869c;
    font-size: 11px;
    text-transform: uppercase;
    letter-spacing: .6px;
    font-weight: 700;
    padding: 15px;
    text-align: left;
}

td {
    padding: 16px 15px;
    border-bottom: 1px solid #edf0f5;
    font-size: 13px;
    color: #46536a;
}

.staff-name {
    color: #25334a;
    font-weight: 700;
}

.staff-email {
    color: #8290a4;
}

.role-badge {
    display: inline-block;
    padding: 6px 11px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: 800;
    letter-spacing: .4px;
}

.COUNTER {
    background: #fff2df;
    color: #b76b08;
}

.KITCHEN {
    background: #e9eaff;
    color: #5654b5;
}

.WAITER {
    background: #e1f6ed;
    color: #198052;
}

.status {
    color: #16834f;
    font-weight: 700;
}

.edit-btn {
    display: inline-block;
    text-decoration: none;
    color: white;
    background: #3156a3;
    padding: 8px 13px;
    border-radius: 6px;
    font-size: 12px;
    font-weight: 600;
}

.edit-btn:hover {
    background: #244483;
}

.empty {
    text-align: center;
    padding: 35px;
    color: #8290a4;
}

.count-label {
    color: #8290a4;
    font-size: 12px;
}

.footer {
    text-align: center;
    color: #a0aabc;
    font-size: 11px;
    padding: 15px;
}

@media(max-width: 900px) {
    .sidebar {
        width: 205px;
    }

    .content {
        padding: 25px 20px;
    }
}

@media(max-width: 650px) {
    .layout {
        display: block;
    }

    .sidebar {
        width: 100%;
        padding: 15px;
    }

    .brand {
        padding-bottom: 15px;
    }

    .menu-label {
        margin-top: 15px;
    }

    .topbar {
        padding: 0 18px;
    }

    .content {
        padding: 23px 14px;
    }

    .summary {
        grid-template-columns: 1fr;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .page-heading {
        align-items: flex-start;
        flex-direction: column;
    }

    .panel {
        padding: 18px;
    }

    .table-toolbar {
        align-items: flex-start;
        flex-direction: column;
    }
}
</style>
</head>

<body>
<div class="layout">

    <aside class="sidebar">
        <div class="brand">
            <div class="brand-icon">🍽</div>
            <div>
                <h2>Restaurant MS</h2>
                <p>Management System</p>
            </div>
        </div>

        <div class="menu-label">MAIN MENU</div>

        <a href="dashboard.php" class="nav-link">
            <span class="nav-icon">▦</span>
            Dashboard
        </a>

        <a href="staff.php" class="nav-link active">
            <span class="nav-icon">♙</span>
            Staff Management
        </a>

        <div class="menu-label">MANAGEMENT</div>

        <a href="dashboard.php" class="nav-link">
            <span class="nav-icon">▤</span>
            Restaurant Overview
        </a>

        <div class="menu-label">ACCOUNT</div>

        <a href="../auth/logout.php" class="nav-link">
            <span class="nav-icon">⇥</span>
            Logout
        </a>
    </aside>

    <main class="main">

        <header class="topbar">
            <div class="topbar-title">
                Restaurant Management / Staff
            </div>

            <div class="admin-info">
                <div class="avatar">A</div>
                <div>
                    <strong><?= e($_SESSION["name"] ?? "Admin") ?></strong>
                    <small>Administrator</small>
                </div>
            </div>
        </header>

        <div class="content">

            <div class="page-heading">
                <div>
                    <h1>Staff Management</h1>
                    <p>Manage your restaurant employees and staff accounts.</p>
                </div>

                <a href="dashboard.php" class="back-btn">
                    ← Dashboard
                </a>
            </div>

            <?php if ($message): ?>
                <div class="alert success">
                    ✓ <?= e($message) ?>
                </div>
            <?php endif; ?>

            <?php if ($error): ?>
                <div class="alert error">
                    ⚠ <?= e($error) ?>
                </div>
            <?php endif; ?>

            <section class="summary">

                <div class="summary-card">
                    <div class="summary-top">
                        <p>Total Staff</p>
                        <div class="summary-icon">♙</div>
                    </div>
                    <h2><?= $staffCount ?></h2>
                </div>

                <div class="summary-card">
                    <div class="summary-top">
                        <p>Active Staff</p>
                        <div class="summary-icon">✓</div>
                    </div>
                    <h2><?= $activeCount ?></h2>
                </div>

                <div class="summary-card">
                    <div class="summary-top">
                        <p>Staff Roles</p>
                        <div class="summary-icon">▤</div>
                    </div>
                    <h2>3</h2>
                </div>

            </section>

            <section class="panel">

                <div class="panel-heading">
                    <div>
                        <h2>Create New Staff Account</h2>
                        <p>Add a new employee to your restaurant.</p>
                    </div>
                </div>

                <form method="POST">

                    <div class="form-grid">

                        <div class="form-group">
                            <label>Staff Name</label>
                            <input type="text" name="name"
                                   placeholder="Enter staff name" required>
                        </div>

                        <div class="form-group">
                            <label>Email Address</label>
                            <input type="email" name="email"
                                   placeholder="example@restaurant.com" required>
                        </div>

                        <div class="form-group">
                            <label>Password</label>
                            <input type="password" name="password"
                                   placeholder="Minimum 8 characters"
                                   minlength="8" required>
                        </div>

                        <div class="form-group">
                            <label>Staff Role</label>
                            <select name="role_id" required>
                                <option value="">Select staff role</option>

                                <?php while ($role = $roleQuery->fetch_assoc()): ?>
                                    <option value="<?= (int)$role["id"] ?>">
                                        <?= e($role["role_name"]) ?>
                                    </option>
                                <?php endwhile; ?>

                            </select>
                        </div>

                    </div>

                    <div class="form-footer">
                        <button type="submit" class="primary-btn">
                            + Create Staff Account
                        </button>
                    </div>

                </form>

            </section>

            <section class="panel">

                <div class="panel-heading">
                    <div>
                        <h2>Staff Directory</h2>
                        <p>View and edit registered restaurant employees.</p>
                    </div>

                    <span class="count-label">
                        <?= $staffCount ?> Staff Members
                    </span>
                </div>

                <div class="table-toolbar">

                    <form method="GET" class="search-box">
                        <input type="text" name="search"
                               placeholder="Search name or email..."
                               value="<?= e($search) ?>">
                    </form>

                    <span class="count-label">
                        Showing <?= $staffCount ?> results
                    </span>

                </div>

                <div class="table-wrap">
                    <table>

                        <thead>
                            <tr>
                                <th>ID</th>
                                <th>Staff Member</th>
                                <th>Email Address</th>
                                <th>Role</th>
                                <th>Status</th>
                                <th>Action</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php if ($staffCount > 0): ?>

                            <?php foreach ($staffRows as $staff): ?>
                                <tr>

                                    <td>#<?= (int)$staff["id"] ?></td>

                                    <td class="staff-name">
                                        <?= e($staff["name"]) ?>
                                    </td>

                                    <td class="staff-email">
                                        <?= e($staff["email"]) ?>
                                    </td>

                                    <td>
                                        <span class="role-badge <?= e($staff["role_name"]) ?>">
                                            <?= e($staff["role_name"]) ?>
                                        </span>
                                    </td>

                                    <td class="status">
                                        <?= e($staff["status"]) ?>
                                    </td>

                                    <td>
                                        <a class="edit-btn"
                                           href="staff_edit.php?id=<?= (int)$staff["id"] ?>">
                                            ✎ Edit
                                        </a>
                                    </td>

                                </tr>
                            <?php endforeach; ?>

                        <?php else: ?>

                            <tr>
                                <td colspan="6" class="empty">
                                    No staff members found.
                                </td>
                            </tr>

                        <?php endif; ?>

                        </tbody>
                    </table>
                </div>

            </section>

            <div class="footer">
                Restaurant Management System © 2026
            </div>

        </div>
    </main>
</div>
</body>
</html>
