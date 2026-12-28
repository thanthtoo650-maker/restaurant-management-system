<?php
session_start();
require_once "../config/database.php";

date_default_timezone_set("Asia/Yangon");

$branchId = 1;

// =====================================
// IMAGE PATH HELPER
// =====================================

function menuImageUrl($path) {
    $path = trim((string)$path);

    if ($path === "") {
        return "../assets/images/no-image.png";
    }

    if (
        preg_match('/^https?:\/\//i', $path) ||
        strpos($path, 'data:image/') === 0
    ) {
        return $path;
    }

    if (strpos($path, '/') === 0) {
        return $path;
    }

    if (strpos($path, '../') === 0) {
        return $path;
    }

    return "../" . ltrim($path, "/");
}

// =====================================
// 1. CUSTOMER SESSION VALIDATION
// =====================================

if (
    empty($_SESSION["customer_token"]) ||
    empty($_SESSION["customer_session_id"]) ||
    empty($_SESSION["customer_table_session_id"]) ||
    empty($_SESSION["customer_table_id"])
) {
    die("Customer session not found. Please scan the table QR code again.");
}

$customerToken = $_SESSION["customer_token"];
$customerSessionId = (int)$_SESSION["customer_session_id"];
$tableSessionId = (int)$_SESSION["customer_table_session_id"];
$tableId = (int)$_SESSION["customer_table_id"];

$stmt = $conn->prepare("
    SELECT id
    FROM customer_sessions
    WHERE id = ?
      AND table_session_id = ?
      AND customer_token = ?
      AND status = 'ACTIVE'
    LIMIT 1
");

$stmt->bind_param(
    "iis",
    $customerSessionId,
    $tableSessionId,
    $customerToken
);

$stmt->execute();
$customer = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$customer) {
    die("Your customer session is no longer active. Please scan the QR code again.");
}

// =====================================
// 1.1 UPDATE CUSTOMER ACTIVITY
// =====================================

