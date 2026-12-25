<?php
session_start();

require_once "../../config/database.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: ../../auth/login.php");
    exit;
}

if (!in_array($_SESSION["role"] ?? "", ["ADMIN", "SUPER_ADMIN"], true)) {
    die("Access Denied!");
}

date_default_timezone_set("Asia/Yangon");

$menuId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$menuId || $menuId <= 0) {
    header("Location: index.php");
    exit;
}

$error = "";

// ==========================================
// CONFIGURATION
// ==========================================

$supabaseUrl = rtrim(getenv("SUPABASE_URL") ?: "", "/");
$supabaseKey = getenv("SUPABASE_SECRET_KEY") ?: "";

$bucketName = "restaurant-images";
$storageFolder = "menu_images";

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// ==========================================
// SUPABASE UPLOAD FUNCTION
// ==========================================

function supabaseUploadImage(
    $tmpFile,
    $fileName,
    $mimeType,
    $supabaseUrl,
    $supabaseKey,
    $bucketName,
    $storageFolder
) {
    if (!function_exists("curl_init")) {
        throw new Exception("PHP cURL extension is not enabled.");
    }

    if ($supabaseUrl === "" || $supabaseKey === "") {
        throw new Exception("Supabase configuration is missing.");
    }

    $fileContent = file_get_contents($tmpFile);

    if ($fileContent === false) {
        throw new Exception("Unable to read uploaded image.");
    }

    $objectPath = $storageFolder . "/" . $fileName;

    $url = $supabaseUrl .
        "/storage/v1/object/" .
        $bucketName . "/" .
        $objectPath;

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $fileContent,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            "apikey: " . $supabaseKey,
            "Authorization: Bearer " . $supabaseKey,
            "Content-Type: " . $mimeType,
            "x-upsert: false"
        ],
        CURLOPT_TIMEOUT => 60
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($response === false || $curlError !== "") {
        throw new Exception("Supabase upload connection failed.");
    }

    if (!in_array($httpCode, [200, 201], true)) {
        error_log("Supabase Upload Error: " . $response);

        throw new Exception(
            "Supabase upload failed. HTTP " . $httpCode
        );
    }

    return $supabaseUrl .
        "/storage/v1/object/public/" .
        $bucketName . "/" .
        $objectPath;
}

// ==========================================
// SUPABASE DELETE FUNCTION
// ==========================================

function supabaseDeleteImage(
    $imageUrl,
    $supabaseUrl,
    $supabaseKey,
    $bucketName,
    $storageFolder
) {
    if (
        $supabaseUrl === "" ||
        $supabaseKey === "" ||
        !function_exists("curl_init")
    ) {
        return false;
    }

    $publicPrefix = $supabaseUrl .
        "/storage/v1/object/public/" .
        $bucketName . "/";

    if (strpos($imageUrl, $publicPrefix) !== 0) {
        return false;
    }

    $objectPath = substr($imageUrl, strlen($publicPrefix));

    if (strpos($objectPath, $storageFolder . "/") !== 0) {
        return false;
    }

    $url = $supabaseUrl .
        "/storage/v1/object/" .
        $bucketName . "/" .
        $objectPath;

    $ch = curl_init($url);

    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => "DELETE",
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            "apikey: " . $supabaseKey,
            "Authorization: Bearer " . $supabaseKey
        ],
        CURLOPT_TIMEOUT => 30
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    curl_close($ch);

    return $response !== false &&
        in_array($httpCode, [200, 204], true);
}

// ==========================================
// LOAD EXISTING MENU
// ==========================================

