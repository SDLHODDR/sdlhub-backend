<?php
/*
 * Op. Balance > Sundry Balance (old sundry_opening_bal_sv.php, see opBalCommon.php): adds or
 * changes a party's opening Dr / Cr / advance on an account for the EPP year and site, and moves
 * the year total.
 * Request:  POST { id ("" = new), type, code, acct, cctr, dr, cr, adv }
 * Response: { rows, id }
 */

require_once __DIR__ . "/opBalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppObAccess($empCode, 'sundry');
    $ctx = eppObContext();
    $errors = [];
    [$type, $code] = eppObParty($errors, $data, $ctx);
    eppTsErrors($errors);

    $id = trim((string)($data['id'] ?? ''));
    $old = null;
    if ($id !== '') {
        $old = multiRec(
            "SELECT TO_CHAR(ID) AS ID, TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR, TRIM(FIN_ENTITY) AS FIN,
                    " . eppObExactSql('DR_AMT') . " AS DR, " . eppObExactSql('CR_AMT') . " AS CR, " . eppObExactSql('ADV_AMT') . " AS ADV
               FROM BCS_SUNDRY_BALANCE
              WHERE ID = :p_id AND PRD_CODE = :p_prd AND ACCT_PRD = :p_year AND SITE_CODE = :p_site
                AND SUNDRY_TYPE = :p_type AND SUNDRY_CODE = :p_code",
            [':p_id' => $id, ':p_prd' => EPP_OB_OPEN, ':p_year' => $ctx['year'], ':p_site' => $ctx['site'], ':p_type' => $type, ':p_code' => $code]
        )[0] ?? null;
        if (!$old) {
            apiResponse(false, "This balance isn't there any more. Please reload the page.", null, 404);
        }
    }

    [$acct, $cctr] = eppObAcctCctr($errors, $data, 'mapped', true, $old ? [$old['ACCT'], $old['CCTR']] : ['', '']);
    $dr = eppObAmt($errors, 'dr', $data['dr'] ?? '', 'debit amount', 13);
    $cr = eppObAmt($errors, 'cr', $data['cr'] ?? '', 'credit amount', 13);
    $adv = eppObAmt($errors, 'adv', $data['adv'] ?? '', 'advance amount', 11);
    $fin = $old['FIN'] ?? $ctx['fin'];
    if (!$errors) {
        $twin = multiRec(
            "SELECT 1 FROM BCS_SUNDRY_BALANCE
              WHERE PRD_CODE = :p_prd AND ACCT_PRD = :p_year AND SITE_CODE = :p_site AND FIN_ENTITY = :p_fin AND SUNDRY_TYPE = :p_type
                AND SUNDRY_CODE = :p_code AND TRIM(ACCT_CODE) = :p_acct AND TRIM(CCTR_CODE) = :p_cctr AND ID <> NVL(:p_id, -1)",
            [':p_prd' => EPP_OB_OPEN, ':p_year' => $ctx['year'], ':p_site' => $ctx['site'], ':p_fin' => $fin, ':p_type' => $type,
             ':p_code' => $code, ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_id' => $id === '' ? null : $id]
        );
        if ($twin) {
            $errors['acct'] = "This party already has an opening balance on this account and cost centre in {$ctx['year']}. Please change it in the list.";
        }
    }
    eppTsErrors($errors);

    $by = eppAcBy($empCode);
    $n = fn($b) => eppObN($b);
    $b = [':p_dr' => $dr, ':p_cr' => $cr, ':p_adv' => $adv, ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_curr' => $ctx['curr'], ':p_by' => $by];
    if ($old) {
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_SUNDRY_BALANCE SET ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, DR_AMT = {$n(':p_dr')}, CR_AMT = {$n(':p_cr')},
                    DR_AMT_BASE = {$n(':p_dr')}, CR_AMT_BASE = {$n(':p_cr')}, ADV_AMT = {$n(':p_adv')}, CURR_CODE_AC = :p_curr,
                    CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id",
            $b
        );
    } else {
        $b += [':p_year' => $ctx['year'], ':p_prd' => EPP_OB_OPEN, ':p_fin' => $fin, ':p_site' => $ctx['site'],
               ':p_type' => $type, ':p_code' => $code, ':o_id' => ''];
        eppTaskExec(
            "INSERT INTO BCS_SUNDRY_BALANCE (ACCT_PRD, PRD_CODE, FIN_ENTITY, ACCT_CODE, CCTR_CODE, SUNDRY_TYPE, SUNDRY_CODE, DR_AMT, CR_AMT,
                                             DR_AMT_BASE, CR_AMT_BASE, ADV_AMT, CURR_CODE_AC, SITE_CODE, CHG_ON, CHG_BY)
             VALUES (:p_year, :p_prd, :p_fin, :p_acct, :p_cctr, :p_type, :p_code, {$n(':p_dr')}, {$n(':p_cr')},
                     {$n(':p_dr')}, {$n(':p_cr')}, {$n(':p_adv')}, :p_curr, :p_site, SYSDATE, :p_by) RETURNING TO_CHAR(ID) INTO :o_id",
            $b,
            [':o_id']
        );
        $id = $b[':o_id'];
    }

    $key = fn($a, $c) => ['ACCT_PRD' => $ctx['year'], 'FIN_ENTITY' => $fin, 'SITE_CODE' => $ctx['site'], 'SUNDRY_TYPE' => $type,
                          'SUNDRY_CODE' => $code, 'ACCT_CODE' => $a, 'CCTR_CODE' => $c];
    $sub = fn($x, $y) => eppObSub($x, $y);
    if ($old && ($old['ACCT'] !== $acct || $old['CCTR'] !== $cctr)) {
        eppObMoveTotal('BCS_SUNDRY_BALANCE', $key($old['ACCT'], $old['CCTR']),
            ['DR_AMT' => $sub(0, $old['DR']), 'CR_AMT' => $sub(0, $old['CR']), 'ADV_AMT' => $sub(0, $old['ADV'])], $ctx, $by);
        eppObMoveTotal('BCS_SUNDRY_BALANCE', $key($acct, $cctr), ['DR_AMT' => $dr, 'CR_AMT' => $cr, 'ADV_AMT' => $adv], $ctx, $by);
    } else {
        eppObMoveTotal('BCS_SUNDRY_BALANCE', $key($acct, $cctr), [
            'DR_AMT' => $sub($dr, $old['DR'] ?? 0), 'CR_AMT' => $sub($cr, $old['CR'] ?? 0), 'ADV_AMT' => $sub($adv, $old['ADV'] ?? 0),
        ], $ctx, $by);
    }
    eppTsCommit();

    $rows = eppSundryBalRows($ctx, $type, $code);
    apiResponse(true, $old ? "Opening balance changed." : "Opening balance added.", [
        'id' => $id, 'rows' => $rows, 'accounts' => eppTsAccounts(array_column($rows, 'acct')),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "saveSundryBal", "Unable to save the opening balance.");
}
