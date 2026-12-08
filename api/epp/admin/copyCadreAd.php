<?php
/*
 * Copy Pay Table (old cadre_allw_dedn_sv.php?copyData): the "to" pay table + cadre's rows are
 * replaced by a copy of the "from" one's (dates, amounts, confirmation and status as they are;
 * changed by / on: the user, now).
 * Request: POST { fromPayTable, fromCadre, toPayTable, toCadre }
 * Response: { from: rows, to: rows } (as getCadreAds' rows)
 */

require_once __DIR__ . "/cadreAdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppCadAccess($empCode, true);
    $up = fn($k) => mb_strtoupper(trim((string)($data[$k] ?? '')));
    [$fromTable, $fromCadre] = eppCadPair($up('fromPayTable'), $up('fromCadre'));
    [$toTable, $toCadre] = eppCadPair($up('toPayTable'), $up('toCadre'));
    if ($fromTable === $toTable && $fromCadre === $toCadre) {
        apiResponse(false, "Please select a different pay table or cadre to copy to.", null, 400);
    }
    if (!eppCadRows($fromTable, $fromCadre)) {
        apiResponse(false, "There is nothing to copy: {$fromTable} / {$fromCadre} has no AD codes.", null, 400);
    }

    $binds = [':p_ptab' => $toTable, ':p_cadre' => $toCadre];
    eppTaskExec("DELETE FROM " . EPP_CAD_TABLE . " WHERE TRIM(PAY_TABLE) = :p_ptab AND TRIM(CADRE_CODE) = :p_cadre", $binds);
    $cols = 'AD_CODE, EFF_DATE, EXP_DATE, TYPE, AMOUNT, MIN_BASIC, MAX_BASIC, MIN_AMT, MAX_AMT, PROP_YN, TASK_ID, CONFIRMED, CONF_DATE, CONF_BY, STATUS';
    $binds = [
        ':p_ptab' => $toTable, ':p_cadre' => $toCadre, ':p_chg_by' => mb_substr($empCode, 0, 10),
        ':p_from_ptab' => $fromTable, ':p_from_cadre' => $fromCadre,
    ];
    eppTaskExec(
        "INSERT INTO " . EPP_CAD_TABLE . " (PAY_TABLE, CADRE_CODE, CHG_ON, CHG_BY, {$cols})
         SELECT :p_ptab, :p_cadre, SYSDATE, :p_chg_by, {$cols} FROM " . EPP_CAD_TABLE . "
          WHERE TRIM(PAY_TABLE) = :p_from_ptab AND TRIM(CADRE_CODE) = :p_from_cadre",
        $binds
    );
    oci_commit($sql___func___con);

    apiResponse(true, "Copied.", ['from' => eppCadRows($fromTable, $fromCadre), 'to' => eppCadRows($toTable, $toCadre)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("copyCadreAd: " . $e->getMessage());
    apiResponse(false, "Unable to copy. Please try again.", null, 500);
}
