
<?php
session_start();

require_once "../config/database.php";

// =====================================
// 1. BASIC SETTINGS
// =====================================

$branchId = 1;
$token = trim($_GET["token"] ?? "");

if ($token === "" || !preg_match('/^[a-f0-9]{64}$/', $token)) {
    http_response_code(400);
    die("Invalid QR Code.");
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// =====================================
// 2. CHROME REDIRECT GATE
// =====================================

// Only create a customer session after Chrome opens
// the URL with continue=1.

$continueInChrome = ($_GET["continue"] ?? "") === "1";

if (!$continueInChrome) {

    $host = $_SERVER["HTTP_HOST"] ?? "";
    $scriptPath = $_SERVER["SCRIPT_NAME"] ?? "";

    $chromeIntentUrl = "";

    if ($host !== "" && $scriptPath !== "") {

        $chromePath = $scriptPath
            . "?token=" . rawurlencode($token)
            . "&continue=1";

        $chromeIntentUrl =
            "intent://" . $host . $chromePath .
            "#Intent;scheme=http;package=com.android.chrome;end";
    }

    ?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport"
              content="width=device-width, initial-scale=1.0">

        <title>Open Restaurant in Chrome</title>

        <style>
            * {
                box-sizing: border-box;
            }

            body {
                margin: 0;
                padding: 20px;
                min-height: 100vh;
                display: flex;
                align-items: center;
                justify-content: center;
                background: #f4f6fb;
                font-family: Arial, sans-serif;
            }

            .card {
                width: 100%;
                max-width: 420px;
                padding: 35px 25px;
                background: white;
                border-radius: 18px;
                text-align: center;
                box-shadow: 0 5px 25px rgba(0,0,0,.07);
            }

            .icon {
                font-size: 55px;
                margin-bottom: 18px;
            }

            h1 {
                color: #1e293b;
                font-size: 24px;
                margin-bottom: 12px;
            }

            p {
                color: #64748b;
                line-height: 1.7;
                font-size: 14px;
            }

            .button {
                display: block;
                width: 100%;
                margin-top: 25px;
                padding: 16px;
                border-radius: 10px;
                background: #15803d;
                color: white;
                text-decoration: none;
                font-size: 16px;
                font-weight: bold;
            }

            .note {
                font-size: 12px;
                margin-top: 15px;
                color: #94a3b8;
            }
        </style>
    </head>

    <body>

        <div class="card">

            <div class="icon">🍽️</div>

            <h1>Welcome to Our Restaurant</h1>

            <p>
                Please open this restaurant page in Google Chrome
                to start your customer session.
            </p>

            <?php if ($chromeIntentUrl !== ""): ?>

                <a class="button"
                   href="<?= e($chromeIntentUrl) ?>">
                    🌐 Open in Google Chrome
                </a>

            <?php else: ?>

                <p>
                    Unable to open Chrome automatically.
                    Please open this QR link in Google Chrome.
                </p>

            <?php endif; ?>

            <p class="note">
                Your customer session will be created
                after opening this page in Chrome.
            </p>

        </div>

    </body>
    </html>
    <?php

    exit;
}

// =====================================
// 3. CREATE / REUSE STABLE BROWSER TOKEN
// =====================================

$projectCookiePath = rtrim(
    dirname(dirname($_SERVER["SCRIPT_NAME"])),
    "/\\"
) . "/";

if ($projectCookiePath === "//" || $projectCookiePath === "") {
    $projectCookiePath = "/";
}

$browserToken = "";

if (
    !empty($_COOKIE["restaurant_customer_token"]) &&
    preg_match('/^[a-f0-9]{64}$/', $_COOKIE["restaurant_customer_token"])
) {

    $browserToken = $_COOKIE["restaurant_customer_token"];

} else {

    $browserToken = hash(
        "sha256",
        "restaurant-browser-" . session_id()
    );

    setcookie("restaurant_customer_token", $browserToken, [
        "expires" => time() + (365 * 24 * 60 * 60),
        "path" => $projectCookiePath,
        "secure" => (
            !empty($_SERVER["HTTPS"]) &&
            $_SERVER["HTTPS"] !== "off"
        ),
        "httponly" => true,
        "samesite" => "Lax"
    ]);
}

// =====================================
// 4. INITIALIZE VARIABLES
// =====================================

$error = "";
$table = null;
$customerSessionId = null;
$customerNumber = null;
$tableSessionId = null;

// =====================================
// 5. DATABASE TRANSACTION
// =====================================

try {

    $conn->begin_transaction();

    // =====================================
    // 5.1 VERIFY QR CODE AND TABLE
    // =====================================

    $stmt = $conn->prepare("
        SELECT
            rt.id AS table_id,
            rt.branch_id,
            rt.table_number,
            rt.capacity,
            rt.status AS table_status
        FROM table_qr_codes q
        INNER JOIN restaurant_tables rt
            ON rt.id = q.table_id
           AND rt.branch_id = q.branch_id
        WHERE q.qr_token = ?
          AND q.branch_id = ?
          AND q.status = 'ACTIVE'
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->bind_param("si", $token, $branchId);
    $stmt->execute();

    $table = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$table) {
        throw new Exception("This QR Code is invalid or inactive.");
    }

    $tableId = (int)$table["table_id"];

    if ($table["table_status"] === "CLEANING") {
        throw new Exception(
            "This table is currently being cleaned. Please contact our staff."
        );
    }

    // =====================================
    // 5.2 FIND OR CREATE TABLE SESSION
    // =====================================

    $stmt = $conn->prepare("
        SELECT id
        FROM table_sessions
        WHERE table_id = ?
          AND branch_id = ?
          AND status = 'ACTIVE'
        ORDER BY id DESC
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->bind_param("ii", $tableId, $branchId);
    $stmt->execute();

    $activeTableSession = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ($activeTableSession) {

        $tableSessionId = (int)$activeTableSession["id"];

    } else {

        $sessionCode = bin2hex(random_bytes(32));

        $stmt = $conn->prepare("
            INSERT INTO table_sessions
                (branch_id, table_id, session_code, status)
            VALUES
                (?, ?, ?, 'ACTIVE')
        ");

        $stmt->bind_param(
            "iis",
            $branchId,
            $tableId,
            $sessionCode
        );

        $stmt->execute();

        $tableSessionId = (int)$conn->insert_id;
        $stmt->close();
    }

    // =====================================
    // 5.3 GENERATE CUSTOMER TOKEN
    // =====================================

    $customerToken = hash(
        "sha256",
        $browserToken . "|table-session|" . $tableSessionId
    );

    // =====================================
    // 5.4 FIND EXISTING CUSTOMER SESSION
    // =====================================

    $stmt = $conn->prepare("
        SELECT
            id,
            customer_number,
            status
        FROM customer_sessions
        WHERE customer_token = ?
          AND table_session_id = ?
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->bind_param(
        "si",
        $customerToken,
        $tableSessionId
    );

    $stmt->execute();

    $customerSession = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // =====================================
    // 5.5 REUSE OR CREATE CUSTOMER SESSION
    // =====================================

    if ($customerSession) {

        if ($customerSession["status"] !== "ACTIVE") {
            throw new Exception(
                "Your customer session has already been completed. Please contact restaurant staff."
            );
        }

        $customerSessionId = (int)$customerSession["id"];
        $customerNumber = (int)$customerSession["customer_number"];

    } else {

        $stmt = $conn->prepare("
            SELECT COALESCE(MAX(customer_number), 0) + 1 AS next_number
            FROM customer_sessions
            WHERE table_session_id = ?
            FOR UPDATE
        ");

        $stmt->bind_param("i", $tableSessionId);
        $stmt->execute();

        $numberResult = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $customerNumber = (int)$numberResult["next_number"];

        $stmt = $conn->prepare("
            INSERT INTO customer_sessions
                (
                    table_session_id,
                    customer_token,
                    customer_number,
                    status
                )
            VALUES
                (?, ?, ?, 'ACTIVE')
        ");

        $stmt->bind_param(
            "isi",
            $tableSessionId,
            $customerToken,
            $customerNumber
        );

        $stmt->execute();

        $customerSessionId = (int)$conn->insert_id;
        $stmt->close();
    }

    // =====================================
    // 5.6 UPDATE TABLE STATUS
    // =====================================

    $stmt = $conn->prepare("
        UPDATE restaurant_tables
        SET status = 'OCCUPIED'
        WHERE id = ?
          AND branch_id = ?
    ");

    $stmt->bind_param("ii", $tableId, $branchId);
    $stmt->execute();
    $stmt->close();

    // =====================================
    // 5.7 COMMIT TRANSACTION
    // =====================================

    $conn->commit();

    // =====================================
    // 5.8 SAVE CUSTOMER PHP SESSION
    // =====================================

    $_SESSION["customer_token"] = $customerToken;
    $_SESSION["customer_session_id"] = $customerSessionId;
    $_SESSION["customer_table_session_id"] = $tableSessionId;
    $_SESSION["customer_table_id"] = $tableId;
    $_SESSION["customer_number"] = $customerNumber;

    $table["table_status"] = "OCCUPIED";

} catch (Throwable $e) {

    try {
        $conn->rollback();
    } catch (Throwable $ignored) {
        // Ignore rollback errors
    }

    error_log("Customer Entry Error: " . $e->getMessage());

    $error = $e->getMessage();
    $table = null;
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

    <meta charset="UTF-8">

    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Restaurant Customer Page</title>

    <style>

        * {
            box-sizing: border-box;
            margin: 0;
            padding: 0;
        }

        body {
            font-family: Arial, sans-serif;
            background: #f4f6fb;
            color: #263244;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }

        .card {
            background: white;
            width: 100%;
            max-width: 440px;
            padding: 35px 25px;
            border-radius: 18px;
            text-align: center;
            box-shadow: 0 5px 25px rgba(0,0,0,.07);
        }

        .icon {
            font-size: 50px;
            margin-bottom: 18px;
        }

        h1 {
            font-size: 25px;
            margin-bottom: 12px;
            color: #1e293b;
        }

        .subtitle {
            font-size: 14px;
            color: #7b8494;
            line-height: 1.6;
        }

        .table-number {
            color: #2563eb;
            font-size: 25px;
            font-weight: bold;
            margin: 22px 0;
        }

        .details {
            background: #f8fafc;
            border-radius: 12px;
            padding: 16px;
            color: #64748b;
            font-size: 14px;
            line-height: 2;
            text-align: left;
        }

        .details strong {
            color: #334155;
        }

        .status {
            display: inline-block;
            background: #dcfce7;
            color: #15803d;
            padding: 5px 12px;
            border-radius: 20px;
            font-size: 12px;
            font-weight: bold;
        }

        .customer-number {
            color: #2563eb;
            font-size: 20px;
            font-weight: bold;
        }

        .message {
            background: #eff6ff;
            color: #1d4ed8;
            border-radius: 10px;
            padding: 16px;
            margin-top: 22px;
            font-size: 14px;
            line-height: 1.7;
        }

        .menu-button {
            display: block;
            width: 100%;
            margin-top: 15px;
            padding: 15px;
            color: white;
            text-decoration: none;
            border-radius: 10px;
            font-size: 16px;
            font-weight: bold;
            background: #172554;
        }

        .menu-button:hover {
            background: #1e40af;
        }

        .error {
            background: #fef2f2;
            color: #dc2626;
            border-radius: 10px;
            padding: 16px;
            margin-top: 20px;
            font-size: 14px;
            line-height: 1.6;
        }

        .footer {
            margin-top: 25px;
            font-size: 12px;
            color: #94a3b8;
        }

    </style>

</head>

<body>

<div class="card">

    <?php if ($error !== ""): ?>

        <div class="icon">⚠️</div>

        <h1>Unable to Enter</h1>

        <div class="error">
            <?= e($error) ?>
        </div>

        <div class="footer">
            Please contact our restaurant staff.
        </div>

    <?php else: ?>

        <div class="icon">🍽️</div>

        <h1>Welcome to Our Restaurant</h1>

        <p class="subtitle">
            Your table has been identified successfully.
        </p>

        <div class="table-number">
            Table <?= e($table["table_number"]) ?>
        </div>

        <div class="details">

            <strong>Table Information</strong>
            <br>

            Capacity:
            <?= (int)$table["capacity"] ?> Persons

            <br>

            Table Status:

            <span class="status">
                <?= e($table["table_status"]) ?>
            </span>

            <br>

            Customer Number:

            <span class="customer-number">
                <?= (int)$customerNumber ?>
            </span>

            <br>

            Customer Session:

            <span class="status">ACTIVE</span>

        </div>

        <div class="message">

            <strong>You are successfully connected!</strong>

            <br>

            Your customer session has been created.

            <br>

            You can now continue to our restaurant menu.

        </div>

        <a href="menu.php" class="menu-button">
            View Restaurant Menu →
        </a>

        <div class="footer">
            Thank you for choosing our restaurant ❤️
        </div>

    <?php endif; ?>

</div>

</body>
</html>
