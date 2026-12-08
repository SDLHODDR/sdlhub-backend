<?php
/*
 * Queues the salary calculation (old monthly_process_sv.php?type=sal): a database job running
 * ADMIN_PROC.CALC_PROJ_SALARY(processing date, emp from, emp to, month from, month to, group
 * from, group to, site, type, arrears month, user) about 20 seconds after this commits.
 * Request: POST { site, procDate (YYYY-MM-DD), type, monthFrom, monthTo, grpFrom, grpTo, empFrom, empTo, arrearMonth }
 * Response: { job }
 */

require_once __DIR__ . "/salCalcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSlcAccess($empCode);
    $pick = fn($k) => mb_strtoupper(trim((string)($data[$k] ?? '')));
    $site = $pick('site');
    $type = $pick('type');
    [$monthFrom, $monthTo, $arrear] = [$pick('monthFrom'), $pick('monthTo'), $pick('arrearMonth')];
    [$grpFrom, $grpTo, $empFrom, $empTo] = [$pick('grpFrom'), $pick('grpTo'), $pick('empFrom'), $pick('empTo')];
    $iso = trim((string)($data['procDate'] ?? ''));
    $date = DateTime::createFromFormat('!Y-m-d', $iso);

    $months = array_column(eppSlcMonths(), 'value');
    $errors = [];
    if (!in_array($site, array_column(eppVndUserSites($empCode), 'value'), true)) {
        $errors['site'] = "Please select the site code.";
    }
    if (!$date || $date->format('Y-m-d') !== $iso) {
        $errors['procDate'] = "Please enter the processing date.";
    }
    if (!isset(EPP_SLC_TYPES[$type])) {
        $errors['type'] = "Please select the type.";
    }
    if (!in_array($monthFrom, $months, true)) {
        $errors['monthFrom'] = "Please select Month From.";
    }
    if (!in_array($monthTo, $months, true)) {
        $errors['monthTo'] = "Please select Month To.";
    } elseif (!isset($errors['monthFrom']) && strcmp($monthFrom, $monthTo) > 0) {
        $errors['monthTo'] = "Month To can't be before Month From.";
    }
    if ($arrear !== '' && !in_array($arrear, array_column(eppSlcArrearMonths(), 'value'), true)) {
        $errors['arrearMonth'] = "Please select a month of the list.";
    }
    // Codes go into the job's text, so only plain codes are taken.
    foreach (['grpFrom' => $grpFrom, 'grpTo' => $grpTo, 'empFrom' => $empFrom, 'empTo' => $empTo] as $k => $v) {
        if ($v !== '' && !preg_match('/^[A-Z0-9_\-\/.]{1,20}$/', $v)) {
            $errors[$k] = "Please select from the list.";
        }
    }
    if (!isset($errors['grpTo']) && $grpFrom !== '' && $grpTo !== '' && strcmp($grpFrom, $grpTo) > 0) {
        $errors['grpTo'] = "Process Group To can't be before Process Group From.";
    }
    if (!isset($errors['empTo']) && $empFrom !== '' && $empTo !== '' && strcmp($empFrom, $empTo) > 0) {
        $errors['empTo'] = "Employee To can't be before Employee From.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $q = fn($v) => "'" . str_replace("'", "''", (string)$v) . "'";
    $args = "TO_DATE('" . $date->format('Y-m-d') . "', 'YYYY-MM-DD'), " . implode(', ', array_map($q, [
        $empFrom, $empTo, $monthFrom, $monthTo, $grpFrom, $grpTo, $site, $type, $arrear,
        mb_substr($empCode, 0, 10),
    ]));
    $b = [':p_what' => "BEGIN admin_proc.calc_proj_salary({$args}); COMMIT; END;", ':o_job' => ''];
    eppTaskExec("BEGIN DBMS_JOB.SUBMIT(:o_job, :p_what, SYSDATE + 20 / 86400, NULL); END;", $b, [':o_job']);
    oci_commit($sql___func___con);

    apiResponse(true, "Salary calculation queued. The results will be ready in a few minutes.", ['job' => trim((string)$b[':o_job'])]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("processSalCalc: " . $e->getMessage());
    apiResponse(false, "Unable to queue the salary calculation. Please try again.", null, 500);
}
