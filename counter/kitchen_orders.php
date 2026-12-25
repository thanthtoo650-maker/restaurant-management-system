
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

if (strtoupper(trim($_SESSION["role"] ?? "")) !== "COUNTER") {
    http_response_code(403);
    exit("Access Denied. Counter Staff Only.");
}

$branchId = 1;
$today = date("Y-m-d");

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// =====================================
// 2. GET TODAY'S ACTIVE KITCHEN ORDERS
// Same date condition as Counter Dashboard
// =====================================

$sql = "
    SELECT
        kt.id AS kitchen_task_id,
        kt.order_id,
        kt.status AS kitchen_status,
        kt.created_at,
        kt.accepted_at,
        kt.completed_at,
        o.order_number,
        o.order_date,
        oq.queue_sequence,
        rt.table_number
    FROM kitchen_tasks kt

    INNER JOIN orders o
        ON o.id = kt.order_id
       AND o.branch_id = kt.branch_id

    INNER JOIN (
        SELECT
            order_id,
            MAX(id) AS latest_queue_id
        FROM order_queue
        WHERE branch_id = ?
          AND queue_sequence IS NOT NULL
          AND DATE(created_at) = ?
        GROUP BY order_id
    ) latest_queue
        ON latest_queue.order_id = o.id

    INNER JOIN order_queue oq
        ON oq.id = latest_queue.latest_queue_id

    LEFT JOIN table_sessions ts
        ON ts.id = o.table_session_id
       AND ts.branch_id = o.branch_id

    LEFT JOIN restaurant_tables rt
        ON rt.id = ts.table_id
       AND rt.branch_id = ts.branch_id

    WHERE kt.branch_id = ?
      AND kt.status IN ('WAITING', 'PREPARING', 'READY')

    ORDER BY
        CASE kt.status
            WHEN 'READY' THEN 1
            WHEN 'PREPARING' THEN 2
            WHEN 'WAITING' THEN 3
            ELSE 4
        END,
        oq.queue_sequence ASC,
        kt.id ASC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database Error: " . e($conn->error));
}

$stmt->bind_param("isi", $branchId, $today, $branchId);
$stmt->execute();

$result = $stmt->get_result();

$orders = [];

while ($row = $result->fetch_assoc()) {
    $orders[] = $row;
}

$stmt->close();

// =====================================
// 3. COUNT KITCHEN STATUSES
// =====================================

$waitingCount = 0;
$preparingCount = 0;
$readyCount = 0;

foreach ($orders as $order) {
    if ($order["kitchen_status"] === "WAITING") {
        $waitingCount++;
    } elseif ($order["kitchen_status"] === "PREPARING") {
        $preparingCount++;
    } elseif ($order["kitchen_status"] === "READY") {
        $readyCount++;
    }
}

// =====================================
// 4. ORDER ITEMS QUERY
// =====================================

$itemStmt = $conn->prepare("
    SELECT
        menu_name_snapshot,
        quantity,
        special_note
    FROM order_items
    WHERE order_id = ?
    ORDER BY id ASC
");

if (!$itemStmt) {
    die("Database Error: " . e($conn->error));
}
?>

<!DOCTYPE html>
<html lang="en">
<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Counter - Kitchen Orders</title>

<meta http-equiv="refresh" content="10">

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f4f6f9;
    color: #333;
}

.header {
    background: #202b3c;
    color: white;
    padding: 22px 30px;
}

.header h2 {
    margin: 0;
}

.header p {
    color: #cbd5e1;
    margin-bottom: 0;
}

.container {
    max-width: 1200px;
    margin: 25px auto;
    padding: 0 20px;
}

.back-link {
    display: inline-block;
    margin-bottom: 20px;
    color: #2563eb;
    text-decoration: none;
    font-weight: bold;
}

.back-link:hover {
    text-decoration: underline;
}

.summary {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 15px;
    margin-bottom: 25px;
}

.summary-card {
    background: white;
    padding: 20px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.05);
}

.summary-card h3 {
    font-size: 14px;
    color: #666;
    margin: 0 0 12px;
}

.summary-card strong {
    font-size: 28px;
}

.waiting-count {
    color: #d97706;
}

.preparing-count {
    color: #2563eb;
}

.ready-count {
    color: #16a34a;
}

.section {
    background: white;
    padding: 22px;
    border-radius: 12px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.05);
}

.section h3 {
    margin-top: 0;
}

.order-card {
    border: 1px solid #e5e7eb;
    border-left: 5px solid #f59e0b;
    border-radius: 10px;
    padding: 20px;
    margin-top: 18px;
    background: white;
}

.order-card.preparing {
    border-left-color: #2563eb;
}

.order-card.ready {
    border-left-color: #16a34a;
    background: #f0fdf4;
}

.order-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}

.order-number {
    font-size: 17px;
    font-weight: bold;
    overflow-wrap: anywhere;
}

