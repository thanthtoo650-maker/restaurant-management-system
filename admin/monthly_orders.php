
<?php
session_start();
require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

// Check Login
if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

// Check Admin Role
if (!in_array($_SESSION["role"] ?? "", ["ADMIN", "SUPER_ADMIN"])) {
    die("Access Denied");
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// ------------------------------------
// REPORT FILTER
// ------------------------------------
$reportType = $_GET["type"] ?? "monthly";

if (!in_array($reportType, ["daily", "monthly", "yearly"])) {
    $reportType = "monthly";
}

$today = date("Y-m-d");
$currentMonth = date("Y-m");
$currentYear = date("Y");

$selectedDate = $_GET["date"] ?? $today;
$selectedMonth = $_GET["month"] ?? $currentMonth;
$selectedYear = $_GET["year"] ?? $currentYear;

// Validate date values
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = $today;
}

$dateCheck = DateTime::createFromFormat("!Y-m-d", $selectedDate);
if (!$dateCheck || $dateCheck->format("Y-m-d") !== $selectedDate) {
    $selectedDate = $today;
}

if (!preg_match('/^\d{4}-\d{2}$/', $selectedMonth)) {
    $selectedMonth = $currentMonth;
}

$monthCheck = DateTime::createFromFormat("!Y-m", $selectedMonth);
if (!$monthCheck || $monthCheck->format("Y-m") !== $selectedMonth) {
    $selectedMonth = $currentMonth;
}

if (!preg_match('/^\d{4}$/', $selectedYear) ||
    (int)$selectedYear < 2000 ||
    (int)$selectedYear > 2100) {
    $selectedYear = $currentYear;
}

// Determine report range
if ($reportType === "daily") {

    $monthStart = $selectedDate . " 00:00:00";
    $nextMonthStart = date(
        "Y-m-d 00:00:00",
        strtotime($selectedDate . " +1 day")
    );

    $reportTitle = date("d F Y", strtotime($selectedDate));
    $periodLabel = "Daily Revenue";

} elseif ($reportType === "yearly") {

    $monthStart = $selectedYear . "-01-01 00:00:00";
    $nextMonthStart = ((int)$selectedYear + 1) . "-01-01 00:00:00";

    $reportTitle = $selectedYear;
    $periodLabel = "Yearly Revenue";

} else {

    $monthStart = $selectedMonth . "-01 00:00:00";

    $nextMonthStart = date(
        "Y-m-d 00:00:00",
        strtotime($selectedMonth . "-01 first day of next month")
    );

    $reportTitle = date("F Y", strtotime($selectedMonth . "-01"));
    $periodLabel = "Monthly Revenue";
}

// ------------------------------------
// GET KITCHEN RECEIVED ORDERS
// ------------------------------------
$sql = "
    SELECT
        o.id AS order_id,
        o.order_number,
        o.order_date,
        o.total_quantity,
        o.total_amount,
        kt.created_at AS kitchen_received_at,
        rt.table_number,
        oi.id AS item_id,
        oi.menu_name_snapshot,
        oi.unit_price,
        oi.quantity,
        oi.subtotal,
        oi.special_note

    FROM kitchen_tasks kt

    INNER JOIN orders o
        ON o.id = kt.order_id
       AND o.branch_id = kt.branch_id

    LEFT JOIN table_sessions ts
        ON ts.id = o.table_session_id
       AND ts.branch_id = o.branch_id

    LEFT JOIN restaurant_tables rt
        ON rt.id = ts.table_id
       AND rt.branch_id = ts.branch_id

    LEFT JOIN order_items oi
        ON oi.order_id = o.id
       AND oi.branch_id = o.branch_id

    WHERE kt.branch_id = 1
      AND kt.created_at >= ?
      AND kt.created_at < ?

    ORDER BY kt.created_at DESC, o.id DESC, oi.id ASC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database query error: " . e($conn->error));
}

$stmt->bind_param("ss", $monthStart, $nextMonthStart);

if (!$stmt->execute()) {
    die("Unable to load orders: " . e($stmt->error));
}

$result = $stmt->get_result();

// Group items under each order
$orders = [];

