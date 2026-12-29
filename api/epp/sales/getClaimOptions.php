<?php
/*
 * Claims options.
 *   GET ?kind=month&month=YYYY-MM                         claims of a month (menu)              -> [...]
 *   GET ?kind=all                                         claims of the EPP year (menu)         -> [...]
 *   GET ?kind=docs&id=<claim>                             TeamSDL's documents                   -> [{id, type, name, url}]
 *   GET ?kind=log&id=<claim>                              the claim's log                       -> [{on, step, action, by, to, remarks}]
 *   GET ?kind=line&task=<task>&det=<item>[&site&lot&invoice]   the item form's options          -> {...}
 *   GET ?kind=addItems&task=<task>                        items for Add Item                    -> [{value, label}]
 *   GET ?kind=addLots&task=<task>&item=<code>[&invoice]   lots / invoices / stock dates of an item -> {lots, invoices, mfg}
 * docs / log: with the menu, or with &task=<task> of the claim.
 * Claims - Expired: &expired=1 with &id=<claim> in place of &task (line; docs / log with that menu); kind=all&expired=1:
 * the year's closed claims with Expired items (each with expAmt).
 */

require_once __DIR__ . "/claimCommon.php";

try {
    $kind = (string)($_GET['kind'] ?? '');
    $taskId = trim((string)($_GET['task'] ?? ''));

    $exp = !empty($_GET['expired']);
    if ($kind === 'line' && $exp) {
        $c = eppClmxFor(trim((string)($_GET['id'] ?? '')), $empCode);
        $d = eppClmDet($c, trim((string)($_GET['det'] ?? '')));
        $g = fn($k) => array_key_exists($k, $_GET) ? mb_strtoupper(trim((string)$_GET[$k])) : null;
        $out = eppClmLineOptions($c, $d, $empCode, $g('site'), $g('lot'), $g('invoice'));
    } elseif (in_array($kind, ['line', 'addItems', 'addLots'], true)) {
        [, $c, $st] = eppClmTaskFor($taskId, $empCode);
        if ($kind === 'line') {
            if (!in_array($st, ['N', 'T', 'Y'], true)) {
                apiResponse(false, "The items can't be changed at this step.", null, 400);
            }
            $d = eppClmDet($c, trim((string)($_GET['det'] ?? '')));
            $g = fn($k) => array_key_exists($k, $_GET) ? mb_strtoupper(trim((string)$_GET[$k])) : null;
            $out = eppClmLineOptions($c, $d, $empCode, $g('site'), $g('lot'), $g('invoice'));
        } elseif ($st !== 'T') {
            apiResponse(false, "Items are added at the store's verification.", null, 400);
        } elseif ($kind === 'addItems') {
            $out = eppClmAddItems();
        } else {
            $item = mb_strtoupper(trim((string)($_GET['item'] ?? '')));
            $inv = mb_strtoupper(trim((string)($_GET['invoice'] ?? '')));
            $lot = mb_strtoupper(trim((string)($_GET['lot'] ?? '')));
            $out = [
                'lots'     => eppClmAddLots($item, $inv),
                'invoices' => eppClmInvoices($c, $item, $lot),
                'mfg'      => eppClmLotDates($item, $lot)[0],
            ];
        }
    } elseif ($kind === 'docs' || $kind === 'log') {
        $id = trim((string)($_GET['id'] ?? ''));
        $task = $taskId !== '' ? eppTaskLoad($taskId, $empCode) : null;
        $byTask = $task && in_array($task['group'], eppClmGroups(), true) && $task['tranCode'] === $id
            && eppTaskHasProfile($task['taskTypeId'], $empCode);
        if (!$byTask) {
            eppClmMenuAccess($empCode, $exp);
        }
        $c = eppClmRow($id);
        if (!$c) {
            apiResponse(false, "This claim wasn't found.", null, 404);
        }
        $out = $kind === 'docs' ? eppClmDocs($c) : eppClmLog($c);
    } elseif ($kind === 'all' && $exp) {
        eppClmMenuAccess($empCode, true);
        $out = eppClmxYearList();
    } elseif ($kind === 'all' || $kind === 'month') {
        eppItemAccess($empCode, EPP_CLM_PROC, EPP_CLM_SCREEN);
        if ($kind === 'all') {
            $out = eppClmYearList();
        } else {
            $m = eppClmMonth($_GET['month'] ?? '');
            if ($m === '') {
                apiResponse(false, "Please choose a valid month.", null, 400);
            }
            $out = eppClmMonthRows($m);
        }
    } else {
        apiResponse(false, "Unknown option.", null, 400);
    }
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getClaimOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
