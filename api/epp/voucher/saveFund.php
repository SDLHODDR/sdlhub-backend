<?php
/*
 * Voucher > Fund Transfer (old fund_transfer_sv.php saveDataFund, see fundCommon.php): adds or
 * changes a transfer.
 * Request:  POST { id ("" = new), date, mode, bankFrom, siteFrom, bankTo, siteTo, refNo, refDate, amount,
 *                  acctBc, cctrBc, bankCharges, anal, remarks }
 * Response: the page (getFund.php ?id=) of the transfer saved.
 */

require_once __DIR__ . "/fundCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppFtAccess($empCode, true);
    $ctx = eppVchContext();
    $id = eppItemText($data['id'] ?? '');
    $old = $id !== '' ? eppFtMustEdit(eppFtRow($id, $ctx['site']), $ctx) : null;
    $kept = fn(string $col, string $v) => $old && (string)$old[$col] === $v ? [$v] : [];

    $errors = [];
    $date = eppVchYearDate($errors, 'date', $data['date'] ?? '', 'transfer date', $ctx);
    $mode = eppItemText($data['mode'] ?? '');
    if ($mode === '') {
        $errors['mode'] = "Please select the transfer mode.";
    } elseif (!eppTsIn($mode, eppFtModes())) {
        $errors['mode'] = "Please select a transfer mode from the list.";
    }

    // The banks, their sites and (always) their own balance accounts.
    $sides = [];
    foreach (['From' => eppFtBanksFrom($ctx['site'], $kept('BANK_FROM', eppItemText($data['bankFrom'] ?? ''))),
              'To' => eppFtBanksTo($ctx['fin'], $kept('BANK_TO', eppItemText($data['bankTo'] ?? '')))] as $side => $banks) {
        $bank = eppItemText($data["bank{$side}"] ?? '');
        $site = eppItemText($data["site{$side}"] ?? '');
        $info = null;
        if ($bank === '') {
            $errors["bank{$side}"] = "Please select the bank " . strtolower($side) . ".";
        } elseif (!eppTsPickable($bank, $banks, $kept('BANK_' . strtoupper($side), $bank))) {
            $errors["bank{$side}"] = $side === 'From' ? "Please select an active bank of {$ctx['site']}." : "Please select an active bank.";
        } else {
            $info = eppFtBank($bank);
            if (!$info || $info['acct'] === '') {
                $errors["bank{$side}"] = "This bank has no balance account set up. Please contact accounts.";
            }
        }
        if ($site === '') {
            $errors["site{$side}"] = "Please select the site " . strtolower($side) . ".";
        } elseif ($info && !eppTsIn($site, $info['sites'])) {
            $errors["site{$side}"] = "Please select one of the bank's sites.";
        }
        $sides[$side] = ['bank' => $bank, 'site' => $site, 'acct' => $info['acct'] ?? '', 'cctr' => $info['cctr'] ?? ''];
    }
    $f = $sides['From'];
    $t = $sides['To'];
    if (!$errors && $f['bank'] === $t['bank'] && $f['site'] === $t['site']) {
        $errors['bankTo'] = "Both banks must be different.";
    }
    if (!$errors && $f['site'] !== $t['site'] && !eppFtCtrlExists($f['site'], $t['site'])) {
        $errors['siteTo'] = "There is no fund transfer setup from {$f['site']} to {$t['site']}. Please define it in Transaction Setup > Fund Transfer Control.";
    }

    $refNo = eppTsText($errors, 'refNo', $data['refNo'] ?? '', 'reference no', 20, false);
    $refDate = eppObDate($errors, 'refDate', $data['refDate'] ?? '', 'reference date', false);
    $amount = eppVchAmount($errors, 'amount', $data['amount'] ?? '', 'amount', 11);
    $charges = eppObAmt($errors, 'bankCharges', $data['bankCharges'] ?? '', 'bank charges', 11);
    $acctBc = eppItemText($data['acctBc'] ?? '');
    $cctrBc = eppItemText($data['cctrBc'] ?? '');
    $hasCharges = !isset($errors['bankCharges']) && $charges !== '0.00';
    if ($acctBc === '' && $hasCharges) {
        $errors['acctBc'] = "Please select the bank charges account.";
    } elseif ($acctBc !== '' && !eppTsPickable($acctBc, eppTsAccounts([$acctBc]), $kept('ACCT_BC', $acctBc))) {
        $errors['acctBc'] = "Please select an active account.";
    }
    if ($cctrBc === '' && $hasCharges) {
        $errors['cctrBc'] = "Please select the bank charges cost centre.";
    } elseif ($cctrBc !== '' && $acctBc !== '' && !isset($errors['acctBc'])
        && !eppTsPickable($cctrBc, eppObAcctCctrs($acctBc, [$cctrBc]), $old && $old['ACCT_BC'] === $acctBc ? $kept('CCTR_BC', $cctrBc) : [])) {
        $errors['cctrBc'] = "Please select a cost centre of the bank charges account.";
    }
    if ($acctBc === '' && $cctrBc !== '') {
        $cctrBc = ''; // no account: no cost centre either
    }
    $anal = eppItemText($data['anal'] ?? '');
    if ($anal !== '' && !eppTsPickable($anal, eppFtAnalyses([$anal]), $kept('ANAL', $anal))) {
        $errors['anal'] = "Please select an active analysis.";
    }
    $remarks = eppTsText($errors, 'remarks', $data['remarks'] ?? '', 'remarks', 60, false);
    eppTsErrors($errors);

    $net = eppObSub($amount, '-' . $charges); // amount + charges, 3 decimals
    $by = eppAcBy($empCode);
    $rate = "TO_NUMBER(:p_rate, '99999999999D999999', 'NLS_NUMERIC_CHARACTERS=''.,''')";
    $b = [
        ':p_date' => $date, ':p_bf' => $f['bank'], ':p_bt' => $t['bank'], ':p_ref' => $refNo === '' ? null : $refNo, ':p_fin' => $ctx['fin'],
        ':p_mode' => $mode, ':p_refdt' => $refDate === '' ? null : $refDate, ':p_amt' => $amount, ':p_curr' => $ctx['curr'],
        ':p_rate' => $ctx['rate'], ':p_af' => $f['acct'], ':p_at' => $t['acct'], ':p_cf' => $f['cctr'] === '' ? null : $f['cctr'],
        ':p_ct' => $t['cctr'] === '' ? null : $t['cctr'], ':p_bc' => $charges, ':p_abc' => $acctBc === '' ? null : $acctBc,
        ':p_cbc' => $cctrBc === '' ? null : $cctrBc, ':p_rem' => $remarks === '' ? null : $remarks, ':p_anal' => $anal === '' ? null : $anal,
        ':p_sf' => $f['site'], ':p_st' => $t['site'], ':p_emp' => $by, ':p_net' => $net, ':p_by' => $by,
    ];
    $n = fn(string $bind) => eppObN($bind);
    if ($old) {
        $b[':p_id'] = $old['TRAN_ID'];
        $done = eppTaskExec(
            "UPDATE BCS_FUND_TRANSFER
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), BANK_CODE_FROM = :p_bf,
                    BANK_CODE_TO = :p_bt, REF_NO = :p_ref, FIN_ENTITY_FROM = :p_fin, FIN_ENTITY_TO = :p_fin, XFR_MODE = :p_mode,
                    REF_DATE = TO_DATE(:p_refdt, 'YYYY-MM-DD'), AMOUNT = {$n(':p_amt')}, CURR_CODE = :p_curr, EXCH_RATE = {$rate},
                    ACCT_CODE_FROM = :p_af, ACCT_CODE_TO = :p_at, CCTR_CODE_FROM = :p_cf, CCTR_CODE_TO = :p_ct,
                    BANK_CHARGES = {$n(':p_bc')}, ACCT_CODE_BC = :p_abc, CCTR_CODE_BC = :p_cbc, TRAN_MODE = :p_mode, REMARKS = :p_rem,
                    STATUS = 'N', LINK_TYPE = 'N', IE_XFR = 'N', SITE_CODE_FROM = :p_sf, SITE_CODE_TO = :p_st, EMP_CODE = :p_emp,
                    ANAL_CODE = :p_anal, NET_AMT = {$n(':p_net')}, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE TRAN_ID = :p_id AND NVL(STATUS, 'N') IN ('N', 'T')",
            $b
        );
        if ($done !== 1) {
            eppTsRollback();
            apiResponse(false, "Transfer {$old['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
        }
        $id = $old['TRAN_ID'];
        if ($old['STATUS'] === 'T') {
            eppTaskWithdraw(EPP_FT_TASK, $id, 'Transfer changed after it was sent', $empCode);
        }
    } else {
        $id = trim((string)(multiRec(
            "SELECT UTILITY_PROC.GET_TRANID(:p_site, :p_year, 'FT') AS TRAN_ID FROM DUAL",
            [':p_site' => $ctx['site'], ':p_year' => $ctx['year']]
        )[0]['TRAN_ID'] ?? ''));
        if ($id === '') {
            throw new RuntimeException("No transfer number from GET_TRANID for {$ctx['site']} {$ctx['year']}");
        }
        $b[':p_id'] = $id;
        eppTaskExec(
            "INSERT INTO BCS_FUND_TRANSFER (TRAN_ID, TRAN_TYPE, TRAN_DATE, EFF_DATE, BANK_CODE_FROM, BANK_CODE_TO, REF_NO, FIN_ENTITY_FROM,
                                            FIN_ENTITY_TO, XFR_MODE, REF_DATE, AMOUNT, CURR_CODE, EXCH_RATE, ACCT_CODE_FROM, ACCT_CODE_TO,
                                            CCTR_CODE_FROM, CCTR_CODE_TO, BANK_CHARGES, ACCT_CODE_BC, CCTR_CODE_BC, EXCH_RATE_BC, STATUS,
                                            IE_XFR, LINK_TYPE, REMARKS, ANAL_CODE, TRAN_MODE, SITE_CODE_FROM, SITE_CODE_TO, EMP_CODE,
                                            NET_AMT, CHG_ON, CHG_BY)
             VALUES (:p_id, 'F', TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_bf, :p_bt, :p_ref, :p_fin, :p_fin,
                     :p_mode, TO_DATE(:p_refdt, 'YYYY-MM-DD'), {$n(':p_amt')}, :p_curr, {$rate}, :p_af, :p_at, :p_cf, :p_ct,
                     {$n(':p_bc')}, :p_abc, :p_cbc, {$rate}, 'N', 'N', 'N', :p_rem, :p_anal, :p_mode, :p_sf, :p_st, :p_emp,
                     {$n(':p_net')}, SYSDATE, :p_by)",
            $b
        );
    }
    eppTsCommit();

    apiResponse(true, $old ? "Fund transfer {$id} saved." : "Fund transfer {$id} created.", eppFtPage($ctx, 'edit', $id));
} catch (Throwable $e) {
    eppAcFail($e, "saveFund", "Unable to save the fund transfer.");
}
