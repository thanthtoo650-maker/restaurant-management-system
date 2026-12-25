<?php
session_start();

require_once "../../config/database.php";

// Check Login
if (!isset($_SESSION["user_id"])) {
    header("Location: ../../auth/login.php");
    exit;
}

// Check Admin Role
if (!in_array($_SESSION["role"] ?? "", ["ADMIN", "SUPER_ADMIN"], true)) {
    die("Access Denied!");
}

// CSRF Token
if (empty($_SESSION["menu_delete_csrf"])) {
    $_SESSION["menu_delete_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["menu_delete_csrf"];

// Flash Message
$message = $_SESSION["menu_message"] ?? "";
$messageType = $_SESSION["menu_message_type"] ?? "";

unset(
    $_SESSION["menu_message"],
    $_SESSION["menu_message_type"]
);

// Search and Filter
$search = trim($_GET["search"] ?? "");
$categoryFilter = (int)($_GET["category"] ?? 0);

$searchTerm = "%" . $search . "%";

// Get Categories
$categories = [];

$categoryResult = $conn->query("
    SELECT id, category_name
    FROM menu_categories
    WHERE status = 1
    ORDER BY category_name ASC
");

if ($categoryResult) {
    while ($row = $categoryResult->fetch_assoc()) {
        $categories[] = $row;
    }
}

// Get Menus
$sql = "
    SELECT
        m.id,
        m.menu_name,
        m.description,
        m.image,
        m.price,
        m.status,
        m.category_id,
        c.category_name
    FROM menus m
    INNER JOIN menu_categories c
        ON m.category_id = c.id
    WHERE
        (m.menu_name LIKE ? OR c.category_name LIKE ?)
        AND (? = 0 OR m.category_id = ?)
    ORDER BY m.id DESC
";

$stmt = $conn->prepare($sql);

$stmt->bind_param(
    "ssii",
    $searchTerm,
    $searchTerm,
    $categoryFilter,
    $categoryFilter
);

$stmt->execute();

$result = $stmt->get_result();

$menus = [];
$totalMenus = 0;
$availableMenus = 0;
$unavailableMenus = 0;

while ($row = $result->fetch_assoc()) {
    $menus[] = $row;
    $totalMenus++;

    if ((int)$row["status"] === 1) {
        $availableMenus++;
    } else {
        $unavailableMenus++;
    }
}

$stmt->close();

// Escape HTML
function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        "UTF-8"
    );
}

// Get correct image URL
function getMenuImageUrl($image) {

    $image = trim((string)$image);

    if ($image === "") {
        return "";
    }

    // Supabase or other external HTTPS image URL
    if (preg_match('/^https?:\/\//i', $image)) {
        return $image;
    }

    // Local image path
    return "../../" . ltrim($image, "/");
}
?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Menu Management</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
            font-family: Arial, sans-serif;
        }

        body {
            background: #f4f6fb;
            color: #263248;
        }

        .sidebar {
            width: 240px;
            height: 100vh;
            background: #17243a;
            position: fixed;
            left: 0;
            top: 0;
            padding: 28px 18px;
            color: white;
        }

        .brand {
            font-size: 22px;
            font-weight: bold;
            margin-bottom: 40px;
            padding-left: 10px;
        }

        .sidebar a {
            display: block;
            color: #cbd5e1;
            text-decoration: none;
            padding: 14px 15px;
            margin-bottom: 8px;
            border-radius: 8px;
            font-size: 14px;
        }

        .sidebar a:hover,
        .sidebar a.active {
            background: #29466d;
            color: white;
        }

        .main {
            margin-left: 240px;
            padding: 30px;
        }

        .topbar {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 30px;
        }

        .topbar h2 {
            font-size: 25px;
        }

        .admin-name {
            color: #64748b;
            font-size: 14px;
        }

        .page-heading {
            display: flex;
            justify-content: space-between;
            align-items: center;
            margin-bottom: 25px;
            gap: 15px;
            flex-wrap: wrap;
        }

        .page-heading h1 {
            font-size: 27px;
            margin-bottom: 7px;
        }

        .page-heading p {
            color: #718096;
            font-size: 14px;
        }

        .btn {
            display: inline-block;
            padding: 11px 17px;
            border-radius: 7px;
            text-decoration: none;
            border: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: bold;
        }

        .btn-primary {
            background: #2563eb;
            color: white;
        }

        .btn-primary:hover {
            background: #1d4ed8;
        }

        .btn-secondary {
            background: #e8eef8;
            color: #29466d;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(3, 1fr);
            gap: 18px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            padding: 22px;
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(0,0,0,0.04);
        }

        .stat-card p {
            color: #718096;
            font-size: 14px;
            margin-bottom: 12px;
        }

        .stat-card h2 {
            font-size: 28px;
        }

        .filter-box {
            background: white;
            padding: 20px;
            border-radius: 12px;
            margin-bottom: 22px;
            box-shadow: 0 3px 12px rgba(0,0,0,0.04);
        }

        .filter-form {
            display: flex;
            gap: 12px;
            flex-wrap: wrap;
        }

        .filter-form input,
        .filter-form select {
            padding: 12px;
            border: 1px solid #dce2ec;
            border-radius: 7px;
            font-size: 14px;
            outline: none;
        }

        .filter-form input {
            flex: 1;
            min-width: 200px;
        }

        .filter-form select {
            min-width: 190px;
            background: white;
        }

        .menu-container {
            background: white;
            padding: 22px;
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(0,0,0,0.04);
        }

        .menu-container h3 {
            margin-bottom: 20px;
            font-size: 18px;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 750px;
        }

        th {
            background: #f5f7fb;
            color: #64748b;
            font-size: 13px;
            text-align: left;
            padding: 14px;
        }

        td {
            padding: 14px;
            border-bottom: 1px solid #edf0f5;
            font-size: 14px;
        }

        .menu-image {
            width: 55px;
            height: 55px;
            border-radius: 8px;
            object-fit: cover;
            background: #edf1f7;
            display: block;
        }

        .no-image {
            width: 55px;
            height: 55px;
            border-radius: 8px;
            background: #edf1f7;
            display: flex;
            justify-content: center;
            align-items: center;
            color: #94a3b8;
            font-size: 11px;
        }

        .status {
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .available {
            background: #dcfce7;
            color: #15803d;
        }

        .unavailable {
            background: #fee2e2;
            color: #b91c1c;
        }

        .action-link {
            text-decoration: none;
            font-weight: bold;
            margin-right: 10px;
            font-size: 13px;
        }

        .edit-link {
            color: #2563eb;
        }

        .delete-link {
            color: #dc2626;
            background: none;
            border: none;
            cursor: pointer;
            font-size: 13px;
            font-weight: bold;
        }

        .delete-link:hover {
            color: #991b1b;
            text-decoration: underline;
        }

        .delete-form {
            display: inline;
        }

        .alert {
            padding: 15px 18px;
            border-radius: 9px;
            margin-bottom: 22px;
            font-size: 14px;
            font-weight: bold;
        }

        .alert-success {
            background: #dcfce7;
            color: #166534;
            border: 1px solid #bbf7d0;
        }

        .alert-error {
            background: #fee2e2;
            color: #991b1b;
            border: 1px solid #fecaca;
        }

        .empty {
            text-align: center;
            padding: 45px 15px;
            color: #94a3b8;
        }

        @media (max-width: 800px) {

            .sidebar {
                width: 190px;
            }

            .main {
                margin-left: 190px;
                padding: 20px;
            }

            .stats {
                grid-template-columns: 1fr;
            }
        }

        @media (max-width: 550px) {

            .sidebar {
                width: 65px;
                padding: 20px 7px;
            }

            .brand {
                font-size: 12px;
                padding: 0;
                text-align: center;
            }

            .sidebar a {
                font-size: 11px;
                padding: 12px 5px;
                text-align: center;
            }

            .main {
                margin-left: 65px;
                padding: 15px;
            }

            .topbar {
                align-items: flex-start;
                flex-direction: column;
                gap: 10px;
            }
        }

    </style>

</head>

<body>

<div class="sidebar">

    <div class="brand">RESTAURANT</div>

    <a href="../dashboard.php">Dashboard</a>

    <a href="index.php" class="active">Menu Management</a>

    <a href="categories.php">Categories</a>

    <a href="../staff.php">Staff Management</a>

    <a href="../../auth/logout.php">Logout</a>

</div>


<div class="main">

    <div class="topbar">

        <h2>Menu Management</h2>

        <div class="admin-name">
            Welcome, <?= e($_SESSION["name"] ?? "Admin") ?>
        </div>

    </div>


    <div class="page-heading">

        <div>

            <h1>Restaurant Menus</h1>

            <p>
                Manage your restaurant menu items and prices.
            </p>

        </div>

        <div>

            <a href="categories.php" class="btn btn-secondary">
                Manage Categories
            </a>

            <a href="add.php" class="btn btn-primary">
                + Add New Menu
            </a>

        </div>

    </div>


    <?php if (!empty($message)): ?>

        <div class="alert <?= $messageType === "success" ? "alert-success" : "alert-error" ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>


    <div class="stats">

        <div class="stat-card">
            <p>Total Menu Items</p>
            <h2><?= $totalMenus ?></h2>
        </div>

        <div class="stat-card">
            <p>Available Menus</p>
            <h2><?= $availableMenus ?></h2>
        </div>

        <div class="stat-card">
            <p>Unavailable Menus</p>
            <h2><?= $unavailableMenus ?></h2>
        </div>

    </div>


    <div class="filter-box">

        <form method="GET" class="filter-form">

            <input
                type="text"
                name="search"
                placeholder="Search menu or category..."
                value="<?= e($search) ?>"
            >

            <select name="category">

                <option value="0">All Categories</option>

                <?php foreach ($categories as $category): ?>

                    <option
                        value="<?= (int)$category["id"] ?>"
                        <?= $categoryFilter === (int)$category["id"] ? "selected" : "" ?>
                    >
                        <?= e($category["category_name"]) ?>
                    </option>

                <?php endforeach; ?>

            </select>

            <button type="submit" class="btn btn-primary">
                Search
            </button>

            <a href="index.php" class="btn btn-secondary">
                Reset
            </a>

        </form>

    </div>


    <div class="menu-container">

        <h3>Menu List</h3>

        <div class="table-wrapper">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Image</th>
                        <th>Menu Name</th>
                        <th>Category</th>
                        <th>Price</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (count($menus) > 0): ?>

                    <?php foreach ($menus as $menu): ?>

                        <?php
                            $imageUrl = getMenuImageUrl($menu["image"]);
                        ?>

                        <tr>

                            <td>
                                <?= (int)$menu["id"] ?>
                            </td>

                            <td>

                                <?php if ($imageUrl !== ""): ?>

                                    <img
                                        src="<?= e($imageUrl) ?>"
                                        class="menu-image"
                                        alt="<?= e($menu["menu_name"]) ?>"
                                        loading="lazy"
                                        onerror="this.style.display='none'; this.nextElementSibling.style.display='flex';"
                                    >

                                    <div class="no-image" style="display:none;">
                                        No Image
                                    </div>

                                <?php else: ?>

                                    <div class="no-image">
                                        No Image
                                    </div>

                                <?php endif; ?>

                            </td>

                            <td>
                                <strong>
                                    <?= e($menu["menu_name"]) ?>
                                </strong>
                            </td>

                            <td>
                                <?= e($menu["category_name"]) ?>
                            </td>

                            <td>
                                <?= number_format((float)$menu["price"], 2) ?>
                            </td>

                            <td>

                                <?php if ((int)$menu["status"] === 1): ?>

                                    <span class="status available">
                                        Available
                                    </span>

                                <?php else: ?>

                                    <span class="status unavailable">
                                        Unavailable
                                    </span>

                                <?php endif; ?>

                            </td>

                            <td>

                                <a
                                    href="edit.php?id=<?= (int)$menu["id"] ?>"
                                    class="action-link edit-link"
                                >
                                    Edit
                                </a>

                                <form
                                    action="delete.php"
                                    method="POST"
                                    class="delete-form"
                                    onsubmit="return confirm('Are you sure you want to delete this menu?');"
                                >

                                    <input
                                        type="hidden"
                                        name="id"
                                        value="<?= (int)$menu["id"] ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($csrfToken) ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="delete-link"
                                    >
                                        Delete
                                    </button>

                                </form>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="7" class="empty">
                            No menu items found.
                            Please add a new menu.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>

</body>
</html>
