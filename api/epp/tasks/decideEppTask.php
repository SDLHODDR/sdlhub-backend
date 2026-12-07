<?php
/*
 * Authorizes or rejects an EPP task (the old screens' Authorize / Reject buttons).
 * Request:  POST { id, decision: "C" (authorize) | "X" (reject), remarks }   (remarks required to reject)
 * Response: the task, reloaded (as getEppTask.php)
 *
 * Authorizing sets the record Active again (from pending); rejecting leaves it pending for
 * the maker to correct and save again (which reopens the task).
 */

require_once __DIR__ . "/../common/eppHead.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $id = trim((string)($data['id'] ?? ''));
    $decision = strtoupper(trim((string)($data['decision'] ?? '')));
    $remarks = trim(preg_replace('/\s+/u', ' ', (string)($data['remarks'] ?? '')));

    if (!in_array($decision, ['C', 'X'], true)) {
        apiResponse(false, "Invalid decision.", null, 400);
    }
    if ($decision === 'X' && $remarks === '') {
        apiResponse(false, "Please enter the reason for rejecting.", null, 400, ['remarks' => "Please enter the reason for rejecting."]);
    }
    if (mb_strlen($remarks) > 200) {
        apiResponse(false, "Remarks can be at most 200 characters.", null, 400, ['remarks' => "Remarks can be at most 200 characters."]);
    }

    // The employee task is only closed (as the old Close Task), once its Other Info is filled.
    $loaded = eppTaskLoad($id, $empCode);
    if ($loaded && $loaded['group'] === 'employee') {
        require_once __DIR__ . "/../employee/employeeCommon.php";
        if ($decision !== 'C') {
            apiResponse(false, "This task can only be closed.", null, 400);
        }
        $missing = eppEmpCloseMissing($loaded['tranCode']);
        if ($missing) {
            apiResponse(false, "Please save the employee's " . implode(', ', $missing) . " before closing the task.", null, 400);
        }
    }

    eppTaskDecide($id, $decision, $remarks, $empCode);
    oci_commit($sql___func___con);

    $task = eppTaskLoad($id, $empCode);
    unset($task['taskTypeId']);
    $done = ($loaded['group'] ?? '') === 'employee' ? "Task closed." : "Authorized successfully.";
    apiResponse(true, $decision === 'C' ? $done : "Rejected.", $task);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("decideEppTask: " . $e->getMessage());
    apiResponse(false, "Unable to save the decision. Please try again.", null, 500);
}
