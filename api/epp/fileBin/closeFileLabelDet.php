<?php
/*
 * File Label: closes an open (authorized) associate file.
 * Request:  POST { id, closeDate, retDate?, remarks? }
 */

require_once __DIR__ . "/fileLabelCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppFlbAccess($empCode, true);
    $det = eppFlbOwnDet($empCode, trim((string)($data['id'] ?? '')));
    eppFlbRequireActive($det['FILE']);
    if ($det['STATUS'] !== 'O') {
        apiResponse(false, "Only an open associate file can be closed.", null, 409);
    }

    $close = eppFlbDate($data, 'closeDate', 'close date');
    $ret = eppFlbDate($data, 'retDate', 'retention date');
    $remarks = trim(preg_replace('/\s+/u', ' ', (string)($data['remarks'] ?? '')));

    $errors = [];
    if ($close === '') $errors['closeDate'] = "Please enter the close date.";
    elseif ($close < $det['FR']) $errors['closeDate'] = "The close date can't be before the open date (" . date('d-M-Y', strtotime($det['FR'])) . ").";
    elseif ($close > date('Y-m-d')) $errors['closeDate'] = "The close date can't be in the future.";
    if ($ret !== '' && $close !== '' && $ret < $close) $errors['retDate'] = "The retention date can't be before the close date.";
    if (mb_strlen($remarks) > EPP_FLB_MAX['remarks']) $errors['remarks'] = "Remarks can be at most " . EPP_FLB_MAX['remarks'] . " characters.";
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $done = eppFlbExec(
        "UPDATE BCS_FILE_DET
            SET TO_DATE = TO_DATE(:p_close, 'YYYY-MM-DD'), RET_DATE = TO_DATE(:p_ret, 'YYYY-MM-DD'), REMARKS = :p_rem,
                STATUS = 'C', CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O'",
        [
            ':p_close' => $close, ':p_ret' => $ret === '' ? null : $ret, ':p_rem' => $remarks === '' ? null : $remarks,
            ':p_by' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_id' => (string)$det['ID'],
        ]
    );
    if ($done !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This associate file was just changed. Please reload.", null, 409);
    }
    oci_commit($sql___func___con);
    apiResponse(true, "Associate file {$det['FILE']['FILE_NO']}/{$det['FILE_SEQ']} closed.");
} catch (Throwable $e) {
    if (isset($sql___func___con)) oci_rollback($sql___func___con);
    error_log("closeFileLabelDet: " . $e->getMessage());
    apiResponse(false, "Unable to close the associate file. Please try again.", null, 500);
}
