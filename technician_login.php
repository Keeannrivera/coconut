<?php
session_start();
require_once '../database/db_connect.php';
require_once '../database/login_activity.php';

$error = "";
$errorStatus = 400;

// The page's JS signs in via fetch() and sends this header so we can answer with JSON.
// Without JS, the normal form POST + redirect still works.
$isAjax = (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch');

function respondJson(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    echo json_encode($payload);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if ($username !== '' && $password !== '') {
        try {
            $stmt = $pdo->prepare("SELECT technician_id, full_name, password FROM technicians WHERE username = ?");
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            if ($user && password_verify($password, $user['password'])) {
                session_regenerate_id(true);

                recordLoginActivity($pdo, 'Technician', (int)$user['technician_id'], $user['full_name'], $username);

                $_SESSION['technician_id'] = $user['technician_id'];
                $_SESSION['full_name'] = $user['full_name'];

                if ($isAjax) {
                    respondJson([
                        'ok'            => true,
                        'redirect'      => './technician_dashboard.php',
                        'technician_id' => (int)$user['technician_id'],
                        'full_name'     => $user['full_name'],
                        'username'      => $username,
                    ]);
                }

                header("Location: ./technician_dashboard.php");
                exit;
            }

            $error = "Invalid username or password.";
            $errorStatus = 401;
        } catch (PDOException $e) {
            $error = "System error. Please try again later.";
            $errorStatus = 500;
        }
    } else {
        $error = "Please fill in all fields.";
        $errorStatus = 400;
    }

    if ($error !== "" && $isAjax) {
        respondJson(['ok' => false, 'error' => $error], $errorStatus);
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Technician Login | PCA</title>
    <style>
        :root {
            --pine: #1b4332;
            --leaf: #2d6a4f;
            --lime: #8fce00;
            --lime-dark: #7ab100;
            --bg-image: url('tech_bg.png');
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            color: #fff;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 24px;
            background:
                linear-gradient(180deg, rgba(27, 67, 50, 0.55), rgba(27, 67, 50, 0.75)),
                var(--bg-image) center / cover no-repeat fixed,
                linear-gradient(180deg, var(--pine), var(--leaf));
        }

        .login-box {
            width: 100%;
            max-width: 400px;
            padding: 36px 34px 30px;
            border-radius: 18px;
            background: rgba(14, 40, 28, 0.55);
            -webkit-backdrop-filter: blur(14px);
            backdrop-filter: blur(14px);
            border: 1px solid rgba(255, 255, 255, 0.22);
            box-shadow: 0 18px 40px rgba(0, 0, 0, 0.35);
        }

        /* Logo + title row */
        .brand {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 14px;
            margin-bottom: 6px;
        }
        .brand-logo {
            width: 75px;
            height: 79px;
            flex-shrink: 0;
            object-fit: contain;
            filter: drop-shadow(0 3px 6px rgba(0, 0, 0, 0.35));
        }
        .brand h2 {
            margin: 0;
            font-size: 1.55rem;
            line-height: 1.15;
            letter-spacing: 0.5px;
        }
        .subtitle {
            text-align: center;
            margin: 0 0 26px;
            font-size: 0.85rem;
            opacity: 0.8;
        }

        .input-group { margin-bottom: 18px; }
        .input-group label {
            display: block;
            margin-bottom: 7px;
            font-size: 0.9rem;
            opacity: 0.9;
        }
        .field { position: relative; }
        .input-group input {
            width: 100%;
            padding: 12px 14px;
            border-radius: 9px;
            border: 2px solid transparent;
            background: rgba(255, 255, 255, 0.95);
            color: var(--pine);
            font-size: 1rem;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .input-group input:focus {
            outline: none;
            border-color: var(--lime);
            box-shadow: 0 0 0 3px rgba(143, 206, 0, 0.35);
        }
        .field input[type="password"],
        .field input.is-visible { padding-right: 70px; }
        .field input[name="password"] { padding-right: 70px; }

        /* Hide the browser's built-in password reveal / clear icons (Edge, Safari)
           so only our own Show/Hide button appears */
        input[type="password"]::-ms-reveal,
        input[type="password"]::-ms-clear { display: none; }
        input[type="password"]::-webkit-credentials-auto-fill-button,
        input[type="password"]::-webkit-contacts-auto-fill-button {
            visibility: hidden;
            display: none !important;
            pointer-events: none;
        }

        .toggle-pw {
            position: absolute;
            top: 50%;
            right: 8px;
            transform: translateY(-50%);
            border: none;
            background: transparent;
            color: var(--leaf);
            font-size: 0.8rem;
            font-weight: 600;
            padding: 6px 8px;
            border-radius: 6px;
            cursor: pointer;
        }
        .toggle-pw:hover { background: rgba(45, 106, 79, 0.12); }
        .toggle-pw:focus-visible { outline: 2px solid var(--lime-dark); }

        .login-btn {
            width: 100%;
            margin-top: 6px;
            padding: 13px;
            border: none;
            border-radius: 9px;
            background: var(--lime);
            color: var(--pine);
            font-weight: 700;
            font-size: 1rem;
            cursor: pointer;
            transition: background 0.25s, transform 0.1s;
        }
        .login-btn:hover { background: var(--lime-dark); }
        .login-btn:active { transform: translateY(1px); }
        .login-btn:focus-visible { outline: 3px solid #fff; outline-offset: 2px; }

        .error-msg {
            background: rgba(220, 53, 69, 0.28);
            padding: 10px 12px;
            border-radius: 8px;
            margin-bottom: 18px;
            font-size: 0.85rem;
            text-align: center;
            border: 1px solid rgba(255, 120, 120, 0.55);
        }

        #offlineLoginStatus {
            background: rgba(255, 255, 255, 0.14);
            border-radius: 8px;
            margin-top: 14px;
            padding: 10px;
            font-size: 0.85rem;
            text-align: center;
        }

        .back-link {
            display: block;
            text-align: center;
            margin-top: 20px;
            color: #fff;
            text-decoration: none;
            font-size: 0.85rem;
            opacity: 0.75;
        }
        .back-link:hover { opacity: 1; text-decoration: underline; }

        @media (max-width: 420px) {
            .login-box { padding: 28px 22px 24px; }
            .brand-logo { width: 46px; height: 46px; }
            .brand h2 { font-size: 1.3rem; }
        }
        @media (prefers-reduced-motion: reduce) {
            * { transition: none !important; }
        }
    </style>
</head>
<body>

    <div class="login-box">
        <div class="brand">
            <!-- Logo: adjust the path/extension to where logopca is saved -->
            <img src="../logopca.png" alt="PCA logo" class="brand-logo">
            <h2>Technician Login</h2>
        </div>
        <p class="subtitle">Philippine Coconut Authority</p>
        
        <?php if($error): ?>
            <div class="error-msg" role="alert"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div>
        <?php endif; ?>

        <form action="" method="POST">
            <div class="input-group">
                <label for="username">Username</label>
                <input type="text" id="username" name="username" autocomplete="username" required>
            </div>
            <div class="input-group">
                <label for="password">Password</label>
                <div class="field">
                    <input type="password" id="password" name="password" autocomplete="current-password" required>
                    <button type="button" class="toggle-pw" id="togglePw" aria-label="Show password" aria-pressed="false">Show</button>
                </div>
            </div>
            <button type="submit" class="login-btn">Sign In</button>
        </form>

        <div id="offlineLoginStatus" role="status" aria-live="polite" hidden></div>
        <a href="../index.php" class="back-link">← Back to Portal Selection</a>
    </div>

    <script>
        (function () {
            var pw = document.getElementById('password');
            var btn = document.getElementById('togglePw');
            if (!pw || !btn) return;
            btn.addEventListener('click', function () {
                var show = pw.type === 'password';
                pw.type = show ? 'text' : 'password';
                btn.textContent = show ? 'Hide' : 'Show';
                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            });
        })();
    </script>
    <script src="../assets/js/technician-offline-credentials.js"></script>
    <script src="../assets/js/technician-offline-auth.js"></script>
</body>
</html>