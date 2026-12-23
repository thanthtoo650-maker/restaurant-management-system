
<?php
session_start();

require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

// =====================================
// 1. LOGIN AND ROLE CHECK
// =====================================

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (($_SESSION["role"] ?? "") !== "COUNTER") {
    http_response_code(403);
    exit("Access Denied. Counter Staff Only.");
}

$branchId = 1;

// =====================================
// 2. CSRF TOKEN
// =====================================

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["csrf_token"];

// =====================================
// 3. FLASH MESSAGES
// =====================================

$successMessage = $_SESSION["payment_success"] ?? "";
$errorMessage = $_SESSION["payment_error"] ?? "";

unset(
    $_SESSION["payment_success"],
    $_SESSION["payment_error"]
);

// =====================================
// 4. GET PAYMENT HISTORY
// =====================================

$sql = "
    SELECT
        o.id AS order_id,
        o.order_number,
        o.order_date,
        o.queue_sequence,
        o.total_quantity,
        o.total_amount,
        o.created_at AS order_created_at,

        p.id AS payment_id,
        p.provider,
        p.amount AS payment_amount,
        p.status AS payment_status,
        p.screenshot_path,
        p.created_at AS payment_created_at,

        p.rejection_reason,
        p.rejection_message,
        p.rejected_at,

        rt.table_number

    FROM orders o

    INNER JOIN payment_orders po
        ON po.order_id = o.id
       AND po.branch_id = o.branch_id

    INNER JOIN payments p
        ON p.id = po.payment_id
       AND p.branch_id = o.branch_id

    INNER JOIN table_sessions ts
        ON ts.id = o.table_session_id
       AND ts.branch_id = o.branch_id

    INNER JOIN restaurant_tables rt
        ON rt.id = ts.table_id
       AND rt.branch_id = o.branch_id

    WHERE o.branch_id = ?
      AND o.status = 'AWAITING_PAYMENT'

    ORDER BY
        o.queue_sequence ASC,
        o.id ASC,
        p.id ASC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database query failed: " . $conn->error);
}

$stmt->bind_param("i", $branchId);
$stmt->execute();

$result = $stmt->get_result();

$orders = [];

while ($row = $result->fetch_assoc()) {

    $orderId = (int)$row["order_id"];

    if (!isset($orders[$orderId])) {

        $orders[$orderId] = [
            "order_id" => $row["order_id"],
            "order_number" => $row["order_number"],
            "order_date" => $row["order_date"],
            "queue_sequence" => $row["queue_sequence"],
            "total_quantity" => $row["total_quantity"],
            "total_amount" => $row["total_amount"],
            "order_created_at" => $row["order_created_at"],
            "table_number" => $row["table_number"],
            "payments" => []
        ];
    }

    $orders[$orderId]["payments"][] = $row;
}

$stmt->close();

// =====================================
// 4.1 GET ORDER ITEMS
// =====================================

$orderItems = [];

if (!empty($orders)) {

    $orderIds = array_keys($orders);

    $placeholders = implode(
        ",",
        array_fill(0, count($orderIds), "?")
    );

    $itemSql = "
        SELECT
            order_id,
            menu_name_snapshot,
            unit_price,
            quantity,
            subtotal,
            special_note
        FROM order_items
        WHERE branch_id = ?
          AND order_id IN ($placeholders)
        ORDER BY id ASC
    ";

    $itemStmt = $conn->prepare($itemSql);

    if (!$itemStmt) {
        die("Order items query failed: " . $conn->error);
    }

    $types = "i" . str_repeat("i", count($orderIds));

    $params = array_merge([$branchId], $orderIds);

    $bindParams = [$types];

    foreach ($params as $key => $value) {
        $bindParams[] = &$params[$key];
    }

    call_user_func_array(
        [$itemStmt, "bind_param"],
        $bindParams
    );

    $itemStmt->execute();

    $itemResult = $itemStmt->get_result();

    while ($item = $itemResult->fetch_assoc()) {

        $orderId = (int)$item["order_id"];

        $orderItems[$orderId][] = $item;
    }

    $itemStmt->close();
}

// =====================================
// 5. SHOW ONLY LATEST PENDING ATTEMPT
// =====================================

$pendingOrders = [];

foreach ($orders as $orderId => $order) {

    if (empty($order["payments"])) {
        continue;
    }

    $latestIndex = count($order["payments"]) - 1;
    $latestPayment = $order["payments"][$latestIndex];

    if ($latestPayment["payment_status"] === "PENDING") {
        $pendingOrders[$orderId] = $order;
    }
}

