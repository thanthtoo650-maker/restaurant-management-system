<?php
session_start();
require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

// ============================================
// AUTHENTICATION
// ============================================

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (!in_array($_SESSION["role"] ?? "", ["ADMIN", "SUPER_ADMIN"], true)) {
    die("Access Denied!");
}

$branchId = 1;
$error = "";
$success = "";

$supabaseUrl = rtrim(getenv("SUPABASE_URL") ?: "", "/");
$supabaseKey = getenv("SUPABASE_SECRET_KEY") ?: "";
$bucketName = "restaurant-images";

// ============================================
// CSRF
// ============================================

if (empty($_SESSION["payment_csrf"])) {
    $_SESSION["payment_csrf"] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// ============================================
// IMAGE URL
// ============================================

function paymentImageUrl($path) {
    $path = trim((string)$path);

    if ($path === "") {
        return "";
    }

    if (preg_match('/^https?:\/\//i', $path)) {
        return $path;
    }

    // Legacy Railway local images
    return "../" . ltrim($path, "/");
}

// ============================================
// SUPABASE IMAGE UPLOAD
// ============================================

function uploadSupabaseImage($file, $supabaseUrl, $supabaseKey, $bucketName) {

    if (!$supabaseUrl || !$supabaseKey) {
        throw new Exception("Supabase configuration is missing. Check Railway Variables.");
    }

    if (!isset($file) || $file["error"] !== UPLOAD_ERR_OK) {
        throw new Exception("QR image upload failed.");
    }

    if ($file["size"] > 5 * 1024 * 1024) {
        throw new Exception("QR image must be 5MB or smaller.");
    }

    $tmpFile = $file["tmp_name"];
    $imageInfo = @getimagesize($tmpFile);

    if (!$imageInfo) {
        throw new Exception("Invalid image file.");
    }

    $allowedTypes = [
        "image/jpeg" => "jpg",
        "image/png"  => "png",
        "image/webp" => "webp"
    ];

    $mime = $imageInfo["mime"];

    if (!isset($allowedTypes[$mime])) {
        throw new Exception("Only JPG, PNG and WEBP images are allowed.");
    }

    if (!function_exists("curl_init")) {
        throw new Exception("PHP cURL extension is not available.");
    }

    $extension = $allowedTypes[$mime];

    $fileName = "payment_qr/" .
        bin2hex(random_bytes(16)) . "." . $extension;

    $uploadUrl = $supabaseUrl .
        "/storage/v1/object/" .
        $bucketName . "/" .
        $fileName;

    $fileContent = file_get_contents($tmpFile);

    if ($fileContent === false) {
        throw new Exception("Cannot read uploaded image.");
    }

    $ch = curl_init($uploadUrl);

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $fileContent,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => [
            "apikey: " . $supabaseKey,
            "Authorization: Bearer " . $supabaseKey,
            "Content-Type: " . $mime,
            "x-upsert: false"
        ],
        CURLOPT_TIMEOUT => 60
    ]);

    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);

    curl_close($ch);

    if ($response === false || $httpCode < 200 || $httpCode >= 300) {
        error_log("Supabase upload error: " . $curlError . " | " . $response);
        throw new Exception("Supabase image upload failed. Please check Storage settings.");
    }

    return $supabaseUrl .
        "/storage/v1/object/public/" .
        $bucketName . "/" .
        $fileName;
}

