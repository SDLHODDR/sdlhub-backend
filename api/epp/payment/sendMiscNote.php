<?php
/*
 * Payment > Misc Debit / Credit Note (old misc_drcr_sv.php sendAuth, see mnCommon.php): raises
 * "misc_dr_note_pay" / "misc_cr_note_pay" for the first approver of the series, site and amount
 * and sets the note awaiting authorization (CONFIRMED T). Authorized (and posted) in the old EPP.
 * Request:  POST { kind, tranId }
 * Response: the page (getMiscNote.php ?id=).
 */

require_once __DIR__ . "/mnCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $kind = eppMnKind($data['kind'] ?? '');
    eppMnAccess($kind, $empCode, true);
    $ctx = eppVchContext();
    $mn = eppMnMustEdit($kind, eppMnRow($kind, eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    $noun = ucfirst($kind['noun']);
    if ($mn['STATE'] === 'T') {
        apiResponse(false, "{$noun} {$mn['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    $lines = (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_MISC_DRCR_RCPDET WHERE TRAN_ID = :p_id", [':p_id' => $mn['TRAN_ID']])[0]['N'] ?? 0);
    if ($lines === 0) {
        apiResponse(false, "Please add the note's details first.", null, 400);
    }
    if ((float)$mn['AMT'] <= 0) {
        apiResponse(false, "The note's amount must be more than zero. Please check its details.", null, 400);
    }

    $b = [':p_id' => $mn['TRAN_ID']];
    if (eppTaskExec("UPDATE BCS_MISC_DRCR_RCP SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') = 'N' AND TRAN_TYPE = 'M'", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "{$noun} {$mn['TRAN_ID']} was just sent or changed by someone else. Please reload the page.", null, 409);
    }
    $approver = eppMnApprover($kind['ser'], $ctx['site'], $mn['AMT']);
    // As the old task text: "CODE - NAME - Rs.AMOUNT".
    $desc = trim((string)$mn['PARTY']) . ' - Rs.' . number_format((float)$mn['AMT'], 2, '.', '');
    $taskId = eppTaskRaise($kind['task'], $mn['TRAN_ID'], $desc, $empCode, $approver === '' ? null : $approver);
    if ($taskId === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for {$kind['noun']}s isn't set up. Please contact IT.", null, 500);
    }
    eppTsCommit();
    apiResponse(true, "{$noun} {$mn['TRAN_ID']} sent for authorization.", eppMnPage($kind, $ctx, 'edit', $mn['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendMiscNote", "Unable to send the note for authorization.");
}
