<?php
/*
 * Voucher > Journal Voucher (old journal_sv.php saveDetailsData, see journalCommon.php): adds or
 * changes a line of a voucher, and sets the voucher's Dr / Cr.
 * Request:  POST { tranId, id ("" = new line), type, code, acct, cctr, anal, drcr D|C, amount, remarks }
 * Response: the page (getJournal.php ?id=).
 */

require_once __DIR__ . "/journalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppJvAccess($empCode, true);
    $ctx = eppVchContext();
    $tranId = eppItemText($data['tranId'] ?? '');
    $lineId = trim((string)($data['id'] ?? ''));

    $jv = eppJvRow($tranId, $ctx['site']);
    if (!$jv) {
        apiResponse(false, "This voucher isn't there any more. Please reload the page.", null, 404);
    }
    $old = null;
    if ($lineId !== '') {
        $old = multiRec(
            "SELECT TRIM(SUNDRY_TYPE) AS TYPE, TRIM(SUNDRY_CODE) AS CODE, TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR,
                    TRIM(ANAL_CODE) AS ANAL
               FROM BCS_JOURNAL_DET WHERE ID = :p_id AND TRAN_ID = :p_tran",
            [':p_id' => $lineId, ':p_tran' => $jv['TRAN_ID']]
        )[0] ?? null;
        if (!$old) {
            apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
        }
        $old = ['type' => $old['TYPE'], 'code' => $old['CODE'], 'acct' => $old['ACCT'], 'cctr' => $old['CCTR'], 'anal' => (string)$old['ANAL']];
    }

    $errors = [];
    $l = eppVchLine($errors, $data, $ctx, $old);
    eppTsErrors($errors);

    eppJvLockForChange($jv['TRAN_ID'], $ctx, $empCode);
    $b = [
        ':p_acct' => $l['acct'], ':p_cctr' => $l['cctr'], ':p_drcr' => $l['drcr'], ':p_amt' => $l['amount'],
        ':p_anal' => $l['anal'] === '' ? null : $l['anal'], ':p_rem' => $l['remarks'] === '' ? null : $l['remarks'],
        ':p_emp' => eppAcBy($empCode), ':p_type' => $l['type'], ':p_code' => $l['code'], ':p_tran' => $jv['TRAN_ID'],
    ];
    if ($old) {
        $b[':p_id'] = $lineId;
        eppTaskExec(
            "UPDATE BCS_JOURNAL_DET
                SET ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, DRCR_FLAG = :p_drcr, AMOUNT = " . eppObN(':p_amt') . ", ANAL_CODE = :p_anal,
                    REMARKS = :p_rem, EMP_CODE = :p_emp, SUNDRY_TYPE = :p_type, SUNDRY_CODE = :p_code
              WHERE ID = :p_id AND TRAN_ID = :p_tran",
            $b
        );
    } else {
        eppTaskExec(
            "INSERT INTO BCS_JOURNAL_DET (TRAN_ID, LINE_NO, ACCT_CODE, CCTR_CODE, DRCR_FLAG, AMOUNT, ANAL_CODE, REMARKS, EMP_CODE,
                                          SUNDRY_TYPE, SUNDRY_CODE)
             VALUES (:p_tran, 1, :p_acct, :p_cctr, :p_drcr, " . eppObN(':p_amt') . ", :p_anal, :p_rem, :p_emp, :p_type, :p_code)",
            $b
        );
    }
    eppJvTotals($jv['TRAN_ID'], eppAcBy($empCode));
    eppTsCommit();

    apiResponse(true, $old ? "Line changed." : "Line added.", eppJvPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveJournalLine", "Unable to save the line.");
}
