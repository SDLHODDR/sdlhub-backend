<?php
/*
 * Voucher > Bulk Voucher (old misc_voucher_bulk_sv.php confirmData, see bulkCommon.php): makes an
 * authorized, posted voucher for each employee with an amount, and sets the bulk voucher Authorized.
 * All or none: when one voucher can't be posted nothing is kept.
 * Request:  POST { id }
 * Response: the page (getBulkVoucher.php ?id=), with { made }.
 */

require_once __DIR__ . "/bulkCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

@set_time_limit(600);
try {
    eppBvAccess($empCode, true);
    $ctx = eppVchContext();
    $bv = eppBvLockNew(trim((string)($data['id'] ?? '')), $ctx);
    $errors = [];
    eppVchYearDate($errors, 'date', $bv['TRAN_DATE'], 'date', $ctx);
    foreach (['ACCT_CR' => 'acctCr', 'CCTR_CR' => 'cctrCr', 'ACCT_DR' => 'acctDr', 'CCTR_DR' => 'cctrDr'] as $col => $field) {
        if (trim((string)$bv[$col]) === '') {
            $errors[$field] = "Please save the accounts and cost centres first.";
        }
    }
    if (!isset(EPP_BV_TYPES[$bv['VTYPE']])) {
        $errors['type'] = "Please save the voucher type first.";
    }
    if ($errors) {
        eppTsRollback();
        eppTsErrors($errors);
    }
    $lines = multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.EMP_CODE, TRIM(REGEXP_REPLACE(E.EMP_FNAME || ' ' || E.EMP_MNAME || ' ' || E.EMP_LNAME, ' +', ' ')) AS NM
           FROM BCS_BULK_VOUCHER_DET D JOIN BCS_EMPLOYEE E ON E.EMP_CODE = D.EMP_CODE
          WHERE D.REF_ID = :p_ref AND D.VOUCH_NO IS NULL AND NVL(D.AMOUNT, 0) > 0
          ORDER BY D.EMP_CODE",
        [':p_ref' => $bv['ID']]
    ) ?: [];
    if (!$lines) {
        eppTsRollback();
        apiResponse(false, "Please enter and save the employees' amounts first.", null, 400);
    }

    $by = eppAcBy($empCode);
    try {
        foreach ($lines as $l) {
            eppBvMakeVoucher($bv, $l, $ctx, $by);
        }
    } catch (DomainException $e) {
        eppTsRollback();
        apiResponse(false, $e->getMessage() . " No vouchers were made.", null, 500);
    }
    $s = [':p_id' => $bv['ID'], ':p_by' => $by];
    eppTaskExec("UPDATE BCS_BULK_VOUCHER SET STATUS = 'A', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = :p_id", $s);
    eppTsCommit();

    $n = count($lines);
    apiResponse(true, "{$n} authorized voucher" . ($n === 1 ? '' : 's') . " made.", eppBvPage($ctx, 'edit', $bv['ID']) + ['made' => $n]);
} catch (Throwable $e) {
    eppAcFail($e, "confirmBulkVoucher", "Unable to make the vouchers.");
}
