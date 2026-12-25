<?php
/*
 * Payment > Payment Dishonor / Cancel (old payment_dishonor_sv.php saveDataDet, see
 * pcCommon.php): the bills to reverse, copied from the payment's lines, and the total.
 * A party's bills are taken together; a bill already in another dishonor / cancel of the
 * payment can't be taken.
 * Request:  POST { tranId, ids: [payment line ID] }
 * Response: the page (getPayCancel.php ?id=).
 */

require_once __DIR__ . "/pcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPcAccess($empCode, true);
    $ctx = eppVchContext();
    $pc = eppPcMustEdit(eppPcRow(eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    $ids = array_values(array_unique(array_map(fn($v) => trim((string)$v), is_array($data['ids'] ?? null) ? $data['ids'] : [])));
    $lines = [];
    foreach (eppPcLines($pc['PAYMENT_NO'], $pc['TRAN_ID']) as $l) {
        $lines[$l['id']] = $l;
    }
    $errors = [];
    foreach ($ids as $lid) {
        if (!isset($lines[$lid])) {
            apiResponse(false, "The payment's bills have changed. Please reload the page.", null, 409);
        }
        if ($lines[$lid]['doneIn'] !== '') {
            $errors["line-{$lid}"] = "{$lines[$lid]['vouchNo']} is already in {$lines[$lid]['doneIn']}.";
        }
    }
    // A party's bills go together (as the old page ticked them).
    $picked = array_flip($ids);
    foreach ($lines as $lid => $l) {
        if (!isset($picked[$lid]) && $l['doneIn'] === '') {
            foreach ($ids as $p) {
                if ($lines[$p]['group'] === $l['group']) {
                    $errors["line-{$lid}"] = "Please take all of {$l['party']}'s bills together ({$l['vouchNo']} is left out).";
                    break;
                }
            }
        }
    }
    if ($errors) {
        eppTsErrors($errors);
    }

    $b = [':p_id' => $pc['TRAN_ID']];
    eppTaskExec("DELETE FROM BCS_MISC_PAYMENT_CANC_DET WHERE TRAN_ID = :p_id", $b);
    foreach ($ids as $lid) {
        $ib = [':p_id' => $pc['TRAN_ID'], ':p_pay' => $pc['PAYMENT_NO'], ':p_det' => $lid];
        $done = eppTaskExec(
            "INSERT INTO BCS_MISC_PAYMENT_CANC_DET (TRAN_ID, TRAN_SER, VOUCH_NO, VOUCH_DATE, NET_AMT, PAY_AMT, CURR_CODE, EXCH_RATE_VOUCH,
                                                    DIFF_AMT_EXCH, ACCT_CODE_AP, CCTR_CODE_AP, SUNDRY_TYPE, SUNDRY_CODE)
             SELECT :p_id, D.TRAN_SER, D.VOUCH_NO, D.VOUCH_DATE, D.NET_AMT, D.PAY_AMT, NVL(D.CURR_CODE, 'INR'), NVL(D.EXCH_RATE_VOUCH, 1),
                    0, D.ACCT_CODE_AP, D.CCTR_CODE_AP, D.SUNDRY_TYPE, D.SUNDRY_CODE
               FROM BCS_MISC_PAYMENT_DET D
              WHERE D.ID = TO_NUMBER(:p_det) AND D.TRAN_ID = :p_pay",
            $ib
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "The payment's bills have changed. Please reload the page.", null, 409);
        }
    }
    eppPcChanged($pc, $empCode, true);
    eppTsCommit();
    apiResponse(true, $ids ? "Bills saved." : "Bills cleared.", eppPcPage($ctx, 'edit', $pc['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "savePayCancelLines", "Unable to save the bills.");
}
