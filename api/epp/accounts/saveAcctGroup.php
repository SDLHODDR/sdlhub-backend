<?php
/*
 * Chart of Account > Group: adds a group or changes one (BCS_ACCTGRP).
 * Request:  POST { code (empty for a new one), values: { GROUP_CODE, DESCR, ACCT_CAT, FORMAT_CODE, DETAILS,
 *                  PRINT_LEVEL, SCHEDULE_NO, STATUS } }
 * Response: { code, groups }; field errors come back as errors: { FIELD: message }.
 *
 * A new group's short description is its code, as the old page. The status is chosen on the form
 * (the old page saved every group Inactive with no approval, which hid it from Sub Group).
 */

require_once __DIR__ . "/chartCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = eppItemText($data['code'] ?? '');
    $isNew = $code === '';
    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [
        'GROUP_CODE'  => $isNew ? eppItemText($in['GROUP_CODE'] ?? '') : $code,
        'DESCR'       => eppItemText($in['DESCR'] ?? ''),
        'ACCT_CAT'    => eppItemText($in['ACCT_CAT'] ?? ''),
        'FORMAT_CODE' => eppItemText($in['FORMAT_CODE'] ?? ''),
        'DETAILS'     => trim((string)($in['DETAILS'] ?? '')),
        'PRINT_LEVEL' => trim((string)($in['PRINT_LEVEL'] ?? '')),
        'SCHEDULE_NO' => trim((string)($in['SCHEDULE_NO'] ?? '')),
        'STATUS'      => eppItemText($in['STATUS'] ?? ''),
    ];
    $sizes = eppCoaSizes()['BCS_ACCTGRP'] ?? [];
    $opts = eppCoaOptions();
    $exists = fn($c) => !empty(multiRec("SELECT 1 AS OK FROM BCS_ACCTGRP WHERE GROUP_CODE = :p_c", [':p_c' => $c]));

    if (!$isNew && !$exists($code)) {
        apiResponse(false, "This group no longer exists. Please reload.", null, 404);
    }

    $errors = [];
    if ($isNew && ($err = eppCoaCodeError($v['GROUP_CODE'], $sizes['GROUP_CODE'] ?? 2, 'group code'))) {
        $errors['GROUP_CODE'] = $err;
    } elseif ($isNew && $exists($v['GROUP_CODE'])) {
        $errors['GROUP_CODE'] = "This group code already exists.";
    }
    if ($err = eppCoaDescrError($v['DESCR'], $sizes['DESCR'] ?? 40)) {
        $errors['DESCR'] = $err;
    }
    if (!eppCoaIn($v['ACCT_CAT'], EPP_COA_CATS)) {
        $errors['ACCT_CAT'] = "Please select the account category.";
    }
    if (!eppCoaIn($v['FORMAT_CODE'], $opts['formats'])) {
        $errors['FORMAT_CODE'] = "Please select the format code.";
    }
    if (mb_strlen($v['DETAILS']) > ($sizes['DETAILS'] ?? 2000)) {
        $errors['DETAILS'] = "Details can be at most " . ($sizes['DETAILS'] ?? 2000) . " characters.";
    }
    foreach (['PRINT_LEVEL' => 'print level', 'SCHEDULE_NO' => 'schedule no'] as $col => $label) {
        if ($v[$col] !== '' && ($err = eppItemNumError($v[$col], $sizes[$col] ?? [2, 0], $label, true))) {
            $errors[$col] = $err;
        }
    }
    if (!in_array($v['STATUS'], ['A', 'N'], true)) {
        $errors['STATUS'] = "Please select the status.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $binds = [
        ':p_code'   => $v['GROUP_CODE'],
        ':p_descr'  => $v['DESCR'],
        ':p_cat'    => $v['ACCT_CAT'],
        ':p_format' => $v['FORMAT_CODE'],
        ':p_det'    => $v['DETAILS'],
        ':p_print'  => $v['PRINT_LEVEL'],
        ':p_sched'  => $v['SCHEDULE_NO'],
        ':p_status' => $v['STATUS'],
        ':p_by'     => eppAcBy($empCode, $sizes['CHG_BY'] ?? 10),
    ];
    $print = eppItemNumSql(':p_print');
    $sched = eppItemNumSql(':p_sched');
    try {
        $changed = eppItemExec(
            $isNew
                ? "INSERT INTO BCS_ACCTGRP (GROUP_CODE, DESCR, SH_DESCR, ACCT_CAT, FORMAT_CODE, DETAILS, PRINT_LEVEL, SCHEDULE_NO, STATUS, CHG_ON, CHG_BY)
                   VALUES (:p_code, :p_descr, :p_code, :p_cat, :p_format, :p_det, {$print}, {$sched}, :p_status, SYSDATE, :p_by)"
                : "UPDATE BCS_ACCTGRP SET DESCR = :p_descr, ACCT_CAT = :p_cat, FORMAT_CODE = :p_format, DETAILS = :p_det,
                          PRINT_LEVEL = {$print}, SCHEDULE_NO = {$sched}, STATUS = :p_status, CHG_ON = SYSDATE, CHG_BY = :p_by
                    WHERE GROUP_CODE = :p_code",
            $binds
        );
    } catch (RuntimeException $e) {
        oci_rollback($sql___func___con);
        if ($isNew && $e->getCode() === 1) {
            apiResponse(false, "This group code already exists.", null, 400, ['GROUP_CODE' => "This group code already exists."]);
        }
        throw $e;
    }
    if ($changed !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This group no longer exists. Please reload.", null, 404);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Group added successfully." : "Group updated successfully.", [
        'code'   => $v['GROUP_CODE'],
        'groups' => eppCoaGroups(),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "saveAcctGroup", "Unable to save. Please try again.");
}
