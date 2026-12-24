<?php
/*
 * Voucher > Purchase Voucher (old po_voucher_sv.php sendAuth, see poVoucherCommon.php): sends a
 * voucher for authorization: raises its task for the approver of its net amount and sets it
 * awaiting authorization (CONFIRMED T). Authorized (and posted) in the old EPP.
 * Request:  POST { tranId }
 * Response: the page (getPoVoucher.php ?id=).
 */

require_once __DIR__ . "/poVoucherCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPvAccess($empCode, true);
    $ctx = eppVchContext();
    $pv = eppPvLockForChange(eppItemText($data['tranId'] ?? ''), $ctx, $empCode, false);
    eppPvRetotal($pv['TRAN_ID'], $empCode);
    $pv = eppPvRow($pv['TRAN_ID'], $ctx['site']);
    $lines = (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_PO_VOUCHER_DETAILS WHERE TRAN_ID = :p_id", [':p_id' => $pv['TRAN_ID']])[0]['N'] ?? 0);
    $fail = null;
    if ($lines === 0 || (float)$pv['BILL'] <= 0) {
        $fail = "Please pick the voucher's GRNs first.";
    } elseif ((float)$pv['NET'] < 0) {
        $fail = "The voucher's net amount ({$pv['NET']}) is below zero. Please change its adjustments.";
    } elseif (in_array($pv['DUE_ON'], ['G', 'Q'], true) && $pv['DUE_DATE'] === null) {
        $fail = $pv['DUE_ON'] === 'Q'
            ? "The voucher's GRNs have no QC release date yet, so it has no due date. Please choose another due date basis."
            : "The voucher has no due date. Please check its GRNs.";
    }
    if ($fail) {
        eppTsRollback();
        apiResponse(false, $fail, null, 400);
    }

    $b = [':p_id' => $pv['TRAN_ID']];
    eppTaskExec("UPDATE BCS_PO_VOUCHER SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id", $b);
    $approver = eppPvApprover($pv['TRAN_ID'], $pv['NET'], $ctx['fin'], $empCode);
    $desc = $pv['SUPP'] . ' - ' . trim((string)$pv['SUPP_NAME']);
    $taskId = eppTaskRaise(EPP_PV_TASK, $pv['TRAN_ID'], $desc, $empCode, $approver === '' ? null : $approver);
    if ($taskId === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for this voucher isn't set up. Please contact IT.", null, 500);
    }
    eppTsCommit();

    apiResponse(true, EPP_PV_NAME . " {$pv['TRAN_ID']} sent for authorization.", eppPvPage($ctx, 'edit', $pv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendPoVoucher", "Unable to send the voucher for authorization.");
}
