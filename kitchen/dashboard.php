<?php
session_start();
require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

$userRole = strtoupper(trim($_SESSION["role"] ?? ""));

if ($userRole !== "KITCHEN") {
    http_response_code(403);
    exit("Access Denied. Kitchen Staff Only.");
}

$branchId = 1;

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// HANDLE KITCHEN ACTIONS
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrfToken = $_POST["csrf_token"] ?? "";
    $taskId = (int)($_POST["task_id"] ?? 0);
    $action = $_POST["action"] ?? "";

    if (!hash_equals($_SESSION["csrf_token"], $csrfToken)) {
        exit("Invalid security token. Please refresh the page.");
    }

    // LOGOUT
    if ($action === "logout") {
        $_SESSION = [];

        if (ini_get("session.use_cookies")) {
            $cookieParams = session_get_cookie_params();
            setcookie(
                session_name(),
                "",
                time() - 42000,
                $cookieParams["path"],
                $cookieParams["domain"],
                $cookieParams["secure"],
                $cookieParams["httponly"]
            );
        }

        session_destroy();
        header("Location: ../auth/login.php?logged_out=1");
        exit;
    }

    if ($taskId <= 0) {
        exit("Invalid Kitchen Task ID.");
    }

    try {

        // ACCEPT ORDER
        if ($action === "accept") {

            $sql = "
                UPDATE kitchen_tasks
                SET status = 'PREPARING',
                    accepted_at = NOW()
                WHERE id = ?
                  AND branch_id = ?
                  AND status = 'WAITING'
            ";

            $stmt = $conn->prepare($sql);
            $stmt->bind_param("ii", $taskId, $branchId);
            $stmt->execute();

            $affectedRows = $stmt->affected_rows;
            $stmt->close();

            if ($affectedRows !== 1) {
                throw new Exception("Order was already updated or is unavailable.");
            }

            $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

            header("Location: dashboard.php?message=accepted");
            exit;
        }

        // MARK READY AND SEND TO ASSIGNED WAITER
        elseif ($action === "ready") {

            $conn->begin_transaction();

            // Find order, table session and actual table number
            $findSql = "
                SELECT
                    kt.order_id,
                    o.order_number,
                    o.table_session_id,
                    ts.table_id,
                    rt.table_number
                FROM kitchen_tasks kt
                INNER JOIN orders o
                    ON o.id = kt.order_id
                   AND o.branch_id = kt.branch_id
                INNER JOIN table_sessions ts
                    ON ts.id = o.table_session_id
                   AND ts.branch_id = o.branch_id
                INNER JOIN restaurant_tables rt
                    ON rt.id = ts.table_id
                   AND rt.branch_id = ts.branch_id
                WHERE kt.id = ?
                  AND kt.branch_id = ?
                  AND kt.status = 'PREPARING'
                FOR UPDATE
            ";

            $findStmt = $conn->prepare($findSql);
            $findStmt->bind_param("ii", $taskId, $branchId);
            $findStmt->execute();

            $orderData = $findStmt->get_result()->fetch_assoc();
            $findStmt->close();

            if (!$orderData) {
                throw new Exception("Order is not in PREPARING status.");
            }

            // Find waiter using actual table number and assignment range
            $waiterSql = "
                SELECT wa.waiter_id
                FROM waiter_assignments wa

                INNER JOIN restaurant_tables start_table
                    ON start_table.id = wa.start_table_id
                   AND start_table.branch_id = wa.branch_id

                INNER JOIN restaurant_tables end_table
                    ON end_table.id = wa.end_table_id
                   AND end_table.branch_id = wa.branch_id

                WHERE wa.branch_id = ?
                  AND wa.status = 1
                  AND CAST(? AS UNSIGNED)
                      BETWEEN
                      CAST(start_table.table_number AS UNSIGNED)
                      AND
                      CAST(end_table.table_number AS UNSIGNED)

                ORDER BY wa.id ASC
                LIMIT 1
            ";

            $waiterStmt = $conn->prepare($waiterSql);

            $tableNumber = (string)$orderData["table_number"];

            $waiterStmt->bind_param(
                "is",
                $branchId,
                $tableNumber
            );

            $waiterStmt->execute();

            $waiterData = $waiterStmt->get_result()->fetch_assoc();
            $waiterStmt->close();

            if (!$waiterData) {
                throw new Exception(
                    "No active Waiter assignment found for Table " .
                    $orderData["table_number"] . "."
                );
            }

            $waiterId = (int)$waiterData["waiter_id"];

            // Avoid creating a duplicate serving task
            $duplicateSql = "
                SELECT id
                FROM waiter_tasks
                WHERE branch_id = ?
                  AND order_id = ?
                  AND task_type = 'SERVE'
                LIMIT 1
            ";

            $duplicateStmt = $conn->prepare($duplicateSql);
            $duplicateStmt->bind_param(
                "ii",
                $branchId,
                $orderData["order_id"]
            );
            $duplicateStmt->execute();

            $duplicate = $duplicateStmt->get_result()->fetch_assoc();
            $duplicateStmt->close();

            if ($duplicate) {
                throw new Exception("A serving task already exists for this order.");
            }

            // Update Kitchen status
            $updateSql = "
                UPDATE kitchen_tasks
                SET status = 'READY',
                    completed_at = NOW()
                WHERE id = ?
                  AND branch_id = ?
                  AND status = 'PREPARING'
            ";

            $updateStmt = $conn->prepare($updateSql);
            $updateStmt->bind_param("ii", $taskId, $branchId);
            $updateStmt->execute();

            if ($updateStmt->affected_rows !== 1) {
                throw new Exception("Unable to mark order as READY.");
            }

            $updateStmt->close();

            // Create Waiter SERVE task
            $serveSql = "
                INSERT INTO waiter_tasks
                    (
                        branch_id,
                        table_session_id,
                        order_id,
                        waiter_id,
                        task_type,
                        status
                    )
                VALUES (?, ?, ?, ?, 'SERVE', 'PENDING')
            ";

            $serveStmt = $conn->prepare($serveSql);
            $serveStmt->bind_param(
                "iiii",
                $branchId,
                $orderData["table_session_id"],
                $orderData["order_id"],
                $waiterId
            );
            $serveStmt->execute();
            $serveStmt->close();

            // Notify assigned Waiter
            $title = "Order Ready to Serve";

            $message =
                "Order #" . $orderData["order_number"] .
                " is ready. Please serve Table " .
                $orderData["table_number"] . ".";

            $notifySql = "
                INSERT INTO notifications
                    (branch_id, user_id, title, message, is_read)
                VALUES (?, ?, ?, ?, 0)
            ";

            $notifyStmt = $conn->prepare($notifySql);
            $notifyStmt->bind_param(
                "iiss",
                $branchId,
                $waiterId,
                $title,
                $message
            );
            $notifyStmt->execute();
            $notifyStmt->close();

            $conn->commit();

            $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

            header("Location: dashboard.php?message=ready");
            exit;
        }

        else {
            throw new Exception("Invalid action.");
        }

    } catch (Throwable $e) {

        $conn->rollback();

        $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

        header(
            "Location: dashboard.php?message=" .
            urlencode("error:" . $e->getMessage())
        );
        exit;
    }
}