$totalPendingOrders = count($pendingOrders);
$totalPendingAttempts = $totalPendingOrders;

// =====================================
// 6. HELPER FUNCTIONS
// =====================================

function e($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        "UTF-8"
    );
}

function formatDateTime($value) {

    if (empty($value)) {
        return "-";
    }

    $timestamp = strtotime($value);

    if (!$timestamp) {
        return "-";
    }

    return date("d M Y, h:i:s A", $timestamp);
}

function formatMoney($value) {
    return number_format((float)$value, 2);
}

function statusLabel($status) {

    switch ($status) {

        case "PENDING":
            return "PENDING VERIFICATION";

        case "REJECTED":
            return "REJECTED";

        case "PAID":
            return "PAID";

        case "FAILED":
            return "FAILED";

        default:
            return $status;
    }
}

function rejectionReasonLabel($reason) {

    switch ($reason) {

        case "UNDERPAID":
            return "Underpaid - ငွေလွှဲပမာဏ မလုံလောက်ခြင်း";

        case "OVERPAID":
            return "Overpaid - ငွေပိုလွှဲထားခြင်း";

        case "WRONG_SCREENSHOT":
            return "Wrong Screenshot - Screenshot မှားယွင်းခြင်း";

        default:
            return $reason ?: "-";
    }
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Pending Payments | Restaurant Management</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: "Segoe UI", Arial, sans-serif;
    background: #f1f5f9;
    color: #1e293b;
    line-height: 1.5;
}

a {
    text-decoration: none;
}

.header {
    background: linear-gradient(135deg, #172554, #1e40af);
    color: white;
    padding: 17px 25px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    box-shadow: 0 4px 15px rgba(15,23,42,0.15);
}

.header h2 {
    margin: 0;
    font-size: 21px;
}

.header p {
    margin: 3px 0 0;
    color: #dbeafe;
    font-size: 12px;
}

.header a {
    color: #1e40af;
    background: white;
    padding: 8px 15px;
    border-radius: 7px;
    font-weight: 600;
    font-size: 12px;
}

.container {
    max-width: 1800px;
    width: 100%;
    margin: 20px auto;
    padding: 0 20px;
}

.back {
    display: inline-block;
    margin-bottom: 15px;
    color: #2563eb;
    font-weight: 600;
    font-size: 13px;
}

.alert {
    padding: 11px 15px;
    border-radius: 8px;
    margin-bottom: 15px;
    font-size: 13px;
    font-weight: 500;
}

.success {
    background: #dcfce7;
    color: #166534;
    border-left: 4px solid #16a34a;
}

.error {
    background: #fee2e2;
    color: #991b1b;
    border-left: 4px solid #dc2626;
}

.summary {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 20px;
}

.summary-card {
    background: white;
    padding: 13px 17px;
    border-radius: 10px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 2px 8px rgba(15,23,42,0.04);
}

.summary-card small {
    color: #64748b;
    font-size: 11px;
    font-weight: 600;
}

.summary-card strong {
    display: block;
    margin-top: 3px;
    font-size: 23px;
    color: #1e40af;
}

.summary-card p {
    margin: 2px 0 0;
    color: #94a3b8;
    font-size: 10px;
}

.orders-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 15px;
    align-items: start;
}

.order-card {
    background: white;
    padding: 13px;
    min-width: 0;
    width: 100%;
    height: 430px;
    min-height: 430px;
    overflow: hidden;
    display: flex;
    flex-direction: column;
    border-radius: 12px;
    border: 1px solid #e2e8f0;
    box-shadow: 0 3px 12px rgba(15,23,42,0.05);
    transition: box-shadow 0.2s ease;
}

.order-card:hover {
    box-shadow: 0 5px 15px rgba(15,23,42,0.09);
}

.order-card:has(.payment-dropdown[open]) {
    height: auto;
    min-height: 430px;
    overflow: visible;
}

.order-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 7px;
    padding-bottom: 9px;
    margin-bottom: 10px;
    border-bottom: 1px solid #e2e8f0;
}

.order-title {
    min-width: 0;
    flex: 1;
}

.order-title small {
    color: #64748b;
    font-size: 9px;
    font-weight: 700;
}

.order-title h3 {
    margin: 2px 0 0;
    color: #172554;
    font-size: 14px;
    overflow-wrap: anywhere;
}

