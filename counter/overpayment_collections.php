
<?php
session_start();
require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (strtoupper(trim($_SESSION["role"] ?? "")) !== "COUNTER") {
    http_response_code(403);
    exit("Access Denied. Counter Staff Only.");
}

$branchId = 1;
$userId = (int)$_SESSION["user_id"];

if (empty($_SESSION["csrf_token"])) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

function e($value)
{
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}

// CURRENT VIEW
$view = $_GET["view"] ?? "pending";

if (!in_array($view, ["pending", "collected"], true)) {
    $view = "pending";
}

// MARK AS COLLECTED
if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $csrfToken = $_POST["csrf_token"] ?? "";
    $collectionId = (int)($_POST["collection_id"] ?? 0);

    if (!hash_equals($_SESSION["csrf_token"], $csrfToken)) {
        exit("Invalid security token. Please refresh the page.");
    }

    if ($collectionId <= 0) {
        exit("Invalid Collection ID.");
    }

    $stmt = $conn->prepare("
        UPDATE overpayment_collections
        SET
            status = 'COLLECTED',
            collected_by = ?,
            collected_at = NOW()
        WHERE id = ?
          AND branch_id = ?
          AND status = 'PENDING'
    ");

    if (!$stmt) {
        die("Database Error: " . e($conn->error));
    }

    $stmt->bind_param(
        "iii",
        $userId,
        $collectionId,
        $branchId
    );

    $stmt->execute();
    $affectedRows = $stmt->affected_rows;
    $stmt->close();

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

    if ($affectedRows > 0) {
        header("Location: overpayment_collections.php?view=collected&message=collected");
        exit;
    }

    header("Location: overpayment_collections.php?view=pending&message=already_updated");
    exit;
}

// FLASH MESSAGE
$message = "";
$messageType = "";

if (isset($_GET["message"])) {

    if ($_GET["message"] === "collected") {
        $message = "Extra amount successfully marked as collected.";
        $messageType = "success";

    } elseif ($_GET["message"] === "already_updated") {
        $message = "This collection was already updated.";
        $messageType = "warning";
    }
}

// GET COLLECTION RECORDS
$sql = "
    SELECT
        opc.id AS collection_id,
        opc.order_id,
        opc.overpaid_amount,
        opc.status AS collection_status,
        opc.customer_message,
        opc.created_at,
        opc.collected_at,
        opc.collected_by,
        o.order_number,
        o.order_date,
        o.queue_sequence,
        rt.table_number
    FROM overpayment_collections opc
    INNER JOIN orders o
        ON o.id = opc.order_id
       AND o.branch_id = opc.branch_id
    LEFT JOIN table_sessions ts
        ON ts.id = o.table_session_id
    LEFT JOIN restaurant_tables rt
        ON rt.id = ts.table_id
    WHERE opc.branch_id = ?
    ORDER BY opc.created_at DESC
";

$stmt = $conn->prepare($sql);

if (!$stmt) {
    die("Database Error: " . e($conn->error));
}

$stmt->bind_param("i", $branchId);
$stmt->execute();

$result = $stmt->get_result();

$pendingRecords = [];
$collectedRecords = [];

$pendingCount = 0;
$collectedCount = 0;
$pendingAmount = 0;

while ($row = $result->fetch_assoc()) {

    if ($row["collection_status"] === "PENDING") {

        $pendingRecords[] = $row;
        $pendingCount++;

        $pendingAmount += (float)$row["overpaid_amount"];

    } elseif ($row["collection_status"] === "COLLECTED") {

        $collectedRecords[] = $row;
        $collectedCount++;
    }
}

$stmt->close();

// SELECT RECORDS TO DISPLAY
$displayRecords = ($view === "collected")
    ? $collectedRecords
    : $pendingRecords;

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Overpayment Collection</title>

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

/* HEADER */

.header {
    background: #202b3c;
    color: white;
    padding: 20px 30px;
}

.header h2 {
    margin: 0;
}

.header p {
    margin-bottom: 0;
    color: #cbd5e1;
    font-size: 13px;
}

/* CONTAINER */

.container {
    max-width: 1450px;
    margin: 25px auto;
    padding: 0 20px;
}

/* BACK LINK */

.back-link {
    display: inline-block;
    margin-bottom: 20px;
    color: #2563eb;
    text-decoration: none;
    font-weight: bold;
}

/* SUMMARY CARDS */

.summary {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 20px;
    margin-bottom: 25px;
}

.summary-card {
    background: #fff;
    padding: 25px 28px;
    border-radius: 12px;
    box-shadow: 0 3px 12px rgba(0,0,0,0.05);
    border-left: 6px solid #2563eb;
    min-height: 190px;
}

