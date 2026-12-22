<?php
/*
 * Chart of Account > Account: adds an account or changes one, with its cost centres and analysis codes.
 * Request:  POST { code (empty for a new one),
 *                  values: { ACCT_CODE, DESCR, ACCT_TYPE, SGROUP_CODE, ACTIVE, TYP_BAL, SUNDRY_TYPE },
 *                  cctrs: [CCTR_CODE], analysis: [ANAL_CODE] }
 * Response: { code, accounts, account }; field errors come back as errors: { FIELD: message }.
 *
 * As the old page: a new account is its own parent (ACCT_CODE_PAR) and takes the currency of the
 * chosen site's company; the record is saved Active (STATUS 'A'; ACTIVE is chosen on the form).
 * FORMAT_CODE, LEDG_POST and NTYP_BAL_TYPE are not on the form and are kept as they are (the old
 * page blanked them on every change). Cost centres and analysis codes: the unticked ones are
 * removed and the newly ticked ones added (IDs from the tables' triggers).
 */

require_once __DIR__ . "/chartCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Codes picked for an account: unique, trimmed, upper-case. */
function eppCoaPicked($list): array
{
    $out = [];
    foreach (is_array($list) ? $list : [] as $c) {
        $c = eppItemText($c);
        if ($c !== '') {
            $out[$c] = true;
        }
    }
    return array_keys($out);
}

