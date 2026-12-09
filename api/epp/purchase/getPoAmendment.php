<?php
/*
 * PO Amendment: the pickers and one amendment.
 * Request:  GET [?amd=<AMD_NO>][&task=1]   (task=1: opened from its "po_amnd" task)
 * Response: { canEdit, site, year: {fr, to}, today, orders, amendments, taxEnvs, sizes, amendment|null, lines, orderLines }
 *   orderLines: the amendment's order lines (what can be amended), only while it is New
 */

require_once __DIR__ . "/poAmdCommon.php";

try {
    $access = eppPamAccess($empCode);
    $site = eppTaskSite();
    $amdNo = mb_strtoupper(trim((string)($_GET['amd'] ?? '')));
    $fromTask = ($_GET['task'] ?? '') === '1';
    [, $fr, $to] = eppPoYear();

    $loaded = null;
    if ($amdNo !== '') {
        $loaded = eppPamLoad($amdNo);
        if (!$loaded || (!$fromTask && $loaded['amendment']['site'] !== $site)) {
            apiResponse(false, "Amendment {$amdNo} wasn't found for the chosen company.", null, 404);
        }
    } elseif ($access !== 'edit') {
        apiResponse(false, "You don't have access to PO Amendment.", null, 403);
    }
    $a = $loaded['amendment'] ?? null;
    $editable = $a && $a['status'] === 'N' && $a['poOpen'];

    apiResponse(true, "OK", [
        'canEdit'    => $access === 'edit' && !$fromTask && $site !== '',
        'site'       => $site,
        'year'       => ['fr' => $fr, 'to' => $to],
        'today'      => date('Y-m-d'),
        'orders'     => !$fromTask && $site !== '' ? eppPamOrders($site, $a['poNo'] ?? '') : [],
        'amendments' => !$fromTask && $site !== '' ? eppPamList($site) : [],
        'taxEnvs'    => eppPamTaxEnvs(),
        'sizes'      => ['remarks' => eppPoSize('BCS_PO_AMND', 'REMARKS', 500)],
        'amendment'  => $a,
        'lines'      => $loaded['lines'] ?? [],
        'orderLines' => $editable ? eppPamOrderLines($a['poNo']) : [],
    ]);
} catch (Throwable $e) {
    error_log("getPoAmendment: " . $e->getMessage());
    apiResponse(false, "Unable to load the amendment. Please try again.", null, 500);
}
