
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

$error = "";
$success = "";

// Current Restaurant Branch
$branchId = 1;

// Create CSRF Token
if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// Load Categories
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

// Form Submission
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // Verify CSRF Token
    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals($_SESSION["csrf_token"], $_POST["csrf_token"])
    ) {
        $error = "Invalid request. Please refresh the page and try again.";

    } else {

        $menuName = trim($_POST["menu_name"] ?? "");
        $categoryId = (int)($_POST["category_id"] ?? 0);
        $description = trim($_POST["description"] ?? "");
        $priceInput = trim($_POST["price"] ?? "");
        $status = isset($_POST["status"]) ? (int)$_POST["status"] : 1;

        // Validate Input
        if ($menuName === "") {
            $error = "Please enter menu name.";

        } elseif ($categoryId <= 0) {
            $error = "Please select a category.";

        } elseif (
            !is_numeric($priceInput) ||
            (float)$priceInput < 0
        ) {
            $error = "Please enter a valid price.";

        } elseif (!in_array($status, [0, 1], true)) {
            $error = "Invalid menu status.";
        }

        // Verify Category Exists
        if ($error === "") {

            $categoryCheck = $conn->prepare("
                SELECT id
                FROM menu_categories
                WHERE id = ? AND status = 1
            ");

            if (!$categoryCheck) {
                $error = "Database error: " . $conn->error;

            } else {

                $categoryCheck->bind_param("i", $categoryId);
                $categoryCheck->execute();

                $categoryExists =
                    $categoryCheck->get_result()->num_rows > 0;

                $categoryCheck->close();

                if (!$categoryExists) {
                    $error = "Selected category does not exist or is inactive.";
                }
            }
        }

        // Validate Price Precision
        if (
            $error === "" &&
            !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $priceInput)
        ) {
            $error = "Price must have no more than 10 digits before the decimal and 2 after it.";
        }

        // Image Upload
        $imagePath = null;
        $projectRoot = dirname(__DIR__, 2);

        if (
            $error === "" &&
            isset($_FILES["menu_image"]) &&
            $_FILES["menu_image"]["error"] !== UPLOAD_ERR_NO_FILE
        ) {

            if ($_FILES["menu_image"]["error"] !== UPLOAD_ERR_OK) {
                $error = "Image upload failed. Please try again.";

            } elseif ($_FILES["menu_image"]["size"] > 5 * 1024 * 1024) {
                $error = "Image size must not exceed 5 MB.";

            } else {

                $tmpFile = $_FILES["menu_image"]["tmp_name"];
                $imageInfo = @getimagesize($tmpFile);

                $allowedMimeTypes = [
                    "image/jpeg" => "jpg",
                    "image/png"  => "png",
                    "image/webp" => "webp"
                ];

                $mimeType = $imageInfo["mime"] ?? "";

                if (
                    !$imageInfo ||
                    !isset($allowedMimeTypes[$mimeType])
                ) {
                    $error = "Only JPG, PNG and WEBP images are allowed.";

                } else {

                    $uploadDirectory =
                        $projectRoot . "/assets/menu_images";

                    if (
                        !is_dir($uploadDirectory) &&
                        !mkdir($uploadDirectory, 0755, true)
                    ) {
                        $error = "Cannot create image upload folder.";

                    } elseif (!is_writable($uploadDirectory)) {
                        $error = "Image upload folder is not writable.";

                    } else {

                        $extension = $allowedMimeTypes[$mimeType];

                        $fileName =
                            bin2hex(random_bytes(16)) . "." . $extension;

                        $destination =
                            $uploadDirectory . "/" . $fileName;

                        if (move_uploaded_file($tmpFile, $destination)) {
                            $imagePath =
                                "assets/menu_images/" . $fileName;

                        } else {
                            $error = "Unable to save uploaded image.";
                        }
                    }
                }
            }
        }

        // Save Menu
        if ($error === "") {

            $price = (float)$priceInput;

            // Menu and Branch Menu must save together
            $conn->begin_transaction();

            try {

                // 1. Insert into menus table
                $stmt = $conn->prepare("
                    INSERT INTO menus
                        (
                            category_id,
                            menu_name,
                            description,
                            image,
                            price,
                            status
                        )
                    VALUES (?, ?, ?, ?, ?, ?)
                ");

                if (!$stmt) {
                    throw new Exception(
                        "Menu prepare failed: " . $conn->error
                    );
                }

                $stmt->bind_param(
                    "isssdi",
                    $categoryId,
                    $menuName,
                    $description,
                    $imagePath,
                    $price,
                    $status
                );

                if (!$stmt->execute()) {
                    throw new Exception(
                        "Unable to save menu: " . $stmt->error
                    );
                }

                // Get newly created Menu ID
                $newMenuId = $conn->insert_id;

                $stmt->close();


                // 2. Automatically insert into branch_menus
                $menuType = "GLOBAL";
                $localName = null;

                // Available follows the Admin Menu Status
                $isAvailable = $status;

                $branchStmt = $conn->prepare("
                    INSERT INTO branch_menus
                        (
                            branch_id,
                            menu_id,
                            menu_type,
                            local_name,
                            price,
                            is_available
                        )
                    VALUES (?, ?, ?, ?, ?, ?)
                ");

                if (!$branchStmt) {
                    throw new Exception(
                        "Branch menu prepare failed: " . $conn->error
                    );
                }

                $branchStmt->bind_param(
                    "iissdi",
                    $branchId,
                    $newMenuId,
                    $menuType,
                    $localName,
                    $price,
                    $isAvailable
                );

                if (!$branchStmt->execute()) {
                    throw new Exception(
                        "Unable to save branch menu: " . $branchStmt->error
                    );
                }

                $branchStmt->close();


                // 3. Commit both inserts
                $conn->commit();

                // Generate new CSRF Token
                $_SESSION["csrf_token"] =
                    bin2hex(random_bytes(32));

                // Redirect after successful save
                header("Location: index.php?added=1");
                exit;

            } catch (Throwable $e) {

                // Rollback both database inserts
                $conn->rollback();

                $error = $e->getMessage();

                // Remove uploaded image if database save failed
                if ($imagePath !== null) {

                    $uploadedFile =
                        $projectRoot . "/" . $imagePath;

                    if (is_file($uploadedFile)) {
                        unlink($uploadedFile);
                    }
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

    <title>Add New Menu</title>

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
            font-size: 24px;
        }

        .admin-name {
            color: #64748b;
            font-size: 14px;
        }

        .heading {
            margin-bottom: 25px;
        }

        .heading h1 {
            font-size: 27px;
            margin-bottom: 8px;
        }

        .heading p {
            color: #718096;
            font-size: 14px;
        }

        .form-card {
            background: white;
            padding: 30px;
            border-radius: 13px;
            max-width: 850px;
            box-shadow: 0 3px 15px rgba(0,0,0,0.04);
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 22px;
        }

        .form-group {
            margin-bottom: 20px;
        }

        .full-width {
            grid-column: 1 / -1;
        }

        label {
            display: block;
            font-size: 14px;
            font-weight: bold;
            margin-bottom: 9px;
            color: #334155;
        }

        .required {
            color: #dc2626;
        }

        input,
        select,
        textarea {
            width: 100%;
            padding: 13px;
            border: 1px solid #dce2ec;
            border-radius: 7px;
            font-size: 14px;
            outline: none;
            background: white;
        }

        input:focus,
        select:focus,
        textarea:focus {
            border-color: #2563eb;
            box-shadow: 0 0 0 3px rgba(37,99,235,0.10);
        }

        textarea {
            resize: vertical;
            min-height: 120px;
        }

        input[type="file"] {
            background: #f8fafc;
        }

        .help-text {
            font-size: 12px;
            color: #94a3b8;
            margin-top: 7px;
        }

        .preview {
            display: none;
            width: 150px;
            height: 120px;
            object-fit: cover;
            border-radius: 9px;
            margin-top: 12px;
            border: 1px solid #e2e8f0;
        }

        .status-box {
            display: flex;
            gap: 25px;
            align-items: center;
            flex-wrap: wrap;
        }

        .radio-option {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 14px;
        }

        .radio-option input {
            width: auto;
        }

        .form-actions {
            display: flex;
            gap: 12px;
            margin-top: 10px;
            padding-top: 22px;
            border-top: 1px solid #edf0f5;
        }

        .btn {
            padding: 12px 20px;
            border-radius: 7px;
            border: none;
            cursor: pointer;
            font-size: 14px;
            font-weight: bold;
            text-decoration: none;
            display: inline-block;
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

        .alert {
            padding: 14px 17px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        .alert-error {
            background: #fee2e2;
            color: #b91c1c;
        }

        .no-category {
            background: #fff7ed;
            color: #9a3412;
            padding: 18px;
            border-radius: 8px;
            margin-bottom: 20px;
            font-size: 14px;
        }

        @media (max-width: 800px) {
            .sidebar {
                width: 190px;
            }

            .main {
                margin-left: 190px;
                padding: 20px;
            }

            .form-grid {
                grid-template-columns: 1fr;
            }

            .full-width {
                grid-column: auto;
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

            .form-card {
                padding: 18px;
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
        <h2>Add New Menu</h2>

        <div class="admin-name">
            Welcome, <?= e($_SESSION["name"] ?? "Admin") ?>
        </div>
    </div>

    <div class="heading">
        <h1>Create Menu Item</h1>
        <p>Add a new food or drink item to your restaurant menu.</p>
    </div>

    <?php if ($error !== ""): ?>

        <div class="alert alert-error">
            <?= e($error) ?>
        </div>

    <?php endif; ?>

    <?php if (count($categories) === 0): ?>

        <div class="no-category">
            <strong>No active categories found.</strong>
            <p>Please create a menu category before adding a menu item.</p>
            <br>
            <a href="categories.php" class="btn btn-primary">
                Manage Categories
            </a>
        </div>

    <?php else: ?>

        <div class="form-card">

            <form method="POST" enctype="multipart/form-data">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION["csrf_token"]) ?>"
                >

                <div class="form-grid">

                    <div class="form-group">

                        <label>
                            Menu Name <span class="required">*</span>
                        </label>

                        <input
                            type="text"
                            name="menu_name"
                            maxlength="150"
                            placeholder="Example: Chicken Fried Rice"
                            value="<?= e($_POST["menu_name"] ?? "") ?>"
                            required
                        >

                    </div>

                    <div class="form-group">

                        <label>
                            Category <span class="required">*</span>
                        </label>

                        <select name="category_id" required>

                            <option value="">Select Category</option>

                            <?php foreach ($categories as $category): ?>

                                <option
                                    value="<?= (int)$category["id"] ?>"
                                    <?= (int)($_POST["category_id"] ?? 0) === (int)$category["id"] ? "selected" : "" ?>
                                >
                                    <?= e($category["category_name"]) ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="form-group full-width">

                        <label>Description</label>

                        <textarea
                            name="description"
                            placeholder="Enter menu description..."
                        ><?= e($_POST["description"] ?? "") ?></textarea>

                    </div>

                    <div class="form-group">

                        <label>
                            Price (MMK) <span class="required">*</span>
                        </label>

                        <input
                            type="number"
                            name="price"
                            min="0"
                            max="9999999999.99"
                            step="0.01"
                            placeholder="Example: 5000"
                            value="<?= e($_POST["price"] ?? "") ?>"
                            required
                        >

                    </div>

                    <div class="form-group">

                        <label>Menu Image</label>

                        <input
                            type="file"
                            name="menu_image"
                            id="menuImage"
                            accept=".jpg,.jpeg,.png,.webp"
                        >

                        <p class="help-text">
                            JPG, PNG or WEBP. Maximum size: 5 MB.
                        </p>

                        <img
                            id="imagePreview"
                            class="preview"
                            alt="Image Preview"
                        >

                    </div>

                    <div class="form-group full-width">

                        <label>Menu Status</label>

                        <div class="status-box">

                            <label class="radio-option">
                                <input
                                    type="radio"
                                    name="status"
                                    value="1"
                                    <?= ($_POST["status"] ?? "1") === "1" ? "checked" : "" ?>
                                >
                                Available
                            </label>

                            <label class="radio-option">
                                <input
                                    type="radio"
                                    name="status"
                                    value="0"
                                    <?= ($_POST["status"] ?? "") === "0" ? "checked" : "" ?>
                                >
                                Unavailable
                            </label>

                        </div>

                    </div>

                </div>

                <div class="form-actions">

                    <button type="submit" class="btn btn-primary">
                        Save Menu
                    </button>

                    <a href="index.php" class="btn btn-secondary">
                        Cancel
                    </a>

                </div>

            </form>

        </div>

    <?php endif; ?>

</div>

<script>
    const menuImage = document.getElementById("menuImage");
    const imagePreview = document.getElementById("imagePreview");

    if (menuImage) {
        menuImage.addEventListener("change", function () {

            const file = this.files[0];

            if (file) {
                imagePreview.src = URL.createObjectURL(file);
                imagePreview.style.display = "block";
            } else {
                imagePreview.style.display = "none";
            }

        });
    }
</script>

</body>
</html>
