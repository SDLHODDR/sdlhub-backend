<?php
/*
 * DMS Transaction: saves the stage plan of a new run (old project_mst_sv.php?saveTranDet).
 * Request:  POST { id, rows: [{stageId, start (Y-m-d), emp}] }   (every stage of the DMS)
 * Response: the run reloaded
 * The plan is written again (as before): end = start + execution days - 1; a stage's
 * dependency points to the plan row of the stage it depends on.
 */

require_once __DIR__ . "/dmsCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_DMS_TRAN_PROC, EPP_DMS_TRAN_SCREEN, null, true);

try {
    $id = trim((string)($data['id'] ?? ''));
    $record = eppDmsTranRecord($id, $empCode);
    if (!$record) {
        apiResponse(false, "This DMS transaction was not found.", null, 404);
    }
    if (!$record['canSaveStages']) {
        apiResponse(false, "The stages can be planned only while the transaction is new.", null, 409);
    }
    $given = [];
    foreach ((array)($data['rows'] ?? []) as $r) {
        $given[(string)($r['stageId'] ?? '')] = $r;
    }
    $employees = array_flip(array_column(eppDmsEmployees(), 'value'));
    $errors = [];
    $plan = [];
    foreach ($record['stages'] as $s) {
        $r = $given[$s['stageId']] ?? [];
        $start = eppDmsDate($r['start'] ?? '');
        $emp = trim((string)($r['emp'] ?? ''));
        if ($start === '') $errors["start_{$s['stageId']}"] = "Please enter the start date.";
        if ($emp === '' || !isset($employees[$emp])) $errors["emp_{$s['stageId']}"] = "Please select the employee.";
        $plan[] = ['stage' => $s['stageId'], 'start' => $start, 'emp' => $emp, 'days' => max(1, (int)$s['execDays'])];
    }
    if ($errors) {
        apiResponse(false, "Please fill the start date and employee of every stage.", null, 400, $errors);
    }

    $deps = [];
    foreach (multiRec(
        "SELECT ID, STAG_DEPD_ID, STAG_LABEL FROM BCS_PROJ_STAGES WHERE PROJ_ID = TO_NUMBER(:p_proj) ORDER BY ID",
        [':p_proj' => $record['projId']]
    ) ?: [] as $s) {
        $deps[(string)$s['ID']] = ['dep' => (string)($s['STAG_DEPD_ID'] ?? ''), 'label' => (string)$s['STAG_LABEL']];
    }

    $lock = [':p_id' => $id];
    eppItemExec("UPDATE BCS_PROJ_TRAN SET STATUS = STATUS WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'N'", $lock);
    eppItemExec("DELETE FROM BCS_PROJ_TRAN_DET WHERE PROJ_TRAN_ID = TO_NUMBER(:p_id)", $lock);

    $detOf = [];   // stage ID -> its new plan row ID
    foreach ($plan as $p) {
        $b = [
            ':p_proj' => $record['projId'], ':p_tran' => $id, ':p_stg' => $p['stage'],
            ':p_dep' => $detOf[$deps[$p['stage']]['dep'] ?? ''] ?? '', ':p_label' => $deps[$p['stage']]['label'] ?? '',
            ':p_start' => $p['start'], ':p_days' => $p['days'] - 1, ':p_emp' => $p['emp'],
            ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 15), ':p_new' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_PROJ_TRAN_DET (PROJ_ID, PROJ_TRAN_ID, PROJ_STG_ID, STAG_DEPD_ID, STAG_LABEL, EXPT_START, EXPT_END,
                                            EMP_CODE_ASS, STATUS, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_proj), TO_NUMBER(:p_tran), TO_NUMBER(:p_stg), TO_NUMBER(NULLIF(:p_dep, '')), :p_label,
                     TO_DATE(:p_start, 'YYYY-MM-DD'), TO_DATE(:p_start, 'YYYY-MM-DD') + :p_days, :p_emp, 'N', SYSDATE, :p_by)
             RETURNING TO_CHAR(ID) INTO :p_new",
            $b,
            [':p_new']
        );
        $detOf[$p['stage']] = (string)$b[':p_new'];
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Saved successfully.", eppDmsTranRecord($id, $empCode));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveDmsTranStages: " . $e->getMessage());
    apiResponse(false, "Unable to save the stages. Please try again.", null, 500);
}
