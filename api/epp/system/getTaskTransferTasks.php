<?php
/*
 * Task Transfer: an employee's pending tasks of a portal in the EPP year.
 * Request:  GET ?portal=E|M&emp=
 * Response: { tasks: [{id, module, task, date, tranCode, descr, remarks, createdBy}] }
 */

require_once __DIR__ . "/taskTransferCommon.php";

try {
    $flag = (string)($_GET['portal'] ?? '');
    eppTtPortal($flag);
    $emp = trim((string)($_GET['emp'] ?? ''));
    if ($emp === '') {
        apiResponse(false, "Please select the employee.", null, 400, ['emp' => "Please select the employee."]);
    }
    apiResponse(true, "OK", ['tasks' => eppTtTasks($flag, $emp)]);
} catch (Throwable $e) {
    error_log("getTaskTransferTasks: " . $e->getMessage());
    apiResponse(false, "Unable to load the tasks. Please try again.", null, 500);
}
