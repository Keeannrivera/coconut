<?php
session_start();
if (isset($_SESSION['technician_id'])) {
    unset($_SESSION['technician_id']);
}
if (isset($_SESSION['full_name'])) {
    unset($_SESSION['full_name']);
}

session_unset();
session_destroy();

if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', time() - 42000,
        $params['path'], $params['domain'], $params['secure'], $params['httponly']
    );
}

header('Location: ../index.php');
exit();
?>
