<?php
session_start();

require_once "../config/database.php";
date_default_timezone_set("Asia/Yangon");

$branchId = 1;
$error = "";
$orders = [];

$myOrdersCount = 0;
$rejectedOrdersCount = 0;
$overpaidOrdersCount = 0;

function h($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

function orderStatusLabel($status)
{
    $labels = [
        "AWAITING_PAYMENT" => "Awaiting Payment",
        "PAID_QUEUED" => "Paid - Waiting for Kitchen",
        "ACCEPTED" => "Accepted",
        "PREPARING" => "Preparing",
        "READY" => "Ready",
        "SERVED" => "Served",
        "COMPLETED" => "Completed",
        "CANCELLED" => "Cancelled"
    ];

    return $labels[$status] ?? $status;
}

function paymentStatusLabel($status)
{
    $labels = [
        "PENDING" => "Pending Verification",
        "PROCESSING" => "Processing",
        "PAID" => "Paid",
        "FAILED" => "Failed",
        "EXPIRED" => "Expired",
        "REFUNDED" => "Refunded",
        "REJECTED" => "Rejected"
    ];

    return $labels[$status] ?? $status;
}

function orderStatusClass($status)
{
    $classes = [
        "AWAITING_PAYMENT" => "waiting",
        "PAID_QUEUED" => "paid",
        "ACCEPTED" => "paid",
        "PREPARING" => "preparing",
        "READY" => "ready",
        "SERVED" => "completed",
        "COMPLETED" => "completed",
        "CANCELLED" => "cancelled"
    ];

    return $classes[$status] ?? "waiting";
}

function paymentStatusClass($status)
{
    $classes = [
        "PENDING" => "waiting",
        "PROCESSING" => "preparing",
        "PAID" => "paid",
        "FAILED" => "cancelled",
        "EXPIRED" => "cancelled",
        "REFUNDED" => "cancelled",
        "REJECTED" => "cancelled"
    ];

    return $classes[$status] ?? "waiting";
}

function formatOrderDate($date)
{
    if (empty($date)) {
        return "-";
    }

    $timestamp = strtotime($date);

    if ($timestamp === false) {
        return h($date);
    }

    return date("Y-m-d h:i:s A", $timestamp);
}

function isOverpaidPayment($payment)
{
    return (
        ($payment["status"] ?? "") === "PAID" &&
        ($payment["rejection_reason"] ?? "") === "OVERPAID" &&
        !empty($payment["overpayment_id"]) &&
        isset($payment["overpaid_amount"]) &&
        (float)$payment["overpaid_amount"] > 0 &&
        in_array(
            ($payment["overpayment_status"] ?? ""),
            ["PENDING", "COLLECTED"],
            true
        )
    );
}

function getLatestPayment($order)
{
    $payments = $order["payments"] ?? [];

    if (empty($payments)) {
        return null;
    }

    return $payments[count($payments) - 1];
}

// ============================================
// 1. CUSTOMER SESSION VALIDATION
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
$customerSessionId = (int)$_SESSION["customer_session_id"];
$tableSessionId = (int)$_SESSION["customer_table_session_id"];
$tableId = (int)$_SESSION["customer_table_id"];

// ============================================
// 2. VERIFY CUSTOMER SESSION
// ============================================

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

$sessionValid = ($stmt->get_result()->num_rows === 1);

$stmt->close();

if (!$sessionValid) {
    die("Customer session is no longer active. Please scan the QR code again.");
}

// ============================================
// 3. GET TABLE INFORMATION
// ============================================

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
// 4. CSRF TOKEN
// ============================================

if (empty($_SESSION["history_csrf"])) {
    $_SESSION["history_csrf"] = bin2hex(random_bytes(32));
}

// ============================================
// 5. FLASH MESSAGES
// ============================================

$successMessage = $_SESSION["history_success"] ?? "";
unset($_SESSION["history_success"]);

if (!empty($_SESSION["history_error"])) {
    $error = $_SESSION["history_error"];
    unset($_SESSION["history_error"]);
}

// ============================================
// 6. LOAD ACTIVE PAYMENT ACCOUNTS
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
      AND provider IN ('KBZPAY', 'WAVEPAY')
    ORDER BY id ASC
");

$stmt->bind_param("i", $branchId);
$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $paymentAccounts[$row["provider"]] = $row;
}

$stmt->close();

