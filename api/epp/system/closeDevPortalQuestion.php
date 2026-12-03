<?php
/*
 * Development Portal: closes an open point.
 * Request:  POST { id, date: YYYY-MM-DD, remarks }
 * Response: the point, as getDevPortalQuestion.php gives it
 * Sets STATUS = 'C' and CL_DATE, and adds the remarks to the log, as before. The date
 * can't be before the point's date or in the future. Owner or administrator only.
 */

require_once __DIR__ . "/devPortalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $q = devQuestion($empCode, $data['id'] ?? 0);
    if (!devQuestionData($empCode, $q)['canClose']) {
        apiResponse(false, "This point is already closed.", null, 409);
    }

    $date = trim((string)($data['date'] ?? ''));
    $d = DateTime::createFromFormat('Y-m-d', $date);
    [$remarks, $remarksError] = devText(preg_replace('/\s+/u', ' ', (string)($data['remarks'] ?? '')), 'BCS_SUPPORT_Q_LOG', 'QDESCR', 'Description');

    $errors = [];
    if (!$d || $d->format('Y-m-d') !== $date) {
        $errors['date'] = "Please select the date.";
    } elseif ($date < $q['QDATE_ISO']) {
        $errors['date'] = "The date can't be before the point's date ({$q['QDT']}).";
    } elseif ($date > date('Y-m-d')) {
        $errors['date'] = "The date can't be in the future.";
    }
    if ($remarksError) {
        $errors['remarks'] = $remarksError;
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $binds = [':p_date' => $date, ':p_id' => (int)$q['ID']];
    $changed = eppMasterExec(
        "UPDATE BCS_SUPPORT_Q SET STATUS = 'C', CL_DATE = TO_DATE(:p_date, 'YYYY-MM-DD')
          WHERE ID = :p_id AND STATUS = 'N'",
        $binds
    );
    if ($changed !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This point is already closed.", null, 409);
    }
    devAddLog((int)$q['ID'], $remarks, $empCode);

    oci_commit($sql___func___con);

    apiResponse(true, "Point closed.", devQuestionData($empCode, devQuestion($empCode, $q['ID'])));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("closeDevPortalQuestion: " . $e->getMessage());
    apiResponse(false, "Unable to close the point. Please try again.", null, 500);
}
