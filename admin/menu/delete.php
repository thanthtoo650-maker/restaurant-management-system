
<?php
session_start();

require_once "../../config/database.php";

// Check Login
if (!isset($_SESSION["user_id"])) {
    header("Location: ../../auth/login.php");
    exit;
}

// Check Admin Role
if (!in_array($_SESSION["role"], ["ADMIN", "SUPER_ADMIN"])) {
    die("Access Denied!");
}

// Only allow POST request
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: index.php");
    exit;
}

// Verify CSRF Token
if (
    !isset($_POST["csrf_token"]) ||
    !isset($_SESSION["menu_delete_csrf"]) ||
    !hash_equals(
        $_SESSION["menu_delete_csrf"],
        $_POST["csrf_token"]
    )
) {
    die("Invalid Security Token!");
}

// Validate Menu ID
$menuId = filter_input(INPUT_POST, "id", FILTER_VALIDATE_INT);

if (!$menuId || $menuId <= 0) {
    $_SESSION["menu_message"] = "Invalid menu ID.";
    $_SESSION["menu_message_type"] = "error";

    header("Location: index.php");
    exit;
}

$imagePath = null;

try {

    $conn->begin_transaction();

    // Get Menu Information
    $stmt = $conn->prepare("
        SELECT id, image
        FROM menus
        WHERE id = ?
        FOR UPDATE
    ");

    $stmt->bind_param("i", $menuId);
    $stmt->execute();

    $result = $stmt->get_result();
    $menu = $result->fetch_assoc();
    $stmt->close();

    if (!$menu) {
        throw new Exception("Menu not found.");
    }

    $imagePath = $menu["image"];

    // Check whether this menu has been used in an order
    $stmt = $conn->prepare("
        SELECT COUNT(*) AS total
        FROM order_items oi
        INNER JOIN branch_menus bm
            ON oi.branch_menu_id = bm.id
        WHERE bm.menu_id = ?
    ");

    $stmt->bind_param("i", $menuId);
    $stmt->execute();

    $usage = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    if ((int)$usage["total"] > 0) {

        // Menu has order history.
        // Keep the menu record and make it unavailable.

        $stmt = $conn->prepare("
            UPDATE menus
            SET status = 0
            WHERE id = ?
        ");

        $stmt->bind_param("i", $menuId);
        $stmt->execute();
        $stmt->close();

        $stmt = $conn->prepare("
            UPDATE branch_menus
            SET is_available = 0
            WHERE menu_id = ?
        ");

        $stmt->bind_param("i", $menuId);
        $stmt->execute();
        $stmt->close();

        $conn->commit();

        $_SESSION["menu_message"] =
            "This menu has order history, so it was marked as unavailable.";

        $_SESSION["menu_message_type"] = "success";

    } else {

        // No order history.
        // Delete branch menu records first.

        $stmt = $conn->prepare("
            DELETE FROM branch_menus
            WHERE menu_id = ?
        ");

        $stmt->bind_param("i", $menuId);
        $stmt->execute();
        $stmt->close();

        // Delete menu
        $stmt = $conn->prepare("
            DELETE FROM menus
            WHERE id = ?
        ");

        $stmt->bind_param("i", $menuId);
        $stmt->execute();
        $stmt->close();

        $conn->commit();

        // Delete image file after successful database deletion
        if (!empty($imagePath)) {

            $projectRoot = dirname(__DIR__, 2);

            $relativePath = ltrim($imagePath, "/\\");

            $fullImagePath = $projectRoot . DIRECTORY_SEPARATOR .
                str_replace(
                    ["/", "\\"],
                    DIRECTORY_SEPARATOR,
                    $relativePath
                );

            $realRoot = realpath($projectRoot);
            $realImage = realpath($fullImagePath);

            if (
                $realRoot !== false &&
                $realImage !== false &&
                strpos(
                    $realImage,
                    $realRoot . DIRECTORY_SEPARATOR
                ) === 0 &&
                is_file($realImage)
            ) {
                unlink($realImage);
            }
        }

        $_SESSION["menu_message"] =
            "Menu deleted successfully.";

        $_SESSION["menu_message_type"] = "success";
    }

} catch (Throwable $e) {

    $conn->rollback();

    $_SESSION["menu_message"] =
        "Unable to delete menu. " . $e->getMessage();

    $_SESSION["menu_message_type"] = "error";
}

header("Location: index.php");
exit;
