<?php
/*
 * Payment > Misc Debit / Credit Note (old misc_drcr_sv.php saveDet, see mnCommon.php): adds a
 * note's line, or changes one, and sets the note's amount from its lines.
 * Request:  POST { kind, tranId, id ("" = new), acct, cctr, anal, amount }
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
    $lineId = trim((string)($data['id'] ?? ''));
    $old = null;
    if ($lineId !== '') {
        $old = multiRec(
            "SELECT TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR, TRIM(ANAL_CODE) AS ANAL
               FROM BCS_MISC_DRCR_RCPDET WHERE ID = TO_NUMBER(:p_id) AND TRAN_ID = :p_tran",
            [':p_id' => preg_match('/^\d+$/', $lineId) ? $lineId : '0', ':p_tran' => $mn['TRAN_ID']]
        )[0] ?? null;
        if (!$old) {
            apiResponse(false, "This line isn't there any more. Please reload the page.", null, 404);
        }
    }

    $errors = [];
    $acctIn = eppItemText($data['acct'] ?? '');
    if ($acctIn !== '' && !eppTsPickable($acctIn, eppMnLineAccounts([$acctIn]), $old ? [(string)$old['ACCT']] : [])) {
        $errors['acct'] = "Please select an active account of the sundry type Others.";
    }
    [$acct, $cctr] = eppObAcctCctr($errors, $data, 'mapped', true, $old ? [(string)$old['ACCT'], (string)$old['CCTR']] : ['', '']);
    $anal = eppItemText($data['anal'] ?? '');
    if ($anal !== '' && !isset($errors['acct'])) {
        $keep = $old && $old['ACCT'] === $acct ? [(string)$old['ANAL']] : [];
        if (!eppTsPickable($anal, eppVchAnalyses($acct, [$anal]), $keep)) {
            $errors['anal'] = "Please select an analysis of this account.";
        }
    }
    $amount = eppObAmt($errors, 'amount', $data['amount'] ?? '', 'amount', 15, true);
    if (!isset($errors['amount']) && (float)$amount == 0.0) {
        $errors['amount'] = "The amount can't be zero.";
    }
    eppTsErrors($errors);

    $b = [':p_tran' => $mn['TRAN_ID'], ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_anal' => $anal === '' ? null : $anal, ':p_amt' => $amount];
    if ($old) {
        $b[':p_id'] = $lineId;
        eppTaskExec(
            "UPDATE BCS_MISC_DRCR_RCPDET SET ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, ANAL_CODE = :p_anal,
                    AMOUNT = " . eppObN(':p_amt') . ", NET_AMT = " . eppObN(':p_amt') . "
              WHERE ID = TO_NUMBER(:p_id) AND TRAN_ID = :p_tran",
            $b
        );
    } else {
        eppTaskExec(
            "INSERT INTO BCS_MISC_DRCR_RCPDET (TRAN_ID, LINE_NO, ACCT_CODE, CCTR_CODE, ANAL_CODE, AMOUNT, NET_AMT)
             VALUES (:p_tran, 1, :p_acct, :p_cctr, :p_anal, " . eppObN(':p_amt') . ", " . eppObN(':p_amt') . ")",
            $b
        );
    }
    eppMnChanged($kind, $mn, $empCode);
    eppTsCommit();
    apiResponse(true, $old ? "Line saved." : "Line added.", eppMnPage($kind, $ctx, 'edit', $mn['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveMiscNoteLine", "Unable to save the line.");
}