// ============================================
// 7. RESUBMIT REJECTED PAYMENT AS A NEW ORDER
// ============================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $absolutePath = null;
    $transactionStarted = false;

    try {

        // 7.1 CSRF VALIDATION

        $sessionCsrf = $_SESSION["history_csrf"] ?? "";
        $postedCsrf = $_POST["csrf_token"] ?? "";

        if (
            $sessionCsrf === "" ||
            $postedCsrf === "" ||
            !hash_equals($sessionCsrf, $postedCsrf)
        ) {
            throw new Exception(
                "Invalid request. Please refresh the page and try again."
            );
        }

        // 7.2 ORDER ID VALIDATION

        $orderId = filter_input(
            INPUT_POST,
            "order_id",
            FILTER_VALIDATE_INT
        );

        if (!$orderId || $orderId <= 0) {
            throw new Exception("Invalid order information.");
        }

        // 7.3 PAYMENT METHOD VALIDATION

        $provider = $_POST["payment_method"] ?? "";

        if (!in_array($provider, ["KBZPAY", "WAVEPAY"], true)) {
            throw new Exception("Please select a payment method.");
        }

        if (!isset($paymentAccounts[$provider])) {
            throw new Exception("Selected payment method is unavailable.");
        }

        // 7.4 SCREENSHOT VALIDATION

        if (
            !isset($_FILES["payment_screenshot"]) ||
            $_FILES["payment_screenshot"]["error"] !== UPLOAD_ERR_OK
        ) {
            throw new Exception("Please upload a new payment screenshot.");
        }

        $file = $_FILES["payment_screenshot"];

        if ($file["size"] <= 0 || $file["size"] > 5 * 1024 * 1024) {
            throw new Exception("Screenshot must not exceed 5 MB.");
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
            throw new Exception("Only JPG, JPEG and PNG images are allowed.");
        }

        if (getimagesize($file["tmp_name"]) === false) {
            throw new Exception("Uploaded file is not a valid image.");
        }

        // 7.5 UPLOAD DIRECTORY

        $uploadDirectory = __DIR__ . "/../uploads/payment_screenshots/";

        if (
            !is_dir($uploadDirectory) &&
            !mkdir($uploadDirectory, 0755, true)
        ) {
            throw new Exception("Cannot create screenshot folder.");
        }

        if (!is_writable($uploadDirectory)) {
            throw new Exception("Screenshot folder is not writable.");
        }

        $fileName = bin2hex(random_bytes(16)) . "." . $allowedTypes[$mimeType];

        $absolutePath = $uploadDirectory . $fileName;
        $relativePath = "uploads/payment_screenshots/" . $fileName;

        // 7.6 START TRANSACTION

        $conn->begin_transaction();
        $transactionStarted = true;

        // Lock branch for safe daily order number generation.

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

        // 7.7 LOCK ORIGINAL ORDER

        $stmt = $conn->prepare("
            SELECT
                id,
                total_quantity,
                subtotal,
                total_amount,
                status
            FROM orders
            WHERE id = ?
              AND branch_id = ?
              AND table_session_id = ?
              AND customer_session_id = ?
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->bind_param(
            "iiii",
            $orderId,
            $branchId,
            $tableSessionId,
            $customerSessionId
        );

        $stmt->execute();

        $oldOrder = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$oldOrder) {
            throw new Exception(
                "Order not found or you do not have permission to update it."
            );
        }

        if ($oldOrder["status"] !== "AWAITING_PAYMENT") {
            throw new Exception(
                "This order is no longer waiting for payment."
            );
        }

        $orderAmount = (float)$oldOrder["total_amount"];
        $totalQuantity = (int)$oldOrder["total_quantity"];
        $subtotal = (float)$oldOrder["subtotal"];

        if ($orderAmount <= 0 || $totalQuantity <= 0) {
            throw new Exception("Invalid order information.");
        }

        // 7.8 LOCK AND CHECK LATEST PAYMENT

        $stmt = $conn->prepare("
            SELECT
                p.id,
                p.status,
                p.rejection_reason
            FROM payment_orders po
            INNER JOIN payments p
                ON p.id = po.payment_id
               AND p.branch_id = po.branch_id
            WHERE po.order_id = ?
              AND po.branch_id = ?
              AND po.table_session_id = ?
            ORDER BY p.id DESC
            LIMIT 1
            FOR UPDATE
        ");

        $stmt->bind_param(
            "iii",
            $orderId,
            $branchId,
            $tableSessionId
        );

        $stmt->execute();

        $latestPayment = $stmt->get_result()->fetch_assoc();

        $stmt->close();

        if (!$latestPayment) {
            throw new Exception("Payment record not found for this order.");
        }

        if ($latestPayment["status"] !== "REJECTED") {
            throw new Exception(
                "Only rejected payments can be resubmitted."
            );
        }

        $allowedReasons = [
            "UNDERPAID",
            "WRONG_SCREENSHOT"
        ];

        if (
            !in_array(
                $latestPayment["rejection_reason"],
                $allowedReasons,
                true
            )
        ) {
            throw new Exception(
                "Only UNDERPAID or WRONG_SCREENSHOT payments can be resubmitted. Overpaid orders do not require another screenshot."
            );
        }

        // 7.9 LOAD ORIGINAL ORDER ITEMS

        $oldItems = [];

        $itemSelect = $conn->prepare("
            SELECT
                branch_menu_id,
                menu_name_snapshot,
                unit_price,
                quantity,
                subtotal
            FROM order_items
            WHERE order_id = ?
              AND branch_id = ?
            ORDER BY id ASC
            FOR UPDATE
        ");

        $itemSelect->bind_param("ii", $orderId, $branchId);
        $itemSelect->execute();

        $itemResult = $itemSelect->get_result();

        while ($item = $itemResult->fetch_assoc()) {
            $oldItems[] = $item;
        }

        $itemSelect->close();

        if (empty($oldItems)) {
            throw new Exception("Original order items were not found.");
        }

        // 7.10 GENERATE NEW DAILY ORDER NUMBER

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

        $numberStmt->bind_param("is", $branchId, $orderDate);
        $numberStmt->execute();

        $numberRow = $numberStmt->get_result()->fetch_assoc();

        $newOrderNumber = (string)$numberRow["next_number"];

        $numberStmt->close();

        // 7.11 INSERT NEW ORDER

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
            $newOrderNumber,
            $orderDate,
            $totalQuantity,
            $subtotal,
            $orderAmount
        );

        $orderStmt->execute();

        $newOrderId = $conn->insert_id;

        $orderStmt->close();

        if ($newOrderId <= 0) {
            throw new Exception("Failed to create the new order.");
        }

        // 7.12 COPY ORDER ITEMS TO NEW ORDER

        $itemInsert = $conn->prepare("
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

        foreach ($oldItems as $item) {

            $branchMenuId = (int)$item["branch_menu_id"];
            $menuName = $item["menu_name_snapshot"];
            $unitPrice = (float)$item["unit_price"];
            $quantity = (int)$item["quantity"];
            $itemSubtotal = (float)$item["subtotal"];

            $itemInsert->bind_param(
                "iiisdid",
                $newOrderId,
                $branchId,
                $branchMenuId,
                $menuName,
                $unitPrice,
                $quantity,
                $itemSubtotal
            );

            $itemInsert->execute();
        }

        $itemInsert->close();

        // 7.13 SAVE NEW SCREENSHOT

        if (!move_uploaded_file($file["tmp_name"], $absolutePath)) {
            throw new Exception("Failed to save payment screenshot.");
        }

        // 7.14 CREATE NEW PAYMENT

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
            $orderAmount
        );

        $paymentStmt->execute();

        $newPaymentId = $conn->insert_id;

        $paymentStmt->close();

        if ($newPaymentId <= 0) {
            throw new Exception("Failed to create the new payment.");
        }

        // 7.15 LINK NEW PAYMENT TO NEW ORDER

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
            $newPaymentId,
            $newOrderId,
            $orderAmount
        );

        $linkStmt->execute();
        $linkStmt->close();

        // 7.16 CANCEL OLD LEGACY WAITING QUEUE, IF ANY

        $oldQueueStmt = $conn->prepare("
            UPDATE order_queue
            SET queue_status = 'CANCELLED'
            WHERE branch_id = ?
              AND order_id = ?
              AND queue_status = 'WAITING'
        ");

        $oldQueueStmt->bind_param("ii", $branchId, $orderId);
        $oldQueueStmt->execute();
        $oldQueueStmt->close();

        // 7.17 MARK OLD ORDER AS CANCELLED

        $oldOrderStmt = $conn->prepare("
            UPDATE orders
            SET status = 'CANCELLED'
            WHERE id = ?
              AND branch_id = ?
              AND table_session_id = ?
              AND customer_session_id = ?
              AND status = 'AWAITING_PAYMENT'
        ");

        $oldOrderStmt->bind_param(
            "iiii",
            $orderId,
            $branchId,
            $tableSessionId,
            $customerSessionId
        );

        $oldOrderStmt->execute();

        if ($oldOrderStmt->affected_rows !== 1) {
            throw new Exception(
                "Could not update the original order. Please try again."
            );
        }

        $oldOrderStmt->close();

        // 7.18 COMMIT

        $conn->commit();
        $transactionStarted = false;

        $_SESSION["history_csrf"] = bin2hex(random_bytes(32));

        $_SESSION["history_success"] =
            "Your new order has been created successfully. Your new Order Number is "
            . $newOrderNumber
            . ". Queue Number will be assigned after Counter confirms your payment.";

        header("Location: order_history.php");
        exit;

    } catch (Throwable $e) {

        if ($transactionStarted) {
            $conn->rollback();
        }

        if ($absolutePath !== null && file_exists($absolutePath)) {
            unlink($absolutePath);
        }

        $error = $e->getMessage();
    }
}

// ============================================
// 8. LOAD CUSTOMER ORDERS + KITCHEN + WAITER STATUS
// ============================================

$stmt = $conn->prepare("
    SELECT
        o.id,
        o.order_number,
        o.queue_sequence,
        o.total_quantity,
        o.subtotal,
        o.total_amount,
        o.status AS order_status,
        o.created_at,

        kt.status AS kitchen_status,

        (
            SELECT wt.status
            FROM waiter_tasks wt
            WHERE wt.order_id = o.id
              AND wt.branch_id = o.branch_id
              AND wt.task_type = 'SERVE'
            ORDER BY wt.id DESC
            LIMIT 1
        ) AS waiter_task_status,

        GROUP_CONCAT(
            CONCAT(oi.menu_name_snapshot, ' x ', oi.quantity)
            ORDER BY oi.id ASC
            SEPARATOR ', '
        ) AS order_items

    FROM orders o

    LEFT JOIN order_items oi
        ON oi.order_id = o.id
       AND oi.branch_id = o.branch_id

    LEFT JOIN kitchen_tasks kt
        ON kt.order_id = o.id
       AND kt.branch_id = o.branch_id

    WHERE o.branch_id = ?
      AND o.table_session_id = ?
      AND o.customer_session_id = ?

    GROUP BY
        o.id,
        o.order_number,
        o.queue_sequence,
        o.total_quantity,
        o.subtotal,
        o.total_amount,
        o.status,
        o.created_at,
        kt.status

    ORDER BY o.id DESC
");

$stmt->bind_param(
    "iii",
    $branchId,
    $tableSessionId,
    $customerSessionId
);

$stmt->execute();

$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $row["payments"] = [];
    $orders[(int)$row["id"]] = $row;
}

$stmt->close();

// ============================================
// 9. LOAD PAYMENT HISTORY
// ============================================

if (!empty($orders)) {

    $paymentStmt = $conn->prepare("
        SELECT
            p.id,
            p.provider,
            p.amount,
            p.status,
            p.rejection_reason,
            p.rejection_message,
            p.rejected_at,
            p.verified_at,
            p.created_at,

            oc.id AS overpayment_id,
            oc.overpaid_amount,
            oc.status AS overpayment_status,
            oc.customer_message AS overpayment_message,
            oc.collected_at

        FROM payment_orders po

        INNER JOIN payments p
            ON p.id = po.payment_id
           AND p.branch_id = po.branch_id

        LEFT JOIN overpayment_collections oc
            ON oc.payment_id = p.id
           AND oc.order_id = po.order_id
           AND oc.branch_id = po.branch_id

        WHERE po.order_id = ?
          AND po.branch_id = ?
          AND po.table_session_id = ?

        ORDER BY p.id ASC
    ");

    foreach ($orders as $id => &$order) {

        $paymentStmt->bind_param(
            "iii",
            $id,
            $branchId,
            $tableSessionId
        );

        $paymentStmt->execute();

        $paymentResult = $paymentStmt->get_result();

        while ($payment = $paymentResult->fetch_assoc()) {
            $order["payments"][] = $payment;
        }
    }

    unset($order);

    $paymentStmt->close();
}

// ============================================
// 10. CLASSIFY ORDERS
// ============================================

foreach ($orders as $id => &$order) {

    $payments = $order["payments"] ?? [];
    $latestPayment = getLatestPayment($order);

    $latestPaymentIsRejected = (
        $latestPayment !== null &&
        ($latestPayment["status"] ?? "") === "REJECTED" &&
        in_array(
            ($latestPayment["rejection_reason"] ?? ""),
            ["UNDERPAID", "WRONG_SCREENSHOT"],
            true
        )
    );

    $hasRejectedPayment = (
        ($order["order_status"] ?? "") === "AWAITING_PAYMENT" &&
        $latestPaymentIsRejected
    );

    $hasOverpaidPayment = false;

    foreach ($payments as $payment) {
        if (isOverpaidPayment($payment)) {
            $hasOverpaidPayment = true;
            break;
        }
    }

    $order["is_rejected_order"] = $hasRejectedPayment;
    $order["is_overpaid_order"] = $hasOverpaidPayment;

    $order["can_resubmit"] = (
        ($order["order_status"] ?? "") === "AWAITING_PAYMENT" &&
        $latestPaymentIsRejected
    );

    $categories = ["my-orders"];

    $myOrdersCount++;

    if ($hasRejectedPayment) {
        $categories[] = "rejected-orders";
        $rejectedOrdersCount++;
    }

    if ($hasOverpaidPayment) {
        $categories[] = "overpaid-orders";
        $overpaidOrdersCount++;
    }

    $order["order_categories"] = $categories;
}

unset($order);

?>
<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>My Order History</title>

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
    max-width: 850px;
    margin: 20px auto;
}

.header,
.order-card {
    background: white;
    padding: 22px;
    border-radius: 12px;
    margin-bottom: 20px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.06);
}

