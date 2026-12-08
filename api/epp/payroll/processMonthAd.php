<?php
/*
 * Saves the checked rows of an uploaded file (old upload_adcode_sv_data.php?saveData): for each
 * employee, the period + AD code's amount is replaced (deleted, then inserted for the period's
 * month, type Fixed, confirmed by the user, as before). The rows are checked again; any that fail
 * stop the save.
 * Request: POST { period, adCode, rows: [{code, amount}] }
 * Response: { saved }
 */

require_once __DIR__ . "/monthAdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMadAccess($empCode);
    [$period, $adCode] = eppMadPick($data);
    $posted = is_array($data['rows'] ?? null) ? array_values($data['rows']) : [];
    if (!$posted) {
        apiResponse(false, "There are no rows to process.", null, 400);
    }
    if (count($posted) > EPP_MAD_MAX_ROWS) {
        apiResponse(false, "At most " . EPP_MAD_MAX_ROWS . " rows can be processed at once.", null, 400);
    }
    $rows = [];
    foreach ($posted as $i => $r) {
        $rows[] = ['line' => $i + 1, 'code' => (string)($r['code'] ?? ''), 'amount' => (string)($r['amount'] ?? '')];
    }
    $checked = eppMadCheck($rows, $period, $adCode);
    $bad = array_values(array_filter($checked, fn($r) => !$r['ok']));
    if ($bad) {
        apiResponse(false, "Row {$bad[0]['line']} ({$bad[0]['typed']}): {$bad[0]['message']} Please upload the file again.", null, 400);
    }

    $by = mb_substr($empCode, 0, 10);
    foreach ($checked as $r) {
        $db = [':p_emp' => $r['code'], ':p_prd' => $period, ':p_ad' => $adCode];
        eppTaskExec(
            "DELETE FROM " . EPP_MAD_TABLE . " WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(MONTH_CODE) = :p_prd AND TRIM(AD_CODE) = :p_ad",
            $db
        );
        $ib = $db + [':p_amt' => $r['amount'], ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO " . EPP_MAD_TABLE . " (EMP_CODE, MONTH_CODE, AD_CODE, EFF_DATE, EXP_DATE, TYPE, AMOUNT,
                    CHG_ON, CHG_BY, STATUS, CONFIRMED, CONF_DATE, CONF_BY)
             VALUES (:p_emp, :p_prd, :p_ad, TO_DATE(:p_prd, 'YYYYMM'), LAST_DAY(TO_DATE(:p_prd, 'YYYYMM')), 'F', TO_NUMBER(:p_amt),
                    SYSDATE, :p_by, 'Y', 'Y', SYSDATE, :p_by)",
            $ib
        );
    }
    oci_commit($sql___func___con);

    apiResponse(true, count($checked) . " employee(s) processed for {$adCode}, period {$period}.", ['saved' => count($checked)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("processMonthAd: " . $e->getMessage());
    apiResponse(false, "Unable to process the file. Please try again.", null, 500);
}
