<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>PCA Portal | Select User Type</title>
    <style>
        body {
            margin: 0;
            padding: 0;
            font-family: 'Segoe UI', Tahoma, Geneva, Verdana, sans-serif;
            background: linear-gradient(180deg, rgba(27, 67, 50, 0.56), rgba(45, 106, 79, 0.75)),
            url('indexbg.png');
            background-size: cover;
            background-position: center;
            background-repeat: no-repeat;
            background-attachment: fixed;
            height: 100vh;
            display: flex;
            justify-content: center;
            align-items: center;
            color: white;
        }

        .hub-container {
            text-align: center;
            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(7px);
            padding: 50px;
            margin-top: 10%;
            border-radius: 20px;
            border: 1px solid rgba(255, 255, 255, 0.2);
            box-shadow: 0 15px 35px rgba(0, 0, 0, 0.3);
            max-width: 900px;
            width: 90%;
        }

        .hub-header h1 {
            margin: 0;
            font-size: 2.2rem;
            letter-spacing: 2px;
        }

        .hub-header p {
            opacity: 0.8;
            margin-bottom: 40px;
        }

        .selection-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
            gap: 25px;
        }

        .user-card {
            background: rgba(255, 255, 255, 0.05);
            padding: 40px 20px;
            border-radius: 15px;
            border: 1px solid rgba(255, 255, 255, 0.1);
            cursor: pointer;
            transition: all 0.3s ease;
            text-decoration: none;
            color: white;
            display: block;
        }

        .user-card:hover {
            background: rgba(255, 255, 255, 0.15);
            transform: translateY(-10px);
            border-color: #8fce00;
        }

        .icon {
            font-size: 3rem;
            margin-bottom: 15px;
            display: block;
        }

        .user-card h2 {
            margin: 10px 0;
            font-size: 1.3rem;
        }

        .user-card p {
            font-size: 0.85rem;
            opacity: 0.7;
        }

        /* Footer / Version Info */
        .footer-info {
            margin-top: 40px;
            font-size: 0.75rem;
            opacity: 0.5;
        }
    </style>
</head>
<body>

    <div class="hub-container">
        <div class="hub-header">
            <h1>COCO-TECH</h1>
            <p>Please select your access level to continue</p>
        </div>

        <div class="selection-grid">
            <a href="login.php" class="user-card">
                <span class="icon">🛡️</span>
                <h2>Administrator</h2>
                <p>Manage system users, records, and global settings.</p>
            </a>

            <a href="technicians/technician_login.php" class="user-card">
                <span class="icon">🔧</span>
                <h2>Technician</h2>
                <p>Access field monitoring records and beneficiary data.</p>
            </a>

            <a href="farmers/farmer_login.php" class="user-card">
                <span class="icon">🌾</span>
                <h2>Beneficiary</h2>
                <p>View seedling status and scheduled technician visits.</p>
            </a>
        </div>
    </div>

</body>
</html>