h2 {
    margin-top: 0;
}

.back {
    display: inline-block;
    margin-bottom: 15px;
    color: #2563eb;
    text-decoration: none;
}

.order-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
    flex-wrap: wrap;
    border-bottom: 1px solid #eee;
    padding-bottom: 15px;
    margin-bottom: 15px;
}

.order-number {
    font-size: 17px;
    font-weight: bold;
    overflow-wrap: anywhere;
}

.info {
    line-height: 1.8;
    margin: 8px 0;
}

.status {
    display: inline-block;
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
    margin: 3px 3px 3px 0;
}

.waiting {
    background: #fef3c7;
    color: #92400e;
}

.paid {
    background: #dcfce7;
    color: #166534;
}

.preparing {
    background: #dbeafe;
    color: #1e40af;
}

.ready {
    background: #ede9fe;
    color: #5b21b6;
}

.completed {
    background: #e5e7eb;
    color: #374151;
}

.cancelled {
    background: #fee2e2;
    color: #991b1b;
}

/* KITCHEN AND WAITER STATUS MESSAGE */

.kitchen-message {
    padding: 13px 15px;
    margin: 15px 0;
    border-radius: 8px;
    font-size: 14px;
    font-weight: bold;
    line-height: 1.7;
}

.preparing-message {
    background: #dbeafe;
    color: #1e40af;
    border-left: 4px solid #2563eb;
}

