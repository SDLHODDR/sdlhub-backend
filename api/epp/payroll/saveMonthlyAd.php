<?php
/*
 * Adds or changes a monthly AD row (old emp_month_ad_sv.php?saveData).
 * Request: POST { emp, row: { id ('' = add), AD_CODE, MONTH_CODE, TYPE, AMOUNT } }
 * The row covers the period's dates (EFF_DATE / EXP_DATE from BCS_PERIOD) and is un-authorized
 * (N) until sent for authorization. One row per AD code and period.
 * Response: the employee's data (as getMonthlyAd). Field errors come back in `errors` (400).
 */

require_once __DIR__ . "/monthlyAdCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppMoaAccess($empCode, true);
    $employee = eppMoaRequireEmployee($data['emp'] ?? '');
    $emp = $employee['code'];
    eppMoaStopInProcess($emp);

    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    $id = eppVndRowId($row['id'] ?? '');
    $current = null;
    if ($id !== '' && !($current = eppMoaRow($emp, $id))) {
        apiResponse(false, "This row no longer exists. Please reload.", null, 404);
    }

    $sizes = eppVndSizes([EPP_MOA_TABLE])[EPP_MOA_TABLE] ?? [];
    $errors = [];
    $values = [
        'AD_CODE'    => eppVndValue($errors, 'AD_CODE', 'Ad Code', $row['AD_CODE'] ?? null, $sizes['AD_CODE'] ?? null, 'select', true),
        'MONTH_CODE' => eppVndValue($errors, 'MONTH_CODE', 'Period Code', $row['MONTH_CODE'] ?? null, $sizes['MONTH_CODE'] ?? null, 'select', true),
        'TYPE'       => eppVndValue($errors, 'TYPE', 'Type', $row['TYPE'] ?? null, null, 'select', true),
        'AMOUNT'     => eppVndValue($errors, 'AMOUNT', 'Amount', $row['AMOUNT'] ?? null, $sizes['AMOUNT'] ?? null, 'number', true),
    ];
    eppVndInList($errors, 'AD_CODE', 'Ad Code', $values['AD_CODE'],
        eppVndOpts(multiRec("SELECT TRIM(AD_CODE) AS V FROM BCS_ALLW_DEDN WHERE STATUS = 'A'") ?: []), $current['AD_CODE'] ?? null);
    eppVndInList($errors, 'MONTH_CODE', 'Period Code', $values['MONTH_CODE'], eppMoaPeriods(), $current['MONTH_CODE'] ?? null);
    eppVndInList($errors, 'TYPE', 'Type', $values['TYPE'], eppVndFixed(EPP_MOA_TYPES));
    if (!$errors && multiRec(
        "SELECT 1 AS OK FROM " . EPP_MOA_TABLE . "
          WHERE TRIM(EMP_CODE) = :p_emp AND TRIM(AD_CODE) = :p_ad AND TRIM(MONTH_CODE) = :p_prd AND TO_CHAR(ID) <> :p_skip AND ROWNUM = 1",
        [':p_emp' => $emp, ':p_ad' => $values['AD_CODE'], ':p_prd' => $values['MONTH_CODE'], ':p_skip' => $id === '' ? '-' : $id]
    )) {
        $errors['MONTH_CODE'] = "{$values['AD_CODE']} is already there for period {$values['MONTH_CODE']}. Edit that row instead.";
    }
    eppVndStopOnErrors($errors);

    $period = multiRec("SELECT 1 AS OK FROM BCS_PERIOD WHERE TRIM(CODE) = :p_prd", [':p_prd' => $values['MONTH_CODE']]);
    if (!$period) {
        eppVndStopOnErrors(['MONTH_CODE' => "Please select a valid period code."]);
    }

    $binds = [
        ':p_ad' => $values['AD_CODE'], ':p_prd' => $values['MONTH_CODE'], ':p_type' => $values['TYPE'],
        ':p_amt' => $values['AMOUNT'], ':p_by' => mb_substr($empCode, 0, 10),
    ];
    $dates = "EFF_DATE = (SELECT MIN(FR_DATE) FROM BCS_PERIOD WHERE TRIM(CODE) = :p_prd),
              EXP_DATE = (SELECT MIN(TO_DATE) FROM BCS_PERIOD WHERE TRIM(CODE) = :p_prd)";
    if ($id !== '') {
        $binds[':p_id'] = $id;
        eppTaskExec(
            "UPDATE " . EPP_MOA_TABLE . " SET AD_CODE = :p_ad, MONTH_CODE = :p_prd, TYPE = :p_type, AMOUNT = TO_NUMBER(:p_amt), {$dates},
                    STATUS = 'N', CONFIRMED = 'N', CONF_DATE = NULL, CONF_BY = NULL, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = :p_id",
            $binds
        );
    } else {
        $binds[':p_emp'] = $emp;
        eppTaskExec(
            "INSERT INTO " . EPP_MOA_TABLE . " (EMP_CODE, AD_CODE, AMOUNT, MONTH_CODE, EFF_DATE, EXP_DATE, TYPE, CHG_ON, CHG_BY, STATUS)
             SELECT :p_emp, :p_ad, TO_NUMBER(:p_amt), :p_prd, MIN(FR_DATE), MIN(TO_DATE), :p_type, SYSDATE, :p_by, 'N'
               FROM BCS_PERIOD WHERE TRIM(CODE) = :p_prd",
            $binds
        );
    }
    oci_commit($sql___func___con);

    apiResponse(true, ($id !== '' ? "Updated." : "Added.") . " Send it for authorization when ready.", eppMoaGet($employee));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveMonthlyAd: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
