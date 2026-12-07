<?php
/*
 * One employee's user and access (an employee without a login comes back isNew, to create it).
 * Request: GET ?code= (employee code)
 */

require_once __DIR__ . "/userCommon.php";

try {
    eppUsrAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select an employee.", null, 400);
    }
    $user = eppUsrGet($code);
    if (!$user) {
        apiResponse(false, "Employee not found.", null, 404);
    }
    apiResponse(true, "OK", $user);
} catch (Throwable $e) {
    error_log("getUser: " . $e->getMessage());
    apiResponse(false, "Unable to load the user. Please try again.", null, 500);
}