// GET TODAY'S KITCHEN ORDERS ONLY
$today = date("Y-m-d");

$sql = "
    SELECT
        kt.id AS kitchen_task_id,
        kt.order_id,
        kt.status AS kitchen_status,
        kt.created_at AS kitchen_created_at,
        o.order_number,
        o.order_date,
        oq.queue_sequence,
        oq.created_at AS queue_created_at,
        rt.table_number
    FROM kitchen_tasks kt
    INNER JOIN orders o
        ON o.id = kt.order_id
       AND o.branch_id = kt.branch_id
    INNER JOIN order_queue oq
        ON oq.order_id = o.id
       AND oq.branch_id = o.branch_id
    LEFT JOIN table_sessions ts
        ON ts.id = o.table_session_id
       AND ts.branch_id = o.branch_id
    LEFT JOIN restaurant_tables rt
        ON rt.id = ts.table_id
       AND rt.branch_id = ts.branch_id
    WHERE kt.branch_id = ?
      AND kt.status IN ('WAITING', 'PREPARING', 'READY')
      AND oq.queue_sequence IS NOT NULL
      AND DATE(oq.created_at) = ?
    ORDER BY oq.queue_sequence ASC, kt.id ASC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database Error: " . e($conn->error));
}

$stmt->bind_param("is", $branchId, $today);
$stmt->execute();