.ready-message {
    background: #dcfce7;
    color: #166534;
    border-left: 4px solid #16a34a;
}

.served-message {
    background: #f0fdf4;
    color: #166534;
    border-left: 4px solid #15803d;
}

.total {
    text-align: right;
    font-size: 21px;
    font-weight: bold;
    color: #15803d;
    margin-top: 15px;
    padding-top: 15px;
    border-top: 1px solid #eee;
}

.empty,
.tab-empty {
    background: white;
    padding: 35px 20px;
    text-align: center;
    border-radius: 12px;
    color: #666;
    margin-bottom: 20px;
}

.menu-button,
.submit-button {
    display: inline-block;
    padding: 12px 20px;
    background: #2563eb;
    color: white;
    text-decoration: none;
    border: none;
    border-radius: 8px;
    cursor: pointer;
    font-size: 15px;
    font-weight: bold;
}

.submit-button {
    width: 100%;
    background: #15803d;
    margin-top: 12px;
}

.submit-button:hover {
    background: #166534;
}

.message {
    padding: 13px;
    margin-bottom: 15px;
    border-radius: 8px;
    line-height: 1.6;
}

.success-message {
    background: #dcfce7;
    color: #166534;
}

.error-message {
    background: #fee2e2;
    color: #991b1b;
}

