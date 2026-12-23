
<?php
session_start();

require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

// ==========================================
// 1. STAFF ROLE CHECK
// ==========================================

$role = strtoupper(trim($_SESSION["role"] ?? ""));

if (!in_array($role, ["COUNTER", "ADMIN"], true)) {
    http_response_code(403);
    exit("Access Denied.");
}

$branchId = 1;

// Staff ID is optional until the exact login session key is confirmed
$staffId = $_SESSION["user_id"] ?? null;

if ($staffId !== null) {
    $staffId = (int)$staffId;

    if ($staffId <= 0) {
        $staffId = null;
    }
}

// ==========================================
// 2. CSRF PROTECTION
// ==========================================

if (empty($_SESSION["csrf_payment"])) {
    $_SESSION["csrf_payment"] = bin2hex(random_bytes(32));
}

function e($value): string
{
    return htmlspecialchars(
        (string)($value ?? ""),
        ENT_QUOTES,
        "UTF-8"
    );
}

// ==========================================
// 3. FIFO RELEASE FUNCTION
// ==========================================

function releaseFifoOrders(mysqli $conn, int $branchId): int
{
    $releasedCount = 0;

    $sql = "
        SELECT
            oq.id AS queue_id,
            oq.order_id,
            o.status AS order_status
        FROM order_queue oq
        INNER JOIN orders o
            ON o.id = oq.order_id
            AND o.branch_id = oq.branch_id
        WHERE oq.branch_id = ?
          AND oq.queue_status = 'WAITING'
        ORDER BY oq.queue_sequence ASC, oq.id ASC
        FOR UPDATE
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("i", $branchId);
    $stmt->execute();

    $result = $stmt->get_result();
    $waitingOrders = [];

    while ($row = $result->fetch_assoc()) {
        $waitingOrders[] = $row;
    }

    $stmt->close();

    foreach ($waitingOrders as $queue) {

        $queueId = (int)$queue["queue_id"];
        $orderId = (int)$queue["order_id"];
        $orderStatus = $queue["order_status"];

        if ($orderStatus === "CANCELLED") {

            $update = $conn->prepare("
                UPDATE order_queue
                SET queue_status = 'CANCELLED'
                WHERE id = ?
                  AND branch_id = ?
            ");

            $update->bind_param("ii", $queueId, $branchId);
            $update->execute();
            $update->close();

            continue;
        }

        if (!in_array(
            $orderStatus,
            ["AWAITING_PAYMENT", "PAID_QUEUED"],
            true
        )) {
            break;
        }

        // Check latest payment attempt only
        $check = $conn->prepare("
            SELECT p.id, p.status
            FROM payment_orders po
            INNER JOIN payments p
                ON p.id = po.payment_id
                AND p.branch_id = po.branch_id
            WHERE po.order_id = ?
              AND po.branch_id = ?
            ORDER BY p.created_at DESC, p.id DESC
            LIMIT 1
        ");

        $check->bind_param("ii", $orderId, $branchId);
        $check->execute();

        $latestPayment = $check->get_result()->fetch_assoc();
        $check->close();

        // Stop FIFO if latest payment is not PAID
        if (
            !$latestPayment ||
            $latestPayment["status"] !== "PAID"
        ) {
            break;
        }

        // Update order status
        if ($orderStatus === "AWAITING_PAYMENT") {

            $updateOrder = $conn->prepare("
                UPDATE orders
                SET status = 'PAID_QUEUED'
                WHERE id = ?
                  AND branch_id = ?
                  AND status = 'AWAITING_PAYMENT'
            ");

            $updateOrder->bind_param(
                "ii",
                $orderId,
                $branchId
            );

            $updateOrder->execute();
            $updateOrder->close();
        }

        // Release queue
        $updateQueue = $conn->prepare("
            UPDATE order_queue
            SET queue_status = 'RELEASED',
                released_at = NOW()
            WHERE id = ?
              AND branch_id = ?
              AND queue_status = 'WAITING'
        ");

        $updateQueue->bind_param(
            "ii",
            $queueId,
            $branchId
        );

        $updateQueue->execute();
        $updateQueue->close();

        // Create Kitchen task if it does not exist
        $insertTask = $conn->prepare("
            INSERT INTO kitchen_tasks (
                branch_id,
                order_id,
                status
            )
            SELECT ?, ?, 'WAITING'
            WHERE NOT EXISTS (
                SELECT 1
                FROM kitchen_tasks
                WHERE branch_id = ?
                  AND order_id = ?
            )
        ");

        $insertTask->bind_param(
            "iiii",
            $branchId,
            $orderId,
            $branchId,
            $orderId
        );

        $insertTask->execute();
        $insertTask->close();

        $releasedCount++;
    }

    return $releasedCount;
}

// ==========================================
// 4. PROCESS POST REQUEST
// ==========================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $action = $_POST["action"] ?? "";

    $paymentId = filter_input(
        INPUT_POST,
        "payment_id",
        FILTER_VALIDATE_INT
    );

    $csrf = $_POST["csrf_token"] ?? "";

    if (
        !hash_equals($_SESSION["csrf_payment"], $csrf) ||
        !$paymentId ||
        $paymentId <= 0 ||
        !in_array($action, ["confirm", "reject"], true)
    ) {
        $_SESSION["payment_message"] = [
            "type" => "error",
            "text" => "Invalid request. Please try again."
        ];

        header("Location: payment_verification.php");
        exit;
    }

    try {

        $conn->begin_transaction();

        // Lock branch for FIFO serialization
        $branchLock = $conn->prepare("
            SELECT id
            FROM branches
            WHERE id = ?
            FOR UPDATE
        ");

        $branchLock->bind_param("i", $branchId);
        $branchLock->execute();

        if (!$branchLock->get_result()->fetch_assoc()) {
            throw new Exception("Restaurant branch not found.");
        }

        $branchLock->close();

        // Lock payment
        $paymentStmt = $conn->prepare("
            SELECT id, status, amount
            FROM payments
            WHERE id = ?
              AND branch_id = ?
            FOR UPDATE
        ");

        $paymentStmt->bind_param(
            "ii",
            $paymentId,
            $branchId
        );

        $paymentStmt->execute();

        $payment = $paymentStmt->get_result()->fetch_assoc();
        $paymentStmt->close();

        if (!$payment) {
            throw new Exception("Payment not found.");
        }

        if ($payment["status"] !== "PENDING") {
            throw new Exception(
                "This payment has already been processed."
            );
        }

        // Find linked order
        $orderStmt = $conn->prepare("
            SELECT
                o.id AS order_id,
                o.order_number,
                o.status AS order_status
            FROM payment_orders po
            INNER JOIN orders o
                ON o.id = po.order_id
                AND o.branch_id = po.branch_id
            WHERE po.payment_id = ?
              AND po.branch_id = ?
            FOR UPDATE
        ");

        $orderStmt->bind_param(
            "ii",
            $paymentId,
            $branchId
        );

        $orderStmt->execute();

        $orderResult = $orderStmt->get_result();
        $linkedOrders = [];

        while ($row = $orderResult->fetch_assoc()) {
            $linkedOrders[] = $row;
        }

        $orderStmt->close();

        if (count($linkedOrders) !== 1) {
            throw new Exception(
                "Payment must be linked to exactly one order."
            );
        }

        $order = $linkedOrders[0];

        $orderId = (int)$order["order_id"];
        $orderNumber = $order["order_number"];

        if (!in_array(
            $order["order_status"],
            ["AWAITING_PAYMENT", "PAID_QUEUED"],
            true
        )) {
            throw new Exception(
                "This order cannot be processed."
            );
        }

        // Verify latest payment attempt
        $latestStmt = $conn->prepare("
            SELECT p.id
            FROM payment_orders po
            INNER JOIN payments p
                ON p.id = po.payment_id
                AND p.branch_id = po.branch_id
            WHERE po.order_id = ?
              AND po.branch_id = ?
            ORDER BY p.created_at DESC, p.id DESC
            LIMIT 1
        ");

        $latestStmt->bind_param(
            "ii",
            $orderId,
            $branchId
        );

        $latestStmt->execute();

        $latest = $latestStmt->get_result()->fetch_assoc();
        $latestStmt->close();

        if (
            !$latest ||
            (int)$latest["id"] !== $paymentId
        ) {
            throw new Exception(
                "This is not the latest payment attempt."
            );
        }

        // ======================================
        // 5. CONFIRM PAYMENT
        // ======================================

        if ($action === "confirm") {

            $updatePayment = $conn->prepare("
                UPDATE payments
                SET status = 'PAID',
                    rejection_reason = NULL,
                    rejection_message = NULL,
                    rejected_at = NULL,
                    rejected_by = NULL,
                    verified_at = NOW()
                WHERE id = ?
                  AND branch_id = ?
                  AND status = 'PENDING'
            ");

            $updatePayment->bind_param(
                "ii",
                $paymentId,
                $branchId
            );

            $updatePayment->execute();

            if ($updatePayment->affected_rows !== 1) {
                throw new Exception(
                    "Payment confirmation failed."
                );
            }

            $updatePayment->close();

            $released = releaseFifoOrders(
                $conn,
                $branchId
            );

            $message =
                "Payment confirmed. "
                . $released
                . " order(s) released to Kitchen.";

        } else {

            // ==================================
            // 6. REJECT PAYMENT WITH REASON
            // ==================================

            $reason = $_POST["rejection_reason"] ?? "";

            $allowedReasons = [
                "UNDERPAID",
                "WRONG_SCREENSHOT",
                "OVERPAID"
            ];

            if (!in_array($reason, $allowedReasons, true)) {
                throw new Exception(
                    "Please select a valid rejection reason."
                );
            }

            // ==================================
            // 7. OVERPAID
            // ==================================

            if ($reason === "OVERPAID") {

                $overpaidAmount = filter_var(
                    $_POST["overpaid_amount"] ?? null,
                    FILTER_VALIDATE_FLOAT
                );

                if (
                    $overpaidAmount === false ||
                    $overpaidAmount <= 0
                ) {
                    throw new Exception(
                        "Please enter a valid overpaid amount."
                    );
                }

                $customerMessage =
                    "Your order " . $orderNumber
                    . " has an excess payment of "
                    . number_format($overpaidAmount, 2)
                    . " MMK. Please visit the restaurant counter "
                    . "and show your Order ID to collect the "
                    . "excess amount. You do not need to upload "
                    . "another screenshot.";

                // Payment is PAID because money was received
                $updatePayment = $conn->prepare("
                    UPDATE payments
                    SET status = 'PAID',
                        rejection_reason = 'OVERPAID',
                        rejection_message = ?,
                        verified_at = NOW()
                    WHERE id = ?
                      AND branch_id = ?
                      AND status = 'PENDING'
                ");

                $updatePayment->bind_param(
                    "sii",
                    $customerMessage,
                    $paymentId,
                    $branchId
                );

                $updatePayment->execute();

                if ($updatePayment->affected_rows !== 1) {
                    throw new Exception(
                        "Overpayment processing failed."
                    );
                }

                $updatePayment->close();

                // Save overpayment collection
                $insertCollection = $conn->prepare("
                    INSERT INTO overpayment_collections (
                        branch_id,
                        order_id,
                        payment_id,
                        overpaid_amount,
                        status,
                        recorded_by,
                        customer_message
                    )
                    VALUES (?, ?, ?, ?, 'PENDING', ?, ?)
                ");

                $insertCollection->bind_param(
                    "iiidis",
                    $branchId,
                    $orderId,
                    $paymentId,
                    $overpaidAmount,
                    $staffId,
                    $customerMessage
                );

                $insertCollection->execute();
                $insertCollection->close();

                // Release FIFO
                $released = releaseFifoOrders(
                    $conn,
                    $branchId
                );

                $message =
                    "Overpayment recorded successfully. "
                    . number_format($overpaidAmount, 2)
                    . " MMK saved for collection. "
                    . $released
                    . " order(s) released to Kitchen.";

            } else {

                // ==================================
                // 8. UNDERPAID / WRONG SCREENSHOT
                // ==================================

                if ($reason === "UNDERPAID") {

                    $customerMessage =
                        "Your payment amount does not match "
                        . "the required order amount. Please "
                        . "transfer the remaining amount and "
                        . "upload a new payment screenshot "
                        . "for the same order.";

                } else {

                    $customerMessage =
                        "The uploaded payment screenshot is "
                        . "incorrect or unrelated. Please "
                        . "upload the correct payment screenshot "
                        . "for the same order.";
                }

                // Only fail this payment attempt.
                // Keep the order and queue active.
                $updatePayment = $conn->prepare("
                    UPDATE payments
                    SET status = 'FAILED',
                        rejection_reason = ?,
                        rejection_message = ?,
                        rejected_at = NOW(),
                        rejected_by = ?
                    WHERE id = ?
                      AND branch_id = ?
                      AND status = 'PENDING'
                ");

                $updatePayment->bind_param(
                    "ssiii",
                    $reason,
                    $customerMessage,
                    $staffId,
                    $paymentId,
                    $branchId
                );

                $updatePayment->execute();

                if ($updatePayment->affected_rows !== 1) {
                    throw new Exception(
                        "Payment rejection failed."
                    );
                }

                $updatePayment->close();

                $message =
                    "Payment rejected. The order remains active. "
                    . "Customer can submit a new screenshot "
                    . "for the same order.";
            }
        }

        $conn->commit();

        $_SESSION["payment_message"] = [
            "type" => "success",
            "text" => $message
        ];

    } catch (Throwable $error) {

        $conn->rollback();

        error_log(
            "Payment verification error: "
            . $error->getMessage()
        );

        $_SESSION["payment_message"] = [
            "type" => "error",
            "text" => $error->getMessage()
        ];
    }

    header("Location: payment_verification.php");
    exit;
}

// ==========================================
// 9. FLASH MESSAGE
// ==========================================

$flash = $_SESSION["payment_message"] ?? null;
unset($_SESSION["payment_message"]);

// ==========================================
// 10. LOAD LATEST PENDING PAYMENTS
// ==========================================

$sql = "
    SELECT
        p.id AS payment_id,
        p.provider,
        p.amount,
        p.currency,
        p.screenshot_path,
        p.created_at AS payment_created_at,

        o.id AS order_id,
        o.order_number,
        o.total_quantity,
        o.total_amount,
        o.status AS order_status,

        rt.table_number,
        cs.customer_number

    FROM payments p

    INNER JOIN payment_orders po
        ON po.payment_id = p.id
        AND po.branch_id = p.branch_id

    INNER JOIN orders o
        ON o.id = po.order_id
        AND o.branch_id = p.branch_id

    LEFT JOIN table_sessions ts
        ON ts.id = p.table_session_id

    LEFT JOIN restaurant_tables rt
        ON rt.id = ts.table_id
        AND rt.branch_id = p.branch_id

    LEFT JOIN customer_sessions cs
        ON cs.id = o.customer_session_id

    WHERE p.branch_id = ?
      AND p.status = 'PENDING'

      AND NOT EXISTS (
          SELECT 1
          FROM payment_orders po2
          INNER JOIN payments p2
              ON p2.id = po2.payment_id
              AND p2.branch_id = po2.branch_id
          WHERE po2.order_id = po.order_id
            AND po2.branch_id = po.branch_id
            AND (
                p2.created_at > p.created_at
                OR (
                    p2.created_at = p.created_at
                    AND p2.id > p.id
                )
            )
      )

    ORDER BY p.created_at ASC, p.id ASC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database query error: " . e($conn->error));
}

$stmt->bind_param("i", $branchId);
$stmt->execute();

$result = $stmt->get_result();
$payments = [];

while ($row = $result->fetch_assoc()) {
    $payments[] = $row;
}

$stmt->close();
?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Payment Verification</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    padding: 25px;
    font-family: Arial, sans-serif;
    background: #f4f6f9;
    color: #222;
}

.container {
    max-width: 1200px;
    margin: auto;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
    margin-bottom: 22px;
}

.back-btn {
    padding: 10px 16px;
    background: #333;
    color: white;
    text-decoration: none;
    border-radius: 6px;
}

.summary,
.payment-card {
    background: white;
    padding: 22px;
    border-radius: 10px;
    margin-bottom: 20px;
    box-shadow: 0 2px 8px rgba(0,0,0,.06);
}

.summary strong {
    display: block;
    font-size: 30px;
    color: #d97706;
}

.payment-details {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
    gap: 14px;
    margin: 20px 0;
}

.detail {
    padding: 13px;
    background: #f8fafc;
    border-radius: 7px;
}

.detail small {
    display: block;
    color: #666;
    margin-bottom: 7px;
}

.detail strong {
    overflow-wrap: anywhere;
}

.status {
    display: inline-block;
    background: #fff3cd;
    color: #856404;
    padding: 7px 13px;
    border-radius: 20px;
    font-size: 13px;
    font-weight: bold;
}

.view-btn,
.confirm-btn,
.reject-btn {
    display: inline-block;
    border: 0;
    padding: 11px 17px;
    border-radius: 6px;
    color: white;
    text-decoration: none;
    font-weight: bold;
    cursor: pointer;
    font-size: 14px;
}

.view-btn {
    background: #2563eb;
}

.confirm-btn {
    background: #15803d;
}

.reject-btn {
    background: #dc2626;
}

.actions {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 20px;
    align-items: flex-start;
}

.flash {
    padding: 14px;
    border-radius: 7px;
    margin-bottom: 20px;
}

.flash.success {
    background: #dcfce7;
    color: #166534;
}

.flash.error {
    background: #fee2e2;
    color: #991b1b;
}

.empty {
    background: white;
    padding: 45px 20px;
    text-align: center;
    border-radius: 10px;
    color: #666;
}

.reject-form {
    width: 100%;
    max-width: 420px;
    padding: 16px;
    background: #fff7f7;
    border: 1px solid #fecaca;
    border-radius: 8px;
}

.reject-form label {
    display: block;
    margin: 12px 0 6px;
    font-weight: bold;
    font-size: 14px;
}

.reject-form select,
.reject-form input {
    width: 100%;
    padding: 11px;
    border: 1px solid #ccc;
    border-radius: 6px;
    font-size: 14px;
}

.overpaid-field {
    display: none;
}

.help-text {
    color: #666;
    font-size: 12px;
    line-height: 1.5;
    margin-top: 6px;
}

@media(max-width:600px) {

    body {
        padding: 12px;
    }

    .payment-card {
        padding: 15px;
    }
}

</style>

</head>

<body>

<div class="container">

    <div class="header">

        <h1>Payment Verification</h1>

        <a class="back-btn" href="dashboard.php">
            ← Back to Dashboard
        </a>

    </div>

    <?php if ($flash): ?>

        <div class="flash <?php echo e($flash["type"]); ?>">
            <?php echo e($flash["text"]); ?>
        </div>

    <?php endif; ?>

    <div class="summary">

        Pending Payments

        <strong><?php echo count($payments); ?></strong>

    </div>

    <?php if (empty($payments)): ?>

        <div class="empty">

            <h2>No Pending Payments</h2>

            <p>
                There are currently no payments waiting for verification.
            </p>

        </div>

    <?php else: ?>

        <?php foreach ($payments as $payment): ?>

            <div class="payment-card">

                <div class="header">

                    <h2>
                        <?php echo e($payment["order_number"]); ?>
                    </h2>

                    <span class="status">PENDING</span>

                </div>

                <div class="payment-details">

                    <div class="detail">
                        <small>Order ID</small>
                        <strong>
                            #<?php echo (int)$payment["order_id"]; ?>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Table Number</small>
                        <strong>
                            <?php echo e($payment["table_number"] ?? "Unknown"); ?>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Customer Number</small>
                        <strong>
                            <?php echo e($payment["customer_number"] ?? "Unknown"); ?>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Payment Method</small>
                        <strong>
                            <?php echo e($payment["provider"]); ?>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Payment Amount</small>
                        <strong>
                            <?php
                            echo number_format(
                                (float)$payment["amount"],
                                2
                            );
                            ?>
                            <?php echo e($payment["currency"]); ?>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Total Items</small>
                        <strong>
                            <?php echo e($payment["total_quantity"]); ?>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Order Total</small>
                        <strong>
                            <?php
                            echo number_format(
                                (float)$payment["total_amount"],
                                2
                            );
                            ?>
                            MMK
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Order Status</small>
                        <strong>
                            <?php echo e($payment["order_status"]); ?>
                        </strong>
                    </div>

                    <div class="detail">
                        <small>Submitted At</small>
                        <strong>
                            <?php echo e($payment["payment_created_at"]); ?>
                        </strong>
                    </div>

                </div>

                <div>

                    <strong>Customer Payment Screenshot</strong>

                    <br><br>

                    <?php if (!empty($payment["screenshot_path"])): ?>

                        <a
                            class="view-btn"
                            href="payment_screenshot.php?id=<?php echo (int)$payment["payment_id"]; ?>"
                            target="_blank"
                            rel="noopener"
                        >
                            View Payment Screenshot
                        </a>

                    <?php else: ?>

                        <p>No screenshot found for this payment.</p>

                    <?php endif; ?>

                </div>

                <div class="actions">

                    <!-- CONFIRM PAYMENT -->

                    <form
                        method="POST"
                        onsubmit="return confirm('Have you checked your actual payment account and received the money?');"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?php echo e($_SESSION["csrf_payment"]); ?>"
                        >

                        <input
                            type="hidden"
                            name="payment_id"
                            value="<?php echo (int)$payment["payment_id"]; ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="confirm"
                        >

                        <button
                            type="submit"
                            class="confirm-btn"
                        >
                            Confirm Payment
                        </button>

                    </form>

                    <!-- REJECT PAYMENT -->

                    <form
                        method="POST"
                        class="reject-form"
                        onsubmit="return confirmReject(this);"
                    >

                        <input
                            type="hidden"
                            name="csrf_token"
                            value="<?php echo e($_SESSION["csrf_payment"]); ?>"
                        >

                        <input
                            type="hidden"
                            name="payment_id"
                            value="<?php echo (int)$payment["payment_id"]; ?>"
                        >

                        <input
                            type="hidden"
                            name="action"
                            value="reject"
                        >

                        <label>Select Rejection Reason</label>

                        <select
                            name="rejection_reason"
                            class="reason-select"
                            required
                            onchange="toggleOverpaidField(this)"
                        >

                            <option value="">
                                -- Select Reason --
                            </option>

                            <option value="UNDERPAID">
                                Underpaid - Insufficient Amount
                            </option>

                            <option value="WRONG_SCREENSHOT">
                                Wrong Screenshot
                            </option>

                            <option value="OVERPAID">
                                Overpaid - Excess Amount
                            </option>

                        </select>

                        <div class="overpaid-field">

                            <label>Overpaid Amount (MMK)</label>

                            <input
                                type="number"
                                name="overpaid_amount"
                                min="0.01"
                                step="0.01"
                                placeholder="Enter excess amount"
                            >

                            <p class="help-text">
                                Enter only the extra amount received,
                                not the total payment amount.
                                Customer will collect this money at
                                the counter. No new screenshot is required.
                            </p>

                        </div>

                        <br>

                        <button
                            type="submit"
                            class="reject-btn"
                        >
                            Submit Rejection
                        </button>

                    </form>

                </div>

            </div>

        <?php endforeach; ?>

    <?php endif; ?>

</div>

<script>

function toggleOverpaidField(selectElement) {

    const form = selectElement.closest("form");

    const field = form.querySelector(".overpaid-field");

    const amountInput = form.querySelector(
        'input[name="overpaid_amount"]'
    );

    if (selectElement.value === "OVERPAID") {

        field.style.display = "block";

        amountInput.required = true;

    } else {

        field.style.display = "none";

        amountInput.required = false;

        amountInput.value = "";
    }
}

function confirmReject(form) {

    const reason = form.querySelector(
        'select[name="rejection_reason"]'
    ).value;

    if (!reason) {

        alert("Please select a rejection reason.");

        return false;
    }

    if (reason === "OVERPAID") {

        const amount = parseFloat(
            form.querySelector(
                'input[name="overpaid_amount"]'
            ).value
        );

        if (!amount || amount <= 0) {

            alert("Please enter a valid overpaid amount.");

            return false;
        }

        return confirm(
            "Confirm that the customer overpaid "
            + amount.toFixed(2)
            + " MMK? Payment will be marked as PAID "
            + "and the excess money will be saved for collection."
        );
    }

    if (reason === "UNDERPAID") {

        return confirm(
            "Reject as UNDERPAID? The order will remain active. "
            + "Customer can upload a new screenshot for the same order."
        );
    }

    return confirm(
        "Reject as WRONG SCREENSHOT? The order will remain active. "
        + "Customer can upload the correct screenshot for the same order."
    );
}

</script>

</body>
</html>
