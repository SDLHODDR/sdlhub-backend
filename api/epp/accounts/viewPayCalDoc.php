<?php
/*
 * Statutory Calendar: opens a due item's document.
 * Request:  GET ?item=<BCS_PAY_CAL_TASK.ID>
 * For the users who see its entry, or who have either of its task types. The path comes from
 * the database, never from the request.
 */

require_once __DIR__ . "/payCalCommon.php";

try {
    eppPcalAccess($empCode);
    $itemId = trim((string)($_GET['item'] ?? ''));
    $row = ctype_digit($itemId) ? (multiRec("SELECT CAL_ID, DOC_URL FROM BCS_PAY_CAL_TASK WHERE ID = TO_NUMBER(:p_id)", [':p_id' => $itemId])[0] ?? null) : null;
    $path = trim((string)($row['DOC_URL'] ?? ''));
    if ($path === '') {
        apiResponse(false, "Document not found.", null, 404);
    }
    $taskHolder = false;
    foreach ([EPP_PCAL_TASK, EPP_PCAL_PAY_TASK] as $group) {
        $master = eppTaskMaster($group);
        $taskHolder = $taskHolder || ($master && eppTaskHasProfile((string)$master['ID'], $empCode));
    }
    if (!$taskHolder && !eppPcalEntry((string)$row['CAL_ID'], $empCode)) {
        apiResponse(false, "Document not found.", null, 404);
    }
    eppUploadSend($path, "statutory_calendar_{$itemId}");
} catch (Throwable $e) {
    error_log("viewPayCalDoc: " . $e->getMessage());
    apiResponse(false, "Unable to open the document.", null, 500);
}