.summary-card.pending-card {
    border-left-color: #f59e0b;
}

.summary-card.collected-card {
    border-left-color: #059669;
}

.summary-card.amount-card {
    border-left-color: #2563eb;
}

.summary-card h3 {
    font-size: 21px;
    color: #333;
    margin: 5px 0 20px;
}

.summary-card strong {
    display: block;
    font-size: 40px;
    margin-bottom: 20px;
    overflow-wrap: anywhere;
}

.pending-number,
.collected-number,
.amount-number {
    color: #222;
}

/* VIEW LINKS */

.view-link {
    display: inline-block;
    font-size: 16px;
    font-weight: bold;
    text-decoration: none;
    color: #2563eb;
}

.view-link:hover {
    text-decoration: underline;
}

.view-link.collected-link {
    color: #059669;
}

/* ACTIVE SUMMARY */

.summary-card.active-pending {
    background: #fffbeb;
}

.summary-card.active-collected {
    background: #ecfdf5;
}

/* MESSAGE */

.message {
    padding: 12px;
    border-radius: 7px;
    margin-bottom: 18px;
    font-weight: bold;
    font-size: 14px;
}

.message.success {
    background: #dcfce7;
    color: #166534;
}

.message.warning {
    background: #fef3c7;
    color: #92400e;
}

/* RECORD SECTION */

.section {
    background: white;
    padding: 20px;
    border-radius: 10px;
    box-shadow: 0 2px 8px rgba(0,0,0,0.05);
}

.section h3 {
    margin: 0;
    font-size: 18px;
}

/* FOUR COLUMN GRID */

.collection-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 15px;
    margin-top: 18px;
}

/* COLLECTION CARD */

.collection-card {
    border: 1px solid #e5e7eb;
    border-left: 4px solid #ea580c;
    border-radius: 9px;
    padding: 14px;
    background: white;
    min-width: 0;
}

.collection-card.collected {
    border-left-color: #16a34a;
    background: #f0fdf4;
}

/* CARD HEADING */

.heading {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: 8px;
}

.order-number {
    font-size: 16px;
    font-weight: bold;
    overflow-wrap: anywhere;
}

/* STATUS */

.status {
    padding: 5px 9px;
    border-radius: 20px;
    font-size: 10px;
    font-weight: bold;
}

.status.pending {
    background: #ffedd5;
    color: #c2410c;
}

.status.collected {
    background: #dcfce7;
    color: #166534;
}

/* DETAILS */

.details {
    margin-top: 10px;
    line-height: 1.7;
    color: #555;
    font-size: 13px;
}

.details strong {
    color: #333;
}

/* AMOUNT */

.amount {
    margin-top: 12px;
    padding: 10px;
    background: #fff7ed;
    border: 1px solid #fed7aa;
    border-radius: 7px;
    color: #9a3412;
    font-size: 12px;
}

.amount strong {
    display: block;
    font-size: 17px;
    margin-top: 5px;
    overflow-wrap: anywhere;
}

.collection-card.collected .amount {
    background: #ecfdf5;
    border-color: #bbf7d0;
    color: #166534;
}

/* CUSTOMER MESSAGE */

.customer-message {
    margin-top: 10px;
    padding: 9px;
    background: #f8fafc;
    border-radius: 7px;
    color: #555;
    font-size: 12px;
    overflow-wrap: anywhere;
    line-height: 1.5;
}

/* BUTTON */

.action-area {
    margin-top: 13px;
}

.collect-btn {
    width: 100%;
    padding: 10px 6px;
    border: none;
    border-radius: 7px;
    background: #16a34a;
    color: white;
    font-size: 12px;
    font-weight: bold;
    cursor: pointer;
}

.collect-btn:hover {
    background: #15803d;
}

/* COLLECTED INFO */

.collected-info {
    margin-top: 12px;
    padding: 10px;
    border-radius: 7px;
    background: #dcfce7;
    color: #166534;
    font-size: 12px;
    font-weight: bold;
    line-height: 1.6;
    overflow-wrap: anywhere;
}

/* EMPTY */

.empty {
    padding: 40px 15px;
    text-align: center;
    color: #777;
    background: #f8fafc;
    border-radius: 8px;
    margin-top: 18px;
}

/* RESPONSIVE */

@media (max-width: 1100px) {

    .collection-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }

}

@media (max-width: 850px) {

    .summary {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    .collection-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }

}

