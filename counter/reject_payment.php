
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
$userId = (int) $_SESSION["user_id"];

// =====================================
// 2. POST REQUEST CHECK
// =====================================

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: pending_payments.php");
    exit;
}

// =====================================
// 3. CSRF VALIDATION
// =====================================

$sessionToken = $_SESSION["csrf_token"] ?? "";
$postedToken = $_POST["csrf_token"] ?? "";

if (
    $sessionToken === "" ||
    $postedToken === "" ||
    !hash_equals($sessionToken, $postedToken)
) {
    $_SESSION["payment_error"] = "Invalid request. Please try again.";
    header("Location: pending_payments.php");
    exit;
}

// =====================================
// 4. GET INPUT
// =====================================

$paymentId = filter_input(
    INPUT_POST,
    "payment_id",
    FILTER_VALIDATE_INT
);

$action = $_POST["action"] ?? "reject";
$reason = $_POST["rejection_reason"] ?? "";

$overpaidAmountInput = trim(
    (string) ($_POST["overpaid_amount"] ?? "")
);

if (
    !$paymentId ||
    $paymentId <= 0 ||
    !in_array($action, ["confirm", "reject"], true)
) {
    $_SESSION["payment_error"] = "Invalid payment information.";
    header("Location: pending_payments.php");
    exit;
}

// =====================================
// 5. DECISION MESSAGES
// =====================================

$decisionMessages = [

    "UNDERPAID" =>
        "ငွေလွှဲထားသော ပမာဏသည် Order ကျသင့်ငွေနှင့် မကိုက်ညီပါ။ လိုအပ်နေသော ကျန်ငွေကို ထပ်မံလွှဲပေးပါ။",

    "OVERPAID" =>
        "သတ်မှတ်ထားသော ပမာဏထက် ငွေပိုမိုလွှဲထားပါသည်။ ပိုနေသောငွေကို Counter တွင် Order ID ပြသပြီး လာရောက်ထုတ်ယူနိုင်ပါသည်။ Screenshot ထပ်မံတင်ရန် မလိုအပ်ပါ။",

    "WRONG_SCREENSHOT" =>
        "တင်ထားသောပုံသည် မှန်ကန်သော KPay / WavePay ငွေပေးချေမှု Screenshot မဟုတ်ပါ။ မှန်ကန်သော Screenshot ကို ပြန်လည်တင်ပေးပါ။"
];

// =====================================
// 6. VALIDATE REJECTION INPUT
// =====================================

$decisionMessage = "";

if ($action === "reject") {

    if (!array_key_exists($reason, $decisionMessages)) {
        $_SESSION["payment_error"] = "Please select a valid payment decision.";
        header("Location: pending_payments.php");
        exit;
    }

    $decisionMessage = $decisionMessages[$reason];
}

// =====================================
// 7. VALIDATE OVERPAID INPUT
// =====================================

$overpaidAmount = 0.00;

if ($action === "reject" && $reason === "OVERPAID") {

    if (
        $overpaidAmountInput === "" ||
        !is_numeric($overpaidAmountInput) ||
        !is_finite((float) $overpaidAmountInput)
    ) {
        $_SESSION["payment_error"] = "Please enter a valid overpaid amount.";
        header("Location: pending_payments.php");
        exit;
    }

    $overpaidAmount = round((float) $overpaidAmountInput, 2);

    if (
        $overpaidAmount <= 0 ||
        $overpaidAmount > 9999999999.99
    ) {
        $_SESSION["payment_error"] = "Invalid overpaid amount.";
        header("Location: pending_payments.php");
        exit;
    }
}

// =====================================
// 8. ASSIGN QUEUE AFTER PAYMENT CONFIRM
// =====================================