.order-pending {
    background: #fef3c7;
    color: #92400e;
    padding: 5px 7px;
    border-radius: 20px;
    font-size: 8px;
    font-weight: 700;
    text-align: center;
}

.order-details {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 6px;
}

.detail {
    background: #f8fafc;
    padding: 7px 8px;
    border-radius: 7px;
    border: 1px solid #e2e8f0;
    min-width: 0;
}

.detail small {
    display: block;
    color: #64748b;
    margin-bottom: 2px;
    font-size: 9px;
}

.detail strong {
    font-size: 11px;
    color: #1e293b;
    overflow-wrap: anywhere;
}

.amount {
    color: #15803d !important;
}

.order-items-section {
    margin-top: 10px;
    padding: 9px;
    background: #f8fafc;
    border: 1px solid #e2e8f0;
    border-radius: 8px;
    min-height: 0;
}

.order-items-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 6px;
    margin-bottom: 7px;
    padding-bottom: 6px;
    border-bottom: 1px solid #e2e8f0;
}

.order-items-heading h4 {
    margin: 0;
    color: #172554;
    font-size: 11px;
}

.item-count {
    background: #dbeafe;
    color: #1d4ed8;
    padding: 3px 6px;
    border-radius: 15px;
    font-size: 9px;
    font-weight: 700;
    white-space: nowrap;
}

.order-items-list {
    max-height: 105px;
    overflow-y: auto;
    padding-right: 3px;
}

.order-items-list::-webkit-scrollbar {
    width: 4px;
}

.order-items-list::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 5px;
}

.order-item {
    display: grid;
    grid-template-columns: minmax(0, 1fr) auto;
    gap: 7px;
    padding: 6px 0;
    border-bottom: 1px solid #e2e8f0;
}

.order-item:last-child {
    border-bottom: none;
}

.item-name {
    color: #1e293b;
    font-size: 11px;
    font-weight: 700;
    overflow-wrap: anywhere;
}

.item-info {
    color: #64748b;
    font-size: 9px;
    margin-top: 2px;
}

.item-note {
    color: #b45309;
    font-size: 9px;
    margin-top: 3px;
    overflow-wrap: anywhere;
}

.item-subtotal {
    color: #15803d;
    font-size: 10px;
    font-weight: 700;
    white-space: nowrap;
    text-align: right;
}

.items-total {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    margin-top: 7px;
    padding-top: 7px;
    border-top: 2px solid #cbd5e1;
}

.items-total span {
    color: #475569;
    font-size: 10px;
    font-weight: 700;
}

.items-total strong {
    color: #15803d;
    font-size: 12px;
    text-align: right;
}

.items-empty {
    color: #dc2626;
    font-size: 10px;
    padding: 7px 0;
}

.payment-dropdown {
    margin-top: auto;
    padding-top: 10px;
    width: 100%;
    flex-shrink: 0;
}

.payment-dropdown summary {
    list-style: none;
    cursor: pointer;
    background: #eff6ff;
    color: #1d4ed8;
    padding: 9px 10px;
    border-radius: 7px;
    font-size: 10px;
    font-weight: 700;
    text-align: center;
    user-select: none;
}

.payment-dropdown summary::-webkit-details-marker {
    display: none;
}

.payment-dropdown summary::after {
    content: " ▼";
    font-size: 9px;
}

.payment-dropdown[open] summary::after {
    content: " ▲";
}

.payment-dropdown[open] summary {
    margin-bottom: 12px;
}

.payment-dropdown-content {
    display: block;
    width: 100%;
    padding-bottom: 5px;
}

.history-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 7px;
    margin: 10px 0;
    padding-bottom: 8px;
    border-bottom: 2px solid #e2e8f0;
}

.history-heading h3 {
    margin: 0;
    color: #172554;
    font-size: 14px;
}

.history-count {
    background: #eff6ff;
    color: #1d4ed8;
    padding: 4px 7px;
    border-radius: 15px;
    font-size: 9px;
    font-weight: 700;
}

.payment-attempt {
    background: #ffffff;
    border: 1px solid #e2e8f0;
    border-radius: 9px;
    padding: 11px;
    margin-bottom: 10px;
    min-width: 0;
}

.payment-attempt.latest {
    background: #fffcf2;
    border: 2px solid #f5c451;
}

.attempt-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: 7px;
    margin-bottom: 10px;
}

.attempt-title {
    min-width: 0;
    flex: 1;
}

.attempt-title h4 {
    margin: 0;
    color: #1e293b;
    font-size: 12px;
    overflow-wrap: anywhere;
}