$stmt = $conn->prepare("
    SELECT id, category_id, menu_name, description,
           image, price, status
    FROM menus
    WHERE id = ?
    LIMIT 1
");

$stmt->bind_param("i", $menuId);
$stmt->execute();

$menu = $stmt->get_result()->fetch_assoc();

$stmt->close();

if (!$menu) {
    die("Menu item not found.");
}

// ==========================================
// CSRF TOKEN
// ==========================================

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// ==========================================
// LOAD CATEGORIES
// ==========================================

$categories = [];

$categoryStmt = $conn->prepare("
    SELECT id, category_name, status
    FROM menu_categories
    WHERE status = 1 OR id = ?
    ORDER BY category_name ASC
");

$categoryStmt->bind_param("i", $menu["category_id"]);
$categoryStmt->execute();

$categoryResult = $categoryStmt->get_result();

while ($row = $categoryResult->fetch_assoc()) {
    $categories[] = $row;
}

$categoryStmt->close();

// ==========================================
// FORM SUBMISSION
// ==========================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    if (
        !isset($_POST["csrf_token"]) ||
        !hash_equals(
            $_SESSION["csrf_token"],
            $_POST["csrf_token"]
        )
    ) {
        $error = "Invalid request. Please refresh the page.";
    } else {

        $menuName = trim($_POST["menu_name"] ?? "");
        $categoryId = (int)($_POST["category_id"] ?? 0);
        $description = trim($_POST["description"] ?? "");
        $priceInput = trim($_POST["price"] ?? "");
        $statusInput = $_POST["status"] ?? "";

        // Menu name validation
        if ($menuName === "") {
            $error = "Please enter menu name.";
        } elseif (mb_strlen($menuName) > 150) {
            $error = "Menu name must not exceed 150 characters.";
        }

        // Category validation
        if ($error === "") {

            $categoryCheck = $conn->prepare("
                SELECT id
                FROM menu_categories
                WHERE id = ?
                AND (status = 1 OR id = ?)
                LIMIT 1
            ");

            $categoryCheck->bind_param(
                "ii",
                $categoryId,
                $menu["category_id"]
            );

            $categoryCheck->execute();

            $categoryExists =
                $categoryCheck->get_result()->num_rows > 0;

            $categoryCheck->close();

            if (!$categoryExists) {
                $error = "Please select a valid active category.";
            }
        }

        // Price validation
        if (
            $error === "" &&
            !preg_match('/^\d{1,10}(\.\d{1,2})?$/', $priceInput)
        ) {
            $error = "Please enter a valid price.";
        }

        // Status validation
        if (
            $error === "" &&
            !in_array($statusInput, ["0", "1"], true)
        ) {
            $error = "Invalid menu status.";
        }

        // Keep existing image
        $imagePath = $menu["image"];
        $newUploadedImage = null;

        // ======================================
        // IMAGE UPLOAD TO SUPABASE
        // ======================================

        if (
            $error === "" &&
            isset($_FILES["menu_image"]) &&
            $_FILES["menu_image"]["error"] !== UPLOAD_ERR_NO_FILE
        ) {

            try {

                if ($_FILES["menu_image"]["error"] !== UPLOAD_ERR_OK) {
                    throw new Exception("Image upload failed.");
                }

                if ($_FILES["menu_image"]["size"] > 5 * 1024 * 1024) {
                    throw new Exception("Image size must not exceed 5 MB.");
                }

                $tmpFile = $_FILES["menu_image"]["tmp_name"];

                $imageInfo = @getimagesize($tmpFile);

                $allowedMimeTypes = [
                    "image/jpeg" => "jpg",
                    "image/png" => "png",
                    "image/webp" => "webp"
                ];

                $mimeType = $imageInfo["mime"] ?? "";

                if (
                    !$imageInfo ||
                    !isset($allowedMimeTypes[$mimeType])
                ) {
                    throw new Exception(
                        "Only JPG, PNG and WEBP images are allowed."
                    );
                }

                $extension = $allowedMimeTypes[$mimeType];

                $fileName =
                    bin2hex(random_bytes(16)) . "." . $extension;

                $newUploadedImage = supabaseUploadImage(
                    $tmpFile,
                    $fileName,
                    $mimeType,
                    $supabaseUrl,
                    $supabaseKey,
                    $bucketName,
                    $storageFolder
                );

                $imagePath = $newUploadedImage;

            } catch (Throwable $e) {

                error_log(
                    "Menu Image Upload Error: " . $e->getMessage()
                );

                $error = $e->getMessage();
            }
        }

        // ======================================
        // UPDATE DATABASE
        // ======================================

        if ($error === "") {

            $price = (float)$priceInput;
            $status = (int)$statusInput;

            try {

                $updateStmt = $conn->prepare("
                    UPDATE menus
                    SET category_id = ?,
                        menu_name = ?,
                        description = ?,
                        image = ?,
                        price = ?,
                        status = ?
                    WHERE id = ?
                ");

                $updateStmt->bind_param(
                    "isssdii",
                    $categoryId,
                    $menuName,
                    $description,
                    $imagePath,
                    $price,
                    $status,
                    $menuId
                );

                $updateStmt->execute();
                $updateStmt->close();

                // Delete old image only after DB update
                if (
                    $newUploadedImage !== null &&
                    !empty($menu["image"]) &&
                    $menu["image"] !== $newUploadedImage
                ) {

                    // Supabase URL
                    if (
                        strpos(
                            $menu["image"],
                            $supabaseUrl . "/storage/v1/object/public/"
                        ) === 0
                    ) {
                        supabaseDeleteImage(
                            $menu["image"],
                            $supabaseUrl,
                            $supabaseKey,
                            $bucketName,
                            $storageFolder
                        );
                    }

                    // Old local image
                    elseif (
                        strpos(
                            $menu["image"],
                            "assets/menu_images/"
                        ) === 0
                    ) {
                        $projectRoot = dirname(__DIR__, 2);

                        $oldFileName = basename($menu["image"]);

                        $oldDirectory =
                            $projectRoot . "/assets/menu_images";

                        $oldFile =
                            $oldDirectory . "/" . $oldFileName;

                        if (
                            is_file($oldFile) &&
                            realpath(dirname($oldFile)) ===
                            realpath($oldDirectory)
                        ) {
                            unlink($oldFile);
                        }
                    }
                }

                $_SESSION["csrf_token"] =
                    bin2hex(random_bytes(32));

                header("Location: index.php?updated=1");
                exit;

            } catch (Throwable $e) {

                error_log("Menu Update Error: " . $e->getMessage());

                $error = "Unable to update menu. Please try again.";

                // Delete new image if database update fails
                if ($newUploadedImage !== null) {

                    supabaseDeleteImage(
                        $newUploadedImage,
                        $supabaseUrl,
                        $supabaseKey,
                        $bucketName,
                        $storageFolder
                    );
                }
            }
        }
    }
}

// ==========================================
// FORM VALUES
// ==========================================

$formMenu = [
    "menu_name" => $_POST["menu_name"] ?? $menu["menu_name"],
    "category_id" => (int)($_POST["category_id"] ?? $menu["category_id"]),
    "description" => $_POST["description"] ?? $menu["description"],
    "price" => $_POST["price"] ?? $menu["price"],
    "status" => $_POST["status"] ?? (string)$menu["status"]
];

?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Edit Menu | Restaurant Admin</title>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
    font-family: "Segoe UI", Arial, sans-serif;
}

body {
    background: #f5f7fb;
    color: #1e293b;
}

/* Sidebar */
.sidebar {
    width: 255px;
    height: 100vh;
    position: fixed;
    top: 0;
    left: 0;
    background: #17243a;
    padding: 28px 18px;
    color: white;
    z-index: 10;
}

.brand {
    font-size: 21px;
    font-weight: 800;
    letter-spacing: 1px;
    padding: 5px 12px 38px;
}

.brand span {
    color: #60a5fa;
}

.menu-label {
    color: #8292aa;
    font-size: 10px;
    font-weight: 700;
    letter-spacing: 1.5px;
    padding: 0 13px;
    margin-bottom: 12px;
}

.sidebar a {
    display: flex;
    align-items: center;
    gap: 12px;
    color: #cbd5e1;
    text-decoration: none;
    padding: 14px 15px;
    margin-bottom: 7px;
    border-radius: 9px;
    font-size: 14px;
    transition: .2s;
}

.sidebar a:hover,
.sidebar a.active {
    background: #29466d;
    color: white;
}

.sidebar a.active {
    border-left: 3px solid #60a5fa;
}

/* Main */
.main {
    margin-left: 255px;
    padding: 30px 38px;
}

.topbar {
    display: flex;
    justify-content: space-between;
    align-items: center;
    margin-bottom: 35px;
}

.topbar h2 {
    font-size: 19px;
    font-weight: 700;
}

.admin-profile {
    display: flex;
    align-items: center;
    gap: 12px;
    background: white;
    padding: 9px 15px;
    border-radius: 10px;
    box-shadow: 0 2px 10px rgba(0,0,0,.03);
}

.avatar {
    width: 37px;
    height: 37px;
    border-radius: 50%;
    background: #dbeafe;
    color: #2563eb;
    display: flex;
    justify-content: center;
    align-items: center;
    font-weight: 800;
}

.profile-name {
    font-size: 13px;
    font-weight: 700;
}

.profile-role {
    color: #94a3b8;
    font-size: 11px;
    margin-top: 3px;
}

/* Heading */
.breadcrumb {
    color: #94a3b8;
    font-size: 13px;
    margin-bottom: 13px;
}

.breadcrumb a {
    color: #2563eb;
    text-decoration: none;
}

.heading {
    margin-bottom: 26px;
}

.heading h1 {
    font-size: 29px;
    font-weight: 750;
    margin-bottom: 8px;
    color: #17243a;
}

.heading p {
    color: #8491a5;
    font-size: 14px;
}

/* Form Card */
.form-card {
    background: white;
    max-width: 1050px;
    border-radius: 16px;
    box-shadow: 0 5px 25px rgba(15,23,42,.045);
    overflow: hidden;
}

.card-header {
    padding: 23px 30px;
    border-bottom: 1px solid #edf0f5;
    display: flex;
    align-items: center;
    gap: 13px;
}

.header-icon {
    width: 43px;
    height: 43px;
    background: #eff6ff;
    color: #2563eb;
    border-radius: 11px;
    display: flex;
    justify-content: center;
    align-items: center;
    font-size: 21px;
}

.card-header h3 {
    font-size: 16px;
    margin-bottom: 4px;
}

.card-header p {
    color: #94a3b8;
    font-size: 12px;
}

.form-body {
    padding: 30px;
}

.form-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 24px 28px;
}

