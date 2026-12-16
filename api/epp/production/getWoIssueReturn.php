<?php
/*
 * WO Issue Return: the pickers; a new return of a work order; one return; the returns of a month.
 * Request:  GET                           { site, newDate, remarksMax, orders, returns }
 *           GET ?order=<WORK_ORDER>       a new return: the lots issued to the order
 *           GET ?id=<TRAN_ID>[&auth=1]    a return (auth=1: opened from its "mat_wo_ret" task)
 *           GET ?month=YYYY-MM            the table view
 * Response for an order or a return: see eppWrView, with newDate and remarksMax
 */

require_once __DIR__ . "/woIssueReturnCommon.php";

try {
    $auth = ($_GET['auth'] ?? '') === '1';
    $edit = eppWrAccess($empCode, !$auth) === 'edit';
    $no = mb_strtoupper(trim((string)($_GET['order'] ?? '')));
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $base = ['site' => eppTaskSite(), 'newDate' => date('Y-m-d'), 'remarksMax' => eppWiRemarksMax()];

    if ($id !== '') {
        $r = eppWrById($id);
        $wo = $r ? eppWoRow(eppWoTrim($r['WORK_ORDER'])) : null;
        if (!$r || !$wo || (!$auth && eppWoTrim($r['SITE_CODE']) !== eppTaskSite())) {
            apiResponse(false, "Return {$id} wasn't found for the chosen company.", null, 404);
        }
        apiResponse(true, "OK", $base + eppWrView($wo, $r, $edit && !$auth));
    }
    $site = eppAdiSite();
    if ($no !== '') {
        $wo = eppWrOrders($site, $no) ? eppWoRow($no) : null;
        if (!$wo) {
            apiResponse(false, "Materials can't be returned from work order {$no}: it isn't released, is fully received or has no authorized issue.", null, 404);
        }
        apiResponse(true, "OK", $base + eppWrView($wo, null, $edit));
    }
    if (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppWiMonth($site, $m, 'R'));
    }
    apiResponse(true, "OK", $base + ['orders' => eppWrOrders($site), 'returns' => eppWiList($site, 'R')]);
} catch (Throwable $e) {
    error_log("getWoIssueReturn: " . $e->getMessage());
    apiResponse(false, "Unable to load the issue return. Please try again.", null, 500);
}