.status {
    display: inline-block;
    padding: 7px 13px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.status.waiting {
    background: #fef3c7;
    color: #92400e;
}

.status.preparing {
    background: #dbeafe;
    color: #1d4ed8;
}

.status.ready {
    background: #bbf7d0;
    color: #166534;
}

.ready-message {
    margin-top: 15px;
    padding: 12px;
    border-radius: 7px;
    background: #dcfce7;
    color: #166534;
    font-weight: bold;
}

.order-info {
    margin-top: 15px;
    line-height: 1.9;
    color: #555;
    font-size: 14px;
}

.items {
    border-top: 1px solid #e5e7eb;
    margin-top: 15px;
    padding-top: 12px;
}

.item {
    padding: 9px 0;
    border-bottom: 1px solid #eee;
}

.item-name {
    font-weight: bold;
}

.quantity {
    color: #2563eb;
}

.note {
    margin-top: 5px;
    color: #d97706;
    font-size: 13px;
}

.empty {
    padding: 45px 15px;
    text-align: center;
    background: #f8fafc;
    border-radius: 8px;
    color: #777;
}

.refresh-info {
    margin-top: 15px;
    color: #777;
    font-size: 12px;
    text-align: right;
}

@media(max-width: 600px) {
    .header {
        padding: 18px;
    }

    .container {
        padding: 0 12px;
    }

    .section {
        padding: 15px;
    }
}
</style>

</head>

<body>

<header class="header">
    <h2>Kitchen Orders</h2>
    <p>Restaurant Counter Management</p>
</header>

<main class="container">

    <a href="dashboard.php" class="back-link">
        ← Back to Counter Dashboard
    </a>

    <div class="summary">

        <div class="summary-card">
            <h3>Waiting Orders</h3>
            <strong class="waiting-count">
                <?= $waitingCount ?>
            </strong>
        </div>

        <div class="summary-card">
            <h3>Preparing Orders</h3>
            <strong class="preparing-count">
                <?= $preparingCount ?>
            </strong>
        </div>

        <div class="summary-card">
            <h3>Ready Orders</h3>
            <strong class="ready-count">
                <?= $readyCount ?>
            </strong>
        </div>

    </div>

    <section class="section">

        <h3>Kitchen Order Details</h3>

        <?php if (empty($orders)): ?>

            <div class="empty">
                <h3>No Kitchen Orders</h3>
                <p>There are currently no active kitchen orders today.</p>
            </div>

        <?php else: ?>

            <?php foreach ($orders as $order): ?>

                <?php
                $status = $order["kitchen_status"];
                $statusClass = strtolower($status);
                ?>

                <div class="order-card <?= e($statusClass) ?>">

                    <div class="order-heading">
                        <div class="order-number">
                            Order #<?= e($order["order_number"]) ?>
                        </div>

                        <span class="status <?= e($statusClass) ?>">
                            <?= e($status) ?>
                        </span>
                    </div>

                    <div class="order-info">

                        <div>
                            <strong>Queue:</strong>
                            <?= e($order["queue_sequence"] ?? "-") ?>
                        </div>

                        <div>
                            <strong>Table:</strong>
                            <?= e($order["table_number"] ?? "-") ?>
                        </div>

                        <div>
                            <strong>Order Date:</strong>
                            <?= e($order["order_date"]) ?>
                        </div>

                        <?php if (!empty($order["accepted_at"])): ?>
                            <div>
                                <strong>Accepted At:</strong>
                                <?= e($order["accepted_at"]) ?>
                            </div>
                        <?php endif; ?>

                        <?php if (!empty($order["completed_at"])): ?>
                            <div>
                                <strong>Ready At:</strong>
                                <?= e($order["completed_at"]) ?>
                            </div>
                        <?php endif; ?>

                    </div>

                    <div class="items">

                        <strong>Order Items</strong>

                        <?php
                        $itemStmt->bind_param("i", $order["order_id"]);
                        $itemStmt->execute();
                        $itemResult = $itemStmt->get_result();

                        while ($item = $itemResult->fetch_assoc()):
                        ?>

                            <div class="item">

                                <div class="item-name">
                                    <?= e($item["menu_name_snapshot"]) ?>

                                    <span class="quantity">
                                        × <?= e($item["quantity"]) ?>
                                    </span>
                                </div>

                                <?php if (!empty($item["special_note"])): ?>
                                    <div class="note">
                                        Note: <?= e($item["special_note"]) ?>
                                    </div>
                                <?php endif; ?>

                            </div>

                        <?php endwhile; ?>

                    </div>

                    <?php if ($status === "READY"): ?>
                        <div class="ready-message">
                            ✓ KITCHEN COMPLETED — ORDER READY
                        </div>
                    <?php endif; ?>

                </div>

            <?php endforeach; ?>

        <?php endif; ?>

        <div class="refresh-info">
            Automatically refreshes every 10 seconds.
        </div>

    </section>

</main>

</body>
</html>

<?php
$itemStmt->close();
$conn->close();
?>
