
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
    die("Access Denied. Counter Staff Only.");
}

$branchId = 1;
$staffName = $_SESSION["name"] ?? "Counter Staff";

$error = "";
$rejectedOrders = [];

// =====================================
// 2. GET LATEST REJECTED PAYMENT
// =====================================
// An order appears here only when its latest
// payment attempt is REJECTED.
// A new PENDING payment automatically removes
// the order from this page.

$sql = "
    SELECT
        o.id AS order_id,
        o.order_number,
        o.queue_sequence,
        o.total_quantity,
        o.subtotal,
        o.total_amount,
        o.created_at AS order_created_at,

        p.id AS payment_id,
        p.provider,
        p.amount AS payment_amount,
        p.currency,
        p.screenshot_path,
        p.rejection_reason,
        p.rejection_message,
        p.rejected_at,
        p.created_at AS payment_created_at

    FROM orders o

    INNER JOIN (
        SELECT
            po.order_id,
            MAX(p.id) AS latest_payment_id
        FROM payment_orders po
        INNER JOIN payments p
            ON p.id = po.payment_id
           AND p.branch_id = po.branch_id
        WHERE po.branch_id = ?
        GROUP BY po.order_id
    ) latest
        ON latest.order_id = o.id

    INNER JOIN payments p
        ON p.id = latest.latest_payment_id

    WHERE o.branch_id = ?
      AND o.status = 'AWAITING_PAYMENT'
      AND p.status = 'REJECTED'

    ORDER BY p.rejected_at DESC, o.id DESC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    $error = "Database query error: " . $conn->error;
} else {
    $stmt->bind_param("ii", $branchId, $branchId);
    $stmt->execute();

    $result = $stmt->get_result();

    while ($row = $result->fetch_assoc()) {
        $rejectedOrders[] = $row;
    }

    $stmt->close();
}

$totalRejected = count($rejectedOrders);

// =====================================
// 3. HELPER FUNCTION
// =====================================

function h($value)
{
    return htmlspecialchars((string)($value ?? ""), ENT_QUOTES, "UTF-8");
}

function rejectionReasonLabel($reason)
{
    $labels = [
        "UNDERPAID" => "ငွေလွှဲပမာဏ မပြည့်ပါ",
        "OVERPAID" => "ငွေပိုလွှဲထားပါသည်",
        "WRONG_SCREENSHOT" => "Screenshot မှားယွင်းနေပါသည်"
    ];

    return $labels[$reason] ?? $reason;
}

?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Rejected Orders | Counter</title>

<style>
* {
    box-sizing: border-box;
}

body {
    margin: 0;
    font-family: Arial, sans-serif;
    background: #f3f5f9;
    color: #263247;
}

.header {
    background: #17243a;
    color: white;
    padding: 22px 30px;
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
}

.header h1 {
    margin: 0;
    font-size: 25px;
}

.header p {
    margin: 7px 0 0;
    color: #cbd5e1;
    font-size: 14px;
}

.header a {
    color: white;
    text-decoration: none;
    background: #33445f;
    padding: 10px 16px;
    border-radius: 8px;
    font-size: 14px;
}

.container {
    max-width: 1500px;
    margin: 25px auto;
    padding: 0 22px;
}

.summary {
    background: white;
    border-radius: 12px;
    padding: 20px 24px;
    margin-bottom: 22px;
    border-left: 5px solid #dc3545;
    box-shadow: 0 3px 12px rgba(0,0,0,.05);
}

.summary-label {
    color: #64748b;
    font-size: 14px;
}

.summary-number {
    color: #dc3545;
    font-size: 30px;
    font-weight: bold;
    margin-top: 6px;
}

.order-grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 20px;
    align-items: start;
}

.order-card {
    background: white;
    border-radius: 12px;
    padding: 18px;
    box-shadow: 0 3px 12px rgba(0,0,0,.06);
    border-top: 4px solid #dc3545;
    min-width: 0;
}

.order-heading {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 10px;
    margin-bottom: 15px;
}

.order-number {
    font-size: 16px;
    font-weight: bold;
    overflow-wrap: anywhere;
}

.status {
    background: #fee2e2;
    color: #b91c1c;
    padding: 5px 9px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
    white-space: nowrap;
}

.info-row {
    display: flex;
    justify-content: space-between;
    gap: 12px;
    padding: 7px 0;
    border-bottom: 1px solid #edf0f4;
    font-size: 13px;
}

.info-row span:first-child {
    color: #64748b;
}

.info-row strong {
    text-align: right;
    overflow-wrap: anywhere;
}

.reason-box {
    background: #fff1f2;
    border: 1px solid #fecdd3;
    border-radius: 9px;
    padding: 12px;
    margin-top: 14px;
}

