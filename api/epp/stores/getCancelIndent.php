<?php
/*
 * Cancel Indent: the open indents to cancel, or one indent's items.
 * Request:  GET ?date=YYYY-MM-DD  -> { date, indents: [...] }   (cancelIndentCommon.php, eppCinIndents)
 *           GET ?ind=<IND_NO>     -> [{ itemCode, descr, unit, quantity, reqDate, instruction, remarks, ... }]
 */

require_once __DIR__ . "/cancelIndentCommon.php";

try {
    eppCinAccess($empCode);
    $site = eppIndSite();
    $indNo = mb_strtoupper(trim((string)($_GET['ind'] ?? '')));
    if ($indNo !== '') {
        $ind = eppIndRow($indNo);
        if (!$ind || trim((string)$ind['SITE_CODE_ORI']) !== $site) {
            apiResponse(false, "Indent {$indNo} wasn't found for the chosen company.", null, 404);
        }
        apiResponse(true, "OK", eppIndLines($indNo));
    }
    $date = eppIndDate($_GET['date'] ?? '') ?: date('Y-m-d');
    apiResponse(true, "OK", ['date' => $date, 'indents' => eppCinIndents($site, $date)]);
} catch (Throwable $e) {
    error_log("getCancelIndent: " . $e->getMessage());
    apiResponse(false, "Unable to load the indents. Please try again.", null, 500);
}
