<?php
/*
 * DMS Transaction: saves a run (old project_mst_sv.php?saveTran).
 * Request:  POST { id? (empty = new), projId (new only: one of the user's DMS), date (Y-m-d), remarks }
 * Response: the run reloaded (as getDmsTran.php's record)
 * A new run is New (N) on the chosen EPP site; a closed run can't be changed.
 */

require_once __DIR__ . "/dmsCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_DMS_TRAN_PROC, EPP_DMS_TRAN_SCREEN, null, true);

try {
    $ctx = eppDmsContext();
    $id = trim((string)($data['id'] ?? ''));
    $projId = trim((string)($data['projId'] ?? ''));
    $date = eppDmsDate($data['date'] ?? '');
    $remarks = trim(preg_replace('/\s+/u', ' ', (string)($data['remarks'] ?? '')));

    $record = null;
    if ($id !== '') {
        $record = eppDmsTranRecord($id, $empCode);
        if (!$record) {
            apiResponse(false, "This DMS transaction was not found.", null, 404);
        }
        if ($record['status'] === 'C') {
            apiResponse(false, "This DMS transaction is closed and can't be changed.", null, 409);
        }
    }
    $errors = [];
    if (!$record && ($projId === '' || !in_array($projId, array_column(eppDmsMine($empCode), 'value'), true))) {
        $errors['projId'] = "Please select the DMS.";
    }
    if ($date === '') $errors['date'] = "Please enter the date.";
    if ($remarks === '') $errors['remarks'] = "Please enter the remarks.";
    elseif (mb_strlen($remarks) > 500) $errors['remarks'] = "Remarks can be at most 500 characters.";
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $b = [':p_date' => $date, ':p_rem' => $remarks, ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 15)];
    if ($record) {
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_PROJ_TRAN SET ASON_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), REMARKS = :p_rem, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        $msg = "Updated successfully.";
    } else {
        $b += [':p_proj' => $projId, ':p_site' => $ctx['site'], ':p_new' => ''];
        eppTaskExec(
            "INSERT INTO BCS_PROJ_TRAN (PROJ_ID, ASON_DATE, SITE_CODE, REMARKS, STATUS, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_proj), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_rem, 'N', SYSDATE, :p_by)
             RETURNING TO_CHAR(ID) INTO :p_new",
            $b,
            [':p_new']
        );
        $id = (string)$b[':p_new'];
        $msg = "Saved successfully.";
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppDmsTranRecord($id, $empCode));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveDmsTran: " . $e->getMessage());
    apiResponse(false, "Unable to save the DMS transaction. Please try again.", null, 500);
}
