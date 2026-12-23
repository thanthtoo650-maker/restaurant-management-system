
<?php
session_start();
require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

if (!isset($_SESSION["user_id"])) {
    header("Location: ../auth/login.php");
    exit;
}

if (strtoupper(trim($_SESSION["role"] ?? "")) !== "COUNTER") {
    die("Access denied.");
}

$user_id = (int) $_SESSION["user_id"];
$branch_id = 1;

if (empty($_SESSION["counter_csrf"])) {
    $_SESSION["counter_csrf"] = bin2hex(random_bytes(32));
}

$filter = $_GET["filter"] ?? "unread";
$filter = ($filter === "all") ? "all" : "unread";

// မြန်မာလို Notification Title ပြောင်းခြင်း
function translateTitle($title) {
    $translations = [
        "Table Finished Request" =>
            "စားပွဲအသုံးပြုပြီးကြောင်း အသိပေးချက်",

        "Table Ready for Counter Check" =>
            "ကောင်တာမှ စစ်ဆေးရန် စားပွဲအသင့်ဖြစ်ပါပြီ",

        "Order Ready to Serve" =>
            "အစားအသောက် လာရောက်ပို့ဆောင်ရန် အသင့်ဖြစ်ပါပြီ",

        "Payment Received" =>
            "ငွေပေးချေမှု လက်ခံရရှိပါပြီ",

        "Payment Rejected" =>
            "ငွေပေးချေမှု ငြင်းပယ်ထားပါသည်"
    ];

    return $translations[$title] ?? $title;
}

// မြန်မာလို Notification Message ပြောင်းခြင်း
function translateMessage($message) {

    $replacements = [
        "has been reported as finished by the customer" =>
            "စားသုံးသူမှ အသုံးပြုပြီးကြောင်း အသိပေးထားပါသည်",

        "has been reported as finished" =>
            "အသုံးပြုပြီးကြောင်း အသိပေးထားပါသည်",

        "is ready for counter check" =>
            "ကောင်တာမှ စစ်ဆေးရန် အသင့်ဖြစ်နေပါပြီ",

        "is ready to serve" =>
            "စားသုံးသူထံ ပို့ဆောင်ရန် အသင့်ဖြစ်နေပါပြီ",

        "Table" => "စားပွဲ",

        "Order" => "အော်ဒါ",

        "Please check the table" =>
            "ကျေးဇူးပြု၍ စားပွဲကို စစ်ဆေးပေးပါ",

        "Please check the payment" =>
            "ကျေးဇူးပြု၍ ငွေပေးချေမှုကို စစ်ဆေးပေးပါ"
    ];

    return str_replace(
        array_keys($replacements),
        array_values($replacements),
        $message
    );
}

// Yangon Time ပြသခြင်း
function formatYangonTime($datetime) {
    if (empty($datetime)) {
        return "-";
    }

    try {
        $date = new DateTime($datetime, new DateTimeZone("Asia/Yangon"));
        $date->setTimezone(new DateTimeZone("Asia/Yangon"));

        return $date->format("d-m-Y  h:i A");
    } catch (Exception $e) {
        return $datetime;
    }
}