.attempt-number {
    color: #64748b;
    font-size: 10px;
    margin-top: 3px;
}

.latest-label {
    display: inline-block;
    color: #92400e;
    background: #fef3c7;
    padding: 3px 6px;
    border-radius: 5px;
    font-size: 8px;
    font-weight: 700;
    margin-top: 5px;
}

.status {
    display: inline-block;
    padding: 5px 7px;
    border-radius: 20px;
    font-size: 8px;
    font-weight: 700;
    white-space: normal;
}

.status-pending {
    background: #fef3c7;
    color: #92400e;
}

.status-rejected {
    background: #fee2e2;
    color: #b91c1c;
}

.status-paid {
    background: #dcfce7;
    color: #166534;
}

.payment-details {
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 7px;
    margin-bottom: 10px;
}

.payment-detail {
    background: #f8fafc;
    padding: 8px;
    border-radius: 7px;
    border: 1px solid #e2e8f0;
    min-width: 0;
}

.payment-detail small {
    display: block;
    color: #64748b;
    margin-bottom: 3px;
    font-size: 9px;
}

.payment-detail strong {
    color: #1e293b;
    font-size: 10px;
    overflow-wrap: anywhere;
}

.screenshot {
    margin-top: 10px;
    padding-top: 10px;
    border-top: 1px solid #e2e8f0;
}

.screenshot-title {
    color: #334155;
    font-size: 10px;
    font-weight: 700;
}

.screenshot a {
    display: block;
    margin-top: 7px;
    padding: 8px 10px;
    background: #2563eb;
    color: white;
    text-align: center;
    border-radius: 7px;
    font-weight: 600;
    font-size: 10px;
}

.rejection-info {
    margin-top: 10px;
    padding: 10px;
    background: #fff7ed;
    border: 1px solid #fed7aa;
    border-left: 4px solid #ea580c;
    border-radius: 8px;
    color: #9a3412;
    line-height: 1.6;
    font-size: 10px;
}

.rejection-info h5 {
    margin: 0 0 6px;
    font-size: 11px;
}

.rejection-info p {
    margin: 6px 0 0;
    overflow-wrap: anywhere;
}

.reject-box {
    margin-top: 10px;
    padding: 11px;
    background: #fffafa;
    border: 1px solid #fecaca;
    border-radius: 8px;
}

.reject-box h4 {
    margin: 0 0 9px;
    color: #b91c1c;
    font-size: 12px;
}

.reject-box label {
    display: block;
    margin-bottom: 6px;
    color: #334155;
    font-weight: 600;
    font-size: 10px;
}

.reject-box select,
.reject-box input {
    width: 100%;
    padding: 9px;
    border: 1px solid #cbd5e1;
    border-radius: 7px;
    font-size: 11px;
    background: white;
    color: #1e293b;
    outline: none;
}

.reject-box select:focus,
.reject-box input:focus {
    border-color: #2563eb;
    box-shadow: 0 0 0 3px rgba(37,99,235,0.12);
}

.overpaid-field {
    display: none;
    margin-top: 10px;
    padding: 10px;
    background: #fff7ed;
    border: 1px solid #fed7aa;
    border-radius: 8px;
}

.overpaid-field.visible {
    display: block;
}

.overpaid-field label {
    color: #9a3412;
}

.overpaid-field input {
    border-color: #fdba74;
}

.overpaid-help {
    display: block;
    margin-top: 6px;
    color: #9a3412;
    font-size: 9px;
    line-height: 1.5;
}

.reason-message {
    margin-top: 9px;
    padding: 9px;
    background: white;
    border: 1px solid #e2e8f0;
    border-radius: 7px;
    line-height: 1.6;
    color: #475569;
    min-height: 40px;
    font-size: 10px;
}

.payment-action-buttons {
    display: flex;
    flex-direction: column;
    gap: 8px;
    margin-top: 9px;
}

.confirm-button,
.reject-button {
    width: 100%;
    padding: 10px;
    color: white;
    border: none;
    border-radius: 7px;
    font-size: 11px;
    font-weight: 700;
    cursor: pointer;
}

.confirm-button {
    background: #16a34a;
}

.confirm-button:hover {
    background: #15803d;
}

.reject-button {
    background: #dc2626;
    margin-top: 9px;
}

.reject-button.overpaid-button {
    background: #ea580c;
}

.reject-button:hover {
    filter: brightness(0.9);
}

.payment-action-buttons .reject-button {
    margin-top: 0;
}

