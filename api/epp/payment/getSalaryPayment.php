<?php
/*
 * Payment > Salary Payment (see spCommon.php).
 * Request:  GET                               { context, access, payments, payModes, banks, analyses, groups }
 *           GET ?id=<TRAN_ID>                 the same with payment {..., lines}
 *           GET ?bank=<code>                  { bank: {balName, balCctrName, bcName, bcCctrName, ...} }
 *           GET ?employees=<TRAN_ID>[&group=] { employees }   employees with open bills, not on the payment
 *           GET ?items=<TRAN_ID>&emps=a,b | &group=g   { employees: [{emp, name, items}] }   the details popup
 */

require_once __DIR__ . "/spCommon.php";

try {
    $access = eppSpAccess($empCode);
    $ctx = eppVchContext();

    if (isset($_GET['bank'])) {
        apiResponse(true, "", ['bank' => eppPayBank(eppItemText($_GET['bank']))]);
    }
    foreach (['employees', 'items'] as $what) {
        if (isset($_GET[$what])) {
            $sp = eppSpRow(eppItemText($_GET[$what]), $ctx['site']);
            if (!$sp) {
                apiResponse(false, "Salary payment not found.", null, 404);
            }
            $group = eppItemText($_GET['group'] ?? '');
            if ($what === 'employees') {
                apiResponse(true, "", ['employees' => eppSpEmployees($sp, $ctx, $group)]);
            }
            $errors = [];
            $codes = eppSpPickedEmployees($errors, $sp, $ctx, explode(',', (string)($_GET['emps'] ?? '')), $group);
            eppTsErrors($errors);
            apiResponse(true, "", ['employees' => eppSpOpenItems($sp, $ctx, $codes)]);
        }
    }

    $id = eppItemText($_GET['id'] ?? '');
    $page = eppSpPage($ctx, $access, $id);
    if ($id !== '' && !$page['payment']) {
        apiResponse(false, "{$id} isn't one of {$ctx['site']}'s salary payments.", $page, 404);
    }
    apiResponse(true, "", $page);
} catch (Throwable $e) {
    eppAcFail($e, "getSalaryPayment", "Unable to load the salary payments.");
}
