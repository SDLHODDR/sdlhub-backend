<?php
/*
 * PDC: the site's customers, and a customer's cheques.
 * Request:  GET                 -> { site, customers, sizes }
 *           GET ?cust=          -> { site, customers, sizes, view }
 *           GET ?task=<taskId>  -> { view }   (the task's customer and site; also for users who have only the task)
 * view: { cust, custName, site, cheques, last, newCount, pending }
 */

require_once __DIR__ . "/pdcCommon.php";

try {
    $access = eppPdcAccess($empCode);
    if (isset($_GET['task'])) {
        [, $cust, $site] = eppPdcTask(trim((string)$_GET['task']), $empCode);
        apiResponse(true, "Loaded.", ['view' => eppPdcView($cust, $site)]);
    }
    if ($access !== 'edit') {
        apiResponse(false, "You don't have access to " . EPP_PDC_SCREEN . ".", null, 403);
    }
    [$site] = eppAcSite();
    $customers = eppPdcCustomers($site);
    $out = ['site' => $site, 'customers' => $customers, 'sizes' => eppAcSizes(['BCS_CUST_PDC'])['BCS_CUST_PDC'] ?? []];
    $cust = eppItemText($_GET['cust'] ?? '');
    if ($cust !== '') {
        if (!eppTsIn($cust, $customers)) {
            apiResponse(false, "This customer isn't set up for PDC at {$site}.", null, 404);
        }
        $out['view'] = eppPdcView($cust, $site);
    }
    apiResponse(true, "Loaded.", $out);
} catch (Throwable $e) {
    eppAcFail($e, "getPdc", "Unable to load the cheques.");
}