.form-group {
    min-width: 0;
}

.full-width {
    grid-column: 1 / -1;
}

label.field-label {
    display: block;
    font-size: 13px;
    font-weight: 700;
    color: #334155;
    margin-bottom: 10px;
}

.required {
    color: #ef4444;
}

input:not([type="radio"]):not([type="file"]),
select,
textarea {
    width: 100%;
    padding: 13px 15px;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    font-size: 14px;
    color: #334155;
    background: #fbfcfe;
    outline: none;
    transition: .2s;
}

input:focus,
select:focus,
textarea:focus {
    border-color: #3b82f6;
    background: white;
    box-shadow: 0 0 0 4px rgba(59,130,246,.09);
}

textarea {
    resize: vertical;
    min-height: 120px;
    line-height: 1.6;
}

.help-text {
    font-size: 11px;
    color: #94a3b8;
    margin-top: 9px;
    line-height: 1.5;
}

/* Image */
.image-section {
    display: flex;
    align-items: flex-start;
    gap: 20px;
    flex-wrap: wrap;
}

.image-preview-box {
    width: 175px;
    height: 145px;
    border: 1px solid #e2e8f0;
    border-radius: 12px;
    overflow: hidden;
    background: #f8fafc;
    display: flex;
    align-items: center;
    justify-content: center;
    color: #94a3b8;
    font-size: 13px;
}

