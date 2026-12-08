<?php
/*
 * Calculate / Recalculate (old pf_contribution_sv.php?action=calculateData / recalculateData).
 * Request: POST { emp, mode: "calculate" | "recalculate", upto (YYYYMM) }
 *   calculate    rebuilds the monthly rows from the confirmed payroll vouchers, then recalculates
 *                (replaces months keyed in by hand)
 *   recalculate  works the interest and yearly balances up to `upto`
 * Response: the ledger (as getPf).
 */

require_once __DIR__ . "/pfCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPfAccess($empCode);
    $employee = eppPfRequireEmployee($data['emp'] ?? '', $empCode);
    $mode = (string)($data['mode'] ?? '');
    $upto = trim((string)($data['upto'] ?? ''));
    if (!in_array($mode, ['calculate', 'recalculate'], true)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    if (!in_array($upto, array_column(eppPfUptoOptions($employee), 'value'), true)) {
        apiResponse(false, "Please select the period upto.", null, 400, ['upto' => "Please select the period upto."]);
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($mode === 'calculate') {
        eppPfRebuild($employee, $by);
    }
    eppPfRecalc($employee, $upto, $by);
    oci_commit($sql___func___con);

    apiResponse(true, ($mode === 'calculate' ? "Calculated" : "Recalculated") . " up to " . eppPfMonth($upto) . ".", eppPfGet($employee));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("calculatePf: " . $e->getMessage());
    apiResponse(false, "Unable to calculate. Please try again.", null, 500);
}
