<?php
ob_start();
session_start();

require_once "../../config/database.php";
require_once "../../vendor/autoload.php";

use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;

// Login Check
if (!isset($_SESSION["user_id"])) {
    header("Location: ../../auth/login.php");
    exit;
}

// Admin Role Check
if (!in_array($_SESSION["role"], ["ADMIN", "SUPER_ADMIN"], true)) {
    die("Access Denied!");
}

// Single Restaurant
$branchId = 1;

// Fixed Computer LAN IP
// $customerBaseUrl = "http://192.168.99.59/restaurant_management";
$customerBaseUrl = "https://restaurant-management-system-production-69ce4383.up.railway.app/";

// Get Table ID
$tableId = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!$tableId || $tableId <= 0) {
    die("Invalid Table ID.");
}

// Get Table Information
$stmt = $conn->prepare("
    SELECT id, table_number, capacity, status
    FROM restaurant_tables
    WHERE id = ? AND branch_id = ?
    LIMIT 1
");

$stmt->bind_param("ii", $tableId, $branchId);
$stmt->execute();

$table = $stmt->get_result()->fetch_assoc();

if (!$table) {
    die("Table not found.");
}

$error = "";

// CSRF Token
if (empty($_SESSION["table_qr_csrf"])) {
    $_SESSION["table_qr_csrf"] = bin2hex(random_bytes(32));
}

// Generate QR Code
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $submittedToken = $_POST["csrf_token"] ?? "";

    if (
        !hash_equals(
            $_SESSION["table_qr_csrf"],
            $submittedToken
        )
    ) {

        $error = "Invalid request. Please try again.";

    } else {

        // Check Existing Active QR
        $check = $conn->prepare("
            SELECT id
            FROM table_qr_codes
            WHERE table_id = ?
              AND branch_id = ?
              AND status = 'ACTIVE'
            ORDER BY id DESC
            LIMIT 1
        ");

        $check->bind_param("ii", $tableId, $branchId);
        $check->execute();

        $existing = $check->get_result()->fetch_assoc();

        // Create New QR Token Only If Not Exists
        if (!$existing) {

            $qrToken = bin2hex(random_bytes(32));

            $insert = $conn->prepare("
                INSERT INTO table_qr_codes
                    (branch_id, table_id, qr_token, status)
                VALUES (?, ?, ?, 'ACTIVE')
            ");

            $insert->bind_param(
                "iis",
                $branchId,
                $tableId,
                $qrToken
            );

            if (!$insert->execute()) {
                $error = "Unable to generate QR Code.";
            }
        }

        if ($error === "") {
            header("Location: qr.php?id=" . $tableId);
            exit;
        }
    }
}

// Get Active QR Token
$qrStmt = $conn->prepare("
    SELECT qr_token
    FROM table_qr_codes
    WHERE table_id = ?
      AND branch_id = ?
      AND status = 'ACTIVE'
    ORDER BY id DESC
    LIMIT 1
");

$qrStmt->bind_param("ii", $tableId, $branchId);
$qrStmt->execute();

$qrRecord = $qrStmt->get_result()->fetch_assoc();

$qrSvg = "";
$customerUrl = "";

if ($qrRecord) {

    // Build Customer URL Using Fixed LAN IP
    $customerUrl = $customerBaseUrl
        . "/customer/entry.php?token="
        . rawurlencode($qrRecord["qr_token"]);

    // Generate SVG QR Code
    $qrCode = QrCode::create($customerUrl)
        ->setSize(320)
        ->setMargin(12);

    $writer = new SvgWriter();

    $result = $writer->write($qrCode);

    $qrSvg = $result->getString();

    // Remove XML Declaration
    $qrSvg = preg_replace(
        '/^\s*<\?xml[^?]*\?>\s*/i',
        '',
        $qrSvg
    );

    $qrSvg = trim($qrSvg);

    // Download QR Code
    if (
        isset($_GET["download"]) &&
        $_GET["download"] === "1"
    ) {

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header("Content-Type: image/svg+xml; charset=utf-8");

        header(
            'Content-Disposition: attachment; filename="table-'
            . preg_replace(
                '/[^a-zA-Z0-9_-]/',
                '_',
                $table["table_number"]
            )
            . '-qr.svg"'
        );

        header("Content-Length: " . strlen($qrSvg));

        echo $qrSvg;
        exit;
    }
}

// Escape HTML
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

    <title>Table QR Code</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #f4f6fb;
            color: #263244;
        }

        .main {
            max-width: 850px;
            margin: auto;
            padding: 35px 20px;
        }

        .card {
            background: white;
            padding: 30px;
            border-radius: 14px;
            border: 1px solid #edf0f5;
            box-shadow: 0 3px 15px rgba(0,0,0,.05);
            text-align: center;
        }

        h1 {
            font-size: 25px;
            margin-bottom: 8px;
        }

        .subtitle {
            color: #7b8494;
            font-size: 14px;
            margin-bottom: 25px;
        }

        .table-info {
            background: #f8fafc;
            padding: 18px;
            border-radius: 10px;
            margin-bottom: 25px;
        }

        .table-info h2 {
            color: #2563eb;
            margin-bottom: 8px;
        }

        .qr-box {
            display: inline-block;
            padding: 18px;
            background: white;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            margin-bottom: 22px;
        }

        .qr-box svg {
            display: block;
            width: 280px;
            max-width: 100%;
            height: auto;
        }

        .url-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            padding: 12px;
            border-radius: 8px;
            font-size: 12px;
            overflow-wrap: anywhere;
            margin-bottom: 22px;
            text-align: left;
        }

        .btn {
            display: inline-block;
            padding: 12px 18px;
            border-radius: 8px;
            text-decoration: none;
            font-size: 14px;
            font-weight: bold;
            border: none;
            cursor: pointer;
            margin: 5px;
        }

        .primary {
            background: #2563eb;
            color: white;
        }

        .success {
            background: #16a36a;
            color: white;
        }

        .secondary {
            background: #e8edf5;
            color: #344054;
        }

        .error {
            background: #fee2e2;
            color: #b91c1c;
            padding: 12px;
            border-radius: 8px;
            margin-bottom: 18px;
        }

        .note {
            color: #7b8494;
            font-size: 13px;
            line-height: 1.6;
            margin-top: 20px;
        }

        @media(max-width: 500px) {

            .main {
                padding: 18px 12px;
            }

            .card {
                padding: 20px 14px;
            }

        }

    </style>

</head>

<body>

<div class="main">

    <div class="card">

        <h1>Table QR Code</h1>

        <p class="subtitle">
            Generate and download your restaurant table QR Code.
        </p>

        <div class="table-info">

            <h2>
                Table <?= e($table["table_number"]) ?>
            </h2>

            <p>
                <?= (int)$table["capacity"] ?> Persons
            </p>

            <p>
                <?= e($table["status"]) ?>
            </p>

        </div>

        <?php if ($error !== ""): ?>

            <div class="error">
                <?= e($error) ?>
            </div>

        <?php endif; ?>

        <?php if ($qrRecord): ?>

            <div class="qr-box">

                <?= $qrSvg ?>

            </div>

            <div class="url-box">

                <strong>Customer URL:</strong>

                <br>

                <?= e($customerUrl) ?>

            </div>

            <div>

                <a
                    href="qr.php?id=<?= (int)$tableId ?>&download=1"
                    class="btn success"
                >
                    Download QR Code
                </a>

                <a
                    href="index.php"
                    class="btn secondary"
                >
                    Back to Tables
                </a>

            </div>

            <p class="note">

                This QR Code is linked to Table
                <?= e($table["table_number"]) ?>.

                Keep this QR Code for this table only.

            </p>

        <?php else: ?>

            <p class="subtitle">
                This table does not have an active QR Code yet.
            </p>

            <form method="POST">

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= e($_SESSION["table_qr_csrf"]) ?>"
                >

                <button
                    type="submit"
                    class="btn primary"
                >
                    Generate QR Code
                </button>

            </form>

            <a
                href="index.php"
                class="btn secondary"
            >
                Back to Tables
            </a>

        <?php endif; ?>

    </div>

</div>

</body>
</html>
