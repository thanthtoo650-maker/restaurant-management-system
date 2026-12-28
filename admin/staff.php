<?php
session_start();
require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (!in_array(strtoupper(trim($_SESSION["role"] ?? "")), ["ADMIN", "SUPER_ADMIN"], true)) {
    die("Access Denied");
}

$branch_id = 1;
$message = "";
$error = "";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

/* =========================================
   WAITER TABLE RANGE VALIDATION
========================================= */

function validateWaiterRange($conn, $branch_id, $waiter_id, $start_id, $end_id) {
    $stmt = $conn->prepare("
        SELECT id, table_number
        FROM restaurant_tables
        WHERE branch_id = ?
          AND id IN (?, ?)
    ");
    $stmt->bind_param("iii", $branch_id, $start_id, $end_id);
    $stmt->execute();

    $result = $stmt->get_result();
    $selected = [];

    while ($row = $result->fetch_assoc()) {
        $selected[(int)$row["id"]] = (int)$row["table_number"];
    }
    $stmt->close();

    if (!isset($selected[$start_id]) || !isset($selected[$end_id])) {
        return "ရွေးချယ်ထားသော Table များ မမှန်ကန်ပါ။";
    }

    $start_number = $selected[$start_id];
    $end_number = $selected[$end_id];

    if ($start_number > $end_number) {
        return "Start Table သည် End Table ထက် မကြီးရပါ။";
    }

    $overlap = $conn->prepare("
        SELECT wa.id
        FROM waiter_assignments wa
        INNER JOIN restaurant_tables st
            ON st.id = wa.start_table_id
           AND st.branch_id = wa.branch_id
        INNER JOIN restaurant_tables et
            ON et.id = wa.end_table_id
           AND et.branch_id = wa.branch_id
        WHERE wa.branch_id = ?
          AND wa.status = 1
          AND wa.waiter_id <> ?
          AND CAST(st.table_number AS UNSIGNED) <= ?
          AND CAST(et.table_number AS UNSIGNED) >= ?
        LIMIT 1
    ");

    $overlap->bind_param(
        "iiii",
        $branch_id,
        $waiter_id,
        $end_number,
        $start_number
    );
    $overlap->execute();

    $hasOverlap = $overlap->get_result()->num_rows > 0;
    $overlap->close();

    if ($hasOverlap) {
        return "ဒီ Table အပိုင်းအခြားကို အခြား Waiter တစ်ယောက်အား တာဝန်ပေးထားပြီးဖြစ်ပါတယ်။";
    }

    return "";
}

/* =========================================
   UPDATE STAFF ACCOUNT
========================================= */

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $action = $_POST["action"] ?? "";

    if ($action === "update_staff") {

        $staff_id = (int)($_POST["staff_id"] ?? 0);
        $name = trim($_POST["name"] ?? "");
        $email = trim($_POST["email"] ?? "");
        $password = $_POST["password"] ?? "";
        $confirm_password = $_POST["confirm_password"] ?? "";

        if ($staff_id <= 0 || $name === "" || $email === "") {
            $error = "Name နှင့် Email ကို ဖြည့်ပေးပါ။";

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Email address မမှန်ကန်ပါ။";

        } elseif ($password !== "" && strlen($password) < 8) {
            $error = "Password အနည်းဆုံး 8 characters ရှိရပါမယ်။";

        } elseif ($password !== "" && $password !== $confirm_password) {
            $error = "Password နှစ်ခု မတူညီပါ။";

        } else {

            $checkStaff = $conn->prepare("
                SELECT u.id
                FROM users u
                INNER JOIN user_roles ur ON ur.user_id = u.id
                INNER JOIN roles r ON r.id = ur.role_id
                INNER JOIN branch_users bu
                    ON bu.user_id = u.id
                   AND bu.branch_id = ?
                   AND bu.role_id = r.id
                WHERE u.id = ?
                  AND r.role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
                LIMIT 1
            ");

            $checkStaff->bind_param("ii", $branch_id, $staff_id);
            $checkStaff->execute();

            $validStaff = $checkStaff->get_result()->num_rows > 0;
            $checkStaff->close();

            if (!$validStaff) {
                $error = "Staff account မတွေ့ပါ။";

            } else {

                $checkEmail = $conn->prepare("
                    SELECT id
                    FROM users
                    WHERE email = ?
                      AND id <> ?
                    LIMIT 1
                ");

                $checkEmail->bind_param("si", $email, $staff_id);
                $checkEmail->execute();

                $duplicate = $checkEmail->get_result()->num_rows > 0;
                $checkEmail->close();

                if ($duplicate) {
                    $error = "ဒီ Email ကို အခြား Account မှာ အသုံးပြုထားပြီးပါပြီ။";

                } else {

                    try {

                        if ($password !== "") {

                            $hashedPassword = password_hash(
                                $password,
                                PASSWORD_DEFAULT
                            );

                            $update = $conn->prepare("
                                UPDATE users
                                SET name = ?,
                                    email = ?,
                                    password = ?
                                WHERE id = ?
                            ");

                            $update->bind_param(
                                "sssi",
                                $name,
                                $email,
                                $hashedPassword,
                                $staff_id
                            );

                        } else {

                            $update = $conn->prepare("
                                UPDATE users
                                SET name = ?,
                                    email = ?
                                WHERE id = ?
                            ");

                            $update->bind_param(
                                "ssi",
                                $name,
                                $email,
                                $staff_id
                            );
                        }

                        $update->execute();
                        $update->close();

                        header("Location: staff.php?edit_success=1");
                        exit;

                    } catch (Throwable $e) {
                        error_log("[STAFF_UPDATE_ERROR] " . $e->getMessage());
                        $error = "Staff account ပြင်ဆင်၍မရပါ။ Railway Logs ကိုစစ်ဆေးပါ။";
                    }
                }
            }
        }
    }

    /* =========================================
       CREATE STAFF ACCOUNT
    ========================================= */

    if ($action === "create_staff") {

        $name = trim($_POST["name"] ?? "");
        $email = trim($_POST["email"] ?? "");
        $password = $_POST["password"] ?? "";
        $role_id = (int)($_POST["role_id"] ?? 0);

        $start_table_id = (int)($_POST["start_table_id"] ?? 0);
        $end_table_id = (int)($_POST["end_table_id"] ?? 0);

        if ($name === "" || $email === "" || $password === "" || $role_id <= 0) {
            $error = "Please fill in all required fields.";

        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = "Invalid email address.";

        } elseif (strlen($password) < 8) {
            $error = "Password must contain at least 8 characters.";

        } else {

            $checkRole = $conn->prepare("
                SELECT id, role_name
                FROM roles
                WHERE id = ?
                  AND role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
            ");

            $checkRole->bind_param("i", $role_id);
            $checkRole->execute();

            $roleData = $checkRole->get_result()->fetch_assoc();
            $checkRole->close();

            if (!$roleData) {
                $error = "Invalid staff role.";

            } else {

                $role_name = $roleData["role_name"];

                if ($role_name === "WAITER") {

                    if ($start_table_id <= 0 || $end_table_id <= 0) {
                        $error = "Waiter အတွက် Table Range ကို ရွေးပေးပါ။";

                    } else {
                        $rangeError = validateWaiterRange(
                            $conn,
                            $branch_id,
                            0,
                            $start_table_id,
                            $end_table_id
                        );

                        if ($rangeError !== "") {
                            $error = $rangeError;
                        }
                    }
                }

                if ($error === "") {

                    $checkEmail = $conn->prepare("
                        SELECT id FROM users WHERE email = ?
                    ");

                    $checkEmail->bind_param("s", $email);
                    $checkEmail->execute();

                    if ($checkEmail->get_result()->num_rows > 0) {
                        $error = "This email already exists.";
                    }

                    $checkEmail->close();
                }

                if ($error === "") {

                    $conn->begin_transaction();

                    try {

                        $hashedPassword = password_hash(
                            $password,
                            PASSWORD_DEFAULT
                        );

                        $insertUser = $conn->prepare("
                            INSERT INTO users
                            (name, email, password, status)
                            VALUES (?, ?, ?, 'ACTIVE')
                        ");

                        $insertUser->bind_param(
                            "sss",
                            $name,
                            $email,
                            $hashedPassword
                        );

                        $insertUser->execute();
                        $newUserId = $conn->insert_id;
                        $insertUser->close();

                        $insertRole = $conn->prepare("
                            INSERT INTO user_roles (user_id, role_id)
                            VALUES (?, ?)
                        ");

                        $insertRole->bind_param("ii", $newUserId, $role_id);
                        $insertRole->execute();
                        $insertRole->close();

                        $insertBranch = $conn->prepare("
                            INSERT INTO branch_users
                            (branch_id, user_id, role_id)
                            VALUES (?, ?, ?)
                        ");

                        $insertBranch->bind_param(
                            "iii",
                            $branch_id,
                            $newUserId,
                            $role_id
                        );

                        $insertBranch->execute();
                        $insertBranch->close();

                        if ($role_name === "WAITER") {

                            $insertAssignment = $conn->prepare("
                                INSERT INTO waiter_assignments
                                (
                                    branch_id,
                                    waiter_id,
                                    start_table_id,
                                    end_table_id,
                                    status
                                )
                                VALUES (?, ?, ?, ?, 1)
                            ");

                            $insertAssignment->bind_param(
                                "iiii",
                                $branch_id,
                                $newUserId,
                                $start_table_id,
                                $end_table_id
                            );

                            $insertAssignment->execute();
                            $insertAssignment->close();
                        }

                        $conn->commit();

                        header("Location: staff.php?success=1");
                        exit;

                    } catch (Throwable $e) {

                        $conn->rollback();
                        error_log("[STAFF_CREATE_ERROR] " . $e->getMessage());

                        $error = "Unable to create staff account. Please check Railway Logs.";
                    }
                }
            }
        }
    }

    /* =========================================
       SAVE WAITER ASSIGNMENT
    ========================================= */

    if ($action === "save_assignment") {

        $waiter_id = (int)($_POST["waiter_id"] ?? 0);
        $start_table_id = (int)($_POST["start_table_id"] ?? 0);
        $end_table_id = (int)($_POST["end_table_id"] ?? 0);

        if ($waiter_id <= 0 || $start_table_id <= 0 || $end_table_id <= 0) {
            $error = "Waiter နှင့် Table Range ကို အပြည့်အစုံရွေးပါ။";

        } else {

            $checkWaiter = $conn->prepare("
                SELECT u.id
                FROM users u
                INNER JOIN user_roles ur ON ur.user_id = u.id
                INNER JOIN roles r ON r.id = ur.role_id
                INNER JOIN branch_users bu
                    ON bu.user_id = u.id
                   AND bu.branch_id = ?
                   AND bu.role_id = r.id
                WHERE u.id = ?
                  AND r.role_name = 'WAITER'
                  AND u.status = 'ACTIVE'
                LIMIT 1
            ");

            $checkWaiter->bind_param("ii", $branch_id, $waiter_id);
            $checkWaiter->execute();

            $validWaiter = $checkWaiter->get_result()->num_rows > 0;
            $checkWaiter->close();

            if (!$validWaiter) {
                $error = "ရွေးချယ်ထားသော Waiter Account မမှန်ကန်ပါ။";

            } else {

                $rangeError = validateWaiterRange(
                    $conn,
                    $branch_id,
                    $waiter_id,
                    $start_table_id,
                    $end_table_id
                );

                if ($rangeError !== "") {
                    $error = $rangeError;

                } else {

                    $conn->begin_transaction();

                    try {

                        $findAssignment = $conn->prepare("
                            SELECT id
                            FROM waiter_assignments
                            WHERE branch_id = ?
                              AND waiter_id = ?
                              AND status = 1
                            ORDER BY id ASC
                            LIMIT 1
                            FOR UPDATE
                        ");

                        $findAssignment->bind_param(
                            "ii",
                            $branch_id,
                            $waiter_id
                        );

                        $findAssignment->execute();

                        $assignment = $findAssignment->get_result()->fetch_assoc();
                        $findAssignment->close();

                        if ($assignment) {

                            $assignment_id = (int)$assignment["id"];

                            $update = $conn->prepare("
                                UPDATE waiter_assignments
                                SET start_table_id = ?,
                                    end_table_id = ?
                                WHERE id = ?
                                  AND branch_id = ?
                            ");

                            $update->bind_param(
                                "iiii",
                                $start_table_id,
                                $end_table_id,
                                $assignment_id,
                                $branch_id
                            );

                            $update->execute();
                            $update->close();

                        } else {

                            $insert = $conn->prepare("
                                INSERT INTO waiter_assignments
                                (
                                    branch_id,
                                    waiter_id,
                                    start_table_id,
                                    end_table_id,
                                    status
                                )
                                VALUES (?, ?, ?, ?, 1)
                            ");

                            $insert->bind_param(
                                "iiii",
                                $branch_id,
                                $waiter_id,
                                $start_table_id,
                                $end_table_id
                            );

                            $insert->execute();
                            $insert->close();
                        }

                        $conn->commit();

                        header("Location: staff.php?assignment_success=1");
                        exit;

                    } catch (Throwable $e) {

                        $conn->rollback();
                        error_log("[ASSIGNMENT_UPDATE_ERROR] " . $e->getMessage());

                        $error = "Unable to update waiter assignment.";
                    }
                }
            }
        }
    }
}

/* =========================================
   SUCCESS MESSAGES
========================================= */

if (isset($_GET["success"])) {
    $message = "Staff account created successfully!";
}

if (isset($_GET["edit_success"])) {
    $message = "Staff account updated successfully!";
}

if (isset($_GET["assignment_success"])) {
    $message = "Waiter Table Assignment updated successfully!";
}

/* =========================================
   EDIT STAFF DATA
========================================= */

$editStaff = null;
$edit_id = (int)($_GET["edit"] ?? 0);

if ($edit_id > 0) {

    $editQuery = $conn->prepare("
        SELECT
            u.id,
            u.name,
            u.email,
            r.role_name
        FROM users u
        INNER JOIN user_roles ur ON ur.user_id = u.id
        INNER JOIN roles r ON r.id = ur.role_id
        INNER JOIN branch_users bu
            ON bu.user_id = u.id
           AND bu.branch_id = ?
           AND bu.role_id = r.id
        WHERE u.id = ?
          AND r.role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
        LIMIT 1
    ");

    $editQuery->bind_param("ii", $branch_id, $edit_id);
    $editQuery->execute();

    $editStaff = $editQuery->get_result()->fetch_assoc();
    $editQuery->close();

    if (!$editStaff) {
        $error = "Staff account မတွေ့ပါ။";
    }
}

/* =========================================
   LOAD ROLES AND TABLES
========================================= */

$roleQuery = $conn->query("
    SELECT id, role_name
    FROM roles
    WHERE role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
    ORDER BY id ASC
");

$tableQuery = $conn->prepare("
    SELECT id, table_number
    FROM restaurant_tables
    WHERE branch_id = ?
    ORDER BY CAST(table_number AS UNSIGNED) ASC, id ASC
");

$tableQuery->bind_param("i", $branch_id);
$tableQuery->execute();

$tableResult = $tableQuery->get_result();
$tables = [];

while ($table = $tableResult->fetch_assoc()) {
    $tables[] = $table;
}

$tableQuery->close();

/* =========================================
   STAFF DIRECTORY
========================================= */

$search = trim($_GET["search"] ?? "");
$searchLike = "%" . $search . "%";

$staffQuery = $conn->prepare("
    SELECT DISTINCT
        u.id,
        u.name,
        u.email,
        u.status,
        r.role_name
    FROM users u
    INNER JOIN user_roles ur ON u.id = ur.user_id
    INNER JOIN roles r ON ur.role_id = r.id
    INNER JOIN branch_users bu
        ON bu.user_id = u.id
       AND bu.branch_id = ?
       AND bu.role_id = r.id
    WHERE r.role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
      AND (u.name LIKE ? OR u.email LIKE ?)
    ORDER BY u.id DESC
");

$staffQuery->bind_param("iss", $branch_id, $searchLike, $searchLike);
$staffQuery->execute();

$staffResult = $staffQuery->get_result();

$staffRows = [];
$activeCount = 0;

while ($row = $staffResult->fetch_assoc()) {
    $staffRows[] = $row;

    if ($row["status"] === "ACTIVE") {
        $activeCount++;
    }
}

$staffCount = count($staffRows);
$staffQuery->close();

/* =========================================
   WAITER ASSIGNMENTS
========================================= */

$assignmentQuery = $conn->prepare("
    SELECT
        wa.id AS assignment_id,
        wa.waiter_id,
        wa.start_table_id,
        wa.end_table_id,
        u.name AS waiter_name,
        u.email,
        st.table_number AS start_table_number,
        et.table_number AS end_table_number
    FROM waiter_assignments wa
    INNER JOIN users u ON u.id = wa.waiter_id
    INNER JOIN restaurant_tables st
        ON st.id = wa.start_table_id
       AND st.branch_id = wa.branch_id
    INNER JOIN restaurant_tables et
        ON et.id = wa.end_table_id
       AND et.branch_id = wa.branch_id
    WHERE wa.branch_id = ?
      AND wa.status = 1
    ORDER BY CAST(st.table_number AS UNSIGNED) ASC, wa.id ASC
");

$assignmentQuery->bind_param("i", $branch_id);
$assignmentQuery->execute();

$assignmentResult = $assignmentQuery->get_result();
$assignments = [];

while ($row = $assignmentResult->fetch_assoc()) {
    $assignments[] = $row;
}

$assignmentQuery->close();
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
    max-width: 1350px;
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

.form-group.full,
.waiter-range {
    grid-column: 1 / -1;
}

.form-footer {
    margin-top: 22px;
    display: flex;
    justify-content: flex-end;
    gap: 10px;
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
    text-decoration: none;
}

.primary-btn:hover {
    background: #244483;
}

.cancel-btn {
    background: #eef1f6;
    color: #475569;
    border-radius: 8px;
    padding: 13px 20px;
    text-decoration: none;
    font-size: 13px;
}

.waiter-range {
    display: none;
    background: #f4f7ff;
    border: 1px solid #dce5fa;
    border-radius: 10px;
    padding: 18px;
}

.waiter-range.show {
    display: block;
}

.range-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 15px;
}

.range-help {
    color: #64748b;
    font-size: 12px;
    margin-top: 10px;
    line-height: 1.6;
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
    min-width: 700px;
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

.status::before {
    content: "";
    display: inline-block;
    width: 7px;
    height: 7px;
    border-radius: 50%;
    background: #20b878;
    margin-right: 7px;
}

.edit-btn {
    display: inline-block;
    background: #edf2ff;
    color: #3156a3;
    text-decoration: none;
    padding: 8px 13px;
    border-radius: 7px;
    font-size: 12px;
    font-weight: 700;
}

.edit-btn:hover {
    background: #dce6ff;
}

.count-label {
    color: #8290a4;
    font-size: 12px;
}

.assignment-form {
    display: flex;
    align-items: center;
    gap: 8px;
    flex-wrap: wrap;
}

.assignment-form select {
    padding: 9px;
    border: 1px solid #dfe5ee;
    border-radius: 7px;
    background: #fbfcfe;
}

.small-btn {
    background: #3156a3;
    color: white;
    border: 0;
    border-radius: 7px;
    padding: 10px 13px;
    cursor: pointer;
}

.assignment-range {
    font-weight: 700;
    color: #198052;
}

.empty {
    text-align: center;
    padding: 35px;
    color: #8290a4;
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

    .summary,
    .form-grid,
    .range-grid {
        grid-template-columns: 1fr;
    }

    .form-group.full,
    .waiter-range {
        grid-column: auto;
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
        <p>Manage restaurant employees and waiter table assignments.</p>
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

<!-- EDIT STAFF ACCOUNT -->

<?php if ($editStaff): ?>

<section class="panel">

    <div class="panel-heading">
        <div>
            <h2>Edit Staff Account</h2>
            <p>
                <?= e($editStaff["role_name"]) ?> Account ကို ပြင်ဆင်ပါ။
            </p>
        </div>
    </div>

    <form method="POST">

        <input type="hidden" name="action" value="update_staff">
        <input type="hidden" name="staff_id" value="<?= (int)$editStaff["id"] ?>">

        <div class="form-grid">

            <div class="form-group">
                <label>Staff Name</label>
                <input
                    type="text"
                    name="name"
                    value="<?= e($editStaff["name"]) ?>"
                    required
                >
            </div>

            <div class="form-group">
                <label>Email Address</label>
                <input
                    type="email"
                    name="email"
                    value="<?= e($editStaff["email"]) ?>"
                    required
                >
            </div>

            <div class="form-group">
                <label>New Password</label>
                <input
                    type="password"
                    name="password"
                    placeholder="မပြောင်းလိုပါက ဗလာထားပါ"
                    minlength="8"
                >
            </div>

            <div class="form-group">
                <label>Confirm New Password</label>
                <input
                    type="password"
                    name="confirm_password"
                    placeholder="Password အသစ်ကို ထပ်ထည့်ပါ"
                    minlength="8"
                >
            </div>

        </div>

        <div class="form-footer">

            <a href="staff.php" class="cancel-btn">
                Cancel
            </a>

            <button type="submit" class="primary-btn">
                Save Changes
            </button>

        </div>

    </form>

</section>

<?php endif; ?>

<!-- CREATE STAFF -->

<section class="panel">

    <div class="panel-heading">
        <div>
            <h2>Create New Staff Account</h2>
            <p>Add a new employee to your restaurant.</p>
        </div>
    </div>

    <form method="POST">

        <input type="hidden" name="action" value="create_staff">

        <div class="form-grid">

            <div class="form-group">
                <label>Staff Name</label>
                <input
                    type="text"
                    name="name"
                    placeholder="Enter staff name"
                    required
                >
            </div>

            <div class="form-group">
                <label>Email Address</label>
                <input
                    type="email"
                    name="email"
                    placeholder="example@restaurant.com"
                    required
                >
            </div>

            <div class="form-group">
                <label>Password</label>
                <input
                    type="password"
                    name="password"
                    placeholder="Minimum 8 characters"
                    minlength="8"
                    required
                >
            </div>

            <div class="form-group">
                <label>Staff Role</label>

                <select name="role_id" id="role_id" required>
                    <option value="">Select staff role</option>

                    <?php while ($role = $roleQuery->fetch_assoc()): ?>
                        <option
                            value="<?= (int)$role["id"] ?>"
                            data-role="<?= e($role["role_name"]) ?>"
                        >
                            <?= e($role["role_name"]) ?>
                        </option>
                    <?php endwhile; ?>

                </select>
            </div>

            <div class="waiter-range" id="waiterRange">

                <h3 style="font-size:15px;margin-bottom:12px;">
                    Waiter Table Assignment
                </h3>

                <div class="range-grid">

                    <div class="form-group">
                        <label>Start Table</label>

                        <select name="start_table_id" id="start_table_id">
                            <option value="">Select Start Table</option>

                            <?php foreach ($tables as $table): ?>
                                <option value="<?= (int)$table["id"] ?>">
                                    Table <?= e($table["table_number"]) ?>
                                </option>
                            <?php endforeach; ?>

                        </select>
                    </div>

                    <div class="form-group">
                        <label>End Table</label>

                        <select name="end_table_id" id="end_table_id">
                            <option value="">Select End Table</option>

                            <?php foreach ($tables as $table): ?>
                                <option value="<?= (int)$table["id"] ?>">
                                    Table <?= e($table["table_number"]) ?>
                                </option>
                            <?php endforeach; ?>

                        </select>
                    </div>

                </div>

                <p class="range-help">
                    ဥပမာ Start Table = 1 ၊ End Table = 5 ရွေးပါက
                    Waiter သည် Table 1 မှ Table 5 အထိ တာဝန်ယူရပါမည်။
                </p>

            </div>

        </div>

        <div class="form-footer">
            <button type="submit" class="primary-btn">
                + Create Staff Account
            </button>
        </div>

    </form>

</section>

<!-- WAITER ASSIGNMENT MANAGEMENT -->

<section class="panel">

    <div class="panel-heading">
        <div>
            <h2>Waiter Table Assignments</h2>
            <p>Manage table ranges for each waiter.</p>
        </div>
    </div>

    <?php if (count($assignments) > 0): ?>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>Waiter</th>
                        <th>Current Table Range</th>
                        <th>Change Assignment</th>
                    </tr>
                </thead>

                <tbody>

                <?php foreach ($assignments as $assignment): ?>

                    <tr>

                        <td>
                            <strong class="staff-name">
                                <?= e($assignment["waiter_name"]) ?>
                            </strong>
                            <br>
                            <small class="staff-email">
                                <?= e($assignment["email"]) ?>
                            </small>
                        </td>

                        <td>
                            <span class="assignment-range">
                                Table
                                <?= e($assignment["start_table_number"]) ?>
                                –
                                <?= e($assignment["end_table_number"]) ?>
                            </span>
                        </td>

                        <td>

                            <form method="POST" class="assignment-form">

                                <input
                                    type="hidden"
                                    name="action"
                                    value="save_assignment"
                                >

                                <input
                                    type="hidden"
                                    name="waiter_id"
                                    value="<?= (int)$assignment["waiter_id"] ?>"
                                >

                                <select name="start_table_id" required>

                                    <?php foreach ($tables as $table): ?>

                                        <option
                                            value="<?= (int)$table["id"] ?>"
                                            <?= (int)$table["id"] === (int)$assignment["start_table_id"] ? "selected" : "" ?>
                                        >
                                            Table <?= e($table["table_number"]) ?>
                                        </option>

                                    <?php endforeach; ?>

                                </select>

                                <span>to</span>

                                <select name="end_table_id" required>

                                    <?php foreach ($tables as $table): ?>

                                        <option
                                            value="<?= (int)$table["id"] ?>"
                                            <?= (int)$table["id"] === (int)$assignment["end_table_id"] ? "selected" : "" ?>
                                        >
                                            Table <?= e($table["table_number"]) ?>
                                        </option>

                                    <?php endforeach; ?>

                                </select>

                                <button type="submit" class="small-btn">
                                    Update
                                </button>

                            </form>

                        </td>

                    </tr>

                <?php endforeach; ?>

                </tbody>

            </table>

        </div>

    <?php else: ?>

        <div class="empty">
            No active waiter assignments found.
        </div>

    <?php endif; ?>

</section>

<!-- STAFF DIRECTORY -->

<section class="panel">

    <div class="panel-heading">
        <div>
            <h2>Staff Directory</h2>
            <p>View all registered restaurant employees.</p>
        </div>

        <span class="count-label">
            <?= $staffCount ?> Staff Members
        </span>
    </div>

    <div class="table-toolbar">

        <form method="GET" class="search-box">
            <input
                type="text"
                name="search"
                placeholder="Search name or email..."
                value="<?= e($search) ?>"
            >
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
                            <!-- EDIT LINK: SAME FILE -->
                            <a
                                href="staff.php?edit=<?= (int)$staff["id"] ?>"
                                class="edit-btn"
                            >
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

<script>

const roleSelect = document.getElementById("role_id");
const waiterRange = document.getElementById("waiterRange");

const startTable = document.getElementById("start_table_id");
const endTable = document.getElementById("end_table_id");

function toggleWaiterRange() {

    const selected = roleSelect.options[roleSelect.selectedIndex];
    const role = selected ? selected.dataset.role : "";

    if (role === "WAITER") {

        waiterRange.classList.add("show");

        startTable.required = true;
        endTable.required = true;

    } else {

        waiterRange.classList.remove("show");

        startTable.required = false;
        endTable.required = false;

        startTable.value = "";
        endTable.value = "";
    }
}

roleSelect.addEventListener("change", toggleWaiterRange);
toggleWaiterRange();

</script>

</body>
</html>
