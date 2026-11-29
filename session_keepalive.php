<?php
session_start();

if (isset($_SESSION['admin_id'])) {
    $_SESSION['last_keepalive'] = time();
    http_response_code(204);
} else {
    http_response_code(401); 
}