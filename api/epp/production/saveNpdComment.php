<?php
/*
 * NPD Viewer: a stage viewer's comment on a progress entry (old npd_sv.php?addcomment).
 * Request:  POST { logId (BCS_NPD_ACTVT_TRAN.ID), text }
 * Response: { record }
 */

require_once __DIR__ . "/npdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItemAccess($empCode, EPP_NPD_VIEW_PROC, EPP_NPD_VIEW_SCREEN, null, true);
    $logId = is_scalar($data['logId'] ?? null) ? trim((string)$data['logId']) : '';
    $text = is_scalar($data['text'] ?? null) ? trim(str_replace("\r\n", "\n", (string)$data['text'])) : '';
    $log = ctype_digit($logId) ? (multiRec(
        "SELECT TO_CHAR(NPD_ID) AS NPD_ID, TO_CHAR(STG_ID) AS STG_ID, TO_CHAR(ACTVT_ID) AS ACTVT_ID
           FROM BCS_NPD_ACTVT_TRAN WHERE ID = TO_NUMBER(:p_id)",
        [':p_id' => $logId]
    )[0] ?? null) : null;
    $menuUser = eppNpdMenuUser($empCode);
    $record = $log ? eppNpdRecord((string)$log['NPD_ID'], $empCode, $menuUser) : null;
    if (!$record) {
        apiResponse(false, "This progress entry wasn't found. Please reload the page.", null, 404);
    }
    if (!$record['canComment']) {
        apiResponse(false, "Only a stage viewer can comment, while the NPD is in progress.", null, 403);
    }
    $max = eppNpdMax('BCS_NPD_ACTVT_TRAN_CMNT', 'CMNT_DESC', 1000);
    $error = $text === '' ? "Please enter the comment." : (mb_strlen($text) > $max ? "At most {$max} characters." : '');
    if ($error !== '') {
        apiResponse(false, $error, null, 400, ['text' => $error]);
    }

    $b = [
        ':p_npd' => $log['NPD_ID'], ':p_stage' => $log['STG_ID'], ':p_act' => $log['ACTVT_ID'], ':p_log' => $logId,
        ':p_by' => mb_strtoupper(trim($empCode)), ':p_text' => $text,
    ];
    eppTaskExec(
        "INSERT INTO BCS_NPD_ACTVT_TRAN_CMNT (NPD_ID, STG_ID, ACTVT_ID, ACTVT_TRAN_ID, CMNT_BY, CMNT_ON, CMNT_DESC)
         VALUES (TO_NUMBER(:p_npd), TO_NUMBER(:p_stage), TO_NUMBER(:p_act), TO_NUMBER(:p_log), :p_by, SYSDATE, :p_text)",
        $b
    );
    eppNpdCommit();
    apiResponse(true, "Comment added.", ['record' => eppNpdRecord($record['id'], $empCode, $menuUser)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveNpdComment: " . $e->getMessage());
    apiResponse(false, "Unable to save the comment. Please try again.", null, 500);
}
