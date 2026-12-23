<?php
/*
 * Voucher > Expense Voucher (old exp_voucher_sv.php createVoucher / confData, see expenseCommon.php).
 *   Create Voucher: makes a Miscellaneous Voucher of it (GET_TRANID 'MV'; header from the expense
 *   voucher, due on the bill date; a line per non-zero account line with its tax by GET_TAX on
 *   the misc. voucher's line) and sends it for authorization (task "misc_voucher_det" for the
 *   approver of its net, as the Misc. Voucher screen does). Kinds of EXP_TYPE 'M-VOUC-ADJ': the
 *   misc. voucher stays New, to adjust advances and send it from the Misc. Voucher screen.
 *   The expense voucher keeps the number and becomes A.
 *   Confirm (kinds of EXP_TYPE 'E-PAY'): only sets it A (no voucher).
 * Request:  POST { tranId (the voucher's ID), action: create | confirm }
 * Response: the page (getExpense.php ?id=).
 */

require_once __DIR__ . "/expenseCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppExAccess($empCode, true);
    $ctx = eppVchContext();
    $ex = eppExMustEdit(eppExRow(trim((string)($data['tranId'] ?? '')), $ctx['site']), $ctx);
    $action = strtolower(trim((string)($data['action'] ?? '')));
    $expType = eppExSetupType($ex['SETUP_ID']);
    $by = eppAcBy($empCode);

    if ($expType === 'E-PAY' || $action === 'confirm') {
        if ($expType !== 'E-PAY') {
            apiResponse(false, "Only E-PAY expense vouchers are confirmed. Please use Create Voucher.", null, 400);
        }
        $rows = (int)(multiRec("SELECT COUNT(*) AS N FROM BCS_EXP_TRAN_COL WHERE EXP_TRAN_ID = TO_NUMBER(:p_id)", [':p_id' => $ex['ID']])[0]['N'] ?? 0);
        if ($rows === 0) {
            apiResponse(false, "Please add the voucher's details first.", null, 400);
        }
        $b = [':p_id' => $ex['ID'], ':p_by' => $by];
        if (eppTaskExec(
            "UPDATE BCS_EXP_TRAN SET STATUS = 'A', TRAN_ID = NULL, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id) AND NVL(STATUS, 'N') = 'N'",
            $b
        ) !== 1) {
            eppTsRollback();
            apiResponse(false, "Expense voucher {$ex['ID']} was just changed by someone else. Please reload the page.", null, 409);
        }
        eppTsCommit();
        apiResponse(true, EPP_EX_NAME . " {$ex['ID']} confirmed.", eppExPage($ctx, 'edit', $ex['ID']));
    }

    if ($action !== 'create') {
        apiResponse(false, "Unknown action.", null, 400);
    }
    $lines = array_values(array_filter(eppExLines($ex['ID']), fn($l) => (float)$l['amount'] != 0.0));
    if (!$lines) {
        apiResponse(false, "Please add the voucher's account lines first.", null, 400);
    }
    if ((float)$ex['NET'] == 0.0) {
        apiResponse(false, "The voucher's net amount is zero. Please check its account lines.", null, 400);
    }
    $days = 0;
    foreach (eppMvCreditTerms([$ex['CR_TERM']]) as $t) {
        $days = $t['value'] === $ex['CR_TERM'] ? (int)$t['days'] : $days;
    }

    eppExLock($ex);
    $mvId = trim((string)(multiRec(
        "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'MV') AS TRAN_ID FROM DUAL",
        [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
    )[0]['TRAN_ID'] ?? ''));
    if ($mvId === '') {
        throw new RuntimeException("No voucher number from GET_TRANID for {$ctx['site']} {$ctx['year']}");
    }
    $hb = [
        ':p_mv' => $mvId, ':p_id' => $ex['ID'], ':p_rate' => $ctx['rate'], ':p_fin' => $ctx['fin'], ':p_days' => (string)$days, ':p_by' => $by,
    ];
    eppTaskExec(
        "INSERT INTO BCS_MISC_VOUCHER (TRAN_ID, TRAN_DATE, TRAN_TYPE, EFF_DATE, VOUCH_TYPE, SUNDRY_CODE, BILL_NO, BILL_DATE, CURR_CODE,
                                       EXCH_RATE, ACCT_CODE_AP, CCTR_CODE_AP, CR_TERM, DUE_DATE, DUE_DATE_ON, CREDIT_DAYS, SITE_CODE,
                                       FIN_ENTITY, BILL_AMT, TAX_AMT, TOT_AMT, CONFIRMED, SUNDRY_TYPE, REMARKS, CHG_ON, CHG_BY)
         SELECT :p_mv, T.TRAN_DATE, 'MV', T.TRAN_DATE, 'P', T.SUNDRY_CODE, T.BILL_NO, T.BILL_DATE, T.CURR_CODE,
                TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,'''), T.ACCT_CODE_AP, T.CCTR_CODE_AP, T.CR_TERM,
                T.DUE_DATE, 'B', TO_NUMBER(:p_days), T.SITE_CODE, :p_fin, 0, 0, 0, 'N', T.SUNDRY_TYPE, SUBSTR(T.REMARKS, 1, 60), SYSDATE, :p_by
           FROM BCS_EXP_TRAN T WHERE T.ID = TO_NUMBER(:p_id)",
        $hb
    );
    foreach ($lines as $l) {
        $b = [
            ':p_tran' => $mvId, ':p_acct' => $l['acct'], ':p_cctr' => $l['cctr'], ':p_amt' => $l['amount'],
            ':p_anal' => $l['anal'] === '' ? null : $l['anal'], ':p_env' => $l['env'] === '' ? null : $l['env'],
            ':p_rem' => $l['remarks'] === '' ? null : $l['remarks'], ':p_hsn' => $l['hsn'] === '' ? null : $l['hsn'], ':p_emp' => $by, ':o_id' => '',
        ];
        $n = eppObN(':p_amt');
        eppTaskExec(
            "INSERT INTO BCS_MISC_VOUCHER_DET (TRAN_ID, ACCT_CODE, CCTR_CODE, AMOUNT, ANAL_CODE, TAX_AMT, BILL_AMT, TAX_ENV, REMARKS, HSN_NO, EMP_CODE)
             VALUES (:p_tran, :p_acct, :p_cctr, {$n}, :p_anal, 0, {$n}, :p_env, :p_rem, :p_hsn, :p_emp)
             RETURNING TO_CHAR(ID) INTO :o_id",
            $b,
            [':o_id']
        );
        if ($l['env'] !== '') {
            $tax = eppMvGetTax($mvId, $ex['TRAN_DATE'], $l['env'], $l['amount'], $empCode, (string)$b[':o_id']);
            $tb = [':p_tax' => $tax, ':p_id' => (string)$b[':o_id']];
            eppTaskExec(
                "UPDATE BCS_MISC_VOUCHER_DET SET TAX_AMT = " . eppObN(':p_tax') . ", BILL_AMT = AMOUNT + " . eppObN(':p_tax') . " WHERE ID = :p_id",
                $tb
            );
        }
    }
    $sb = [':p_mv' => $mvId];
    eppTaskExec(
        "UPDATE BCS_MISC_VOUCHER V
            SET (TOT_AMT, TAX_AMT, BILL_AMT) = (SELECT NVL(SUM(D.AMOUNT), 0), NVL(ROUND(SUM(D.TAX_AMT), 2), 0), NVL(SUM(D.BILL_AMT), 0)
                                                 FROM BCS_MISC_VOUCHER_DET D WHERE D.TRAN_ID = V.TRAN_ID)
          WHERE V.TRAN_ID = :p_mv",
        $sb
    );
    $eb = [':p_id' => $ex['ID'], ':p_mv' => $mvId, ':p_by' => $by];
    eppTaskExec("UPDATE BCS_EXP_TRAN SET STATUS = 'A', TRAN_ID = :p_mv, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $eb);

    $sent = $expType !== 'M-VOUC-ADJ';
    if ($sent) {
        $net = multiRec("SELECT " . eppObAmtSql('BILL_AMT') . " AS N FROM BCS_MISC_VOUCHER WHERE TRAN_ID = :p_mv", [':p_mv' => $mvId])[0]['N'] ?? '0.00';
        if ((float)$net == 0.0) {
            eppTsRollback();
            apiResponse(false, "The voucher's net amount with tax is zero. Please check its account lines.", null, 400);
        }
        eppTaskExec("UPDATE BCS_MISC_VOUCHER SET CONFIRMED = 'T' WHERE TRAN_ID = :p_mv", $sb);
        $approver = eppMvApprover('MV', $mvId, $net, $ctx['fin'], $empCode);
        $desc = $ex['TYPE'] === 'O' ? 'Other' : preg_replace('/^' . preg_quote($ex['CODE'], '/') . ' - /', '', trim((string)$ex['PARTY']));
        if (eppTaskRaise(EPP_MV_KINDS['MV']['task'], $mvId, $desc, $empCode, $approver === '' ? null : $approver) === null) {
            eppTsRollback();
            apiResponse(false, "The authorization task for misc. vouchers isn't set up. Please contact IT.", null, 500);
        }
    }
    eppTsCommit();

    apiResponse(true, $sent
        ? "Misc. voucher {$mvId} created and sent for authorization."
        : "Misc. voucher {$mvId} created. Open it in Miscellaneous Voucher to adjust its advances and send it for authorization.",
        eppExPage($ctx, 'edit', $ex['ID']));
} catch (Throwable $e) {
    eppAcFail($e, "createExpenseVoucher", "Unable to create the voucher.");
}
