<?php
/*
 * Outward Reference: "From" choices of a department given to the user.
 * Request:  GET ?dept=<code>
 * Response: { emps: [{value, label}] }
 */

require_once __DIR__ . "/outwardRefCommon.php";

$dept = trim((string)($_GET['dept'] ?? ''));
try {
    if ($dept === '' || !in_array($dept, array_column(eppOrfDepts($empCode), 'value'), true)) {
        apiResponse(false, "Please select one of your departments.", null, 400, ['dept' => "Please select one of your departments."]);
    }
    apiResponse(true, "OK", ['emps' => eppOrfEmps($dept)]);
} catch (Throwable $e) {
    error_log("getOutwardRefEmps: " . $e->getMessage());
    apiResponse(false, "Unable to load the employees. Please try again.", null, 500);
}
