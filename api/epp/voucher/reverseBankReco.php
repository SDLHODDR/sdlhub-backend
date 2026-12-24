<?php
/*
 * Voucher > Bank Reconciliation (old banktran_log_sv.php REVERSE, see bankRecoCommon.php): marks
 * an entry not reconciled again: its statement rows and their links are removed, STATUS N.
 * Request:  POST { bank, from, to, type, id (the entry's ID) }
 * Response: the page with the list again.
 */

require_once __DIR__ . "/bankRecoCommon.php";
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppBrAccess($empCode, true);
    $ctx = eppVchContext();
    $errors = [];
    $filter = eppBrFilter($errors, $data, $ctx);
    eppTsErrors($errors);
    $bank = $filter[0];
    $id = preg_replace('/\D/', '', (string)($data['id'] ?? ''));
    $b = [':p_id' => $id, ':p_bank' => $bank];
    $entry = $id === '' ? null : (multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TRAN_TYPE, STATUS FROM BCS_BANKTRAN_LOG
          WHERE ID = TO_NUMBER(:p_id) AND BANK_CODE = :p_bank FOR UPDATE",
        $b
    )[0] ?? null);
    if (!$entry) {
        apiResponse(false, "This entry isn't one of {$bank}'s any more. Please get the data again.", null, 404);
    }
    if ($entry['STATUS'] !== 'R') {
        eppTsRollback();
        apiResponse(false, "Entry {$entry['TRAN_ID']} isn't reconciled.", null, 409);
    }

    $links = multiRec(
        "SELECT TO_CHAR(R.TRAN_ID_STAT) AS SID FROM BCS_BANKRECO_LOG R
           JOIN BCS_BANK_STATEMENT S ON S.TRAN_ID = R.TRAN_ID_STAT AND S.BANK_CODE = :p_bank AND S.TRAN_TYPE = :p_tt
          WHERE R.TRAN_ID_LOG = :p_tran",
        [':p_bank' => $bank, ':p_tt' => $entry['TRAN_TYPE'], ':p_tran' => $entry['TRAN_ID']]
    ) ?: [];
    foreach ($links as $l) {
        $d = [':p_tran' => $entry['TRAN_ID'], ':p_sid' => $l['SID']];
        eppTaskExec("DELETE FROM BCS_BANKRECO_LOG WHERE TRAN_ID_LOG = :p_tran AND TRAN_ID_STAT = TO_NUMBER(:p_sid)", $d);
        $s = [':p_sid' => $l['SID'], ':p_bank' => $bank];
        eppTaskExec("DELETE FROM BCS_BANK_STATEMENT WHERE TRAN_ID = TO_NUMBER(:p_sid) AND BANK_CODE = :p_bank", $s);
    }
    $u = [':p_id' => $id];
    eppTaskExec("UPDATE BCS_BANKTRAN_LOG SET STATUS = 'N' WHERE ID = TO_NUMBER(:p_id)", $u);
    eppTsCommit();
    apiResponse(true, "Entry {$entry['TRAN_ID']} marked as not reconciled.", eppBrPage($ctx, 'edit', $filter));
} catch (Throwable $e) {
    eppAcFail($e, "reverseBankReco", "Unable to reverse the reconciliation.");
}
