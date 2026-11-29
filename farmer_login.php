<?php
session_start();
require_once '../database/db_connect.php';
require_once '../database/login_activity.php';

if (isset($_SESSION['technician_id'])) {
    unset($_SESSION['technician_id']);
}
if (isset($_SESSION['farmer_id'])) {
    unset($_SESSION['farmer_id']);
}

$error = "";

if ($_SERVER["REQUEST_METHOD"] == "POST") {
    $username = trim($_POST['username']);
    $password = $_POST['password'];

    if (!empty($username) && !empty($password)) {
        try {
            $stmt = $pdo->prepare("
                SELECT fa.farmer_id, f.first_name, f.last_name, fa.password 
                FROM farmer_accounts fa
                JOIN farmers f ON fa.farmer_id = f.farmer_id
                WHERE fa.username = ?
            ");
            $stmt->execute([$username]);
            $user = $stmt->fetch();

            if ($user) {
                if (password_verify($password, $user['password'])) {
                    recordLoginActivity($pdo, 'Farmer', (int)$user['farmer_id'], $user['first_name'] . ' ' . $user['last_name'], $username);
                    
                    $_SESSION['farmer_id'] = $user['farmer_id'];
                    $_SESSION['farmer_name'] = $user['first_name'] . ' ' . $user['last_name'];
                    $_SESSION['farmer_username'] = $username;
                    
                    session_regenerate_id(true);
                    
                    header("Location: farmer_dashboard.php");
                    exit;
                } else {
                    $error = "Invalid username or password.";
                }
            } else {
                $error = "Invalid username or password.";
            }
        } catch (PDOException $e) {
            $error = "System error. Please try again later.";
            error_log("Farmer login error: " . $e->getMessage());
        }
    } else {
        $error = "Please fill in all fields.";
    }
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Beneficiary Login | PCA</title>
    <style>
        :root {
            --green-900: #12301f;
            --green-800: #1b4332;
            --green-700: #2d6a4f;
            --lime: #8fce00;
            --lime-dark: #7ab100;
            --ink: #1b4332;
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            font-family: 'Segoe UI', system-ui, -apple-system, Roboto, sans-serif;
            background:
                linear-gradient(180deg, rgba(18, 48, 31, 0.25), rgba(18, 48, 31, 0.35)),
                url('bene_bg.png') 70% center / cover no-repeat fixed;
            background-color: var(--green-800);
            min-height: 100vh;
            min-height: 100dvh;
            display: flex;
            justify-content: center;
            align-items: center;
            padding: 20px 16px;
            overflow-y: auto;
            color: white;
        }

        .login-box {
            /* Darker glass so white text stays readable over the bright photo */
            background: rgba(14, 40, 26, 0.68);
            -webkit-backdrop-filter: blur(14px);
            backdrop-filter: blur(14px);
            padding: 40px 36px 32px;
            border-radius: 16px;
            border: 1px solid rgba(255, 255, 255, 0.22);
            /* Fluid on narrow phones: 400px is the design width, but it must
               never exceed the viewport or the card gets clipped. */
            width: 400px;
            max-width: 100%;
            box-shadow: 0 16px 40px rgba(0, 0, 0, 0.28);
            animation: rise 0.5s ease-out both;
        }
        @keyframes rise {
            from { opacity: 0; transform: translateY(12px); }
            to   { opacity: 1; transform: translateY(0); }
        }

        /* Brand lockup: logo on the left, title + agency on the right */
        .brand {
            display: flex;
            align-items: center;
            gap: 14px;
            padding-bottom: 22px;
            margin-bottom: 26px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.18);
        }
        .logo {
            width: 64px;
            height: 64px;
            flex-shrink: 0;
            object-fit: contain;
            filter: drop-shadow(0 4px 8px rgba(0, 0, 0, 0.3));
        }
        .brand-text { min-width: 0; text-align: left; }
        .brand-text h2 {
            margin: 0 0 4px;
            font-size: 1.45rem;
            font-weight: 700;
            letter-spacing: 0.3px;
            line-height: 1.15;
        }
        .subtitle {
            margin: 0;
            opacity: 0.8;
            font-size: 0.9rem;
            line-height: 1.3;
        }

        .welcome {
            margin: 0 0 22px;
            font-size: 0.95rem;
            opacity: 0.85;
        }

        .input-group {
            margin-bottom: 18px;
            text-align: left;
        }
        .input-group label {
            display: block;
            margin-bottom: 8px;
            font-size: 0.9rem;
            opacity: 0.9;
        }
        .field {
            position: relative;
        }
        .field .icon {
            position: absolute;
            left: 13px;
            top: 50%;
            transform: translateY(-50%);
            width: 18px;
            height: 18px;
            color: var(--green-700);
            opacity: 0.8;
            pointer-events: none;
        }
        .field input {
            width: 100%;
            padding: 13px 14px 13px 42px;
            border-radius: 10px;
            border: 2px solid transparent;
            background: rgba(255, 255, 255, 0.92);
            color: var(--ink);
            font-size: 1rem;
            transition: border-color 0.2s, box-shadow 0.2s, background 0.2s;
        }
        .field input::placeholder { color: #7b9486; }
        .field input:focus {
            outline: none;
            background: #fff;
            border-color: var(--lime);
            box-shadow: 0 0 0 3px rgba(143, 206, 0, 0.3);
        }
        .field.has-toggle input { padding-right: 46px; }
        /* Edge/IE add their own show-password icon; hide it so only ours shows */
        .field input::-ms-reveal,
        .field input::-ms-clear { display: none; }

        .toggle-pw {
            position: absolute;
            right: 6px;
            top: 50%;
            transform: translateY(-50%);
            width: 36px;
            height: 36px;
            display: flex;
            align-items: center;
            justify-content: center;
            background: transparent;
            border: none;
            border-radius: 8px;
            color: var(--green-700);
            cursor: pointer;
        }
        .toggle-pw:hover { background: rgba(45, 106, 79, 0.1); }
        .toggle-pw:focus-visible {
            outline: 2px solid var(--lime-dark);
            outline-offset: 1px;
        }
        .toggle-pw svg { width: 20px; height: 20px; }
        .toggle-pw .eye-off { display: none; }
        .toggle-pw.showing .eye { display: none; }
        .toggle-pw.showing .eye-off { display: block; }

        .login-btn {
            width: 100%;
            padding: 14px;
            border: none;
            border-radius: 10px;
            background: var(--lime);
            color: var(--ink);
            font-weight: bold;
            font-size: 1rem;
            cursor: pointer;
            transition: background 0.25s, transform 0.25s, box-shadow 0.25s;
            margin-top: 8px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            box-shadow: 0 6px 16px rgba(143, 206, 0, 0.25);
        }
        .login-btn svg { width: 18px; height: 18px; }
        .login-btn:hover {
            background: var(--lime-dark);
            transform: translateY(-1px);
        }
        .login-btn:active { transform: translateY(0); }
        .login-btn:focus-visible {
            outline: 3px solid #fff;
            outline-offset: 2px;
        }

        .error-msg {
            display: flex;
            align-items: center;
            gap: 10px;
            background: rgba(255, 70, 70, 0.22);
            padding: 12px 14px;
            border-radius: 10px;
            margin-bottom: 20px;
            font-size: 0.88rem;
            text-align: left;
            border: 1px solid rgba(255, 120, 120, 0.45);
            animation: shake 0.5s ease-in-out;
        }
        .error-msg svg { width: 20px; height: 20px; flex-shrink: 0; }
        @keyframes shake {
            0%, 100% { transform: translateX(0); }
            25% { transform: translateX(-3px); }
            75% { transform: translateX(3px); }
        }

        .back-link {
            display: block;
            text-align: center;
            margin-top: 24px;
            color: rgba(255, 255, 255, 0.75);
            text-decoration: none;
            font-size: 0.88rem;
            transition: color 0.25s;
        }
        .back-link:hover { color: #fff; }
        .back-link:focus-visible {
            outline: 2px solid #fff;
            outline-offset: 3px;
            border-radius: 4px;
        }

        .help-text {
            font-size: 0.8rem;
            opacity: 0.75;
            margin-top: 14px;
            padding-top: 16px;
            border-top: 1px solid rgba(255, 255, 255, 0.15);
            line-height: 1.4;
            text-align: center;
        }

        /* iOS ignores background-attachment: fixed and can zoom the image */
        @media (max-width: 899px) {
            body { background-attachment: scroll; }
        }

        @media (max-width: 480px) {
            .login-box {
                padding: 28px 20px 24px;
            }
            .brand { gap: 12px; padding-bottom: 18px; margin-bottom: 22px; }
            .logo { width: 52px; height: 52px; }
            .brand-text h2 { font-size: 1.2rem; }
            .subtitle { font-size: 0.82rem; }
            /* Keeps the soft keyboard from zooming the page on iOS. */
            .field input,
            .login-btn {
                font-size: 16px;
            }
        }
        /* Landscape phones: the panel must scroll rather than clip its fields. */
        @media (max-height: 480px) {
            body {
                align-items: flex-start;
            }
        }
        @media (prefers-reduced-motion: reduce) {
            .login-box, .error-msg { animation: none; }
            .login-btn, .field input { transition: none; }
        }
    </style>
</head>
<body>

    <div class="login-box">
        <div class="brand">
            <img src="../logopca.png" alt="PCA Logo" class="logo"
                 onerror="this.style.display='none'">
            <div class="brand-text">
                <h2>Beneficiary Portal</h2>
                <p class="subtitle">Philippine Coconut Authority</p>
            </div>
        </div>

        <p class="welcome">Sign in to view your account.</p>

        <?php if($error): ?>
            <div class="error-msg" role="alert">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M10.29 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"/><line x1="12" y1="9" x2="12" y2="13"/><line x1="12" y1="17" x2="12.01" y2="17"/></svg>
                <span><?php echo htmlspecialchars($error); ?></span>
            </div>
        <?php endif; ?>

        <form action="" method="POST">
            <div class="input-group">
                <label for="username">Username</label>
                <div class="field">
                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
                    <input type="text" id="username" name="username" value="<?php echo htmlspecialchars($_POST['username'] ?? ''); ?>" required
                           autocomplete="username" placeholder="Username">
                </div>
            </div>
            <div class="input-group">
                <label for="password">Password</label>
                <div class="field has-toggle">
                    <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                    <input type="password" id="password" name="password" required autocomplete="current-password" placeholder="Password">
                    <button type="button" class="toggle-pw" aria-label="Show password" title="Show password">
                        <svg class="eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                        <svg class="eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"/><line x1="1" y1="1" x2="23" y2="23"/></svg>
                    </button>
                </div>
            </div>
            <button type="submit" class="login-btn">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/></svg>
                Sign In
            </button>
        </form>

        <a href="../index.php" class="back-link">
            ← Back to Portal Selection
        </a>

        <div class="help-text">
            Need help? Contact your PCA Technician
        </div>
    </div>

    <script>
        document.querySelector('input[name="username"]').focus();

        document.addEventListener('keypress', function(e) {
            if (e.key === 'Enter') {
                document.querySelector('form').submit();
            }
        });

        // Show / hide password
        (function () {
            var btn = document.querySelector('.toggle-pw');
            var pw = document.getElementById('password');
            btn.addEventListener('click', function () {
                var show = pw.type === 'password';
                pw.type = show ? 'text' : 'password';
                btn.classList.toggle('showing', show);
                btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
                btn.title = show ? 'Hide password' : 'Show password';
            });
        })();
    </script>

</body>
</html>