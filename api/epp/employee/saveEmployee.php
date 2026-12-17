<?php
/*
 * Saves an employee's Other Info (old employee_sv.php, Update). No approval, as before.
 *
 * Request: POST { code, taskId, row: Other Info fields }
 *   taskId: the employee task this was opened from; lets a user who holds the employee task
 *           (without the Employee screen) fill in that task's employee.
 * Response: the employee, reloaded.
 *
 * Only the Other Info columns are written (the old update's other columns weren't changed either).
 */

require_once __DIR__ . "/employeeCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $taskId = trim((string)($data['taskId'] ?? ''));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    if ($code === '') {
        apiResponse(false, "Please select an employee.", null, 400);
    }
    if (eppEmpAccess($empCode) !== 'edit') {
        $task = $taskId !== '' ? eppTaskLoad($taskId, $empCode) : null;
        if (!$task || $task['group'] !== EPP_EMP_TASK || $task['tranCode'] !== $code || !$task['canDecide']) {
            apiResponse(false, "You can't change employees.", null, 403);
        }
    }
    $current = eppEmpGet($code);
    if (!$current) {
        apiResponse(false, "This employee no longer exists. Please reload.", null, 404);
    }
    $sizes = eppVndSizes(EPP_EMP_TABLES)['BCS_EMPLOYEE'] ?? [];
    $options = eppEmpOptions();
    $errors = [];

    $values = [];
    foreach (EPP_EMP_OTHER as $col => [$label, $type, $required, $listKey]) {
        $values[$col] = eppVndValue($errors, $col, $label, $row[$col] ?? null, $sizes[$col] ?? null, $type, $required);
        if ($type === 'text' && is_array($sizes[$col] ?? null) && $values[$col] !== null && !ctype_digit($values[$col])) {
            $errors[$col] = "{$label} must be a number."; // a NUMBER column
        }
        if ($listKey) {
            eppVndInList($errors, $col, $label, $values[$col], $options[$listKey], ($current['basic'][$col] ?? '') ?: null);
        }
    }
    eppVndStopOnErrors($errors);

    $binds = [];
    $sets = eppVndSetList($values, [], $binds);
    $binds += [':p_chg_by' => mb_substr($empCode, 0, 10), ':p_code' => $code];
    eppTaskExec(
        "UPDATE BCS_EMPLOYEE SET " . eppVndAssign($sets) . ", CHG_ON = SYSDATE, CHG_BY = :p_chg_by WHERE EMP_CODE = :p_code",
        $binds
    );
    oci_commit($sql___func___con);

    apiResponse(true, "Updated.", eppEmpGet($code));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveEmployee: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
