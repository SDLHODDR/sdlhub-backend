<?php
/*
 * Consumption Return: the pickers and one return.
 * Request:  GET [?id=<TRAN_ID>][&task=1]   (task=1: opened from its task)
 * Response: { canEdit, site, newDate, minDate, maxDate, items, returns, sizes, ret|null, lines }
 *   ret:   { tranId, site, tranDate, consOrder, itemCode, itemName, remarks, madeBy, status, statusText }
 *   lines: [{ key, consOrder, orderDate, itemSer, lot, bin, rate, issued, issuedOn, oldReturn, maxReturn, quantity }]
 *          while New every issued lot of the item, once sent only the return's own
 */

require_once __DIR__ . "/consReturnCommon.php";

try {
    $access = eppCrtAccess($empCode);
    $site = eppTaskSite();
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';

    $loaded = null;
    if ($id !== '') {
        $loaded = eppCrtLoad($id);
        // From the screen only the chosen company's returns; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['ret']['site'] !== $site)) {
            apiResponse(false, "Consumption return {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to " . EPP_CRT_SCREEN . ".", null, 403);
    }

    [, $fr, $to] = eppAdiYear();
    $today = date('Y-m-d');
    $pickers = !$fromTask && $site !== '';
    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit' && $pickers,
        'site'    => $site,
        'newDate' => eppAdiNewDate(),
        'minDate' => $fr,
        'maxDate' => $to !== '' && $to < $today ? $to : $today,
        'items'   => $pickers ? eppCrtItems($site) : [],
        'returns' => $pickers ? eppCrtList($site) : [],
        'sizes'   => ['remarks' => EPP_CRT_REMARKS_MAX],
        'ret'     => $loaded['ret'] ?? null,
        'lines'   => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getConsReturn: " . $e->getMessage());
    apiResponse(false, "Unable to load the consumption return. Please try again.", null, 500);
}
