<?php
/*
 * Adds or changes a row of an employee's salary structure (old employee_ad_sv.php?saveData).
 * Request: POST { emp, row: { id ('' = add), AD_CODE (add only), TYPE, AMOUNT, EFF_DATE, EXP_DATE } }
 *   add: the row of the same AD code whose period overlaps ends the day before (as before; only
 *        one that starts earlier, otherwise the dates are refused)
 *   change: a current / future row; its period may not overlap another row of the AD code
 *   Either way the row is un-authorized (N) until sent for authorization.
 * Response: the employee's data (as getSalary). Field errors come back in `errors` (400).
 */

require_once __DIR__ . "/salaryCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSalAccess($empCode, true);
    $employee = eppSalRequireEmployee($data['emp'] ?? '');
    $emp = $employee['code'];
    eppSalStopInProcess($emp);

    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    $id = eppVndRowId($row['id'] ?? '');
    $current = null;
    if ($id !== '') {
        $current = eppSalRow($emp, $id);
        if (!$current) {
            apiResponse(false, "This row no longer exists. Please reload.", null, 404);
        }
        if ($current['PAST'] === 'Y') {
            apiResponse(false, "A row that has already ended can't be changed.", null, 400);
        }
    }

    $sizes = eppVndSizes([EPP_SAL_TABLE])[EPP_SAL_TABLE] ?? [];
    $errors = [];
    if ($id === '') {
        $adCode = eppVndValue($errors, 'AD_CODE', 'Ad Code', $row['AD_CODE'] ?? null, $sizes['AD_CODE'] ?? null, 'select', true);
        eppVndInList($errors, 'AD_CODE', 'Ad Code', $adCode, eppSalAdCodes());
    } else {
        $adCode = $current['AD_CODE'];
    }
    $values = [
        'TYPE'     => eppVndValue($errors, 'TYPE', 'Type', $row['TYPE'] ?? null, null, 'select', true),
        'AMOUNT'   => eppVndValue($errors, 'AMOUNT', 'Amount', $row['AMOUNT'] ?? null, $sizes['AMOUNT'] ?? null, 'number', true),
        'EFF_DATE' => eppVndValue($errors, 'EFF_DATE', 'Effective From', $row['EFF_DATE'] ?? null, null, 'date', true),
        'EXP_DATE' => eppVndValue($errors, 'EXP_DATE', 'Effective To', $row['EXP_DATE'] ?? null, null, 'date', true),
    ];
    eppVndInList($errors, 'TYPE', 'Type', $values['TYPE'], eppVndFixed(EPP_SAL_TYPES));
    if ($values['EFF_DATE'] && $values['EXP_DATE'] && empty($errors['EFF_DATE']) && empty($errors['EXP_DATE'])
        && $values['EXP_DATE'] < $values['EFF_DATE']) {
        $errors['EXP_DATE'] = "Effective to can't be before effective from.";
    }
    eppVndStopOnErrors($errors);

    // The period against the AD code's other rows.
    $overlaps = eppSalOverlaps($emp, $adCode, $values['EFF_DATE'], $values['EXP_DATE'], $id);
    $endId = '';
    if ($overlaps) {
        $first = $overlaps[0];
        $range = eppSalShow($first['EFF_DATE']) . " to " . ($first['EXP_DATE'] !== '' ? eppSalShow($first['EXP_DATE']) : 'open');
        if ($id === '' && count($overlaps) === 1 && $first['EFF_DATE'] < $values['EFF_DATE']) {
            $endId = $first['ID']; // ends the day before the new row starts
        } else {
            apiResponse(false, "Please correct the highlighted fields.", null, 400, [
                'EFF_DATE' => "{$adCode} already has a row from {$range}; the periods can't overlap.",
            ]);
        }
    }

    if ($endId !== '') {
        $eb = [':p_from' => $values['EFF_DATE'], ':p_row_id' => $endId, ':p_chg_by' => mb_substr($empCode, 0, 10)];
        eppTaskExec(
            "UPDATE " . EPP_SAL_TABLE . " SET EXP_DATE = TO_DATE(:p_from, 'YYYY-MM-DD') - 1, CHG_ON = SYSDATE, CHG_BY = :p_chg_by
              WHERE ID = :p_row_id",
            $eb
        );
    }

    $binds = [];
    $sets = eppVndSetList($values, ['EFF_DATE' => 'date', 'EXP_DATE' => 'date', 'AMOUNT' => 'number'], $binds);
    $binds[':p_chg_by'] = mb_substr($empCode, 0, 10);
    if ($id !== '') {
        $binds[':p_row_id'] = $id;
        eppTaskExec(
            "UPDATE " . EPP_SAL_TABLE . " SET " . eppVndAssign($sets) . ", CONFIRMED = 'N', CONF_DATE = NULL,
                    CHG_ON = SYSDATE, CHG_BY = :p_chg_by
              WHERE ID = :p_row_id",
            $binds
        );
    } else {
        $binds += [':p_emp' => $emp, ':p_ad_code' => $adCode];
        eppTaskExec(
            "INSERT INTO " . EPP_SAL_TABLE . " (EMP_CODE, AD_CODE, " . implode(', ', array_keys($sets)) . ", CONFIRMED, CONF_DATE, CHG_ON, CHG_BY)
             VALUES (:p_emp, :p_ad_code, " . implode(', ', $sets) . ", 'N', NULL, SYSDATE, :p_chg_by)",
            $binds
        );
    }
    oci_commit($sql___func___con);

    $message = $id !== '' ? "Updated." : "Added.";
    if ($endId !== '') {
        $message .= " The earlier {$adCode} row now ends on " . eppSalShow(date('Y-m-d', strtotime($values['EFF_DATE'] . ' -1 day'))) . ".";
    }
    apiResponse(true, $message . " Send it for authorization when the structure is ready.", eppSalGet($employee));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveSalary: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
