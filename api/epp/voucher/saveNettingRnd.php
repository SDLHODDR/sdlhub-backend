<?php
/*
 * Voucher > Netting of Journal Voucher (old journal_knowking_sv.php saveRndAmt, see
 * nettingCommon.php): the rounding (positive: debit, negative: credit) and its account.
 * Request:  POST { tranId, rndAcct, rndAmt }
 * Response: the page (getNetting.php ?id=).
 */

require_once __DIR__ . "/nettingCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNjAccess($empCode, true);
    $ctx = eppVchContext();
    $jv = eppNjLockForChange(eppItemText($data['tranId'] ?? ''), $ctx, $empCode);
    $errors = [];
    $amt = eppNjAmt($errors, 'rndAmt', $data['rndAmt'] ?? '', 'rounding amount', true);
    $acct = eppItemText($data['rndAcct'] ?? '');
    if ($acct === '') {
        if (!isset($errors['rndAmt']) && $amt !== '0.000') {
            $errors['rndAcct'] = "Please select the rounding account.";
        }
    } elseif (!eppTsPickable($acct, eppTsAccounts([$acct]), [(string)$jv['RND_ACCT']])) {
        $errors['rndAcct'] = "Please select an active account.";
    } elseif (strlen($acct) > 6) {
        $errors['rndAcct'] = "This account's code is too long for the rounding (6 characters at most).";
    }
    if ($errors) {
        eppTsRollback();
        eppTsErrors($errors);
    }
    $b = [
        ':p_id' => $jv['TRAN_ID'], ':p_acct' => $acct === '' ? null : $acct,
        ':p_amt' => $amt, ':p_by' => eppAcBy($empCode),
    ];
    eppTaskExec(
        "UPDATE BCS_JOURNAL SET ACCT_CODE_RND = :p_acct,
                RND_AMT = TO_NUMBER(:p_amt, '999999999999999999D999', 'NLS_NUMERIC_CHARACTERS=''.,'''), CHG_DATE = SYSDATE, CHG_USER = :p_by
          WHERE TRAN_ID = :p_id",
        $b
    );
    eppNjRetotal($jv['TRAN_ID'], eppAcBy($empCode));
    eppTsCommit();
    apiResponse(true, "Rounding saved.", eppNjPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveNettingRnd", "Unable to save the rounding.");
}