function assignConfirmedOrderToKitchen(
    mysqli $conn,
    int $branchId,
    int $orderId
): int {

    // ---------------------------------
    // A. LOCK BRANCH
    // ---------------------------------

    // Prevent two Counter staff from
    // receiving the same queue number.

    $stmt = $conn->prepare("
        SELECT id
        FROM branches
        WHERE id = ?
        LIMIT 1
        FOR UPDATE
    ");

    if (!$stmt) {
        throw new Exception("Unable to lock branch.");
    }

    $stmt->bind_param("i", $branchId);
    $stmt->execute();

    $branch = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$branch) {
        throw new Exception("Branch not found.");
    }

    // ---------------------------------
    // B. GET TODAY'S LAST QUEUE NUMBER
    // ---------------------------------

    // Only count queues released today.
    // Tomorrow will automatically start at 1.

    $stmt = $conn->prepare("
        SELECT COALESCE(MAX(queue_sequence), 0) AS last_sequence
        FROM order_queue
        WHERE branch_id = ?
          AND queue_status = 'RELEASED'
          AND released_at >= CURDATE()
          AND released_at < CURDATE() + INTERVAL 1 DAY
    ");

    if (!$stmt) {
        throw new Exception("Unable to generate daily queue number.");
    }

    $stmt->bind_param("i", $branchId);
    $stmt->execute();

    $queueData = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $queueSequence =
        (int) ($queueData["last_sequence"] ?? 0) + 1;

    // ---------------------------------
    // C. UPDATE ORDER
    // ---------------------------------

    $stmt = $conn->prepare("
        UPDATE orders
        SET
            queue_sequence = ?,
            status = 'PAID_QUEUED',
            updated_at = NOW()
        WHERE id = ?
          AND branch_id = ?
          AND status = 'AWAITING_PAYMENT'
    ");

    if (!$stmt) {
        throw new Exception("Unable to update order queue number.");
    }

    $stmt->bind_param(
        "iii",
        $queueSequence,
        $orderId,
        $branchId
    );

    $stmt->execute();

    if ($stmt->affected_rows !== 1) {
        $stmt->close();
        throw new Exception("Unable to assign queue number to order.");
    }

    $stmt->close();

    // ---------------------------------
    // D. CHECK EXISTING QUEUE
    // ---------------------------------

    $stmt = $conn->prepare("
        SELECT id
        FROM order_queue
        WHERE branch_id = ?
          AND order_id = ?
        LIMIT 1
        FOR UPDATE
    ");

    if (!$stmt) {
        throw new Exception("Unable to check existing queue.");
    }

    $stmt->bind_param("ii", $branchId, $orderId);
    $stmt->execute();

    $existingQueue = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // ---------------------------------
    // E. CREATE OR UPDATE QUEUE
    // ---------------------------------

    if ($existingQueue) {

        $queueId = (int) $existingQueue["id"];

        $stmt = $conn->prepare("
            UPDATE order_queue
            SET
                queue_sequence = ?,
                queue_status = 'RELEASED',
                released_at = NOW()
            WHERE id = ?
              AND branch_id = ?
        ");

        if (!$stmt) {
            throw new Exception("Unable to release existing queue.");
        }

        $stmt->bind_param(
            "iii",
            $queueSequence,
            $queueId,
            $branchId
        );

        $stmt->execute();

        if ($stmt->affected_rows < 0) {
            $stmt->close();
            throw new Exception("Unable to update queue.");
        }

        $stmt->close();

    } else {

        $stmt = $conn->prepare("
            INSERT INTO order_queue (
                branch_id,
                order_id,
                queue_sequence,
                queue_status,
                released_at
            )
            VALUES (?, ?, ?, 'RELEASED', NOW())
        ");

        if (!$stmt) {
            throw new Exception("Unable to create kitchen queue.");
        }

        $stmt->bind_param(
            "iii",
            $branchId,
            $orderId,
            $queueSequence
        );

        $stmt->execute();
        $stmt->close();
    }

    // ---------------------------------
    // F. CHECK EXISTING KITCHEN TASK
    // ---------------------------------

    $stmt = $conn->prepare("
        SELECT id
        FROM kitchen_tasks
        WHERE branch_id = ?
          AND order_id = ?
        LIMIT 1
        FOR UPDATE
    ");

    if (!$stmt) {
        throw new Exception("Unable to check kitchen task.");
    }

    $stmt->bind_param("ii", $branchId, $orderId);
    $stmt->execute();

    $existingTask = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    // ---------------------------------
    // G. CREATE KITCHEN TASK
    // ---------------------------------

    if (!$existingTask) {

        $stmt = $conn->prepare("
            INSERT INTO kitchen_tasks (
                branch_id,
                order_id,
                status
            )
            VALUES (?, ?, 'WAITING')
        ");

        if (!$stmt) {
            throw new Exception("Unable to create kitchen task.");
        }

        $stmt->bind_param("ii", $branchId, $orderId);
        $stmt->execute();
        $stmt->close();
    }

    return $queueSequence;
}

// =====================================
// 9. START TRANSACTION
// =====================================

$transactionStarted = false;

try {

    $conn->begin_transaction();
    $transactionStarted = true;

    // =================================
    // 10. LOCK PAYMENT AND ORDER
    // =================================

    $stmt = $conn->prepare("
        SELECT
            p.id AS payment_id,
            p.status AS payment_status,
            p.amount AS payment_amount,
            po.order_id,
            o.order_number,
            o.total_amount,
            o.status AS order_status
        FROM payments p
        INNER JOIN payment_orders po
            ON po.payment_id = p.id
           AND po.branch_id = p.branch_id
        INNER JOIN orders o
            ON o.id = po.order_id
           AND o.branch_id = po.branch_id
        WHERE p.id = ?
          AND p.branch_id = ?
          AND o.branch_id = ?
          AND p.status = 'PENDING'
          AND o.status = 'AWAITING_PAYMENT'
        LIMIT 1
        FOR UPDATE
    ");

    if (!$stmt) {
        throw new Exception("Unable to check payment information.");
    }

    $stmt->bind_param(
        "iii",
        $paymentId,
        $branchId,
        $branchId
    );

    $stmt->execute();

    $payment = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (!$payment) {
        throw new Exception(
            "Payment not found or it has already been processed."
        );
    }

    $orderId = (int) $payment["order_id"];
    $orderNumber = $payment["order_number"];

    $paymentAmount = round((float) $payment["payment_amount"], 2);
    $orderAmount = round((float) $payment["total_amount"], 2);

    // =================================
    // 11. VERIFY LATEST PAYMENT ATTEMPT
    // =================================

    $stmt = $conn->prepare("
        SELECT p.id
        FROM payment_orders po
        INNER JOIN payments p
            ON p.id = po.payment_id
           AND p.branch_id = po.branch_id
        WHERE po.order_id = ?
          AND po.branch_id = ?
        ORDER BY p.id DESC
        LIMIT 1
        FOR UPDATE
    ");

    if (!$stmt) {
        throw new Exception("Unable to verify latest payment.");
    }

    $stmt->bind_param("ii", $orderId, $branchId);
    $stmt->execute();

    $latestPayment = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if (
        !$latestPayment ||
        (int) $latestPayment["id"] !== $paymentId
    ) {
        throw new Exception(
            "This is not the latest payment attempt. Please refresh the page."
        );
    }

    $queueSequence = 0;

    // =================================
    // 12. NORMAL CONFIRM PAYMENT
    // =================================

    if ($action === "confirm") {

        if ($paymentAmount < $orderAmount) {
            throw new Exception(
                "Payment amount is less than the order total. Please select Underpaid."
            );
        }

        if ($paymentAmount > $orderAmount) {
            throw new Exception(
                "Payment amount is greater than the order total. Please select Overpaid."
            );
        }

        // Confirm payment.

        $stmt = $conn->prepare("
            UPDATE payments
            SET
                status = 'PAID',
                verified_at = NOW()
            WHERE id = ?
              AND branch_id = ?
              AND status = 'PENDING'
        ");

        if (!$stmt) {
            throw new Exception("Unable to confirm payment.");
        }

        $stmt->bind_param("ii", $paymentId, $branchId);
        $stmt->execute();

        if ($stmt->affected_rows !== 1) {
            $stmt->close();
            throw new Exception("Payment confirmation failed.");
        }

        $stmt->close();

        // Assign queue only AFTER payment confirmation.

        $queueSequence = assignConfirmedOrderToKitchen(
            $conn,
            $branchId,
            $orderId
        );

        $successMessage =
            "Payment confirmed successfully. Order Number: " .
            $orderNumber .
            ". Queue Number: " .
            $queueSequence .
            ". Order sent to Kitchen successfully.";
    }

    // =================================
    // 13. UNDERPAID / WRONG SCREENSHOT
    // =================================

    elseif (
        $action === "reject" &&
        (
            $reason === "UNDERPAID" ||
            $reason === "WRONG_SCREENSHOT"
        )
    ) {

        $stmt = $conn->prepare("
            UPDATE payments
            SET
                status = 'REJECTED',
                rejection_reason = ?,
                rejection_message = ?,
                rejected_at = NOW(),
                rejected_by = ?
            WHERE id = ?
              AND branch_id = ?
              AND status = 'PENDING'
        ");

        if (!$stmt) {
            throw new Exception("Unable to reject payment.");
        }

        $stmt->bind_param(
            "ssiii",
            $reason,
            $decisionMessage,
            $userId,
            $paymentId,
            $branchId
        );

        $stmt->execute();

        if ($stmt->affected_rows !== 1) {
            $stmt->close();
            throw new Exception("Payment rejection failed.");
        }

        $stmt->close();

        // Cancel old queue if it exists.

        $stmt = $conn->prepare("
            UPDATE order_queue
            SET queue_status = 'CANCELLED'
            WHERE order_id = ?
              AND branch_id = ?
              AND queue_status = 'WAITING'
        ");

        if (!$stmt) {
            throw new Exception("Unable to cancel rejected order queue.");
        }

        $stmt->bind_param("ii", $orderId, $branchId);
        $stmt->execute();
        $stmt->close();

        $successMessage =
            "Payment rejected successfully. Reason: " .
            $reason .
            ". Customer can upload a new payment screenshot.";
    }

    // =================================
    // 14. OVERPAYMENT
    // =================================

    elseif ($action === "reject" && $reason === "OVERPAID") {

        if ($overpaidAmount <= 0) {
            throw new Exception(
                "Please enter a valid overpaid amount."
            );
        }

        // Overpaid payment is considered PAID.

        $stmt = $conn->prepare("
            UPDATE payments
            SET
                status = 'PAID',
                rejection_reason = 'OVERPAID',
                rejection_message = ?,
                verified_at = NOW()
            WHERE id = ?
              AND branch_id = ?
              AND status = 'PENDING'
        ");

        if (!$stmt) {
            throw new Exception("Unable to verify overpayment.");
        }

        $stmt->bind_param(
            "sii",
            $decisionMessage,
            $paymentId,
            $branchId
        );

        $stmt->execute();

        if ($stmt->affected_rows !== 1) {
            $stmt->close();
            throw new Exception("Overpayment verification failed.");
        }

        $stmt->close();

        // Save excess amount.

        $stmt = $conn->prepare("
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

        if (!$stmt) {
            throw new Exception("Unable to save overpayment record.");
        }

        $stmt->bind_param(
            "iiidis",
            $branchId,
            $orderId,
            $paymentId,
            $overpaidAmount,
            $userId,
            $decisionMessage
        );

        $stmt->execute();
        $stmt->close();

        // Overpaid payment is PAID.
        // Assign queue and send to Kitchen.

        $queueSequence = assignConfirmedOrderToKitchen(
            $conn,
            $branchId,
            $orderId
        );

        $successMessage =
            "Overpayment confirmed successfully. Excess amount: " .
            number_format($overpaidAmount, 2) .
            " MMK. Order Number: " .
            $orderNumber .
            ". Queue Number: " .
            $queueSequence .
            ". Order sent to Kitchen successfully.";
    }

    else {
        throw new Exception("Invalid payment decision.");
    }

    // =================================
    // 15. COMMIT
    // =================================

    $conn->commit();
    $transactionStarted = false;

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

    $_SESSION["payment_success"] = $successMessage;

} catch (Throwable $e) {

    if ($transactionStarted) {
        $conn->rollback();
    }

    $_SESSION["payment_error"] = $e->getMessage();
}

// =====================================
// 16. REDIRECT
// =====================================

header("Location: pending_payments.php");
exit;