.empty {
    background: white;
    text-align: center;
    padding: 45px 20px;
    border-radius: 12px;
    border: 1px solid #e2e8f0;
    color: #64748b;
}

.empty h3 {
    color: #1e293b;
    margin-bottom: 7px;
    font-size: 17px;
}

.empty p {
    font-size: 12px;
}

.empty-icon {
    font-size: 35px;
    margin-bottom: 8px;
}

@media (max-width: 1100px) {
    .orders-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 13px;
    }
}

@media (max-width: 700px) {
    .orders-grid {
        grid-template-columns: 1fr;
        gap: 13px;
    }

    .container {
        margin: 17px auto;
        padding: 0 12px;
    }

    .order-card {
        height: 430px;
        min-height: 430px;
    }
}

@media (max-width: 480px) {
    .header {
        padding: 15px;
    }

    .header h2 {
        font-size: 18px;
    }

    .summary {
        grid-template-columns: 1fr;
        gap: 9px;
    }

    .order-card {
        padding: 12px;
    }

    .payment-attempt {
        padding: 10px;
    }

    .reject-box {
        padding: 10px;
    }
}

</style>

</head>

<body>

<header class="header">

    <div>
        <h2>Payment Verification</h2>
        <p>Restaurant Counter Management System</p>
    </div>

    <a href="dashboard.php">← Dashboard</a>

</header>

