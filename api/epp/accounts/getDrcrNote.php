<?php
/*
 * Accounts > Receipt > Dr/Cr Note List (see drcrNoteCommon.php).
 * Request:  GET                          the customers with credit notes
 *           GET ?cust=<code>             and that customer's notes
 *           GET ?cust=&id=<TRAN_ID>      and that note's view
 *           GET ?task=<user task>        a "so_cr_note" task's note (and its customer's notes)
 * Response: { context, customers, cust, custName, notes, note (with lines, taxes, totals), sizes, canEdit }
 */

require_once __DIR__ . "/drcrNoteCommon.php";

try {
    $ctx = eppVchContext();
    $taskId = trim((string)($_GET['task'] ?? ''));
    if ($taskId !== '') {
        $task = eppTaskLoad($taskId, $empCode);
        if (!$task || $task['group'] !== EPP_DCN_TASK) {
            apiResponse(false, "This credit note task wasn't found.", null, 404);
        }
        $note = eppDcnRow($task['tranCode']);
        if (!$note) {
            apiResponse(false, "This task's credit note wasn't found.", null, 404);
        }
        // The date can be changed while the task is open (as the old popup).
        apiResponse(true, "OK", eppDcnLoad($ctx, $note['cust'], $note) + ['canEdit' => $task['status'] === 'O' && !$note['confirmed']]);
    }

    $canEdit = eppItemAccess($empCode, EPP_DCN_PROC, EPP_DCN_SCREEN, EPP_DCN_TASK) === 'edit';
    $cust = trim((string)($_GET['cust'] ?? ''));
    $id = trim((string)($_GET['id'] ?? ''));
    $note = $id === '' ? null : eppDcnRow($id, $ctx['site']);
    if ($id !== '' && !$note) {
        apiResponse(false, "Credit note {$id} wasn't found at your site.", null, 404);
    }
    apiResponse(true, "OK", eppDcnLoad($ctx, $cust, $note) + ['canEdit' => $canEdit]);
} catch (Throwable $e) {
    eppAcFail($e, "getDrcrNote", "Unable to load the credit notes. Please try again.");
}
