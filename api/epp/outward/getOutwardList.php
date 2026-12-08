<?php
/*
 * Outward: the List tab, active outwards of the EPP site in a date range (as the old list).
 * Request:  GET ?from=YYYY-MM-DD&to=YYYY-MM-DD[&emp=<Employee From code>]   (at most EPP_OUT_LIST_DAYS days)
 * Response: { from, to, emp, rows: [record] }   latest first; record as eppOutRecord()
 */

require_once __DIR__ . "/outwardCommon.php";

[$site] = eppOutContext();
$from = eppOutDate($_GET['from'] ?? '');
$to = eppOutDate($_GET['to'] ?? '');
$emp = trim((string)($_GET['emp'] ?? ''));
$errors = eppOutRangeErrors($from, $to);
if (strlen($emp) > 10) {
    $errors['emp'] = "Please select an employee from the list.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

try {
    $rows = multiRec(
        EPP_OUT_SELECT . "
          WHERE O.STATUS = 'A' AND O.SITE_CODE = :p_site
            AND O.ASON_DATE >= TO_DATE(:p_fr, 'YYYY-MM-DD') AND O.ASON_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
            AND (:p_emp IS NULL OR O.OUTWARD_FROM_EMP = :p_emp)
          ORDER BY O.ASON_DATE DESC, O.ID DESC",
        [':p_site' => $site, ':p_fr' => $from, ':p_to' => $to, ':p_emp' => $emp === '' ? null : $emp]
    ) ?: [];
    $docs = eppOutDocs(array_column($rows, 'ID'));
    apiResponse(true, "OK", [
        'from' => $from, 'to' => $to, 'emp' => $emp,
        'rows' => array_map(fn($r) => eppOutRecord($r, $docs), $rows),
    ]);
} catch (Throwable $e) {
    error_log("getOutwardList: " . $e->getMessage());
    apiResponse(false, "Unable to load the outward list. Please try again.", null, 500);
}