try {
    $code = eppItemText($data['code'] ?? '');
    $isNew = $code === '';
    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [
        'ACCT_CODE'   => $isNew ? eppItemText($in['ACCT_CODE'] ?? '') : $code,
        'DESCR'       => eppItemText($in['DESCR'] ?? ''),
        'ACCT_TYPE'   => eppItemText($in['ACCT_TYPE'] ?? ''),
        'SGROUP_CODE' => eppItemText($in['SGROUP_CODE'] ?? ''),
        'ACTIVE'      => eppItemText($in['ACTIVE'] ?? ''),
        'TYP_BAL'     => eppItemText($in['TYP_BAL'] ?? ''),
        'SUNDRY_TYPE' => eppItemText($in['SUNDRY_TYPE'] ?? ''),
    ];
    $cctrs = eppCoaPicked($data['cctrs'] ?? []);
    $analysis = eppCoaPicked($data['analysis'] ?? []);
    $sizes = eppCoaSizes()['BCS_ACCOUNTS'] ?? [];
    $opts = eppCoaOptions();
    $exists = fn($c) => !empty(multiRec("SELECT 1 AS OK FROM BCS_ACCOUNTS WHERE ACCT_CODE = :p_c", [':p_c' => $c]));

    if (!$isNew && !$exists($code)) {
        apiResponse(false, "This account no longer exists. Please reload.", null, 404);
    }
    $currency = '';
    if ($isNew) {
        [, , $currency] = eppAcSite();
        if ($currency === '') {
            apiResponse(false, "The company of your EPP site has no currency set.", null, 400);
        }
    }

    $errors = [];
    if ($isNew && ($err = eppCoaCodeError($v['ACCT_CODE'], $sizes['ACCT_CODE'] ?? 10, 'account code'))) {
        $errors['ACCT_CODE'] = $err;
    } elseif ($isNew && $exists($v['ACCT_CODE'])) {
        $errors['ACCT_CODE'] = "This account code already exists.";
    }
    if ($err = eppCoaDescrError($v['DESCR'], min(EPP_COA_ACCT_DESCR_MAX, $sizes['DESCR'] ?? EPP_COA_ACCT_DESCR_MAX))) {
        $errors['DESCR'] = $err;
    }
    if (!eppCoaIn($v['ACCT_TYPE'], EPP_COA_ACCT_TYPES)) {
        $errors['ACCT_TYPE'] = "Please select the account type.";
    }
    if ($v['SGROUP_CODE'] === '') {
        $errors['SGROUP_CODE'] = "Please select the sub-group.";
    } elseif (empty(multiRec("SELECT 1 AS OK FROM BCS_ACCTSGRP WHERE SGROUP_CODE = :p_s", [':p_s' => $v['SGROUP_CODE']]))) {
        $errors['SGROUP_CODE'] = "Please select a listed sub-group.";
    }
    if (!in_array($v['ACTIVE'], ['Y', 'N'], true)) {
        $errors['ACTIVE'] = "Please select whether the account is active.";
    }
    if ($v['TYP_BAL'] !== '' && !eppCoaIn($v['TYP_BAL'], EPP_COA_BAL_TYPES)) {
        $errors['TYP_BAL'] = "Please select a listed balance type.";
    }
    if ($v['SUNDRY_TYPE'] !== '' && !eppCoaIn($v['SUNDRY_TYPE'], $opts['sundryTypes'])) {
        $errors['SUNDRY_TYPE'] = "Please select a listed sundry type.";
    }
    $known = fn($list, $key) => array_diff($list, array_column($opts[$key], 'value'));
    if ($known($cctrs, 'cctrs')) {
        $errors['cctrs'] = "Some cost centres are no longer active. Please reload.";
    }
    if ($known($analysis, 'analysis')) {
        $errors['analysis'] = "Some analysis codes are no longer active. Please reload.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $by = eppAcBy($empCode, $sizes['CHG_BY'] ?? 10);
    $binds = [
        ':p_code'   => $v['ACCT_CODE'],
        ':p_descr'  => $v['DESCR'],
        ':p_type'   => $v['ACCT_TYPE'],
        ':p_sgrp'   => $v['SGROUP_CODE'],
        ':p_active' => $v['ACTIVE'],
        ':p_bal'    => $v['TYP_BAL'],
        ':p_sundry' => $v['SUNDRY_TYPE'],
        ':p_by'     => $by,
    ];
    if ($isNew) {
        $binds[':p_curr'] = $currency;
    }
    try {
        $changed = eppItemExec(
            $isNew
                ? "INSERT INTO BCS_ACCOUNTS (ACCT_CODE, DESCR, ACCT_TYPE, SGROUP_CODE, ACTIVE, TYP_BAL, CURR_CODE, SUNDRY_TYPE,
                                             ACCT_CODE_PAR, STATUS, CHG_ON, CHG_BY)
                   VALUES (:p_code, :p_descr, :p_type, :p_sgrp, :p_active, :p_bal, :p_curr, :p_sundry, :p_code, 'A', SYSDATE, :p_by)"
                : "UPDATE BCS_ACCOUNTS SET DESCR = :p_descr, ACCT_TYPE = :p_type, SGROUP_CODE = :p_sgrp, ACTIVE = :p_active,
                          TYP_BAL = :p_bal, SUNDRY_TYPE = :p_sundry, STATUS = 'A', CHG_ON = SYSDATE, CHG_BY = :p_by
                    WHERE ACCT_CODE = :p_code",
            $binds
        );
    } catch (RuntimeException $e) {
        oci_rollback($sql___func___con);
        if ($isNew && $e->getCode() === 1) {
            apiResponse(false, "This account code already exists.", null, 400, ['ACCT_CODE' => "This account code already exists."]);
        }
        throw $e;
    }
    if ($changed !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This account no longer exists. Please reload.", null, 404);
    }

    // Cost centres / analysis codes: remove the unticked ones, add the new ones.
    foreach ([
        ['BCS_ACCT_CCTR', 'CCTR_CODE', $cctrs],
        ['BCS_ACCT_ANALYSIS', 'ANAL_CODE', $analysis],
    ] as [$table, $col, $picked]) {
        $have = array_map(fn($r) => trim((string)$r['C']),
            multiRec("SELECT DISTINCT TRIM({$col}) AS C FROM {$table} WHERE ACCT_CODE = :p_acct", [':p_acct' => $v['ACCT_CODE']]) ?: []);
        foreach (array_diff($have, $picked) as $c) {
            $b = [':p_acct' => $v['ACCT_CODE'], ':p_c' => $c];
            eppItemExec("DELETE FROM {$table} WHERE ACCT_CODE = :p_acct AND TRIM({$col}) = :p_c", $b);
        }
        foreach (array_diff($picked, $have) as $c) {
            $b = [':p_acct' => $v['ACCT_CODE'], ':p_c' => $c, ':p_by' => $by];
            eppItemExec(
                "INSERT INTO {$table} (ID, ACCT_CODE, {$col}, STATUS, CHG_ON, CHG_BY) VALUES (NULL, :p_acct, :p_c, 'A', SYSDATE, :p_by)",
                $b
            );
        }
    }
    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Account added successfully." : "Account updated successfully.", [
        'code'     => $v['ACCT_CODE'],
        'accounts' => eppCoaAccounts(),
        'account'  => eppCoaAccount($v['ACCT_CODE']),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "saveAccount", "Unable to save. Please try again.");
}
