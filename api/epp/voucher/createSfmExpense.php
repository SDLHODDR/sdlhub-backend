<?php
/*
 * Voucher > SFM Expense Voucher (old sfm_exp_voucher_sv.php createVoucher, see sfmCommon.php): makes
 * an authorized, posted Miscellaneous Voucher for each employee ticked, then sends the numbers to SFM.
 * Request:  POST { prd, div, date, ids: [row id, ...] }
 * Response: the list (getSfmExpense.php ?prd=&div=), with { made, sfmSent }.
 */

require_once __DIR__ . "/sfmCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

@set_time_limit(600);
try {
    eppSfeAccess($empCode, true);
    $ctx = eppVchContext();
    $errors = [];
    $prd = eppSfePeriod($errors, $data['prd'] ?? '', $ctx);
    $div = eppSfmDivision($errors, $data['div'] ?? '', $ctx);
    $date = eppVchYearDate($errors, 'date', $data['date'] ?? '', 'voucher date', $ctx);
    eppTsErrors($errors);
    $ids = eppSfmIds($data['ids'] ?? []);
    eppSfmNeedLink();
    $prdCode = eppSfmPeriodOf($date);
    if ($prdCode === '') {
        apiResponse(false, "There is no accounting period for this date.", null, 400, ['date' => "There is no accounting period for this date."]);
    }

    // Lock the rows ticked that have no voucher yet.
    $b = [':p_prd' => $prd, ':p_div' => $div];
    $in = eppSfmInList($ids, $b);
    $locked = eppTaskExec(
        "UPDATE BCS_SFM_EXPENSE SET VOUCH_NO = VOUCH_NO WHERE ID IN ({$in}) AND PRD_CODE = :p_prd AND DIVSN_ID = :p_div AND VOUCH_NO IS NULL",
        $b
    );
    if ($locked !== count($ids)) {
        eppTsRollback();
        apiResponse(false, "Some of the employees ticked already have a voucher, or aren't there any more. Please reload the list.", null, 409);
    }
    $q = [':p_prd' => $prd, ':p_div' => $div];
    $rows = multiRec(
        "SELECT TO_CHAR(X.ID) AS ID, X.EMP_CODE, " . eppSfmEmpName('E') . " AS NM, TRIM(E.ACCT_CODE_EXP) AS DR,
                TRIM(E.ACCT_CODE_EXP_CR) AS CR, NVL(X.EXP_AMT, 0) AS AMT
           FROM BCS_SFM_EXPENSE X JOIN BCS_EMPLOYEE E ON E.EMP_CODE = X.EMP_CODE
          WHERE X.ID IN (" . eppSfmInList($ids, $q) . ") AND X.PRD_CODE = :p_prd AND X.DIVSN_ID = :p_div AND X.VOUCH_NO IS NULL
          ORDER BY X.EMP_CODE",
        $q
    ) ?: [];
    $bad = [];
    foreach ($rows as $r) {
        if ((string)$r['DR'] === '' || (string)$r['CR'] === '') {
            $bad[] = trim((string)$r['NM']) . " (no expense account)";
        } elseif (!((float)$r['AMT'] > 0)) {
            $bad[] = trim((string)$r['NM']) . " (amount not above 0)";
        }
    }
    if (count($rows) !== count($ids) || $bad) {
        eppTsRollback();
        $msg = $bad ? "No voucher can be made for " . implode(', ', array_slice($bad, 0, 5)) . (count($bad) > 5 ? " and " . (count($bad) - 5) . " more" : '') . ". Please untick them."
                    : "Some of the employees ticked aren't employees in EPP. Please reload the list.";
        apiResponse(false, $msg, null, 400, ['rows' => $msg]);
    }

    $by = eppAcBy($empCode);
    $divName = eppSfmDivisionName($div, $ctx);
    try {
        foreach ($rows as $r) {
            eppSfeMakeVoucher($r, $date, $prd, $prdCode, $divName, $ctx, $by);
        }
    } catch (DomainException $e) {
        eppTsRollback();
        apiResponse(false, $e->getMessage() . " No vouchers were made.", null, 500);
    }
    eppTsCommit();

    // Saved; now tell SFM (the old page did this too, without checking it went).
    $sent = eppSfeTellSfm($prd, $div, $ids);
    $n = count($rows);
    $msg = "{$n} authorized voucher" . ($n === 1 ? '' : 's') . " made.";
    if (!$sent) {
        $msg .= " The SFM system couldn't be told the voucher numbers; please use \"Send to SFM again\".";
    }
    apiResponse(true, $msg, eppSfeList($prd, $div) + ['made' => $n, 'sfmSent' => $sent]);
} catch (Throwable $e) {
    eppAcFail($e, "createSfmExpense", "Unable to make the vouchers.");
}
