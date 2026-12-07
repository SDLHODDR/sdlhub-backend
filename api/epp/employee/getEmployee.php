<?php
/*
 * One employee: Basic Info (display values) and Other Info.
 * Request: GET ?code=
 */

require_once __DIR__ . "/employeeCommon.php";

try {
    eppEmpAccess($empCode);
    $code = mb_strtoupper(trim((string)($_GET['code'] ?? '')));
    if ($code === '') {
        apiResponse(false, "Please select an employee.", null, 400);
    }
    $employee = eppEmpGet($code);
    if (!$employee) {
        apiResponse(false, "Employee not found.", null, 404);
    }
    apiResponse(true, "OK", $employee);
} catch (Throwable $e) {
    error_log("getEmployee: " . $e->getMessage());
    apiResponse(false, "Unable to load the employee. Please try again.", null, 500);
}