// Mark as Read
if (
    $_SERVER["REQUEST_METHOD"] === "POST"
    && ($_POST["action"] ?? "") === "mark_read"
) {
    if (!hash_equals(
        $_SESSION["counter_csrf"],
        $_POST["csrf_token"] ?? ""
    )) {
        die("Invalid request.");
    }

    $notification_id = (int) ($_POST["notification_id"] ?? 0);

    if ($notification_id > 0) {
        $stmt = $conn->prepare("
            UPDATE notifications
            SET is_read = 1
            WHERE id = ?
              AND branch_id = ?
              AND user_id = ?
        ");

        $stmt->bind_param(
            "iii",
            $notification_id,
            $branch_id,
            $user_id
        );

        $stmt->execute();
        $stmt->close();
    }

    header("Location: notifications.php?filter=" . $filter);
    exit;
}

// Unread count
$count_stmt = $conn->prepare("
    SELECT COUNT(*) AS total
    FROM notifications
    WHERE branch_id = ?
      AND user_id = ?
      AND is_read = 0
");

$count_stmt->bind_param("ii", $branch_id, $user_id);
$count_stmt->execute();

$unread_count = (int) $count_stmt
    ->get_result()
    ->fetch_assoc()["total"];

$count_stmt->close();

// Notification list
if ($filter === "unread") {
    $stmt = $conn->prepare("
        SELECT id, title, message, is_read, created_at
        FROM notifications
        WHERE branch_id = ?
          AND user_id = ?
          AND is_read = 0
        ORDER BY created_at DESC, id DESC
    ");
} else {
    $stmt = $conn->prepare("
        SELECT id, title, message, is_read, created_at
        FROM notifications
        WHERE branch_id = ?
          AND user_id = ?
        ORDER BY created_at DESC, id DESC
    ");
}

$stmt->bind_param("ii", $branch_id, $user_id);
$stmt->execute();

$result = $stmt->get_result();

$notifications = [];

while ($row = $result->fetch_assoc()) {
    $notifications[] = $row;
}

$stmt->close();
?>

<!DOCTYPE html>
<html lang="my">

<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>အသိပေးချက်များ</title>

<style>

* {
    box-sizing: border-box;
}

body {
    font-family: Arial, sans-serif;
    background: #f4f6f9;
    margin: 0;
    padding: 25px;
    color: #333;
}

.container {
    max-width: 1500px;
    margin: auto;
}

.header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    flex-wrap: wrap;
    gap: 12px;
}

.header h2 {
    margin: 0;
    font-size: 25px;
}

.back {
    text-decoration: none;
    background: #333;
    color: white;
    padding: 11px 18px;
    border-radius: 7px;
}

.summary {
    margin-top: 20px;
    background: white;
    padding: 15px 20px;
    border-radius: 9px;
}

.summary strong {
    color: #2563eb;
    font-size: 20px;
}

.tabs {
    margin: 22px 0;
    display: flex;
    gap: 10px;
}

.tabs a {
    text-decoration: none;
    padding: 11px 20px;
    border-radius: 7px;
    background: white;
    color: #333;
    border: 1px solid #ddd;
}

.tabs a.active {
    background: #2563eb;
    color: white;
    border-color: #2563eb;
}

/* Four message boxes in one row */

.notification-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 18px;
}

.notification {
    background: white;
    padding: 18px;
    border-radius: 10px;
    border-top: 5px solid #2563eb;
    box-shadow: 0 2px 8px rgba(0,0,0,.07);
    display: flex;
    flex-direction: column;
    min-width: 0;
    overflow-wrap: anywhere;
}

.notification.read {
    border-top-color: #9ca3af;
}

.notification h3 {
    font-size: 16px;
    line-height: 1.5;
    margin: 0 0 12px;
}

.status {
    display: inline-block;
    font-size: 11px;
    color: #2563eb;
    background: #eff6ff;
    padding: 4px 8px;
    border-radius: 5px;
    margin-bottom: 12px;
    width: fit-content;
}

.status.read-status {
    color: #555;
    background: #eee;
}

.message {
    font-size: 14px;
    line-height: 1.8;
    flex: 1;
    white-space: pre-wrap;
}

.date {
    color: #777;
    font-size: 12px;
    margin-top: 18px;
    border-top: 1px solid #eee;
    padding-top: 12px;
}

button {
    background: #2563eb;
    color: white;
    border: none;
    padding: 10px 14px;
    border-radius: 6px;
    cursor: pointer;
    margin-top: 15px;
    width: 100%;
}

button:hover {
    background: #1d4ed8;
}

.empty {
    background: white;
    padding: 40px;
    text-align: center;
    border-radius: 10px;
    grid-column: 1 / -1;
}

@media (max-width: 1100px) {
    .notification-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

@media (max-width: 600px) {
    body {
        padding: 15px;
    }

    .notification-grid {
        grid-template-columns: 1fr;
    }
}

</style>

</head>

<body>

<div class="container">

    <div class="header">

        <h2>အသိပေးချက်များ</h2>

        <a class="back" href="dashboard.php">
            Dashboard သို့ပြန်သွားရန်
        </a>

    </div>

    <div class="summary">

        မဖတ်ရသေးသော Message အရေအတွက် -

        <strong><?= $unread_count ?></strong>

    </div>

    <div class="tabs">

        <a href="notifications.php?filter=unread"
           class="<?= $filter === 'unread' ? 'active' : '' ?>">
            မဖတ်ရသေးသော Message
        </a>

        <a href="notifications.php?filter=all"
           class="<?= $filter === 'all' ? 'active' : '' ?>">
            Message အားလုံး
        </a>

    </div>

    <div class="notification-grid">

        <?php if (empty($notifications)): ?>

            <div class="empty">

                <h3>အသိပေးချက် မရှိသေးပါ</h3>

                <p>
                    <?= $filter === "unread"
                        ? "မဖတ်ရသေးသော Message မရှိပါ။"
                        : "အသိပေးချက် မရှိသေးပါ။" ?>
                </p>

            </div>

        <?php else: ?>

            <?php foreach ($notifications as $notification): ?>

                <div class="notification <?= $notification["is_read"] ? 'read' : '' ?>">

                    <h3>
                        <?= htmlspecialchars(
                            translateTitle($notification["title"]),
                            ENT_QUOTES,
                            "UTF-8"
                        ) ?>
                    </h3>

                    <?php if (!$notification["is_read"]): ?>

                        <span class="status">
                            မဖတ်ရသေးပါ
                        </span>

                    <?php else: ?>

                        <span class="status read-status">
                            ဖတ်ပြီးပါပြီ
                        </span>

                    <?php endif; ?>

                    <div class="message">

                        <?= htmlspecialchars(
                            translateMessage($notification["message"]),
                            ENT_QUOTES,
                            "UTF-8"
                        ) ?>

                    </div>

                    <div class="date">

                        <i>ရက်စွဲ / အချိန် (Yangon)</i><br>

                        <?= htmlspecialchars(
                            formatYangonTime($notification["created_at"]),
                            ENT_QUOTES,
                            "UTF-8"
                        ) ?>

                    </div>

                    <?php if (!$notification["is_read"]): ?>

                        <form method="POST">

                            <input
                                type="hidden"
                                name="action"
                                value="mark_read"
                            >

                            <input
                                type="hidden"
                                name="notification_id"
                                value="<?= (int)$notification["id"] ?>"
                            >

                            <input
                                type="hidden"
                                name="csrf_token"
                                value="<?= htmlspecialchars(
                                    $_SESSION["counter_csrf"]
                                ) ?>"
                            >

                            <button type="submit">
                                ဖတ်ပြီးကြောင်း သတ်မှတ်ရန်
                            </button>

                        </form>

                    <?php endif; ?>

                </div>

            <?php endforeach; ?>

        <?php endif; ?>

    </div>

</div>

</body>
</html>
