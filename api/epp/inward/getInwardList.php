<?php
/*
 * Inward: the List tab, active inwards of a date range (every site, as the old list).
 * Request:  GET ?from=YYYY-MM-DD&to=YYYY-MM-DD   (at most EPP_INW_LIST_DAYS days)
 * Response: { from, to, rows: [{ id, date, refNo, mode, thru, from, to, toName, place,
 *             subject, remarks, site, docs: [{id, name}] }] }   latest first
 */

require_once __DIR__ . "/inwardCommon.php";

$from = eppInwDate($_GET['from'] ?? '');
$to = eppInwDate($_GET['to'] ?? '');
$errors = [];
if ($from === '') {
    $errors['from'] = "Please select the from date.";
}
if ($to === '') {
    $errors['to'] = "Please select the to date.";
}
if (!$errors && $to < $from) {
    $errors['to'] = "The to date can't be before the from date.";
}
if (!$errors && (new DateTime($from))->diff(new DateTime($to))->days >= EPP_INW_LIST_DAYS) {
    $errors['to'] = "Please choose at most " . EPP_INW_LIST_DAYS . " days.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

try {
    $rows = multiRec(
        EPP_INW_SELECT . "
          WHERE I.STATUS = 'A'
            AND I.ASON_DATE >= TO_DATE(:p_fr, 'YYYY-MM-DD') AND I.ASON_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
          ORDER BY I.ASON_DATE DESC, I.ID DESC",
        [':p_fr' => $from, ':p_to' => $to]
    ) ?: [];
    $docs = eppInwDocs(array_column($rows, 'ID'));
    apiResponse(true, "OK", ['from' => $from, 'to' => $to, 'rows' => array_map(fn($r) => eppInwRecord($r, $docs), $rows)]);
} catch (Throwable $e) {
    error_log("getInwardList: " . $e->getMessage());
    apiResponse(false, "Unable to load the inward list. Please try again.", null, 500);
}