@media (max-width: 550px) {

    .container {
        padding: 0 12px;
    }

    .section {
        padding: 14px;
    }

    .summary {
        grid-template-columns: 1fr;
    }

    .summary-card {
        min-height: 170px;
        padding: 22px;
    }

    .summary-card h3 {
        font-size: 19px;
    }

    .collection-grid {
        grid-template-columns: 1fr;
    }

}

</style>

</head>

<body>

<header class="header">

    <h2>Overpayment Collection</h2>
    <p>Counter Management</p>

</header>

<main class="container">

    <a href="dashboard.php" class="back-link">
        ← Back to Counter Dashboard
    </a>

    <?php if ($message !== ""): ?>

        <div class="message <?= e($messageType) ?>">
            <?= e($message) ?>
        </div>

    <?php endif; ?>

    <!-- SUMMARY CARDS -->

    <div class="summary">

        <div class="summary-card pending-card <?= $view === 'pending' ? 'active-pending' : '' ?>">

            <h3>Pending Collections</h3>

            <strong class="pending-number">
                <?= $pendingCount ?>
            </strong>

            <a
                href="overpayment_collections.php?view=pending"
                class="view-link"
            >
                View pending extra amounts →
            </a>

        </div>

        <div class="summary-card collected-card <?= $view === 'collected' ? 'active-collected' : '' ?>">

            <h3>Collected Records</h3>

            <strong class="collected-number">
                <?= $collectedCount ?>
            </strong>

            <a
                href="overpayment_collections.php?view=collected"
                class="view-link collected-link"
            >
                View collected records →
            </a>

        </div>

        <div class="summary-card amount-card">

            <h3>Total Pending Amount</h3>

            <strong class="amount-number">
                <?= number_format($pendingAmount, 2) ?> MMK
            </strong>

        </div>

    </div>

    <!-- COLLECTION RECORDS -->

    <section class="section">

        <?php if ($view === "pending"): ?>

            <h3>Pending Collection Records</h3>

        <?php else: ?>

            <h3>Collected Records</h3>

        <?php endif; ?>

        <?php if (empty($displayRecords)): ?>

            <div class="empty">

                <?php if ($view === "pending"): ?>

                    <h3>No Pending Collections</h3>
                    <p>There are no extra payments waiting to be collected.</p>

                <?php else: ?>

                    <h3>No Collected Records</h3>
                    <p>There are no completed collection records yet.</p>

                <?php endif; ?>

            </div>

        <?php else: ?>

            <div class="collection-grid">

                <?php foreach ($displayRecords as $record): ?>

                    <?php
                    $status = $record["collection_status"];
                    $statusClass = strtolower($status);
                    ?>

                    <div class="collection-card <?= e($statusClass) ?>">

                        <div class="heading">

                            <div class="order-number">
                                Order #<?= e($record["order_number"]) ?>
                            </div>

                            <span class="status <?= e($statusClass) ?>">
                                <?= e($status) ?>
                            </span>

                        </div>

                        <div class="details">

                            <div>
                                <strong>Queue:</strong>
                                <?= e($record["queue_sequence"] ?? "-") ?>
                            </div>

                            <div>
                                <strong>Table:</strong>
                                <?= e($record["table_number"] ?? "-") ?>
                            </div>

                            <div>
                                <strong>Order Date:</strong>
                                <?= e($record["order_date"]) ?>
                            </div>

                        </div>

                        <div class="amount">

                            Extra Amount

                            <strong>
                                <?= number_format(
                                    (float)$record["overpaid_amount"],
                                    2
                                ) ?> MMK
                            </strong>

                        </div>

                        <?php if (!empty($record["customer_message"])): ?>

                            <div class="customer-message">

                                <strong>Message:</strong><br>

                                <?= e($record["customer_message"]) ?>

                            </div>

                        <?php endif; ?>

                        <?php if ($status === "PENDING"): ?>

                            <div class="action-area">

                                <form
                                    method="POST"
                                    action="overpayment_collections.php?view=pending"
                                    onsubmit="return confirm('Have you returned the extra amount to the customer? Confirm collection?');"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?= e($_SESSION["csrf_token"]) ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="collection_id"
                                        value="<?= (int)$record["collection_id"] ?>"
                                    >

                                    <button
                                        type="submit"
                                        class="collect-btn"
                                    >
                                        Mark as Collected
                                    </button>

                                </form>

                            </div>

                        <?php else: ?>

                            <div class="collected-info">

                                ✓ Collected

                                <br>

                                Collected Date:
                                <?= e($record["collected_at"] ?? "-") ?>

                            </div>

                        <?php endif; ?>

                    </div>

                <?php endforeach; ?>

            </div>

        <?php endif; ?>

    </section>

</main>

</body>
</html>

<?php
$conn->close();
?>
