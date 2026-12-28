<?php
session_start();

require_once "../config/database.php";

header("Content-Type: application/json; charset=utf-8");
header("Cache-Control: no-store, no-cache, must-revalidate");

date_default_timezone_set("Asia/Yangon");

// ============================================
// 1. REQUEST METHOD
// ============================================

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);

    echo json_encode([
        "success" => false,
        "message" => "Method not allowed"
    ]);

    exit;
}

// ============================================
// 2. CUSTOMER SESSION VALIDATION
// ============================================

if (
    empty($_SESSION["customer_token"]) ||
    empty($_SESSION["customer_session_id"]) ||
    empty($_SESSION["customer_table_session_id"]) ||
    empty($_SESSION["menu_csrf"]) ||
    empty($_POST["csrf_token"])
) {
    http_response_code(401);

    echo json_encode([
        "success" => false,
        "message" => "Invalid customer session"
    ]);

    exit;
}

// ============================================
// 3. CSRF VALIDATION
// ============================================

if (!hash_equals(
    (string)$_SESSION["menu_csrf"],
    (string)$_POST["csrf_token"]
)) {
    http_response_code(403);

    echo json_encode([
        "success" => false,
        "message" => "Invalid CSRF token"
    ]);

    exit;
}

// ============================================
// 4. CUSTOMER INFORMATION
// ============================================

$customerToken = (string)$_SESSION["customer_token"];

$customerSessionId =
    (int)$_SESSION["customer_session_id"];

$tableSessionId =
    (int)$_SESSION["customer_table_session_id"];

$transactionStarted = false;

try {

    // ========================================
    // 5. START TRANSACTION
    // ========================================

    $conn->begin_transaction();
    $transactionStarted = true;

    // ========================================
    // 6. LOCK TABLE SESSION
    //
    // Cron uses the same table_sessions lock.
    // This helps serialize heartbeat and cron.
    // ========================================

    $stmt = $conn->prepare("
        SELECT id, status
        FROM table_sessions
        WHERE id = ?
          AND status = 'ACTIVE'
        LIMIT 1
        FOR UPDATE
    ");

    $stmt->bind_param(
        "i",
        $tableSessionId
    );

    $stmt->execute();

    $tableSession = $stmt->get_result()->fetch_assoc();

    $stmt->close();

    if (!$tableSession) {

        $conn->rollback();
        $transactionStarted = false;

        http_response_code(409);

        echo json_encode([
            "success" => false,
            "message" => "Table session is no longer active"
        ]);

        exit;
    }

    // ========================================
    // 7. UPDATE CUSTOMER ACTIVITY
    // ========================================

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

    // ========================================
    // 8. COMMIT
    // ========================================

    $conn->commit();
    $transactionStarted = false;

    if (!$updated) {
        http_response_code(409);
    }

    echo json_encode([
        "success" => $updated
    ]);

} catch (Throwable $e) {

    if ($transactionStarted) {
        try {
            $conn->rollback();
        } catch (Throwable $rollbackError) {
            error_log(
                "[CUSTOMER_HEARTBEAT_ROLLBACK_ERROR] "
                . $rollbackError->getMessage()
            );
        }
    }

    http_response_code(500);

    error_log(
        "[CUSTOMER_HEARTBEAT_ERROR] "
        . $e->getMessage()
    );

    echo json_encode([
        "success" => false,
        "message" => "Heartbeat failed"
    ]);
}

$conn->close();
