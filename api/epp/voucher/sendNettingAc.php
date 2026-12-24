<?php
/*
 * Voucher > Netting Off JV - Ac (old journal_knowking_sv.php sendAuthAc, see nettingAcCommon.php):
 * raises the voucher's "jv_netting_ac" task and sets it awaiting authorization (T). It is
 * authorized (and posted) in the old EPP.
 * Request:  POST { tranId }
 * Response: the page (getNettingAc.php ?id=).
 */

require_once __DIR__ . "/nettingAcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNaAccess($empCode, true);
    $ctx = eppVchContext();
    $jv = eppNaLockForChange(eppItemText($data['tranId'] ?? ''), $ctx, $empCode, false);
    $errors = [];
    eppVchYearDate($errors, 'date', $jv['TRAN_DATE'], 'voucher date', $ctx);
    eppTsErrors($errors);

    $sum = multiRec(
        "SELECT COUNT(*) AS N,
                TO_CHAR(NVL(SUM(CASE WHEN DRCR_FLAG = 'D' THEN AMOUNT END), 0), 'FM99999999999999999990.000', 'NLS_NUMERIC_CHARACTERS=''.,''') AS DR,
                TO_CHAR(NVL(SUM(CASE WHEN DRCR_FLAG = 'C' THEN AMOUNT END), 0), 'FM99999999999999999990.000', 'NLS_NUMERIC_CHARACTERS=''.,''') AS CR
           FROM BCS_JOURNAL_DET WHERE TRAN_ID = :p_id",
        [':p_id' => $jv['TRAN_ID']]
    )[0] ?? ['N' => 0, 'DR' => '0.000', 'CR' => '0.000'];
    if ((int)$sum['N'] === 0 || $sum['DR'] === '0.000') {
        eppTsRollback();
        apiResponse(false, "Please add the voucher's lines first.", null, 400);
    }
    if (eppObSub($sum['DR'], $sum['CR']) !== '0.000') {
        eppTsRollback();
        apiResponse(false, "Debit (" . substr($sum['DR'], 0, -1) . ") and credit (" . substr($sum['CR'], 0, -1) . ") must be equal.", null, 400);
    }

    eppJvTotals($jv['TRAN_ID'], eppAcBy($empCode));
    $desc = eppNjPartyName((string)$jv['TF'], (string)$jv['CF']);
    $taskId = eppTaskRaise(EPP_NA_TASK, $jv['TRAN_ID'], $desc . (trim((string)$jv['REMARKS']) !== '' ? ', ' . trim((string)$jv['REMARKS']) : ''), $empCode);
    if ($taskId === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for netting vouchers isn't set up. Please contact IT.", null, 500);
    }
    $b = [':p_id' => $jv['TRAN_ID']];
    eppTaskExec("UPDATE BCS_JOURNAL SET STATUS = 'T' WHERE TRAN_ID = :p_id", $b);
    eppTsCommit();

    apiResponse(true, "Netting voucher {$jv['TRAN_ID']} sent for authorization.", eppNaPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendNettingAc", "Unable to send the voucher for authorization.");
}
