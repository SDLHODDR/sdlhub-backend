<?php
/*
 * DMS Task: records progress on a stage, or removes a document of one's own log line
 * (old project_mst_sv.php?saveTranLog / delfile).
 * Request:  POST multipart { id, ASON_DATE, REMARKS, DOC_URL[] }   -> a log line with its documents;
 *                          the stage's actual start is set by the first one.
 *           POST { id, action: "deleteDoc", docId }
 * Response: { record: (eppDmsTaskRecord) }
 */

require_once __DIR__ . "/dmsCommon.php";

$in = $_POST ?: $data;
$id = trim((string)($in['id'] ?? ''));
$menuUser = eppDmsMenuUser($empCode);
$record = eppDmsTaskRecord($id, $empCode, $menuUser);
if (!$record) {
    apiResponse(false, "This DMS task was not found, or isn't yours.", null, 404);
}
if (!$record['canLog']) {
    apiResponse(false, "Progress can be recorded only by the stage's employee or the DMS owner, while the stage is in progress.", null, 409);
}
$by = mb_substr(mb_strtoupper(trim($empCode)), 0, 10);

if (($in['action'] ?? '') === 'deleteDoc') {
    $docId = trim((string)($in['docId'] ?? ''));
    $mine = [];
    foreach ($record['log'] as $l) {
        foreach ($l['docs'] as $d) {
            if ($l['canDelete']) {
                $mine[$d['id']] = true;
            }
        }
    }
    if (!isset($mine[$docId])) {
        apiResponse(false, "You can remove only the documents of your own entries.", null, 403);
    }
    try {
        $row = multiRec("SELECT DOC_URL FROM BCS_PROJ_TRAN_DOC WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $docId]);
        $b = [':p_id' => $docId];
        eppTaskExec("DELETE FROM BCS_PROJ_TRAN_DOC WHERE ID = TO_NUMBER(:p_id)", $b);
        if (!oci_commit($sql___func___con)) {
            throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
        }
        eppUploadDelete([eppDmsStr($row[0]['DOC_URL'] ?? '')]);
        apiResponse(true, "Document removed.", ['record' => eppDmsTaskRecord($id, $empCode, $menuUser)]);
    } catch (Throwable $e) {
        oci_rollback($sql___func___con);
        error_log("saveDmsTask delete: " . $e->getMessage());
        apiResponse(false, "Unable to remove the document.", null, 500);
    }
}

$errors = [];
$date = eppDmsDate($in['ASON_DATE'] ?? '');
$remarks = trim((string)($in['REMARKS'] ?? ''));
if ($date === '') {
    $errors['ASON_DATE'] = "Please select the date.";
}
if ($remarks === '') {
    $errors['REMARKS'] = "Please enter the remarks.";
} elseif (mb_strlen($remarks) > 500) {
    $errors['REMARKS'] = "Remarks can be at most 500 characters.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}
$files = eppUploadFiles('DOC_URL', EPP_UPLOAD_DOCS, 10);

$stored = [];
try {
    $keys = multiRec(
        "SELECT PROJ_ID, PROJ_TRAN_ID, PROJ_STG_ID FROM BCS_PROJ_TRAN_DET WHERE ID = TO_NUMBER(:p_id) FOR UPDATE",
        [':p_id' => $id]
    )[0];
    $base = [':p_tran' => (string)$keys['PROJ_TRAN_ID'], ':p_stg' => (string)$keys['PROJ_STG_ID'], ':p_proj' => (string)$keys['PROJ_ID']];
    $b = $base + [':p_date' => $date, ':p_rem' => $remarks, ':p_emp' => $by, ':p_by' => $by, ':p_new' => ''];
    eppTaskExec(
        "INSERT INTO BCS_PROJ_TRAN_LOG (PROJ_TRAN_ID, PROJ_STG_ID, PROJ_ID, ASON_DATE, REMARKS, LGEMP_CODE, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_tran), TO_NUMBER(:p_stg), TO_NUMBER(:p_proj), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_rem, :p_emp, SYSDATE, :p_by)
         RETURNING TO_CHAR(ID) INTO :p_new",
        $b,
        [':p_new']
    );
    $logId = (string)$b[':p_new'];
    foreach ($files as $f) {
        $path = eppUploadStore($f, 'dms', 'd' . $id . '_');
        $stored[] = $path;
        $d = $base + [
            ':p_log' => $logId, ':p_label' => mb_substr(pathinfo($f['name'], PATHINFO_FILENAME) ?: 'document', 0, 100),
            ':p_url' => $path, ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_PROJ_TRAN_DOC (PROJ_TRAN_ID, PROJ_STG_ID, PROJ_ID, PROJ_LOG_ID, DOC_LABEL, DOC_URL, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_tran), TO_NUMBER(:p_stg), TO_NUMBER(:p_proj), TO_NUMBER(:p_log), :p_label, :p_url, SYSDATE, :p_by)",
            $d
        );
    }
    // The first entry sets the stage's actual start (as before).
    $s = [':p_date' => $date, ':p_id' => $id];
    eppTaskExec("UPDATE BCS_PROJ_TRAN_DET SET ACT_START = TO_DATE(:p_date, 'YYYY-MM-DD') WHERE ID = TO_NUMBER(:p_id) AND ACT_START IS NULL", $s);
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, "Saved successfully.", ['record' => eppDmsTaskRecord($id, $empCode, $menuUser)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    eppUploadDelete($stored);
    error_log("saveDmsTask: " . $e->getMessage());
    apiResponse(false, "Unable to save the progress.", null, 500);
}
