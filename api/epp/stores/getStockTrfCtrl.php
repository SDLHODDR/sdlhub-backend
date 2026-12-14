<?php
/*
 * Stock Transfer Control: the finance entity's rows and the choices.
 * Response: { canEdit, finEntity, list: [{ id, code, label, siteFrom, siteTo, acctRcp, acctRcpName, cctrRcp, cctrRcpName,
 *             acctPay, acctPayName, cctrPay, cctrPayName, changedOn, changedBy }], sites, accounts, cctrs }
 */

require_once __DIR__ . "/stockTrfCtrlCommon.php";

try {
    $access = eppStcAccess($empCode);
    $fe = eppStcFinEntity();
    apiResponse(true, "OK", ['canEdit' => $access === 'edit', 'finEntity' => $fe, 'list' => eppStcList($fe)] + eppStcOptions($fe));
} catch (Throwable $e) {
    error_log("getStockTrfCtrl: " . $e->getMessage());
    apiResponse(false, "Unable to load the stock transfer control.", null, 500);
}
