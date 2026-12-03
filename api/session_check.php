<?php
/*session_start();
if(!isset($_SESSION['emp_code'])){
    header("Location: /"); exit;
}*/

require_once __DIR__ . '/config/session.php';

$allowed_origins = [
    "http://localhost:3000",
    "http://localhost:3001",
    "http://localhost:5173",
    "http://localhost:5174"
];

$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if (in_array($origin, $allowed_origins)) {
    header("Access-Control-Allow-Origin: $origin");
    header("Access-Control-Allow-Credentials: true");
}

header("Content-Type: application/json");

if (isset($_SESSION['emp_code'])) {
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    echo json_encode([
        "logged_in" => true,
        "emp_code" => $_SESSION['emp_code'],
        "name" => ucfirst($_SESSION['name']),
        "profile_image" => $_SESSION['profile_image'] ?? null,
        "csrf_token" => $_SESSION['csrf_token'] ?? null
    ]);
} else {
    echo json_encode([
        "logged_in" => false,
        // "replaced": the account was signed in again elsewhere (config/session.php)
        "reason" => $_SESSION['ended_reason'] ?? null
    ]);
}

session_write_close();

exit;

?>


