<?php
/*
 * Voucher > IBCA Payable / Receivable (old ibca_payable_sv.php save_Ibca_Details,
 * ibca_receivable_sv.php save_Ibca_Rcv_Details, see ibcaCommon.php): a party's items on the
 * IBCA, replacing what the party had on it; then the IBCA's amount is its lines' total.
 * Request:  POST { kind, tranId, type, code, rows: [{ id, amount }] }   (amount empty / 0 = not on the IBCA)
 * Response: the page (getIbca.php ?id=).
 */

require_once __DIR__ . "/ibcaCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $kind = eppIbcaKind($data['kind'] ?? '');
    $k = eppIbcaCfg($kind);
    eppIbcaAccess($empCode, $kind, true);
    $ctx = eppVchContext();
    $ib = eppIbcaMustEdit(eppIbcaRow($kind, eppItemText($data['tranId'] ?? ''), $ctx['site']), $ctx);

    $errors = [];
    $type = strtoupper(trim((string)($data['type'] ?? '')));
    $code = eppItemText($data['code'] ?? '');
    if (!eppTsIn($type, eppIbcaSundryTypes($kind))) {
        $errors['type'] = "Please select the sundry type.";
    } elseif ($code === '') {
        $errors['code'] = "Please select the sundry name.";
    }
    eppTsErrors($errors);

    $open = [];
    foreach (eppIbcaOpenItems($kind, $ib['TRAN_ID'], $type, $code, $ctx) as $it) {
        $open[$it['id']] = $it;
    }
    if (!$open && !in_array($code, array_column(eppObParties($ctx['site'], $type), 'value'), true)) {
        eppTsErrors(['code' => "Please select a party of this sundry type at {$ctx['site']}."]);
    }

    $picked = [];
    foreach (is_array($data['rows'] ?? null) ? $data['rows'] : [] as $r) {
        $rid = eppItemText($r['id'] ?? '');
        $field = "amt_{$rid}";
        $amt = eppObAmt($errors, $field, $r['amount'] ?? '', 'amount', 11, true);
        if (isset($errors[$field]) || in_array($amt, ['0.00', '-0.00'], true)) {
            continue;
        }
        $it = $open[$rid] ?? null;
        if (!$it) {
            $errors[$field] = "This item can't be put on the IBCA any more. Please reload the page.";
            continue;
        }
        // The amount keeps the item's sign and is at most what is left on it.
        $left = $it['left'];
        $negLeft = str_starts_with($left, '-');
        $negAmt = str_starts_with($amt, '-');
        $absLeft = ltrim($left, '-');
        $absAmt = ltrim($amt, '-');
        if ($negLeft !== $negAmt) {
            $errors[$field] = $negLeft ? "This item's balance is negative: please enter a negative amount." : "The amount can't be negative.";
        } elseif (str_starts_with(eppObSub($absLeft, $absAmt), '-')) {
            $errors[$field] = "At most " . number_format((float)$left, 2, '.', '') . " is left on {$it['refNo']}.";
        } else {
            $picked[$rid] = $amt;
        }
    }
    eppTsErrors($errors);

    $b = [':p_tran' => $ib['TRAN_ID'], ':p_code' => $code];
    if ($kind === 'P') {
        $b[':p_type'] = $type;
        eppTaskExec("DELETE FROM BCS_PAY_IBCA_DET WHERE TRAN_ID = :p_tran AND SUNDRY_CODE = :p_code AND SUNDRY_TYPE = :p_type", $b);
    } else {
        eppTaskExec("DELETE FROM BCS_RCP_IBCA_DET WHERE TRAN_ID = :p_tran AND CUST_CODE = :p_code", $b);
    }
    $debits = eppIbcaDebitsSql($kind);
    foreach ($picked as $rid => $amt) {
        // Found by REF_NO too: the item tables have no index on ID.
        $ib2 = [
            ':p_tran' => $ib['TRAN_ID'], ':p_rid' => $rid, ':p_ref' => html_entity_decode($open[$rid]['refRaw'], ENT_QUOTES, 'UTF-8'),
            ':p_amt' => $amt, ':p_curr' => $ctx['curr'], ':p_code' => $code,
        ];
        if ($kind === 'P') {
            $ib2[':p_type'] = $type;
            // As ibca_payable_sv.php: the payable's own details; ENTRY_BATCH_NO = its ID.
            eppTaskExec(
                "INSERT INTO BCS_PAY_IBCA_DET (TRAN_ID, REF_NO, REF_SER, REF_DATE, CURR_CODE, EXCH_RATE, SUNDRY_TYPE, SUNDRY_CODE, ACCT_CODE,
                                               CCTR_CODE, DUE_DATE, AUTO_PAY, REF_TYPE, TOT_AMT, BILL_NO, PURC_ORDER, SUPP_BILL_AMT,
                                               ADV_AMT, TDS_AMT, REF_SER_ORG, ENTRY_BATCH_NO)
                 SELECT :p_tran, P.REF_NO, P.TRAN_SER, P.TRAN_DATE, NVL(P.CURR_CODE, :p_curr), NVL(P.EXCH_RATE, 1), NVL(P.SUNDRY_TYPE, :p_type),
                        :p_code, P.ACCT_CODE, P.CCTR_CODE, P.DUE_DATE, P.AUTO_PAY,
                        CASE WHEN P.REF_SER_ORG IN ({$debits}) THEN 'D' ELSE 'C' END, " . eppObN(':p_amt') . ", P.BILL_NO, P.PURC_ORDER,
                        " . eppObN(':p_amt') . ", 0, 0, P.REF_SER_ORG, TO_CHAR(P.ID)
                   FROM BCS_MISC_PAYABLES P WHERE P.REF_NO = :p_ref AND P.ID = TO_NUMBER(:p_rid)",
                $ib2
            );
        } else {
            // As ibca_receivable_sv.php.
            eppTaskExec(
                "INSERT INTO BCS_RCP_IBCA_DET (TRAN_ID, REF_NO, REF_SER, REF_DATE, CURR_CODE, EXCH_RATE, CUST_CODE, ACCT_CODE, CCTR_CODE,
                                               DUE_DATE, DISCOUNT, TAX_AMT, AUTO_RCP, REF_TYPE, TOT_AMT, RECD, REF_SER_ORG, LINE_NO_REF)
                 SELECT :p_tran, R.REF_NO, R.TRAN_SER, R.TRAN_DATE, NVL(R.CURR_CODE, :p_curr), R.EXCH_RATE, :p_code, R.ACCT_CODE, R.CCTR_CODE,
                        R.DUE_DATE, 0, 0, 'N', CASE WHEN R.REF_SER_ORG IN ({$debits}) THEN 'D' ELSE 'C' END, " . eppObN(':p_amt') . ", 'D',
                        R.REF_SER_ORG, '0'
                   FROM BCS_RECEIVABLES R WHERE R.REF_NO = :p_ref AND R.ID = TO_NUMBER(:p_rid)",
                $ib2
            );
        }
    }
    eppIbcaRetotal($kind, $ib['TRAN_ID']);
    eppIbcaChanged($kind, $ib, $empCode);
    eppTsCommit();

    apiResponse(true, $picked ? "Details saved." : "The party's items were taken off the IBCA.", eppIbcaPage($kind, $ctx, 'edit', $ib['TRAN_ID']));
} catch (Throwable $e) {
    eppAcFail($e, "saveIbcaDet", "Unable to save the IBCA details.");
}
