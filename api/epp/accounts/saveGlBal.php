<?php
/*
 * Op. Balance > GL Balance (old gl_balances_sv.php, see opBalCommon.php): adds or changes an
 * account / cost centre's opening Dr / Cr for the EPP year and site, and moves the year total.
 * Request:  POST { id ("" = new), acct, cctr, dr, cr }
 * Response: { rows, id }
 */

require_once __DIR__ . "/opBalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppObAccess($empCode, 'gl');
    $ctx = eppObContext();
    $id = trim((string)($data['id'] ?? ''));
    $old = null;
    if ($id !== '') {
        $old = multiRec(
            "SELECT TO_CHAR(ID) AS ID, TRIM(ACCT_CODE) AS ACCT, TRIM(CCTR_CODE) AS CCTR, TRIM(FIN_ENTITY) AS FIN,
                    " . eppObExactSql('DR_AMT') . " AS DR, " . eppObExactSql('CR_AMT') . " AS CR
               FROM BCS_ACCT_BALANCE
              WHERE ID = :p_id AND PRD_CODE = :p_prd AND ACCT_PRD = :p_year AND SITE_CODE = :p_site",
            [':p_id' => $id, ':p_prd' => EPP_OB_OPEN, ':p_year' => $ctx['year'], ':p_site' => $ctx['site']]
        )[0] ?? null;
        if (!$old) {
            apiResponse(false, "This balance isn't there any more. Please reload the page.", null, 404);
        }
    }

    $errors = [];
    [$acct, $cctr] = eppObAcctCctr($errors, $data, 'all', true, $old ? [$old['ACCT'], $old['CCTR']] : ['', '']);
    $dr = eppObAmt($errors, 'dr', $data['dr'] ?? '', 'debit amount', 13);
    $cr = eppObAmt($errors, 'cr', $data['cr'] ?? '', 'credit amount', 13);
    $fin = $old['FIN'] ?? $ctx['fin'];
    if (!$errors) {
        $twin = multiRec(
            "SELECT TO_CHAR(ID) AS ID FROM BCS_ACCT_BALANCE
              WHERE PRD_CODE = :p_prd AND ACCT_PRD = :p_year AND SITE_CODE = :p_site AND FIN_ENTITY = :p_fin
                AND TRIM(ACCT_CODE) = :p_acct AND TRIM(CCTR_CODE) = :p_cctr AND ID <> NVL(:p_id, -1)",
            [':p_prd' => EPP_OB_OPEN, ':p_year' => $ctx['year'], ':p_site' => $ctx['site'], ':p_fin' => $fin,
             ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_id' => $id === '' ? null : $id]
        );
        if ($twin) {
            $errors['acct'] = "This account already has an opening balance for cost centre {$cctr} in {$ctx['year']}. Please change it in the list.";
        }
    }
    eppTsErrors($errors);

    $by = eppAcBy($empCode);
    $n = fn($b) => eppObN($b);
    $b = [':p_dr' => $dr, ':p_cr' => $cr, ':p_acct' => $acct, ':p_cctr' => $cctr, ':p_curr' => $ctx['curr'], ':p_by' => $by];
    if ($old) {
        $b[':p_id'] = $id;
        eppTaskExec(
            "UPDATE BCS_ACCT_BALANCE SET ACCT_CODE = :p_acct, CCTR_CODE = :p_cctr, DR_AMT = {$n(':p_dr')}, CR_AMT = {$n(':p_cr')},
                    DR_AMT_BASE = {$n(':p_dr')}, CR_AMT_BASE = {$n(':p_cr')}, CURR_CODE_AC = :p_curr, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id",
            $b
        );
    } else {
        $b += [':p_year' => $ctx['year'], ':p_prd' => EPP_OB_OPEN, ':p_fin' => $fin, ':p_site' => $ctx['site'], ':o_id' => ''];
        eppTaskExec(
            "INSERT INTO BCS_ACCT_BALANCE (ACCT_PRD, PRD_CODE, FIN_ENTITY, ACCT_CODE, CCTR_CODE, DR_AMT, CR_AMT, DR_AMT_BASE, CR_AMT_BASE,
                                           CURR_CODE_AC, SITE_CODE, CHG_ON, CHG_BY)
             VALUES (:p_year, :p_prd, :p_fin, :p_acct, :p_cctr, {$n(':p_dr')}, {$n(':p_cr')}, {$n(':p_dr')}, {$n(':p_cr')},
                     :p_curr, :p_site, SYSDATE, :p_by) RETURNING TO_CHAR(ID) INTO :o_id",
            $b,
            [':o_id']
        );
        $id = $b[':o_id'];
    }

    // The year total moves with the opening row (out of the old key, into the new one).
    $key = fn($a, $c) => ['ACCT_PRD' => $ctx['year'], 'FIN_ENTITY' => $fin, 'SITE_CODE' => $ctx['site'], 'ACCT_CODE' => $a, 'CCTR_CODE' => $c];
    $sub = fn($x, $y) => eppObSub($x, $y);
    if ($old && ($old['ACCT'] !== $acct || $old['CCTR'] !== $cctr)) {
        eppObMoveTotal('BCS_ACCT_BALANCE', $key($old['ACCT'], $old['CCTR']), ['DR_AMT' => $sub(0, $old['DR']), 'CR_AMT' => $sub(0, $old['CR'])], $ctx, $by);
        eppObMoveTotal('BCS_ACCT_BALANCE', $key($acct, $cctr), ['DR_AMT' => $dr, 'CR_AMT' => $cr], $ctx, $by);
    } else {
        eppObMoveTotal('BCS_ACCT_BALANCE', $key($acct, $cctr), ['DR_AMT' => $sub($dr, $old['DR'] ?? 0), 'CR_AMT' => $sub($cr, $old['CR'] ?? 0)], $ctx, $by);
    }
    eppTsCommit();

    apiResponse(true, $old ? "Opening balance changed." : "Opening balance added.", ['id' => $id] + eppGlBalView($ctx));
} catch (Throwable $e) {
    eppAcFail($e, "saveGlBal", "Unable to save the opening balance.");
}
