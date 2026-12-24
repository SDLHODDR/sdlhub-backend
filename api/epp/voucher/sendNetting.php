<?php
/*
 * Voucher > Netting of Journal Voucher (old journal_knowking_sv.php sendAuth, see
 * nettingCommon.php): sends a voucher with lines and Dr = Cr for authorization: raises
 * "jv_netting" (described by its remarks, as before), STATUS T. Authorized and posted in the old EPP.
 * Request:  POST { tranId }
 * Response: the page (getNetting.php ?id=).
 */

require_once __DIR__ . "/nettingCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNjAccess($empCode, true);
    $ctx = eppVchContext();
    $jv = eppNjLockForChange(eppItemText($data['tranId'] ?? ''), $ctx, $empCode, false);
    if (!eppNjLines($jv['TRAN_ID'])) {
        eppTsRollback();
        apiResponse(false, "Please add the voucher's details first.", null, 400);
    }
    // Worked out again first (vouchers made elsewhere can have them unset).
    eppNjRetotal($jv['TRAN_ID'], eppAcBy($empCode));
    $jv = eppNjRow($jv['TRAN_ID'], $ctx['site']);
    if (eppObSub($jv['DR'], $jv['CR']) !== '0.000' || $jv['DR'] === '0.000') {
        eppTsRollback();
        apiResponse(false, "The debit ({$jv['DR']}) and credit ({$jv['CR']}) must be equal and more than zero. Use the rounding for a small difference.", null, 400);
    }
    if (eppTaskRaise(EPP_NJ_TASK, $jv['TRAN_ID'], trim((string)$jv['REMARKS']) ?: "Netting voucher {$jv['TRAN_ID']}", $empCode) === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for netting vouchers isn't set up. Please contact IT.", null, 500);
    }
    $b = [':p_id' => $jv['TRAN_ID']];
    eppTaskExec("UPDATE BCS_JOURNAL SET STATUS = 'T' WHERE TRAN_ID = :p_id", $b);
    eppTsCommit();
    apiResponse(true, "Netting voucher {$jv['TRAN_ID']} sent for authorization.", eppNjPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendNetting", "Unable to send the voucher for authorization.");
}
