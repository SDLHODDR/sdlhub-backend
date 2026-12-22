<?php
/*
 * Voucher > Miscellaneous / Advance Voucher (old misc_voucher_sv.php delVouchDet / delVouchDetAdv, see
 * miscCommon.php): removes a line with its tax and custom-field rows, and sets the voucher's
 * amount / tax / net. A misc. voucher's advance adjustments are cleared too (as before: its net changed).
 * Request:  POST { kind, tranId, id }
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
    $lineId = trim((string)($data['id'] ?? ''));
    if (!preg_match('/^\d+$/', $lineId)) {
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    $b = [':p_id' => $lineId, ':p_tran' => $mv['TRAN_ID']];
    eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TAX_ON = :p_id AND TRAN_ID = :p_tran", $b);
    eppTaskExec("DELETE FROM BCS_MISC_VOUCH_UDF WHERE MVDET_ID = TO_NUMBER(:p_id) AND TRAN_ID = :p_tran", $b);
    if (eppTaskExec("DELETE FROM BCS_MISC_VOUCHER_DET WHERE ID = :p_id AND TRAN_ID = :p_tran", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
    }
    $adjCleared = 0;
    if ($kind === 'MV') {
        $ab = [':p_tran' => $mv['TRAN_ID']];
        $adjCleared = eppTaskExec("DELETE FROM BCS_MISC_VOUCHER_ADJ WHERE TRAN_ID = :p_tran", $ab);
    }
    eppMvChanged($kind, $mv, $empCode);
    eppTsCommit();

    apiResponse(true, "Line removed." . ($adjCleared ? " The advance adjustments were cleared: please enter them again." : ''),
        eppMvPage($kind, $ctx, 'edit', $mv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "deleteMiscLine", "Unable to remove the line.");
}
