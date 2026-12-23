
<?php
session_start();

require_once "../config/database.php";

// =====================================
// 1. LOGIN AND ROLE SECURITY
// =====================================

if (!isset($_SESSION["user_id"])) {
    http_response_code(401);
    exit("Please login first.");
}

if (($_SESSION["role"] ?? "") !== "COUNTER") {
    http_response_code(403);
    exit("Access Denied. Counter Staff Only.");
}

session_write_close();

// =====================================
// 2. VALIDATE PAYMENT ID
// =====================================

$paymentId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$paymentId || $paymentId <= 0) {
    http_response_code(400);
    exit("Invalid Payment ID.");
}

// =====================================
// 3. GET PAYMENT SCREENSHOT
// =====================================

$branchId = 1;

$sql = "
    SELECT
        id,
        screenshot_path,
        provider,
        amount,
        status
    FROM payments
    WHERE id = ?
      AND branch_id = ?
    LIMIT 1
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    http_response_code(500);
    exit("Database query failed.");
}

$stmt->bind_param("ii", $paymentId, $branchId);
$stmt->execute();

$result = $stmt->get_result();
$payment = $result->fetch_assoc();

$stmt->close();

if (!$payment) {
    http_response_code(404);
    exit("Payment not found.");
}

if (empty($payment["screenshot_path"])) {
    http_response_code(404);
    exit("Screenshot path is empty.");
}

// =====================================
// 4. VALIDATE FILE PATH
// =====================================

$uploadDirectory = realpath(
    __DIR__ . "/../uploads/payment_screenshots"
);

if ($uploadDirectory === false) {
    http_response_code(500);
    exit("Upload directory not found.");
}

$filePath = realpath(
    __DIR__ . "/../" . $payment["screenshot_path"]
);

if ($filePath === false || !is_file($filePath)) {
    http_response_code(404);
    exit("Screenshot file not found.");
}

// Ensure file is inside screenshot directory
$directoryPrefix = rtrim(
    $uploadDirectory,
    DIRECTORY_SEPARATOR
) . DIRECTORY_SEPARATOR;

if (strncasecmp(
    $filePath,
    $directoryPrefix,
    strlen($directoryPrefix)
) !== 0) {
    http_response_code(403);
    exit("Invalid screenshot location.");
}

// =====================================
// 5. VALIDATE IMAGE TYPE
// =====================================

if (!class_exists("finfo")) {
    http_response_code(500);
    exit("Fileinfo extension is unavailable.");
}

$finfo = new finfo(FILEINFO_MIME_TYPE);
$mimeType = $finfo->file($filePath);

$allowedTypes = [
    "image/jpeg" => "jpg",
    "image/png"  => "png"
];

if (!isset($allowedTypes[$mimeType])) {
    http_response_code(415);
    exit("Unsupported image type.");
}

// =====================================
// 6. GET FILE INFORMATION
// =====================================

clearstatcache(true, $filePath);

$fileSize = filesize($filePath);

if ($fileSize === false || $fileSize <= 0) {
    http_response_code(404);
    exit("Image file is empty.");
}

// =====================================
// 7. CLEAR OUTPUT BUFFER
// =====================================

while (ob_get_level() > 0) {
    ob_end_clean();
}

if (headers_sent()) {
    exit("Cannot display image because headers were already sent.");
}

ini_set("zlib.output_compression", "Off");

// =====================================
// 8. DISPLAY IMAGE
// =====================================

$extension = $allowedTypes[$mimeType];

header("Content-Type: " . $mimeType);
header("Content-Length: " . $fileSize);
header(
    'Content-Disposition: inline; filename="payment-screenshot.' .
    $extension . '"'
);
header("X-Content-Type-Options: nosniff");
header("Cache-Control: private, no-store, no-cache, must-revalidate");
header("Pragma: no-cache");

readfile($filePath);
exit;
