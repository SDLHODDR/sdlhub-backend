<?php
/*
 * Unit of Measure / Packing: adds a row or changes one.
 * Request:  POST { screen: uom|packing, code (empty for a new one), values: {FIELD: text} }
 * Response: { code, rows }; field errors come back as errors: { FIELD: message }.
 *
 * The code is typed for a new row (unique) and fixed afterwards. Select values must be in
 * their (active) lists; a saved value no longer active may stay as it is.
 */

require_once __DIR__ . "/codeMasterCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $code = eppItemText($data['code'] ?? '');
    $isNew = $code === '';
    $current = $isNew ? null : (eppCmList($eppCm, $code)[0] ?? null);
    if (!$isNew && !$current) {
        apiResponse(false, "This {$eppCm['what']} no longer exists. Please reload.", null, 404);
    }

    $in = is_array($data['values'] ?? null) ? $data['values'] : [];
    $v = [];
    foreach (array_keys($eppCm['fields']) as $f) {
        $v[$f] = eppItemText($in[$f] ?? '');
    }
    if (!$isNew) {
        $v[$eppCm['key']] = $code;
    }

    /* ---------- checks ---------- */
    $sizes = eppItemSizes()[$eppCm['table']] ?? [];
    $options = eppCmOptions($eppCm);
    $errors = [];
    foreach ($eppCm['fields'] as $f => [$label, $type, $required, $optKey]) {
        $value = $v[$f];
        $name = mb_strtolower($label);
        if ($value === '') {
            if ($required) {
                $errors[$f] = ($type === 'select' ? "Please select the " : "Please enter the ") . "{$name}.";
            }
            continue;
        }
        if ($type === 'select') {
            $unchanged = $current && $current['values'][$f] === $value;
            if (!in_array($value, array_column($options[$optKey] ?? [], 'value'), true) && !$unchanged) {
                $errors[$f] = "Please select a valid {$name}.";
            }
        } elseif ($type === 'int' || $type === 'num') {
            $error = eppItemNumError($value, $sizes[$f] ?? null, $name, $type === 'int');
            if ($error !== '') {
                $errors[$f] = $error;
            }
        } elseif (!empty($sizes[$f]) && is_int($sizes[$f]) && mb_strlen($value) > $sizes[$f]) {
            $errors[$f] = ucfirst($name) . " can be at most {$sizes[$f]} characters.";
        }
    }
    $key = $eppCm['key'];
    if ($isNew && empty($errors[$key])) {
        if (!preg_match('/^[A-Z0-9][A-Z0-9_\/-]*$/', $v[$key])) {
            $errors[$key] = $eppCm['fields'][$key][0] . " can have only letters, digits, - _ and /";
        } elseif (eppCmList($eppCm, $v[$key])) {
            $errors[$key] = "This " . mb_strtolower($eppCm['fields'][$key][0]) . " already exists.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    $binds = [':p_code' => $v[$key], ':p_by' => eppItemBy($empCode, $eppCm['table'], 'CHG_BY')];
    $set = [];
    foreach ($eppCm['fields'] as $f => [, $type]) {
        if ($f === $key) {
            continue;
        }
        $b = ':p_' . strtolower($f);
        $binds[$b] = $v[$f] === '' ? null : $v[$f];
        $set[$f] = in_array($type, ['int', 'num'], true) ? eppItemNumSql($b) : $b;
    }
    $sql = $isNew
        ? "INSERT INTO {$eppCm['table']} ({$key}, " . implode(', ', array_keys($set)) . ", CHG_ON, CHG_BY)
           VALUES (:p_code, " . implode(', ', $set) . ", SYSDATE, :p_by)"
        : "UPDATE {$eppCm['table']} SET " . implode(', ', array_map(fn($c, $s) => "{$c} = {$s}", array_keys($set), $set)) . ",
                  CHG_ON = SYSDATE, CHG_BY = :p_by
            WHERE {$key} = :p_code";
    try {
        $changed = eppItemExec($sql, $binds);
    } catch (RuntimeException $e) {
        oci_rollback($sql___func___con);
        if ($isNew && $e->getCode() === 1) {
            $msg = "This " . mb_strtolower($eppCm['fields'][$key][0]) . " already exists.";
            apiResponse(false, $msg, null, 400, [$key => $msg]);
        }
        throw $e;
    }
    if ($changed !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This {$eppCm['what']} no longer exists. Please reload.", null, 404);
    }
    oci_commit($sql___func___con);

    apiResponse(true, ucfirst($eppCm['what']) . ($isNew ? " added successfully." : " updated successfully."), [
        'code' => $v[$key],
        'rows' => eppCmList($eppCm),
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveCodeMaster: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
