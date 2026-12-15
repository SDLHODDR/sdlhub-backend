<?php
/*
 * Income Tax Other Heads: adds a head (old itax_heads_sv.php?saveData).
 * Request:  POST { TYPE: "A" | "D", DESCR }   (ITAX_ID from the BI_ trigger)
 * Response: { rows }
 */

require_once __DIR__ . "/itaxCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_ITH_PROC, EPP_ITH_SCREEN, null, true);

$type = trim((string)($data['TYPE'] ?? ''));
$descr = preg_replace('/\s+/', ' ', trim((string)($data['DESCR'] ?? '')));
$errors = [];
if (!isset(EPP_ITH_TYPES[$type])) {
    $errors['TYPE'] = "Please select the type.";
}
if ($descr === '') {
    $errors['DESCR'] = "Please enter the description.";
} elseif (mb_strlen($descr) > 40) {
    $errors['DESCR'] = "Description can be at most 40 characters.";
} elseif (multiRec("SELECT 1 AS X FROM BCS_ITAX_HEADS WHERE UPPER(TRIM(ITAX_DESC)) = UPPER(:p_d) AND ROWNUM = 1", [':p_d' => $descr])) {
    $errors['DESCR'] = "This head already exists.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

try {
    $b = [':p_d' => $descr, ':p_t' => $type];
    eppItemExec("INSERT INTO BCS_ITAX_HEADS (ITAX_DESC, TYPE) VALUES (:p_d, :p_t)", $b);
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, "Saved successfully.", ['rows' => eppIthList()]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveItaxHead: " . $e->getMessage());
    apiResponse(false, "Unable to save the head.", null, 500);
}
