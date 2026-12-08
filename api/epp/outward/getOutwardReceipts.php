<?php
/*
 * Outward: the Receipt tab, outwards of the EPP site in a date range that have a "Through"
 * (courier), without a receipt number yet (or, with withReceipt=Y, with one), as the old page.
 * Request:  GET ?from=YYYY-MM-DD&to=YYYY-MM-DD[&thru=<through>][&withReceipt=Y]
 * Response: { from, to, thru, withReceipt, rows: [record] }   ordered by "To"
 */

require_once __DIR__ . "/outwardCommon.php";

[$site] = eppOutContext();
$from = eppOutDate($_GET['from'] ?? '');
$to = eppOutDate($_GET['to'] ?? '');
$thru = eppOutText($_GET['thru'] ?? '');
$withReceipt = ($_GET['withReceipt'] ?? '') === 'Y';
$errors = eppOutRangeErrors($from, $to);
if (mb_strlen($thru) > 100) {
    $errors['thru'] = "Please select from the list.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

try {
    $rows = multiRec(
        EPP_OUT_SELECT . "
          WHERE O.STATUS = 'A' AND O.SITE_CODE = :p_site
            AND O.ASON_DATE >= TO_DATE(:p_fr, 'YYYY-MM-DD') AND O.ASON_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
            AND O.OUTWARD_THRU IS NOT NULL
            AND (:p_thru IS NULL OR UPPER(TRIM(O.OUTWARD_THRU)) = :p_thru)
            AND O.RECPT_NO IS " . ($withReceipt ? "NOT NULL" : "NULL") . "
          ORDER BY O.OUTWARD_TO, O.ID",
        [':p_site' => $site, ':p_fr' => $from, ':p_to' => $to, ':p_thru' => $thru === '' ? null : $thru]
    ) ?: [];
    apiResponse(true, "OK", [
        'from' => $from, 'to' => $to, 'thru' => $thru, 'withReceipt' => $withReceipt,
        'rows' => array_map(fn($r) => eppOutRecord($r, []), $rows),
    ]);
} catch (Throwable $e) {
    error_log("getOutwardReceipts: " . $e->getMessage());
    apiResponse(false, "Unable to load the receipts. Please try again.", null, 500);
}
