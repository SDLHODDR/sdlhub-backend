<?php
/*
 * Saves a code of a Terms page (old purchase_terms_sv.php, ...).
 * Request: POST { kind, code ('' = new), row: the form fields (+ the code column when new) }
 *   new: the code as entered (unique); then fixed (autoKey pages: the new row's ID)
 *   the page's task is raised (or refreshed), as the old page (purchase terms); the status is
 *   the one chosen on the form, or the page's fixed one (delivery terms: Active), as before
 *   (the old pages had no pending step)
 * Response: { term (reloaded), terms (picker list) }
 */

require_once __DIR__ . "/termsCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $kind = strtolower(trim((string)($data['kind'] ?? '')));
    $cfg = eppTermConfig($kind);
    eppTermAccess($cfg, $empCode, true);
    ['table' => $t, 'key' => $k] = $cfg;
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    $current = $code !== '' ? eppTermGet($cfg, $kind, $code) : null;
    if ($code !== '' && !$current) {
        apiResponse(false, "This code no longer exists. Please reload.", null, 404);
    }
    $sizes = eppVndSizes([$t])[$t] ?? [];
    $options = eppTermOptions($cfg);
    $errors = [];

    $newCode = null;
    if (!$current && empty($cfg['autoKey'])) {
        $newCode = eppVndValue($errors, $k, $cfg['codeLabel'], $row[$k] ?? null, $sizes[$k] ?? null, 'text', true);
        if ($newCode !== null && !isset($errors[$k])) {
            if (!preg_match('/^[A-Z0-9_\-\/.]+$/', $newCode)) {
                $errors[$k] = "{$cfg['codeLabel']} can have letters, digits, - _ / . only.";
            } elseif (!empty(multiRec("SELECT 1 AS X FROM {$t} WHERE {$k} = :p_code", [':p_code' => $newCode]))) {
                $errors[$k] = "{$cfg['codeLabel']} {$newCode} already exists.";
            }
        }
    }

    $values = [];
    $types = [];
    foreach ($cfg['fields'] as $col => [$label, $type, $required, $listKey]) {
        $valueType = $type === 'textarea' ? 'text' : $type;
        $values[$col] = eppVndValue($errors, $col, $label, $row[$col] ?? null, $sizes[$col] ?? null, $valueType, $required);
        $types[$col] = $valueType;
        if ($listKey && isset($options[$listKey])) {
            eppVndInList($errors, $col, $label, $values[$col], $options[$listKey], ($current['basic'][$col] ?? '') ?: null);
        }
    }
    // Cost centres: of the chosen account.
    foreach ($cfg['cctr'] ?? [] as $acct => [$cctr]) {
        if (empty($values[$acct])) {
            $values[$cctr] = null;
            continue;
        }
        $kept = ($current['basic'][$acct] ?? '') === $values[$acct] ? (($current['basic'][$cctr] ?? '') ?: null) : null;
        eppVndInList($errors, $cctr, $cfg['fields'][$cctr][0], $values[$cctr], eppVndCctrs((string)$values[$acct]), $kept);
    }
    eppVndStopOnErrors($errors);

    $binds = [];
    $sets = eppVndSetList($values, $types, $binds);
    foreach ($cfg['always'] as $col => $value) { // fixed values on every save (bound like the fields)
        $sets[$col] = ':p_' . strtolower($col);
        $binds[$sets[$col]] = $value;
    }
    // Who / when changed, where the table keeps it.
    if (eppTermHasCol($cfg, 'CHG_ON')) {
        $sets['CHG_ON'] = 'SYSDATE';
        $sets['CHG_BY'] = ':p_chg_by';
        $binds[':p_chg_by'] = mb_substr($empCode, 0, 10);
    }
    if ($current) {
        $binds[':p_key_code'] = $code;
        eppTaskExec("UPDATE {$t} SET " . eppVndAssign($sets) . " WHERE {$k} = :p_key_code", $binds);
    } elseif (!empty($cfg['autoKey'])) {
        $binds[':p_new_key'] = '';
        eppTaskExec(
            "INSERT INTO {$t} (" . implode(', ', array_keys($sets)) . ") VALUES (" . implode(', ', $sets) . ")
             RETURNING TO_CHAR({$k}) INTO :p_new_key",
            $binds,
            [':p_new_key']
        );
        $code = trim((string)$binds[':p_new_key']);
        if ($code === '') {
            throw new RuntimeException("{$t} insert returned no key");
        }
    } else {
        $code = $newCode;
        $binds[':p_key_code'] = $code;
        $extraCols = '';
        $extraVals = '';
        foreach ($cfg['insertExtra'] as $col => $value) {
            $binds[':p_x_' . strtolower($col)] = $value === '@code' ? $code : $value;
            $extraCols .= ", {$col}";
            $extraVals .= ", :p_x_" . strtolower($col);
        }
        eppTaskExec(
            "INSERT INTO {$t} ({$k}, " . implode(', ', array_keys($sets)) . "{$extraCols})
             VALUES (:p_key_code, " . implode(', ', $sets) . "{$extraVals})",
            $binds
        );
    }
    if ($cfg['task'] !== '') {
        eppTaskRaise($cfg['task'], $code, (string)($values[$cfg['nameCol']] ?? $code), $empCode);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Saved.", ['term' => eppTermGet($cfg, $kind, $code), 'terms' => eppTermList($cfg)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveTerm: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