.payment-history {
    border-top: 1px solid #eee;
    margin-top: 18px;
    padding-top: 15px;
}

.payment-attempt {
    border: 1px solid #eee;
    padding: 13px;
    margin: 10px 0;
    border-radius: 8px;
}

.rejection-box {
    background: #fff7ed;
    color: #9a3412;
    padding: 13px;
    border-radius: 8px;
    margin-top: 10px;
    line-height: 1.7;
    overflow-wrap: anywhere;
}

.overpayment-box {
    background: #ecfdf5;
    color: #065f46;
    border: 1px solid #86efac;
    padding: 15px;
    border-radius: 8px;
    margin-top: 10px;
    line-height: 1.8;
    overflow-wrap: anywhere;
}

.resubmit-box {
    margin-top: 18px;
    padding: 18px;
    border: 1px solid #f59e0b;
    background: #fffbeb;
    border-radius: 10px;
}

.resubmit-box h3 {
    margin-top: 0;
    color: #92400e;
}

.resubmit-box select,
.resubmit-box input[type="file"] {
    display: block;
    width: 100%;
    padding: 12px;
    margin: 10px 0 15px;
    border: 1px solid #ddd;
    border-radius: 8px;
    background: white;
}

.notice {
    padding: 12px;
    background: #fef3c7;
    color: #92400e;
    border-radius: 8px;
    line-height: 1.6;
    margin: 12px 0;
}

.order-tabs {
    display: flex;
    gap: 10px;
    margin-bottom: 20px;
    background: white;
    padding: 10px;
    border-radius: 12px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.06);
}

.order-tab {
    flex: 1;
    padding: 13px 10px;
    border: 1px solid #e5e7eb;
    background: #f9fafb;
    color: #374151;
    border-radius: 8px;
    font-size: 14px;
    font-weight: bold;
    cursor: pointer;
}

.order-tab.active {
    background: #2563eb;
    color: white;
    border-color: #2563eb;
}

.order-tab.rejected-tab.active {
    background: #dc2626;
    border-color: #dc2626;
}

.order-tab.overpaid-tab.active {
    background: #059669;
    border-color: #059669;
}

.tab-count {
    display: inline-block;
    min-width: 23px;
    padding: 3px 6px;
    margin-left: 5px;
    border-radius: 20px;
    background: rgba(0,0,0,0.10);
    font-size: 12px;
}

.order-tab.active .tab-count {
    background: rgba(255,255,255,0.22);
}

.tab-empty {
    display: none;
}

.tab-empty h3 {
    margin-top: 0;
}

.order-card[data-order-categories*="rejected-orders"] {
    border-left: 4px solid #dc2626;
}

.order-card[data-order-categories*="overpaid-orders"] {
    border-left: 4px solid #059669;
}

@media(max-width: 550px) {
    body {
        padding: 10px;
    }

    .order-card,
    .header {
        padding: 16px;
    }

    .order-number {
        font-size: 15px;
    }

    .order-tabs {
        gap: 6px;
        padding: 7px;
    }

    .order-tab {
        padding: 11px 5px;
        font-size: 12px;
    }
}
</style>

</head>
<body>

