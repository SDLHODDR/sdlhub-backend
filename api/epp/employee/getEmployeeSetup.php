<?php
/*
 * Employee page start-up: the employees for the picker, the Other Info lists and what the
 * user may do (canEdit: has the Employee screen).
 * Response: { canEdit, employees: [{code, label, status}], options, sizes }
 */

require_once __DIR__ . "/employeeCommon.php";

try {
    $mode = eppEmpAccess($empCode);
    apiResponse(true, "OK", [
        'canEdit'   => $mode === 'edit',
        'employees' => eppEmpList(),
        'options'   => eppEmpOptions(),
        'sizes'     => eppVndTextSizes(EPP_EMP_TABLES),
    ]);
} catch (Throwable $e) {
    error_log("getEmployeeSetup: " . $e->getMessage());
    apiResponse(false, "Unable to load the employee page. Please try again.", null, 500);
}