while ($row = $result->fetch_assoc()) {

    $orderId = (int)$row["order_id"];

    if (!isset($orders[$orderId])) {
        $orders[$orderId] = [
            "order_id" => $orderId,
            "order_number" => $row["order_number"],
            "order_date" => $row["order_date"],
            "kitchen_received_at" => $row["kitchen_received_at"],
            "table_number" => $row["table_number"],
            "total_quantity" => $row["total_quantity"],
            "total_amount" => $row["total_amount"],
            "items" => []
        ];
    }

    if ($row["item_id"] !== null) {
        $orders[$orderId]["items"][] = [
            "name" => $row["menu_name_snapshot"],
            "unit_price" => $row["unit_price"],
            "quantity" => $row["quantity"],
            "subtotal" => $row["subtotal"],
            "special_note" => $row["special_note"]
        ];
    }
}

$stmt->close();

// ------------------------------------
// CALCULATE SUMMARY
// ------------------------------------
$totalOrders = count($orders);
$totalRevenue = 0;
$totalDishes = 0;

foreach ($orders as $order) {
    $totalRevenue += (float)$order["total_amount"];
    $totalDishes += (int)$order["total_quantity"];
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Sales Report | Restaurant Management</title>

<style>
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

body {
    font-family: "Segoe UI", Arial, sans-serif;
    background: #f3f6fc;
    color: #202b3c;
}

.container {
    max-width: 1550px;
    margin: auto;
    padding: 28px;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    margin-bottom: 25px;
    flex-wrap: wrap;
}

.header h1 {
    font-size: 26px;
    font-weight: 750;
    color: #1e293b;
    margin-bottom: 7px;
}

.header p {
    color: #8793a6;
    font-size: 13px;
}

.back-btn {
    text-decoration: none;
    color: white;
    background: linear-gradient(135deg, #4267d5, #3156a3);
    padding: 11px 19px;
    border-radius: 9px;
    font-size: 13px;
    font-weight: 600;
}

/* Report Filter */
.filter-box {
    background: white;
    padding: 20px;
    border-radius: 13px;
    border: 1px solid #e8edf5;
    box-shadow: 0 4px 15px rgba(30,50,90,.045);
    margin-bottom: 25px;
}

.filter-title {
    font-size: 15px;
    font-weight: 750;
    margin-bottom: 15px;
    color: #26364e;
}

.filter-form {
    display: flex;
    align-items: end;
    gap: 12px;
    flex-wrap: wrap;
}

.filter-group {
    display: flex;
    flex-direction: column;
    gap: 7px;
}

.filter-group label {
    font-size: 12px;
    font-weight: 650;
    color: #718096;
}

.filter-group select,
.filter-group input {
    height: 42px;
    min-width: 180px;
    border: 1px solid #dce4ef;
    border-radius: 8px;
    padding: 0 12px;
    font-size: 13px;
    color: #34445c;
    background: white;
    outline: none;
}

.filter-group select:focus,
.filter-group input:focus {
    border-color: #4267d5;
}

.filter-btn {
    height: 42px;
    padding: 0 22px;
    border: none;
    border-radius: 8px;
    background: #3156a3;
    color: white;
    font-size: 13px;
    font-weight: 650;
    cursor: pointer;
}

.filter-btn:hover {
    background: #244785;
}

/* Summary */
.summary {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 17px;
    margin-bottom: 30px;
}

.summary-card {
    background: white;
    padding: 19px;
    border-radius: 13px;
    border: 1px solid #e8edf5;
    box-shadow: 0 4px 15px rgba(30,50,90,.045);
}

.summary-label {
    font-size: 12px;
    color: #8491a5;
    font-weight: 600;
}

.summary-value {
    font-size: 25px;
    font-weight: 750;
    margin-top: 10px;
    color: #25334a;
    overflow-wrap: anywhere;
}

.revenue {
    color: #16a36a;
}

/* Section */
.section-heading {
    font-size: 19px;
    font-weight: 700;
    color: #26364e;
    margin-bottom: 18px;
}

/* Order Grid */
.orders-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 18px;
    align-items: stretch;
}

.order-card {
    background: #ffffff;
    border: 1px solid #e7edf5;
    border-radius: 15px;
    padding: 15px;
    height: 390px;
    min-width: 0;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    box-shadow: 0 5px 18px rgba(31,52,91,.055);
    transition: transform .2s, box-shadow .2s;
}

.order-card:hover {
    transform: translateY(-3px);
    box-shadow: 0 9px 24px rgba(31,52,91,.11);
}

.order-header {
    display: flex;
    flex-direction: column;
    gap: 10px;
    padding-bottom: 13px;
    border-bottom: 1px solid #edf1f7;
    flex-shrink: 0;
}

.order-number {
    font-size: 15px;
    font-weight: 750;
    color: #263b65;
    overflow-wrap: anywhere;
}

.order-meta {
    display: flex;
    flex-direction: column;
    gap: 6px;
    margin-top: 9px;
    color: #7d8ba1;
    font-size: 10px;
    line-height: 1.45;
    overflow-wrap: anywhere;
}

.order-meta span {
    display: block;
}

.order-amount {
    display: inline-block;
    align-self: flex-start;
    background: #eaf8f0;
    color: #15945d;
    font-size: 13px;
    font-weight: 750;
    padding: 7px 10px;
    border-radius: 7px;
    overflow-wrap: anywhere;
}

.items-title {
    font-size: 12px;
    font-weight: 750;
    color: #33445e;
    margin: 13px 0 9px;
    flex-shrink: 0;
}

.items-wrapper {
    width: 100%;
    flex: 1;
    min-height: 0;
    overflow-y: auto;
    overflow-x: auto;
    border-radius: 8px;
}

.items-wrapper::-webkit-scrollbar {
    width: 5px;
    height: 5px;
}

.items-wrapper::-webkit-scrollbar-thumb {
    background: #cbd5e1;
    border-radius: 10px;
}

.items-table {
    width: 100%;
    border-collapse: collapse;
}

.items-table th {
    background: #f2f5fa;
    color: #687991;
    font-size: 9px;
    font-weight: 700;
    text-align: left;
    padding: 9px 5px;
    position: sticky;
    top: 0;
}

.items-table td {
    padding: 9px 5px;
    border-bottom: 1px solid #edf1f6;
    font-size: 10px;
    color: #526176;
    overflow-wrap: anywhere;
}

.items-table td strong {
    color: #34445c;
}

.items-table th:last-child,
.items-table td:last-child {
    text-align: right;
}

.items-table th:nth-child(2),
.items-table td:nth-child(2),
.items-table th:nth-child(3),
.items-table td:nth-child(3) {
    text-align: center;
}

.item-note {
    display: block;
    color: #8b98aa;
    font-size: 9px;
    margin-top: 4px;
    line-height: 1.4;
}

.order-footer {
    display: flex;
    flex-direction: column;
    gap: 7px;
    margin-top: 11px;
    padding-top: 11px;
    border-top: 1px solid #edf1f6;
    font-size: 10px;
    color: #8290a4;
    flex-shrink: 0;
}

.order-footer strong {
    color: #33445e;
}

.empty {
    background: white;
    padding: 55px 20px;
    border-radius: 14px;
    text-align: center;
    color: #8290a4;
    border: 1px solid #e8edf5;
}

.empty-icon {
    font-size: 38px;
    margin-bottom: 12px;
}

.footer {
    text-align: center;
    padding: 30px 10px;
    color: #a0aabc;
    font-size: 11px;
}

/* Tablet */
@media(max-width: 1100px) {
    .orders-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

/* Mobile */
@media(max-width: 600px) {
    .container {
        padding: 16px 12px;
    }

    .summary {
        grid-template-columns: 1fr;
    }

    .orders-grid {
        grid-template-columns: 1fr;
    }

    .order-card {
        height: 390px;
    }

    .filter-form {
        flex-direction: column;
        align-items: stretch;
    }

    .filter-group select,
    .filter-group input {
        width: 100%;
    }

    .filter-btn {
        width: 100%;
    }
}
</style>
</head>

<body>

<div class="container">

    <div class="header">
        <div>
            <h1>📊 Sales Report</h1>
            <p>Kitchen received orders · <?= e($reportTitle) ?></p>
        </div>

        <a href="dashboard.php" class="back-btn">
            ← Back to Dashboard
        </a>
    </div>

    <!-- Report Filter -->
    <div class="filter-box">

        <div class="filter-title">
            📅 Select Report Period
        </div>

        <form method="GET" class="filter-form">

            <div class="filter-group">
                <label>Report Type</label>

                <select name="type" id="reportType" onchange="toggleDateInput()">
                    <option value="daily" <?= $reportType === "daily" ? "selected" : "" ?>>
                        Daily
                    </option>

                    <option value="monthly" <?= $reportType === "monthly" ? "selected" : "" ?>>
                        Monthly
                    </option>

                    <option value="yearly" <?= $reportType === "yearly" ? "selected" : "" ?>>
                        Yearly
                    </option>
                </select>
            </div>

            <div class="filter-group" id="dailyInput">
                <label>Select Date</label>
                <input type="date" name="date" value="<?= e($selectedDate) ?>">
            </div>

            <div class="filter-group" id="monthlyInput">
                <label>Select Month</label>
                <input type="month" name="month" value="<?= e($selectedMonth) ?>">
            </div>

            <div class="filter-group" id="yearlyInput">
                <label>Select Year</label>
                <input
                    type="number"
                    name="year"
                    min="2000"
                    max="2100"
                    value="<?= e($selectedYear) ?>"
                >
            </div>

            <button type="submit" class="filter-btn">
                View Report
            </button>

        </form>

    </div>

    <!-- Summary -->
    <section class="summary">

        <div class="summary-card">
            <div class="summary-label">Total Orders</div>
            <div class="summary-value">
                <?= number_format($totalOrders) ?>
            </div>
        </div>

        <div class="summary-card">
            <div class="summary-label">Total Dishes</div>
            <div class="summary-value">
                <?= number_format($totalDishes) ?>
            </div>
        </div>

        <div class="summary-card">
            <div class="summary-label">
                <?= e($periodLabel) ?> (MMK)
            </div>

            <div class="summary-value revenue">
                <?= number_format($totalRevenue, 2) ?>
            </div>
        </div>

    </section>

    <h2 class="section-heading">
        Orders Received by Kitchen
    </h2>

    <?php if (empty($orders)): ?>

        <div class="empty">
            <div class="empty-icon">🧾</div>
            <h3>No Orders Found</h3>
            <p style="margin-top:8px;">
                There are no Kitchen orders for <?= e($reportTitle) ?>.
            </p>
        </div>

    <?php else: ?>

        <div class="orders-grid">

        <?php foreach ($orders as $order): ?>

            <div class="order-card">

                <div class="order-header">

                    <div>
                        <div class="order-number">
                            🧾 Order #<?= e($order["order_number"]) ?>
                        </div>

                        <div class="order-meta">
                            <span>
                                🪑 Table:
                                <?= e($order["table_number"] ?? "Unknown") ?>
                            </span>

                            <span>
                                📅 Order Date:
                                <?= e($order["order_date"]) ?>
                            </span>

                            <span>
                                🍳 Kitchen Received:
                                <?= e($order["kitchen_received_at"]) ?>
                            </span>
                        </div>
                    </div>

                    <div class="order-amount">
                        <?= number_format((float)$order["total_amount"], 2) ?> MMK
                    </div>

                </div>

                <div class="items-title">
                    🍽️ Ordered Items
                </div>

                <div class="items-wrapper">

                    <table class="items-table">

                        <thead>
                            <tr>
                                <th>Menu Item</th>
                                <th>Qty</th>
                                <th>Price</th>
                                <th>Subtotal</th>
                            </tr>
                        </thead>

                        <tbody>

                        <?php if (empty($order["items"])): ?>

                            <tr>
                                <td colspan="4">
                                    No order items found.
                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($order["items"] as $item): ?>

                                <tr>
                                    <td>
                                        <strong><?= e($item["name"]) ?></strong>

                                        <?php if (!empty($item["special_note"])): ?>
                                            <span class="item-note">
                                                Note: <?= e($item["special_note"]) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>

                                    <td>
                                        <?= number_format((int)$item["quantity"]) ?>
                                    </td>

                                    <td>
                                        <?= number_format((float)$item["unit_price"], 2) ?>
                                    </td>

                                    <td>
                                        <?= number_format((float)$item["subtotal"], 2) ?>
                                    </td>
                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                        </tbody>

                    </table>

                </div>

                <div class="order-footer">

                    <span>
                        Total Quantity:
                        <strong>
                            <?= number_format((int)$order["total_quantity"]) ?> items
                        </strong>
                    </span>

                    <span>
                        Order Total:
                        <strong>
                            <?= number_format((float)$order["total_amount"], 2) ?> MMK
                        </strong>
                    </span>

                </div>

            </div>

        <?php endforeach; ?>

        </div>

    <?php endif; ?>

    <div class="footer">
        Restaurant Management System © 2026
    </div>

</div>

<script>
function toggleDateInput() {

    const type = document.getElementById("reportType").value;

    document.getElementById("dailyInput").style.display =
        type === "daily" ? "flex" : "none";

    document.getElementById("monthlyInput").style.display =
        type === "monthly" ? "flex" : "none";

    document.getElementById("yearlyInput").style.display =
        type === "yearly" ? "flex" : "none";
}

toggleDateInput();
</script>

</body>
</html>
