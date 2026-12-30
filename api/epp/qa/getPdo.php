<?php
/*
 * PDO Entry: the page, one complaint, the lists and the look-ups.
 * Request:  GET                       the page: { access, today, minDate, maxDate, sizes, options, pdos (picker), pendingCount,
 *                                     pdo: null, can: "entry" | "", ... }  (can "entry": may register a new one)
 *           GET ?ref=<REF_NO>          with that complaint (see eppPdoLoad: { pdo, chosen, can, docKinds, docs })
 *           GET ?list=year|pending     the table view: the year's complaints | the open ones this user holds
 *           GET ?lookup=item|mkt|mgr|cust&q=<text>   options as the user types
 *           GET ?invoice=<SO number>   that order's invoice { invoiceNo, invoiceDate } | null
 */

require_once __DIR__ . "/pdoCommon.php";

try {
    $access = eppPdoAccess($empCode);

    if (isset($_GET['lookup'])) {
        $kind = (string)$_GET['lookup'];
        if (!in_array($kind, ['item', 'mkt', 'mgr', 'cust'], true)) {
            apiResponse(false, "Invalid look-up.", null, 400);
        }
        apiResponse(true, "OK", eppPdoLookup($kind, mb_substr((string)($_GET['q'] ?? ''), 0, 60)));
    }
    if (isset($_GET['invoice'])) {
        apiResponse(true, "OK", eppPdoInvoice(mb_substr((string)$_GET['invoice'], 0, 30)));
    }
    if (isset($_GET['list'])) {
        $list = (string)$_GET['list'];
        if (!in_array($list, ['year', 'pending'], true)) {
            apiResponse(false, "Invalid list.", null, 400);
        }
        apiResponse(true, "OK", $list === 'year' ? eppPdoYearRows() : eppPdoPendingRows($empCode));
    }

    $ref = mb_strtoupper(trim((string)($_GET['ref'] ?? '')));
    $loaded = null;
    if ($ref !== '') {
        $loaded = eppPdoLoad($ref, $empCode);
        if (!$loaded) {
            apiResponse(false, "PDO {$ref} wasn't found.", null, 404);
        }
    }
    [, $fr, $to] = eppAdiYear();
    $year = eppPdoYearRows();
    apiResponse(true, "OK", ($loaded ?? []) + [
        'access'       => $access,
        'today'        => date('Y-m-d'),
        'minDate'      => $fr,
        'maxDate'      => $to,
        'sizes'        => eppPdoSizes(),
        'options'      => eppPdoOptions(),
        'pdos'         => eppPdoPicker($year),
        'pendingCount' => count(eppPdoPendingRows($empCode)),
        'pdo'          => null,
        'chosen'       => [],
        'can'          => $access === 'edit' ? 'entry' : '',
        'docKinds'     => [],
        'docs'         => [],
    ]);
} catch (Throwable $e) {
    error_log("getPdo: " . $e->getMessage());
    apiResponse(false, "Unable to load the PDO. Please try again.", null, 500);
}
