<?php
/*
 * BOM (Standard), and the BOM page through getBom.php: the form's lists, a BOM, the table view, item searches.
 * Request:  GET                                        -> { site, bomEnabled, boms, units, types, reqTypes, tests, sizes }
 *           GET ?part=bom&id=<BOM_CODE>                -> { bom, lines, alts, prods, days, tests } (bomStdCommon.php, eppBsdLoad)
 *           GET ?part=rows                             -> every BOM of the site, for the table view
 *           GET ?part=items&kind=main|site|alt&q=[&id=] -> [{ value, label }], at most 50
 *           GET ?part=base&item=[&id=]                 -> { otherBase }  the item's other base BOM, or ''
 */

require_once __DIR__ . "/bomStdCommon.php";

try {
    eppBsdAccess($empCode, true);
    $site = eppBsdSite();
    $part = (string)($_GET['part'] ?? '');
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));

    if ($part === 'bom') {
        apiResponse(true, "OK", eppBsdLoad($id, $site));
    }
    if ($part === 'rows') {
        apiResponse(true, "OK", eppBsdRows($site));
    }
    if ($part === 'items') {
        $kind = (string)($_GET['kind'] ?? '');
        apiResponse(true, "OK", eppBsdItems($site, in_array($kind, ['main', 'alt'], true) ? $kind : 'site', mb_substr((string)($_GET['q'] ?? ''), 0, 100), $id));
    }
    if ($part === 'base') {
        apiResponse(true, "OK", ['otherBase' => eppBsdOtherBase(trim((string)($_GET['item'] ?? '')), $id)]);
    }

    apiResponse(true, "OK", [
        'site'     => $site,
        // Whether any of the company's item series has BOM enabled (else there are no items to make a BOM for).
        'bomEnabled' => !empty(multiRec("SELECT 1 AS OK FROM BCS_SITE_ITEMSER WHERE SITE_CODE = :p_site AND BOM_ENABLE = 'Y' AND ROWNUM = 1", [':p_site' => $site])),
        'boms'     => eppBsdList($site),
        'units'    => eppItemOpts(multiRec("SELECT UNIT AS V, UNIT AS D FROM BCS_UOM WHERE STATUS = 'A' ORDER BY 1")),
        'types'    => EPP_BSD_TYPES,
        'reqTypes' => EPP_BSD_REQ_TYPES,
        'tests'    => array_map(fn($r) => ['value' => trim((string)$r['ID']), 'label' => trim((string)$r['REQUEST_LABEL'])],
            multiRec("SELECT TO_CHAR(ID) AS ID, REQUEST_LABEL FROM BCS_INTRM_TEST ORDER BY REQUEST_LABEL") ?: []),
        // The BOM page's activities, processes and templates.
        ...(EPP_BSD_MAIN ? eppBomSetup($site) : []),
        'sizes'    => ['descr' => min(120, eppBsdSize(EPP_BSD_TABLES[0], 'DESCR') ?: 120)],
    ]);
} catch (Throwable $e) {
    error_log("getBomStd: " . $e->getMessage());
    apiResponse(false, "Unable to load the BOM. Please try again.", null, 500);
}
