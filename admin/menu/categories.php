
<?php
session_start();

require_once "../../config/database.php";

// Check Login
if (!isset($_SESSION["user_id"])) {
    header("Location: ../../auth/login.php");
    exit;
}

// Check Admin Role
if (!in_array($_SESSION["role"] ?? "", ["ADMIN", "SUPER_ADMIN"])) {
    die("Access Denied!");
}

// CSRF Token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["csrf_token"];

$message = "";
$messageType = "";

// Escape HTML
function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        "UTF-8"
    );
}

// Redirect
function redirectCategories() {
    header("Location: categories.php");
    exit;
}

// Handle POST Requests
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $token = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $token)) {

        $_SESSION["category_message"] = "Invalid security token. Please try again.";
        $_SESSION["category_message_type"] = "error";

        redirectCategories();
    }

    $action = $_POST["action"] ?? "";

    // =====================================
    // ADD CATEGORY
    // =====================================

    if ($action === "add") {

        $categoryName = trim($_POST["category_name"] ?? "");
        $description = trim($_POST["description"] ?? "");

        if ($categoryName === "") {

            $message = "Please enter a category name.";
            $messageType = "error";

        } elseif (mb_strlen($categoryName) > 100) {

            $message = "Category name must not exceed 100 characters.";
            $messageType = "error";

        } elseif (mb_strlen($description) > 1000) {

            $message = "Description must not exceed 1000 characters.";
            $messageType = "error";

        } else {

            $stmt = $conn->prepare("
                SELECT id
                FROM menu_categories
                WHERE category_name = ?
                LIMIT 1
            ");

            $stmt->bind_param("s", $categoryName);
            $stmt->execute();

            $duplicate = $stmt->get_result()->num_rows > 0;

            $stmt->close();

            if ($duplicate) {

                $message = "This category name already exists.";
                $messageType = "error";

            } else {

                $stmt = $conn->prepare("
                    INSERT INTO menu_categories
                    (category_name, description, status)
                    VALUES (?, ?, 1)
                ");

                $stmt->bind_param(
                    "ss",
                    $categoryName,
                    $description
                );

                if ($stmt->execute()) {

                    $stmt->close();

                    $_SESSION["category_message"] = "Category added successfully.";
                    $_SESSION["category_message_type"] = "success";

                    redirectCategories();

                } else {

                    $message = "Unable to add category.";
                    $messageType = "error";
                }

                $stmt->close();
            }
        }
    }

    // =====================================
    // UPDATE CATEGORY
    // =====================================

    elseif ($action === "update") {

        $categoryId = filter_input(
            INPUT_POST,
            "category_id",
            FILTER_VALIDATE_INT
        );

        $categoryName = trim($_POST["category_name"] ?? "");
        $description = trim($_POST["description"] ?? "");

        if (!$categoryId || $categoryId <= 0) {

            $message = "Invalid category ID.";
            $messageType = "error";

        } elseif ($categoryName === "") {

            $message = "Please enter a category name.";
            $messageType = "error";

        } elseif (mb_strlen($categoryName) > 100) {

            $message = "Category name must not exceed 100 characters.";
            $messageType = "error";

        } elseif (mb_strlen($description) > 1000) {

            $message = "Description must not exceed 1000 characters.";
            $messageType = "error";

        } else {

            $stmt = $conn->prepare("
                SELECT id
                FROM menu_categories
                WHERE category_name = ?
                AND id != ?
                LIMIT 1
            ");

            $stmt->bind_param(
                "si",
                $categoryName,
                $categoryId
            );

            $stmt->execute();

            $duplicate = $stmt->get_result()->num_rows > 0;

            $stmt->close();

            if ($duplicate) {

                $message = "Another category already uses this name.";
                $messageType = "error";

            } else {

                $stmt = $conn->prepare("
                    UPDATE menu_categories
                    SET category_name = ?,
                        description = ?
                    WHERE id = ?
                ");

                $stmt->bind_param(
                    "ssi",
                    $categoryName,
                    $description,
                    $categoryId
                );

                if ($stmt->execute()) {

                    $stmt->close();

                    $_SESSION["category_message"] = "Category updated successfully.";
                    $_SESSION["category_message_type"] = "success";

                    redirectCategories();

                } else {

                    $message = "Unable to update category.";
                    $messageType = "error";
                }

                $stmt->close();
            }
        }
    }

    // =====================================
    // DELETE CATEGORY
    // =====================================

    elseif ($action === "delete") {

        $categoryId = filter_input(
            INPUT_POST,
            "category_id",
            FILTER_VALIDATE_INT
        );

        if (!$categoryId || $categoryId <= 0) {

            $message = "Invalid category ID.";
            $messageType = "error";

        } else {

            try {

                $conn->begin_transaction();

                // Lock category row
                $stmt = $conn->prepare("
                    SELECT id
                    FROM menu_categories
                    WHERE id = ?
                    FOR UPDATE
                ");

                $stmt->bind_param("i", $categoryId);
                $stmt->execute();

                $category = $stmt->get_result()->fetch_assoc();

                $stmt->close();

                if (!$category) {

                    $conn->rollback();

                    $_SESSION["category_message"] = "Category not found.";
                    $_SESSION["category_message_type"] = "error";

                    redirectCategories();
                }

                // Check existing menus
                $stmt = $conn->prepare("
                    SELECT COUNT(*) AS total
                    FROM menus
                    WHERE category_id = ?
                ");

                $stmt->bind_param("i", $categoryId);
                $stmt->execute();

                $menuCount = (int)$stmt->get_result()
                    ->fetch_assoc()["total"];

                $stmt->close();

                if ($menuCount > 0) {

                    $conn->rollback();

                    $_SESSION["category_message"] =
                        "Cannot delete this category because it contains "
                        . $menuCount
                        . " menu item(s). Please deactivate it instead.";

                    $_SESSION["category_message_type"] = "error";

                    redirectCategories();
                }

                // Delete category
                $stmt = $conn->prepare("
                    DELETE FROM menu_categories
                    WHERE id = ?
                ");

                $stmt->bind_param("i", $categoryId);
                $stmt->execute();

                $stmt->close();

                $conn->commit();

                $_SESSION["category_message"] = "Category deleted successfully.";
                $_SESSION["category_message_type"] = "success";

                redirectCategories();

            } catch (Throwable $e) {

                $conn->rollback();

                error_log("Category Delete Error: " . $e->getMessage());

                $_SESSION["category_message"] =
                    "Unable to delete category. Please try again.";

                $_SESSION["category_message_type"] = "error";

                redirectCategories();
            }
        }
    }

    // =====================================
    // TOGGLE CATEGORY STATUS
    // =====================================

    elseif ($action === "toggle_status") {

        $categoryId = filter_input(
            INPUT_POST,
            "category_id",
            FILTER_VALIDATE_INT
        );

        if (!$categoryId || $categoryId <= 0) {

            $message = "Invalid category ID.";
            $messageType = "error";

        } else {

            $stmt = $conn->prepare("
                SELECT status
                FROM menu_categories
                WHERE id = ?
                LIMIT 1
            ");

            $stmt->bind_param("i", $categoryId);
            $stmt->execute();

            $category = $stmt->get_result()->fetch_assoc();

            $stmt->close();

            if (!$category) {

                $message = "Category not found.";
                $messageType = "error";

            } else {

                $newStatus = ((int)$category["status"] === 1) ? 0 : 1;

                $stmt = $conn->prepare("
                    UPDATE menu_categories
                    SET status = ?
                    WHERE id = ?
                ");

                $stmt->bind_param(
                    "ii",
                    $newStatus,
                    $categoryId
                );

                if ($stmt->execute()) {

                    $stmt->close();

                    $_SESSION["category_message"] =
                        $newStatus === 1
                        ? "Category activated successfully."
                        : "Category deactivated successfully.";

                    $_SESSION["category_message_type"] = "success";

                    redirectCategories();

                } else {

                    $message = "Unable to change category status.";
                    $messageType = "error";
                }

                $stmt->close();
            }
        }
    }

    else {

        $message = "Invalid request.";
        $messageType = "error";
    }
}

// =====================================
// FLASH MESSAGE
// =====================================

if (isset($_SESSION["category_message"])) {

    $message = $_SESSION["category_message"];
    $messageType = $_SESSION["category_message_type"] ?? "success";

    unset(
        $_SESSION["category_message"],
        $_SESSION["category_message_type"]
    );
}

// =====================================
// SEARCH AND FILTER
// =====================================

$search = trim($_GET["search"] ?? "");
$statusFilter = $_GET["status"] ?? "all";

if (!in_array($statusFilter, ["all", "1", "0"], true)) {
    $statusFilter = "all";
}

// =====================================
// EDIT CATEGORY DATA
// =====================================

$editCategory = null;

$editId = filter_input(
    INPUT_GET,
    "edit",
    FILTER_VALIDATE_INT
);

if ($editId && $editId > 0) {

    $stmt = $conn->prepare("
        SELECT id, category_name, description, status
        FROM menu_categories
        WHERE id = ?
        LIMIT 1
    ");

    $stmt->bind_param("i", $editId);
    $stmt->execute();

    $editCategory = $stmt->get_result()->fetch_assoc();

    $stmt->close();
}

// =====================================
// CATEGORY STATISTICS
// =====================================

$statsResult = $conn->query("
    SELECT
        COUNT(*) AS total,
        SUM(CASE WHEN status = 1 THEN 1 ELSE 0 END) AS active,
        SUM(CASE WHEN status = 0 THEN 1 ELSE 0 END) AS inactive
    FROM menu_categories
");

$stats = $statsResult
    ? $statsResult->fetch_assoc()
    : ["total" => 0, "active" => 0, "inactive" => 0];

// =====================================
// GET CATEGORY LIST
// =====================================

$sql = "
    SELECT
        c.id,
        c.category_name,
        c.description,
        c.status,
        COUNT(m.id) AS menu_count
    FROM menu_categories c
    LEFT JOIN menus m
        ON c.id = m.category_id
    WHERE c.category_name LIKE ?
";

$params = ["%" . $search . "%"];
$types = "s";

if ($statusFilter !== "all") {

    $sql .= " AND c.status = ?";

    $params[] = (int)$statusFilter;
    $types .= "i";
}

$sql .= "
    GROUP BY
        c.id,
        c.category_name,
        c.description,
        c.status
    ORDER BY c.id DESC
";

$stmt = $conn->prepare($sql);

$stmt->bind_param($types, ...$params);
$stmt->execute();

$result = $stmt->get_result();

$categories = [];

while ($row = $result->fetch_assoc()) {
    $categories[] = $row;
}

$stmt->close();

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Category Management</title>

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
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 25px;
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
            border: none;
            text-decoration: none;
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

        .btn-danger {
            background: #fee2e2;
            color: #b91c1c;
        }

        .btn-danger:hover {
            background: #fecaca;
        }

        .btn-success {
            background: #dcfce7;
            color: #15803d;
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

        .content-grid {
            display: grid;
            grid-template-columns: minmax(280px, 0.85fr) minmax(0, 1.8fr);
            gap: 22px;
            align-items: start;
        }

        .panel {
            background: white;
            padding: 22px;
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(0,0,0,0.04);
        }

        .panel h3 {
            font-size: 18px;
            margin-bottom: 20px;
        }

        .form-group {
            margin-bottom: 17px;
        }

        .form-group label {
            display: block;
            font-size: 14px;
            font-weight: bold;
            margin-bottom: 8px;
        }

        .form-group input,
        .form-group textarea {
            width: 100%;
            padding: 12px;
            border: 1px solid #dce2ec;
            border-radius: 7px;
            font-size: 14px;
            outline: none;
        }

        .form-group input:focus,
        .form-group textarea:focus {
            border-color: #2563eb;
        }

        .form-group textarea {
            resize: vertical;
            min-height: 110px;
        }

        .form-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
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

        .filter-form {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
            margin-bottom: 20px;
        }

        .filter-form input,
        .filter-form select {
            padding: 11px 12px;
            border: 1px solid #dce2ec;
            border-radius: 7px;
            font-size: 14px;
            outline: none;
        }

        .filter-form input {
            flex: 1;
            min-width: 160px;
        }

        .filter-form select {
            min-width: 140px;
            background: white;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 650px;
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

        .status {
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .active-status {
            background: #dcfce7;
            color: #15803d;
        }

        .inactive-status {
            background: #fee2e2;
            color: #b91c1c;
        }

        .action-links {
            display: flex;
            gap: 8px;
            align-items: center;
            flex-wrap: wrap;
        }

        .action-links a {
            text-decoration: none;
            font-size: 13px;
            font-weight: bold;
        }

        .edit-link {
            color: #2563eb;
        }

        .empty {
            text-align: center;
            padding: 35px 15px;
            color: #94a3b8;
        }

        .hint {
            color: #718096;
            font-size: 12px;
            line-height: 1.6;
            margin-top: 15px;
        }

        @media (max-width: 1050px) {
            .content-grid {
                grid-template-columns: 1fr;
            }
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

    <a href="index.php">Menu Management</a>

    <a href="categories.php" class="active">Categories</a>

    <a href="../staff.php">Staff Management</a>

    <a href="../../auth/logout.php">Logout</a>

</div>


<div class="main">

    <div class="topbar">

        <h2>Category Management</h2>

        <div class="admin-name">
            Welcome, <?= e($_SESSION["name"] ?? "Admin") ?>
        </div>

    </div>


    <div class="page-heading">

        <div>

            <h1>Menu Categories</h1>

            <p>
                Organize and manage your restaurant menu categories.
            </p>

        </div>

        <a href="index.php" class="btn btn-secondary">
            Back to Menu List
        </a>

    </div>


    <?php if ($message !== ""): ?>

        <div class="alert <?= $messageType === "success" ? "alert-success" : "alert-error" ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>


    <div class="stats">

        <div class="stat-card">
            <p>Total Categories</p>
            <h2><?= (int)$stats["total"] ?></h2>
        </div>

        <div class="stat-card">
            <p>Active Categories</p>
            <h2><?= (int)$stats["active"] ?></h2>
        </div>

        <div class="stat-card">
            <p>Inactive Categories</p>
            <h2><?= (int)$stats["inactive"] ?></h2>
        </div>

    </div>


    <div class="content-grid">

        <!-- ADD / EDIT CATEGORY -->

        <div class="panel">

            <h3>
                <?= $editCategory ? "Edit Category" : "Add New Category" ?>
            </h3>

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($csrfToken) ?>"
                >

                <input
                    type="hidden"
                    name="action"
                    value="<?= $editCategory ? "update" : "add" ?>"
                >

                <?php if ($editCategory): ?>

                    <input
                        type="hidden"
                        name="category_id"
                        value="<?= (int)$editCategory["id"] ?>"
                    >

                <?php endif; ?>


                <div class="form-group">

                    <label>Category Name</label>

                    <input
                        type="text"
                        name="category_name"
                        maxlength="100"
                        placeholder="Enter category name"
                        value="<?= e($editCategory["category_name"] ?? "") ?>"
                        required
                    >

                </div>


                <div class="form-group">

                    <label>Description</label>

                    <textarea
                        name="description"
                        maxlength="1000"
                        placeholder="Enter category description..."
                    ><?= e($editCategory["description"] ?? "") ?></textarea>

                </div>


                <div class="form-actions">

                    <button type="submit" class="btn btn-primary">
                        <?= $editCategory ? "Update Category" : "Add Category" ?>
                    </button>

                    <?php if ($editCategory): ?>

                        <a href="categories.php" class="btn btn-secondary">
                            Cancel
                        </a>

                    <?php endif; ?>

                </div>

            </form>

            <p class="hint">
                Inactive categories cannot be selected when adding a new menu.
                Existing menu records will be preserved.
            </p>

        </div>


        <!-- CATEGORY LIST -->

        <div class="panel">

            <h3>Category List</h3>

            <form method="GET" class="filter-form">

                <input
                    type="text"
                    name="search"
                    placeholder="Search category..."
                    value="<?= e($search) ?>"
                >

                <select name="status">

                    <option value="all" <?= $statusFilter === "all" ? "selected" : "" ?>>
                        All Status
                    </option>

                    <option value="1" <?= $statusFilter === "1" ? "selected" : "" ?>>
                        Active
                    </option>

                    <option value="0" <?= $statusFilter === "0" ? "selected" : "" ?>>
                        Inactive
                    </option>

                </select>

                <button type="submit" class="btn btn-primary">
                    Search
                </button>

                <a href="categories.php" class="btn btn-secondary">
                    Reset
                </a>

            </form>


            <div class="table-wrapper">

                <table>

                    <thead>

                        <tr>
                            <th>ID</th>
                            <th>Category</th>
                            <th>Menu Items</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>

                    </thead>


                    <tbody>

                    <?php if (count($categories) > 0): ?>

                        <?php foreach ($categories as $category): ?>

                            <tr>

                                <td>
                                    <?= (int)$category["id"] ?>
                                </td>

                                <td>

                                    <strong>
                                        <?= e($category["category_name"]) ?>
                                    </strong>

                                    <?php if (!empty($category["description"])): ?>

                                        <div class="hint">
                                            <?= e($category["description"]) ?>
                                        </div>

                                    <?php endif; ?>

                                </td>

                                <td>
                                    <?= (int)$category["menu_count"] ?>
                                </td>

                                <td>

                                    <?php if ((int)$category["status"] === 1): ?>

                                        <span class="status active-status">
                                            Active
                                        </span>

                                    <?php else: ?>

                                        <span class="status inactive-status">
                                            Inactive
                                        </span>

                                    <?php endif; ?>

                                </td>

                                <td>

                                    <div class="action-links">

                                        <!-- EDIT -->

                                        <a
                                            href="categories.php?edit=<?= (int)$category["id"] ?>"
                                            class="edit-link"
                                        >
                                            Edit
                                        </a>


                                        <!-- ACTIVATE / DEACTIVATE -->

                                        <form
                                            method="POST"
                                            onsubmit="return confirm('Are you sure you want to change this category status?');"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="toggle_status"
                                            >

                                            <input
                                                type="hidden"
                                                name="category_id"
                                                value="<?= (int)$category["id"] ?>"
                                            >

                                            <?php if ((int)$category["status"] === 1): ?>

                                                <button
                                                    type="submit"
                                                    class="btn btn-danger"
                                                >
                                                    Deactivate
                                                </button>

                                            <?php else: ?>

                                                <button
                                                    type="submit"
                                                    class="btn btn-success"
                                                >
                                                    Activate
                                                </button>

                                            <?php endif; ?>

                                        </form>


                                        <!-- DELETE -->

                                        <form
                                            method="POST"
                                            onsubmit="return confirm('Are you sure you want to delete this category? Categories containing menu items cannot be deleted.');"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="action"
                                                value="delete"
                                            >

                                            <input
                                                type="hidden"
                                                name="category_id"
                                                value="<?= (int)$category["id"] ?>"
                                            >

                                            <button
                                                type="submit"
                                                class="btn btn-danger"
                                            >
                                                Delete
                                            </button>

                                        </form>

                                    </div>

                                </td>

                            </tr>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <tr>

                            <td colspan="5" class="empty">
                                No categories found.
                            </td>

                        </tr>

                    <?php endif; ?>

                    </tbody>

                </table>

            </div>

        </div>

    </div>

</div>

</body>
</html>