<main class="container">

    <a href="dashboard.php" class="back">
        ← Back to Dashboard
    </a>

    <?php if ($successMessage !== ""): ?>
        <div class="alert success">
            ✓ <?= e($successMessage) ?>
        </div>
    <?php endif; ?>

    <?php if ($errorMessage !== ""): ?>
        <div class="alert error">
            ⚠ <?= e($errorMessage) ?>
        </div>
    <?php endif; ?>

    <section class="summary">

        <div class="summary-card">
            <small>Pending Orders</small>
            <strong><?= $totalPendingOrders ?></strong>
            <p>Orders waiting for payment verification</p>
        </div>

        <div class="summary-card">
            <small>Orders Requiring Review</small>
            <strong><?= $totalPendingAttempts ?></strong>
            <p>Latest payment attempts awaiting review</p>
        </div>

    </section>

    <?php if (empty($pendingOrders)): ?>

        <div class="empty">
            <div class="empty-icon">✓</div>
            <h3>No Pending Payments</h3>
            <p>
                There are currently no orders waiting for payment verification.
            </p>
        </div>

    <?php else: ?>

        <div class="orders-grid">

        <?php foreach ($pendingOrders as $order): ?>

            <?php
            $orderId = (int)$order["order_id"];
            $paymentHistory = $order["payments"];
            $latestIndex = count($paymentHistory) - 1;
            ?>

            <section class="order-card">

                <div class="order-header">

                    <div class="order-title">
                        <small>ORDER NUMBER</small>
                        <h3><?= e($order["order_number"]) ?></h3>
                    </div>

                    <span class="order-pending">
                        PENDING VERIFICATION
                    </span>

                </div>

                <div class="order-details">

                    <div class="detail">
                        <small>Queue Number</small>
                        <strong>#<?= e($order["queue_sequence"]) ?></strong>
                    </div>

                    <div class="detail">
                        <small>Table Number</small>
                        <strong>Table <?= e($order["table_number"]) ?></strong>
                    </div>

                    <div class="detail">
                        <small>Total Quantity</small>
                        <strong><?= e($order["total_quantity"]) ?></strong>
                    </div>

                    <div class="detail">
                        <small>Order Amount</small>
                        <strong class="amount">
                            <?= formatMoney($order["total_amount"]) ?> MMK
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Order Created At</small>
                        <strong>
                            <?= e(formatDateTime($order["order_created_at"])) ?>
                        </strong>
                    </div>

                </div>

                <div class="order-items-section">

                    <div class="order-items-heading">

                        <h4>Customer Ordered Items</h4>

                        <span class="item-count">
                            <?= count($orderItems[$orderId] ?? []) ?>
                            Item(s)
                        </span>

                    </div>

                    <?php if (!empty($orderItems[$orderId])): ?>

                        <div class="order-items-list">

                            <?php foreach ($orderItems[$orderId] as $item): ?>

                                <div class="order-item">

                                    <div>

                                        <div class="item-name">
                                            <?= e($item["menu_name_snapshot"]) ?>
                                        </div>

                                        <div class="item-info">
                                            <?= formatMoney($item["unit_price"]) ?>
                                            MMK ×
                                            <?= (int)$item["quantity"] ?>
                                        </div>

                                        <?php if (!empty($item["special_note"])): ?>

                                            <div class="item-note">
                                                Note:
                                                <?= e($item["special_note"]) ?>
                                            </div>

                                        <?php endif; ?>

                                    </div>

                                    <div class="item-subtotal">
                                        <?= formatMoney($item["subtotal"]) ?>
                                        MMK
                                    </div>

                                </div>

                            <?php endforeach; ?>

                        </div>

                        <div class="items-total">
                            <span>ORDER TOTAL</span>

                            <strong>
                                <?= formatMoney($order["total_amount"]) ?>
                                MMK
                            </strong>
                        </div>

                    <?php else: ?>

                        <div class="items-empty">
                            No order items found.
                        </div>

                    <?php endif; ?>

                </div>

                <details class="payment-dropdown">

                    <summary>
                        View Payment History
                        (<?= count($paymentHistory) ?> Attempts)
                    </summary>

                    <div class="payment-dropdown-content">

                        <div class="history-heading">
                            <h3>Payment History</h3>
                            <span class="history-count">
                                <?= count($paymentHistory) ?> Attempt(s)
                            </span>
                        </div>

                        <?php foreach ($paymentHistory as $index => $payment): ?>

                            <?php
                            $isLatest = ($index === $latestIndex);

                            $statusClass = "status-pending";

                            if ($payment["payment_status"] === "REJECTED") {
                                $statusClass = "status-rejected";
                            } elseif ($payment["payment_status"] === "PAID") {
                                $statusClass = "status-paid";
                            } elseif ($payment["payment_status"] === "FAILED") {
                                $statusClass = "status-rejected";
                            }

                            $attemptTitle = ($index === 0)
                                ? "Original Payment"
                                : "Resubmitted Payment";
                            ?>

                            <div class="payment-attempt <?= $isLatest ? "latest" : "" ?>">

                                <div class="attempt-header">

                                    <div class="attempt-title">

                                        <h4>
                                            <?= e($attemptTitle) ?>
                                            — ID <?= (int)$payment["payment_id"] ?>
                                        </h4>

                                        <div class="attempt-number">
                                            Payment Attempt <?= $index + 1 ?>
                                        </div>

                                        <?php if ($isLatest): ?>
                                            <div class="latest-label">
                                                ★ LATEST PAYMENT ATTEMPT
                                            </div>
                                        <?php endif; ?>

                                    </div>

                                    <span class="status <?= e($statusClass) ?>">
                                        <?= e(statusLabel($payment["payment_status"])) ?>
                                    </span>

                                </div>

                                <div class="payment-details">

                                    <div class="payment-detail">
                                        <small>Payment ID</small>
                                        <strong>
                                            #<?= (int)$payment["payment_id"] ?>
                                        </strong>
                                    </div>

                                    <div class="payment-detail">
                                        <small>Payment Method</small>
                                        <strong>
                                            <?= e($payment["provider"]) ?>
                                        </strong>
                                    </div>

                                    <div class="payment-detail">
                                        <small>Payment Amount</small>
                                        <strong class="amount">
                                            <?= formatMoney($payment["payment_amount"]) ?> MMK
                                        </strong>
                                    </div>

                                    <div class="payment-detail">
                                        <small>Submitted At</small>
                                        <strong>
                                            <?= e(formatDateTime($payment["payment_created_at"])) ?>
                                        </strong>
                                    </div>

                                </div>

                                <div class="screenshot">

                                    <div class="screenshot-title">
                                        Customer Payment Screenshot
                                    </div>

                                    <?php if (!empty($payment["screenshot_path"])): ?>

                                        <a
                                            href="payment_screenshot.php?id=<?= (int)$payment["payment_id"] ?>"
                                            target="_blank"
                                            rel="noopener"
                                        >
                                            View Screenshot — Payment #<?= (int)$payment["payment_id"] ?>
                                        </a>

                                    <?php else: ?>

                                        <p style="color:#dc2626;">
                                            No payment screenshot found.
                                        </p>

                                    <?php endif; ?>

                                </div>

                                <?php if ($payment["payment_status"] === "REJECTED"): ?>

                                    <div class="rejection-info">

                                        <h5>Rejection Information</h5>

                                        <p>
                                            <strong>Reason:</strong><br>
                                            <?= e(rejectionReasonLabel($payment["rejection_reason"])) ?>
                                        </p>

                                        <p>
                                            <strong>Message from Counter:</strong><br>
                                            <?= nl2br(e($payment["rejection_message"])) ?>
                                        </p>

                                        <p>
                                            <strong>Rejected At:</strong><br>
                                            <?= e(formatDateTime($payment["rejected_at"])) ?>
                                        </p>

                                    </div>

                                <?php endif; ?>

                                <?php if (
                                    $isLatest &&
                                    $payment["payment_status"] === "PENDING"
                                ): ?>

                                    <div class="reject-box">

                                        <h4>Payment Review</h4>

                                        <form
                                            method="POST"
                                            action="reject_payment.php"
                                            onsubmit="return confirmReject(this, event);"
                                        >

                                            <input
                                                type="hidden"
                                                name="csrf_token"
                                                value="<?= e($csrfToken) ?>"
                                            >

                                            <input
                                                type="hidden"
                                                name="payment_id"
                                                value="<?= (int)$payment["payment_id"] ?>"
                                            >

                                            <label for="reason_<?= (int)$payment["payment_id"] ?>">
                                                Select Payment Decision
                                            </label>

                                            <select
                                                id="reason_<?= (int)$payment["payment_id"] ?>"
                                                name="rejection_reason"
                                                class="reason-select"
                                            >

                                                <option value="">
                                                    -- Select Reason for Rejection --
                                                </option>

                                                <option value="UNDERPAID">
                                                    Underpaid - ငွေလွှဲထားသော ပမာဏ မလုံလောက်ခြင်း
                                                </option>

                                                <option value="OVERPAID">
                                                    Overpaid - ငွေပိုလွှဲထားခြင်း
                                                </option>

                                                <option value="WRONG_SCREENSHOT">
                                                    Wrong Screenshot - Screenshot မှားယွင်းခြင်း
                                                </option>

                                            </select>

                                            <div class="overpaid-field">

                                                <label for="overpaid_<?= (int)$payment["payment_id"] ?>">
                                                    Overpaid Amount (MMK)
                                                </label>

                                                <input
                                                    type="number"
                                                    id="overpaid_<?= (int)$payment["payment_id"] ?>"
                                                    name="overpaid_amount"
                                                    class="overpaid-input"
                                                    min="0.01"
                                                    step="0.01"
                                                    placeholder="Enter excess amount"
                                                    disabled
                                                >

                                                <span class="overpaid-help">
                                                    Customer က Order ကျသင့်ငွေထက် ပိုလွှဲထားတဲ့
                                                    ပိုငွေပမာဏကိုသာ ထည့်ပါ။
                                                    ဥပမာ - 1,000 MMK ပိုနေပါက 1000 ထည့်ပါ။
                                                </span>

                                            </div>

                                            <div class="reason-message">
                                                Payment decision message will appear here.
                                            </div>

                                            <div class="payment-action-buttons">

                                                <!-- NORMAL CONFIRM -->
                                                <button
                                                    type="submit"
                                                    name="action"
                                                    value="confirm"
                                                    class="confirm-button"
                                                >
                                                    ✓ Confirm Payment
                                                </button>

                                                <!-- REJECT / OVERPAID BUTTON -->
                                                <button
                                                    type="submit"
                                                    name="action"
                                                    value="reject"
                                                    class="reject-button"
                                                >
                                                    Submit Decision
                                                </button>

                                            </div>

                                        </form>

                                    </div>

                                <?php endif; ?>

                            </div>

                        <?php endforeach; ?>

                    </div>

                </details>

            </section>

        <?php endforeach; ?>

        </div>

    <?php endif; ?>

