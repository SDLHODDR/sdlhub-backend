<?php
/*
 * Runs the attendance calculation (old monthly_process_sv.php?type=attd):
 * ADMIN_PROC.POP_ATTD_MON(month, site, emp from, emp to, group from, group to, consider
 * attendance Y/N, user, :res); res -1 is a failure and nothing is kept.
 * Request: POST { period, site, grpFrom, grpTo, empFrom, empTo, consider: "Y"|"N" }
 */

require_once __DIR__ . "/attdCalcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppAtcAccess($empCode);
    [$period, $site] = eppAtcScope($data, $empCode);
    $pick = fn($k) => mb_strtoupper(trim((string)($data[$k] ?? '')));
    [$grpFrom, $grpTo, $empFrom, $empTo] = [$pick('grpFrom'), $pick('grpTo'), $pick('empFrom'), $pick('empTo')];

    $errors = [];
    if ($grpFrom !== '' && $grpTo !== '' && strcmp($grpFrom, $grpTo) > 0) {
        $errors['grpTo'] = "Process Group To can't be before Process Group From.";
    }
    if ($empFrom !== '' && $empTo !== '' && strcmp($empFrom, $empTo) > 0) {
        $errors['empTo'] = "Employee To can't be before Employee From.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    @set_time_limit(0);
    $b = [
        ':p_prd' => $period, ':p_site' => $site, ':p_efr' => $empFrom, ':p_eto' => $empTo,
        ':p_gfr' => $grpFrom, ':p_gto' => $grpTo, ':p_sal' => ($data['consider'] ?? '') === 'Y' ? 'Y' : 'N',
        ':p_user' => mb_substr($empCode, 0, 10), ':o_res' => '',
    ];
    eppTaskExec(
        "BEGIN admin_proc.pop_attd_mon(:p_prd, :p_site, :p_efr, :p_eto, :p_gfr, :p_gto, :p_sal, :p_user, :o_res); END;",
        $b,
        [':o_res']
    );
    if (trim((string)$b[':o_res']) === '-1') {
        oci_rollback($sql___func___con);
        apiResponse(false, "The attendance calculation failed. Nothing was changed.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Attendance calculated for {$site}, " . substr($period, 4, 2) . "/" . substr($period, 0, 4) . ".");
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("processAttdCalc: " . $e->getMessage());
    apiResponse(false, "Unable to calculate the attendance. Please try again.", null, 500);
}
