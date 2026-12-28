<?php
session_start();

require_once "../config/database.php";

header("Content-Type: application/json; charset=utf-8");

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode(["success" => false]);
    exit;
}

if (
    empty($_SESSION["customer_token"]) ||
    empty($_SESSION["customer_session_id"]) ||
    empty($_SESSION["customer_table_session_id"]) ||
    empty($_SESSION["menu_csrf"]) ||
    empty($_POST["csrf_token"])
) {
    http_response_code(401);
    echo json_encode(["success" => false]);
    exit;
}

if (!hash_equals(
    $_SESSION["menu_csrf"],
    (string)$_POST["csrf_token"]
)) {
    http_response_code(403);
    echo json_encode(["success" => false]);
    exit;
}

$customerToken = $_SESSION["customer_token"];
$customerSessionId = (int)$_SESSION["customer_session_id"];
$tableSessionId = (int)$_SESSION["customer_table_session_id"];

try {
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

    $updated = ($stmt->affected_rows > 0);
    $stmt->close();

    echo json_encode([
        "success" => $updated
    ]);

} catch (Throwable $e) {
    http_response_code(500);

    error_log("[CUSTOMER_HEARTBEAT_ERROR] " . $e->getMessage());

    echo json_encode([
        "success" => false
    ]);
}

$conn->close();
