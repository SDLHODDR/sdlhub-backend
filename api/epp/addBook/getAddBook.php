<?php
/*
 * Address Book: the page's data.
 * Request:  GET ?kind=setup (default) | employees
 * Response: setup     { finEntity, options: {owners, titles, states}, sizes, rows: [contacts] }
 *           employees [{ code, name, company, group, mobile, email, city, speedDial }]
 */

require_once __DIR__ . "/addBookCommon.php";

eppItemAccess($empCode, EPP_ADB_PROC, EPP_ADB_SCREEN);
try {
    if (($_GET['kind'] ?? '') === 'employees') {
        apiResponse(true, "Employees", eppAdbEmployees());
    }
    $fin = eppAdbFinEntity();
    apiResponse(true, "Address Book", [
        'finEntity' => $fin,
        'options'   => eppAdbOptions(),
        'sizes'     => eppAdbSizes(),
        'rows'      => eppAdbList($fin),
    ]);
} catch (Throwable $e) {
    error_log("getAddBook: " . $e->getMessage());
    apiResponse(false, "Unable to load the address book.", null, 500);
}
