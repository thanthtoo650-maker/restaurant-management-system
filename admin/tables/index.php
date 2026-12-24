
<?php
session_start();

require_once "../../config/database.php";

// Check Login
if (!isset($_SESSION["user_id"])) {
    header("Location: ../../auth/login.php");
    exit;
}

// Check Admin Role
if (!in_array($_SESSION["role"] ?? "", ["ADMIN", "SUPER_ADMIN"], true)) {
    die("Access Denied!");
}

$branchId = 1;
$search = trim($_GET["search"] ?? "");
$statusFilter = $_GET["status"] ?? "";

// Get Table Statistics
$stats = [
    "total" => 0,
    "available" => 0,
    "occupied" => 0,
    "cleaning" => 0
];

$statsQuery = $conn->prepare("
    SELECT
        COUNT(*) AS total,
        SUM(status = 'AVAILABLE') AS available,
        SUM(status = 'OCCUPIED') AS occupied,
        SUM(status = 'CLEANING') AS cleaning
    FROM restaurant_tables
    WHERE branch_id = ?
");

$statsQuery->bind_param("i", $branchId);
$statsQuery->execute();
$statsResult = $statsQuery->get_result()->fetch_assoc();

if ($statsResult) {
    $stats["total"] = (int)$statsResult["total"];
    $stats["available"] = (int)$statsResult["available"];
    $stats["occupied"] = (int)$statsResult["occupied"];
    $stats["cleaning"] = (int)$statsResult["cleaning"];
}

// Get Table List
$sql = "
    SELECT id, table_number, capacity, status
    FROM restaurant_tables
    WHERE branch_id = ?
";

$params = [$branchId];
$types = "i";

if ($search !== "") {
    $sql .= " AND table_number LIKE ?";
    $params[] = "%" . $search . "%";
    $types .= "s";
}

$allowedStatuses = ["AVAILABLE", "OCCUPIED", "CLEANING"];

if (in_array($statusFilter, $allowedStatuses, true)) {
    $sql .= " AND status = ?";
    $params[] = $statusFilter;
    $types .= "s";
}

$sql .= " ORDER BY CAST(table_number AS UNSIGNED), table_number";

$stmt = $conn->prepare($sql);
$stmt->bind_param($types, ...$params);
$stmt->execute();
$tables = $stmt->get_result();

function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, "UTF-8");
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Table Management | Restaurant System</title>

    <style>

        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #f4f6fb;
            color: #263244;
        }

        .main {
            max-width: 1250px;
            margin: auto;
            padding: 35px 25px;
        }

        .header {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 15px;
            flex-wrap: wrap;
            margin-bottom: 28px;
        }

        .header h1 {
            font-size: 27px;
            margin-bottom: 7px;
        }

        .header p {
            color: #7b8494;
            font-size: 14px;
        }

        .header-actions {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-block;
            padding: 12px 18px;
            border-radius: 8px;
            text-decoration: none;
            font-size: 14px;
            font-weight: bold;
            border: none;
            cursor: pointer;
        }

        .btn-primary {
            background: #2563eb;
            color: white;
        }

        .btn-primary:hover {
            background: #1d4ed8;
        }

        .btn-secondary {
            background: #e8edf5;
            color: #344054;
        }

        .btn-secondary:hover {
            background: #dce4f0;
        }

        .stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 18px;
            margin-bottom: 25px;
        }

        .stat-card {
            background: white;
            padding: 23px;
            border-radius: 12px;
            box-shadow: 0 3px 12px rgba(0,0,0,.04);
            border: 1px solid #edf0f5;
        }

        .stat-card p {
            color: #7b8494;
            font-size: 13px;
            margin-bottom: 12px;
        }

        .stat-card h2 {
            font-size: 29px;
        }

        .blue { color: #2563eb; }
        .green { color: #16a36a; }
        .orange { color: #e58a18; }
        .gray { color: #64748b; }

        .content {
            background: white;
            border-radius: 12px;
            padding: 24px;
            box-shadow: 0 3px 12px rgba(0,0,0,.04);
            border: 1px solid #edf0f5;
        }

        .content-title {
            font-size: 18px;
            margin-bottom: 20px;
        }

        .filters {
            display: flex;
            gap: 10px;
            margin-bottom: 20px;
            flex-wrap: wrap;
        }

        .filters input,
        .filters select {
            padding: 11px 13px;
            border: 1px solid #dce2eb;
            border-radius: 8px;
            font-size: 14px;
            outline: none;
        }

        .filters input {
            min-width: 220px;
        }

        .filters input:focus,
        .filters select:focus {
            border-color: #2563eb;
        }

        .table-wrapper {
            overflow-x: auto;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            min-width: 650px;
        }

        th {
            text-align: left;
            padding: 15px;
            background: #f8fafc;
            color: #64748b;
            font-size: 12px;
            text-transform: uppercase;
        }

        td {
            padding: 16px 15px;
            border-bottom: 1px solid #edf0f5;
            font-size: 14px;
        }

        .status {
            display: inline-block;
            padding: 6px 10px;
            border-radius: 20px;
            font-size: 11px;
            font-weight: bold;
        }

        .available {
            background: #dcfce7;
            color: #15803d;
        }

        .occupied {
            background: #ffedd5;
            color: #c2410c;
        }

        .cleaning {
            background: #e2e8f0;
            color: #475569;
        }

        .qr-link {
            color: #16a36a;
            text-decoration: none;
            font-weight: bold;
            margin-right: 14px;
        }

        .action-link {
            color: #2563eb;
            text-decoration: none;
            font-weight: bold;
        }

        .qr-link:hover,
        .action-link:hover {
            text-decoration: underline;
        }

        .empty {
            text-align: center;
            padding: 45px 15px;
            color: #8791a1;
        }

        .empty h3 {
            color: #344054;
            margin-bottom: 8px;
        }

        @media(max-width: 850px) {
            .stats {
                grid-template-columns: repeat(2, 1fr);
            }
        }

        @media(max-width: 500px) {
            .main {
                padding: 20px 12px;
            }

            .stats {
                grid-template-columns: 1fr 1fr;
                gap: 10px;
            }

            .stat-card {
                padding: 16px;
            }

            .stat-card h2 {
                font-size: 23px;
            }

            .content {
                padding: 16px;
            }

            .header-actions {
                width: 100%;
            }

            .header-actions .btn {
                flex: 1;
                text-align: center;
            }
        }

    </style>

</head>

<body>

<div class="main">

    <!-- Header -->
    <div class="header">

        <div>
            <h1>Table Management</h1>
            <p>Manage restaurant tables and their availability.</p>
        </div>

        <div class="header-actions">

            <a href="/admin/dashboard.php" class="btn btn-secondary">
                &larr; Back to Dashboard
            </a>

            <a href="add.php" class="btn btn-primary">
                + Add New Table
            </a>

        </div>

    </div>

    <!-- Statistics -->
    <div class="stats">

        <div class="stat-card">
            <p>Total Tables</p>
            <h2 class="blue"><?= $stats["total"] ?></h2>
        </div>

        <div class="stat-card">
            <p>Available</p>
            <h2 class="green"><?= $stats["available"] ?></h2>
        </div>

        <div class="stat-card">
            <p>Occupied</p>
            <h2 class="orange"><?= $stats["occupied"] ?></h2>
        </div>

        <div class="stat-card">
            <p>Cleaning</p>
            <h2 class="gray"><?= $stats["cleaning"] ?></h2>
        </div>

    </div>

    <!-- Table Content -->
    <div class="content">

        <h2 class="content-title">Restaurant Tables</h2>

        <!-- Search and Filter -->
        <form method="GET" class="filters">

            <input
                type="text"
                name="search"
                placeholder="Search table number..."
                value="<?= e($search) ?>"
            >

            <select name="status">

                <option value="">All Status</option>

                <option value="AVAILABLE"
                    <?= $statusFilter === "AVAILABLE" ? "selected" : "" ?>>
                    Available
                </option>

                <option value="OCCUPIED"
                    <?= $statusFilter === "OCCUPIED" ? "selected" : "" ?>>
                    Occupied
                </option>

                <option value="CLEANING"
                    <?= $statusFilter === "CLEANING" ? "selected" : "" ?>>
                    Cleaning
                </option>

            </select>

            <button type="submit" class="btn btn-primary">
                Search
            </button>

            <a href="index.php" class="btn btn-secondary">
                Reset
            </a>

        </form>

        <!-- Table List -->
        <div class="table-wrapper">

            <?php if ($tables->num_rows > 0): ?>

                <table>

                    <thead>
                        <tr>
                            <th>Table ID</th>
                            <th>Table Number</th>
                            <th>Capacity</th>
                            <th>Status</th>
                            <th>Action</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php while ($table = $tables->fetch_assoc()): ?>

                        <?php $statusClass = strtolower($table["status"]); ?>

                        <tr>

                            <td>#<?= e($table["id"]) ?></td>

                            <td>
                                <strong>
                                    Table <?= e($table["table_number"]) ?>
                                </strong>
                            </td>

                            <td><?= e($table["capacity"]) ?> Persons</td>

                            <td>
                                <span class="status <?= e($statusClass) ?>">
                                    <?= e($table["status"]) ?>
                                </span>
                            </td>

                            <td>

                                <a
                                    href="qr.php?id=<?= (int)$table["id"] ?>"
                                    class="qr-link"
                                >
                                    QR Code
                                </a>

                                <a
                                    href="edit.php?id=<?= (int)$table["id"] ?>"
                                    class="action-link"
                                >
                                    Edit
                                </a>

                            </td>

                        </tr>

                    <?php endwhile; ?>

                    </tbody>

                </table>

            <?php else: ?>

                <div class="empty">
                    <h3>No Tables Found</h3>
                    <p>
                        Add your first restaurant table to get started.
                    </p>
                </div>

            <?php endif; ?>

        </div>

    </div>

</div>

</body>
</html>
