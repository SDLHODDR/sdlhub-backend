<?php
/*
 * Work Order Receipt: the picker, one receipt, or a receipt task.
 * Request:  GET                        the picker (the chosen year's receipts)
 *           GET ?id=<TRAN_ID>          that receipt (view)
 *           GET ?task=<task ID>        a "rec_wo" (the order's item to receive) or "conf_rec_wo" task (the receipt to receive)
 *           GET ?month=YYYY-MM         the receipts of a month
 * Response: { canEdit, minDate, maxDate, receipts, lotMax, view|null }; view: see eppWrcView
 *           ({ can: "edit" | "confirm" | "", taskId, blocked, order, receipt|null, rate, lotFromQc })
 */

require_once __DIR__ . "/woReceiptCommon.php";

try {
    $id = trim((string)($_GET['id'] ?? ''));
    $taskId = trim((string)($_GET['task'] ?? ''));
    $access = eppWrcAccess($empCode);

    if (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppWrcMonth(eppAdiSite(), $m));
    }

    $site = eppTaskSite();
    $view = null;
    if ($taskId !== '') {
        [$task, $wo, $item, $rcp] = eppWrcFromTask($taskId, $empCode);
        $view = eppWrcView($wo, $item, $rcp, $task);
    } elseif ($id !== '') {
        $rcp = eppWrcById($id);
        if (!$rcp || eppWoTrim($rcp['SITE_CODE']) !== $site) {
            apiResponse(false, "This work order receipt wasn't found for the chosen company.", null, 404);
        }
        $wo = eppWoRow(eppWoTrim($rcp['WORK_ORDER']));
        if (!$wo) {
            apiResponse(false, "This receipt's work order wasn't found.", null, 404);
        }
        $view = eppWrcView($wo, eppWoTrim($rcp['ITEM_CODE']), $rcp, null);
    }
    [, $fr, $to] = eppAdiYear();
    apiResponse(true, "OK", [
        'canEdit'  => $access === 'edit',
        'minDate'  => $fr,
        'maxDate'  => $to,
        'receipts' => $taskId === '' && $site !== '' ? eppWrcList($site) : [],
        'lotMax'   => eppWrcLotMax(),
        'view'     => $view,
    ]);
} catch (Throwable $e) {
    error_log("getWoReceipt: " . $e->getMessage());
    apiResponse(false, "Unable to load the work order receipt. Please try again.", null, 500);
}
