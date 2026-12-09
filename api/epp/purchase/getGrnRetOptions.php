<?php
/*
 * GRN Return pickers.
 * Request:  GET ?kind=grns&po=<PURC_ORDER>[&id=<TRAN_ID>]  -> [{value, label, date}]
 *           GET ?kind=month&month=YYYY-MM                  -> [{ tranId, date, poNo, grnNo, supplier, remarks, total, status, statusText }]
 */

require_once __DIR__ . "/grnRetCommon.php";

try {
    eppGrtAccess($empCode, true);
    $site = eppPoSite();
    $kind = trim((string)($_GET['kind'] ?? ''));
    if ($kind === 'grns') {
        $po = mb_strtoupper(trim((string)($_GET['po'] ?? '')));
        apiResponse(true, "OK", eppGrtGrns($po, $site, mb_strtoupper(trim((string)($_GET['id'] ?? '')))));
    }
    if ($kind === 'month') {
        $m = trim((string)($_GET['month'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppGrtMonth($site, $m));
    }
    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getGrnRetOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
