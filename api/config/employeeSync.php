<?php
/*
 * Keep an employee's name, mobile and email the same in every application.
 *
 * The same person is stored in five tables (all on one database, different schemas):
 *
 *   HRMSLIVE.HR_EMPLOYEE_INFO     HRMS master        FNAME, MNAME, LNAME, CELL, PER_EMAIL, COM_EMAIL
 *   EPPLIVE.BCS_EMPLOYEE          EPP / payroll      EMP_FNAME, EMP_MNAME, EMP_LNAME, MOBILE_NO, EMAIL_ID_PER, EMAIL_ID_OFF
 *   EPPLIVE.BCS_USERS             EPP login          NAME (40), MOBILE_NO
 *   SDLUSERS.SDL_USERS            SDL Hub login      NAME (100), MOBILE_NO
 *   TEAMSDL.SFM_EMPLOYEE_INFO     SFM (Team SDL)     FNAME, MNAME, LNAME, CELL, PER_EMAIL, COM_EMAIL
 *
 * Same columns the old HRMS kept in step (hradmin/employee_info_sv.php: HR_EMPLOYEE_INFO
 * -> HR_BCS_EMPLOYEE, HR_BCS_USERS; HR_SFM_EMPLOYEE_INFO on app access).
 *
 * Run it on the HRMS connection (db_hrms()): HRMSLIVE has the synonyms HR_BCS_EMPLOYEE,
 * HR_BCS_USERS, HR_SFM_EMPLOYEE_INFO and UPDATE rights on SDLUSERS.SDL_USERS.
 * It does not commit: the caller commits (or rolls back) all five tables together.
 */

/**
 * @param resource $conn     db_hrms() connection
 * @param string   $empCode
 * @param array    $changes  only the keys given are changed:
 *                           fname, mname, lname, mobile, per_email, com_email,
 *                           and m_status (marital status, EPP only)
 * @param string   $chgBy    employee code of the person making the change
 * @throws RuntimeException  on any database error (already logged)
 */
function syncEmployeeIdentity($conn, string $empCode, array $changes, string $chgBy): void
{
    $clean = [];
    foreach (['fname', 'mname', 'lname'] as $k) {
        if (array_key_exists($k, $changes)) {
            $clean[$k] = strtoupper(trim(preg_replace('/\s+/', ' ', (string)$changes[$k])));
        }
    }
    if (array_key_exists('mobile', $changes)) {
        $clean['mobile'] = trim((string)$changes['mobile']);
    }
    foreach (['per_email', 'com_email'] as $k) {
        if (array_key_exists($k, $changes)) {
            $clean[$k] = strtolower(trim((string)$changes[$k]));
        }
    }
    if (array_key_exists('m_status', $changes)) {
        $clean['m_status'] = trim((string)$changes['m_status']);
    }

    if (!$clean) {
        return;
    }

    $nameChanged = isset($clean['fname']) || isset($clean['mname']) || isset($clean['lname']);

    // column per table for each field
    $map = [
        'HR_EMPLOYEE_INFO'     => ['fname' => 'FNAME', 'mname' => 'MNAME', 'lname' => 'LNAME',
                                   'mobile' => 'CELL', 'per_email' => 'PER_EMAIL', 'com_email' => 'COM_EMAIL'],
        'HR_BCS_EMPLOYEE'      => ['fname' => 'EMP_FNAME', 'mname' => 'EMP_MNAME', 'lname' => 'EMP_LNAME',
                                   'mobile' => 'MOBILE_NO', 'per_email' => 'EMAIL_ID_PER', 'com_email' => 'EMAIL_ID_OFF',
                                   'm_status' => 'M_STATUS'],
        'HR_SFM_EMPLOYEE_INFO' => ['fname' => 'FNAME', 'mname' => 'MNAME', 'lname' => 'LNAME',
                                   'mobile' => 'CELL', 'per_email' => 'PER_EMAIL', 'com_email' => 'COM_EMAIL'],
    ];

    // HRMS first: the login names below are built from it.
    foreach ($map as $table => $cols) {
        $set = [];
        $binds = [':emp_code' => $empCode, ':chg_by' => $chgBy];
        foreach ($cols as $field => $col) {
            if (array_key_exists($field, $clean)) {
                $set[] = "{$col} = :{$field}";
                $binds[":{$field}"] = $clean[$field];
            }
        }
        if (!$set) {
            continue;
        }
        $set[] = "CHG_ON = SYSDATE";
        $set[] = "CHG_BY = :chg_by";
        employeeSyncExec($conn, "UPDATE {$table} SET " . implode(", ", $set) . " WHERE EMP_CODE = :emp_code", $binds);
        // SFM has a row only for employees given SFM access: 0 rows there is fine.
    }

    // Logins: full name from the HRMS master (now updated), mobile as given.
    $fullName = "UPPER(TRIM(REGEXP_REPLACE(FNAME || ' ' || MNAME || ' ' || LNAME, ' +', ' ')))";

    $eppSet = [];
    $sdlSet = [];
    $binds = [':emp_code' => $empCode, ':chg_by' => $chgBy];
    if ($nameChanged) {
        $eppSet[] = "NAME = (SELECT SUBSTR({$fullName}, 1, 40) FROM HR_EMPLOYEE_INFO WHERE EMP_CODE = :emp_code)";
        $sdlSet[] = "NAME = (SELECT SUBSTR({$fullName}, 1, 100) FROM HR_EMPLOYEE_INFO WHERE EMP_CODE = :emp_code)";
    }
    if (array_key_exists('mobile', $clean)) {
        $eppSet[] = "MOBILE_NO = :mobile";
        $sdlSet[] = "MOBILE_NO = :mobile";
        $binds[':mobile'] = $clean['mobile'];
    }
    if ($eppSet) {
        employeeSyncExec($conn, "UPDATE HR_BCS_USERS SET " . implode(", ", $eppSet)
            . ", CHG_DATE = SYSDATE, CHG_USER = :chg_by WHERE EMP_CODE = :emp_code", $binds);
        employeeSyncExec($conn, "UPDATE SDLUSERS.SDL_USERS SET " . implode(", ", $sdlSet)
            . ", CHG_ON = SYSDATE, CHG_BY = :chg_by WHERE EMP_CODE = :emp_code", $binds);
    }
}

/* Execute without committing; throw (after logging) on error. */
function employeeSyncExec($conn, string $sql, array $binds): void
{
    $stmt = oci_parse($conn, $sql);
    if (!$stmt) {
        $e = oci_error($conn);
        logOracleError($e, $sql);
        throw new RuntimeException($e['message'] ?? 'Could not prepare the employee sync.');
    }
    foreach ($binds as $name => &$value) {
        if (strpos($sql, $name) !== false) {
            oci_bind_by_name($stmt, $name, $value, 4000);
        }
    }
    unset($value);
    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $e = oci_error($stmt);
        logOracleError($e, $sql);
        oci_free_statement($stmt);
        throw new RuntimeException($e['message'] ?? 'Could not update the employee in all applications.');
    }
    oci_free_statement($stmt);
}