</main>

<script>

// =====================================
// 1. DECISION MESSAGES
// =====================================

const rejectionMessages = {

    UNDERPAID:
        "ငွေလွှဲထားသော ပမာဏသည် Order ကျသင့်ငွေနှင့် မကိုက်ညီပါ။ လိုအပ်နေသော ကျန်ငွေကို ထပ်မံလွှဲပြီး Screenshot အသစ်ကို ပြန်လည်တင်ပေးပါ။",

    OVERPAID:
        "သတ်မှတ်ထားသော ပမာဏထက် ငွေပိုမိုလွှဲထားပါသည်။ ပိုနေသောငွေကို Counter တွင် Order ID ပြသပြီး လာရောက်ထုတ်ယူနိုင်ပါသည်။ Screenshot ထပ်မံတင်ရန် မလိုအပ်ပါ။",

    WRONG_SCREENSHOT:
        "တင်ထားသောပုံသည် မှန်ကန်သော ငွေပေးချေမှု Screenshot မဟုတ်ပါ။ မှန်ကန်သော Screenshot ကို ပြန်လည်တင်ပေးပါ။"

};

// =====================================
// 2. UPDATE FORM WHEN REASON CHANGES
// =====================================

document.querySelectorAll(".reason-select").forEach(function(select) {

    select.addEventListener("change", function() {

        const form = this.closest("form");

        const messageBox = form.querySelector(".reason-message");
        const overpaidField = form.querySelector(".overpaid-field");
        const overpaidInput = form.querySelector(".overpaid-input");

        const confirmButton = form.querySelector(".confirm-button");
        const rejectButton = form.querySelector(".reject-button");

        const reason = this.value;

        // Update message
        if (rejectionMessages[reason]) {
            messageBox.textContent = rejectionMessages[reason];
        } else {
            messageBox.textContent =
                "Payment decision message will appear here.";
        }

        // =================================
        // OVERPAID SELECTED
        // Show ONLY Confirm Order Paid
        // =================================

        if (reason === "OVERPAID") {

            overpaidField.classList.add("visible");

            overpaidInput.disabled = false;
            overpaidInput.required = true;

            // Hide normal Confirm Payment
            confirmButton.style.display = "none";

            // Show only Overpaid confirmation button
            rejectButton.style.display = "block";
            rejectButton.textContent = "✓ Confirm Order Paid";

            rejectButton.classList.add("overpaid-button");

        } else {

            // Hide overpaid input
            overpaidField.classList.remove("visible");

            overpaidInput.disabled = true;
            overpaidInput.required = false;
            overpaidInput.value = "";

            rejectButton.classList.remove("overpaid-button");

            // =================================
            // UNDERPAID / WRONG SCREENSHOT
            // =================================

            if (
                reason === "UNDERPAID" ||
                reason === "WRONG_SCREENSHOT"
            ) {

                confirmButton.style.display = "none";

                rejectButton.style.display = "block";
                rejectButton.textContent = "Submit Decision";

            } else {

                // No reason selected:
                // Show only normal Confirm Payment

                confirmButton.style.display = "block";
                rejectButton.style.display = "none";

            }

        }

    });

});

