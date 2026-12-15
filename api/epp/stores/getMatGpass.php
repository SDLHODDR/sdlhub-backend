<?php
/*
 * Material Gatepass (P-Ret): the pickers and one gatepass, or a supplier's lots.
 * Request:  GET [?id=<MPASS_NO>][&task=1]   (task=1: opened from its task)
 *           GET ?supp=<SUPP_CODE>&date=YYYY-MM-DD[&id=<MPASS_NO>]  -> { lines } for the form
 * Response: { canEdit, site, newDate, minDate, maxDate, suppliers, passes, sizes, pass|null, lines }
 *   pass:  { mpassNo, site, date, suppCode, suppName, transName, boxes, lrNo, lrDate, lorryNo, remarks, madeBy, status, statusText }
 *   lines: [{ key, rcpNo, retNo, retDate, itemCode, descr, lot, batch, rejected, other, balance, maxReturn, quantity }]
 *          (once sent: without other, balance, maxReturn)
 */

require_once __DIR__ . "/matGpassCommon.php";

try {
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    $supp = trim((string)($_GET['supp'] ?? ''));
    if ($supp !== '') {
        eppMgpAccess($empCode, true);
        $site = eppAdiSite();
        $date = eppAdiDate($_GET['date'] ?? '');
        if ($date === '') {
            apiResponse(false, "Please enter the date.", null, 400);
        }
        apiResponse(true, "OK", ['lines' => array_values(eppMgpLots($site, $supp, $date, $id))]);
    }

    $access = eppMgpAccess($empCode);
    $site = eppTaskSite();
    $fromTask = ($_GET['task'] ?? '') === '1';
    $loaded = null;
    if ($id !== '') {
        $loaded = eppMgpLoad($id);
        // From the screen only the chosen company's gatepasses; the task shows its own.
        if (!$loaded || (!$fromTask && $loaded['pass']['site'] !== $site)) {
            apiResponse(false, "Gatepass {$id} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to " . EPP_MGP_SCREEN . ".", null, 403);
    }

    [, $fr, $to] = eppAdiYear();
    $today = date('Y-m-d');
    $pickers = !$fromTask && $site !== '';
    apiResponse(true, "OK", [
        'canEdit'   => $access === 'edit' && $pickers,
        'site'      => $site,
        'newDate'   => eppAdiNewDate(),
        'minDate'   => $fr,
        'maxDate'   => $to !== '' && $to < $today ? $to : $today,
        'suppliers' => $pickers ? eppMgpSuppliers($site) : [],
        'passes'    => $pickers ? eppMgpList($site) : [],
        'sizes'     => EPP_MGP_SIZES,
        'pass'      => $loaded['pass'] ?? null,
        'lines'     => $loaded['lines'] ?? [],
    ]);
} catch (Throwable $e) {
    error_log("getMatGpass: " . $e->getMessage());
    apiResponse(false, "Unable to load the gatepass. Please try again.", null, 500);
}