// ============================================
// POST ACTIONS
// ============================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrf = $_POST["csrf_token"] ?? "";

    if (!hash_equals($_SESSION["payment_csrf"], $csrf)) {

        $error = "Invalid security token. Please refresh.";

    } else {

        $action = $_POST["action"] ?? "";

        // --------------------------------------
        // SOFT DELETE
        // --------------------------------------

        if ($action === "delete") {

            $id = (int)($_POST["id"] ?? 0);

            if ($id > 0) {

                $stmt = $conn->prepare("
                    UPDATE branch_payment_accounts
                    SET status = 'INACTIVE'
                    WHERE id = ? AND branch_id = ?
                ");

                $stmt->bind_param("ii", $id, $branchId);
                $stmt->execute();
                $stmt->close();

                header("Location: payment_management.php?deleted=1");
                exit;
            }
        }

        // --------------------------------------
        // SAVE / UPDATE
        // --------------------------------------

        elseif ($action === "save") {

            $id = (int)($_POST["id"] ?? 0);

            $provider = strtoupper(trim($_POST["provider"] ?? ""));
            $merchantName = trim($_POST["merchant_name"] ?? "");
            $merchantAccount = trim($_POST["merchant_account"] ?? "");
            $credentialReference = trim($_POST["credential_reference"] ?? "");
            $status = $_POST["status"] ?? "ACTIVE";

            if ($provider === "") {
                $error = "Payment Method Name is required.";

            } elseif (strlen($provider) > 50) {
                $error = "Payment Method Name must not exceed 50 characters.";

            } elseif (!in_array($status, ["ACTIVE", "INACTIVE"], true)) {
                $error = "Invalid payment status.";

            } else {

                $oldImage = "";

                // Get existing record
                if ($id > 0) {

                    $stmt = $conn->prepare("
                        SELECT merchant_qr_image
                        FROM branch_payment_accounts
                        WHERE id = ? AND branch_id = ?
                        LIMIT 1
                    ");

                    $stmt->bind_param("ii", $id, $branchId);
                    $stmt->execute();

                    $existing = $stmt->get_result()->fetch_assoc();
                    $stmt->close();

                    if (!$existing) {
                        $error = "Payment method not found.";
                    } else {
                        $oldImage = $existing["merchant_qr_image"] ?? "";
                    }
                }

                $imagePath = $oldImage;

                // Upload new image to Supabase
                if (
                    $error === "" &&
                    isset($_FILES["qr_image"]) &&
                    $_FILES["qr_image"]["error"] !== UPLOAD_ERR_NO_FILE
                ) {

                    try {

                        $imagePath = uploadSupabaseImage(
                            $_FILES["qr_image"],
                            $supabaseUrl,
                            $supabaseKey,
                            $bucketName
                        );

                    } catch (Exception $ex) {

                        $error = $ex->getMessage();
                    }
                }

                // Save database
                if ($error === "") {

                    if ($id > 0) {

                        $stmt = $conn->prepare("
                            UPDATE branch_payment_accounts
                            SET
                                provider = ?,
                                merchant_name = ?,
                                merchant_account = ?,
                                merchant_qr_image = ?,
                                credential_reference = ?,
                                status = ?
                            WHERE id = ? AND branch_id = ?
                        ");

                        $stmt->bind_param(
                            "ssssssii",
                            $provider,
                            $merchantName,
                            $merchantAccount,
                            $imagePath,
                            $credentialReference,
                            $status,
                            $id,
                            $branchId
                        );

                        $stmt->execute();
                        $stmt->close();

                        header("Location: payment_management.php?updated=1");
                        exit;

                    } else {

                        $stmt = $conn->prepare("
                            INSERT INTO branch_payment_accounts
                            (
                                branch_id,
                                provider,
                                merchant_name,
                                merchant_account,
                                merchant_qr_image,
                                credential_reference,
                                status
                            )
                            VALUES (?, ?, ?, ?, ?, ?, ?)
                        ");

                        $stmt->bind_param(
                            "issssss",
                            $branchId,
                            $provider,
                            $merchantName,
                            $merchantAccount,
                            $imagePath,
                            $credentialReference,
                            $status
                        );

                        $stmt->execute();
                        $stmt->close();

                        header("Location: payment_management.php?added=1");
                        exit;
                    }
                }
            }
        }
    }
}

// ============================================
// SUCCESS MESSAGES
// ============================================

if (isset($_GET["added"])) {
    $success = "Payment method added successfully.";
} elseif (isset($_GET["updated"])) {
    $success = "Payment method updated successfully.";
} elseif (isset($_GET["deleted"])) {
    $success = "Payment method changed to INACTIVE.";
}

// ============================================
// EDIT DATA
// ============================================

$editData = null;

if (isset($_GET["edit"])) {

    $editId = (int)$_GET["edit"];

    $stmt = $conn->prepare("
        SELECT *
        FROM branch_payment_accounts
        WHERE id = ? AND branch_id = ?
        LIMIT 1
    ");

    $stmt->bind_param("ii", $editId, $branchId);
    $stmt->execute();

    $editData = $stmt->get_result()->fetch_assoc();
    $stmt->close();
}

// ============================================
// PAYMENT LIST
// ============================================

$stmt = $conn->prepare("
    SELECT *
    FROM branch_payment_accounts
    WHERE branch_id = ?
    ORDER BY id DESC
");

$stmt->bind_param("i", $branchId);
$stmt->execute();

$payments = $stmt->get_result();
$totalCount = $payments->num_rows;

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Payment Management</title>

<style>
* { box-sizing: border-box; }

body {
    margin: 0;
    padding: 25px;
    font-family: Arial, sans-serif;
    background: #f4f6fb;
    color: #222;
}

.container {
    max-width: 1150px;
    margin: auto;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 22px;
}

.header h2 { margin: 0; }

.back-btn {
    background: #333;
    color: white;
    padding: 10px 16px;
    text-decoration: none;
    border-radius: 7px;
}

.card {
    background: white;
    padding: 22px;
    border-radius: 12px;
    margin-bottom: 22px;
    box-shadow: 0 2px 10px rgba(0,0,0,.05);
}

.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 15px;
}

.form-group { margin-bottom: 15px; }

label {
    display: block;
    font-weight: bold;
    margin-bottom: 7px;
}

input, select {
    width: 100%;
    padding: 11px;
    border: 1px solid #d5d9e2;
    border-radius: 7px;
    font-size: 14px;
}

button {
    border: none;
    cursor: pointer;
    padding: 10px 16px;
    border-radius: 7px;
    font-weight: bold;
}

.save-btn {
    background: #2563eb;
    color: white;
}

.cancel-btn {
    background: #777;
    color: white;
    text-decoration: none;
    padding: 10px 16px;
    border-radius: 7px;
}

.edit-btn {
    background: #f0ad27;
    color: #222;
    text-decoration: none;
    padding: 7px 12px;
    border-radius: 5px;
    display: inline-block;
}

.delete-btn {
    background: #dc3545;
    color: white;
}

.active {
    color: #16803c;
    font-weight: bold;
}

.inactive {
    color: #dc3545;
    font-weight: bold;
}

.message {
    padding: 12px;
    border-radius: 7px;
    margin-bottom: 15px;
}

.success {
    background: #dcfce7;
    color: #166534;
}

.error {
    background: #fee2e2;
    color: #991b1b;
}

.table-wrap { overflow-x: auto; }

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 750px;
}

th, td {
    padding: 13px;
    border-bottom: 1px solid #eee;
    text-align: left;
    vertical-align: middle;
}

th { background: #f8fafc; }

.qr {
    width: 85px;
    height: 85px;
    object-fit: contain;
    border: 1px solid #eee;
    border-radius: 6px;
    padding: 3px;
}

.actions {
    display: flex;
    gap: 7px;
    align-items: center;
}

@media(max-width:650px) {
    body { padding: 12px; }
    .form-grid { grid-template-columns: 1fr; }
    .card { padding: 15px; }
}
</style>
</head>

<body>

<div class="container">

    <div class="header">
        <h2>Payment Management</h2>
        <a href="dashboard.php" class="back-btn">← Back to Dashboard</a>
    </div>

    <?php if ($success): ?>
        <div class="message success"><?= e($success) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="message error"><?= e($error) ?></div>
    <?php endif; ?>

    <div class="card">

        <h3>
            <?= $editData ? "Edit Payment Method" : "Add New Payment Method" ?>
        </h3>

        <form method="POST" enctype="multipart/form-data">

            <input type="hidden" name="csrf_token"
                   value="<?= e($_SESSION["payment_csrf"]) ?>">

            <input type="hidden" name="action" value="save">

            <input type="hidden" name="id"
                   value="<?= e($editData["id"] ?? 0) ?>">

            <div class="form-grid">

                <div class="form-group">
                    <label>Payment Method Name *</label>
                    <input type="text" name="provider" maxlength="50"
                           placeholder="KBZPAY, WAVEPAY, AYA PAY..."
                           value="<?= e($editData["provider"] ?? "") ?>" required>
                </div>

                <div class="form-group">
                    <label>Merchant / Account Name</label>
                    <input type="text" name="merchant_name" maxlength="150"
                           value="<?= e($editData["merchant_name"] ?? "") ?>">
                </div>

                <div class="form-group">
                    <label>Merchant Account Number</label>
                    <input type="text" name="merchant_account" maxlength="150"
                           value="<?= e($editData["merchant_account"] ?? "") ?>">
                </div>

                <div class="form-group">
                    <label>Credential Reference</label>
                    <input type="text" name="credential_reference" maxlength="255"
                           value="<?= e($editData["credential_reference"] ?? "") ?>">
                </div>

                <div class="form-group">
                    <label>QR Image (JPG / PNG / WEBP)</label>

                    <input type="file" name="qr_image"
                           accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp">

                    <?php if (!empty($editData["merchant_qr_image"])): ?>
                        <p>Current QR Image:</p>

                        <img class="qr"
                             src="<?= e(paymentImageUrl($editData["merchant_qr_image"])) ?>"
                             alt="Current QR">
                    <?php endif; ?>
                </div>

                <div class="form-group">
                    <label>Status</label>

                    <select name="status">
                        <option value="ACTIVE"
                            <?= ($editData["status"] ?? "ACTIVE") === "ACTIVE" ? "selected" : "" ?>>
                            ACTIVE
                        </option>

                        <option value="INACTIVE"
                            <?= ($editData["status"] ?? "") === "INACTIVE" ? "selected" : "" ?>>
                            INACTIVE
                        </option>
                    </select>
                </div>

            </div>

            <button type="submit" class="save-btn">
                <?= $editData ? "Update Payment Method" : "Add Payment Method" ?>
            </button>

            <?php if ($editData): ?>
                <a href="payment_management.php" class="cancel-btn">Cancel</a>
            <?php endif; ?>

        </form>

    </div>

    <div class="card">

        <h3>Payment Methods (<?= $totalCount ?>)</h3>

        <div class="table-wrap">

            <table>

                <thead>
                    <tr>
                        <th>ID</th>
                        <th>QR Code</th>
                        <th>Provider</th>
                        <th>Account Name</th>
                        <th>Account Number</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>

                <tbody>

                <?php if ($totalCount === 0): ?>

                    <tr>
                        <td colspan="7">No payment methods found.</td>
                    </tr>

                <?php else: ?>

                    <?php while ($row = $payments->fetch_assoc()): ?>

                        <tr>
                            <td><?= (int)$row["id"] ?></td>

                            <td>
                                <?php if (!empty($row["merchant_qr_image"])): ?>
                                    <img class="qr"
                                         src="<?= e(paymentImageUrl($row["merchant_qr_image"])) ?>"
                                         alt="Payment QR">
                                <?php else: ?>
                                    No QR Image
                                <?php endif; ?>
                            </td>

                            <td><strong><?= e($row["provider"]) ?></strong></td>
                            <td><?= e($row["merchant_name"]) ?></td>
                            <td><?= e($row["merchant_account"]) ?></td>

                            <td>
                                <?php if ($row["status"] === "ACTIVE"): ?>
                                    <span class="active">ACTIVE</span>
                                <?php else: ?>
                                    <span class="inactive">INACTIVE</span>
                                <?php endif; ?>
                            </td>

                            <td>
                                <div class="actions">

                                    <a class="edit-btn"
                                       href="payment_management.php?edit=<?= (int)$row["id"] ?>">
                                        Edit
                                    </a>

                                    <?php if ($row["status"] === "ACTIVE"): ?>

                                        <form method="POST"
                                              onsubmit="return confirm('Are you sure you want to deactivate this payment method?');">

                                            <input type="hidden" name="csrf_token"
                                                   value="<?= e($_SESSION["payment_csrf"]) ?>">

                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="id"
                                                   value="<?= (int)$row["id"] ?>">

                                            <button type="submit" class="delete-btn">
                                                Delete
                                            </button>

                                        </form>

                                    <?php endif; ?>

                                </div>
                            </td>

                        </tr>

                    <?php endwhile; ?>

                <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

</div>

</body>
</html>

<?php
$stmt->close();
?>
