<?php
/*
 * DMS Setup: saves a stage of a DMS (old project_mst_sv.php?saveStages).
 * Request:  POST { projId, id? (empty = new), label, descr, depend? (another stage of the DMS), execDays }
 * Response: the DMS reloaded (as getDmsSetup.php's record)
 * A new stage gets the next stage number (STAG_NO is required; the old page sent none).
 */

require_once __DIR__ . "/dmsCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_DMS_SETUP_PROC, EPP_DMS_SETUP_SCREEN, null, true);

try {
    $projId = trim((string)($data['projId'] ?? ''));
    $id = trim((string)($data['id'] ?? ''));
    $dms = eppDmsRecord($projId);
    if (!$dms) {
        apiResponse(false, "This DMS was not found.", null, 404);
    }
    $stageIds = array_column($dms['stages'], 'id');
    if ($id !== '' && !in_array($id, $stageIds, true)) {
        apiResponse(false, "This stage was not found.", null, 404);
    }
    $label = trim(preg_replace('/\s+/u', ' ', (string)($data['label'] ?? '')));
    $descr = trim(preg_replace('/\s+/u', ' ', (string)($data['descr'] ?? '')));
    $depend = trim((string)($data['depend'] ?? ''));
    $rawDays = trim((string)($data['execDays'] ?? ''));
    $days = eppDmsInt($rawDays);

    $errors = [];
    if ($label === '') $errors['label'] = "Please enter the label.";
    elseif (mb_strlen($label) > 100) $errors['label'] = "Label can be at most 100 characters.";
    if ($descr === '') $errors['descr'] = "Please enter the description.";
    elseif (mb_strlen($descr) > 500) $errors['descr'] = "Description can be at most 500 characters.";
    if ($depend !== '' && (!in_array($depend, $stageIds, true) || $depend === $id)) $errors['depend'] = "Please select another stage of this DMS.";
    if ($rawDays === '') $errors['execDays'] = "Please enter the execution days.";
    elseif ($days === null) $errors['execDays'] = "Execution days must be a whole number.";
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $b = [
        ':p_label' => $label, ':p_descr' => $descr, ':p_dep' => $depend, ':p_days' => $days,
        ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 15),
    ];
    if ($id !== '') {
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_PROJ_STAGES SET STAG_LABEL = :p_label, STAG_DESC = :p_descr, STAG_DEPD_ID = TO_NUMBER(NULLIF(:p_dep, '')),
                    EXEC_DAYS = :p_days, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_id)",
            $b
        );
        $msg = "Updated successfully.";
    } else {
        $b[':p_proj'] = $projId;
        eppItemExec(
            "INSERT INTO BCS_PROJ_STAGES (PROJ_ID, STAG_LABEL, STAG_DESC, STAG_DEPD_ID, STAG_NO, EXEC_DAYS, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_proj), :p_label, :p_descr, TO_NUMBER(NULLIF(:p_dep, '')),
                     (SELECT TO_CHAR(COUNT(1) + 1) FROM BCS_PROJ_STAGES WHERE PROJ_ID = TO_NUMBER(:p_proj)),
                     :p_days, SYSDATE, :p_by)",
            $b
        );
        $msg = "Saved successfully.";
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppDmsRecord($projId));
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveDmsStage: " . $e->getMessage());
    apiResponse(false, "Unable to save the stage. Please try again.", null, 500);
}
