<?php
/*
 * PDC: Send for Authorization. The customer's new cheques at the chosen site become pending (T)
 * and the "pdc" task for the customer and site is raised (or opened again).
 * Request:  POST { cust }
 * Response: { view }
 */

require_once __DIR__ . "/pdcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPdcAccess($empCode, true);
    [$site] = eppAcSite();
    $cust = eppItemText($data['cust'] ?? '');
    if (!eppTsIn($cust, eppPdcCustomers($site))) {
        apiResponse(false, "Please select the customer.", null, 400);
    }
    $b = [':p_cust' => $cust, ':p_site' => $site];
    $sent = eppItemExec("UPDATE BCS_CUST_PDC SET STATUS = 'T' WHERE CUST_CODE = :p_cust AND SITE_CODE = :p_site AND STATUS = 'N'", $b);
    if ($sent < 1) {
        eppTsRollback();
        apiResponse(false, "There are no new cheques to send.", null, 400);
    }
    $view = eppPdcView($cust, $site);
    if (eppTaskRaise(EPP_PDC_TASK, $cust, $view['custName'] !== '' ? $view['custName'] : $cust, $empCode) === null) {
        eppTsRollback();
        apiResponse(false, "The PDC authorization task isn't set up. Please contact the administrator.", null, 500);
    }
    eppTsCommit();
    apiResponse(true, "Sent for authorization.", ['view' => eppPdcView($cust, $site)]);
} catch (Throwable $e) {
    eppAcFail($e, "sendPdcAuth", "Unable to send for authorization. Please try again.");
}