$result = $stmt->get_result();
$orders = [];

while ($row = $result->fetch_assoc()) {
    $orders[] = $row;
}

$stmt->close();

// ORDER ITEMS QUERY
$itemStmt = $conn->prepare("
    SELECT menu_name_snapshot, quantity, special_note
    FROM order_items
    WHERE order_id = ?
      AND branch_id = ?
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
<title>Kitchen Dashboard</title>

<style>
* { box-sizing: border-box; }

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f4f6f9;
    color: #333;
}

.header {
    background: #202938;
    color: white;
    padding: 22px 30px;
}

.header h2 { margin: 0; }

.header-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 14px;
}

.header-subtitle { margin: 7px 0 0; color: #d1d5db; }

.header-actions {
    display: flex;
    align-items: center;
    gap: 10px;
}

.logout-btn {
    display: inline-block;
    padding: 10px 16px;
    border: 0;
    border-radius: 7px;
    background: #dc2626;
    color: #fff;
    font-size: 14px;
    font-weight: bold;
    cursor: pointer;
}

.logout-btn:hover { background: #b91c1c; }

.container {
    max-width: 1200px;
    margin: 25px auto;
    padding: 0 20px;
}

.summary {
    background: white;
    padding: 18px;
    border-radius: 10px;
    margin-bottom: 22px;
}

.summary strong {
    font-size: 25px;
    color: #2563eb;
}

.orders {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(280px, 1fr));
    gap: 20px;
}

.order-card {
    background: white;
    border-radius: 12px;
    padding: 20px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.07);
    border-top: 5px solid #f59e0b;
}

