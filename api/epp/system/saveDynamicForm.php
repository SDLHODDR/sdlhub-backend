<?php
/*
 * Dynamic Form: changes a row or adds one.
 *   POST { table, key: {KEYCOL: value}, changes: {COL: {old, new}} }  change a row (eppDeSaveRow:
 *        by its key, only if it still holds the old values; logged per column)
 *   POST { table, values: {COL: value} }                               add a row
 * Response: { row: {COL: text} } the row as saved; field errors as errors: {COL: message}.
 *
 * A new row: each column the table allows (not password / OTP, not LOB or other types) may be
 * given; an empty one is left out, so the column's default (or NULL) applies. NOT NULL columns
 * without a default are needed. The key must be new. Each value given is logged in
 * BCS_INLINE_LOG (old value empty) with the new row's key, in the same transaction.
 */

require_once __DIR__ . "/dynamicFormCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$q = eppDfQuery($data['table'] ?? '');

if (!array_key_exists('values', $data)) {
    eppDeSaveRow(
        $q,
        is_array($data['key'] ?? null) ? $data['key'] : [],
        is_array($data['changes'] ?? null) ? $data['changes'] : []
    );
}

$values = is_array($data['values'] ?? null) ? $data['values'] : [];

try {
    // 1. What can be given, and is the key new? (read only)
    eppDeReadOnly();
    $meta = eppDfMeta($q);
    if (!$meta['editable']) {
        eppDeEnd();
        apiResponse(false, $meta['reason'], null, 400);
    }
    $cols = array_column($meta['columns'], null, 'name');

    $errors = [];
    foreach ($values as $name => $value) {
        $col = $cols[(string)$name] ?? null;
        if ((!$col || !$col['insertable']) && trim((string)$value) !== '') {
            $errors[(string)$name] = "{$name} can't be given here.";
        }
    }
    $names = [];
    $sqls = [];
    $binds = [];
    $log = [];
    $n = 0;
    foreach ($meta['columns'] as $col) {
        if (!$col['insertable']) {
            continue;
        }
        $value = trim((string)($values[$col['name']] ?? ''));
        if ($value === '') {
            if ($col['required']) {
                $errors[$col['name']] = "{$col['name']} can't be empty.";
            }
            continue;
        }
        [$sql, $err] = eppDeValueSql($col, $value, ":v{$n}");
        if ($err !== '') {
            $errors[$col['name']] = $err;
            continue;
        }
        $names[] = '"' . $col['name'] . '"';
        $sqls[] = $sql;
        $binds[":v{$n}"] = eppDeBindValue($col, $value);
        $log[] = [$col['name'], '', $value];
        $n++;
    }
    [$keyWhere, $keyBinds, $keyText] = $errors ? [null, null, ''] : eppDfKeyWhere($meta, $values);
    if (!$errors && $keyWhere === null) {
        $errors[$keyText] = "{$keyText} can't be empty.";
    }
    if ($errors) {
        eppDeEnd();
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    $taken = (int)(eppDeFetch('SELECT COUNT(*) AS N FROM "' . $q['table'] . '" WHERE ' . $keyWhere, $keyBinds)[0]['N'] ?? 0);
    eppDeEnd();
    if ($taken > 0) {
        $first = $meta['keys'][0];
        apiResponse(false, "A row with this key ({$keyText}) is already in {$q['table']}.", null, 409, [$first => "A row with this key is already there."]);
    }

    // 2. Add and log, in one transaction.
    oci_rollback($sql___func___con);
    $stmt = oci_parse(
        $sql___func___con,
        'INSERT INTO "' . $q['table'] . '" (' . implode(', ', $names) . ') VALUES (' . implode(', ', $sqls) . ')'
    );
    foreach ($binds as $b => $v) {
        $binds[$b] = (string)$v;
        oci_bind_by_name($stmt, $b, $binds[$b]);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $msg = eppDeOraMessage($stmt);
        oci_free_statement($stmt);
        oci_rollback($sql___func___con);
        apiResponse(false, "Not saved: {$msg}", null, 400);
    }
    oci_free_statement($stmt);
    eppDeLog($q['table'], $keyText, $log);
    oci_commit($sql___func___con);

    // 3. The row as saved (a trigger may have filled other columns).
    eppDeReadOnly();
    $row = eppDeFetch('SELECT ' . eppDfSelect($meta) . ' FROM "' . $q['table'] . '" WHERE ' . $keyWhere, $keyBinds)[0] ?? null;
    eppDeEnd();

    apiResponse(true, "Row added to {$q['table']}.", ['row' => $row]);
} catch (EppDeError $e) {
    oci_rollback($sql___func___con);
    apiResponse(false, $e->getMessage(), null, 400);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveDynamicForm: " . $e->getMessage());
    apiResponse(false, "Unable to save. Nothing was changed.", null, 500);
}
