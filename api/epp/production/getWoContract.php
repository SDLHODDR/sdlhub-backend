<?php
/*
 * Work Order (Contract): the pickers and one contract; a BOM for the form; the materials of a process quantity.
 * Request:  GET                                         the pickers
 *           GET ?id=<ID>[&task=1]                       with that contract (task=1: opened from its "wo_subcontract" task)
 *           GET ?bom=<BOM_CODE>[&pack=1]                { bom } (pack=1: a packing BOM)
 *           GET ?bom=&quantity=&date=                   the Work Order tab's materials: { bom, lines }
 *           GET ?month=YYYY-MM                          the contracts of a month
 * Response: { canEdit, site, newDate, minDate, maxDate, suppliers, boms, packBoms, contracts, refOrderMax, remarksMax,
 *             contract|null, bom|null, lines, issued, packs }  (see eppScLoad)
 */

require_once __DIR__ . "/woContractCommon.php";

try {
    $id = trim((string)($_GET['id'] ?? ''));
    $fromTask = ($_GET['task'] ?? '') === '1';
    $access = eppScAccess($empCode, !($id !== '' && $fromTask));

    if (isset($_GET['month'])) {
        $m = trim((string)$_GET['month']);
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Invalid month.", null, 400);
        }
        apiResponse(true, "OK", eppScMonth(eppAdiSite(), $m));
    }
    if (isset($_GET['bom'])) {
        $site = eppAdiSite();
        $code = trim((string)$_GET['bom']);
        $pack = ($_GET['pack'] ?? '') === '1';
        $bom = $code !== '' && eppScBoms($site, $pack, $code) ? eppScBom($code, $site) : null;
        if (!$bom) {
            apiResponse(false, "This BOM can't be used here (its item or series isn't active" . ($pack ? ", or it isn't confirmed" : '') . ").", null, 404);
        }
        if (!isset($_GET['quantity'])) {
            apiResponse(true, "OK", ['bom' => $bom]);
        }
        $qty = eppAdiQty($_GET['quantity']);
        $date = eppAdiDate($_GET['date'] ?? '');
        if ($qty === '' || $date === '') {
            apiResponse(false, "Please enter the date and a process quantity above 0.", null, 400);
        }
        if ($bom['blocked'] !== '') {
            apiResponse(false, $bom['blocked'] . '.', null, 400);
        }
        apiResponse(true, "OK", ['bom' => $bom, 'lines' => eppScMaterials($code, $qty, $bom['batchQty'], $site, $date, null)]);
    }

    $site = eppTaskSite();
    $loaded = null;
    if ($id !== '') {
        $loaded = eppScLoad($id);
        // From the screen only the chosen company's; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['contract']['site'] !== $site)) {
            apiResponse(false, "This work order (contract) wasn't found for the chosen company.", null, 404);
        }
    }
    [, $fr, $to] = eppAdiYear();
    $pickers = !$fromTask && $site !== '';
    $suppliers = $pickers ? eppScSuppliers($site, $loaded['contract']['suppCode'] ?? '') : [];
    apiResponse(true, "OK", [
        'canEdit'     => $access === 'edit' && $pickers,
        'site'        => $site,
        'newDate'     => eppAdiNewDate(),
        'minDate'     => $fr,
        'maxDate'     => $to,
        'suppliers'   => $suppliers,
        'boms'        => $pickers ? eppScBoms($site, false) : [],
        'packBoms'    => $pickers ? eppScBoms($site, true) : [],
        'contracts'   => $pickers ? eppScList($site) : [],
        'refOrderMax' => eppScSize('REF_ORDER', 500),
        'remarksMax'  => eppScSize('REMARKS', 200),
        'contract'    => $loaded['contract'] ?? null,
        'bom'         => $loaded['bom'] ?? null,
        'lines'       => $loaded['lines'] ?? [],
        'issued'      => $loaded['issued'] ?? [],
        'packs'       => $loaded['packs'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getWoContract: " . $e->getMessage());
    apiResponse(false, "Unable to load the work order (contract). Please try again.", null, 500);
}