$stmt = $conn->prepare("
    UPDATE customer_sessions
    SET last_activity_at = CURRENT_TIMESTAMP
    WHERE id = ?
      AND table_session_id = ?
      AND customer_token = ?
      AND status = 'ACTIVE'
");

$stmt->bind_param(
    "iis",
    $customerSessionId,
    $tableSessionId,
    $customerToken
);

$stmt->execute();
$stmt->close();

// =====================================
// 2. GET TABLE INFORMATION
// =====================================

$stmt = $conn->prepare("
    SELECT table_number
    FROM restaurant_tables
    WHERE id = ?
      AND branch_id = ?
    LIMIT 1
");

$stmt->bind_param("ii", $tableId, $branchId);
$stmt->execute();
$table = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$table) {
    die("Restaurant table not found.");
}

// =====================================
// 3. CSRF TOKEN
// =====================================

if (empty($_SESSION["menu_csrf"])) {
    $_SESSION["menu_csrf"] = bin2hex(random_bytes(32));
}

$csrfToken = $_SESSION["menu_csrf"];

$message = $_SESSION["menu_message"] ?? "";
$error = $_SESSION["menu_error"] ?? "";

unset($_SESSION["menu_message"], $_SESSION["menu_error"]);

// =====================================
// 4. HANDLE POST ACTIONS
// =====================================

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    try {

        if (
            empty($_POST["csrf_token"]) ||
            !hash_equals($csrfToken, $_POST["csrf_token"])
        ) {
            throw new Exception("Invalid request. Please refresh the page.");
        }

        $action = $_POST["action"] ?? "";

        // =====================================
        // TABLE FINISHED REQUEST
        // =====================================

        if ($action === "table_finished") {

            $conn->begin_transaction();

            try {

                // Lock table session to prevent duplicate tasks
                // when Cron and Customer request at the same time.

                $stmt = $conn->prepare("
                    SELECT id, status
                    FROM table_sessions
                    WHERE id = ?
                      AND branch_id = ?
                      AND table_id = ?
                      AND status = 'ACTIVE'
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->bind_param(
                    "iii",
                    $tableSessionId,
                    $branchId,
                    $tableId
                );

                $stmt->execute();
                $activeTableSession = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$activeTableSession) {
                    throw new Exception(
                        "This table session is no longer active."
                    );
                }

                // Check existing CLEAN task

                $stmt = $conn->prepare("
                    SELECT id, status
                    FROM waiter_tasks
                    WHERE branch_id = ?
                      AND table_session_id = ?
                      AND task_type = 'CLEAN'
                    ORDER BY id DESC
                    LIMIT 1
                    FOR UPDATE
                ");

                $stmt->bind_param(
                    "ii",
                    $branchId,
                    $tableSessionId
                );

                $stmt->execute();
                $existingTask = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                // Existing task means staff has already been notified.
                // Do not create another task or notification.

                if ($existingTask) {

                    $conn->commit();

                    $_SESSION["menu_message"] =
                        "Staff has already been notified. Please wait for the waiter.";

                } else {

                    // Find assigned waiter

                    $stmt = $conn->prepare("
                        SELECT waiter_id
                        FROM waiter_assignments
                        WHERE branch_id = ?
                          AND status = 1
                          AND start_table_id <= ?
                          AND end_table_id >= ?
                        ORDER BY id DESC
                        LIMIT 1
                    ");

                    $stmt->bind_param(
                        "iii",
                        $branchId,
                        $tableId,
                        $tableId
                    );

                    $stmt->execute();
                    $waiter = $stmt->get_result()->fetch_assoc();
                    $stmt->close();

                    if (!$waiter) {
                        throw new Exception(
                            "No waiter is assigned to this table. Please contact the counter."
                        );
                    }

                    $waiterId = (int)$waiter["waiter_id"];

                    // Create CLEAN task

                    $stmt = $conn->prepare("
                        INSERT INTO waiter_tasks (
                            branch_id,
                            table_session_id,
                            waiter_id,
                            task_type,
                            status
                        )
                        VALUES (?, ?, ?, 'CLEAN', 'PENDING')
                    ");

                    $stmt->bind_param(
                        "iii",
                        $branchId,
                        $tableSessionId,
                        $waiterId
                    );

                    $stmt->execute();
                    $stmt->close();

                    // Notify assigned waiter ONLY

                    $tableNumber = (string)$table["table_number"];

                    $notificationTitle = "Table Finished Request";

                    $notificationMessage =
                        "Table " . $tableNumber .
                        " has been reported as finished by the customer. Please check the table.";

                    $stmt = $conn->prepare("
                        INSERT INTO notifications (
                            branch_id,
                            user_id,
                            title,
                            message,
                            is_read
                        )
                        VALUES (?, ?, ?, ?, 0)
                    ");

                    $stmt->bind_param(
                        "iiss",
                        $branchId,
                        $waiterId,
                        $notificationTitle,
                        $notificationMessage
                    );

                    $stmt->execute();
                    $stmt->close();

                    $conn->commit();

                    $_SESSION["menu_message"] =
                        "Your table finished request has been sent to the waiter.";
                }

            } catch (Throwable $e) {

                $conn->rollback();
                throw $e;
            }
        }

        // =====================================
        // CART ACTIONS
        // =====================================

        elseif (
            in_array(
                $action,
                ["add", "increase", "decrease", "remove"],
                true
            )
        ) {

            $branchMenuId = filter_var(
                $_POST["branch_menu_id"] ?? null,
                FILTER_VALIDATE_INT
            );

            if (
                $branchMenuId === false ||
                $branchMenuId === null ||
                $branchMenuId <= 0
            ) {
                throw new Exception("Invalid menu item.");
            }

            if ($action === "add") {

                $stmt = $conn->prepare("
                    SELECT bm.id
                    FROM branch_menus bm
                    INNER JOIN menus m ON m.id = bm.menu_id
                    INNER JOIN menu_categories mc ON mc.id = m.category_id
                    WHERE bm.id = ?
                      AND bm.branch_id = ?
                      AND bm.menu_type = 'GLOBAL'
                      AND bm.is_available = 1
                      AND m.status = 1
                      AND mc.status = 1
                    LIMIT 1
                ");

                $stmt->bind_param(
                    "ii",
                    $branchMenuId,
                    $branchId
                );

                $stmt->execute();
                $availableMenu = $stmt->get_result()->fetch_assoc();
                $stmt->close();

                if (!$availableMenu) {
                    throw new Exception(
                        "This menu is currently unavailable."
                    );
                }

                $stmt = $conn->prepare("
                    INSERT INTO customer_cart_items (
                        branch_id,
                        table_session_id,
                        customer_session_id,
                        branch_menu_id,
                        quantity
                    )
                    VALUES (?, ?, ?, ?, 1)
                    ON DUPLICATE KEY UPDATE
                        quantity = LEAST(quantity + 1, 99)
                ");

                $stmt->bind_param(
                    "iiii",
                    $branchId,
                    $tableSessionId,
                    $customerSessionId,
                    $branchMenuId
                );

                $stmt->execute();
                $stmt->close();

                $_SESSION["menu_message"] =
                    "Menu added to cart successfully.";
            }

            elseif ($action === "increase") {

                $stmt = $conn->prepare("
                    UPDATE customer_cart_items
                    SET quantity = LEAST(quantity + 1, 99)
                    WHERE branch_id = ?
                      AND table_session_id = ?
                      AND customer_session_id = ?
                      AND branch_menu_id = ?
                ");

                $stmt->bind_param(
                    "iiii",
                    $branchId,
                    $tableSessionId,
                    $customerSessionId,
                    $branchMenuId
                );

                $stmt->execute();
                $stmt->close();
            }

            elseif ($action === "decrease") {

                $stmt = $conn->prepare("
                    UPDATE customer_cart_items
                    SET quantity = quantity - 1
                    WHERE branch_id = ?
                      AND table_session_id = ?
                      AND customer_session_id = ?
                      AND branch_menu_id = ?
                      AND quantity > 1
                ");

                $stmt->bind_param(
                    "iiii",
                    $branchId,
                    $tableSessionId,
                    $customerSessionId,
                    $branchMenuId
                );

                $stmt->execute();
                $stmt->close();

                $stmt = $conn->prepare("
                    DELETE FROM customer_cart_items
                    WHERE branch_id = ?
                      AND table_session_id = ?
                      AND customer_session_id = ?
                      AND branch_menu_id = ?
                      AND quantity <= 1
                ");

                $stmt->bind_param(
                    "iiii",
                    $branchId,
                    $tableSessionId,
                    $customerSessionId,
                    $branchMenuId
                );

                $stmt->execute();
                $stmt->close();
            }

            elseif ($action === "remove") {

                $stmt = $conn->prepare("
                    DELETE FROM customer_cart_items
                    WHERE branch_id = ?
                      AND table_session_id = ?
                      AND customer_session_id = ?
                      AND branch_menu_id = ?
                ");

                $stmt->bind_param(
                    "iiii",
                    $branchId,
                    $tableSessionId,
                    $customerSessionId,
                    $branchMenuId
                );

                $stmt->execute();
                $stmt->close();
            }
        }

        else {
            throw new Exception("Invalid action.");
        }

    } catch (Throwable $e) {

        $_SESSION["menu_error"] = $e->getMessage();
    }

    header("Location: menu.php");
    exit;
}

// =====================================
// 5. CHECK TABLE FINISHED STATUS
// =====================================

$tableFinishedStatus = null;
$tableFinishedSource = "CUSTOMER";

$tableNumber = (string)$table["table_number"];

// Find latest CLEAN task and determine whether
// the matching notification was generated by Cron.

$stmt = $conn->prepare("
    SELECT
        wt.id,
        wt.status,
        wt.waiter_id,
        wt.created_at,

        EXISTS (
            SELECT 1
            FROM notifications n
            WHERE n.branch_id = wt.branch_id
              AND n.user_id = wt.waiter_id
              AND n.created_at BETWEEN
                  DATE_SUB(wt.created_at, INTERVAL 2 MINUTE)
                  AND
                  DATE_ADD(wt.created_at, INTERVAL 2 MINUTE)
              AND n.message LIKE CONCAT(
                  '%Customer may have left Table ',
                  ?,
                  '%'
              )
        ) AS is_auto

    FROM waiter_tasks wt

    WHERE wt.branch_id = ?
      AND wt.table_session_id = ?
      AND wt.task_type = 'CLEAN'

    ORDER BY wt.id DESC
    LIMIT 1
");

$stmt->bind_param(
    "sii",
    $tableNumber,
    $branchId,
    $tableSessionId
);

$stmt->execute();

$finishedTask = $stmt->get_result()->fetch_assoc();

$stmt->close();

if ($finishedTask) {

    $tableFinishedStatus = $finishedTask["status"];

    if ((int)$finishedTask["is_auto"] === 1) {
        $tableFinishedSource = "AUTO";
    } else {
        $tableFinishedSource = "CUSTOMER";
    }
}

// =====================================
// 6. LOAD ACTIVE CATEGORIES
// =====================================

$categories = [];

$categoryQuery = $conn->query("
    SELECT id, category_name
    FROM menu_categories
    WHERE status = 1
    ORDER BY id ASC
");

while ($row = $categoryQuery->fetch_assoc()) {
    $categories[] = $row;
}

// =====================================
// 7. LOAD AVAILABLE MENUS
// =====================================

$sql = "
    SELECT
        bm.id AS branch_menu_id,
        bm.menu_id,
        bm.menu_type,
        bm.local_name,
        bm.price,
        m.menu_name,
        m.description,
        m.image,
        m.category_id,
        mc.category_name,
        (
            SELECT mi.image_path
            FROM menu_images mi
            WHERE mi.menu_id = m.id
            ORDER BY mi.id ASC
            LIMIT 1
        ) AS extra_image
    FROM branch_menus bm
    INNER JOIN menus m ON m.id = bm.menu_id
    INNER JOIN menu_categories mc ON mc.id = m.category_id
    WHERE bm.branch_id = ?
      AND bm.menu_type = 'GLOBAL'
      AND bm.is_available = 1
      AND m.status = 1
      AND mc.status = 1
    ORDER BY mc.id ASC, m.id ASC
";

$stmt = $conn->prepare($sql);
$stmt->bind_param("i", $branchId);
$stmt->execute();
$menuResult = $stmt->get_result();

$menus = [];

while ($row = $menuResult->fetch_assoc()) {

    $row["display_name"] = $row["menu_name"];

    $row["display_image"] = !empty($row["extra_image"])
        ? $row["extra_image"]
        : $row["image"];

    $menus[] = $row;
}

$stmt->close();

// =====================================
// 8. LOAD CART FROM DATABASE
// =====================================

$cartItems = [];
$totalItems = 0;
$grandTotal = 0;

$stmt = $conn->prepare("
    SELECT
        bm.id AS branch_menu_id,
        bm.price,
        m.menu_name,
        m.description,
        m.image,
        m.category_id,
        mc.category_name,
        cci.quantity,
        (
            SELECT mi.image_path
            FROM menu_images mi
            WHERE mi.menu_id = m.id
            ORDER BY mi.id ASC
            LIMIT 1
        ) AS extra_image
    FROM customer_cart_items cci
    INNER JOIN branch_menus bm ON bm.id = cci.branch_menu_id
    INNER JOIN menus m ON m.id = bm.menu_id
    INNER JOIN menu_categories mc ON mc.id = m.category_id
    WHERE cci.branch_id = ?
      AND cci.table_session_id = ?
      AND cci.customer_session_id = ?
      AND bm.menu_type = 'GLOBAL'
      AND bm.is_available = 1
      AND m.status = 1
      AND mc.status = 1
    ORDER BY mc.id ASC, m.id ASC
");

$stmt->bind_param(
    "iii",
    $branchId,
    $tableSessionId,
    $customerSessionId
);

$stmt->execute();
$cartResult = $stmt->get_result();

while ($row = $cartResult->fetch_assoc()) {

    $quantity = (int)$row["quantity"];
    $price = (float)$row["price"];
    $subtotal = $price * $quantity;

    $row["display_name"] = $row["menu_name"];

    $row["display_image"] = !empty($row["extra_image"])
        ? $row["extra_image"]
        : $row["image"];

    $row["quantity"] = $quantity;
    $row["subtotal"] = $subtotal;

    $cartItems[] = $row;

    $totalItems += $quantity;
    $grandTotal += $subtotal;
}

$stmt->close();

// =====================================
// 9. GROUP MENUS BY CATEGORY
// =====================================

$groupedMenus = [];

foreach ($menus as $menu) {
    $categoryId = (int)$menu["category_id"];
    $groupedMenus[$categoryId][] = $menu;
}

function h($value) {
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES,
        "UTF-8"
    );
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">

<title>Our Menu | Restaurant</title>

<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700;800&family=Playfair+Display:wght@600;700;800&display=swap" rel="stylesheet">

<style>

:root {
    --cream: #f8f5ef;
    --white: #ffffff;
    --dark: #29251f;
    --brown: #49372a;
    --gold: #c49a54;
    --gold-light: #f2e8d6;
    --muted: #91877c;
    --border: #eee7dc;
    --green: #32734b;
}

* { box-sizing: border-box; }

html {
    scroll-behavior: smooth;
    scroll-padding-top: 110px;
}

body {
    margin: 0;
    background: var(--cream);
    color: var(--dark);
    font-family: 'DM Sans', Arial, sans-serif;
}

button, input { font-family: inherit; }
a { -webkit-tap-highlight-color: transparent; }

.hero {
    position: relative;
    overflow: hidden;
    color: white;
    background:
        radial-gradient(circle at 85% 20%, rgba(196,154,84,.30), transparent 30%),
        linear-gradient(120deg, #28231d, #59412e);
    padding: 34px 20px 42px;
}

.hero-inner {
    max-width: 1180px;
    margin: auto;
    position: relative;
    z-index: 1;
}

.hero-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
}

.brand {
    display: flex;
    align-items: center;
    gap: 12px;
}

.brand-icon {
    width: 47px;
    height: 47px;
    display: flex;
    justify-content: center;
    align-items: center;
    border: 1px solid rgba(255,255,255,.35);
    border-radius: 50%;
    color: #e6c78e;
    font-size: 24px;
}

.brand-name {
    font-family: 'Playfair Display', serif;
    font-size: 20px;
    letter-spacing: 1px;
}

.brand-small {
    color: #d8c9b4;
    font-size: 10px;
    letter-spacing: 3px;
    margin-top: 3px;
}

.table-pill {
    padding: 10px 15px;
    border: 1px solid rgba(255,255,255,.25);
    border-radius: 30px;
    color: #f5e8d2;
    background: rgba(255,255,255,.08);
    font-size: 13px;
    font-weight: 700;
}

.hero-main {
    padding-top: 37px;
    max-width: 650px;
}

.eyebrow {
    color: #dfbd80;
    font-size: 11px;
    font-weight: 700;
    letter-spacing: 3px;
    text-transform: uppercase;
}

.hero h1 {
    font-family: 'Playfair Display', serif;
    font-size: clamp(34px, 5vw, 53px);
    line-height: 1.12;
    margin: 12px 0;
    font-weight: 700;
}

.hero h1 span { color: #e2bd7d; }

.hero-description {
    color: #e0d7ca;
    font-size: 14px;
    line-height: 1.8;
    margin: 0;
}

.hero-actions {
    display: flex;
    gap: 10px;
    margin-top: 24px;
    flex-wrap: wrap;
}

.hero-link {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    text-decoration: none;
    background: #f3e5cb;
    color: #49372a;
    border-radius: 30px;
    padding: 11px 17px;
    font-size: 12px;
    font-weight: 800;
    transition: .2s;
}

.hero-link:hover {
    background: white;
    transform: translateY(-2px);
}

.container {
    max-width: 1180px;
    margin: 0 auto;
    padding: 28px 20px 250px;
}

.alert {
    padding: 14px 17px;
    border-radius: 12px;
    margin-bottom: 18px;
    font-size: 13px;
    font-weight: 600;
    line-height: 1.6;
}

.message {
    background: #e8f4e9;
    color: #27623b;
    border: 1px solid #cde5d1;
}

.error {
    background: #fff0ed;
    color: #a33d2e;
    border: 1px solid #f0d1ca;
}

.category-navigation {
    display: flex;
    align-items: center;
    gap: 9px;
    overflow-x: auto;
    padding: 5px 1px 16px;
    margin-bottom: 22px;
    scrollbar-width: none;
}

.category-navigation::-webkit-scrollbar { display: none; }

.category-chip {
    flex: 0 0 auto;
    text-decoration: none;
    color: #6c6258;
    background: white;
    border: 1px solid var(--border);
    border-radius: 30px;
    padding: 11px 18px;
    font-size: 12px;
    font-weight: 700;
    transition: .2s;
}

.category-chip:hover,
.category-chip.active {
    color: white;
    background: var(--brown);
    border-color: var(--brown);
}

.finished-box {
    background: white;
    border: 1px solid var(--border);
    border-radius: 17px;
    padding: 21px;
    margin-bottom: 30px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 18px;
    box-shadow: 0 5px 20px rgba(60,43,25,.035);
}

.finished-content {
    display: flex;
    align-items: center;
    gap: 15px;
}

.finished-icon {
    width: 47px;
    height: 47px;
    flex-shrink: 0;
    display: flex;
    align-items: center;
    justify-content: center;
    border-radius: 14px;
    background: #f5eee3;
    color: #8c6331;
    font-size: 22px;
}

.finished-box h3 {
    margin: 0 0 5px;
    font-family: 'Playfair Display', serif;
    font-size: 18px;
}

.finished-box p {
    color: var(--muted);
    font-size: 12px;
    line-height: 1.6;
    margin: 0;
}

.finished-btn {
    flex-shrink: 0;
    border: none;
    border-radius: 9px;
    padding: 12px 17px;
    background: #8f4c3e;
    color: white;
    font-size: 12px;
    font-weight: 800;
    cursor: pointer;
    transition: .2s;
}

.finished-btn:hover { background: #71382e; }

.finished-btn:disabled {
    background: #aaa39a;
    cursor: not-allowed;
}

.finished-pending {
    color: #a66a18 !important;
    font-weight: 800;
}

.finished-waiting {
    color: #3567a4 !important;
    font-weight: 800;
}

.finished-completed {
    color: #32734b !important;
    font-weight: 800;
}

.section-heading {
    display: flex;
    justify-content: space-between;
    align-items: end;
    gap: 15px;
    margin: 30px 0 18px;
}

.section-heading h2 {
    font-family: 'Playfair Display', serif;
    font-size: 27px;
    margin: 0 0 5px;
}

.section-heading p {
    margin: 0;
    color: var(--muted);
    font-size: 12px;
}

.section-count {
    color: #8d7657;
    background: var(--gold-light);
    border-radius: 20px;
    padding: 7px 12px;
    font-size: 11px;
    font-weight: 800;
}

.category {
    margin-bottom: 38px;
    scroll-margin-top: 105px;
}

.category-title {
    display: flex;
    align-items: center;
    gap: 12px;
    margin-bottom: 18px;
}

.category-title h2 {
    font-family: 'Playfair Display', serif;
    font-size: 23px;
    margin: 0;
}

.category-line {
    height: 1px;
    background: var(--border);
    flex: 1;
}

.menu-grid {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 19px;
}

.menu-card {
    background: white;
    overflow: hidden;
    border-radius: 15px;
    border: 1px solid #eee9e1;
    box-shadow: 0 5px 18px rgba(53,39,24,.045);
    transition: transform .22s, box-shadow .22s;
}

.menu-card:hover {
    transform: translateY(-4px);
    box-shadow: 0 12px 25px rgba(53,39,24,.10);
}

.menu-image-wrap {
    position: relative;
    height: 180px;
    overflow: hidden;
    background: #eee8de;
}

.menu-card img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
    transition: transform .35s;
}

.menu-card:hover img { transform: scale(1.05); }

.image-label {
    position: absolute;
    left: 12px;
    top: 12px;
    background: rgba(255,255,255,.92);
    color: #715535;
    border-radius: 20px;
    padding: 6px 10px;
    font-size: 10px;
    font-weight: 800;
}

.menu-info { padding: 16px; }

.menu-info h3 {
    font-family: 'Playfair Display', serif;
    font-size: 17px;
    margin: 0 0 7px;
    line-height: 1.35;
}

.description {
    color: #958a7d;
    font-size: 11px;
    line-height: 1.6;
    margin: 0;
    min-height: 36px;
}

.menu-bottom {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 8px;
    margin-top: 15px;
}

.price {
    color: #946d35;
    font-size: 16px;
    font-weight: 800;
    white-space: nowrap;
}

.price small {
    font-size: 10px;
    font-weight: 600;
}

.add-btn {
    background: var(--brown);
    color: white;
    border: none;
    border-radius: 8px;
    padding: 10px 12px;
    font-size: 11px;
    font-weight: 800;
    cursor: pointer;
    transition: .2s;
    white-space: nowrap;
}

.add-btn:hover { background: #8a6339; }

.empty {
    text-align: center;
    color: #938779;
    background: white;
    border: 1px dashed #d8cabb;
    border-radius: 14px;
    padding: 35px 20px;
    line-height: 1.7;
    font-size: 13px;
}

.empty-icon {
    font-size: 35px;
    margin-bottom: 10px;
}

.cart-panel {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    z-index: 100;
    background: rgba(255,255,255,.97);
    backdrop-filter: blur(15px);
    border-top: 1px solid var(--border);
    box-shadow: 0 -8px 30px rgba(45,34,23,.09);
    padding: 13px 20px 16px;
}

.cart-content {
    max-width: 1180px;
    margin: auto;
}

.cart-summary {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
}

.cart-left {
    display: flex;
    align-items: center;
    gap: 12px;
}

.cart-icon {
    width: 44px;
    height: 44px;
    background: var(--gold-light);
    color: #76562d;
    border-radius: 13px;
    display: flex;
    align-items: center;
    justify-content: center;
    font-size: 21px;
    position: relative;
}

.cart-badge {
    position: absolute;
    top: -6px;
    right: -6px;
    min-width: 19px;
    height: 19px;
    border-radius: 20px;
    background: #a65e3d;
    color: white;
    font-size: 10px;
    display: flex;
    align-items: center;
    justify-content: center;
    padding: 0 4px;
}

.cart-title {
    font-size: 13px;
    font-weight: 800;
}

.cart-subtitle {
    color: var(--muted);
    font-size: 11px;
    margin-top: 3px;
}

.cart-total {
    font-size: 16px;
    font-weight: 800;
    color: #8d6633;
    text-align: right;
}

.cart-total small {
    display: block;
    color: var(--muted);
    font-size: 9px;
    font-weight: 500;
    margin-top: 3px;
}

.checkout-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    background: var(--brown);
    color: white;
    text-decoration: none;
    padding: 14px 22px;
    border-radius: 10px;
    font-size: 12px;
    font-weight: 800;
    transition: .2s;
    white-space: nowrap;
}

.checkout-btn:hover { background: #805d36; }

.cart-list {
    margin-top: 12px;
    max-height: 145px;
    overflow-y: auto;
    border-top: 1px solid var(--border);
}

.cart-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 12px;
    padding: 10px 0;
    border-bottom: 1px solid #f2eee8;
}

.cart-item-name {
    font-size: 12px;
    font-weight: 700;
}

.cart-item-price {
    color: var(--muted);
    font-size: 10px;
    margin-top: 4px;
}

.quantity-controls {
    display: flex;
    align-items: center;
    gap: 7px;
}

.quantity-controls form { margin: 0; }

.quantity-controls button {
    min-width: 29px;
    height: 29px;
    border: 1px solid #e9e1d5;
    border-radius: 7px;
    background: #f7f3ec;
    color: #574431;
    cursor: pointer;
    font-weight: 800;
}

.quantity-controls button:hover { background: #e9ddca; }

.quantity-number {
    font-size: 12px;
    font-weight: 800;
    min-width: 15px;
    text-align: center;
}

.quantity-controls .remove-btn {
    background: #fff0ed;
    color: #a33d2e;
    border-color: #f1d5cf;
    padding: 0 8px;
    font-size: 10px;
}

@media(max-width: 950px) {
    .menu-grid {
        grid-template-columns: repeat(3, minmax(0, 1fr));
    }
}

@media(max-width: 650px) {

    .hero { padding: 23px 16px 32px; }
    .brand-name { font-size: 17px; }

    .brand-icon {
        width: 40px;
        height: 40px;
        font-size: 20px;
    }

    .table-pill {
        font-size: 11px;
        padding: 9px 12px;
    }

    .hero-main { padding-top: 29px; }
    .hero h1 { font-size: 36px; }

    .container { padding: 19px 13px 250px; }

    .menu-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 11px;
    }

    .menu-image-wrap { height: 130px; }
    .menu-info { padding: 11px; }
    .menu-info h3 { font-size: 14px; }

    .description {
        font-size: 10px;
        min-height: 34px;
    }

    .menu-bottom {
        align-items: flex-start;
        flex-direction: column;
        gap: 10px;
    }

    .add-btn { width: 100%; }
    .price { font-size: 14px; }

    .finished-box {
        align-items: flex-start;
        flex-direction: column;
        padding: 16px;
    }

    .finished-btn { width: 100%; }
    .section-heading h2 { font-size: 23px; }
    .category-title h2 { font-size: 20px; }

    .cart-panel { padding: 11px 12px 13px; }
    .cart-summary { gap: 8px; }
    .cart-left { gap: 8px; }

    .cart-icon {
        width: 38px;
        height: 38px;
        font-size: 18px;
    }

    .cart-title { font-size: 11px; }
    .cart-subtitle { font-size: 9px; }
    .cart-total { font-size: 12px; }

    .checkout-btn {
        padding: 12px 13px;
        font-size: 10px;
    }
}

@media(max-width: 370px) {
    .menu-image-wrap { height: 110px; }
    .hero h1 { font-size: 31px; }
    .cart-total { display: none; }
}

</style>

</head>

<body>

<header class="hero">

    <div class="hero-inner">

        <div class="hero-top">

            <div class="brand">

                <div class="brand-icon">✦</div>

                <div>
                    <div class="brand-name">RESTAURANT</div>
                    <div class="brand-small">FOOD & HOSPITALITY</div>
                </div>

            </div>

            <div class="table-pill">
                TABLE <?= h($table["table_number"]) ?>
            </div>

        </div>

        <div class="hero-main">

            <div class="eyebrow">WELCOME TO OUR RESTAURANT</div>

            <h1>
                Good Food.<br>
                <span>Good Moments.</span>
            </h1>

            <p class="hero-description">
                Discover our delicious menu, choose your favorites
                and enjoy a wonderful dining experience.
            </p>

            <div class="hero-actions">

                <a href="order_history.php" class="hero-link">
                    📋 My Order History
                </a>

            </div>

        </div>

    </div>

</header>

<main class="container">

    <?php if ($message): ?>
        <div class="alert message">
            ✓ <?= h($message) ?>
        </div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="alert error">
            ⚠ <?= h($error) ?>
        </div>
    <?php endif; ?>

    <?php if (!empty($categories)): ?>

        <nav class="category-navigation">

            <a href="#menu-start" class="category-chip active">
                All Menu
            </a>

            <?php foreach ($categories as $category): ?>

                <?php
                $categoryId = (int)$category["id"];

                if (empty($groupedMenus[$categoryId])) {
                    continue;
                }
                ?>

                <a
                    href="#category-<?= $categoryId ?>"
                    class="category-chip"
                >
                    <?= h($category["category_name"]) ?>
                </a>

            <?php endforeach; ?>

        </nav>

    <?php endif; ?>

    <!-- =====================================
         TABLE FINISHED STATUS
    ====================================== -->

    <section class="finished-box">

        <div class="finished-content">

            <div class="finished-icon">✓</div>

            <div>

                <h3>Finished Dining?</h3>

                <?php if ($tableFinishedStatus === null): ?>

                    <p>
                        Table မှ ထွက်ခွာတော့မယ်ဆိုရင် Table Finished ကိုနှိပ်ပေးပါ။
                    </p>

                <?php elseif ($tableFinishedStatus === "PENDING"): ?>

                    <?php if ($tableFinishedSource === "AUTO"): ?>

                        <p class="finished-pending">
                            ✓ Staff has been notified automatically.
                            The waiter will check your table. Please wait.
                        </p>

                    <?php else: ?>

                        <p class="finished-pending">
                            ✓ Your request has been sent to the waiter.
                            Please wait for the staff.
                        </p>

                    <?php endif; ?>

                <?php elseif ($tableFinishedStatus === "WAITING_COUNTER"): ?>

                    <p class="finished-waiting">
                        ✓ The waiter has checked your table.
                        Counter has been notified.
                    </p>

                <?php elseif ($tableFinishedStatus === "COMPLETED"): ?>

                    <p class="finished-completed">
                        ✓ Your table session has been completed.
                    </p>

                <?php else: ?>

                    <p>
                        Please contact the restaurant staff if you need assistance.
                    </p>

                <?php endif; ?>

            </div>

        </div>

        <div>

            <?php if ($tableFinishedStatus === null): ?>

                <form method="POST"
                      onsubmit="return confirm('Are you sure you have finished dining?');">

                    <input
                        type="hidden"
                        name="csrf_token"
                        value="<?= h($csrfToken) ?>"
                    >

                    <input
                        type="hidden"
                        name="action"
                        value="table_finished"
                    >

                    <button type="submit" class="finished-btn">
                        ✓ Table Finished
                    </button>

                </form>

            <?php elseif ($tableFinishedStatus === "PENDING"): ?>

                <?php if ($tableFinishedSource === "AUTO"): ?>

                    <button class="finished-btn" disabled>
                        Staff Notified
                    </button>

                <?php else: ?>

                    <button class="finished-btn" disabled>
                        Request Sent
                    </button>

                <?php endif; ?>

            <?php elseif ($tableFinishedStatus === "WAITING_COUNTER"): ?>

                <button class="finished-btn" disabled>
                    Waiting for Counter
                </button>

            <?php elseif ($tableFinishedStatus === "COMPLETED"): ?>

                <button class="finished-btn" disabled>
                    Session Completed
                </button>

            <?php else: ?>

                <button class="finished-btn" disabled>
                    Request Pending
                </button>

            <?php endif; ?>

        </div>

    </section>

    <div class="section-heading" id="menu-start">

        <div>
            <h2>Explore Our Menu</h2>
            <p>Freshly prepared, just for you.</p>
        </div>

        <div class="section-count">
            <?= count($menus) ?> ITEMS
        </div>

    </div>

    <?php if (empty($menus)): ?>

        <div class="empty">
            <div class="empty-icon">🍽️</div>
            <strong>No Menu Available</strong>
            <div>
                There are currently no available menu items.
                Please check again later.
            </div>
        </div>

    <?php else: ?>

        <?php foreach ($categories as $category): ?>

            <?php
            $categoryId = (int)$category["id"];

            if (empty($groupedMenus[$categoryId])) {
                continue;
            }
            ?>

            <section
                class="category"
                id="category-<?= $categoryId ?>"
            >

                <div class="category-title">
                    <h2><?= h($category["category_name"]) ?></h2>
                    <div class="category-line"></div>
                </div>

                <div class="menu-grid">

                    <?php foreach ($groupedMenus[$categoryId] as $menu): ?>

                        <?php
                        $imagePath = menuImageUrl(
                            $menu["display_image"] ?? ""
                        );
                        ?>

                        <article class="menu-card">

                            <div class="menu-image-wrap">

                                <img
                                    src="<?= h($imagePath) ?>"
                                    alt="<?= h($menu["display_name"]) ?>"
                                    loading="lazy"
                                    onerror="this.onerror=null;this.src='data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22400%22 height=%22200%22%3E%3Crect width=%22100%25%22 height=%22100%25%22 fill=%22%23eee8de%22/%3E%3Ctext x=%2250%25%22 y=%2250%25%22 text-anchor=%22middle%22 dominant-baseline=%22middle%22 fill=%22%23776550%22 font-size=%2220%22%3ENo Image%3C/text%3E%3C/svg%3E';"
                                >

                                <span class="image-label">
                                    FRESH & DELICIOUS
                                </span>

                            </div>

                            <div class="menu-info">

                                <h3>
                                    <?= h($menu["display_name"]) ?>
                                </h3>

                                <p class="description">
                                    <?= h($menu["description"] ?? "") ?>
                                </p>

                                <div class="menu-bottom">

                                    <div class="price">
                                        <?= number_format((float)$menu["price"], 0) ?>
                                        <small>MMK</small>
                                    </div>

                                    <form method="POST">

                                        <input
                                            type="hidden"
                                            name="csrf_token"
                                            value="<?= h($csrfToken) ?>"
                                        >

                                        <input
                                            type="hidden"
                                            name="action"
                                            value="add"
                                        >

                                        <input
                                            type="hidden"
                                            name="branch_menu_id"
                                            value="<?= (int)$menu["branch_menu_id"] ?>"
                                        >

                                        <button type="submit" class="add-btn">
                                            + Add
                                        </button>

                                    </form>

                                </div>

                            </div>

                        </article>

                    <?php endforeach; ?>

                </div>

            </section>

        <?php endforeach; ?>

    <?php endif; ?>

</main>

<div class="cart-panel">

    <div class="cart-content">

        <div class="cart-summary">

            <div class="cart-left">

                <div class="cart-icon">

                    🛒

                    <?php if ($totalItems > 0): ?>
                        <span class="cart-badge">
                            <?= $totalItems ?>
                        </span>
                    <?php endif; ?>

                </div>

                <div>

                    <div class="cart-title">
                        MY CART · <?= $totalItems ?> ITEMS
                    </div>

                    <div class="cart-subtitle">
                        Your selected favorites
                    </div>

                </div>

            </div>

            <div class="cart-total">

                <?= number_format($grandTotal, 0) ?> MMK

                <small>GRAND TOTAL</small>

            </div>

            <?php if (!empty($cartItems) && $grandTotal > 0): ?>

                <a href="checkout.php" class="checkout-btn">
                    Checkout →
                </a>

            <?php else: ?>

                <span
                    class="checkout-btn"
                    style="opacity:.45;cursor:not-allowed;"
                >
                    Checkout →
                </span>

            <?php endif; ?>

        </div>

        <div class="cart-list">

            <?php if (empty($cartItems)): ?>

                <div class="empty" style="padding:12px;">
                    Your cart is empty. Add something delicious!
                </div>

            <?php else: ?>

                <?php foreach ($cartItems as $item): ?>

                    <div class="cart-row">

                        <div>

                            <div class="cart-item-name">
                                <?= h($item["display_name"]) ?>
                            </div>

                            <div class="cart-item-price">
                                <?= number_format((float)$item["price"], 0) ?>
                                × <?= (int)$item["quantity"] ?>
                                = <?= number_format($item["subtotal"], 0) ?> MMK
                            </div>

                        </div>

                        <div class="quantity-controls">

                            <form method="POST">

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= h($csrfToken) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="decrease"
                                >

                                <input
                                    type="hidden"
                                    name="branch_menu_id"
                                    value="<?= (int)$item["branch_menu_id"] ?>"
                                >

                                <button type="submit">−</button>

                            </form>

                            <span class="quantity-number">
                                <?= (int)$item["quantity"] ?>
                            </span>

                            <form method="POST">

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= h($csrfToken) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="increase"
                                >

                                <input
                                    type="hidden"
                                    name="branch_menu_id"
                                    value="<?= (int)$item["branch_menu_id"] ?>"
                                >

                                <button type="submit">+</button>

                            </form>

                            <form method="POST">

                                <input
                                    type="hidden"
                                    name="csrf_token"
                                    value="<?= h($csrfToken) ?>"
                                >

                                <input
                                    type="hidden"
                                    name="action"
                                    value="remove"
                                >

                                <input
                                    type="hidden"
                                    name="branch_menu_id"
                                    value="<?= (int)$item["branch_menu_id"] ?>"
                                >

                                <button type="submit" class="remove-btn">
                                    Remove
                                </button>

                            </form>

                        </div>

                    </div>

                <?php endforeach; ?>

            <?php endif; ?>

        </div>

    </div>

</div>

<!-- =====================================
     CUSTOMER ACTIVITY HEARTBEAT
====================================== -->

<script>
(function () {

    "use strict";

    const csrfToken = <?= json_encode($csrfToken) ?>;

    let lastHeartbeat = 0;
    let heartbeatRunning = false;

    const heartbeatUrl = "heartbeat.php";

    async function sendHeartbeat(force = false) {

        if (document.visibilityState !== "visible") {
            return;
        }

        if (heartbeatRunning) {
            return;
        }

        const now = Date.now();

        if (!force && now - lastHeartbeat < 30000) {
            return;
        }

        heartbeatRunning = true;

        try {

            const body = new URLSearchParams();

            body.append("csrf_token", csrfToken);

            const response = await fetch(heartbeatUrl, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/x-www-form-urlencoded"
                },
                body: body.toString(),
                cache: "no-store"
            });

            if (response.ok) {
                lastHeartbeat = Date.now();
            }

        } catch (error) {

            // Retry on next heartbeat.

        } finally {

            heartbeatRunning = false;
        }
    }

    // First heartbeat after page loads.
    sendHeartbeat(true);

    // Every 60 seconds while page is visible.
    setInterval(function () {
        sendHeartbeat();
    }, 60000);

    // When customer returns to the menu tab.
    document.addEventListener("visibilitychange", function () {

        if (document.visibilityState === "visible") {
            sendHeartbeat(true);
        }

    });

    // Record customer interaction.
    let interactionTimer = null;

    function recordInteraction() {

        if (interactionTimer !== null) {
            return;
        }

        interactionTimer = setTimeout(function () {

            interactionTimer = null;
            sendHeartbeat();

        }, 1000);
    }

    document.addEventListener("click", recordInteraction, {
        passive: true
    });

    document.addEventListener("touchstart", recordInteraction, {
        passive: true
    });

    document.addEventListener("keydown", recordInteraction, {
        passive: true
    });

    document.addEventListener("scroll", recordInteraction, {
        passive: true
    });

})();
</script>

</body>
</html>

<?php
$conn->close();
?>
