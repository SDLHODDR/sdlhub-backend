<?php
/*
 * Field Upload: Process (old attendance_sv.php?processFieldAttd).
 * Request:  POST { prd, divsn }
 * Response: { message }
 *
 * Submits the database job PROCESS_FIELD_ATTENDANCE(month, division, user) to run in about
 * 20 seconds, as before; the attendance is ready a few minutes later.
 */

require_once __DIR__ . "/fieldUploadCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'fieldupload');
[$prd, $divsn, $fr, $to] = eppFuFilters($data);

$have = multiRec(
    "SELECT 1 AS X FROM BCS_SFM_ATTD
      WHERE DIVSN_ID = TO_NUMBER(:p_div) AND ATTD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') AND ROWNUM = 1",
    [':p_div' => $divsn, ':p_fr' => $fr, ':p_to' => $to]
);
if (empty($have)) {
    apiResponse(false, "There is no field attendance for this month and division. Get Data first.", null, 400);
}

// The job text can't take binds: month and division are checked digits, the user is A-Z / 0-9 only.
$user = preg_replace('/[^A-Z0-9]/', '', mb_strtoupper($empCode));
$job = "begin process_field_attendance(''{$prd}'', {$divsn}, ''{$user}''); commit; end;";

try {
    $stmt = oci_parse(
        $sql___func___con,
        "DECLARE jobno NUMBER; BEGIN DBMS_JOB.SUBMIT(jobno, '{$job}', SYSDATE + (20 / 86400), NULL); END;"
    );
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        throw new RuntimeException(oci_error($stmt)['message'] ?? 'job submit failed');
    }
    oci_free_statement($stmt);
    oci_commit($sql___func___con);
    apiResponse(true, "Processing job submitted. The attendance will be ready in a few minutes.");
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("processFieldUpload: " . $e->getMessage());
    apiResponse(false, "Unable to submit the processing job. Nothing was changed.", null, 500);
}