.reason-title {
    color: #b91c1c;
    font-weight: bold;
    font-size: 13px;
    margin-bottom: 7px;
}

.reason-message {
    font-size: 13px;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

.screenshot-link {
    display: block;
    text-align: center;
    text-decoration: none;
    background: #2563eb;
    color: white;
    padding: 10px;
    border-radius: 8px;
    margin-top: 14px;
    font-size: 13px;
    font-weight: bold;
}

.screenshot-link:hover {
    background: #1d4ed8;
}

.history-note {
    color: #64748b;
    font-size: 12px;
    line-height: 1.5;
    margin-top: 12px;
}

.empty-state {
    background: white;
    border-radius: 12px;
    padding: 55px 20px;
    text-align: center;
    box-shadow: 0 3px 12px rgba(0,0,0,.05);
}

.empty-state h2 {
    color: #15803d;
    margin: 0 0 10px;
}

.empty-state p {
    color: #64748b;
    margin: 0;
}

.error {
    color: #b91c1c;
    background: #fee2e2;
    padding: 13px;
    border-radius: 8px;
    margin-bottom: 18px;
}

@media (max-width: 1100px) {
    .order-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 650px) {
    .order-grid {
        grid-template-columns: 1fr;
    }

    .header {
        padding: 18px;
    }

    .container {
        padding: 0 14px;
    }
}
</style>
</head>

<body>

<header class="header">
    <div>
        <h1>Rejected Orders</h1>
        <p>Welcome, <?= h($staffName) ?> | Counter Management</p>
    </div>

    <a href="dashboard.php">← Back to Dashboard</a>
</header>

<main class="container">

    <?php if ($error !== ""): ?>
        <div class="error"><?= h($error) ?></div>
    <?php endif; ?>

    <section class="summary">
        <div class="summary-label">Total Rejected Orders</div>
        <div class="summary-number"><?= $totalRejected ?></div>
    </section>

    <?php if ($totalRejected > 0): ?>

        <div class="order-grid">

            <?php foreach ($rejectedOrders as $order): ?>

                <article class="order-card">

                    <div class="order-heading">
                        <div class="order-number">
                            <?= h($order["order_number"]) ?>
                        </div>

                        <span class="status">REJECTED</span>
                    </div>

                    <div class="info-row">
                        <span>Queue Number</span>
                        <strong>
                            #<?= h($order["queue_sequence"]) ?>
                        </strong>
                    </div>

                    <div class="info-row">
                        <span>Order ID</span>
                        <strong><?= h($order["order_id"]) ?></strong>
                    </div>

                    <div class="info-row">
                        <span>Total Items</span>
                        <strong><?= h($order["total_quantity"]) ?></strong>
                    </div>

                    <div class="info-row">
                        <span>Order Amount</span>
                        <strong>
                            <?= number_format((float)$order["total_amount"], 2) ?>
                            <?= h($order["currency"] ?: "MMK") ?>
                        </strong>
                    </div>

                    <div class="info-row">
                        <span>Payment ID</span>
                        <strong><?= h($order["payment_id"]) ?></strong>
                    </div>

                    <div class="info-row">
                        <span>Payment Method</span>
                        <strong><?= h($order["provider"]) ?></strong>
                    </div>

                    <div class="info-row">
                        <span>Payment Submitted</span>
                        <strong>
                            <?= h($order["payment_created_at"]) ?>
                        </strong>
                    </div>

                    <div class="info-row">
                        <span>Rejected At</span>
                        <strong>
                            <?= h($order["rejected_at"]) ?>
                        </strong>
                    </div>

                    <div class="reason-box">
                        <div class="reason-title">
                            Rejection Reason:
                            <?= h(rejectionReasonLabel($order["rejection_reason"])) ?>
                        </div>

                        <div class="reason-message">
                            <?= nl2br(h($order["rejection_message"])) ?>
                        </div>
                    </div>

                    <?php if (!empty($order["screenshot_path"])): ?>
                        <a
                            class="screenshot-link"
                            href="payment_screenshot.php?id=<?= (int)$order["payment_id"] ?>"
                            target="_blank"
                        >
                            View Rejected Payment Screenshot
                        </a>
                    <?php else: ?>
                        <div class="history-note">
                            No screenshot file found for this payment.
                        </div>
                    <?php endif; ?>

                    <div class="history-note">
                        Customer can upload a new payment screenshot.
                        Once a new payment attempt is submitted, this order
                        will automatically move to Pending Payments.
                    </div>

                </article>

            <?php endforeach; ?>

        </div>

    <?php else: ?>

        <section class="empty-state">
            <h2>No Rejected Orders</h2>
            <p>There are currently no orders with a latest rejected payment.</p>
        </section>

    <?php endif; ?>

</main>

</body>
</html>