// =====================================
// 3. CONFIRM AND REJECT SUBMISSION
// =====================================

function confirmReject(form, event) {

    const submitter = event.submitter;

    const action = submitter
        ? submitter.value
        : "reject";

    const reason = form.querySelector(".reason-select").value;

    // =================================
    // NORMAL CONFIRM PAYMENT
    // =================================

    if (action === "confirm") {

        if (reason !== "") {
            alert("Please clear the payment decision before confirming normal payment.");
            return false;
        }

        return confirm(
            "Confirm Payment?\n\n" +
            "Are you sure the customer has transferred " +
            "the exact order amount?\n\n" +
            "The payment will be marked as PAID.\n" +
            "The order will follow FIFO queue rules.\n" +
            "Eligible orders will be sent to Kitchen."
        );
    }

    // =================================
    // VALIDATE REASON
    // =================================

    if (!rejectionMessages[reason]) {

        alert("Please select a payment decision.");

        return false;
    }

    // =================================
    // OVERPAYMENT CONFIRMATION
    // =================================

    if (reason === "OVERPAID") {

        const amountInput = form.querySelector(".overpaid-input");

        const amount = parseFloat(amountInput.value);

        if (
            !amountInput.value ||
            !Number.isFinite(amount) ||
            amount <= 0
        ) {

            alert("Please enter a valid overpaid amount.");

            amountInput.focus();

            return false;
        }

        return confirm(
            "Confirm Order Paid?\n\n" +
            "Overpaid Amount: " + amount.toFixed(2) + " MMK\n\n" +
            "The payment will be marked as PAID.\n" +
            "The excess amount will be saved for customer collection.\n" +
            "The order will follow FIFO queue rules.\n\n" +
            "Continue?"
        );
    }

    // =================================
    // UNDERPAID / WRONG SCREENSHOT
    // =================================

    return confirm(
        "Are you sure you want to reject this payment?\n\n" +
        rejectionMessages[reason] +
        "\n\nThe order will NOT be cancelled."
    );

}

// =====================================
// 4. INITIALIZE BUTTONS
// =====================================

// Set correct initial button visibility
document.querySelectorAll(".reason-select").forEach(function(select) {
    select.dispatchEvent(new Event("change"));
});

</script>

</body>
</html>