<div class="container">

    <div class="header">

        <a href="menu.php" class="back">
            ← Back to Menu
        </a>

        <h2>My Order History</h2>

        <p>
            Table Number:
            <strong><?= h($tableNumber) ?></strong>
        </p>

        <p>
            Customer Number:
            <strong><?= h($_SESSION["customer_number"] ?? "-") ?></strong>
        </p>

        <p>
            Total Orders:
            <strong><?= count($orders) ?></strong>
        </p>

    </div>

    <?php if ($successMessage !== ""): ?>

        <div class="message success-message">
            <?= h($successMessage) ?>
        </div>

    <?php endif; ?>

    <?php if ($error !== ""): ?>

        <div class="message error-message">
            <?= h($error) ?>
        </div>

    <?php endif; ?>

    <?php if (!empty($orders)): ?>

        <div class="order-tabs">

            <button
                type="button"
                class="order-tab active"
                id="myOrdersTab"
                onclick="showOrderTab('my-orders')"
            >
                My Orders
                <span class="tab-count"><?= $myOrdersCount ?></span>
            </button>

            <button
                type="button"
                class="order-tab rejected-tab"
                id="rejectedOrdersTab"
                onclick="showOrderTab('rejected-orders')"
            >
                Rejected Orders
                <span class="tab-count"><?= $rejectedOrdersCount ?></span>
            </button>

            <button
                type="button"
                class="order-tab overpaid-tab"
                id="overpaidOrdersTab"
                onclick="showOrderTab('overpaid-orders')"
            >
                Overpaid Orders
                <span class="tab-count"><?= $overpaidOrdersCount ?></span>
            </button>

        </div>

        <div class="tab-empty" id="myOrdersEmpty">
            <h3>No Orders Found</h3>
            <p>You do not have any orders in this section.</p>
            <a href="menu.php" class="menu-button">Go to Menu</a>
        </div>

        <div class="tab-empty" id="rejectedOrdersEmpty">
            <h3>No Rejected Orders</h3>
            <p>You do not have any rejected payments.</p>
        </div>

        <div class="tab-empty" id="overpaidOrdersEmpty">
            <h3>No Overpaid Orders</h3>
            <p>You do not have any orders with overpayment.</p>
        </div>

        <?php foreach ($orders as $order): ?>

            <?php

            $payments = $order["payments"];
            $isRejectedOrder = $order["is_rejected_order"];
            $isOverpaidOrder = $order["is_overpaid_order"];
            $canResubmit = !empty($order["can_resubmit"]);

            $orderCategories = $order["order_categories"] ?? ["my-orders"];

            // An unpaid order must not display an old queue number.
            $displayQueueNumber = (
                $order["order_status"] !== "AWAITING_PAYMENT" &&
                $order["queue_sequence"] !== null
            ) ? $order["queue_sequence"] : null;

            // =====================================
            // CUSTOMER DISPLAY STATUS
            // =====================================

            $kitchenStatus = $order["kitchen_status"] ?? "";
            $waiterTaskStatus = $order["waiter_task_status"] ?? "";

            // Waiter completed SERVE task.
            // Customer should see SERVED instead of READY.

            if ($waiterTaskStatus === "COMPLETED") {

                $displayOrderStatus = "SERVED";

            } elseif (in_array($kitchenStatus, ["PREPARING", "READY"], true)) {

                $displayOrderStatus = $kitchenStatus;

            } else {

                $displayOrderStatus = $order["order_status"];

            }

            ?>

            <div
                class="order-card"
                data-order-categories="<?= h(implode(",", $orderCategories)) ?>"
            >

                <div class="order-header">

                    <div>

                        <div class="order-number">
                            Order Number: <?= h($order["order_number"]) ?>
                        </div>

                        <p class="info">
                            Order ID:
                            <strong><?= h($order["id"]) ?></strong>
                        </p>

                        <p class="info">
                            Queue Number:
                            <strong>
                                <?= $displayQueueNumber !== null
                                    ? h($displayQueueNumber)
                                    : "Not assigned yet" ?>
                            </strong>
                        </p>

                    </div>

                    <div>

                        <span class="status <?= h(orderStatusClass($displayOrderStatus)) ?>">
                            <?= h(orderStatusLabel($displayOrderStatus)) ?>
                        </span>

                        <?php if ($isRejectedOrder): ?>
                            <span class="status cancelled">
                                Payment Rejected
                            </span>
                        <?php endif; ?>

                        <?php if ($isOverpaidOrder): ?>
                            <span class="status paid">
                                Overpayment Confirmed
                            </span>
                        <?php endif; ?>

                    </div>

                </div>

                <!-- KITCHEN AND WAITER STATUS MESSAGE -->

                <?php if ($displayOrderStatus === "SERVED"): ?>

                    <div class="kitchen-message served-message">
                        ✓ အစားအသောက်များကို သင့်စားပွဲသို့ ပို့ဆောင်ပြီးပါပြီ။ ကျေးဇူးတင်ပါတယ်။
                    </div>

                <?php elseif ($displayOrderStatus === "PREPARING"): ?>

                    <div class="kitchen-message preparing-message">
                        🍳 ဟင်းပွဲများ ပြင်ဆင်နေပါပြီ။ ခေတ္တစောင့်ဆိုင်းပေးပါ။
                    </div>

                <?php elseif ($displayOrderStatus === "READY"): ?>

                    <div class="kitchen-message ready-message">
                        ✓ ဟင်းပွဲများ အဆင်သင့်ဖြစ်ပါပြီ။
                    </div>

                <?php endif; ?>

                <p class="info">
                    <strong>Ordered Items:</strong><br>
                    <?= h($order["order_items"] ?? "No items") ?>
                </p>

                <p class="info">
                    <strong>Total Quantity:</strong>
                    <?= h($order["total_quantity"]) ?>
                </p>

                <p class="info">
                    <strong>Order Date:</strong><br>
                    <?= formatOrderDate($order["created_at"]) ?>
                </p>

                <div class="total">
                    Total:
                    <?= number_format((float)$order["total_amount"]) ?>
                    MMK
                </div>

                <div class="payment-history">

                    <h3>Payment History</h3>

                    <?php if (!empty($payments)): ?>

                        <?php foreach ($payments as $payment): ?>

                            <?php

                            $isOverpaidPayment = isOverpaidPayment($payment);

                            $isRejectedPayment = (
                                ($payment["status"] ?? "") === "REJECTED" &&
                                in_array(
                                    ($payment["rejection_reason"] ?? ""),
                                    ["UNDERPAID", "WRONG_SCREENSHOT"],
                                    true
                                )
                            );

                            $paymentCategories = ["my-orders"];

                            if ($isRejectedPayment) {
                                $paymentCategories[] = "rejected-orders";
                            }

                            if ($isOverpaidPayment) {
                                $paymentCategories[] = "overpaid-orders";
                            }

                            ?>

                            <div
                                class="payment-attempt"
                                data-payment-categories="<?= h(implode(",", $paymentCategories)) ?>"
                            >

                                <p class="info">
                                    <strong>Payment ID:</strong>
                                    <?= h($payment["id"]) ?>
                                </p>

                                <p class="info">
                                    <strong>Payment Method:</strong>
                                    <?= h($payment["provider"]) ?>
                                </p>

                                <p class="info">
                                    <strong>Payment Amount:</strong>
                                    <?= number_format((float)$payment["amount"]) ?>
                                    MMK
                                </p>

                                <p class="info">
                                    <strong>Payment Status:</strong><br>

                                    <span class="status <?= h(paymentStatusClass($payment["status"])) ?>">
                                        <?= h(paymentStatusLabel($payment["status"])) ?>
                                    </span>

                                    <?php if ($isOverpaidPayment): ?>
                                        <span class="status paid">
                                            Overpayment Confirmed
                                        </span>
                                    <?php endif; ?>
                                </p>

                                <p class="info">
                                    <strong>Submitted Date:</strong><br>
                                    <?= formatOrderDate($payment["created_at"]) ?>
                                </p>

                                <?php if ($isRejectedPayment): ?>

                                    <div class="rejection-box">

                                        <strong>Payment Rejection Reason:</strong><br>

                                        <?php
                                        $rejectionReasonLabels = [
                                            "UNDERPAID" => "ငွေလွှဲပမာဏ မလုံလောက်ခြင်း",
                                            "WRONG_SCREENSHOT" => "မှားယွင်းသော ငွေလွှဲ Screenshot"
                                        ];
                                        ?>

                                        <?= h(
                                            $rejectionReasonLabels[$payment["rejection_reason"]]
                                            ?? $payment["rejection_reason"]
                                            ?? "-"
                                        ) ?>

                                        <br><br>

                                        <strong>Message from Counter:</strong><br>

                                        <?php
                                        $customerRejectionMessages = [
                                            "UNDERPAID" =>
                                                "ငွေလွှဲထားသော ပမာဏသည် Order ကျသင့်ငွေထက် နည်းနေပါသည်။ လိုအပ်နေသော ကျန်ငွေကို ထပ်မံလွှဲပေးပြီး ငွေလွှဲပြီးကြောင်း Screenshot အသစ်ကို ပြန်လည်တင်ပေးပါ။",

                                            "WRONG_SCREENSHOT" =>
                                                "တင်ထားသော Screenshot သည် မှန်ကန်သော ငွေလွှဲအထောက်အထား မဟုတ်ပါ။ မှန်ကန်သော KPay / WavePay ငွေလွှဲ Screenshot အသစ်ကို ပြန်လည်တင်ပေးပါ။"
                                        ];

                                        $reason = $payment["rejection_reason"] ?? "";

                                        echo h(
                                            $customerRejectionMessages[$reason]
                                            ?? $payment["rejection_message"]
                                            ?? "ငွေပေးချေမှု အထောက်အထားကို စစ်ဆေးရန် Counter သို့ ဆက်သွယ်ပေးပါ။"
                                        );
                                        ?>

                                        <?php if (!empty($payment["rejected_at"])): ?>
                                            <br><br>
                                            <strong>Rejected Date:</strong><br>
                                            <?= formatOrderDate($payment["rejected_at"]) ?>
                                        <?php endif; ?>

                                    </div>

                                <?php endif; ?>

                                <?php if ($isOverpaidPayment): ?>

                                    <div class="overpayment-box">

                                        <strong>Payment Information:</strong><br>
                                        Payment Verified - Overpayment

                                        <br><br>

                                        <strong>Overpaid Amount:</strong><br>

                                        <?= number_format(
                                            (float)$payment["overpaid_amount"]
                                        ) ?>
                                        MMK

                                        <br><br>

                                        <strong>Collection Status:</strong><br>

                                        <?php if ($payment["overpayment_status"] === "COLLECTED"): ?>

                                            <span class="status paid">Collected</span>

                                            <?php if (!empty($payment["collected_at"])): ?>
                                                <br>
                                                <strong>Collected Date:</strong><br>
                                                <?= formatOrderDate($payment["collected_at"]) ?>
                                            <?php endif; ?>

                                        <?php else: ?>

                                            <span class="status waiting">
                                                Waiting for Collection
                                            </span>

                                        <?php endif; ?>

                                        <br><br>

                                        <strong>Message from Counter:</strong><br>

                                        <?= h(
                                            $payment["overpayment_message"]
                                            ?: (
                                                $payment["rejection_message"]
                                                ?: "ပိုနေသောငွေကို Counter တွင် Order ID ပြသပြီး လာရောက်ထုတ်ယူနိုင်ပါသည်။"
                                            )
                                        ) ?>

                                        <br><br>

                                        <strong>Order ID:</strong><br>
                                        <?= h($order["id"]) ?>

                                        <br><br>

                                        <strong>Order Number:</strong><br>
                                        <?= h($order["order_number"]) ?>

                                        <br><br>

                                        ပိုနေသောငွေကို Counter တွင် Order ID ပြသပြီး
                                        လာရောက်ထုတ်ယူနိုင်ပါသည်။

                                        <br>

                                        Screenshot အသစ် ထပ်မံတင်ရန် မလိုအပ်ပါ။

                                    </div>

                                <?php endif; ?>

                            </div>

                        <?php endforeach; ?>

                    <?php else: ?>

                        <p>No payment records found.</p>

                    <?php endif; ?>

                </div>

                <?php if ($canResubmit): ?>

                    <div class="resubmit-box">

                        <h3>Submit New Payment Screenshot</h3>

                        <p>
                            Your previous payment screenshot was rejected.
                            Please follow the counter's message and submit
                            a new screenshot.
                        </p>

                        <?php if (!empty($paymentAccounts)): ?>

                            <form
                                method="POST"
                                enctype="multipart/form-data"
                                onsubmit="return confirm('A completely NEW order will be created. A new Queue Number will be assigned only after Counter confirms your payment. Continue?');"
                            >

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= h($_SESSION["history_csrf"]) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="order_id"
                                    value="<?= h($order["id"]) ?>"
                                >

                                <label>
                                    <strong>Select Payment Method</strong>
                                </label>

                                <select name="payment_method" required>

                                    <option value="">
                                        -- Select Payment Method --
                                    </option>

                                    <?php foreach ($paymentAccounts as $provider => $account): ?>

                                        <option value="<?= h($provider) ?>">
                                            <?= $provider === "KBZPAY" ? "KPay" : "WavePay" ?>
                                        </option>

                                    <?php endforeach; ?>

                                </select>

                                <label>
                                    <strong>New Payment Screenshot</strong>
                                </label>

                                <input
                                    type="file"
                                    name="payment_screenshot"
                                    accept=".jpg,.jpeg,.png,image/jpeg,image/png"
                                    required
                                >

                                <div class="notice">

                                    A completely NEW order will be created.
                                    <br>
                                    You will receive a NEW Order Number.
                                    <br>
                                    Queue Number will be assigned after Counter confirms your payment.
                                    <br>
                                    Your previous rejected order will remain
                                    in your order history.
                                    <br><br>
                                    Maximum file size: 5 MB.
                                    <br>
                                    Allowed formats: JPG, JPEG, PNG.

                                </div>

                                <button
                                    type="submit"
                                    class="submit-button"
                                >
                                    Submit New Order
                                </button>

                            </form>

                        <?php else: ?>

                            <div class="message error-message">
                                No active payment methods are available.
                                Please contact the counter.
                            </div>

                        <?php endif; ?>

                    </div>

                <?php endif; ?>

            </div>

        <?php endforeach; ?>

    <?php else: ?>

        <div class="empty">

            <h3>No Orders Yet</h3>

            <p>
                You have not placed any orders in this table session.
            </p>

            <a href="menu.php" class="menu-button">
                Go to Menu
            </a>

        </div>

    <?php endif; ?>

