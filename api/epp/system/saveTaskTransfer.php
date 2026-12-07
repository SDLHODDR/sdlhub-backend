<?php
/*
 * Task Transfer: moves the chosen tasks to other employees, all in one transaction.
 * Request:  POST { portal: E|M, from: empCode, transfers: { taskId: newEmpCode } }
 * Response: { moved, employees: [{value, label, count}] (the portal's list again),
 *             tasks: [...] (the "from" employee's remaining tasks) };
 *           field errors as errors: { taskId: message }.
 */

require_once __DIR__ . "/taskTransferCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $flag = (string)($data['portal'] ?? '');
    $p = eppTtPortal($flag);
    $from = trim((string)($data['from'] ?? ''));
    if ($from === '') {
        apiResponse(false, "Please select the employee.", null, 400, ['emp' => "Please select the employee."]);
    }
    $transfers = [];
    foreach ((is_array($data['transfers'] ?? null) ? $data['transfers'] : []) as $id => $to) {
        $to = trim((string)$to);
        if ($to !== '') {
            $transfers[(string)$id] = $to;
        }
    }
    if (!$transfers) {
        apiResponse(false, "Please select an employee to transfer at least one task to.", null, 400);
    }

    // Who can receive tasks, and which tasks are still pending with $from.
    $active = array_column(eppTtActiveEmployees(), 'label', 'value');
    $pending = array_column(eppTtTasks($flag, $from), null, 'id');
    $errors = [];
    foreach ($transfers as $id => $to) {
        if (!ctype_digit($id) || !isset($pending[$id])) {
            $errors[$id] = "This task is no longer pending with {$from}.";
        } elseif ($to === $from) {
            $errors[$id] = "Please select another employee.";
        } elseif (!isset($active[$to])) {
            $errors[$id] = "Please select an active employee.";
        }
    }
    if ($errors) {
        apiResponse(false, count($errors) > 1 ? "Please correct the marked tasks." : reset($errors), null, 400, $errors);
    }

    $by = eppItemBy($empCode, 'BCS_ITEM', 'CHG_USER');
    foreach ($transfers as $id => $to) {
        $b = [':p_to' => $to, ':p_id' => $id, ':p_from' => $from];
        $moved = eppItemExec(
            "UPDATE {$p['table']} SET EMP_CODE_FOR = :p_to
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'O' AND EMP_CODE_FOR = :p_from",
            $b
        );
        if ($moved !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "Task {$pending[$id]['tranCode']} was changed meanwhile. Nothing was transferred; please reload.", null, 409, [$id => "Changed meanwhile."]);
        }
        $lb = [':p_id' => $id, ':p_from' => $from, ':p_to' => $to, ':p_by' => $by, ':p_flag' => $flag];
        eppItemExec(
            "INSERT INTO BCS_USRTSK_TRFLOG (ID, TASK_ID, OLD_EMP_FOR, NEW_EMP_FOR, CHG_ON, CHG_BY, FLAG)
             VALUES (NULL, TO_NUMBER(:p_id), :p_from, :p_to, SYSDATE, :p_by, :p_flag)",
            $lb
        );
    }
    oci_commit($sql___func___con);

    $count = count($transfers);
    apiResponse(true, $count === 1 ? "1 task transferred." : "{$count} tasks transferred.", [
        'moved'     => $count,
        'employees' => eppTtEmployees($flag),
        'tasks'     => eppTtTasks($flag, $from),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveTaskTransfer: " . $e->getMessage());
    apiResponse(false, "Unable to transfer the tasks. Nothing was changed.", null, 500);
}
