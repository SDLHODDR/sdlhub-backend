<?php
/*
 * Voucher > SFM Expense Voucher (old sfm_exp_voucher_sv.php getData, see sfmCommon.php): gets the
 * month's expenses of a division from SFM and saves them. Employees with a voucher are left as they are.
 * Request:  POST { prd, div }
 * Response: the list (getSfmExpense.php ?prd=&div=).
 */

require_once __DIR__ . "/sfmCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSfeAccess($empCode, true);
    $ctx = eppVchContext();
    $errors = [];
    $prd = eppSfePeriod($errors, $data['prd'] ?? '', $ctx);
    $div = eppSfmDivision($errors, $data['div'] ?? '', $ctx);
    eppTsErrors($errors);
    eppSfmNeedLink();

    $got = eppSfmFetch(['getExpenseEPP' => 'true', 'PRD_CODE' => $prd, 'DIVSN_ID' => $div], 'EXP_AMT');
    $by = eppAcBy($empCode);
    // One Get Data at a time for a month (the month's period row is the lock).
    $l = [':p_prd' => $prd];
    eppTaskExec("SELECT CODE FROM BCS_PERIOD WHERE TRIM(CODE) = :p_prd FOR UPDATE", $l);
    $added = $changed = $kept = $unknown = 0;
    foreach ($got as $r) {
        $b = [':p_amt' => $r['amount'], ':p_sfm' => $r['sfmId'] === '' ? null : $r['sfmId'], ':p_by' => $by,
              ':p_prd' => $prd, ':p_div' => $div, ':p_emp' => $r['emp']];
        if (eppTaskExec(
            "UPDATE BCS_SFM_EXPENSE SET EXP_AMT = " . eppObN(':p_amt') . ", SFM_EXP_ID = :p_sfm, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE PRD_CODE = :p_prd AND DIVSN_ID = :p_div AND EMP_CODE = :p_emp AND VOUCH_NO IS NULL",
            $b
        ) > 0) {
            $changed++;
            continue;
        }
        $has = multiRec(
            "SELECT COUNT(*) AS N FROM BCS_SFM_EXPENSE WHERE PRD_CODE = :p_prd AND DIVSN_ID = :p_div AND EMP_CODE = :p_emp",
            [':p_prd' => $prd, ':p_div' => $div, ':p_emp' => $r['emp']]
        )[0]['N'] ?? 0;
        if ((int)$has > 0) {
            $kept++;
            continue;
        }
        $n = eppTaskExec(
            "INSERT INTO BCS_SFM_EXPENSE (EMP_CODE, PRD_CODE, DIVSN_ID, EXP_AMT, SFM_EXP_ID, VOUCH_NO, CHG_ON, CHG_BY)
             SELECT E.EMP_CODE, :p_prd, :p_div, " . eppObN(':p_amt') . ", :p_sfm, NULL, SYSDATE, :p_by
               FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = :p_emp",
            $b
        );
        $n > 0 ? $added++ : $unknown++;
    }
    eppTsCommit();

    $msg = count($got) ? "Got " . count($got) . " from SFM: {$added} added, {$changed} updated" : "SFM has no expenses for this month and division.";
    if ($kept) {
        $msg .= ", {$kept} already with a voucher (left as they are)";
    }
    if ($unknown) {
        $msg .= ", {$unknown} not employees in EPP (left out)";
    }
    apiResponse(true, count($got) ? "{$msg}." : $msg, eppSfeList($prd, $div));
} catch (Throwable $e) {
    eppAcFail($e, "fetchSfmExpense", "Unable to get the SFM expenses.");
}
