<?php
/*
 * DMS Transaction: the page's data.
 * Request:  GET ?id=<run>                      -> { list, projects, employees, record|null }
 *           GET ?kind=log&id=<run>&stage=<stage> -> the stage's log [{date, emp, remarks, docs}]
 */

require_once __DIR__ . "/dmsCommon.php";

eppItemAccess($empCode, EPP_DMS_TRAN_PROC, EPP_DMS_TRAN_SCREEN);
try {
    $id = trim((string)($_GET['id'] ?? ''));
    if (($_GET['kind'] ?? '') === 'log') {
        $stage = trim((string)($_GET['stage'] ?? ''));
        $record = eppDmsTranRecord($id, $empCode);
        if (!$record || !in_array($stage, array_column($record['stages'], 'stageId'), true)) {
            apiResponse(false, "This stage was not found.", null, 404);
        }
        apiResponse(true, "Stage log", eppDmsStageLog($id, $stage));
    }
    $record = null;
    if ($id !== '' && !($record = eppDmsTranRecord($id, $empCode))) {
        apiResponse(false, "This DMS transaction was not found.", null, 404);
    }
    apiResponse(true, EPP_DMS_TRAN_SCREEN, [
        'list'      => eppDmsTranList(),
        'projects'  => eppDmsMine($empCode, $record['projId'] ?? ''),
        'employees' => eppDmsEmployees(),
        'record'    => $record,
    ]);
} catch (Throwable $e) {
    error_log("getDmsTran: " . $e->getMessage());
    apiResponse(false, "Unable to load the DMS transaction.", null, 500);
}
