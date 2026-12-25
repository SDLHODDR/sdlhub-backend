<?php
/*
 * Payment > Payment Dishonor / Cancel (old payment_dishonor_sv.php sendAuth, see pcCommon.php):
 * raises the "payment_dishonor" task (for anyone who may authorize it, as the old page) and sets
 * it awaiting authorization (CONFIRMED T). Authorized (and posted) in the old EPP.
 * Request:  POST { tranId }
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
    if ($pc['STATE'] === 'T') {
        apiResponse(false, "{$pc['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    $lines = (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_MISC_PAYMENT_CANC_DET WHERE TRAN_ID = :p_id", [':p_id' => $pc['TRAN_ID']])[0]['N'] ?? 0);
    if ($lines === 0) {
        apiResponse(false, "Please tick and save the bills to reverse first.", null, 400);
    }

    $twice = array_filter(eppPcLines($pc['PAYMENT_NO'], $pc['TRAN_ID']), fn($l) => $l['ticked'] && $l['doneIn'] !== '');
    if ($twice) {
        $l = reset($twice);
        apiResponse(false, "{$l['vouchNo']} is already reversed by {$l['doneIn']}. Please clear it from the bills (Save Details) before sending.", null, 409);
    }

    $b = [':p_id' => $pc['TRAN_ID']];
    if (eppTaskExec("UPDATE BCS_MISC_PAYMENT_CANC SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') = 'N'", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "{$pc['TRAN_ID']} was just sent or changed by someone else. Please reload the page.", null, 409);
    }
    $party = trim((string)$pc['PARTY']);
    $desc = $pc['TYPE'] === 'E' && $pc['CODE'] !== '' ? eppPayPartyName('E', $pc['CODE'], $party) : $party; // employees by name only
    if (eppTaskRaise(EPP_PC_TASK, $pc['TRAN_ID'], $desc, $empCode) === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for payment dishonors isn't set up. Please contact IT.", null, 500);
    }
    eppTsCommit();
    apiResponse(true, "{$pc['TRAN_ID']} sent for authorization.", eppPcPage($ctx, 'edit', $pc['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendPayCancel", "Unable to send it for authorization.");
}
