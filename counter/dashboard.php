<?php
session_start();
require_once "../config/database.php";

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (strtoupper(trim($_SESSION["role"] ?? "")) !== "COUNTER") {
    http_response_code(403);
    die("Access Denied. Counter Staff Only.");
}

date_default_timezone_set("Asia/Yangon");

$branchId = 1;
$userId = (int)$_SESSION["user_id"];
$staffName = $_SESSION["name"] ?? "Counter Staff";

if (empty($_SESSION["counter_csrf"])) {
    $_SESSION["counter_csrf"] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION["counter_csrf"];

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// ============================================
// UTC TO YANGON TIME CONVERTER
// ============================================

function yangonTime($datetime) {
    if (empty($datetime)) {
        return "";
    }

    try {
        $utc = new DateTimeZone("UTC");
        $yangon = new DateTimeZone("Asia/Yangon");

        $date = new DateTimeImmutable($datetime, $utc);

        return $date
            ->setTimezone($yangon)
            ->format("d-m-Y h:i A");

    } catch (Exception $e) {
        return $datetime;
    }
}

// ============================================
// AJAX DASHBOARD DATA
// ============================================

if (isset($_GET["dashboard_data"])) {
    header("Content-Type: application/json; charset=utf-8");
    header("Cache-Control: no-store, no-cache, must-revalidate");

    try {
        // Unread notifications
        $stmt = $conn->prepare("
            SELECT COUNT(*) AS total,
                   COALESCE(MAX(id), 0) AS latest_id
            FROM notifications
            WHERE branch_id = ?
              AND user_id = ?
              AND is_read = 0
        ");
        $stmt->bind_param("ii", $branchId, $userId);
        $stmt->execute();
        $notificationData = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        // Pending payments: latest payment attempt per order
        $stmt = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM orders o
            INNER JOIN (
                SELECT po.order_id, MAX(p.id) AS latest_payment_id
                FROM payment_orders po
                INNER JOIN payments p
                    ON p.id = po.payment_id
                   AND p.branch_id = po.branch_id
                WHERE po.branch_id = ?
                GROUP BY po.order_id
            ) latest ON latest.order_id = o.id
            INNER JOIN payments p
                ON p.id = latest.latest_payment_id
            WHERE o.branch_id = ?
              AND o.status = 'AWAITING_PAYMENT'
              AND p.status = 'PENDING'
        ");
        $stmt->bind_param("ii", $branchId, $branchId);
        $stmt->execute();
        $pendingPayments = (int)(
            $stmt->get_result()->fetch_assoc()["total"] ?? 0
        );
        $stmt->close();

        // Rejected orders: latest payment attempt per order
        $stmt = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM orders o
            INNER JOIN (
                SELECT po.order_id, MAX(p.id) AS latest_payment_id
                FROM payment_orders po
                INNER JOIN payments p
                    ON p.id = po.payment_id
                   AND p.branch_id = po.branch_id
                WHERE po.branch_id = ?
                GROUP BY po.order_id
            ) latest ON latest.order_id = o.id
            INNER JOIN payments p
                ON p.id = latest.latest_payment_id
            WHERE o.branch_id = ?
              AND o.status = 'AWAITING_PAYMENT'
              AND p.status = 'REJECTED'
        ");
        $stmt->bind_param("ii", $branchId, $branchId);
        $stmt->execute();
        $rejectedOrders = (int)(
            $stmt->get_result()->fetch_assoc()["total"] ?? 0
        );
        $stmt->close();

        // Active table sessions
        $stmt = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM table_sessions
            WHERE branch_id = ?
              AND status = 'ACTIVE'
        ");
        $stmt->bind_param("i", $branchId);
        $stmt->execute();
        $activeTables = (int)(
            $stmt->get_result()->fetch_assoc()["total"] ?? 0
        );
        $stmt->close();

        // Total physical tables
        $stmt = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM restaurant_tables
            WHERE branch_id = ?
        ");
        $stmt->bind_param("i", $branchId);
        $stmt->execute();
        $totalTables = (int)(
            $stmt->get_result()->fetch_assoc()["total"] ?? 0
        );
        $stmt->close();

        // Today's active Kitchen orders
        $today = date("Y-m-d");

        $stmt = $conn->prepare("
            SELECT COUNT(DISTINCT kt.order_id) AS total
            FROM kitchen_tasks kt
            INNER JOIN orders o
                ON o.id = kt.order_id
               AND o.branch_id = kt.branch_id
            INNER JOIN order_queue oq
                ON oq.order_id = o.id
               AND oq.branch_id = o.branch_id
            WHERE kt.branch_id = ?
              AND kt.status IN ('WAITING', 'PREPARING', 'READY')
              AND oq.queue_sequence IS NOT NULL
              AND DATE(oq.created_at) = ?
        ");
        $stmt->bind_param("is", $branchId, $today);
        $stmt->execute();
        $kitchenOrders = (int)(
            $stmt->get_result()->fetch_assoc()["total"] ?? 0
        );
        $stmt->close();

        // Pending overpayment collections
        $stmt = $conn->prepare("
            SELECT COUNT(*) AS total
            FROM overpayment_collections
            WHERE branch_id = ?
              AND status = 'PENDING'
        ");
        $stmt->bind_param("i", $branchId);
        $stmt->execute();
        $pendingCollections = (int)(
            $stmt->get_result()->fetch_assoc()["total"] ?? 0
        );
        $stmt->close();

        // Tables waiting for Counter
        $stmt = $conn->prepare("
            SELECT COUNT(DISTINCT wt.id) AS total
            FROM waiter_tasks wt
            INNER JOIN table_sessions ts
                ON ts.id = wt.table_session_id
               AND ts.branch_id = wt.branch_id
            WHERE wt.branch_id = ?
              AND wt.task_type = 'CLEAN'
              AND wt.status = 'WAITING_COUNTER'
              AND ts.status = 'ACTIVE'
        ");
        $stmt->bind_param("i", $branchId);
        $stmt->execute();
        $waitingTablesCount = (int)(
            $stmt->get_result()->fetch_assoc()["total"] ?? 0
        );
        $stmt->close();

        echo json_encode([
            "success" => true,
            "notification_count" => (int)($notificationData["total"] ?? 0),
            "latest_notification_id" => (int)($notificationData["latest_id"] ?? 0),
            "pending_payments" => $pendingPayments,
            "rejected_orders" => $rejectedOrders,
            "active_tables" => $activeTables,
            "total_tables" => $totalTables,
            "kitchen_orders" => $kitchenOrders,
            "pending_collections" => $pendingCollections,
            "waiting_tables" => $waitingTablesCount
        ]);

    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode([
            "success" => false,
            "message" => "Unable to update dashboard."
        ]);
    }

    $conn->close();
    exit;
}

// ============================================
// CLOSE TABLE SESSION
// ============================================

if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    ($_POST["action"] ?? "") === "close_table_session"
) {
    $postedToken = $_POST["csrf_token"] ?? "";
    $tableSessionId = (int)($_POST["table_session_id"] ?? 0);

    if (!hash_equals($csrfToken, $postedToken)) {
        $_SESSION["counter_message"] = [
            "type" => "error",
            "text" => "Invalid security token. Please try again."
        ];
        header("Location: dashboard.php");
        exit;
    }

    if ($tableSessionId <= 0) {
        $_SESSION["counter_message"] = [
            "type" => "error",
            "text" => "Invalid Table Session."
        ];
        header("Location: dashboard.php");
        exit;
    }

    $transactionStarted = false;

    try {
        $conn->begin_transaction();
        $transactionStarted = true;

        // Verify active table session and Waiter notification
        $stmt = $conn->prepare("
            SELECT
                ts.id AS table_session_id,
                ts.table_id,
                rt.table_number,
                wt.id AS waiter_task_id
            FROM table_sessions ts
            INNER JOIN restaurant_tables rt
                ON rt.id = ts.table_id
               AND rt.branch_id = ts.branch_id
            INNER JOIN waiter_tasks wt
                ON wt.table_session_id = ts.id
               AND wt.branch_id = ts.branch_id
               AND wt.task_type = 'CLEAN'
               AND wt.status = 'WAITING_COUNTER'
            WHERE ts.id = ?
              AND ts.branch_id = ?
              AND ts.status = 'ACTIVE'
            ORDER BY wt.id DESC
            LIMIT 1
            FOR UPDATE
        ");

        if (!$stmt) {
            throw new Exception("Unable to verify Table Session.");
        }

        $stmt->bind_param("ii", $tableSessionId, $branchId);
        $stmt->execute();
        $tableData = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$tableData) {
            throw new Exception(
                "This table cannot be closed. Customer must report Table Finished and Waiter must notify Counter first."
            );
        }

        $tableId = (int)$tableData["table_id"];
        $tableNumber = $tableData["table_number"];
        $waiterTaskId = (int)$tableData["waiter_task_id"];

        // Expire unpaid payments that have not entered Kitchen
        $stmt = $conn->prepare("
            UPDATE payments p
            INNER JOIN payment_orders po
                ON po.payment_id = p.id
               AND po.branch_id = p.branch_id
            INNER JOIN orders o
                ON o.id = po.order_id
               AND o.branch_id = po.branch_id
            SET p.status = 'EXPIRED'
            WHERE o.branch_id = ?
              AND o.table_session_id = ?
              AND p.status IN ('PENDING', 'PROCESSING')
              AND NOT EXISTS (
                  SELECT 1
                  FROM kitchen_tasks kt
                  WHERE kt.order_id = o.id
                    AND kt.branch_id = o.branch_id
                    AND kt.status IN ('WAITING', 'PREPARING', 'READY')
              )
        ");

        if (!$stmt) {
            throw new Exception("Unable to expire unpaid payments.");
        }

        $stmt->bind_param("ii", $branchId, $tableSessionId);
        $stmt->execute();
        $stmt->close();

        // Cancel orders that have not entered Kitchen
        $stmt = $conn->prepare("
            UPDATE orders o
            SET o.status = 'CANCELLED'
            WHERE o.branch_id = ?
              AND o.table_session_id = ?
              AND o.status NOT IN ('COMPLETED', 'CANCELLED')
              AND NOT EXISTS (
                  SELECT 1
                  FROM kitchen_tasks kt
                  WHERE kt.order_id = o.id
                    AND kt.branch_id = o.branch_id
                    AND kt.status IN ('WAITING', 'PREPARING', 'READY')
              )
        ");

        if (!$stmt) {
            throw new Exception("Unable to cancel unfinished orders.");
        }

        $stmt->bind_param("ii", $branchId, $tableSessionId);
        $stmt->execute();
        $cancelledOrders = $stmt->affected_rows;
        $stmt->close();

        // Cancel queues belonging to cancelled orders
        $stmt = $conn->prepare("
            UPDATE order_queue oq
            INNER JOIN orders o
                ON o.id = oq.order_id
               AND o.branch_id = oq.branch_id
            SET oq.queue_status = 'CANCELLED'
            WHERE o.branch_id = ?
              AND o.table_session_id = ?
              AND o.status = 'CANCELLED'
              AND oq.queue_status = 'WAITING'
              AND NOT EXISTS (
                  SELECT 1
                  FROM kitchen_tasks kt
                  WHERE kt.order_id = o.id
                    AND kt.branch_id = o.branch_id
                    AND kt.status IN ('WAITING', 'PREPARING', 'READY')
              )
        ");

        if (!$stmt) {
            throw new Exception("Unable to update cancelled order queues.");
        }

        $stmt->bind_param("ii", $branchId, $tableSessionId);
        $stmt->execute();
        $stmt->close();

        // Complete all customer sessions
        $stmt = $conn->prepare("
            UPDATE customer_sessions
            SET status = 'DONE',
                done_at = NOW()
            WHERE table_session_id = ?
              AND status = 'ACTIVE'
        ");

        if (!$stmt) {
            throw new Exception("Unable to complete customer sessions.");
        }

        $stmt->bind_param("i", $tableSessionId);
        $stmt->execute();
        $stmt->close();

        // Complete table session
        $stmt = $conn->prepare("
            UPDATE table_sessions
            SET status = 'COMPLETED',
                closed_at = NOW()
            WHERE id = ?
              AND branch_id = ?
              AND status = 'ACTIVE'
        ");

        if (!$stmt) {
            throw new Exception("Unable to complete Table Session.");
        }

        $stmt->bind_param("ii", $tableSessionId, $branchId);
        $stmt->execute();

        if ($stmt->affected_rows !== 1) {
            $stmt->close();
            throw new Exception("Table Session could not be closed.");
        }
        $stmt->close();

        // Make table available
        $stmt = $conn->prepare("
            UPDATE restaurant_tables
            SET status = 'AVAILABLE'
            WHERE id = ?
              AND branch_id = ?
        ");

        if (!$stmt) {
            throw new Exception("Unable to update table status.");
        }

        $stmt->bind_param("ii", $tableId, $branchId);
        $stmt->execute();
        $stmt->close();

        // Complete Waiter task
        $stmt = $conn->prepare("
            UPDATE waiter_tasks
            SET status = 'COMPLETED',
                completed_at = NOW()
            WHERE id = ?
              AND branch_id = ?
              AND status = 'WAITING_COUNTER'
        ");

        if (!$stmt) {
            throw new Exception("Unable to complete Waiter Task.");
        }

        $stmt->bind_param("ii", $waiterTaskId, $branchId);
        $stmt->execute();

        if ($stmt->affected_rows !== 1) {
            $stmt->close();
            throw new Exception("Waiter Task could not be completed.");
        }
        $stmt->close();

        $conn->commit();
        $transactionStarted = false;

        $_SESSION["counter_message"] = [
            "type" => "success",
            "text" => "Table " . $tableNumber .
                " Session closed successfully. " .
                $cancelledOrders .
                " order(s) cancelled because they had not entered Kitchen. " .
                "Kitchen orders and payment records were preserved."
        ];

    } catch (Throwable $e) {
        if ($transactionStarted) {
            $conn->rollback();
        }

        $_SESSION["counter_message"] = [
            "type" => "error",
            "text" => $e->getMessage()
        ];
    }

    header("Location: dashboard.php");
    exit;
}

// ============================================
// INITIAL DASHBOARD DATA
// ============================================

$flashMessage = $_SESSION["counter_message"] ?? null;
unset($_SESSION["counter_message"]);

$lastNotificationId = 0;
$unreadNotifications = 0;

$stmt = $conn->prepare("
    SELECT COUNT(*) AS total,
           COALESCE(MAX(id), 0) AS latest_id
    FROM notifications
    WHERE branch_id = ?
      AND user_id = ?
      AND is_read = 0
");

$stmt->bind_param("ii", $branchId, $userId);
$stmt->execute();
$data = $stmt->get_result()->fetch_assoc();
$unreadNotifications = (int)($data["total"] ?? 0);
$lastNotificationId = (int)($data["latest_id"] ?? 0);
$stmt->close();

// Pending Payments
$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM orders o
    INNER JOIN (
        SELECT po.order_id, MAX(p.id) AS latest_payment_id
        FROM payment_orders po
        INNER JOIN payments p
            ON p.id = po.payment_id
           AND p.branch_id = po.branch_id
        WHERE po.branch_id = ?
        GROUP BY po.order_id
    ) latest ON latest.order_id = o.id
    INNER JOIN payments p
        ON p.id = latest.latest_payment_id
    WHERE o.branch_id = ?
      AND o.status = 'AWAITING_PAYMENT'
      AND p.status = 'PENDING'
");

$stmt->bind_param("ii", $branchId, $branchId);
$stmt->execute();
$pendingPayments = (int)(
    $stmt->get_result()->fetch_assoc()["total"] ?? 0
);
$stmt->close();

// Rejected Orders
$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM orders o
    INNER JOIN (
        SELECT po.order_id, MAX(p.id) AS latest_payment_id
        FROM payment_orders po
        INNER JOIN payments p
            ON p.id = po.payment_id
           AND p.branch_id = po.branch_id
        WHERE po.branch_id = ?
        GROUP BY po.order_id
    ) latest ON latest.order_id = o.id
    INNER JOIN payments p
        ON p.id = latest.latest_payment_id
    WHERE o.branch_id = ?
      AND o.status = 'AWAITING_PAYMENT'
      AND p.status = 'REJECTED'
");

$stmt->bind_param("ii", $branchId, $branchId);
$stmt->execute();
$rejectedOrders = (int)(
    $stmt->get_result()->fetch_assoc()["total"] ?? 0
);
$stmt->close();

// Active Tables
$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM table_sessions
    WHERE branch_id = ?
      AND status = 'ACTIVE'
");

$stmt->bind_param("i", $branchId);
$stmt->execute();
$activeTables = (int)(
    $stmt->get_result()->fetch_assoc()["total"] ?? 0
);
$stmt->close();

// Total physical tables registered for this branch
$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM restaurant_tables
    WHERE branch_id = ?
");

$stmt->bind_param("i", $branchId);
$stmt->execute();
$totalTables = (int)(
    $stmt->get_result()->fetch_assoc()["total"] ?? 0
);
$stmt->close();

// Kitchen Orders
$today = date("Y-m-d");

$stmt = $conn->prepare("
    SELECT COUNT(DISTINCT kt.order_id) AS total
    FROM kitchen_tasks kt
    INNER JOIN orders o
        ON o.id = kt.order_id
       AND o.branch_id = kt.branch_id
    INNER JOIN order_queue oq
        ON oq.order_id = o.id
       AND oq.branch_id = o.branch_id
    WHERE kt.branch_id = ?
      AND kt.status IN ('WAITING', 'PREPARING', 'READY')
      AND oq.queue_sequence IS NOT NULL
      AND DATE(oq.created_at) = ?
");

$stmt->bind_param("is", $branchId, $today);
$stmt->execute();
$kitchenOrders = (int)(
    $stmt->get_result()->fetch_assoc()["total"] ?? 0
);
$stmt->close();

// Pending Overpayment Collections
$stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM overpayment_collections
    WHERE branch_id = ?
      AND status = 'PENDING'
");

$stmt->bind_param("i", $branchId);
$stmt->execute();
$pendingCollections = (int)(
    $stmt->get_result()->fetch_assoc()["total"] ?? 0
);
$stmt->close();

// Tables Waiting for Counter
$waitingTables = [];

$stmt = $conn->prepare("
    SELECT
        ts.id AS table_session_id,
        ts.table_id,
        rt.table_number,
        wt.id AS waiter_task_id,
        wt.created_at AS waiter_notified_at,
        u.name AS waiter_name,
        COUNT(DISTINCT cs.id) AS customer_count
    FROM waiter_tasks wt
    INNER JOIN table_sessions ts
        ON ts.id = wt.table_session_id
       AND ts.branch_id = wt.branch_id
    INNER JOIN restaurant_tables rt
        ON rt.id = ts.table_id
       AND rt.branch_id = ts.branch_id
    LEFT JOIN users u
        ON u.id = wt.waiter_id
    LEFT JOIN customer_sessions cs
        ON cs.table_session_id = ts.id
       AND cs.status = 'ACTIVE'
    WHERE wt.branch_id = ?
      AND wt.task_type = 'CLEAN'
      AND wt.status = 'WAITING_COUNTER'
      AND ts.status = 'ACTIVE'
    GROUP BY
        ts.id, ts.table_id, rt.table_number,
        wt.id, wt.created_at, u.name
    ORDER BY wt.created_at ASC
");

$stmt->bind_param("i", $branchId);
$stmt->execute();
$result = $stmt->get_result();

while ($row = $result->fetch_assoc()) {
    // Convert Waiter notification time from UTC to Yangon time
    $row["waiter_notified_at"] = yangonTime(
        $row["waiter_notified_at"]
    );

    $waitingTables[] = $row;
}
$stmt->close();

?>

<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Counter Dashboard</title>

<style>
* {
    box-sizing: border-box;
    margin: 0;
    padding: 0;
    font-family: Arial, sans-serif;
}

body {
    background: #f4f6f9;
    color: #222;
}

.header {
    background: #202b3c;
    color: white;
    padding: 22px 35px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 15px;
}

.header h2 {
    margin-bottom: 6px;
}

.header p {
    color: #cbd5e1;
    font-size: 14px;
}

.header-actions {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}

.logout {
    background: #dc3545;
    color: white;
    padding: 10px 18px;
    text-decoration: none;
    border-radius: 6px;
}

.sound-button {
    background: #167a45;
    color: white;
    padding: 10px 16px;
    border: none;
    border-radius: 6px;
    cursor: pointer;
    font-weight: bold;
}

.sound-button.disabled {
    background: #64748b;
}

.container {
    max-width: 1200px;
    margin: 30px auto;
    padding: 0 20px;
}

.welcome {
    margin-bottom: 25px;
}

.welcome h2 {
    margin-bottom: 8px;
}

.welcome p {
    color: #666;
}

.notification-info {
    background: white;
    padding: 15px 18px;
    border-radius: 8px;
    margin-bottom: 22px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.05);
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}

.notification-count {
    background: #dc3545;
    color: white;
    padding: 5px 12px;
    border-radius: 20px;
    font-size: 13px;
    font-weight: bold;
}

.cards {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
    gap: 20px;
}

.card {
    display: block;
    background: white;
    padding: 25px;
    border-radius: 10px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.06);
    border-left: 5px solid #2563eb;
    color: inherit;
    text-decoration: none;
}

.card h3 {
    color: #666;
    font-size: 15px;
    margin-bottom: 15px;
}

.number {
    font-size: 32px;
    font-weight: bold;
}

.blue { border-left-color: #2563eb; }
.orange { border-left-color: #f59e0b; }
.green { border-left-color: #16a34a; }
.purple { border-left-color: #9333ea; }
.red { border-left-color: #dc3545; }
.teal { border-left-color: #0d9488; }

.clickable-card {
    cursor: pointer;
    transition: 0.2s ease;
}

.clickable-card:hover {
    transform: translateY(-5px);
    box-shadow: 0 7px 20px rgba(0,0,0,0.12);
}

.card-hint {
    display: block;
    margin-top: 13px;
    font-size: 12px;
    color: #2563eb;
    font-weight: 600;
}

.red .card-hint { color: #dc3545; }
.teal .card-hint { color: #0d9488; }

.info,
.table-section {
    background: white;
    padding: 22px;
    border-radius: 10px;
    margin-top: 30px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.05);
}

.info h3 {
    margin-bottom: 12px;
}

.info p {
    color: #666;
    line-height: 1.7;
    margin-bottom: 8px;
}

.empty-tables {
    padding: 20px;
    text-align: center;
    color: #64748b;
    background: #f8fafc;
    border-radius: 8px;
    line-height: 1.7;
}

.section-heading {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
    margin-bottom: 18px;
}

.waiting-count {
    background: #fff3cd;
    color: #856404;
    padding: 6px 12px;
    border-radius: 20px;
    font-size: 13px;
    font-weight: bold;
}

.table-list {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
    width: 100%;
}

.table-item {
    border: 1px solid #e5e7eb;
    border-left: 4px solid #0d9488;
    border-radius: 8px;
    padding: 12px;
    background: #fff;
    min-width: 0;
    box-sizing: border-box;
}

.table-item h4 {
    font-size: 15px;
    margin: 0 0 9px;
}

.table-item p {
    font-size: 12px;
    line-height: 1.5;
    margin: 0 0 6px;
    overflow-wrap: anywhere;
}

.table-section {
    padding: 15px;
    margin-top: 18px;
}

.ready-status {
    font-size: 11px;
    padding: 4px 7px;
    margin: 5px 0 9px;
}

.close-button {
    width: 100%;
    padding: 9px 8px;
    font-size: 12px;
    border-radius: 6px;
}

/* Tablet - တစ်တန်း ၂ ခု */
@media (max-width: 1000px) {
    .table-list {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

/* Mobile - တစ်တန်း ၁ ခု */
@media (max-width: 600px) {
    .table-list {
        grid-template-columns: 1fr;
    }
}

.table-item h4 {
    font-size: 19px;
    margin-bottom: 12px;
}

.table-item p {
    color: #555;
    font-size: 14px;
    margin-bottom: 8px;
}

.ready-status {
    display: inline-block;
    background: #d1fae5;
    color: #065f46;
    padding: 5px 10px;
    border-radius: 20px;
    font-size: 12px;
    font-weight: bold;
    margin: 5px 0 14px;
}

.close-form {
    margin-top: 8px;
}

.close-button {
    width: 100%;
    border: none;
    background: #dc3545;
    color: white;
    padding: 11px 14px;
    border-radius: 6px;
    font-weight: bold;
    cursor: pointer;
    font-size: 14px;
}

.close-button:hover {
    background: #b91c1c;
}

.alert {
    padding: 14px 18px;
    border-radius: 8px;
    margin-bottom: 20px;
    line-height: 1.6;
}

.alert.success {
    background: #d1fae5;
    color: #065f46;
    border: 1px solid #a7f3d0;
}

.alert.error {
    background: #fee2e2;
    color: #991b1b;
    border: 1px solid #fecaca;
}

.refresh {
    display: inline-block;
    margin-top: 20px;
    padding: 10px 18px;
    background: #2563eb;
    color: white;
    text-decoration: none;
    border-radius: 6px;
}

@media (max-width: 600px) {
    .header {
        padding: 18px;
    }

    .container {
        margin-top: 20px;
    }

    .cards,
    .table-list {
        grid-template-columns: 1fr;
    }
}
</style>
</head>

<body>

<header class="header">
    <div>
        <h2>Restaurant Counter</h2>
        <p>Counter Management System</p>
    </div>

    <div class="header-actions">
        <button
            type="button"
            id="soundToggle"
            class="sound-button disabled"
        >
            🔇 Enable Notification Sound
        </button>

        <a href="../auth/logout.php" class="logout">Logout</a>
    </div>
</header>

<main class="container">

    <div class="welcome">
        <h2>Welcome, <?= e($staffName) ?>!</h2>
        <p>Here is your restaurant counter overview.</p>
    </div>

    <?php if ($flashMessage): ?>
        <div class="alert <?= e($flashMessage["type"]) ?>">
            <?= e($flashMessage["text"]) ?>
        </div>
    <?php endif; ?>

    <!-- Notification count only. Click to open unread messages. -->
    <div class="notification-info">
        <div>
            <strong>Notifications</strong>
            <p style="color:#666; margin-top:5px; font-size:13px;">
                Click Unread to view your unread messages.
            </p>
        </div>

        <a
            href="notifications.php?filter=unread"
            class="notification-count"
            id="notificationCount"
            style="text-decoration:none; display:inline-block;"
        >
            <?= $unreadNotifications ?> Unread
        </a>
    </div>

    <div class="cards">

        <a href="pending_payments.php" class="card orange clickable-card">
            <h3>Pending Payments</h3>
            <div class="number" id="pendingPaymentsCount">
                <?= $pendingPayments ?>
            </div>
            <span class="card-hint">View and verify payments →</span>
        </a>

        <a href="rejected_orders.php" class="card red clickable-card">
            <h3>Rejected Orders</h3>
            <div class="number" id="rejectedOrdersCount">
                <?= $rejectedOrders ?>
            </div>
            <span class="card-hint">View rejected orders →</span>
        </a>

        <div class="card green">
            <h3>Active Table Sessions</h3>
            <div class="number" id="activeTablesCount">
                <?= $activeTables ?>/<?= $totalTables ?>
            </div>
        </div>

        <a href="kitchen_orders.php" class="card purple clickable-card">
            <h3>Orders in Kitchen Process</h3>
            <div class="number" id="kitchenOrdersCount">
                <?= $kitchenOrders ?>
            </div>
            <span class="card-hint">View Kitchen Orders →</span>
        </a>

        <a href="overpayment_collections.php" class="card teal clickable-card">
            <h3>Overpayment Collection</h3>
            <div class="number" id="pendingCollectionsCount">
                <?= $pendingCollections ?>
            </div>
            <span class="card-hint">View pending extra amounts →</span>
        </a>

    </div>

    <section class="table-section">
        <div class="section-heading">
            <h3>Tables Waiting for Counter Check</h3>

            <span class="waiting-count" id="waitingTablesCount">
                <?= count($waitingTables) ?> Table(s)
            </span>
        </div>

        <?php if (empty($waitingTables)): ?>
            <div class="empty-tables">
                <strong>No tables are waiting for Counter check.</strong>
                <p>
                    When a customer reports Table Finished and
                    the Waiter checks the table, it will appear here.
                </p>
            </div>
        <?php else: ?>
            <div class="table-list">
                <?php foreach ($waitingTables as $table): ?>
                    <div class="table-item">
                        <h4>Table <?= e($table["table_number"]) ?></h4>

                        <p>
                            <strong>Active Customers:</strong>
                            <?= (int)$table["customer_count"] ?>
                        </p>

                        <p>
                            <strong>Waiter:</strong>
                            <?= e($table["waiter_name"] ?? "Waiter") ?>
                        </p>

                        <p>
                            <strong>Waiter Notified:</strong>
                            <?= e($table["waiter_notified_at"]) ?>
                        </p>

                        <span class="ready-status">
                            Waiting for Counter Final Check
                        </span>

                        <form
                            method="POST"
                            action="dashboard.php"
                            class="close-form"
                            onsubmit="return confirm('Have you checked this table and confirmed that all customers have finished? Close this Table Session?');"
                        >
                            <input type="hidden" name="action" value="close_table_session">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                            <input type="hidden" name="table_session_id" value="<?= (int)$table["table_session_id"] ?>">

                            <button type="submit" class="close-button">
                                Close Table Session
                            </button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

</main>

<script>

let soundEnabled = false;
let audioContext = null;
let lastNotificationId = <?= (int)$lastNotificationId ?>;

const soundButton = document.getElementById("soundToggle");
const notificationCount = document.getElementById("notificationCount");

soundButton.addEventListener("click", async function () {
    try {
        if (!audioContext) {
            audioContext = new (
                window.AudioContext || window.webkitAudioContext
            )();
        }

        if (audioContext.state === "suspended") {
            await audioContext.resume();
        }

        soundEnabled = !soundEnabled;

        if (soundEnabled) {
            soundButton.textContent = "🔔 Notification Sound: ON";
            soundButton.classList.remove("disabled");
            playNotificationSound();
        } else {
            soundButton.textContent = "🔇 Enable Notification Sound";
            soundButton.classList.add("disabled");
        }
    } catch (error) {
        alert("Your browser does not support notification sound.");
    }
});

function playNotificationSound() {
    if (!soundEnabled || !audioContext) {
        return;
    }

    function ringBell(startTime) {
        const frequencies = [
            { frequency: 880, volume: 0.45 },
            { frequency: 1760, volume: 0.22 },
            { frequency: 2640, volume: 0.12 },
            { frequency: 3520, volume: 0.06 }
        ];

        frequencies.forEach(function (bell) {
            const oscillator = audioContext.createOscillator();
            const gainNode = audioContext.createGain();

            oscillator.type = "sine";
            oscillator.frequency.setValueAtTime(
                bell.frequency,
                startTime
            );

            gainNode.gain.setValueAtTime(0.001, startTime);
            gainNode.gain.exponentialRampToValueAtTime(
                bell.volume,
                startTime + 0.008
            );
            gainNode.gain.exponentialRampToValueAtTime(
                0.001,
                startTime + 0.9
            );

            oscillator.connect(gainNode);
            gainNode.connect(audioContext.destination);

            oscillator.start(startTime);
            oscillator.stop(startTime + 0.95);
        });
    }

    const now = audioContext.currentTime;
    ringBell(now);
    ringBell(now + 0.28);
}

// ============================================
// UPDATE DASHBOARD WITHOUT FULL PAGE RELOAD
// ============================================

let dashboardRequestRunning = false;

async function updateDashboard() {
    if (dashboardRequestRunning) {
        return;
    }

    dashboardRequestRunning = true;

    try {
        const response = await fetch(
            "dashboard.php?dashboard_data=1",
            {
                method: "GET",
                cache: "no-store",
                headers: {
                    "X-Requested-With": "XMLHttpRequest"
                }
            }
        );

        if (!response.ok) {
            return;
        }

        const data = await response.json();

        if (!data.success) {
            return;
        }

        // Update all dashboard counters
        document.getElementById("pendingPaymentsCount").textContent =
            data.pending_payments;

        document.getElementById("rejectedOrdersCount").textContent =
            data.rejected_orders;

        document.getElementById("activeTablesCount").textContent =
            data.active_tables + "/" + data.total_tables;

        document.getElementById("kitchenOrdersCount").textContent =
            data.kitchen_orders;

        document.getElementById("pendingCollectionsCount").textContent =
            data.pending_collections;

        document.getElementById("waitingTablesCount").textContent =
            data.waiting_tables + " Table(s)";

        // Update notification unread count
        notificationCount.textContent =
            data.notification_count + " Unread";

        // Play sound ONLY when a new notification ID appears
        const currentLatestId =
            Number(data.latest_notification_id);

        if (currentLatestId > lastNotificationId) {
            lastNotificationId = currentLatestId;

            if (soundEnabled) {
                playNotificationSound();
            }
        }

    } catch (error) {
        console.error("Dashboard update failed:", error);
    } finally {
        dashboardRequestRunning = false;
    }
}

// Check every 5 seconds.
// This does not reload the page.
updateDashboard();
setInterval(updateDashboard, 5000);

</script>

</body>
</html>

<?php
$conn->close();
?>
