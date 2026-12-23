<?php
/*
 * SO Amendment options.
 *   GET ?kind=line&id=<AMD_NO>&line=<SO_DETAILS.ID>          the order line for the item form  -> {...}
 *   GET ?kind=schemes&id=<AMD_NO>&item=<code>&qty=<n>        the schemes fitting a quantity    -> [...]
 *   GET ?kind=month&month=YYYY-MM                            the site's amendments of a month  -> [...]
 *   GET ?kind=all                                            the site's amendments of the year -> [...]
 */

require_once __DIR__ . "/soAmdCommon.php";

try {
    eppSamAccess($empCode);
    $site = eppPoSite();
    $kind = (string)($_GET['kind'] ?? '');
    $id = mb_strtoupper(trim((string)($_GET['id'] ?? '')));
    if ($kind === 'line' || $kind === 'schemes') {
        $a = eppSamRow($id);
        if (!$a || eppSoT($a['SITE_CODE']) !== $site) {
            apiResponse(false, "This amendment wasn't found for the chosen company.", null, 404);
        }
        if ($kind === 'line') {
            $out = eppSamOrderLine($a, trim((string)($_GET['line'] ?? '')));
            if (!$out) {
                apiResponse(false, "This item isn't in sale order " . eppSoT($a['SALE_ORDER']) . ".", null, 404);
            }
            unset($out['despC'], $out['despF']);
            $out['schemes'] = eppSamSchemes($a, $out['item'], (int)$out['qty']);
        } else {
            $out = eppSamSchemes($a, trim((string)($_GET['item'] ?? '')), eppSoInt($_GET['qty'] ?? ''));
        }
    } elseif ($kind === 'all') {
        $out = eppSamYearList($site);
    } elseif ($kind === 'month') {
        $m = trim((string)($_GET['month'] ?? ''));
        if (!preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $m)) {
            apiResponse(false, "Please choose a valid month.", null, 400);
        }
        $out = eppSamMonth($site, $m);
    } else {
        apiResponse(false, "Unknown option.", null, 400);
    }
    oci_rollback($sql___func___con);
    apiResponse(true, "OK", $out);
} catch (Throwable $e) {
    error_log("getSoAmdOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load. Please try again.", null, 500);
}
