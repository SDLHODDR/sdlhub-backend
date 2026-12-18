<?php
/*
 * Production Plan: the pickers, a month's filling plan, the batches and the materials.
 * Request:  GET                        { canEdit, months, plans, view: null }
 *           GET ?month=YYYYMM          the month's view (its plan, if any)
 *           GET ?id=<TRAN_ID>          a plan's view
 *           GET ?id=<TRAN_ID>&type=F|S { type, rows } (bulk batches / semi finished)
 *           GET ?id=<TRAN_ID>&rm=1     { rows } (RM/PM)
 * View:     { month, monthText, plan {tranId, month, date}|null, periods, rows, counts {F, S, RM} }
 */

require_once __DIR__ . "/prodPlanCommon.php";

try {
    $access = eppPplAccess($empCode);
    $site = eppAdiSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $plan = null;
    if ($id !== '' && !($plan = eppPplPlan($site, $id))) {
        apiResponse(false, "This production plan wasn't found for the chosen company.", null, 404);
    }
    if ($plan && isset($_GET['type'])) {
        $t = strtoupper(trim((string)$_GET['type']));
        if (!isset(EPP_PPL_TYPES[$t])) {
            apiResponse(false, "Invalid batch type.", null, 400);
        }
        apiResponse(true, "OK", ['type' => $t, 'rows' => eppPplBatches($site, $plan['month'], $t)]);
    }
    if ($plan && isset($_GET['rm'])) {
        apiResponse(true, "OK", ['rows' => eppPplMaterials($site, $plan['month'])]);
    }

    [$year, $fr, $to] = eppAdiYear();
    $months = eppMrpMonths($year);
    $view = null;
    if ($plan) {
        $view = eppPplView($site, $plan['month'], $plan);
    } elseif (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!in_array($m, array_column($months, 'value'), true)) {
            apiResponse(false, "Please select a month of the chosen year.", null, 400, ['month' => "Please select a month of the chosen year."]);
        }
        $view = eppPplView($site, $m, eppPplPlan($site, '', $m));
    }
    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit',
        'months'  => $months,
        'plans'   => eppPplList($site, $fr, $to),
        'view'    => $view,
    ]);
} catch (Throwable $e) {
    error_log("getProdPlan: " . $e->getMessage());
    apiResponse(false, "Unable to load the production plan. Please try again.", null, 500);
}
