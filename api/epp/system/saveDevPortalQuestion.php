<?php
/*
 * Development Portal: raises a new point.
 * Request:  POST multipart { type, title, description, documents[] }
 * Response: the point, as getDevPortalQuestion.php gives it
 * The description is the point's first log entry and the documents belong to it, as before.
 * Points can't be edited afterwards; more comments go in the log.
 */

require_once __DIR__ . "/devPortalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = [];
try {
    $type = strtoupper(trim((string)($_POST['type'] ?? '')));
    [$title, $titleError] = devText(preg_replace('/\s+/u', ' ', (string)($_POST['title'] ?? '')), 'BCS_SUPPORT_Q', 'QLABEL', 'Title');
    [$descr, $descrError] = devText($_POST['description'] ?? '', 'BCS_SUPPORT_Q_LOG', 'QDESCR', 'Description');

    $errors = array_filter([
        'type'        => isset(DEV_TYPES[$type]) ? '' : "Please select the type.",
        'title'       => $titleError,
        'description' => $descrError,
    ]);
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    $docs = devUploadedDocuments();

    $binds = [':p_type' => $type, ':p_title' => $title, ':p_emp_code' => $empCode, ':p_new_id' => null];
    eppMasterExec(
        "INSERT INTO BCS_SUPPORT_Q (QDATE, QLABEL, QTYPE, STATUS, CHG_ON, CHG_BY)
         VALUES (SYSDATE, :p_title, :p_type, 'N', SYSDATE, :p_emp_code)
         RETURNING ID INTO :p_new_id",
        $binds,
        [':p_new_id']
    );
    $qid = (int)$binds[':p_new_id'];
    $logId = devAddLog($qid, $descr, $empCode);
    devStoreDocuments($docs, $qid, $logId, $empCode, $stored);

    oci_commit($sql___func___con);

    apiResponse(true, "Point {$qid} saved.", devQuestionData($empCode, devQuestion($empCode, $qid)));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    devDeleteStored($stored);
    error_log("saveDevPortalQuestion: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
