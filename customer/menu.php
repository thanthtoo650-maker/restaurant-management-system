
<?php
session_start();

require_once "../config/database.php";

$branchId = 1;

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
$customerSessionId = (int) $_SESSION["customer_session_id"];
$tableSessionId = (int) $_SESSION["customer_table_session_id"];
$tableId = (int) $_SESSION["customer_table_id"];

// Verify active customer session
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

                // Lock the active table session.
                // This prevents multiple customers from creating
                // duplicate CLEAN tasks simultaneously.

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

                // Check whether a CLEAN request already exists.

                $stmt = $conn->prepare("
                    SELECT id, status
                    FROM waiter_tasks
                    WHERE branch_id = ?
                      AND table_session_id = ?
                      AND task_type = 'CLEAN'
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

                if ($existingTask) {
                    throw new Exception(
                        "Your table has already been reported as finished. Please wait for the staff."
                    );
                }

                // Find the assigned active waiter.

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

                $waiterId = (int) $waiter["waiter_id"];

                // Create CLEAN task for waiter.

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

                // Notify assigned waiter.

                $tableNumber = (string) $table["table_number"];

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

            // ADD TO CART

            if ($action === "add") {

                $stmt = $conn->prepare("
                    SELECT bm.id
                    FROM branch_menus bm
                    INNER JOIN menus m
                        ON m.id = bm.menu_id
                    INNER JOIN menu_categories mc
                        ON mc.id = m.category_id
                    WHERE bm.id = ?
                      AND bm.branch_id = ?
                      AND bm.menu_type = 'GLOBAL'
                      AND bm.is_available = 1
                      AND m.status = 1
                      AND mc.status = 1
                    LIMIT 1
                ");

                $stmt->bind_param("ii", $branchMenuId, $branchId);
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

            // INCREASE QUANTITY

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

            // DECREASE QUANTITY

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

                // Delete item if quantity is 1.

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

            // REMOVE ITEM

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

$stmt = $conn->prepare("
    SELECT status
    FROM waiter_tasks
    WHERE branch_id = ?
      AND table_session_id = ?
      AND task_type = 'CLEAN'
    LIMIT 1
");

$stmt->bind_param(
    "ii",
    $branchId,
    $tableSessionId
);

$stmt->execute();

$finishedTask = $stmt->get_result()->fetch_assoc();
$stmt->close();

if ($finishedTask) {
    $tableFinishedStatus = $finishedTask["status"];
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

    INNER JOIN menus m
        ON m.id = bm.menu_id

    INNER JOIN menu_categories mc
        ON mc.id = m.category_id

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

    $row["display_image"] =
        !empty($row["extra_image"])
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

    INNER JOIN branch_menus bm
        ON bm.id = cci.branch_menu_id

    INNER JOIN menus m
        ON m.id = bm.menu_id

    INNER JOIN menu_categories mc
        ON mc.id = m.category_id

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

    $quantity = (int) $row["quantity"];
    $price = (float) $row["price"];
    $subtotal = $price * $quantity;

    $row["display_name"] = $row["menu_name"];

    $row["display_image"] =
        !empty($row["extra_image"])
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

    $categoryId = (int) $menu["category_id"];

    $groupedMenus[$categoryId][] = $menu;
}

function h($value)
{
    return htmlspecialchars(
        (string) $value,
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

<title>Restaurant Menu</title>

<style>

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: #f5f6fa;
    font-family: Arial, sans-serif;
    color: #222;
}

.header {
    background: #172554;
    color: white;
    padding: 22px 16px;
}

.header-content {
    max-width: 1100px;
    margin: auto;
}

.header h1 {
    margin: 0 0 10px;
}

.header p {
    margin: 5px 0;
    color: #dbeafe;
}

.header-links {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-top: 18px;
}

.header-link {
    display: inline-block;
    padding: 10px 16px;
    background: #ffffff;
    color: #172554;
    text-decoration: none;
    border-radius: 8px;
    font-weight: bold;
    font-size: 14px;
}

.header-link:hover {
    background: #dbeafe;
}

.container {
    max-width: 1100px;
    margin: 25px auto;
    padding: 0 15px 200px;
}

.message {
    padding: 12px;
    margin-bottom: 15px;
    border-radius: 8px;
    background: #dcfce7;
    color: #166534;
}

.error {
    padding: 12px;
    margin-bottom: 15px;
    border-radius: 8px;
    background: #fee2e2;
    color: #991b1b;
}

.finished-box {
    background: white;
    border-radius: 12px;
    padding: 18px;
    margin-bottom: 25px;
    box-shadow: 0 2px 10px rgba(0,0,0,0.06);
}

.finished-box h3 {
    color: #172554;
    margin-bottom: 8px;
}

.finished-box p {
    color: #666;
    line-height: 1.6;
    margin: 8px 0;
}

.finished-btn {
    width: 100%;
    max-width: 320px;
    background: #dc3545;
    color: white;
    font-weight: bold;
    padding: 13px 18px;
    margin-top: 10px;
}

.finished-btn:hover {
    background: #b91c1c;
}

.finished-btn:disabled {
    background: #9ca3af;
    cursor: not-allowed;
}

.finished-pending {
    color: #b45309 !important;
    font-weight: bold;
}

.finished-waiting {
    color: #1d4ed8 !important;
    font-weight: bold;
}

.finished-completed {
    color: #15803d !important;
    font-weight: bold;
}

.category {
    margin-bottom: 35px;
}

.category h2 {
    border-bottom: 2px solid #e5e7eb;
    padding-bottom: 12px;
    color: #172554;
}

.menu-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
    gap: 18px;
}

.menu-card {
    background: white;
    border-radius: 12px;
    overflow: hidden;
    box-shadow: 0 2px 10px rgba(0,0,0,0.07);
}

.menu-card img {
    width: 100%;
    height: 165px;
    object-fit: cover;
    background: #e5e7eb;
}

.menu-info {
    padding: 15px;
}

.menu-info h3 {
    margin: 0 0 8px;
}

.description {
    color: #666;
    font-size: 14px;
    min-height: 38px;
}

.price {
    color: #15803d;
    font-weight: bold;
    font-size: 19px;
    margin: 12px 0;
}

button {
    cursor: pointer;
    border: none;
    border-radius: 7px;
    padding: 10px 14px;
    font-size: 14px;
}

.add-btn {
    width: 100%;
    background: #172554;
    color: white;
}

.add-btn:hover {
    background: #1e40af;
}

.cart-panel {
    position: fixed;
    bottom: 0;
    left: 0;
    right: 0;
    background: white;
    padding: 14px 18px;
    box-shadow: 0 -3px 15px rgba(0,0,0,0.12);
    z-index: 10;
}

.cart-content {
    max-width: 1100px;
    margin: auto;
}

.cart-summary {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 15px;
    flex-wrap: wrap;
}

.cart-total {
    font-size: 19px;
    font-weight: bold;
    color: #15803d;
}

.cart-list {
    margin-top: 12px;
    max-height: 220px;
    overflow-y: auto;
}

.cart-row {
    display: flex;
    justify-content: space-between;
    align-items: center;
    gap: 10px;
    padding: 9px 0;
    border-top: 1px solid #eee;
    flex-wrap: wrap;
}

.quantity-controls {
    display: flex;
    align-items: center;
    gap: 8px;
}

.quantity-controls button {
    background: #e5e7eb;
    min-width: 32px;
}

.remove-btn {
    color: #b91c1c;
    background: #fee2e2;
}

.checkout-btn {
    display: inline-block;
    background: #15803d;
    color: white;
    text-decoration: none;
    padding: 12px 22px;
    border-radius: 8px;
    font-weight: bold;
    text-align: center;
}

.checkout-btn:hover {
    background: #166534;
}

.empty {
    color: #777;
    padding: 20px 0;
}

@media(max-width: 500px) {

    .menu-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 10px;
    }

    .menu-card img {
        height: 125px;
    }

    .menu-info {
        padding: 10px;
    }

    .menu-info h3 {
        font-size: 15px;
    }

    .description {
        font-size: 12px;
    }

    .price {
        font-size: 16px;
    }

    .checkout-btn {
        padding: 11px 14px;
        font-size: 13px;
    }

    .finished-btn {
        max-width: 100%;
    }
}

</style>

</head>

<body>

<header class="header">

    <div class="header-content">

        <h1>Restaurant Menu</h1>

        <p>
            Table:
            <?= h($table["table_number"]) ?>
        </p>

        <p>
            Customer Number:
            <?= h($_SESSION["customer_number"] ?? $customerSessionId) ?>
        </p>

        <div class="header-links">

            <a href="order_history.php" class="header-link">
                📋 My Order History
            </a>

        </div>

    </div>

</header>

<main class="container">

    <?php if ($message): ?>
        <div class="message"><?= h($message) ?></div>
    <?php endif; ?>

    <?php if ($error): ?>
        <div class="error"><?= h($error) ?></div>
    <?php endif; ?>

    <!-- TABLE FINISHED REQUEST -->

    <section class="finished-box">

        <h3>Finished Dining?</h3>

        <?php if ($tableFinishedStatus === null): ?>

            <p>
                If you have finished dining, press the button below.
                The waiter assigned to your table will be notified.
            </p>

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

                <button
                    type="submit"
                    class="finished-btn"
                >
                    ✓ Table Finished
                </button>

            </form>

        <?php elseif ($tableFinishedStatus === "PENDING"): ?>

            <p class="finished-pending">
                ✓ Your request has been sent to the waiter.
            </p>

            <p>
                Please wait. The waiter will come and check your table.
            </p>

            <button class="finished-btn" disabled>
                Request Already Sent
            </button>

        <?php elseif ($tableFinishedStatus === "WAITING_COUNTER"): ?>

            <p class="finished-waiting">
                ✓ The waiter has checked your table.
            </p>

            <p>
                The counter has been notified. Please wait for the staff.
            </p>

            <button class="finished-btn" disabled>
                Waiting for Counter
            </button>

        <?php elseif ($tableFinishedStatus === "COMPLETED"): ?>

            <p class="finished-completed">
                ✓ Your table session has been completed.
            </p>

            <button class="finished-btn" disabled>
                Table Session Completed
            </button>

        <?php endif; ?>

    </section>

    <?php if (empty($menus)): ?>

        <div class="empty">
            No available menu items at the moment.
        </div>

    <?php else: ?>

        <?php foreach ($categories as $category): ?>

            <?php
            $categoryId = (int) $category["id"];

            if (empty($groupedMenus[$categoryId])) {
                continue;
            }
            ?>

            <section class="category">

                <h2><?= h($category["category_name"]) ?></h2>

                <div class="menu-grid">

                    <?php foreach ($groupedMenus[$categoryId] as $menu): ?>

                        <?php
                        $imagePath = $menu["display_image"] ?? "";

                        if (empty($imagePath)) {
                            $imagePath = "../assets/images/no-image.png";
                        }
                        ?>

                        <article class="menu-card">

                            <img
                                src="<?= h($imagePath) ?>"
                                alt="<?= h($menu["display_name"]) ?>"
                                onerror="this.onerror=null;this.src='data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22400%22 height=%22200%22%3E%3Crect width=%22100%25%22 height=%22100%25%22 fill=%22%23e5e7eb%22/%3E%3Ctext x=%2250%25%22 y=%2250%25%22 text-anchor=%22middle%22 dominant-baseline=%22middle%22 fill=%22%23666%22 font-size=%2220%22%3ENo Image%3C/text%3E%3C/svg%3E';"
                            >

                            <div class="menu-info">

                                <h3><?= h($menu["display_name"]) ?></h3>

                                <p class="description">
                                    <?= h($menu["description"] ?? "") ?>
                                </p>

                                <div class="price">
                                    <?= number_format((float) $menu["price"], 0) ?> MMK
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
                                        value="<?= (int) $menu["branch_menu_id"] ?>"
                                    >

                                    <button class="add-btn" type="submit">
                                        + Add to Cart
                                    </button>

                                </form>

                            </div>

                        </article>

                    <?php endforeach; ?>

                </div>

            </section>

        <?php endforeach; ?>

    <?php endif; ?>

</main>

<!-- CART PANEL -->

<div class="cart-panel">

    <div class="cart-content">

        <div class="cart-summary">

            <div>
                <strong>My Cart</strong>
                <div><?= $totalItems ?> Items</div>
            </div>

            <div class="cart-total">
                <?= number_format($grandTotal, 0) ?> MMK
            </div>

            <?php if (!empty($cartItems) && $grandTotal > 0): ?>

                <a href="checkout.php" class="checkout-btn">
                    Proceed to Checkout →
                </a>

            <?php endif; ?>

        </div>

        <div class="cart-list">

            <?php if (empty($cartItems)): ?>

                <div class="empty">
                    Your cart is empty.
                </div>

            <?php else: ?>

                <?php foreach ($cartItems as $item): ?>

                    <div class="cart-row">

                        <div>

                            <strong><?= h($item["display_name"]) ?></strong>

                            <div>
                                <?= number_format((float) $item["price"], 0) ?>
                                × <?= (int) $item["quantity"] ?>
                                =
                                <?= number_format($item["subtotal"], 0) ?> MMK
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
                                    value="<?= (int) $item["branch_menu_id"] ?>"
                                >

                                <button type="submit">−</button>

                            </form>

                            <strong><?= (int) $item["quantity"] ?></strong>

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
                                    value="<?= (int) $item["branch_menu_id"] ?>"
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
                                    value="<?= (int) $item["branch_menu_id"] ?>"
                                >

                                <button class="remove-btn" type="submit">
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

</body>
</html>

<?php
$conn->close();
?>
