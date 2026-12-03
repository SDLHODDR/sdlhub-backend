<?php
/*
 * Development Portal: adds a log entry / comment (with documents) to a point.
 * Request:  POST multipart { id, description, documents[] }
 * Response: the point, as getDevPortalQuestion.php gives it
 * Allowed for the point's owner and administrators.
 */

require_once __DIR__ . "/devPortalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$stored = [];
try {
    $q = devQuestion($empCode, $_POST['id'] ?? 0);
    if (!devQuestionData($empCode, $q)['canAddLog']) {
        apiResponse(false, "You can't add to this point.", null, 403);
    }

    [$descr, $descrError] = devText($_POST['description'] ?? '', 'BCS_SUPPORT_Q_LOG', 'QDESCR', 'Description');
    if ($descrError) {
        apiResponse(false, $descrError, null, 400, ['description' => $descrError]);
    }
    $docs = devUploadedDocuments();

    $qid = (int)$q['ID'];
    $logId = devAddLog($qid, $descr, $empCode);
    devStoreDocuments($docs, $qid, $logId, $empCode, $stored);

    oci_commit($sql___func___con);

    apiResponse(true, "Log added.", devQuestionData($empCode, devQuestion($empCode, $qid)));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    devDeleteStored($stored);
    error_log("addDevPortalLog: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