.order-card.preparing { border-top-color: #2563eb; }
.order-card.ready { border-top-color: #16a34a; }

.order-top {
    display: flex;
    justify-content: space-between;
    gap: 10px;
    align-items: center;
}

.order-number {
    font-size: 17px;
    font-weight: bold;
    overflow-wrap: anywhere;
}

.status {
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
    background: #fef3c7;
    color: #92400e;
}

.status.preparing {
    background: #dbeafe;
    color: #1d4ed8;
}

.status.ready {
    background: #dcfce7;
    color: #166534;
}

.queue-number {
    margin-top: 15px;
    padding: 12px;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    border-radius: 8px;
    text-align: center;
}

.queue-number span {
    display: block;
    color: #1d4ed8;
    font-size: 13px;
    font-weight: bold;
}

.queue-number strong {
    display: block;
    color: #1e40af;
    font-size: 28px;
    margin-top: 4px;
}

.order-info {
    margin-top: 15px;
    line-height: 1.8;
    color: #555;
    font-size: 14px;
}

.items {
    border-top: 1px solid #eee;
    margin-top: 15px;
    padding-top: 12px;
}

.item {
    padding: 10px 0;
    border-bottom: 1px solid #eee;
}

.item-name { font-weight: bold; }

.quantity {
    color: #2563eb;
    font-weight: bold;
}

.note {
    margin-top: 5px;
    color: #d97706;
    font-size: 13px;
}

.action-area { margin-top: 18px; }

.action-btn {
    display: block;
    width: 100%;
    padding: 13px;
    border: none;
    border-radius: 7px;
    color: white;
    font-size: 15px;
    font-weight: bold;
    cursor: pointer;
}

.accept-btn { background: #2563eb; }
.ready-btn { background: #16a34a; }

.completed {
    text-align: center;
    padding: 12px;
    background: #dcfce7;
    color: #166534;
    border-radius: 7px;
    font-weight: bold;
}

.message {
    padding: 13px;
    margin-bottom: 20px;
    border-radius: 7px;
    background: #dcfce7;
    color: #166534;
    font-weight: bold;
}

.error-message {
    background: #fee2e2;
    color: #991b1b;
}

.empty {
    background: white;
    padding: 50px 20px;
    text-align: center;
    border-radius: 12px;
    color: #777;
}

@media (max-width: 600px) {
    .header { padding: 18px; }
    .header-top { align-items: flex-start; }
    .header-actions, .header-actions form { width: 100%; }
    .logout-btn { width: 100%; }
    .container { padding: 0 12px; }
}
</style>
</head>

<body>

<div class="header">
    <div class="header-top">
        <div>
            <h2>Kitchen Dashboard</h2>
            <p class="header-subtitle">Restaurant Kitchen Order Management</p>
        </div>

        <div class="header-actions">
            <form method="POST" onsubmit="return confirm('Are you sure you want to logout?');">
                <input type="hidden" name="csrf_token" value="<?= e($_SESSION["csrf_token"]) ?>">
                <input type="hidden" name="action" value="logout">
                <button type="submit" class="logout-btn">Logout</button>
            </form>
        </div>
    </div>
</div>

<div class="container">

    <?php if (isset($_GET["message"])): ?>
        <?php
        $message = $_GET["message"];
        $isError = strpos($message, "error:") === 0;
        ?>

        <div class="message <?= $isError ? 'error-message' : '' ?>">
            <?php if ($message === "accepted"): ?>
                Order accepted successfully. Preparing started.
            <?php elseif ($message === "ready"): ?>
                Order marked READY and sent to Waiter successfully.
            <?php elseif ($isError): ?>
                <?= e(substr($message, 6)) ?>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <div class="summary">
        <div>Today's Active Kitchen Orders</div>
        <strong><?= count($orders) ?></strong>
    </div>

    <?php if (empty($orders)): ?>

        <div class="empty">
            <h3>No Kitchen Orders Today</h3>
            <p>Waiting for today's orders from Counter.</p>
        </div>

    <?php else: ?>

        <div class="orders">

            <?php foreach ($orders as $order): ?>
                <?php $statusClass = strtolower($order["kitchen_status"]); ?>

                <div class="order-card <?= e($statusClass) ?>">

                    <div class="order-top">
                        <div class="order-number">
                            Order #<?= e($order["order_number"]) ?>
                        </div>

                        <span class="status <?= e($statusClass) ?>">
                            <?= e($order["kitchen_status"]) ?>
                        </span>
                    </div>

                    <div class="queue-number">
                        <span>QUEUE NUMBER</span>
                        <strong><?= e($order["queue_sequence"]) ?></strong>
                    </div>

                    <div class="order-info">
                        <div>
                            <strong>Table:</strong>
                            <?= e($order["table_number"] ?? "-") ?>
                        </div>

                        <div>
                            <strong>Order Date:</strong>
                            <?= e($order["order_date"]) ?>
                        </div>
                    </div>

                    <div class="items">
                        <strong>Order Items</strong>

                        <?php
                        $itemStmt->bind_param(
                            "ii",
                            $order["order_id"],
                            $branchId
                        );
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

                    <div class="action-area">

                        <?php if ($order["kitchen_status"] === "WAITING"): ?>

                            <form method="POST">
                                <input type="hidden" name="csrf_token"
                                       value="<?= e($_SESSION["csrf_token"]) ?>">
                                <input type="hidden" name="task_id"
                                       value="<?= (int)$order["kitchen_task_id"] ?>">
                                <input type="hidden" name="action" value="accept">

                                <button type="submit" class="action-btn accept-btn">
                                    Accept Order
                                </button>
                            </form>

                        <?php elseif ($order["kitchen_status"] === "PREPARING"): ?>

                            <form method="POST"
                                  onsubmit="return confirm('Mark this order as ready and send it to the assigned Waiter?');">
                                <input type="hidden" name="csrf_token"
                                       value="<?= e($_SESSION["csrf_token"]) ?>">
                                <input type="hidden" name="task_id"
                                       value="<?= (int)$order["kitchen_task_id"] ?>">
                                <input type="hidden" name="action" value="ready">

                                <button type="submit" class="action-btn ready-btn">
                                    Mark as Ready
                                </button>
                            </form>

                        <?php elseif ($order["kitchen_status"] === "READY"): ?>

                            <div class="completed">
                                ✓ Order Ready — Sent to Waiter
                            </div>

                        <?php endif; ?>

                    </div>
                </div>

            <?php endforeach; ?>

        </div>

    <?php endif; ?>

</div>

</body>
</html>

<?php
$itemStmt->close();
$conn->close();
?>
