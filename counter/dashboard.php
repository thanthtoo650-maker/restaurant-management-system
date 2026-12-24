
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
    die("Access Denied");
}

// Count records safely
function getCount($conn, $sql) {
    $result = $conn->query($sql);

    if (!$result) {
        error_log("[ADMIN_DASHBOARD_COUNT_ERROR] " . $conn->error);
        return 0;
    }

    $row = $result->fetch_assoc();
    return (int)($row["total"] ?? 0);
}

// Total Staff
$staffCount = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM user_roles ur
    INNER JOIN roles r ON ur.role_id = r.id
    WHERE r.role_name IN ('COUNTER', 'KITCHEN', 'WAITER')
");

// Total Tables - Branch 1
$branchId = 1;

$tableQuery = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM restaurant_tables
    WHERE branch_id = ?
");

$tableQuery->bind_param("i", $branchId);
$tableQuery->execute();

$tableResult = $tableQuery->get_result()->fetch_assoc();
$tableCount = (int)($tableResult["total"] ?? 0);

$tableQuery->close();

// Total Menu Items
$menuCount = getCount($conn, "
    SELECT COUNT(*) AS total
    FROM menus
");

// Total Orders - Orders received by Kitchen
$orderCount = getCount($conn, "
    SELECT COUNT(DISTINCT order_id) AS total
    FROM kitchen_tasks
    WHERE branch_id = 1
");

// Current Admin Name
$adminName = $_SESSION["name"] ?? "Restaurant Admin";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Admin Dashboard | Restaurant Management</title>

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

/* Sidebar */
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
    padding: 0 10px 30px;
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
    margin: 30px 10px 12px;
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
    transition: .2s;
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

/* Main */
.main {
    flex: 1;
    min-width: 0;
}

.topbar {
    min-height: 76px;
    background: white;
    display: flex;
    justify-content: space-between;
    align-items: center;
    padding: 0 38px;
    border-bottom: 1px solid #e8edf4;
    gap: 15px;
}

.topbar-title {
    color: #718096;
    font-size: 14px;
}

.admin-info {
    display: flex;
    align-items: center;
    gap: 11px;
}

.avatar {
    width: 40px;
    height: 40px;
    background: #e9efff;
    color: #3156a3;
    display: grid;
    place-items: center;
    border-radius: 50%;
    font-weight: 700;
}

.admin-info strong {
    display: block;
    font-size: 13px;
}

.admin-info small {
    color: #8290a4;
    font-size: 11px;
}

/* Content */
.content {
    max-width: 1350px;
    margin: auto;
    padding: 35px 38px;
}

.welcome {
    background: linear-gradient(120deg, #17243b, #31577d);
    color: white;
    border-radius: 14px;
    padding: 30px;
    margin-bottom: 30px;
    box-shadow: 0 5px 18px rgba(23,36,59,.12);
}

.welcome h1 {
    font-size: 27px;
    margin-bottom: 9px;
}

.welcome p {
    color: #d4dfec;
    font-size: 14px;
}

.section-title {
    font-size: 21px;
    margin-bottom: 20px;
    color: #25334a;
}

/* Statistics */
.stats {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 35px;
}

.stat-card {
    background: white;
    border: 1px solid #e9edf4;
    border-radius: 12px;
    padding: 16px;
    box-shadow: 0 3px 12px rgba(20,40,80,.035);
    min-width: 0;
    min-height: 125px;
}

.stat-card-link {
    display: block;
    text-decoration: none;
    color: inherit;
    transition: .2s;
}

.stat-card-link:hover {
    transform: translateY(-4px);
    border-color: #9bb7e8;
    box-shadow: 0 8px 22px rgba(20,40,80,.09);
}

.stat-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 8px;
}

.stat-label {
    color: #8290a4;
    font-size: 12px;
}

.stat-icon {
    width: 36px;
    height: 36px;
    border-radius: 9px;
    display: grid;
    place-items: center;
    font-size: 17px;
    flex-shrink: 0;
}

.icon-blue { background: #edf2ff; }
.icon-orange { background: #fff2df; }
.icon-purple { background: #f0ebff; }
.icon-green { background: #e1f6ed; }

.stat-number {
    font-size: 26px;
    font-weight: 700;
    margin-top: 10px;
    color: #25334a;
    overflow-wrap: anywhere;
}

.stat-note {
    color: #8290a4;
    font-size: 10px;
    margin-top: 6px;
    line-height: 1.4;
}

/* Management */
.management-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 20px;
}

.module-card {
    background: white;
    border: 1px solid #e9edf4;
    border-radius: 13px;
    padding: 25px;
    text-decoration: none;
    color: inherit;
    transition: .2s;
    box-shadow: 0 3px 12px rgba(20,40,80,.035);
    display: block;
}

.module-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 8px 22px rgba(20,40,80,.09);
    border-color: #cbd8f0;
}

.module-icon {
    width: 46px;
    height: 46px;
    display: grid;
    place-items: center;
    border-radius: 12px;
    font-size: 22px;
    margin-bottom: 17px;
    background: #edf2ff;
}

.module-card h3 {
    font-size: 16px;
    margin-bottom: 9px;
}

.module-card p {
    color: #8290a4;
    font-size: 13px;
    line-height: 1.6;
}

.module-arrow {
    display: block;
    margin-top: 18px;
    color: #3156a3;
    font-size: 12px;
    font-weight: 700;
}

.footer {
    text-align: center;
    padding: 28px 10px;
    color: #a0aabc;
    font-size: 11px;
}

/* Responsive */
@media(max-width: 1050px) {
    .stats {
        grid-template-columns: repeat(2, 1fr);
    }

    .management-grid {
        grid-template-columns: repeat(2, 1fr);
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
        margin-top: 17px;
    }

    .topbar {
        padding: 15px;
        flex-wrap: wrap;
    }

    .content {
        padding: 20px 14px;
    }

    .welcome {
        padding: 22px;
    }

    .welcome h1 {
        font-size: 21px;
    }

    .stats,
    .management-grid {
        grid-template-columns: 1fr;
    }
}
</style>
</head>

<body>

<div class="layout">

    <!-- Sidebar -->
    <aside class="sidebar">

        <div class="brand">
            <div class="brand-icon">🍽</div>
            <div>
                <h2>Restaurant MS</h2>
                <p>Management System</p>
            </div>
        </div>

        <div class="menu-label">MAIN MENU</div>

        <a href="dashboard.php" class="nav-link active">
            <span class="nav-icon">▦</span>
            Dashboard
        </a>

        <a href="staff.php" class="nav-link">
            <span class="nav-icon">♙</span>
            Staff Management
        </a>

        <div class="menu-label">MANAGEMENT</div>

        <a href="menu/index.php" class="nav-link">
            <span class="nav-icon">🍽</span>
            Menu Management
        </a>

        <a href="menu/categories.php" class="nav-link">
            <span class="nav-icon">📂</span>
            Category Management
        </a>

        <!-- FIXED TABLE & QR LINK -->
        <a href="tables/index.php" class="nav-link">
            <span class="nav-icon">▤</span>
            Table & QR Management
        </a>

        <a href="#order-management" class="nav-link">
            <span class="nav-icon">🧾</span>
            Order Management
        </a>

        <a href="#payment-management" class="nav-link">
            <span class="nav-icon">💳</span>
            Payment Management
        </a>

        <a href="#reports" class="nav-link">
            <span class="nav-icon">▥</span>
            Reports
        </a>

        <div class="menu-label">ACCOUNT</div>

        <a href="../auth/logout.php" class="nav-link">
            <span class="nav-icon">⇥</span>
            Logout
        </a>

    </aside>

    <!-- Main -->
    <main class="main">

        <header class="topbar">

            <div class="topbar-title">
                Restaurant Management / Dashboard
            </div>

            <div class="admin-info">

                <div class="avatar">
                    <?= e(strtoupper(substr($adminName, 0, 1))) ?>
                </div>

                <div>
                    <strong><?= e($adminName) ?></strong>
                    <small>Administrator</small>
                </div>

            </div>

        </header>

        <div class="content">

            <section class="welcome">
                <h1>Welcome, <?= e($adminName) ?>!</h1>
                <p>Restaurant Management System | Single Restaurant</p>
            </section>

            <h2 class="section-title">Dashboard Overview</h2>

            <section class="stats">

                <!-- Total Staff -->
                <div class="stat-card">

                    <div class="stat-top">
                        <span class="stat-label">Total Staff</span>
                        <div class="stat-icon icon-blue">♙</div>
                    </div>

                    <div class="stat-number">
                        <?= number_format($staffCount) ?>
                    </div>

                </div>

                <!-- Total Tables -->
                <a href="tables/index.php"
                   class="stat-card stat-card-link">

                    <div class="stat-top">
                        <span class="stat-label">Total Tables</span>
                        <div class="stat-icon icon-orange">▤</div>
                    </div>

                    <div class="stat-number">
                        <?= number_format($tableCount) ?>
                    </div>

                    <div class="stat-note">
                        Click to manage tables and QR codes →
                    </div>

                </a>

                <!-- Total Menu Items -->
                <div class="stat-card">

                    <div class="stat-top">
                        <span class="stat-label">Total Menu Items</span>
                        <div class="stat-icon icon-purple">🍽</div>
                    </div>

                    <div class="stat-number">
                        <?= number_format($menuCount) ?>
                    </div>

                </div>

                <!-- Total Orders -->
                <a href="monthly_orders.php"
                   class="stat-card stat-card-link">

                    <div class="stat-top">
                        <span class="stat-label">Total Orders</span>
                        <div class="stat-icon icon-green">🧾</div>
                    </div>

                    <div class="stat-number">
                        <?= number_format($orderCount) ?>
                    </div>

                    <div class="stat-note">
                        Orders received by Kitchen · Click to view →
                    </div>

                </a>

            </section>

            <h2 class="section-title">Management</h2>

            <section class="management-grid">

                <a href="staff.php" class="module-card">

                    <div class="module-icon">👥</div>

                    <h3>Staff Management</h3>

                    <p>
                        Create staff accounts and assign staff roles.
                    </p>

                    <span class="module-arrow">
                        Manage Staff →
                    </span>

                </a>

                <a href="menu/index.php" class="module-card">

                    <div class="module-icon">🍽</div>

                    <h3>Menu Management</h3>

                    <p>
                        Manage food menus, prices and availability.
                    </p>

                    <span class="module-arrow">
                        Manage Menu →
                    </span>

                </a>

                <a href="menu/categories.php" class="module-card">

                    <div class="module-icon">📂</div>

                    <h3>Category Management</h3>

                    <p>
                        Add, edit, activate and deactivate menu categories.
                    </p>

                    <span class="module-arrow">
                        Manage Categories →
                    </span>

                </a>

                <!-- FIXED TABLE & QR MANAGEMENT CARD -->
                <a href="tables/index.php" class="module-card">

                    <div class="module-icon">🪑</div>

                    <h3>Table & QR Management</h3>

                    <p>
                        View all restaurant tables, create missing tables,
                        edit table capacity and manage individual QR codes.
                    </p>

                    <span class="module-arrow">
                        Manage Tables & QR →
                    </span>

                </a>

                <a href="#order-management" class="module-card">

                    <div class="module-icon">🧾</div>

                    <h3>Order Management</h3>

                    <p>
                        View and manage customer orders.
                    </p>

                    <span class="module-arrow">
                        Manage Orders →
                    </span>

                </a>

                <a href="#payment-management" class="module-card">

                    <div class="module-icon">💳</div>

                    <h3>Payment Management</h3>

                    <p>
                        Manage payments and payment verification.
                    </p>

                    <span class="module-arrow">
                        Manage Payments →
                    </span>

                </a>

                <a href="#reports" class="module-card">

                    <div class="module-icon">📊</div>

                    <h3>Sales Reports</h3>

                    <p>
                        View restaurant sales and order reports.
                    </p>

                    <span class="module-arrow">
                        View Reports →
                    </span>

                </a>

            </section>

            <div class="footer">
                Restaurant Management System © 2026
            </div>

        </div>

    </main>

</div>

</body>
</html>
