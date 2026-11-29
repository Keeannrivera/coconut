<?php
session_start();
require_once './database/db_connect.php';

$error = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {

    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (!empty($username) && !empty($password)) {

        try {

            $stmt = $pdo->prepare("
                SELECT admin_id, full_name, password
                FROM pca_admins
                WHERE username = ?
            ");

            $stmt->execute([$username]);
            $user = $stmt->fetch(PDO::FETCH_ASSOC);

            if ($user) {
                if ($password === $user['password']) {

                    $_SESSION['admin_id'] = $user['admin_id'];
                    $_SESSION['full_name'] = $user['full_name'];

                    header("Location: dashboard_pca.php");
                    exit();

                } else {
                    $error = "Invalid username or password.";
                }

            } else {
                $error = "Invalid username or password.";
            }

        } catch (PDOException $e) {
            $error = "System error. Please try again later.";
        }

    } else {
        $error = "Please fill in all fields.";
    }
}
?>

<!DOCTYPE html>
<html>
<head>
<title>COCO Admin Login</title>
<style>
*{
    margin:0;
    padding:0;
    box-sizing:border-box;
    font-family: "Segoe UI", Arial, Helvetica, sans-serif;
}

body{
    height:100vh;
    display:flex;
    flex-direction:column;
}

.main-content{
    flex:1;
    background:url("bgadmin.png");
    background-size:cover;
    background-position:center;
    display:flex;
    align-items:center;
    justify-content:center;
}


.login-box{
    width:30%;
    padding:80px 60px 58px;
    background:rgb(248, 251, 247);
    backdrop-filter:blur(4px);
    border-radius:8px;
    box-shadow:0 6px 16px rgba(26, 25, 25, 0.35);
}

.card-header{
    display:flex;
    align-items:center;
    justify-content:center;
    gap:12px;
    margin-bottom:26px;
}

.card-header img{
    width:78px;
}

.card-header h2{
    font-size:20px;
    font-weight:600;
    letter-spacing:1px;
}

.error{
    background:rgba(255,0,0,0.18);
    color:#8b0000;
    padding:8px;
    font-size:14px;
    border-radius:3px;
    text-align:center;
    margin-bottom:14px;
}

.input-group{
    position:relative;
    margin-bottom:15px;
}

.input-group i{
    position:absolute;
    left:13px;
    top:50%;
    transform:translateY(-50%);
    font-size:14px;
    color:#555;
}

.input-group input{
    width:100%;
    height:40px;
    padding:0 14px 0 40px;
    border:none;
    border-radius:12px;
    box-shadow:0 6px 16px rgba(26, 25, 25, 0.35);
    background:rgba(255, 255, 255, 0.97);
    font-size:14px;
    font-weight:400;
}

button{
    width:100%;
    height:40px;
    margin-top:8px;
    border:none;
    border-radius:13px;
    background:rgba(33, 234, 53, 0.88);
    font-size:14px;
    font-weight:600;
    letter-spacing:1px;
    cursor:pointer;
}

button:hover{
    background:#c4c4c4;
}

.tech-link{
    display:block;
    margin-top:14px;
    text-align:center;
    font-size:14px;
    font-weight:500;
    color:white;
    text-decoration:none;
}

.tech-link:hover{
    text-decoration:underline;
}

.back-link {
    display: block;
    text-align: center;
    margin-top: 20px;
    color: black;
    text-decoration: none;
    font-size: 0.8rem;
    opacity: 0.6;
}

@media(max-width:520px){
    .login-box{
        width:92%;
    }
}
</style>
</head>
<body>

<div class="header-gradient"></div>

<div class="main-content">
    <div class="login-box">

        <div class="card-header">
            <img src="logopca.png" alt="PCA Logo">
            <h2>ADMIN LOG IN</h2>
        </div>

        <?php if($error): ?>
            <div class="error"><?php echo htmlspecialchars($error); ?></div>
        <?php endif; ?>

        <form method="POST">

            <div class="input-group">
                <input type="text"
                       name="username"
                       placeholder="Username"
                       required>
            </div>

            <div class="input-group">
                <input type="password"
                       name="password"
                       placeholder="Password"
                       required>
            </div>

            <button type="submit">LOGIN</button>

        </form>
            <a href="index.php" class="back-link">← Back to Portal Selection</a>
    </div>
</div>

</body>
</html>