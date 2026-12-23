
<?php
// IMPORTANT: This file must be saved as UTF-8 (without BOM).
// No spaces or blank lines are allowed before this opening PHP tag.

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require_once __DIR__ . "/../config/database.php";

$error = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {

    $email = trim($_POST["email"] ?? "");
    $password = $_POST["password"] ?? "";

    $sql = "SELECT
                u.id,
                u.name,
                u.email,
                u.password,
                r.role_name
            FROM users u
            INNER JOIN user_roles ur ON u.id = ur.user_id
            INNER JOIN roles r ON ur.role_id = r.id
            WHERE u.email = ?
            AND u.status = 'ACTIVE'
            LIMIT 1";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("s", $email);
    $stmt->execute();

    $result = $stmt->get_result();

    if ($result->num_rows === 1) {

        $user = $result->fetch_assoc();

        if (password_verify($password, $user["password"])) {

            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }

            $_SESSION["user_id"] = $user["id"];
            $_SESSION["name"] = $user["name"];
            $_SESSION["email"] = $user["email"];
            $_SESSION["role"] = strtoupper($user["role_name"]);

            switch ($_SESSION["role"]) {

                case "SUPER_ADMIN":
                case "BRANCH_ADMIN":
                case "ADMIN":
                    header("Location: ../admin/dashboard.php");
                    exit;

                case "COUNTER":
                    header("Location: ../counter/dashboard.php");
                    exit;

                case "KITCHEN":
                    header("Location: ../kitchen/dashboard.php");
                    exit;

                case "WAITER":
                    header("Location: ../waiter/dashboard.php");
                    exit;

                default:
                    $error = "Your role is not recognized.";
                    unset(
                        $_SESSION["user_id"],
                        $_SESSION["name"],
                        $_SESSION["email"],
                        $_SESSION["role"]
                    );
            }

        } else {
            $error = "Incorrect email or password.";
        }

    } else {
        $error = "Incorrect email or password.";
    }

    $stmt->close();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Login</title>

    <style>
        * {
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #f3f3f3;
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            margin: 0;
        }

        .login-box {
            background: white;
            padding: 35px;
            width: 360px;
            max-width: calc(100% - 30px);
            border-radius: 12px;
            box-shadow: 0 3px 15px #ccc;
        }

        h2 {
            text-align: center;
            margin-bottom: 25px;
        }

        input {
            width: 100%;
            padding: 13px;
            margin-bottom: 15px;
            border: 1px solid #ccc;
            border-radius: 6px;
        }

        button {
            width: 100%;
            padding: 13px;
            background: #252525;
            color: white;
            border: none;
            border-radius: 6px;
            cursor: pointer;
        }

        button:hover {
            background: #444;
        }

        .error {
            color: red;
            text-align: center;
            margin-bottom: 15px;
        }
    </style>
</head>

<body>
    <div class="login-box">

        <h2>Staff Login</h2>

        <?php if ($error !== ""): ?>
            <p class="error">
                <?= htmlspecialchars($error, ENT_QUOTES, "UTF-8") ?>
            </p>
        <?php endif; ?>

        <form method="POST">
            <input
                type="email"
                name="email"
                placeholder="Email Address"
                required
            >

            <input
                type="password"
                name="password"
                placeholder="Password"
                required
            >

            <button type="submit">Login</button>
        </form>

    </div>
</body>
</html>
