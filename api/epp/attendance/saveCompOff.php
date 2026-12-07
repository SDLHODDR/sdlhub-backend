<?php
/*
 * Credit Comp Off: add or change one comp off (unauthorized).
 * Request:  POST { id ('' = new), emp, date (ISO), days (0.5|1|1.5), remarks }
 * Response: {employee, rows, employees, saved: id}; field errors in errors.
 * The employee can have one comp off per date.
 */

require_once __DIR__ . "/compOffCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppAttAccess($empCode, 'compoff');

$id = trim((string)($data['id'] ?? ''));
$date = eppAttDate($data['date'] ?? '');
$days = trim((string)($data['days'] ?? ''));
$remarks = trim(preg_replace('/\s+/u', ' ', (string)($data['remarks'] ?? '')));
if ($id !== '' && !ctype_digit($id)) {
    apiResponse(false, "Invalid request.", null, 400);
}
$employee = eppAttEmployee($empCode, trim((string)($data['emp'] ?? '')));
if (!$employee) {
    apiResponse(false, "Please select an employee paid at one of your sites.", null, 400, ['emp' => "Please select the employee."]);
}

$errors = [];
if ($date === '') {
    $errors['date'] = "Please select the date.";
}
if (!in_array($days, EPP_ATT_CO_DAYS, true)) {
    $errors['days'] = "Please select the days.";
}
if (mb_strlen($remarks) > 40) {
    $errors['remarks'] = "Remarks can be at most 40 characters.";
}
if ($errors) {
    apiResponse(false, reset($errors), null, 400, $errors);
}

$by = mb_substr(mb_strtoupper($empCode), 0, 10);
try {
    if ($id !== '') {
        eppCoLockOpen($id, $employee['code']);
    }
    $dup = multiRec(
        "SELECT ID FROM BCS_ATTD_COMPOFF WHERE EMP_CODE = :p_emp AND CO_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD')
            AND (:p_id IS NULL OR ID <> TO_NUMBER(:p_id)) AND ROWNUM = 1",
        [':p_emp' => $employee['code'], ':p_dt' => $date, ':p_id' => $id]
    );
    if (!empty($dup)) {
        $msg = "Comp off for this date already exists for the employee.";
        eppAttFail($msg, ['date' => $msg]);
    }

    $b = [':p_dt' => $date, ':p_days' => $days, ':p_rem' => $remarks === '' ? null : $remarks];
    if ($id !== '') {
        $b[':p_id'] = $id;
        eppItemExec(
            "UPDATE BCS_ATTD_COMPOFF SET CO_DATE = TO_DATE(:p_dt, 'YYYY-MM-DD'), NO_DAYS = " . eppItemNumSql(':p_days') . ", REMARKS = :p_rem
              WHERE ID = TO_NUMBER(:p_id) AND STATUS = 'N'",
            $b
        );
        $saved = $id;
    } else {
        $b += [':p_emp' => $employee['code'], ':p_by' => $by, ':p_new' => ''];
        $stmt = oci_parse(
            $sql___func___con,
            "INSERT INTO BCS_ATTD_COMPOFF (EMP_CODE, CO_DATE, NO_DAYS, REMARKS, STATUS, CHG_ON, CHG_BY)
             VALUES (:p_emp, TO_DATE(:p_dt, 'YYYY-MM-DD'), " . eppItemNumSql(':p_days') . ", :p_rem, 'N', SYSDATE, :p_by)
             RETURNING ID INTO :p_new"
        );
        foreach ($b as $k => $v) {
            oci_bind_by_name($stmt, $k, $b[$k], $k === ':p_new' ? 20 : -1);
        }
        if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
            $err = oci_error($stmt)['message'] ?? 'insert failed';
            oci_free_statement($stmt);
            throw new RuntimeException($err);
        }
        oci_free_statement($stmt);
        $saved = (string)$b[':p_new'];
    }
    oci_commit($sql___func___con);

    apiResponse(true, $id !== '' ? "Comp off updated." : "Comp off saved.", eppCoEmployeeData($empCode, $employee) + ['saved' => $saved]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveCompOff: " . $e->getMessage());
    apiResponse(false, "Unable to save the comp off. Nothing was changed.", null, 500);
}
