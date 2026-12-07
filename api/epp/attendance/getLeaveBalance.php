<?php
/*
 * Leave Balance page.
 * Request:  GET ?emp=05724 (optional)
 * Response: { sites: [{value, label}], employees: [{value, label}] (header "find employee"),
 *             leaveCodes: [{value, label}], employee: {code, name, site} | null,
 *             siteEmployees: [{value, label}] (the employee's site), rows: [...], taskId }
 */

require_once __DIR__ . "/leaveBalanceCommon.php";

eppAttAccess($empCode, 'leave_balance');

try {
    $out = [
        'sites'      => eppAttUserSites($empCode, true),
        'employees'  => eppItemOpts(multiRec(
            "SELECT DISTINCT E.EMP_CODE AS V, TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME) AS D
               FROM BCS_EMPLOYEE E JOIN BCS_USER_SITE U ON U.SITE_CODE = E.PAY_SITE
              WHERE TRIM(U.USER_ID) = :p_emp AND E.STATUS = 'A' ORDER BY 1",
            [':p_emp' => $empCode]
        )),
        'leaveCodes'    => eppLbLeaveCodes(),
        'employee'      => null,
        'siteEmployees' => [],
        'rows'          => [],
        'taskId'        => '',
    ];
    $emp = trim((string)($_GET['emp'] ?? ''));
    if ($emp !== '') {
        $employee = eppAttEmployee($empCode, $emp, true);
        if (!$employee) {
            apiResponse(false, "Employee {$emp} isn't paid at one of your sites.", null, 404);
        }
        $out = eppLbEmployeeData($employee) + $out;
        $out['siteEmployees'] = eppAttSiteEmployees($employee['site']);
    }
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getLeaveBalance: " . $e->getMessage());
    apiResponse(false, "Unable to load the leave balances. Please try again.", null, 500);
}
