
<?php
session_start();

require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

$branchId = 1;
$error = "";

// ============================================
// 1. READ SUCCESS MESSAGE ONCE
// ============================================

$successOrder = $_SESSION["checkout_success"] ?? null;
unset($_SESSION["checkout_success"]);

// ============================================
// 2. CUSTOMER SESSION VALIDATION
// ============================================

if (
    empty($_SESSION["customer_token"]) ||
    empty($_SESSION["customer_session_id"]) ||
    empty($_SESSION["customer_table_session_id"]) ||
    empty($_SESSION["customer_table_id"])
) {
    die("Customer session not found. Please scan the table QR code again.");
}

$customerToken = $_SESSION["customer_token"];
$customerSessionId = (int) $_SESSION["customer_session_id"];
$tableSessionId = (int) $_SESSION["customer_table_session_id"];
$tableId = (int) $_SESSION["customer_table_id"];

$stmt = $conn->prepare("
    SELECT id
    FROM customer_sessions
    WHERE id = ?
      AND customer_token = ?
      AND table_session_id = ?
      AND status = 'ACTIVE'
    LIMIT 1
");

$stmt->bind_param(
    "isi",
    $customerSessionId,
    $customerToken,
    $tableSessionId
);

$stmt->execute();

if ($stmt->get_result()->num_rows !== 1) {
    die("Customer session is no longer active. Please scan the QR code again.");
}

$stmt->close();

// Get actual table number
$stmt = $conn->prepare("
    SELECT table_number
    FROM restaurant_tables
    WHERE id = ?
      AND branch_id = ?
    LIMIT 1
");

$stmt->bind_param("ii", $tableId, $branchId);
$stmt->execute();

$tableInfo = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$tableInfo) {
    die("Restaurant table not found.");
}

$tableNumber = $tableInfo["table_number"];

// ============================================
// 3. CSRF TOKEN
// ============================================

if (empty($_SESSION["checkout_csrf"])) {
    $_SESSION["checkout_csrf"] = bin2hex(random_bytes(32));
}

// ============================================
// 4. LOAD ALL ACTIVE PAYMENT ACCOUNTS
// ============================================

$paymentAccounts = [];

$stmt = $conn->prepare("
    SELECT
        id,
        provider,
        merchant_name,
        merchant_account,
        merchant_qr_image
    FROM branch_payment_accounts
    WHERE branch_id = ?
      AND status = 'ACTIVE'
    ORDER BY id ASC
");

$stmt->bind_param("i", $branchId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {

    // Use account ID so multiple accounts
    // with the same provider can also be displayed.
    $accountId = (int) $row["id"];

    $paymentAccounts[$accountId] = $row;
}

$stmt->close();

// ============================================
// 5. LOAD CART FROM DATABASE
// ============================================

function loadCheckoutCart(
    $conn,
    $branchId,
    $tableSessionId,
    $customerSessionId,
    $lockRows = false
) {

    $sql = "
        SELECT
            c.branch_menu_id,
            c.quantity,

            bm.menu_id,
            bm.menu_type,
            bm.local_name,
            bm.price,
            bm.is_available,

            m.menu_name,
            m.status AS menu_status,

            mc.status AS category_status

        FROM customer_cart_items c

        INNER JOIN branch_menus bm
            ON bm.id = c.branch_menu_id

        LEFT JOIN menus m
            ON m.id = bm.menu_id

        LEFT JOIN menu_categories mc
            ON mc.id = m.category_id

        WHERE c.branch_id = ?
          AND c.table_session_id = ?
          AND c.customer_session_id = ?
          AND bm.branch_id = ?

        ORDER BY c.id ASC
    ";

    if ($lockRows) {
        $sql .= " FOR UPDATE";
    }

    $stmt = $conn->prepare($sql);

    $stmt->bind_param(
        "iiii",
        $branchId,
        $tableSessionId,
        $customerSessionId,
        $branchId
    );

    $stmt->execute();

    $result = $stmt->get_result();

    $items = [];
    $totalQuantity = 0;
    $grandTotal = 0;

    while ($row = $result->fetch_assoc()) {

        $branchMenuId = (int) $row["branch_menu_id"];
        $quantity = (int) $row["quantity"];

        if (
            $branchMenuId <= 0 ||
            $quantity <= 0 ||
            $quantity > 99
        ) {
            $stmt->close();
            throw new Exception("Invalid cart item.");
        }

        if ((int) $row["is_available"] !== 1) {
            $stmt->close();
            throw new Exception(
                "A selected menu is unavailable. Please return to the menu page."
            );
        }

        if ($row["menu_type"] === "GLOBAL") {

            if (
                empty($row["menu_id"]) ||
                $row["menu_status"] === null ||
                (int) $row["menu_status"] !== 1 ||
                $row["category_status"] === null ||
                (int) $row["category_status"] !== 1
            ) {
                $stmt->close();
                throw new Exception(
                    "A selected menu or category is inactive."
                );
            }

            $menuName = $row["menu_name"];

        } elseif ($row["menu_type"] === "LOCAL") {

            $menuName = $row["local_name"];

        } else {

            $stmt->close();
            throw new Exception("Invalid menu type.");
        }

        if (
            empty($menuName) ||
            (float) $row["price"] <= 0
        ) {
            $stmt->close();
            throw new Exception("Invalid menu information.");
        }

        $price = (float) $row["price"];
        $subtotal = $price * $quantity;

        $items[] = [
            "branch_menu_id" => $branchMenuId,
            "menu_name" => $menuName,
            "price" => $price,
            "quantity" => $quantity,
            "subtotal" => $subtotal
        ];

        $totalQuantity += $quantity;
        $grandTotal += $subtotal;
    }

    $stmt->close();

    if (empty($items)) {
        throw new Exception(
            "Your cart is empty. Please add menu items first."
        );
    }

    return [
        "items" => $items,
        "total_quantity" => $totalQuantity,
        "grand_total" => $grandTotal
    ];
}

// ============================================
// 6. PAYMENT METHOD LABEL
// ============================================

function paymentMethodLabel($provider)
{
    $provider = strtoupper(trim((string) $provider));

    $labels = [
        "KBZPAY" => "KPay",
        "WAVEPAY" => "WavePay"
    ];

    return $labels[$provider] ?? ucwords(
        strtolower(str_replace(["_", "-"], " ", $provider))
    );
}

// ============================================
// 7. GET CURRENT CUSTOMER CART
// ============================================

$cartData = null;
$items = [];
$totalQuantity = 0;
$grandTotal = 0;

if (!$successOrder) {

    try {

        $cartData = loadCheckoutCart(
            $conn,
            $branchId,
            $tableSessionId,
            $customerSessionId
        );

        $items = $cartData["items"];
        $totalQuantity = $cartData["total_quantity"];
        $grandTotal = $cartData["grand_total"];

    } catch (Throwable $e) {

        $error = $e->getMessage();
    }
}

// ============================================
// 8. SUBMIT ORDER
// ============================================

if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    !$successOrder
) {

    $absolutePath = null;
    $transactionStarted = false;

    try {

        // CSRF CHECK
        if (
            empty($_POST["csrf_token"]) ||
            !hash_equals(
                $_SESSION["checkout_csrf"],
                $_POST["csrf_token"]
            )
        ) {
            throw new Exception(
                "Invalid request. Please refresh the page."
            );
        }

        // ====================================
        // VALIDATE SELECTED PAYMENT ACCOUNT
        // ====================================

        $paymentAccountId = filter_var(
            $_POST["payment_account_id"] ?? null,
            FILTER_VALIDATE_INT
        );

        if (
            !$paymentAccountId ||
            !isset($paymentAccounts[$paymentAccountId])
        ) {
            throw new Exception("Please select a payment method.");
        }

        // Recheck the account directly from DB.
        // This prevents submitting an account that
        // was disabled after the checkout page loaded.

        $accountStmt = $conn->prepare("
            SELECT id, provider
            FROM branch_payment_accounts
            WHERE id = ?
              AND branch_id = ?
              AND status = 'ACTIVE'
            LIMIT 1
        ");

        $accountStmt->bind_param(
            "ii",
            $paymentAccountId,
            $branchId
        );

        $accountStmt->execute();

        $selectedAccount = $accountStmt->get_result()->fetch_assoc();

        $accountStmt->close();

        if (!$selectedAccount) {
            throw new Exception(
                "Selected payment method is no longer available. Please refresh the page."
            );
        }

        $provider = $selectedAccount["provider"];

        // ====================================
        // SCREENSHOT VALIDATION
        // ====================================

        if (
            !isset($_FILES["payment_screenshot"]) ||
            $_FILES["payment_screenshot"]["error"] !== UPLOAD_ERR_OK
        ) {
            throw new Exception(
                "Please upload a NEW payment screenshot for this order."
            );
        }

        $file = $_FILES["payment_screenshot"];

        if (
            $file["size"] <= 0 ||
            $file["size"] > 5 * 1024 * 1024
        ) {
            throw new Exception(
                "Screenshot must not exceed 5 MB."
            );
        }

        if (!is_uploaded_file($file["tmp_name"])) {
            throw new Exception("Invalid uploaded file.");
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mimeType = $finfo->file($file["tmp_name"]);

        $allowedTypes = [
            "image/jpeg" => "jpg",
            "image/png" => "png"
        ];

        if (!isset($allowedTypes[$mimeType])) {
            throw new Exception(
                "Only JPG, JPEG and PNG images are allowed."
            );
        }

        if (getimagesize($file["tmp_name"]) === false) {
            throw new Exception(
                "Uploaded file is not a valid image."
            );
        }

        // ====================================
        // CREATE UPLOAD DIRECTORY
        // ====================================

        $uploadDirectory = __DIR__ .
            "/../uploads/payment_screenshots/";

        if (
            !is_dir($uploadDirectory) &&
            !mkdir($uploadDirectory, 0755, true)
        ) {
            throw new Exception(
                "Cannot create screenshot folder."
            );
        }

        if (!is_writable($uploadDirectory)) {
            throw new Exception(
                "Screenshot folder is not writable."
            );
        }

        $fileName = bin2hex(random_bytes(16)) .
            "." . $allowedTypes[$mimeType];

        $absolutePath = $uploadDirectory . $fileName;

        $relativePath =
            "uploads/payment_screenshots/" . $fileName;

        // ====================================
        // DATABASE TRANSACTION
        // ====================================

        $conn->begin_transaction();
        $transactionStarted = true;

        // Lock branch to safely generate daily order number.
        $lockStmt = $conn->prepare("
            SELECT id
            FROM branches
            WHERE id = ?
            FOR UPDATE
        ");

        $lockStmt->bind_param("i", $branchId);
        $lockStmt->execute();

        if ($lockStmt->get_result()->num_rows !== 1) {
            throw new Exception("Restaurant branch not found.");
        }

        $lockStmt->close();

        // RELOAD AND LOCK DATABASE CART
        $cartData = loadCheckoutCart(
            $conn,
            $branchId,
            $tableSessionId,
            $customerSessionId,
            true
        );

        $items = $cartData["items"];
        $totalQuantity = $cartData["total_quantity"];
        $grandTotal = $cartData["grand_total"];

        if (empty($items) || $grandTotal <= 0) {
            throw new Exception("Your cart is empty.");
        }

        // GENERATE DAILY ORDER NUMBER
        $orderDate = date("Y-m-d");

        $numberStmt = $conn->prepare("
            SELECT COALESCE(
                MAX(
                    CASE
                        WHEN order_number REGEXP '^[0-9]+$'
                        THEN CAST(order_number AS UNSIGNED)
                        ELSE 0
                    END
                ),
                0
            ) + 1 AS next_number
            FROM orders
            WHERE branch_id = ?
              AND order_date = ?
        ");

        $numberStmt->bind_param(
            "is",
            $branchId,
            $orderDate
        );

        $numberStmt->execute();

        $numberRow = $numberStmt->get_result()->fetch_assoc();

        $orderNumber = (string) $numberRow["next_number"];

        $numberStmt->close();

        // ====================================
        // INSERT ORDER
        // ====================================

        $orderStmt = $conn->prepare("
            INSERT INTO orders (
                branch_id,
                table_session_id,
                customer_session_id,
                order_number,
                order_date,
                queue_sequence,
                total_quantity,
                subtotal,
                total_amount,
                status
            )
            VALUES (?, ?, ?, ?, ?, NULL, ?, ?, ?, 'AWAITING_PAYMENT')
        ");

        $orderStmt->bind_param(
            "iiissidd",
            $branchId,
            $tableSessionId,
            $customerSessionId,
            $orderNumber,
            $orderDate,
            $totalQuantity,
            $grandTotal,
            $grandTotal
        );

        $orderStmt->execute();

        $orderId = $conn->insert_id;

        $orderStmt->close();

        // ====================================
        // INSERT ORDER ITEMS
        // ====================================

        $itemStmt = $conn->prepare("
            INSERT INTO order_items (
                order_id,
                branch_id,
                branch_menu_id,
                menu_name_snapshot,
                unit_price,
                quantity,
                subtotal
            )
            VALUES (?, ?, ?, ?, ?, ?, ?)
        ");

        foreach ($items as $item) {

            $itemStmt->bind_param(
                "iiisdid",
                $orderId,
                $branchId,
                $item["branch_menu_id"],
                $item["menu_name"],
                $item["price"],
                $item["quantity"],
                $item["subtotal"]
            );

            $itemStmt->execute();
        }

        $itemStmt->close();

        // ====================================
        // SAVE SCREENSHOT
        // ====================================

        if (
            !move_uploaded_file(
                $file["tmp_name"],
                $absolutePath
            )
        ) {
            throw new Exception(
                "Failed to save payment screenshot."
            );
        }

        // ====================================
        // INSERT PAYMENT
        // ====================================

        $idempotencyKey = bin2hex(random_bytes(32));

        $paymentStmt = $conn->prepare("
            INSERT INTO payments (
                branch_id,
                table_session_id,
                screenshot_path,
                idempotency_key,
                provider,
                amount,
                currency,
                status
            )
            VALUES (?, ?, ?, ?, ?, ?, 'MMK', 'PENDING')
        ");

        $paymentStmt->bind_param(
            "iisssd",
            $branchId,
            $tableSessionId,
            $relativePath,
            $idempotencyKey,
            $provider,
            $grandTotal
        );

        $paymentStmt->execute();

        $paymentId = $conn->insert_id;

        $paymentStmt->close();

        // ====================================
        // LINK PAYMENT TO ORDER
        // ====================================

        $linkStmt = $conn->prepare("
            INSERT INTO payment_orders (
                branch_id,
                table_session_id,
                payment_id,
                order_id,
                allocated_amount
            )
            VALUES (?, ?, ?, ?, ?)
        ");

        $linkStmt->bind_param(
            "iiiid",
            $branchId,
            $tableSessionId,
            $paymentId,
            $orderId,
            $grandTotal
        );

        $linkStmt->execute();
        $linkStmt->close();

        // ====================================
        // SEND NOTIFICATION TO COUNTER
        // KEEP NOTIFICATION
        // NO SOUND CODE HERE
        // ====================================

        $notificationTitle = "New Order - Payment Verification Required";

        $notificationMessage =
            "A new order has been submitted. " .
            "Table: " . $tableNumber .
            " | Order Number: " . $orderNumber .
            " | Total Amount: " . number_format($grandTotal) .
            " MMK. Payment screenshot is waiting for verification.";

        $notificationStmt = $conn->prepare("
            INSERT INTO notifications (
                branch_id,
                user_id,
                title,
                message,
                is_read,
                created_at
            )
            SELECT DISTINCT
                ?,
                bu.user_id,
                ?,
                ?,
                0,
                NOW()
            FROM branch_users bu
            WHERE bu.branch_id = ?
              AND bu.role_id = 3
        ");

        $notificationStmt->bind_param(
            "issi",
            $branchId,
            $notificationTitle,
            $notificationMessage,
            $branchId
        );

        $notificationStmt->execute();
        $notificationStmt->close();

        // ====================================
        // CLEAR ONLY THIS CUSTOMER'S CART
        // ====================================

        $deleteCartStmt = $conn->prepare("
            DELETE FROM customer_cart_items
            WHERE branch_id = ?
              AND table_session_id = ?
              AND customer_session_id = ?
        ");

        $deleteCartStmt->bind_param(
            "iii",
            $branchId,
            $tableSessionId,
            $customerSessionId
        );

        $deleteCartStmt->execute();
        $deleteCartStmt->close();

        // ====================================
        // COMMIT TRANSACTION
        // ====================================

        $conn->commit();
        $transactionStarted = false;

        unset($_SESSION["customer_cart"]);

        $_SESSION["checkout_success"] = [
            "order_id" => $orderId,
            "order_number" => $orderNumber,
            "total_quantity" => $totalQuantity,
            "total_amount" => $grandTotal,
            "provider" => $provider
        ];

        $_SESSION["checkout_csrf"] = bin2hex(random_bytes(32));

        header("Location: checkout.php");
        exit;

    } catch (Throwable $e) {

        if ($transactionStarted) {
            $conn->rollback();
        }

        if (
            $absolutePath !== null &&
            file_exists($absolutePath)
        ) {
            unlink($absolutePath);
        }

        $error = $e->getMessage();
    }
}

// ============================================
// 9. HTML OUTPUT
// ============================================

function h($value)
{
    return htmlspecialchars(
        (string) $value,
        ENT_QUOTES,
        "UTF-8"
    );
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">

<meta name="viewport"
content="width=device-width, initial-scale=1.0">

<title>Restaurant Checkout</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 20px;
    background: #f4f6f8;
    font-family: Arial, sans-serif;
    color: #222;
}

.container {
    max-width: 760px;
    margin: 20px auto;
    padding: 25px;
    background: white;
    border-radius: 12px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.08);
}

h2 {
    margin-top: 0;
}

.back {
    display: inline-block;
    margin-bottom: 20px;
    color: #2563eb;
    text-decoration: none;
}

table {
    width: 100%;
    border-collapse: collapse;
    margin: 15px 0;
}

th, td {
    padding: 12px 8px;
    border-bottom: 1px solid #eee;
    text-align: left;
}

.total {
    text-align: right;
    font-size: 23px;
    font-weight: bold;
    color: #15803d;
    margin: 20px 0;
}

.payment-option {
    display: block;
    padding: 15px;
    margin: 10px 0;
    border: 1px solid #ddd;
    border-radius: 8px;
    cursor: pointer;
}

.payment-option:hover {
    background: #f8fafc;
}

.payment-option:has(input:checked) {
    border-color: #15803d;
    background: #f0fdf4;
}

.qr-box {
    text-align: center;
    padding: 20px;
    margin: 15px 0;
    background: #f8fafc;
    border: 1px solid #e5e7eb;
    border-radius: 10px;
    min-height: 100px;
}

.qr-box img {
    display: block;
    width: 250px;
    max-width: 100%;
    height: auto;
    max-height: 350px;
    object-fit: contain;
    margin: 15px auto;
    border-radius: 8px;
}

.account-name {
    font-size: 18px;
    font-weight: bold;
    margin: 5px 0;
}

.account-number {
    font-size: 17px;
    color: #15803d;
    font-weight: bold;
    margin: 8px 0;
    word-break: break-word;
}

.payment-provider {
    color: #475569;
    font-size: 14px;
    margin-bottom: 12px;
}

input[type="file"] {
    display: block;
    width: 100%;
    padding: 12px;
    margin: 12px 0 20px;
    border: 1px solid #ddd;
    border-radius: 8px;
}

button {
    width: 100%;
    padding: 15px;
    border: none;
    border-radius: 8px;
    background: #15803d;
    color: white;
    font-size: 16px;
    font-weight: bold;
    cursor: pointer;
}

button:hover {
    background: #166534;
}

.error {
    padding: 13px;
    margin-bottom: 15px;
    color: #991b1b;
    background: #fee2e2;
    border-radius: 8px;
}

.notice {
    padding: 13px;
    margin: 15px 0;
    color: #9a3412;
    background: #fff7ed;
    border-radius: 8px;
}

.success {
    padding: 20px;
    background: #f0fdf4;
    border-radius: 10px;
    text-align: center;
}

.success h2 {
    color: #15803d;
}

.success p {
    line-height: 1.7;
}

@media(max-width: 550px) {

    body {
        padding: 10px;
    }

    .container {
        padding: 16px;
    }

    th, td {
        padding: 9px 5px;
        font-size: 13px;
    }

}

</style>

</head>

<body>

<div class="container">

<?php if ($successOrder): ?>

    <div class="success">

        <h2>Order Submitted Successfully!</h2>

        <p>Your order has been received.</p>

        <p>
            <strong>Order ID:</strong><br>
            <?= h($successOrder["order_id"]) ?>
        </p>

        <p>
            <strong>Order Number:</strong><br>
            <?= h($successOrder["order_number"]) ?>
        </p>

        <p>
            <strong>Total Quantity:</strong>
            <?= h($successOrder["total_quantity"]) ?>
        </p>

        <p>
            <strong>Total Amount:</strong>
            <?= number_format($successOrder["total_amount"]) ?>
            MMK
        </p>

        <p>
            <strong>Payment Method:</strong>
            <?= h(paymentMethodLabel($successOrder["provider"])) ?>
        </p>

        <div class="notice">
            Your payment screenshot has been submitted.
            Please wait while the counter verifies your payment.
            Your queue number will be assigned after the counter confirms your payment.
        </div>

        <a href="menu.php" class="back">
            ← Return to Menu and Order Again
        </a>

    </div>

<?php else: ?>

    <a href="menu.php" class="back">
        ← Back to Menu
    </a>

    <h2>Checkout</h2>

    <p>
        Table Number:
        <strong><?= h($tableNumber) ?></strong>
    </p>

    <?php if ($error !== ""): ?>

        <div class="error">
            <?= h($error) ?>
        </div>

    <?php endif; ?>

    <?php if (!empty($items)): ?>

        <h3>Order Summary</h3>

        <table>

            <thead>
                <tr>
                    <th>Menu</th>
                    <th>Price</th>
                    <th>Qty</th>
                    <th>Subtotal</th>
                </tr>
            </thead>

            <tbody>

                <?php foreach ($items as $item): ?>

                    <tr>
                        <td><?= h($item["menu_name"]) ?></td>
                        <td><?= number_format($item["price"]) ?></td>
                        <td><?= h($item["quantity"]) ?></td>
                        <td><?= number_format($item["subtotal"]) ?></td>
                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>

        <p>
            Total Quantity:
            <strong><?= h($totalQuantity) ?></strong>
        </p>

        <div class="total">
            Total:
            <?= number_format($grandTotal) ?>
            MMK
        </div>

        <?php if (!empty($paymentAccounts)): ?>

            <form
                method="POST"
                enctype="multipart/form-data"
                autocomplete="off"
            >

                <input
                    type="hidden"
                    name="csrf_token"
                    value="<?= h($_SESSION["checkout_csrf"]) ?>"
                >

                <h3>1. Select Payment Method</h3>

                <?php foreach ($paymentAccounts as $accountId => $account): ?>

                    <label class="payment-option">

                        <input
                            type="radio"
                            name="payment_account_id"
                            value="<?= h($accountId) ?>"
                            required
                            <?= $accountId === array_key_first($paymentAccounts) ? "checked" : "" ?>
                        >

                        <strong>
                            <?= h(paymentMethodLabel($account["provider"])) ?>
                        </strong>

                        <?php if (!empty($account["merchant_name"])): ?>
                            - <?= h($account["merchant_name"]) ?>
                        <?php endif; ?>

                    </label>

                <?php endforeach; ?>

                <div class="qr-box" id="qrBox">
                    Loading payment information...
                </div>

                <h3>2. Upload Payment Screenshot</h3>

                <p>
                    Upload a NEW payment screenshot for every order.
                </p>

                <input
                    type="file"
                    name="payment_screenshot"
                    accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                    required
                >

                <div class="notice">
                    Payment will be checked manually by the counter.
                    Your order will not be sent to the kitchen
                    until the payment is verified.
                </div>

                <button type="submit">
                    Submit Order
                </button>

            </form>

        <?php else: ?>

            <div class="error">
                No active payment methods are available.
                Please contact the counter.
            </div>

        <?php endif; ?>

    <?php else: ?>

        <div class="error">
            Your cart is empty. Please return to the menu.
        </div>

        <a href="menu.php">
            Go to Menu
        </a>

    <?php endif; ?>

<?php endif; ?>

</div>

<script>

const paymentAccounts = <?php

echo json_encode(
    $paymentAccounts,
    JSON_HEX_TAG |
    JSON_HEX_APOS |
    JSON_HEX_QUOT |
    JSON_HEX_AMP
);

?>;

const qrBox = document.getElementById("qrBox");

function escapeHtml(value) {

    return String(value).replace(/[&<>"']/g, function(char) {

        return {
            "&": "&amp;",
            "<": "&lt;",
            ">": "&gt;",
            '"': "&quot;",
            "'": "&#039;"
        }[char];

    });

}

function showPaymentAccount(accountId) {

    if (!qrBox) {
        return;
    }

    const account = paymentAccounts[accountId];

    if (!account) {
        qrBox.textContent = "Payment account not found.";
        return;
    }

    let html = "";

    const provider = String(account.provider || "");

    let providerLabel = provider;

    if (provider.toUpperCase() === "KBZPAY") {
        providerLabel = "KPay";
    } else if (provider.toUpperCase() === "WAVEPAY") {
        providerLabel = "WavePay";
    }

    html += '<div class="payment-provider">' +
        escapeHtml(providerLabel) +
        '</div>';

    if (account.merchant_name) {

        html += '<div class="account-name">' +
            escapeHtml(account.merchant_name) +
            '</div>';

    }

    if (account.merchant_account) {

        html += '<div class="account-number">' +
            escapeHtml(account.merchant_account) +
            '</div>';

    }

    if (account.merchant_qr_image) {

        let imagePath = String(account.merchant_qr_image).trim();

        // Support relative paths stored in the database.
        if (!/^https?:\/\//i.test(imagePath)) {

            imagePath = "../" +
                imagePath.replace(/^\/+/, "");

        }

        html += '<img src="' +
            escapeHtml(imagePath) +
            '" alt="Payment QR Code" ' +
            'onerror="this.style.display=\'none\'; this.nextElementSibling.style.display=\'block\';">';

        html += '<p style="display:none;color:#b91c1c;">' +
            'QR image could not be loaded. Please contact the counter.' +
            '</p>';

    } else {

        html += '<p style="color:#b91c1c;">' +
            'Payment QR image is not configured.' +
            '</p>';

    }

    qrBox.innerHTML = html;

}

// Change payment account
document.querySelectorAll(
    'input[name="payment_account_id"]'
).forEach(function(radio) {

    radio.addEventListener("change", function() {

        showPaymentAccount(this.value);

    });

});

// Show first selected payment account immediately
const selectedPayment = document.querySelector(
    'input[name="payment_account_id"]:checked'
);

if (selectedPayment) {
    showPaymentAccount(selectedPayment.value);
}

</script>

</body>
</html>
