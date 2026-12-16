<?php
/*
 * Work Order: the pickers and one order; a BOM for the form; the materials of a new order.
 * Request:  GET ?type=F|P                                     the pickers
 *           GET ?type=F&no=<WORK_ORDER>[&task=1]              with that order (task=1: opened from its "pnd_wo" task)
 *           GET ?type=F&bom=<BOM_CODE>                        { bom }
 *           GET ?type=F&bom=&operation=&date=&quantity=       Get Data: { bom, lines }
 *           GET ?type=F&month=YYYY-MM                         the orders of a month
 * Response: { canEdit, site, newDate, minDate, maxDate, boms, orders, order|null, bom|null, lines }
 *   bom, lines, order: see eppWoBom, eppWoMaterials, eppWoLoad
 */

require_once __DIR__ . "/workOrderCommon.php";

try {
    $type = eppWoType($_GET['type'] ?? '');
    $no = mb_strtoupper(trim((string)($_GET['no'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    $access = eppWoAccess($empCode, $type, !($no !== '' && $fromTask));

    if (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppWoMonth(eppAdiSite(), $type, $m));
    }
    if (isset($_GET['bom'])) {
        $site = eppAdiSite();
        $code = trim((string)$_GET['bom']);
        if (isset($_GET['date'])) {
            [$bom, $opr, $date, $qty] = eppWoCheck(['bomCode' => $code] + $_GET, $site, $type);
            apiResponse(true, "OK", [
                'bom'   => $bom,
                'lines' => eppWoMaterials(eppWoBomLines($code, $opr, $date), $code, $qty, $bom['batchQty'], $site, $date),
            ]);
        }
        $bom = eppWoBoms($site, $type, $code) ? eppWoBom($code, $site, $type) : null;
        if (!$bom) {
            apiResponse(false, "This BOM can't be used for a work order (not confirmed, or its item isn't active).", null, 404);
        }
        apiResponse(true, "OK", ['bom' => $bom]);
    }

    $site = eppTaskSite();
    $loaded = null;
    if ($no !== '') {
        $loaded = eppWoLoad($no);
        // From the screen only the chosen company's orders of the type; the task shows its own.
        if (!$loaded || (!$fromTask && ($loaded['order']['site'] !== $site || $loaded['order']['type'] !== $type))) {
            apiResponse(false, "Work order {$no} wasn't found for the chosen company.", null, 404);
        }
    }
    [, $fr, $to] = eppAdiYear();
    $pickers = !$fromTask && $site !== '';
    apiResponse(true, "OK", [
        'canEdit' => $access === 'edit' && $pickers,
        'site'    => $site,
        'newDate' => eppAdiNewDate(),
        'minDate' => $fr,
        'maxDate' => $to,
        'boms'    => $pickers ? eppWoBoms($site, $type) : [],
        'orders'  => $pickers ? eppWoList($site, $type) : [],
        'order'   => $loaded['order'] ?? null,
        'bom'     => $loaded['bom'] ?? null,
        'lines'   => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getWorkOrder: " . $e->getMessage());
    apiResponse(false, "Unable to load the work order. Please try again.", null, 500);
}