.current-image,
.preview {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.preview {
    display: none;
}

.upload-area {
    flex: 1;
    min-width: 220px;
}

input[type="file"] {
    width: 100%;
    padding: 13px;
    border: 1px dashed #b8c6d9;
    background: #f8fafc;
    border-radius: 9px;
    font-size: 12px;
    cursor: pointer;
}

/* Status */
.status-options {
    display: flex;
    gap: 15px;
    flex-wrap: wrap;
}

.status-option {
    display: flex;
    align-items: center;
    gap: 9px;
    padding: 13px 18px;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    cursor: pointer;
    font-size: 13px;
    font-weight: 600;
    color: #475569;
    transition: .2s;
}

.status-option:has(input:checked) {
    border-color: #3b82f6;
    background: #eff6ff;
    color: #1d4ed8;
}

.status-option input {
    accent-color: #2563eb;
}

/* Actions */
.form-actions {
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 12px;
    margin-top: 32px;
    padding-top: 24px;
    border-top: 1px solid #edf0f5;
}

.btn {
    padding: 13px 23px;
    border-radius: 9px;
    border: none;
    cursor: pointer;
    text-decoration: none;
    font-size: 13px;
    font-weight: 700;
    transition: .2s;
}

.btn-primary {
    background: #2563eb;
    color: white;
    box-shadow: 0 4px 10px rgba(37,99,235,.18);
}

.btn-primary:hover {
    background: #1d4ed8;
    transform: translateY(-1px);
}

.btn-secondary {
    background: #f1f5f9;
    color: #475569;
}

.btn-secondary:hover {
    background: #e2e8f0;
}

/* Alert */
.alert {
    max-width: 1050px;
    padding: 15px 18px;
    border-radius: 10px;
    margin-bottom: 20px;
    font-size: 13px;
}

.alert-error {
    background: #fef2f2;
    color: #b91c1c;
    border: 1px solid #fecaca;
}

/* Responsive */
@media(max-width: 900px) {
    .sidebar {
        width: 210px;
    }

    .main {
        margin-left: 210px;
        padding: 25px;
    }
}

@media(max-width: 650px) {
    .sidebar {
        width: 65px;
        padding: 20px 7px;
    }

    .brand {
        font-size: 10px;
        padding: 5px 0 35px;
        text-align: center;
        letter-spacing: 0;
    }

    .menu-label {
        display: none;
    }

    .sidebar a {
        font-size: 0;
        justify-content: center;
        padding: 14px 5px;
    }

    .sidebar a::first-letter {
        font-size: 17px;
    }

    .main {
        margin-left: 65px;
        padding: 18px 13px;
    }

    .topbar {
        align-items: flex-start;
        gap: 10px;
    }

    .admin-profile {
        padding: 7px;
    }

    .profile-name,
    .profile-role {
        display: none;
    }

    .heading h1 {
        font-size: 23px;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .full-width {
        grid-column: auto;
    }

    .form-body {
        padding: 20px 16px;
    }

    .card-header {
        padding: 18px;
    }

    .form-actions {
        flex-direction: column-reverse;
    }

    .btn {
        width: 100%;
        text-align: center;
    }
}
</style>
</head>

<body>

<aside class="sidebar">

    <div class="brand">RESTAURANT<span>.</span></div>

    <div class="menu-label">MAIN MENU</div>

    <a href="../dashboard.php">▦ &nbsp; Dashboard</a>

    <a href="index.php" class="active">🍽 &nbsp; Menu Management</a>

    <a href="categories.php">▤ &nbsp; Categories</a>

    <a href="../staff.php">♙ &nbsp; Staff Management</a>

    <div class="menu-label" style="margin-top:35px;">ACCOUNT</div>

    <a href="../../auth/logout.php">↪ &nbsp; Logout</a>

</aside>

<main class="main">

    <div class="topbar">

        <h2>Menu Management</h2>

        <div class="admin-profile">
            <div class="avatar">A</div>

            <div>
                <div class="profile-name">
                    <?= e($_SESSION["name"] ?? "Admin") ?>
                </div>
                <div class="profile-role">Administrator</div>
            </div>
        </div>

    </div>

    <div class="breadcrumb">
        <a href="../dashboard.php">Dashboard</a>
        &nbsp; / &nbsp;
        <a href="index.php">Menu Management</a>
        &nbsp; / &nbsp;
        Edit Menu
    </div>

    <div class="heading">
        <h1>Edit Menu Item</h1>
        <p>Update your restaurant menu details, pricing and availability.</p>
    </div>

    <?php if ($error !== ""): ?>
        <div class="alert alert-error">
            ⚠ &nbsp; <?= e($error) ?>
        </div>
    <?php endif; ?>

    <div class="form-card">

        <div class="card-header">
            <div class="header-icon">✎</div>
            <div>
                <h3>Menu Information</h3>
                <p>Make changes to your selected menu item.</p>
            </div>
        </div>

        <div class="form-body">

            <form method="POST" enctype="multipart/form-data">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION["csrf_token"]) ?>"
                >

                <div class="form-grid">

                    <div class="form-group">

                        <label class="field-label">
                            Menu Name <span class="required">*</span>
                        </label>

                        <input
                            type="text"
                            name="menu_name"
                            maxlength="150"
                            value="<?= e($formMenu["menu_name"]) ?>"
                            placeholder="Enter menu name"
                            required
                        >

                    </div>

                    <div class="form-group">

                        <label class="field-label">
                            Category <span class="required">*</span>
                        </label>

                        <select name="category_id" required>

                            <?php foreach ($categories as $category): ?>

                                <option
                                    value="<?= (int)$category["id"] ?>"
                                    <?= $formMenu["category_id"] === (int)$category["id"] ? "selected" : "" ?>
                                >
                                    <?= e($category["category_name"]) ?>
                                    <?= (int)$category["status"] === 0 ? " (Inactive)" : "" ?>
                                </option>

                            <?php endforeach; ?>

                        </select>

                    </div>

                    <div class="form-group full-width">

                        <label class="field-label">Description</label>

                        <textarea
                            name="description"
                            placeholder="Write a short description about this menu item..."
                        ><?= e($formMenu["description"]) ?></textarea>

                    </div>

                    <div class="form-group">

                        <label class="field-label">
                            Price (MMK) <span class="required">*</span>
                        </label>

                        <input
                            type="number"
                            name="price"
                            min="0"
                            max="9999999999.99"
                            step="0.01"
                            value="<?= e($formMenu["price"]) ?>"
                            placeholder="Enter price"
                            required
                        >

                        <p class="help-text">
                            Enter the menu selling price in Myanmar Kyat.
                        </p>

                    </div>

                    <div class="form-group">

                        <label class="field-label">Menu Image</label>

                        <div class="image-section">

                            <div class="image-preview-box">

                                <?php if (!empty($menu["image"])): ?>

                                    <img
                                        src="<?= e(
                                            preg_match('/^https?:\/\//i', $menu["image"])
                                                ? $menu["image"]
                                                : "../../" . ltrim($menu["image"], "/")
                                        ) ?>"
                                        class="current-image"
                                        alt="Current Menu Image"
                                    >

                                <?php else: ?>

                                    <span>No Image</span>

                                <?php endif; ?>

                                <img
                                    id="imagePreview"
                                    class="preview"
                                    alt="New Image Preview"
                                >

                            </div>

                            <div class="upload-area">

                                <input
                                    type="file"
                                    name="menu_image"
                                    id="menuImage"
                                    accept=".jpg,.jpeg,.png,.webp"
                                >

                                <p class="help-text">
                                    Choose a new image to replace the current one.
                                    Leave empty to keep the existing image.
                                    <br>
                                    JPG, PNG, WEBP · Maximum 5 MB
                                    <br>
                                    New images are stored in Supabase Storage.
                                </p>

                            </div>

                        </div>

                    </div>

                    <div class="form-group full-width">

                        <label class="field-label">Menu Availability</label>

                        <div class="status-options">

                            <label class="status-option">
                                <input
                                    type="radio"
                                    name="status"
                                    value="1"
                                    <?= $formMenu["status"] === "1" ? "checked" : "" ?>
                                >
                                ● &nbsp; Available
                            </label>

                            <label class="status-option">
                                <input
                                    type="radio"
                                    name="status"
                                    value="0"
                                    <?= $formMenu["status"] === "0" ? "checked" : "" ?>
                                >
                                ● &nbsp; Unavailable
                            </label>

                        </div>

                        <p class="help-text">
                            Unavailable menu items cannot be offered to customers.
                        </p>

                    </div>

                </div>

                <div class="form-actions">

                    <a href="index.php" class="btn btn-secondary">
                        Cancel
                    </a>

                    <button type="submit" class="btn btn-primary">
                        ✓ &nbsp; Save Changes
                    </button>

                </div>

            </form>

        </div>

    </div>

</main>

<script>
const menuImage = document.getElementById("menuImage");
const imagePreview = document.getElementById("imagePreview");
const currentImage = document.querySelector(".current-image");
const imageBox = document.querySelector(".image-preview-box");

let previousPreviewUrl = null;

menuImage.addEventListener("change", function () {

    const file = this.files[0];

    if (previousPreviewUrl) {
        URL.revokeObjectURL(previousPreviewUrl);
        previousPreviewUrl = null;
    }

    if (file) {

        previousPreviewUrl = URL.createObjectURL(file);

        imagePreview.src = previousPreviewUrl;
        imagePreview.style.display = "block";

        if (currentImage) {
            currentImage.style.display = "none";
        }

        const noImageText = imageBox.querySelector("span");

        if (noImageText) {
            noImageText.style.display = "none";
        }

    } else {

        imagePreview.style.display = "none";

        if (currentImage) {
            currentImage.style.display = "block";
        }
    }

});

window.addEventListener("beforeunload", function () {
    if (previousPreviewUrl) {
        URL.revokeObjectURL(previousPreviewUrl);
    }
});
</script>

</body>
</html>
