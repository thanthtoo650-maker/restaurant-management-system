<?php
session_start();

require_once "../../config/database.php";

date_default_timezone_set("Asia/Yangon");

// ============================================
// AUTHENTICATION
// ============================================

if (!isset($_SESSION["user_id"])) {
    header("Location: ../../auth/login.php");
    exit;
}

if (!in_array($_SESSION["role"] ?? "", ["ADMIN", "SUPER_ADMIN"], true)) {
    die("Access Denied!");
}

$error = "";
$success = "";

$branchId = 1;

// ============================================
// SUPABASE CONFIGURATION
// ============================================

$supabaseUrl = rtrim(getenv("SUPABASE_URL") ?: "", "/");
$supabaseKey = getenv("SUPABASE_SECRET_KEY") ?: "";

$storageBucket = "restaurant-images";

// ============================================
// CSRF TOKEN
// ============================================

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// ============================================
// HELPER FUNCTIONS
// ============================================

function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        "UTF-8"
    );
}

// Upload image to Supabase Storage
function uploadMenuImageToSupabase(
    $tmpFile,
    $fileName,
    $mimeType,
    $supabaseUrl,
    $supabaseKey,
    $bucket
) {
    if (!function_exists("curl_init")) {
        throw new Exception("PHP cURL extension is not enabled.");
    }

    if ($supabaseUrl === "" || $supabaseKey === "") {
        throw new Exception("Supabase configuration is missing. Check Railway Variables.");
    }

    $objectPath = "menu_images/" . $fileName;

    $uploadUrl =
        $supabaseUrl .
        "/storage/v1/object/" .
        $bucket . "/" .
        $objectPath;

    $fileContent = file_get_contents($tmpFile);

    if ($fileContent === false) {
        throw new Exception("Unable to read uploaded image.");
    }

    $ch = curl_init($uploadUrl);

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $fileContent,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => [
            "apikey: " . $supabaseKey,
            "Authorization: Bearer " . $supabaseKey,
            "Content-Type: " . $mimeType,
            "x-upsert: false"
        ]
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($response === false || $curlError !== "") {
        throw new Exception("Supabase upload connection failed: " . $curlError);
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $responseData = json_decode($response, true);

        $message = $responseData["message"]
            ?? $responseData["error"]
            ?? "HTTP " . $httpCode;

        throw new Exception("Supabase upload failed: " . $message);
    }

    $publicUrl =
        $supabaseUrl .
        "/storage/v1/object/public/" .
        $bucket . "/" .
        $objectPath;

    return [
        "url" => $publicUrl,
        "path" => $objectPath
    ];
}

// Delete uploaded image if database save fails
function deleteMenuImageFromSupabase(
    $objectPath,
    $supabaseUrl,
    $supabaseKey,
    $bucket
) {
    if (
        $objectPath === "" ||
        $supabaseUrl === "" ||
        $supabaseKey === "" ||
        !function_exists("curl_init")
    ) {
        return false;
    }

    $deleteUrl =
        $supabaseUrl .
        "/storage/v1/object/" .
        $bucket . "/" .
        $objectPath;

    $ch = curl_init($deleteUrl);

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => "DELETE",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => [
            "apikey: " . $supabaseKey,
            "Authorization: Bearer " . $supabaseKey
        ]
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    return $response !== false &&
        $httpCode >= 200 &&
        $httpCode < 300;
}

// ============================================
// LOAD CATEGORIES
// ============================================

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

// ============================================
// FORM SUBMISSION
// ============================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    // Verify CSRF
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

        // ============================================
        // VALIDATE INPUT
        // ============================================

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

        // Verify category
        if ($error === "") {

            $categoryCheck = $conn->prepare("
                SELECT id
                FROM menu_categories
                WHERE id = ? AND status = 1
            ");

            $categoryCheck->bind_param("i", $categoryId);
            $categoryCheck->execute();

            $categoryExists =
                $categoryCheck->get_result()->num_rows > 0;

            $categoryCheck->close();

            if (!$categoryExists) {
                $error = "Selected category does not exist or is inactive.";
            }
        }

        // Validate price precision
        if (
            $error === "" &&
            !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $priceInput)
        ) {
            $error = "Price must have no more than 10 digits before the decimal and 2 after it.";
        }

        // ============================================
        // SUPABASE IMAGE UPLOAD
        // ============================================

        $imagePath = null;
        $uploadedObjectPath = null;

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

                    try {

                        $extension = $allowedMimeTypes[$mimeType];

                        $fileName =
                            bin2hex(random_bytes(16)) . "." . $extension;

                        $uploadResult = uploadMenuImageToSupabase(
                            $tmpFile,
                            $fileName,
                            $mimeType,
                            $supabaseUrl,
                            $supabaseKey,
                            $storageBucket
                        );

                        // Save public URL in database
                        $imagePath = $uploadResult["url"];

                        // Keep object path for cleanup
                        $uploadedObjectPath = $uploadResult["path"];

                    } catch (Throwable $e) {

                        error_log("Menu Image Upload Error: " . $e->getMessage());

                        $error = $e->getMessage();
                    }
                }
            }
        }

        // ============================================
        // SAVE MENU AND BRANCH MENU
        // ============================================

        if ($error === "") {

            $price = (float)$priceInput;

            $conn->begin_transaction();

            try {

                // 1. Insert into menus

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

                $stmt->bind_param(
                    "isssdi",
                    $categoryId,
                    $menuName,
                    $description,
                    $imagePath,
                    $price,
                    $status
                );

                $stmt->execute();

                $newMenuId = $conn->insert_id;

                $stmt->close();

                // 2. Insert into branch_menus

                $menuType = "GLOBAL";
                $localName = null;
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

                $branchStmt->bind_param(
                    "iissdi",
                    $branchId,
                    $newMenuId,
                    $menuType,
                    $localName,
                    $price,
                    $isAvailable
                );

                $branchStmt->execute();

                $branchStmt->close();

                // 3. Commit

                $conn->commit();

                $_SESSION["csrf_token"] =
                    bin2hex(random_bytes(32));

                header("Location: index.php?added=1");
                exit;

            } catch (Throwable $e) {

                $conn->rollback();

                error_log("Menu Save Error: " . $e->getMessage());

                $error = "Unable to save menu. Please check the database and try again.";

                // Delete uploaded Supabase image
                if ($uploadedObjectPath !== null) {

                    deleteMenuImageFromSupabase(
                        $uploadedObjectPath,
                        $supabaseUrl,
                        $supabaseKey,
                        $storageBucket
                    );
                }
            }
        }
    }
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
                            Images will be stored in Supabase Cloud Storage.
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

                if (file.size > 5 * 1024 * 1024) {
                    alert("Image size must not exceed 5 MB.");
                    this.value = "";
                    imagePreview.style.display = "none";
                    return;
                }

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
