<?php
/*
 * Tax Authority: adds an authority, or changes one.
 * Request:  POST { code (empty for a new one), values: { TAUTH_CODE, TAUTH_NAME, ... } }
 * Response: { authority, authorities }; field errors come back as errors: { FIELD: message }.
 *
 * - The code is typed for a new authority and must not exist yet; it can't be changed later.
 * - Select values must be in their (active) lists; a saved value that is no longer active
 *   may stay as it is.
 * - Credit period and pin: digits only.
 */

require_once __DIR__ . "/taxAuthorityCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $isNew = $code === '';
    $current = $isNew ? null : eppTaGet($code);
    if (!$isNew && !$current) {
        apiResponse(false, "This tax authority no longer exists. Please reload.", null, 404);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [];
    foreach (array_keys(EPP_TA_FIELDS) as $f) {
        $v[$f] = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', (string)($in[$f] ?? ''))));
    }
    if (!$isNew) {
        $v['TAUTH_CODE'] = $code; // fixed once saved
    }

    /* ---------- checks ---------- */
    $sizes = eppTaSizes();
    $options = eppTaOptions();
    $options['cctr'] = eppTaCctrs($v['ACCT_CODE_AP']);
    $errors = [];

    foreach (EPP_TA_FIELDS as $f => [$label, $type, $required, $optKey]) {
        $value = $v[$f];
        $name = mb_strtolower($label);
        if ($value === '') {
            if ($required) {
                $errors[$f] = ($type === 'select' ? "Please select the " : "Please enter the ") . "{$name}.";
            }
            continue;
        }
        if ($type === 'select') {
            $allowed = array_column($options[$optKey] ?? [], 'value');
            $unchanged = $current && $current['values'][$f] === $value
                && ($f !== 'CCTR_CODE_AP' || $current['values']['ACCT_CODE_AP'] === $v['ACCT_CODE_AP']);
            if (!in_array($value, $allowed, true) && !$unchanged) {
                $errors[$f] = "Please select a valid {$name}.";
            }
            continue;
        }
        if (($type === 'number' || $type === 'pin') && !ctype_digit($value)) {
            $errors[$f] = ucfirst($name) . " can have digits only.";
            continue;
        }
        if (!empty($sizes[$f]) && mb_strlen($value) > $sizes[$f]) {
            $errors[$f] = ucfirst($name) . ($type === 'number' ? " can have at most {$sizes[$f]} digits." : " can be at most {$sizes[$f]} characters.");
        }
    }

    if ($isNew && empty($errors['TAUTH_CODE'])) {
        if (!preg_match('/^[A-Z0-9][A-Z0-9 _.\/&-]*$/', $v['TAUTH_CODE'])) {
            $errors['TAUTH_CODE'] = "Code can have only letters, digits, spaces and - _ . / &";
        } elseif (eppTaGet($v['TAUTH_CODE'])) {
            $errors['TAUTH_CODE'] = "This code already exists.";
        }
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    $binds = [':p_code' => $v['TAUTH_CODE'], ':p_chg_by' => mb_substr($empCode, 0, $sizes['CHG_BY'] ?? 10)];
    $cols = [];
    foreach (array_keys(EPP_TA_FIELDS) as $f) {
        if ($f === 'TAUTH_CODE') {
            continue;
        }
        $cols[] = $f;
        $binds[':p_' . strtolower($f)] = $v[$f] === '' ? null : $v[$f];
    }

    if ($isNew) {
        $sql = "INSERT INTO BCS_TAX_AUTHORITY (TAUTH_CODE, " . implode(', ', $cols) . ", STATUS, CHG_ON, CHG_BY)
                VALUES (:p_code, " . implode(', ', array_map(fn($c) => ':p_' . strtolower($c), $cols)) . ", 'A', SYSDATE, :p_chg_by)";
    } else {
        $sql = "UPDATE BCS_TAX_AUTHORITY
                   SET " . implode(', ', array_map(fn($c) => "{$c} = :p_" . strtolower($c), $cols)) . ",
                       STATUS = 'A', CHG_ON = SYSDATE, CHG_BY = :p_chg_by
                 WHERE TAUTH_CODE = :p_code";
    }

    try {
        $changed = eppTaExec($sql, $binds);
    } catch (RuntimeException $e) {
        oci_rollback($sql___func___con);
        if ($isNew && $e->getCode() === 1) { // ORA-00001: added by someone else meanwhile
            apiResponse(false, "This code already exists.", null, 400, ['TAUTH_CODE' => "This code already exists."]);
        }
        throw $e;
    }
    if ($changed !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This tax authority no longer exists. Please reload.", null, 404);
    }

    oci_commit($sql___func___con);

    apiResponse(true, $isNew ? "Tax authority added successfully." : "Tax authority updated successfully.", [
        'authority'   => eppTaGet($v['TAUTH_CODE']),
        'authorities' => eppTaList(),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveTaxAuthority: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
