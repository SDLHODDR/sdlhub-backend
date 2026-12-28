<?php
/*
 * Accounts > Receipt > Dr/Cr Note List: Save Transaction Date of a credit note not yet authorized.
 * Request:  POST { action: "date", id, date (YYYY-MM-DD), task? (the open "so_cr_note" task it was opened from) }
 * Response: as getDrcrNote.php ?id=
 */

require_once __DIR__ . "/drcrNoteCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $ctx = eppVchContext();
    $id = trim((string)($data['id'] ?? ''));
    $taskId = trim((string)($data['task'] ?? ''));
    $task = $taskId === '' ? null : eppTaskLoad($taskId, $empCode);
    $fromTask = $task && $task['group'] === EPP_DCN_TASK && $task['status'] === 'O' && $task['tranCode'] === $id;
    if (!$fromTask) {
        eppItemAccess($empCode, EPP_DCN_PROC, EPP_DCN_SCREEN, null, true);
    }
    if (trim((string)($data['action'] ?? '')) !== 'date') {
        eppDcnFail("Invalid request.");
    }
    $lock = [':p_id' => $id, ':p_site' => $ctx['site'], ':p_ser' => EPP_DCN_SER];
    if ($id === '' || eppTaskExec("UPDATE BCS_DRCR_RCP SET CONFIRMED = CONFIRMED WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND TRAN_SER = :p_ser", $lock) !== 1) {
        eppDcnFail("Credit note {$id} wasn't found at your site.", [], 404);
    }
    $note = eppDcnRow($id, $ctx['site']);
    eppDcnSaveDate($note, $data['date'] ?? '', $ctx);
    eppTsCommit();
    $note = eppDcnRow($id, $ctx['site']);
    apiResponse(true, "Transaction date saved.", eppDcnLoad($ctx, $note['cust'], $note) + ['canEdit' => true]);
} catch (Throwable $e) {
    eppAcFail($e, "saveDrcrNote", "Unable to save the date. Please try again.");
}
