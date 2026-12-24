<?php
/*
 * Voucher > Netting Off JV - Ac (old journal_knowking_sv.php saveDetailsDataAc, see
 * nettingAcCommon.php): adds or changes a line (the voucher's party), and sets the voucher's Dr / Cr.
 * Request:  POST { tranId, id ("" = new line), acct, cctr, anal, drcr D|C, amount, remarks }
 * Response: the page (getNettingAc.php ?id=).
 */

require_once __DIR__ . "/nettingAcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppNaAccess($empCode, true);
    $ctx = eppVchContext();
    $jv = eppNaRow(eppItemText($data['tranId'] ?? ''), $ctx['site']);
    if (!$jv) {
        apiResponse(false, "This voucher isn't there any more. Please reload the page.", null, 404);
    }
    $lineId = trim((string)($data['id'] ?? ''));
    // The line's party is the voucher's (kept even when no longer active: it was checked on the head).
    $old = ['type' => (string)$jv['TF'], 'code' => (string)$jv['CF'], 'acct' => '', 'cctr' => '', 'anal' => ''];
    if ($lineId !== '') {
        $row = multiRec(
            "SELECT TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR, TRIM(ANAL_CODE) AS ANAL
               FROM BCS_JOURNAL_DET WHERE ID = :p_id AND TRAN_ID = :p_tran",
            [':p_id' => $lineId, ':p_tran' => $jv['TRAN_ID']]
        )[0] ?? null;
        if (!$row) {
            apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
        }
        $old = ['acct' => $row['ACCT'], 'cctr' => $row['CCTR'], 'anal' => (string)$row['ANAL']] + $old;
    }

    $errors = [];
    $l = eppVchLine($errors, ['type' => $old['type'], 'code' => $old['code']] + $data, $ctx, $old);
    eppTsErrors($errors);

    eppNaLockForChange($jv['TRAN_ID'], $ctx, $empCode);
    $b = [
        ':p_acct' => $l['acct'], ':p_cctr' => $l['cctr'], ':p_drcr' => $l['drcr'], ':p_amt' => $l['amount'],
        ':p_anal' => $l['anal'] === '' ? null : $l['anal'], ':p_rem' => $l['remarks'] === '' ? null : $l['remarks'],
        ':p_emp' => eppAcBy($empCode), ':p_type' => $l['type'], ':p_code' => $l['code'], ':p_tran' => $jv['TRAN_ID'],
    ];
    if ($lineId !== '') {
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

    apiResponse(true, $lineId !== '' ? "Line changed." : "Line added.", eppNaPage($ctx, 'edit', $jv['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveNettingAcLine", "Unable to save the line.");
}