</div>

<script>

function showOrderTab(category) {

    const orderCards = document.querySelectorAll(".order-card");

    const tabs = {
        "my-orders": document.getElementById("myOrdersTab"),
        "rejected-orders": document.getElementById("rejectedOrdersTab"),
        "overpaid-orders": document.getElementById("overpaidOrdersTab")
    };

    const emptyMessages = {
        "my-orders": document.getElementById("myOrdersEmpty"),
        "rejected-orders": document.getElementById("rejectedOrdersEmpty"),
        "overpaid-orders": document.getElementById("overpaidOrdersEmpty")
    };

    let visibleCount = 0;

    orderCards.forEach(function(card) {

        const cardCategories = (
            card.dataset.orderCategories || "my-orders"
        ).split(",");

        const isVisible = cardCategories.includes(category);

        card.style.display = isVisible ? "block" : "none";

        if (isVisible) {

            visibleCount++;

            const paymentAttempts = card.querySelectorAll(".payment-attempt");

            paymentAttempts.forEach(function(payment) {

                const paymentCategories = (
                    payment.dataset.paymentCategories || "my-orders"
                ).split(",");

                payment.style.display = paymentCategories.includes(category)
                    ? "block"
                    : "none";

            });

            const resubmitBox = card.querySelector(".resubmit-box");

            if (resubmitBox) {
                resubmitBox.style.display = (
                    cardCategories.includes("rejected-orders")
                ) ? "block" : "none";
            }

        }

    });

    Object.keys(tabs).forEach(function(tabCategory) {

        tabs[tabCategory].classList.toggle(
            "active",
            tabCategory === category
        );

    });

    Object.keys(emptyMessages).forEach(function(emptyCategory) {

        emptyMessages[emptyCategory].style.display = (
            emptyCategory === category && visibleCount === 0
        ) ? "block" : "none";

    });

}

document.addEventListener("DOMContentLoaded", function() {
    showOrderTab("my-orders");
});

</script>

</body>
</html>