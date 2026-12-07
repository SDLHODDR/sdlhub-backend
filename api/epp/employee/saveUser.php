<?php
/*
 * Saves an employee's user and access (old users_sv.php).
 *
 * Request: POST { code (employee code; '' = a new login typed in, employee code = login id), row: { CODE (login id, new users only), PASSWD_FREQ,
 *                 STATUS (Y / N), sites, profiles, depts, payroll, attendance, fy: [values] } }
 *   new user: name from GET_EMP_NAME, first password = the employee code (the old EPP's
 *             encoding, which its login checks), as before
 *   existing: login id unchanged; a user without a password gets the first password, as before
 *   access: rows added / removed to match; each change logged in BCS_USER_LOG
 * Response: the user, reloaded.
 */

require_once __DIR__ . "/userCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppUsrAccess($empCode);
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    // No employee picked: a new login entered by hand; its employee code is the login id (as the old page).
    $typed = $code === '';
    if ($typed) {
        $code = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string)($row['CODE'] ?? ''))));
        if ($code === '') {
            apiResponse(false, "Please correct the highlighted fields.", null, 400, ['CODE' => "Please enter the login id."]);
        }
    }
    $current = eppUsrGet($code);
    if ($typed && $current && !$current['isNew']) {
        apiResponse(false, "Please correct the highlighted fields.", null, 400, ['CODE' => "{$code} already has a login. Select it from the list to change it."]);
    }
    if (!$current && $typed) {
        // Not an employee: a login of its own (e.g. a common login), as the old page allowed.
        $current = ['code' => $code, 'isNew' => true, 'basic' => ['PASSWD_FREQ' => '']];
        foreach (array_keys(EPP_USR_ACCESS) as $key) {
            $current['basic'][$key] = [];
        }
    }
    if (!$current) {
        apiResponse(false, "Employee not found. Please reload.", null, 404);
    }
    $sizes = eppVndSizes(['BCS_USERS'])['BCS_USERS'] ?? [];
    $options = eppUsrOptions();
    $errors = [];

    $freq = eppVndValue($errors, 'PASSWD_FREQ', 'Password Frequency', $row['PASSWD_FREQ'] ?? null, null, 'select', true);
    eppVndInList($errors, 'PASSWD_FREQ', 'Password Frequency', $freq, $options['frequencies'], $current['basic']['PASSWD_FREQ'] ?: null);
    $status = ($row['STATUS'] ?? '') === 'Y' ? 'A' : 'N';

    $login = null;
    if ($current['isNew']) {
        $login = eppVndValue($errors, 'CODE', 'Login Id', $row['CODE'] ?? null, $sizes['CODE'] ?? 10, 'text', true);
        if ($login !== null && !isset($errors['CODE'])) {
            if (!preg_match('/^[A-Z0-9_.\-]+$/', $login)) {
                $errors['CODE'] = "Login id can have letters, digits, . - _ only.";
            } elseif (!empty(multiRec("SELECT 1 AS X FROM BCS_USERS WHERE TRIM(CODE) = :p_login", [':p_login' => $login]))) {
                $errors['CODE'] = "Login id {$login} is already used.";
            }
        }
    }

    // The ticked access, checked against the lists (values already given are kept).
    $wanted = [];
    foreach (EPP_USR_ACCESS as $key => [, , , $listKey, $label]) {
        $allowed = array_flip(array_merge(array_column($options[$listKey], 'value'), $current['basic'][$key]));
        $wanted[$key] = [];
        foreach (is_array($row[$key] ?? null) ? $row[$key] : [] as $value) {
            $value = trim((string)$value);
            if ($value === '') {
                continue;
            }
            if (!isset($allowed[$value])) {
                $errors[$key] = "Please select valid values for " . strtolower($label) . ".";
                break;
            }
            $wanted[$key][$value] = true;
        }
        $wanted[$key] = array_keys($wanted[$key]);
    }
    eppVndStopOnErrors($errors);

    $by = mb_substr($empCode, 0, 10);
    if ($current['isNew']) {
        $b = [
            ':p_code' => $code, ':p_login' => $login, ':p_pwd' => eppUsrEncode($code),
            ':p_freq' => $freq, ':p_status' => $status, ':p_chg_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_USERS (EMP_CODE, NAME, CODE, PASS_WD, PASSWD_FREQ, STATUS, LAST_PWD_CHGDATE, CHG_DATE, CHG_USER)
             VALUES (:p_code, GET_EMP_NAME(:p_code), :p_login, :p_pwd, :p_freq, :p_status, SYSDATE, SYSDATE, :p_chg_by)",
            $b
        );
    } else {
        $b = [':p_code' => $code, ':p_freq' => $freq, ':p_status' => $status, ':p_chg_by' => $by];
        eppTaskExec(
            "UPDATE BCS_USERS SET NAME = NVL(GET_EMP_NAME(:p_code), NAME), PASSWD_FREQ = :p_freq, STATUS = :p_status,
                    CHG_DATE = SYSDATE, CHG_USER = :p_chg_by
              WHERE EMP_CODE = :p_code",
            $b
        );
        $b = [':p_code' => $code, ':p_pwd' => eppUsrEncode($code)];
        eppTaskExec("UPDATE BCS_USERS SET PASS_WD = :p_pwd WHERE EMP_CODE = :p_code AND PASS_WD IS NULL", $b);
    }

    // Access: add / remove to match, logging each change.
    foreach (EPP_USR_ACCESS as $key => [$table, $empCol, $col]) {
        $had = $current['basic'][$key];
        foreach (array_diff($wanted[$key], $had) as $value) {
            $b = [':p_code' => $code, ':p_val' => $value, ':p_chg_by' => $by];
            eppTaskExec("INSERT INTO {$table} ({$empCol}, {$col}, CHG_ON, CHG_BY) VALUES (:p_code, :p_val, SYSDATE, :p_chg_by)", $b);
            $b = [':p_code' => $code, ':p_key' => $table, ':p_val' => $value, ':p_chg_by' => $by];
            eppTaskExec(
                "INSERT INTO BCS_USER_LOG (USER_ID, KEY, VAL, ACTION, CHG_ON, CHG_BY) VALUES (:p_code, :p_key, :p_val, 'A', SYSDATE, :p_chg_by)",
                $b
            );
        }
        foreach (array_diff($had, $wanted[$key]) as $value) {
            $b = [':p_code' => $code, ':p_val' => $value];
            eppTaskExec("DELETE FROM {$table} WHERE TRIM({$empCol}) = :p_code AND TO_CHAR({$col}) = :p_val", $b);
            $b = [':p_code' => $code, ':p_key' => $table, ':p_val' => $value, ':p_chg_by' => $by];
            eppTaskExec(
                "INSERT INTO BCS_USER_LOG (USER_ID, KEY, VAL, ACTION, CHG_ON, CHG_BY) VALUES (:p_code, :p_key, :p_val, 'D', SYSDATE, :p_chg_by)",
                $b
            );
        }
    }
    oci_commit($sql___func___con);

    apiResponse(true, $current['isNew'] ? "User created. The first password is the employee code." : "Saved.", eppUsrGet($code));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveUser: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
