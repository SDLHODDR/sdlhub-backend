<?php
/*
 * NPD: an activity owner's progress entry (old npd_sv.php?saveActTran), from the NPD page or the owner's task.
 * Request:  POST multipart { id, activityId, remarks, percent (0-100), names (JSON: a description per file), files[] }
 * Response: { record }
 * The first entry sets the actual start date of the product, the stage and the activity.
 */

require_once __DIR__ . "/npdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = [];
try {
    $in = $_POST ?: $data;
    $menuUser = eppNpdMenuUser($empCode);
    $record = eppNpdRecord(trim((string)($in['id'] ?? '')), $empCode, $menuUser);
    if (!$record) {
        apiResponse(false, "This NPD doesn't exist or isn't yours to see.", null, 404);
    }
    $actId = trim((string)($in['activityId'] ?? ''));
    $stage = $act = null;
    foreach ($record['stages'] as $s) {
        foreach ($s['activities'] as $a) {
            if ($a['id'] === $actId) {
                [$stage, $act] = [$s, $a];
            }
        }
    }
    if (!$act) {
        apiResponse(false, "This activity wasn't found. Please reload the page.", null, 404);
    }
    if (!$act['canLog']) {
        apiResponse(false, $record['status'] === 'T'
            ? "Only the activity's owners can enter its progress."
            : "Progress can be entered once the NPD is published.", null, 403);
    }

    $errors = [];
    $remarks = trim((string)($in['remarks'] ?? ''));
    $percent = trim((string)($in['percent'] ?? ''));
    $max = eppNpdMax('BCS_NPD_ACTVT_TRAN', 'REMARKS', 300);
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remark.";
    } elseif (mb_strlen($remarks) > $max) {
        $errors['remarks'] = "At most {$max} characters.";
    }
    if (!preg_match('/^\d{1,3}$/', $percent) || (int)$percent > 100) {
        $errors['percent'] = "Please enter a whole number from 0 to 100.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    $files = eppUploadFiles('files', EPP_UPLOAD_DOCS, 5);
    $names = json_decode((string)($in['names'] ?? ''), true);
    $names = is_array($names) ? array_values($names) : [];

    $by = mb_substr(mb_strtoupper(trim($empCode)), 0, 10);
    $keys = [':p_npd' => $record['id'], ':p_stage' => $stage['id'], ':p_act' => $act['id'], ':p_by' => $by];
    $b = $keys + [':p_rem' => $remarks, ':p_perc' => (string)(int)$percent, ':p_new' => ''];
    eppTaskExec(
        "INSERT INTO BCS_NPD_ACTVT_TRAN (NPD_ID, STG_ID, ACTVT_ID, ASON_DATE, REMARKS, STATUS, PERC_CMPLT, CHG_ON, CHG_BY)
         VALUES (TO_NUMBER(:p_npd), TO_NUMBER(:p_stage), TO_NUMBER(:p_act), SYSDATE, :p_rem, 'N', :p_perc, SYSDATE, :p_by)
         RETURNING TO_CHAR(ID) INTO :p_new",
        $b,
        [':p_new']
    );
    $tranId = trim((string)$b[':p_new']);
    $nameMax = eppNpdMax('BCS_NPD_ACTVT_TRAN_DOC', 'DOC_DESC', 300);
    foreach ($files as $i => $f) {
        $path = eppUploadStore($f, 'npd', 'n' . $record['id'] . '_');
        $stored[] = $path;
        $name = is_scalar($names[$i] ?? null) ? trim((string)$names[$i]) : '';
        $d = $keys + [':p_tran' => $tranId, ':p_path' => $path, ':p_name' => mb_substr($name ?: $f['name'], 0, $nameMax)];
        eppTaskExec(
            "INSERT INTO BCS_NPD_ACTVT_TRAN_DOC (NPD_ID, STG_ID, ACTVT_ID, ACTVT_TRAN_ID, DOC_DESC, DOC_PATH, CHG_ON, CHG_BY)
             VALUES (TO_NUMBER(:p_npd), TO_NUMBER(:p_stage), TO_NUMBER(:p_act), TO_NUMBER(:p_tran), :p_name, :p_path, SYSDATE, :p_by)",
            $d
        );
    }
    foreach (['BCS_NPD_SETUP' => $record['id'], 'BCS_NPD_STAGES' => $stage['id'], 'BCS_NPD_ACTVT' => $act['id']] as $table => $key) {
        $u = [':p_id' => $key];
        eppTaskExec("UPDATE {$table} SET ACT_START_DATE = SYSDATE WHERE ID = TO_NUMBER(:p_id) AND ACT_START_DATE IS NULL", $u);
    }
    eppNpdCommit();
    $stored = [];
    apiResponse(true, "Progress saved.", ['record' => eppNpdRecord($record['id'], $empCode, $menuUser)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    eppUploadDelete($stored);
    error_log("saveNpdProgress: " . $e->getMessage());
    apiResponse(false, "Unable to save the progress. Please try again.", null, 500);
}
