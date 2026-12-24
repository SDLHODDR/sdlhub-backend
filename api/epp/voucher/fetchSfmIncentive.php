<?php
/*
 * Voucher > SFM Incentive Voucher (old sfm_exp_voucher_sv.php getDataIncentive, see sfmCommon.php):
 * gets the date's incentives of a division from SFM and saves them. Employees already done are left
 * as they are.
 * Request:  POST { date, div }
 * Response: the list (getSfmIncentive.php ?date=&div=).
 */

require_once __DIR__ . "/sfmCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSfiAccess($empCode, true);
    $ctx = eppVchContext();
    $errors = [];
    $date = eppObDate($errors, 'date', $data['date'] ?? '', 'date');
    $div = eppSfmDivision($errors, $data['div'] ?? '', $ctx);
    eppTsErrors($errors);
    eppSfmNeedLink();

    $got = eppSfmFetch(['getIncentiveEPP' => 'true', 'TRAN_DATE' => eppSfmOldDate($date), 'DIVSN_ID' => $div], 'AMT');
    $by = eppAcBy($empCode);
    // One Get Data at a time for a month (the month's period row is the lock).
    $l = [':p_prd' => substr(str_replace('-', '', $date), 0, 6)];
    eppTaskExec("SELECT CODE FROM BCS_PERIOD WHERE TRIM(CODE) = :p_prd FOR UPDATE", $l);
    $added = $changed = $kept = $unknown = 0;
    foreach ($got as $r) {
        $b = [':p_amt' => $r['amount'], ':p_sfm' => $r['sfmId'] === '' ? null : $r['sfmId'], ':p_by' => $by,
              ':p_date' => $date, ':p_div' => $div, ':p_emp' => $r['emp']];
        if (eppTaskExec(
            "UPDATE BCS_SFM_INCENTIVE SET AMOUNT = " . eppObN(':p_amt') . ", SFM_INCT_ID = :p_sfm, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') AND DIVSN_ID = :p_div AND EMP_CODE = :p_emp AND VOUCH_NO IS NULL",
            $b
        ) > 0) {
            $changed++;
            continue;
        }
        $has = multiRec(
            "SELECT COUNT(*) AS N FROM BCS_SFM_INCENTIVE WHERE TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') AND DIVSN_ID = :p_div AND EMP_CODE = :p_emp",
            [':p_date' => $date, ':p_div' => $div, ':p_emp' => $r['emp']]
        )[0]['N'] ?? 0;
        if ((int)$has > 0) {
            $kept++;
            continue;
        }
        $n = eppTaskExec(
            "INSERT INTO BCS_SFM_INCENTIVE (EMP_CODE, TRAN_DATE, DIVSN_ID, AMOUNT, SFM_INCT_ID, VOUCH_NO, CHG_ON, CHG_BY)
             SELECT E.EMP_CODE, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_div, " . eppObN(':p_amt') . ", :p_sfm, NULL, SYSDATE, :p_by
               FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = :p_emp",
            $b
        );
        $n > 0 ? $added++ : $unknown++;
    }
    eppTsCommit();

    $msg = count($got) ? "Got " . count($got) . " from SFM: {$added} added, {$changed} updated" : "SFM has no incentives for this date and division.";
    if ($kept) {
        $msg .= ", {$kept} already done (left as they are)";
    }
    if ($unknown) {
        $msg .= ", {$unknown} not employees in EPP (left out)";
    }
    apiResponse(true, count($got) ? "{$msg}." : $msg, eppSfiList($date, $div));
} catch (Throwable $e) {
    eppAcFail($e, "fetchSfmIncentive", "Unable to get the SFM incentives.");
}
