<?php
/*
 * Voucher > Miscellaneous / Advance Voucher (old misc_voucher_sv.php sendAuth / sendAuthAdv, see
 * miscCommon.php): sends a voucher for authorization: raises its task for the approver of its
 * net amount and sets it awaiting authorization (CONFIRMED T). Authorized (and posted) in the old EPP.
 * Request:  POST { kind, tranId }
 * Response: the page (getMisc.php ?id=).
 */

require_once __DIR__ . "/miscCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $kind = eppMvKind($data['kind'] ?? '');
    eppMvAccess($empCode, $kind, true);
    $ctx = eppVchContext();
    $mv = eppMvMustEdit(eppMvRow($kind, eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);
    if ($mv['CONFIRMED'] === 'T') {
        apiResponse(false, "Voucher {$mv['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    $lines = (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_MISC_VOUCHER_DET WHERE TRAN_ID = :p_id", [':p_id' => $mv['TRAN_ID']])[0]['N'] ?? 0);
    if ($lines === 0) {
        apiResponse(false, "Please add the voucher's lines first.", null, 400);
    }
    if ((float)$mv['NET'] == 0.0) {
        apiResponse(false, "The voucher's net amount is zero. Please check its lines.", null, 400);
    }
    if ($kind === 'MV') {
        $adj = multiRec(
            "SELECT " . eppObAmtSql('SUM(ADJ_AMT)') . " AS A FROM BCS_MISC_VOUCHER_ADJ WHERE TRAN_ID = :p_id",
            [':p_id' => $mv['TRAN_ID']]
        )[0]['A'] ?? '0.00';
        if (str_starts_with(eppObSub($mv['NET'], $adj), '-')) {
            apiResponse(false, "The advances adjusted ({$adj}) are more than the net amount ({$mv['NET']}). Please change the adjustment.", null, 400);
        }
    }

    $b = [':p_id' => $mv['TRAN_ID']];
    if (eppTaskExec("UPDATE BCS_MISC_VOUCHER SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(CONFIRMED, 'N') = 'N'", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "Voucher {$mv['TRAN_ID']} was just sent or changed by someone else. Please reload the page.", null, 409);
    }
    $approver = eppMvApprover($kind, $mv['TRAN_ID'], $mv['NET'], $ctx['fin'], $empCode);
    $desc = $mv['TYPE'] === 'O' ? 'Other' : preg_replace('/^' . preg_quote($mv['CODE'], '/') . ' - /', '', trim((string)$mv['PARTY']));
    $taskId = eppTaskRaise(EPP_MV_KINDS[$kind]['task'], $mv['TRAN_ID'], $desc, $empCode, $approver === '' ? null : $approver);
    if ($taskId === null) {
        eppTsRollback();
        apiResponse(false, "The authorization task for this voucher isn't set up. Please contact IT.", null, 500);
    }
    eppTsCommit();

    $name = EPP_MV_KINDS[$kind]['name'];
    apiResponse(true, "{$name} {$mv['TRAN_ID']} sent for authorization.", eppMvPage($kind, $ctx, 'edit', $mv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "sendMisc", "Unable to send the voucher for authorization.");
}
