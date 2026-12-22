<?php
/*
 * Chart of Account > Sub Group: adds a sub-group or changes one (BCS_ACCTSGRP).
 * Request:  POST { code (empty for a new one), values: { SGROUP_CODE, DESCR, GROUP_CODE, FORMAT_CODE, STATUS } }
 * Response: { code, subGroups }; field errors come back as errors: { FIELD: message }.
 *
 * The group must be active (as the old page's list), or the sub-group's own group. A new sub-group's
 * short description is its code. The status is chosen on the form (the old page saved every
 * sub-group Inactive with no approval).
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
        'SGROUP_CODE' => $isNew ? eppItemText($in['SGROUP_CODE'] ?? '') : $code,
        'DESCR'       => eppItemText($in['DESCR'] ?? ''),
        'GROUP_CODE'  => eppItemText($in['GROUP_CODE'] ?? ''),
        'FORMAT_CODE' => eppItemText($in['FORMAT_CODE'] ?? ''),
        'STATUS'      => eppItemText($in['STATUS'] ?? ''),
    ];
    $sizes = eppCoaSizes()['BCS_ACCTSGRP'] ?? [];
    $current = $isNew ? null : (multiRec("SELECT TRIM(GROUP_CODE) AS G FROM BCS_ACCTSGRP WHERE SGROUP_CODE = :p_c", [':p_c' => $code])[0] ?? null);
    if (!$isNew && !$current) {
        apiResponse(false, "This sub-group no longer exists. Please reload.", null, 404);
    }

    $errors = [];
    if ($isNew && ($err = eppCoaCodeError($v['SGROUP_CODE'], $sizes['SGROUP_CODE'] ?? 4, 'sub-group code'))) {
        $errors['SGROUP_CODE'] = $err;
    } elseif ($isNew && !empty(multiRec("SELECT 1 AS OK FROM BCS_ACCTSGRP WHERE SGROUP_CODE = :p_c", [':p_c' => $v['SGROUP_CODE']]))) {
        $errors['SGROUP_CODE'] = "This sub-group code already exists.";
    }
    if ($err = eppCoaDescrError($v['DESCR'], $sizes['DESCR'] ?? 40)) {
        $errors['DESCR'] = $err;
    }
    if ($v['GROUP_CODE'] === '') {
        $errors['GROUP_CODE'] = "Please select the group.";
    } elseif ($v['GROUP_CODE'] !== ($current['G'] ?? null)
        && empty(multiRec("SELECT 1 AS OK FROM BCS_ACCTGRP WHERE GROUP_CODE = :p_g AND STATUS = 'A'", [':p_g' => $v['GROUP_CODE']]))) {
        $errors['GROUP_CODE'] = "Please select an active group.";
    }
    if ($v['FORMAT_CODE'] !== '' && !eppCoaIn($v['FORMAT_CODE'], eppCoaOptions()['formats'])) {
        $errors['FORMAT_CODE'] = "Please select a listed format code.";
    }
    if (!in_array($v['STATUS'], ['A', 'N'], true)) {
        $errors['STATUS'] = "Please select the status.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $binds = [
        ':p_code'   => $v['SGROUP_CODE'],
        ':p_descr'  => $v['DESCR'],
        ':p_group'  => $v['GROUP_CODE'],
        ':p_format' => $v['FORMAT_CODE'],
        ':p_status' => $v['STATUS'],
        ':p_by'     => eppAcBy($empCode, $sizes['CHG_BY'] ?? 10),
    ];
    try {
        $changed = eppItemExec(
            $isNew
                ? "INSERT INTO BCS_ACCTSGRP (SGROUP_CODE, GROUP_CODE, DESCR, SH_DESCR, FORMAT_CODE, STATUS, CHG_ON, CHG_BY)
                   VALUES (:p_code, :p_group, :p_descr, :p_code, :p_format, :p_status, SYSDATE, :p_by)"
                : "UPDATE BCS_ACCTSGRP SET GROUP_CODE = :p_group, DESCR = :p_descr, FORMAT_CODE = :p_format,
                          STATUS = :p_status, CHG_ON = SYSDATE, CHG_BY = :p_by
                    WHERE SGROUP_CODE = :p_code",
            $binds
        );
    } catch (RuntimeException $e) {
        oci_rollback($sql___func___con);
        if ($isNew && $e->getCode() === 1) {
            apiResponse(false, "This sub-group code already exists.", null, 400, ['SGROUP_CODE' => "This sub-group code already exists."]);
        }
        throw $e;
    }
    if ($changed !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This sub-group no longer exists. Please reload.", null, 404);
    }
    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Sub-group added successfully." : "Sub-group updated successfully.", [
        'code'      => $v['SGROUP_CODE'],
        'subGroups' => eppCoaSubGroups(),
    ]);
} catch (Throwable $e) {
    eppAcFail($e, "saveAcctSubGroup", "Unable to save. Please try again.");
}
