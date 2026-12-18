<?php
/*
 * MRP Calculation: the pickers, a month's filling plan, a level, the RM / PM, and the jobs' status.
 * Request:  GET                        { canEdit, months, calcs }
 *           GET ?month=YYYYMM          the month's view (its calculation, if any)
 *           GET ?id=<ID>               a calculation's view
 *           GET ?id=<ID>&level=N       a level's rows (N = BATCH_TYPE, 2..)
 *           GET ?id=<ID>&ser=RM|PM     the materials
 *           GET ?jobs=<ID>             { pending, failed }
 * View:     { month, monthText, calc {id, month, descr}|null, periods, plan, levels, jobs {pending, failed} }
 */

require_once __DIR__ . "/mrpCalcCommon.php";

try {
    $access = eppMrpAccess($empCode);
    $site = eppAdiSite();
    $id = trim((string)($_GET['id'] ?? $_GET['jobs'] ?? ''));
    $calc = null;
    if ($id !== '') {
        if (!preg_match('/^\d{1,15}$/', $id) || !($calc = eppMrpCalc($site, $id))) {
            apiResponse(false, "This calculation wasn't found for the chosen company.", null, 404);
        }
    }

    if (isset($_GET['jobs'])) {
        apiResponse(true, "OK", eppMrpJobs($calc['id']));
    }
    if ($calc && isset($_GET['level'])) {
        $lvl = (int)$_GET['level'];
        if (!in_array($lvl, eppMrpLevels($calc['id']), true)) {
            apiResponse(false, "This level wasn't found.", null, 404);
        }
        apiResponse(true, "OK", ['level' => $lvl, 'rows' => eppMrpLevel($site, $calc['id'], $lvl), 'jobs' => eppMrpJobs($calc['id'])]);
    }
    if ($calc && isset($_GET['ser'])) {
        $ser = strtoupper(trim((string)$_GET['ser']));
        if (!in_array($ser, EPP_MRP_SERIES, true)) {
            apiResponse(false, "Invalid material type.", null, 400);
        }
        apiResponse(true, "OK", ['ser' => $ser, 'rows' => eppMrpMaterials($site, $calc['id'], $ser)]);
    }

    [$year, $fr, $to] = eppAdiYear();
    $months = eppMrpMonths($year);
    $view = null;
    if ($calc) {
        $view = eppMrpView($site, $calc['month'], $calc);
    } elseif (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!in_array($m, array_column($months, 'value'), true)) {
            apiResponse(false, "Please select a month of the chosen year.", null, 400, ['month' => "Please select a month of the chosen year."]);
        }
        $view = eppMrpView($site, $m, eppMrpCalc($site, '', $m));
    }
    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit',
        'months'  => $months,
        'calcs'   => eppMrpList($site, $fr, $to),
        'view'    => $view,
    ]);
} catch (Throwable $e) {
    error_log("getMrpCalc: " . $e->getMessage());
    apiResponse(false, "Unable to load the MRP calculation. Please try again.", null, 500);
}
