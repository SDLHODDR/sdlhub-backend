<?php
/*
 * Voucher > SFM Incentive Voucher (old sfm_exp_voucher_sv.php createAllowance, see sfmCommon.php):
 * gives each employee ticked the incentive as the month's payroll allowance (BCS_EMP_MONTH_AD,
 * AD_CODE ITDQ, the month's first to last day); their rows get VOUCH_NO ITDQ.
 * Request:  POST { date, div, ids: [row id, ...] }
 * Response: the list (getSfmIncentive.php ?date=&div=), with { made }.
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
    $ids = eppSfmIds($data['ids'] ?? []);

    $month = substr(str_replace('-', '', $date), 0, 6);
    $period = multiRec("SELECT 1 AS OK FROM BCS_PERIOD WHERE TRIM(CODE) = :p_m", [':p_m' => $month]);
    if (!$period) {
        apiResponse(false, "There is no payroll month {$month} for this date.", null, 400, ['date' => "There is no month {$month} for this date."]);
    }

    $b = [':p_date' => $date, ':p_div' => $div];
    $in = eppSfmInList($ids, $b);
    $locked = eppTaskExec(
        "UPDATE BCS_SFM_INCENTIVE SET VOUCH_NO = VOUCH_NO
          WHERE ID IN ({$in}) AND TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD') AND DIVSN_ID = :p_div AND VOUCH_NO IS NULL",
        $b
    );
    if ($locked !== count($ids)) {
        eppTsRollback();
        apiResponse(false, "Some of the employees ticked are already done, or aren't there any more. Please reload the list.", null, 409);
    }
    $q = [':p_ad' => EPP_SFI_AD_CODE];
    $rows = multiRec(
        "SELECT X.EMP_CODE, " . eppSfmEmpName('E') . " AS NM, NVL(X.AMOUNT, 0) AS AMT,
                (SELECT COUNT(*) FROM BCS_EMP_MONTH_AD A
                  WHERE A.EMP_CODE = X.EMP_CODE AND A.AD_CODE = :p_ad AND A.MONTH_CODE = TO_CHAR(X.TRAN_DATE, 'YYYYMM')) AS HAS
           FROM BCS_SFM_INCENTIVE X JOIN BCS_EMPLOYEE E ON E.EMP_CODE = X.EMP_CODE
          WHERE X.ID IN (" . eppSfmInList($ids, $q) . ")",
        $q
    ) ?: [];
    $bad = [];
    $seen = [];
    foreach ($rows as $r) {
        $nm = trim((string)$r['NM']);
        if ((int)$r['HAS'] > 0 || isset($seen[$r['EMP_CODE']])) {
            $bad[] = "{$nm} (already has this month's incentive allowance)";
        } elseif ((float)$r['AMT'] == 0) {
            $bad[] = "{$nm} (amount 0)";
        }
        $seen[$r['EMP_CODE']] = true;
    }
    if (count($rows) !== count($ids) || $bad) {
        eppTsRollback();
        $msg = $bad ? "No allowance can be made for " . implode(', ', array_slice($bad, 0, 5)) . (count($bad) > 5 ? " and " . (count($bad) - 5) . " more" : '') . ". Please untick them."
                    : "Some of the employees ticked aren't employees in EPP. Please reload the list.";
        apiResponse(false, $msg, null, 400, ['rows' => $msg]);
    }

    $a = [':p_ad' => EPP_SFI_AD_CODE, ':p_by' => eppAcBy($empCode)];
    $ain = eppSfmInList($ids, $a);
    $n = eppTaskExec(
        "INSERT INTO BCS_EMP_MONTH_AD (EMP_CODE, AD_CODE, AMOUNT, MONTH_CODE, EFF_DATE, EXP_DATE, TYPE, CHG_ON, CHG_BY, STATUS, CONFIRMED)
         SELECT X.EMP_CODE, :p_ad, X.AMOUNT, TO_CHAR(X.TRAN_DATE, 'YYYYMM'), P.FR_DATE, P.TO_DATE, 'F', SYSDATE, :p_by, 'Y', 'Y'
           FROM BCS_SFM_INCENTIVE X
           JOIN (SELECT TRIM(CODE) AS CODE, MIN(FR_DATE) AS FR_DATE, MAX(TO_DATE) AS TO_DATE FROM BCS_PERIOD GROUP BY TRIM(CODE)) P
             ON P.CODE = TO_CHAR(X.TRAN_DATE, 'YYYYMM')
          WHERE X.ID IN ({$ain})",
        $a
    );
    if ($n !== count($ids)) {
        eppTsRollback();
        apiResponse(false, "Unable to make the allowances. Please reload the list and try again.", null, 409);
    }
    $u = [':p_ad' => EPP_SFI_AD_CODE];
    $uin = eppSfmInList($ids, $u);
    eppTaskExec("UPDATE BCS_SFM_INCENTIVE SET VOUCH_NO = :p_ad WHERE ID IN ({$uin}) AND VOUCH_NO IS NULL", $u);
    eppTsCommit();

    apiResponse(true, "{$n} incentive allowance" . ($n === 1 ? '' : 's') . " made for {$month}.", eppSfiList($date, $div) + ['made' => $n]);
} catch (Throwable $e) {
    eppAcFail($e, "createSfmAllowance", "Unable to make the allowances.");
}
