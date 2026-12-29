<?php
session_start();
require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

// Convert UTC database datetime to Yangon 12-hour time
function yangonTime($datetime) {
    if (empty($datetime)) {
        return "";
    }

    try {
        $utc = new DateTimeZone("UTC");
        $yangon = new DateTimeZone("Asia/Yangon");

        $date = new DateTimeImmutable($datetime, $utc);

        return $date->setTimezone($yangon)->format("d-m-Y h:i A");

    } catch (Exception $e) {
        return $datetime;
    }
}

if (!isset($_SESSION["user_id"]) || strtoupper($_SESSION["role"] ?? "") !== "WAITER") {
    header("Location: ../auth/login.php");
    exit;
}

$waiterId = (int)$_SESSION["user_id"];
$branchId = 1;
$waiterName = $_SESSION["name"] ?? "Waiter";

if (empty($_SESSION["waiter_csrf"])) {
    $_SESSION["waiter_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["waiter_csrf"];

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// AJAX: CHECK NOTIFICATIONS
if (isset($_GET["check_notifications"])) {
    header("Content-Type: application/json; charset=utf-8");

    $sql = "
        SELECT id, title, message, created_at
        FROM notifications
        WHERE branch_id = ?
          AND user_id = ?
          AND is_read = 0
        ORDER BY id DESC
        LIMIT 20
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("ii", $branchId, $waiterId);
    $stmt->execute();

    $result = $stmt->get_result();
    $notifications = [];

    while ($row = $result->fetch_assoc()) {
        $row["created_at"] = yangonTime($row["created_at"]);
        $notifications[] = $row;
    }
    $stmt->close();

    $countStmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM notifications
        WHERE branch_id = ?
          AND user_id = ?
          AND is_read = 0
    ");
    $countStmt->bind_param("ii", $branchId, $waiterId);
    $countStmt->execute();
    $unreadCount = (int)$countStmt->get_result()->fetch_assoc()["total"];
    $countStmt->close();

    echo json_encode([
        "success" => true,
        "notifications" => $notifications,
        "unread_count" => $unreadCount
    ]);

    $conn->close();
    exit;
}

// HANDLE POST ACTIONS
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $action = $_POST["action"] ?? "";
    $submittedToken = $_POST["csrf_token"] ?? "";

    if (!hash_equals($csrfToken, $submittedToken)) {
        $_SESSION["waiter_error"] = "Invalid security token. Please refresh.";
        header("Location: dashboard.php");
        exit;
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

    // MARK NOTIFICATION READ
    if ($action === "mark_notification_read") {

        $notificationId = (int)($_POST["notification_id"] ?? 0);

        if ($notificationId > 0) {
            $stmt = $conn->prepare("
                UPDATE notifications
                SET is_read = 1
                WHERE id = ?
                  AND branch_id = ?
                  AND user_id = ?
                  AND is_read = 0
            ");
            $stmt->bind_param("iii", $notificationId, $branchId, $waiterId);
            $stmt->execute();
            $stmt->close();

            $_SESSION["waiter_success"] = "Notification marked as read.";
        }

        $_SESSION["waiter_csrf"] = bin2hex(random_bytes(32));
        header("Location: dashboard.php#notifications");
        exit;
    }

    $taskId = (int)($_POST["task_id"] ?? 0);

    if ($taskId <= 0) {
        $_SESSION["waiter_error"] = "Invalid task ID.";
        header("Location: dashboard.php");
        exit;
    }

    try {
        $conn->begin_transaction();

        $taskStmt = $conn->prepare("
            SELECT id, task_type, status, order_id, table_session_id
            FROM waiter_tasks
            WHERE id = ?
              AND branch_id = ?
              AND waiter_id = ?
            FOR UPDATE
        ");
        $taskStmt->bind_param("iii", $taskId, $branchId, $waiterId);
        $taskStmt->execute();
        $task = $taskStmt->get_result()->fetch_assoc();
        $taskStmt->close();

        if (!$task || $task["status"] !== "PENDING") {
            throw new Exception("Task not found or already processed.");
        }

        // MARK ORDER SERVED
        if ($action === "mark_served") {

            if ($task["task_type"] !== "SERVE" || empty($task["order_id"])) {
                throw new Exception("Invalid serving task.");
            }

            $orderStmt = $conn->prepare("
                SELECT id, status
                FROM orders
                WHERE id = ?
                  AND branch_id = ?
                FOR UPDATE
            ");
            $orderStmt->bind_param("ii", $task["order_id"], $branchId);
            $orderStmt->execute();
            $order = $orderStmt->get_result()->fetch_assoc();
            $orderStmt->close();

            if (!$order) {
                throw new Exception("Related order not found.");
            }

            if (in_array($order["status"], ["CANCELLED", "COMPLETED"], true)) {
                throw new Exception("This order has already been cancelled or completed.");
            }

            $orderUpdate = $conn->prepare("
                UPDATE orders
                SET status = 'SERVED', updated_at = NOW()
                WHERE id = ?
                  AND branch_id = ?
                  AND status NOT IN ('CANCELLED', 'COMPLETED')
            ");
            $orderUpdate->bind_param("ii", $task["order_id"], $branchId);
            $orderUpdate->execute();

            if ($orderUpdate->affected_rows !== 1) {
                throw new Exception("Unable to update order status.");
            }
            $orderUpdate->close();

            $update = $conn->prepare("
                UPDATE waiter_tasks
                SET status = 'COMPLETED', completed_at = NOW()
                WHERE id = ?
                  AND branch_id = ?
                  AND waiter_id = ?
                  AND task_type = 'SERVE'
                  AND status = 'PENDING'
            ");
            $update->bind_param("iii", $taskId, $branchId, $waiterId);
            $update->execute();

            if ($update->affected_rows !== 1) {
                throw new Exception("Unable to complete serving task.");
            }
            $update->close();

            $conn->commit();
            $_SESSION["waiter_success"] = "Order marked as SERVED successfully.";
        }

        // NOTIFY COUNTER
        elseif ($action === "notify_counter") {

            if ($task["task_type"] !== "CLEAN") {
                throw new Exception("Only cleaning tasks can be sent to Counter.");
            }

            $tableStmt = $conn->prepare("
                SELECT rt.table_number
                FROM table_sessions ts
                INNER JOIN restaurant_tables rt
                    ON rt.id = ts.table_id
                   AND rt.branch_id = ts.branch_id
                WHERE ts.id = ?
                  AND ts.branch_id = ?
            ");
            $tableStmt->bind_param("ii", $task["table_session_id"], $branchId);
            $tableStmt->execute();
            $table = $tableStmt->get_result()->fetch_assoc();
            $tableStmt->close();

            if (!$table) {
                throw new Exception("Table information not found.");
            }

            $counterStmt = $conn->prepare("
                SELECT bu.user_id
                FROM branch_users bu
                INNER JOIN roles r ON r.id = bu.role_id
                WHERE bu.branch_id = ?
                  AND r.role_name = 'COUNTER'
            ");
            $counterStmt->bind_param("i", $branchId);
            $counterStmt->execute();
            $counterResult = $counterStmt->get_result();

            $counterIds = [];
            while ($row = $counterResult->fetch_assoc()) {
                $counterIds[] = (int)$row["user_id"];
            }
            $counterStmt->close();

            if (empty($counterIds)) {
                throw new Exception("No Counter staff assigned.");
            }

            $update = $conn->prepare("
                UPDATE waiter_tasks
                SET status = 'WAITING_COUNTER'
                WHERE id = ?
                  AND branch_id = ?
                  AND waiter_id = ?
                  AND task_type = 'CLEAN'
                  AND status = 'PENDING'
            ");
            $update->bind_param("iii", $taskId, $branchId, $waiterId);
            $update->execute();

            if ($update->affected_rows !== 1) {
                throw new Exception("Unable to update cleaning task.");
            }
            $update->close();

            $title = "Table Ready for Counter Check";
            $message = "Waiter has checked Table " . $table["table_number"] .
                ". Please check the table and close the table session.";

            $notificationStmt = $conn->prepare("
                INSERT INTO notifications
                    (branch_id, user_id, title, message, is_read)
                VALUES (?, ?, ?, ?, 0)
            ");

            foreach ($counterIds as $counterId) {
                $notificationStmt->bind_param(
                    "iiss",
                    $branchId,
                    $counterId,
                    $title,
                    $message
                );
                $notificationStmt->execute();
            }
            $notificationStmt->close();

            $conn->commit();

            $_SESSION["waiter_success"] =
                "Table " . $table["table_number"] . " has been sent to Counter.";
        }

        else {
            throw new Exception("Invalid action.");
        }

    } catch (Throwable $ex) {
        $conn->rollback();
        $_SESSION["waiter_error"] = $ex->getMessage();
    }

    $_SESSION["waiter_csrf"] = bin2hex(random_bytes(32));
    header("Location: dashboard.php");
    exit;
}

// MESSAGES
$successMessage = $_SESSION["waiter_success"] ?? "";
$errorMessage = $_SESSION["waiter_error"] ?? "";

unset($_SESSION["waiter_success"], $_SESSION["waiter_error"]);

// GET TASKS
$tasks = [];

$sql = "
    SELECT
        wt.id AS task_id,
        wt.order_id,
        wt.table_session_id,
        wt.task_type,
        wt.status,
        wt.created_at,
        rt.table_number,
        o.order_number,
        oq.queue_sequence,
        (
            SELECT COUNT(*)
            FROM customer_sessions cs
            WHERE cs.table_session_id = wt.table_session_id
              AND cs.status = 'ACTIVE'
        ) AS active_customers
    FROM waiter_tasks wt
    INNER JOIN table_sessions ts
        ON ts.id = wt.table_session_id
       AND ts.branch_id = wt.branch_id
    INNER JOIN restaurant_tables rt
        ON rt.id = ts.table_id
       AND rt.branch_id = ts.branch_id
    LEFT JOIN orders o
        ON o.id = wt.order_id
       AND o.branch_id = wt.branch_id
    LEFT JOIN order_queue oq
        ON oq.order_id = o.id
       AND oq.branch_id = o.branch_id
    WHERE wt.branch_id = ?
      AND wt.waiter_id = ?
      AND wt.status IN ('PENDING', 'WAITING_COUNTER')
    ORDER BY wt.created_at ASC, wt.id ASC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("ii", $branchId, $waiterId);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    $row["created_at"] = yangonTime($row["created_at"]);
    $tasks[] = $row;
}
$stmt->close();

// COUNTS
$serveCount = 0;
$cleanCount = 0;
$waitingCounterCount = 0;

foreach ($tasks as $task) {
    if ($task["task_type"] === "SERVE" && $task["status"] === "PENDING") {
        $serveCount++;
    }
    if ($task["task_type"] === "CLEAN" && $task["status"] === "PENDING") {
        $cleanCount++;
    }
    if ($task["status"] === "WAITING_COUNTER") {
        $waitingCounterCount++;
    }
}

// UNREAD NOTIFICATIONS
$notifications = [];

$notificationStmt = $conn->prepare("
    SELECT id, title, message, created_at
    FROM notifications
    WHERE branch_id = ?
      AND user_id = ?
      AND is_read = 0
    ORDER BY id DESC
    LIMIT 20
");
$notificationStmt->bind_param("ii", $branchId, $waiterId);
$notificationStmt->execute();
$notificationResult = $notificationStmt->get_result();

while ($row = $notificationResult->fetch_assoc()) {
    $row["created_at"] = yangonTime($row["created_at"]);
    $notifications[] = $row;
}
$notificationStmt->close();

$countStmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM notifications
    WHERE branch_id = ?
      AND user_id = ?
      AND is_read = 0
");
$countStmt->bind_param("ii", $branchId, $waiterId);
$countStmt->execute();
$unreadCount = (int)$countStmt->get_result()->fetch_assoc()["total"];
$countStmt->close();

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
<title>Waiter Dashboard</title>

<style>
* { box-sizing: border-box; }

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f4f5f7;
    color: #222;
}

.header {
    background: #252525;
    color: white;
    padding: 22px 30px;
}

.header-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}

.header h2 { margin: 0; }

.header-actions {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}

.sound-button {
    padding: 10px 14px;
    border: 0;
    border-radius: 7px;
    background: #16a34a;
    color: white;
    font-weight: bold;
    cursor: pointer;
}

.logout-button {
    padding: 10px 16px;
    border: 0;
    border-radius: 7px;
    background: #dc2626;
    color: white;
    font-weight: bold;
    cursor: pointer;
}

.logout-button:hover { background: #b91c1c; }

.container {
    max-width: 1200px;
    margin: 30px auto;
    padding: 0 20px;
}

.summary {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 18px;
    margin-bottom: 25px;
}

.summary-card, .section {
    background: white;
    padding: 22px;
    border-radius: 10px;
    box-shadow: 0 2px 8px #ddd;
}

.summary-card h3 {
    margin: 0 0 12px;
    color: #666;
    font-size: 15px;
}

.summary-card strong { font-size: 30px; }
.unread-number { color: #dc2626; }

.section { margin-bottom: 25px; }
.section h2 { margin-top: 0; }

.message {
    padding: 13px 16px;
    border-radius: 6px;
    margin-bottom: 18px;
}

.success { background: #e1f5e8; color: #176b35; }
.error { background: #ffe5e5; color: #b00020; }

.notification-card {
    background: #fff7ed;
    border: 1px solid #fed7aa;
    border-left: 5px solid #ea580c;
    border-radius: 8px;
    padding: 15px;
    margin-bottom: 12px;
}

.notification-title {
    font-weight: bold;
    color: #9a3412;
    margin-bottom: 7px;
}

.notification-message { line-height: 1.5; }

.notification-time {
    margin-top: 7px;
    color: #777;
    font-size: 12px;
}

.read-button {
    margin-top: 10px;
    padding: 8px 12px;
    background: #64748b;
    color: white;
    border: 0;
    border-radius: 5px;
    cursor: pointer;
}

.task-card {
    border: 1px solid #e5e7eb;
    border-left: 5px solid #2563eb;
    border-radius: 9px;
    padding: 18px;
    margin-bottom: 15px;
}

.task-card.clean { border-left-color: #d97706; }
.task-card.waiting { border-left-color: #6366f1; }

.task-heading {
    display: flex;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 10px;
}

.task-heading h3 { margin: 0; }

.tag {
    padding: 6px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
}

.serve-tag { background: #dbeafe; color: #1d4ed8; }
.clean-tag { background: #fef3c7; color: #92400e; }
.waiting-tag { background: #e0e7ff; color: #3730a3; }

.order-items {
    margin-top: 15px;
    padding: 12px;
    background: #f8fafc;
    border-radius: 7px;
}

.order-item {
    padding: 7px 0;
    border-bottom: 1px solid #e5e7eb;
}

.note {
    color: #b45309;
    font-size: 13px;
    margin-top: 4px;
}

.action-button {
    margin-top: 15px;
    padding: 11px 16px;
    border: 0;
    border-radius: 6px;
    color: white;
    background: #167a45;
    cursor: pointer;
    font-weight: bold;
}

.serve-button { background: #2563eb; }

.action-button:hover,
.read-button:hover,
.sound-button:hover,
.logout-button:hover { opacity: .88; }

.empty {
    text-align: center;
    padding: 25px;
    color: #777;
    background: #fafafa;
    border-radius: 7px;
}

.section-description {
    color: #777;
    margin-top: -8px;
    margin-bottom: 18px;
    font-size: 14px;
}

/* TABS */
.tabs {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    background: white;
    padding: 10px;
    border-radius: 10px;
    box-shadow: 0 2px 8px #ddd;
    margin-bottom: 20px;
}

.tab-button {
    flex: 1;
    min-width: 145px;
    padding: 13px 15px;
    border: 0;
    border-radius: 7px;
    background: #f1f5f9;
    color: #334155;
    font-weight: bold;
    cursor: pointer;
    transition: .2s;
}

.tab-button:hover {
    background: #e2e8f0;
}

.tab-button.active {
    background: #252525;
    color: white;
}

.tab-count {
    display: inline-block;
    margin-left: 5px;
    padding: 3px 7px;
    border-radius: 20px;
    background: #dc2626;
    color: white;
    font-size: 11px;
}

.tab-panel {
    display: none;
}

.tab-panel.active {
    display: block;
}

@media(max-width: 850px) {
    .summary { grid-template-columns: repeat(2, 1fr); }
}

@media(max-width: 600px) {
    .summary { grid-template-columns: 1fr; }
    .container { padding: 0 12px; }
    .header { padding: 18px; }
    .header-actions { width: 100%; }
    .header-actions form { flex: 1; }
    .logout-button { width: 100%; }
    .tab-button { min-width: 100%; }
}
</style>
</head>

<body>

<div class="header">
    <div class="header-top">
        <div>
            <h2>Waiter Dashboard</h2>
            <p>Welcome, <?= e($waiterName) ?></p>
        </div>

        <div class="header-actions">
            <button type="button" class="sound-button" id="soundButton">
                Enable Notification Sound
            </button>

            <form method="POST" onsubmit="return confirm('Are you sure you want to logout?');">
                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                <input type="hidden" name="action" value="logout">
                <button type="submit" class="logout-button">Logout</button>
            </form>
        </div>
    </div>
</div>

<div class="container">

    <?php if ($successMessage): ?>
        <div class="message success"><?= e($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($errorMessage): ?>
        <div class="message error"><?= e($errorMessage) ?></div>
    <?php endif; ?>

    <!-- SUMMARY -->
    <div class="summary">
        <div class="summary-card">
            <h3>Orders to Serve</h3>
            <strong><?= $serveCount ?></strong>
        </div>

        <div class="summary-card">
            <h3>Table Cleaning Requests</h3>
            <strong><?= $cleanCount ?></strong>
        </div>

        <div class="summary-card">
            <h3>Waiting for Counter</h3>
            <strong><?= $waitingCounterCount ?></strong>
        </div>

        <div class="summary-card">
            <h3>Unread Notifications</h3>
            <strong class="unread-number" id="unreadCount">
                <?= $unreadCount ?>
            </strong>
        </div>
    </div>

    <!-- TABS -->
    <div class="tabs">

        <button type="button" class="tab-button active" data-tab="notifications">
            Notifications
            <span class="tab-count" id="notificationTabCount"><?= $unreadCount ?></span>
        </button>

        <button type="button" class="tab-button" data-tab="serve">
            Orders to Serve
            <span class="tab-count"><?= $serveCount ?></span>
        </button>

        <button type="button" class="tab-button" data-tab="clean">
            Tables to Clean
            <span class="tab-count"><?= $cleanCount ?></span>
        </button>

        <button type="button" class="tab-button" data-tab="counter">
            Waiting Counter
            <span class="tab-count"><?= $waitingCounterCount ?></span>
        </button>

    </div>

    <!-- NOTIFICATIONS TAB -->
    <div class="tab-panel active" id="tab-notifications">
        <div class="section" id="notifications">
            <h2>Notifications</h2>
            <p class="section-description">
                New notifications from Kitchen and other system activities.
            </p>

            <div id="notificationList">

                <?php if (empty($notifications)): ?>
                    <div class="empty">No unread notifications.</div>
                <?php else: ?>

                    <?php foreach ($notifications as $notification): ?>
                        <div class="notification-card">
                            <div class="notification-title">
                                <?= e($notification["title"]) ?>
                            </div>

                            <div class="notification-message">
                                <?= e($notification["message"]) ?>
                            </div>

                            <div class="notification-time">
                                <?= e($notification["created_at"]) ?>
                            </div>

                            <form method="POST">
                                <input type="hidden" name="csrf_token"
                                       value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="action"
                                       value="mark_notification_read">
                                <input type="hidden" name="notification_id"
                                       value="<?= (int)$notification["id"] ?>">

                                <button type="submit" class="read-button">
                                    Mark as Read
                                </button>
                            </form>
                        </div>
                    <?php endforeach; ?>

                <?php endif; ?>

            </div>
        </div>
    </div>

    <!-- ORDERS TO SERVE TAB -->
    <div class="tab-panel" id="tab-serve">
        <div class="section">
            <h2>Orders Ready to Serve</h2>
            <p class="section-description">
                Food orders that must be delivered to customers.
            </p>

            <?php
            $hasServe = false;

            foreach ($tasks as $task):
                if ($task["task_type"] !== "SERVE") continue;
                $hasServe = true;
            ?>

                <div class="task-card">
                    <div class="task-heading">
                        <h3>
                            Table <?= e($task["table_number"]) ?>
                            — Order #<?= e($task["order_number"] ?? "-") ?>
                        </h3>
                        <span class="tag serve-tag">READY TO SERVE</span>
                    </div>

                    <p>
                        <strong>Queue Number:</strong>
                        <?= e($task["queue_sequence"] ?? "-") ?>
                    </p>

                    <p>
                        <strong>Task Time:</strong>
                        <?= e($task["created_at"]) ?>
                    </p>

                    <div class="order-items">
                        <strong>Order Items</strong>

                        <?php
                        $itemStmt->bind_param("ii", $task["order_id"], $branchId);
                        $itemStmt->execute();
                        $items = $itemStmt->get_result();

                        while ($item = $items->fetch_assoc()):
                        ?>
                            <div class="order-item">
                                <strong>
                                    <?= e($item["menu_name_snapshot"]) ?>
                                    × <?= (int)$item["quantity"] ?>
                                </strong>

                                <?php if (!empty($item["special_note"])): ?>
                                    <div class="note">
                                        Note: <?= e($item["special_note"]) ?>
                                    </div>
                                <?php endif; ?>
                            </div>
                        <?php endwhile; ?>
                    </div>

                    <form method="POST"
                          onsubmit="return confirm('Have you delivered this order to the customer?');">

                        <input type="hidden" name="csrf_token"
                               value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="task_id"
                               value="<?= (int)$task["task_id"] ?>">
                        <input type="hidden" name="action"
                               value="mark_served">

                        <button class="action-button serve-button" type="submit">
                            Mark as Served
                        </button>
                    </form>
                </div>

            <?php endforeach; ?>

            <?php if (!$hasServe): ?>
                <div class="empty">No orders waiting to be served.</div>
            <?php endif; ?>

        </div>
    </div>

    <!-- TABLES TO CLEAN TAB -->
    <div class="tab-panel" id="tab-clean">
        <div class="section">
            <h2>Tables to Clean</h2>
            <p class="section-description">
                Tables reported finished by customers. Check and clean these tables before notifying Counter.
            </p>

            <?php
            $hasClean = false;

            foreach ($tasks as $task):
                if ($task["task_type"] !== "CLEAN") continue;
                if ($task["status"] !== "PENDING") continue;

                $hasClean = true;
            ?>

                <div class="task-card clean">
                    <div class="task-heading">
                        <h3>Table <?= e($task["table_number"]) ?></h3>
                        <span class="tag clean-tag">PENDING CLEANING</span>
                    </div>

                    <p>
                        <strong>Active Customers:</strong>
                        <?= (int)$task["active_customers"] ?>
                    </p>

                    <p>
                        <strong>Request Time:</strong>
                        <?= e($task["created_at"]) ?>
                    </p>

                    <form method="POST"
                          onsubmit="return confirm('Have you checked this table and are you ready to notify Counter?');">

                        <input type="hidden" name="csrf_token"
                               value="<?= e($csrfToken) ?>">
                        <input type="hidden" name="task_id"
                               value="<?= (int)$task["task_id"] ?>">
                        <input type="hidden" name="action"
                               value="notify_counter">

                        <button class="action-button" type="submit">
                            Notify Counter
                        </button>
                    </form>
                </div>

            <?php endforeach; ?>

            <?php if (!$hasClean): ?>
                <div class="empty">No tables waiting for cleaning.</div>
            <?php endif; ?>

        </div>
    </div>

    <!-- WAITING COUNTER TAB -->
    <div class="tab-panel" id="tab-counter">
        <div class="section">
            <h2>Waiting for Counter</h2>
            <p class="section-description">
                Tables already checked by Waiter and sent to Counter for final checking.
            </p>

            <?php
            $hasWaitingCounter = false;

            foreach ($tasks as $task):
                if ($task["task_type"] !== "CLEAN" ||
                    $task["status"] !== "WAITING_COUNTER") {
                    continue;
                }

                $hasWaitingCounter = true;
            ?>

                <div class="task-card waiting">
                    <div class="task-heading">
                        <h3>Table <?= e($task["table_number"]) ?></h3>
                        <span class="tag waiting-tag">WAITING COUNTER</span>
                    </div>

                    <p>
                        <strong>Request Time:</strong>
                        <?= e($task["created_at"]) ?>
                    </p>

                    <p>
                        <strong>Status:</strong>
                        Sent to Counter — Waiting for Table Check
                    </p>
                </div>

            <?php endforeach; ?>

            <?php if (!$hasWaitingCounter): ?>
                <div class="empty">No tables waiting for Counter.</div>
            <?php endif; ?>

        </div>
    </div>

</div>

<script>
// TAB SWITCHING
const tabButtons = document.querySelectorAll(".tab-button");
const tabPanels = document.querySelectorAll(".tab-panel");

function showTab(tabName) {
    tabButtons.forEach(button => {
        button.classList.toggle(
            "active",
            button.dataset.tab === tabName
        );
    });

    tabPanels.forEach(panel => {
        panel.classList.toggle(
            "active",
            panel.id === "tab-" + tabName
        );
    });

    sessionStorage.setItem("waiterActiveTab", tabName);
}

tabButtons.forEach(button => {
    button.addEventListener("click", function () {
        showTab(this.dataset.tab);
    });
});

const savedTab = sessionStorage.getItem("waiterActiveTab");

if (savedTab && document.getElementById("tab-" + savedTab)) {
    showTab(savedTab);
}

// NOTIFICATION SOUND
let soundEnabled = false;
let audioContext = null;
let initialNotificationIds = null;
let reloadScheduled = false;

const soundButton = document.getElementById("soundButton");

function playNotificationSound() {
    if (!soundEnabled || !audioContext) return;

    try {
        const oscillator = audioContext.createOscillator();
        const gain = audioContext.createGain();

        oscillator.type = "sine";
        oscillator.frequency.setValueAtTime(880, audioContext.currentTime);
        oscillator.frequency.setValueAtTime(660, audioContext.currentTime + 0.18);

        gain.gain.setValueAtTime(0.25, audioContext.currentTime);
        gain.gain.exponentialRampToValueAtTime(
            0.001,
            audioContext.currentTime + 0.5
        );

        oscillator.connect(gain);
        gain.connect(audioContext.destination);

        oscillator.start();
        oscillator.stop(audioContext.currentTime + 0.5);

    } catch (error) {
        console.log("Notification sound error:", error);
    }
}

soundButton.addEventListener("click", async function () {
    try {
        audioContext = new (window.AudioContext || window.webkitAudioContext)();

        if (audioContext.state === "suspended") {
            await audioContext.resume();
        }

        soundEnabled = true;
        soundButton.textContent = "Notification Sound Enabled";

        playNotificationSound();

    } catch (error) {
        alert("Unable to enable sound. Please check your browser settings.");
    }
});

// CHECK NEW NOTIFICATIONS EVERY 5 SECONDS
async function checkNotifications() {
    try {
        const response = await fetch(
            "dashboard.php?check_notifications=1",
            { cache: "no-store" }
        );

        const data = await response.json();

        if (!data.success) return;

        const notifications = data.notifications || [];
        const currentIds = notifications.map(n => String(n.id));

        document.getElementById("unreadCount").textContent =
            data.unread_count;

        document.getElementById("notificationTabCount").textContent =
            data.unread_count;

        if (initialNotificationIds === null) {
            initialNotificationIds = currentIds;
            return;
        }

        const newNotifications = currentIds.filter(
            id => !initialNotificationIds.includes(id)
        );

        if (newNotifications.length > 0 && !reloadScheduled) {
            playNotificationSound();

            reloadScheduled = true;

            setTimeout(function () {
                window.location.reload();
            }, 1200);
        }

        initialNotificationIds = currentIds;

    } catch (error) {
        console.log("Notification check failed:", error);
    }
}

checkNotifications();
setInterval(checkNotifications, 5000);
</script>

</body>
</html>

<?php
$itemStmt->close();
$conn->close();
?>
