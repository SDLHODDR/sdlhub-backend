<?php
/*
 * Work Order Issue: the pickers; the issue of an "iss_wo" task; one issue; the issues of a month.
 * Request:  GET                           the pickers: { site, newDate, minDate, maxDate, remarksMax, pending, issues }
 *           GET ?task=<id>[&date=]        an "iss_wo" task: its open issue, or a new one (date: Get Data, the lots with stock on it)
 *           GET ?id=<TRAN_ID>[&auth=1]    an issue (auth=1: opened from its "mat_wo" task)
 *           GET ?month=YYYY-MM            the table view
 * Response for a task or an issue: see eppWiView, with the dates
 */

require_once __DIR__ . "/woIssueCommon.php";

try {
    $taskId = trim((string)($_GET['task'] ?? ''));
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $auth = ($_GET['auth'] ?? '') === '1';
    [, $fr, $to] = eppAdiYear();
    $today = date('Y-m-d');
    $base = ['site' => eppTaskSite(), 'newDate' => eppAdiNewDate(), 'minDate' => $fr, 'maxDate' => $to !== '' && $to < $today ? $to : $today,
        'remarksMax' => eppWiRemarksMax()];

    if ($taskId !== '') {
        eppWiAccess($empCode, false, EPP_WI_TASK);
        [$task, $wo, $opr] = eppWiFromTask($taskId, $empCode);
        $date = '';
        if (isset($_GET['date'])) {
            $date = eppAdiDate($_GET['date']);
            $error = eppWiDateError($date, 'issue date');
            if ($error !== '') {
                apiResponse(false, $error, null, 400, ['date' => $error]);
            }
        }
        apiResponse(true, "OK", $base + eppWiView($wo, $opr, eppWiOpenIssue(eppWoTrim($wo['WORK_ORDER']), $opr), $task, $date));
    }
    eppWiAccess($empCode, !$auth);
    if (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppWiMonth(eppAdiSite(), $m));
    }
    if ($id !== '') {
        $i = eppWiById($id);
        $wo = $i ? eppWoRow(eppWoTrim($i['WORK_ORDER'])) : null;
        if (!$i || !$wo || (!$auth && eppWoTrim($i['SITE_CODE']) !== eppTaskSite())) {
            apiResponse(false, "Issue {$id} wasn't found for the chosen company.", null, 404);
        }
        // Not sent yet: it can be worked on here by who may act on its task.
        $task = !$auth && eppWiStatus($i) === 'N' && eppWoTrim($i['TRAN_TYPE']) === 'I' ? eppTaskLoad(eppWoTrim($i['TASK_ID']), $empCode) : null;
        apiResponse(true, "OK", $base + eppWiView($wo, eppWoTrim($i['OPR']), $i, $task && $task['group'] === EPP_WI_TASK ? $task : null));
    }
    $site = eppAdiSite();
    apiResponse(true, "OK", $base + ['pending' => eppWiPending($site, $empCode), 'issues' => eppWiList($site)]);
} catch (Throwable $e) {
    error_log("getWoIssue: " . $e->getMessage());
    apiResponse(false, "Unable to load the work order issue. Please try again.", null, 500);
}
