<?php
/*
 * Outward Reference: references of the EPP site in the user's departments for a date range
 * (the list view and the dropdown to pick one to change), latest first.
 * Request:  GET ?from=YYYY-MM-DD&to=YYYY-MM-DD   (at most EPP_OUT_LIST_DAYS days)
 * Response: { from, to, rows: [record] }   record as eppOrfRecord()
 */

require_once __DIR__ . "/outwardRefCommon.php";

[$site] = eppOrfContext();
$from = eppOutDate($_GET['from'] ?? '');
$to = eppOutDate($_GET['to'] ?? '');
$errors = eppOrfRangeErrors($from, $to);
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

try {
    $rows = multiRec(
        EPP_ORF_SELECT . "
            AND R.OUTWARD_DATE >= TO_DATE(:p_fr, 'YYYY-MM-DD') AND R.OUTWARD_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
          ORDER BY R.ID DESC",
        [':p_site' => $site, ':p_emp' => $empCode, ':p_fr' => $from, ':p_to' => $to]
    ) ?: [];
    $docs = eppOrfDocs(array_filter(array_column($rows, 'OUTWARD_ID')));
    apiResponse(true, "OK", ['from' => $from, 'to' => $to, 'rows' => array_map(fn($r) => eppOrfRecord($r, $docs), $rows)]);
} catch (Throwable $e) {
    error_log("getOutwardRefList: " . $e->getMessage());
    apiResponse(false, "Unable to load the references. Please try again.", null, 500);
}
