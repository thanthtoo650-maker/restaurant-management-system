<?php

// This script must run from Railway Cron / CLI only.
if (PHP_SAPI !== "cli") {
    http_response_code(403);
    exit("Forbidden");
}

require_once __DIR__ . "/../config/database.php";

date_default_timezone_set("Asia/Yangon");

$branchId = 1;
$processed = 0;
$skipped = 0;

try {

    // Find table sessions where every ACTIVE customer is inactive
    // for at least 15 minutes.
    $stmt = $conn->prepare("
        SELECT ts.id
        FROM table_sessions ts
        WHERE ts.branch_id = ?
          AND ts.status = 'ACTIVE'

          AND EXISTS (
              SELECT 1
              FROM customer_sessions cs
              WHERE cs.table_session_id = ts.id
                AND cs.status = 'ACTIVE'
          )

          AND NOT EXISTS (
              SELECT 1
              FROM customer_sessions cs
              WHERE cs.table_session_id = ts.id
                AND cs.status = 'ACTIVE'
                AND COALESCE(
                    cs.last_activity_at,
                    cs.joined_at
                ) >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
          )
    ");

    $stmt->bind_param("i", $branchId);
    $stmt->execute();

    $result = $stmt->get_result();

    $candidateIds = [];

    while ($row = $result->fetch_assoc()) {
        $candidateIds[] = (int)$row["id"];
    }

    $stmt->close();

    foreach ($candidateIds as $tableSessionId) {

        $conn->begin_transaction();

        try {

            // Lock table session.
            // Manual Table Finished and this Cron use the same lock.
            $stmt = $conn->prepare("
                SELECT id, table_id, status
                FROM table_sessions
                WHERE id = ?
                  AND branch_id = ?
                  AND status = 'ACTIVE'
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->bind_param(
                "ii",
                $tableSessionId,
                $branchId
            );

            $stmt->execute();
            $tableSession = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$tableSession) {
                $conn->commit();
                $skipped++;
                continue;
            }

            $tableId = (int)$tableSession["table_id"];

            // Recheck that at least one ACTIVE customer exists.
            $stmt = $conn->prepare("
                SELECT id
                FROM customer_sessions
                WHERE table_session_id = ?
                  AND status = 'ACTIVE'
                LIMIT 1
            ");

            $stmt->bind_param("i", $tableSessionId);
            $stmt->execute();

            $activeCustomer = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$activeCustomer) {
                $conn->commit();
                $skipped++;
                continue;
            }

            // If even one customer is still active recently,
            // do not create a CLEAN task.
            $stmt = $conn->prepare("
                SELECT id
                FROM customer_sessions
                WHERE table_session_id = ?
                  AND status = 'ACTIVE'
                  AND COALESCE(
                      last_activity_at,
                      joined_at
                  ) >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                LIMIT 1
            ");

            $stmt->bind_param("i", $tableSessionId);
            $stmt->execute();

            $activeRecently = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if ($activeRecently) {
                $conn->commit();
                $skipped++;
                continue;
            }

            // Prevent duplicate CLEAN tasks, regardless of status.
            $stmt = $conn->prepare("
                SELECT id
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
                $conn->commit();
                $skipped++;
                continue;
            }

            // Find the waiter assigned to this table.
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
                // No assigned waiter: skip.
                // Never notify Counter or all waiters.
                error_log(
                    "[AUTO_CUSTOMER_LEFT] No waiter assigned. Table ID: "
                    . $tableId
                );

                $conn->commit();
                $skipped++;
                continue;
            }

            $waiterId = (int)$waiter["waiter_id"];

            // Get table number.
            $stmt = $conn->prepare("
                SELECT table_number
                FROM restaurant_tables
                WHERE id = ?
                  AND branch_id = ?
                LIMIT 1
            ");

            $stmt->bind_param(
                "ii",
                $tableId,
                $branchId
            );

            $stmt->execute();
            $table = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            if (!$table) {
                throw new Exception("Restaurant table not found.");
            }

            $tableNumber = (string)$table["table_number"];

            // Create CLEAN task.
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

            // Notify ONLY the assigned waiter.
            $title = "Possible Customer Departure";

            $message =
                "Customer may have left Table "
                . $tableNumber
                . ". Please check the table.";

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
                $title,
                $message
            );

            $stmt->execute();
            $stmt->close();

            $conn->commit();

            $processed++;

            error_log(
                "[AUTO_CUSTOMER_LEFT] CLEAN task created for Table "
                . $tableNumber
                . ", Waiter ID: "
                . $waiterId
            );

        } catch (Throwable $e) {

            $conn->rollback();

            $skipped++;

            error_log(
                "[AUTO_CUSTOMER_LEFT_ERROR] Table Session "
                . $tableSessionId
                . ": "
                . $e->getMessage()
            );
        }
    }

    error_log(
        "[AUTO_CUSTOMER_LEFT_SUMMARY] Created: "
        . $processed
        . ", Skipped: "
        . $skipped
    );

} catch (Throwable $e) {

    error_log(
        "[AUTO_CUSTOMER_LEFT_FATAL] " . $e->getMessage()
    );

    exit(1);
}

$conn->close();

echo "Auto customer check completed. Created: "
    . $processed
    . ", Skipped: "
    . $skipped
    . PHP_EOL;
