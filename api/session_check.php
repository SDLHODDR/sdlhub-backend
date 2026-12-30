<?php

require_once __DIR__ . '/config/session.php';
require_once __DIR__ . '/cors.php';
require_once __DIR__ . '/config/eppAccess.php';
require_once __DIR__ . '/config/portalAccess.php';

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
        "epp_access" => eppAccessAllowed((string)$_SESSION['emp_code']),
        "hrms_access" => hasHrmsPortalAccess($_SESSION['emp_code']),
        // Guest user (config/guest.php): only Helpdesk and Daily Timesheet.
        "is_guest" => !empty($_SESSION['is_guest']),
        "guest_routes" => array_values((array)($_SESSION['guest_routes'] ?? [])),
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


