
<?php
require_once "config/database.php";
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Restaurant Management System</title>

    <style>
        * {
            margin: 0;
            padding: 0;
            box-sizing: border-box;
        }

        body {
            font-family: Arial, sans-serif;
            background: #f5f5f5;
        }

        header {
            background: #252525;
            color: white;
            padding: 25px;
            text-align: center;
        }

        .container {
            text-align: center;
            margin: 80px auto;
            padding: 40px;
            max-width: 700px;
            background: white;
            border-radius: 12px;
        }

        h2 {
            margin-bottom: 20px;
            color: #333;
        }

        p {
            margin-bottom: 15px;
            color: #666;
        }

        .success {
            color: green;
            font-weight: bold;
        }
    </style>
</head>

<body>

<header>
    <h1>Restaurant Management System</h1>
</header>

<div class="container">

    <h2>Welcome to Our Restaurant</h2>

    <p>
        QR Code Based Multi-Branch Restaurant Management System
    </p>

    <p class="success">
        System is Running Successfully!
    </p>

</div>

</body>
</html>
