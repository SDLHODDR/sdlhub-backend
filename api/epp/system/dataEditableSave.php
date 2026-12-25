<?php
/*
 * Saves changes to one row of a query's table (Editable, Dynamic Form): eppDeSaveRow().
 * Stops with the API response (never returns).
 *
 * In one transaction: the row must still be in the query's result (checked read only first),
 * still hold the old values (else nothing is saved: "changed meanwhile"), each column is
 * checked against its type and size, the change is logged in BCS_INLINE_LOG per column with
 * the row's key (ROW_KEY when the column exists, else with the column name in FLD_NAME).
 *   $q        eppDeParse's result
 *   $keyIn    {KEYCOL: value} the row's key as the page showed it
 *   $changes  {COL: {old, new}} old = the value as the page showed it
 */

require_once __DIR__ . "/dataEditableCommon.php";

/**
 * Logs changed columns in BCS_INLINE_LOG, in the caller's transaction (not committed).
 * $log: [[column, old, new]]; $rowKey: "KEY=value, ...". Throws RuntimeException on failure.
 * ID is set by the trigger BI_BCS_INLINE_LOG (BCS_INLINE_LOG_SEQ).
 */
function eppDeLog(string $table, string $rowKey, array $log): void
{
    global $sql___func___con, $empCode;
    $by = substr((string)$empCode, 0, 10);
    $hasRowKey = eppDeLogHasRowKey();
    foreach ($log as [$name, $old, $new]) {
        $lb = [
            ':p_table' => substr($table, 0, 100),
            // With ROW_KEY: the column only; else the key goes with it (cut at 100).
            ':p_fld'   => $hasRowKey ? mb_strcut($name, 0, 100, 'UTF-8') : mb_strcut($name . ' [' . $rowKey . ']', 0, 100, 'UTF-8'),
            ':p_old'   => mb_strcut($old, 0, 1000, 'UTF-8'),
            ':p_new'   => mb_strcut($new, 0, 1000, 'UTF-8'),
            ':p_by'    => $by,
        ];
        if ($hasRowKey) {
            $lb[':p_key'] = mb_strcut($rowKey, 0, 1000, 'UTF-8');
        }
        $ins = oci_parse(
            $sql___func___con,
            $hasRowKey
                ? "INSERT INTO BCS_INLINE_LOG (TABLE_NAME, FLD_NAME, ROW_KEY, OLD_VALUE, NEW_VALUE, CHG_ON, CHG_BY)
                   VALUES (:p_table, :p_fld, :p_key, :p_old, :p_new, SYSDATE, :p_by)"
                : "INSERT INTO BCS_INLINE_LOG (TABLE_NAME, FLD_NAME, OLD_VALUE, NEW_VALUE, CHG_ON, CHG_BY)
                   VALUES (:p_table, :p_fld, :p_old, :p_new, SYSDATE, :p_by)"
        );
        foreach ($lb as $b => $v) {
            oci_bind_by_name($ins, $b, $lb[$b]);
        }
        if (!@oci_execute($ins, OCI_NO_AUTO_COMMIT)) {
            $msg = eppDeOraMessage($ins);
            oci_free_statement($ins);
            throw new RuntimeException("log: {$msg}");
        }
        oci_free_statement($ins);
    }
}

function eppDeSaveRow(array $q, array $keyIn, array $changes): void
{
    global $sql___func___con, $empCode;
    if (!$changes) {
        apiResponse(false, "Nothing was changed.", null, 400);
    }

    try {
        // 1. What can be changed, and is the row in the query's result? (read only)
        eppDeReadOnly();
        $meta = eppDeDescribe($q);
        if (!$meta['editable']) {
            eppDeEnd();
            apiResponse(false, $meta['reason'], null, 400);
        }
        $cols = array_column($meta['columns'], null, 'name');

        $keyBinds = [];
        $keyText = [];
        $keyValSql = [];
        foreach ($meta['keys'] as $i => $k) {
            $value = (string)($keyIn[$k] ?? '');
            if ($value === '') {
                eppDeEnd();
                apiResponse(false, "The row's key {$k} is missing. Please reload.", null, 400);
            }
            // Compared in the column's own type, so the key's index is used.
            [$sql, $err] = eppDeValueSql(['nullable' => true, 'size' => null] + $cols[$k], $value, ":k{$i}");
            if ($err !== '' || $sql === '') {
                eppDeEnd();
                apiResponse(false, "The row's key {$k} isn't valid. Please reload.", null, 400);
            }
            $keyValSql[$k] = $sql;
            $keyBinds[":k{$i}"] = eppDeBindValue($cols[$k], $value);
            $keyText[] = "{$k}=" . trim($value);
        }
        // Key condition, columns prefixed with $p (e.g. 'EPP_DE_Q.').
        $keyWhere = fn(string $p = '') => implode(' AND ', array_map(
            fn($k) => $p . '"' . $k . '" = ' . $keyValSql[$k],
            $meta['keys']
        ));
        $keyWhereSql = $keyWhere();

        $inQuery = (int)(eppDeFetch(
            "SELECT COUNT(*) AS N FROM ({$q['sql']}) EPP_DE_Q WHERE " . $keyWhere('EPP_DE_Q.'),
            $keyBinds
        )[0]['N'] ?? 0);
        eppDeEnd();
        if ($inQuery !== 1) {
            apiResponse(false, "This row is no longer in the query's result. Please reload.", null, 409);
        }

        // 2. Check the values.
        $errors = [];
        $sets = [];
        $checks = [];
        $binds = $keyBinds;
        $log = [];
        $n = 0;
        foreach ($changes as $name => $change) {
            $name = (string)$name;
            $col = $cols[$name] ?? null;
            if (!$col || !$col['editable'] || !is_array($change)) {
                $errors[$name] = "{$name} can't be changed here.";
                continue;
            }
            $old = (string)($change['old'] ?? '');
            $new = trim((string)($change['new'] ?? ''));
            if ($new === $old) {
                continue;
            }
            [$sql, $err] = eppDeValueSql($col, $new, ":v{$n}");
            if ($err !== '') {
                $errors[$name] = $err;
                continue;
            }
            if ($sql !== 'NULL') {
                $binds[":v{$n}"] = eppDeBindValue($col, $new);
            }
            $binds[":o{$n}"] = $old;
            $sets[] = '"' . $name . '" = ' . $sql;
            // Unchanged since the page read it (NULL = NULL counts as equal).
            $checks[] = "DECODE(" . eppDeExpr($col, '"' . $name . '"') . ", :o{$n}, 1, 0) = 1";
            $log[] = [$name, $old, $new];
            $n++;
        }
        if ($errors) {
            apiResponse(false, reset($errors), null, 400, $errors);
        }
        if (!$sets) {
            apiResponse(false, "Nothing was changed.", null, 400);
        }

        // 3. Save and log, in one transaction.
        oci_rollback($sql___func___con);
        $stmt = oci_parse(
            $sql___func___con,
            'UPDATE "' . $q['table'] . '" SET ' . implode(', ', $sets) . " WHERE {$keyWhereSql} AND " . implode(' AND ', $checks)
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
        $updated = oci_num_rows($stmt);
        oci_free_statement($stmt);
        if ($updated !== 1) {
            oci_rollback($sql___func___con);
            apiResponse(false, "This row was changed by someone else meanwhile. Please reload and try again.", null, 409);
        }

        // Log: one row per column.
        eppDeLog($q['table'], implode(', ', $keyText), $log);
        oci_commit($sql___func___con);

        // 4. The row as saved.
        $select = [];
        foreach ($meta['columns'] as $col) {
            if (!isset($cols[$col['name']])) {
                continue;
            }
            $select[] = ($col['secret'] ? 'NULL' : eppDeExpr($col, 'EPP_DE_Q."' . $col['name'] . '"')) . ' AS "' . $col['name'] . '"';
        }
        eppDeReadOnly();
        $row = eppDeFetch(
            "SELECT " . implode(', ', $select) . " FROM ({$q['sql']}) EPP_DE_Q WHERE " . $keyWhere('EPP_DE_Q.'),
            $keyBinds
        )[0] ?? null;
        eppDeEnd();

        apiResponse(true, "Saved.", ['row' => $row]);
    } catch (EppDeError $e) {
        oci_rollback($sql___func___con);
        apiResponse(false, $e->getMessage(), null, 400, ['query' => $e->getMessage()]);
    } catch (Throwable $e) {
        oci_rollback($sql___func___con);
        error_log("saveDataEditableRow: " . $e->getMessage());
        apiResponse(false, "Unable to save. Nothing was changed.", null, 500);
    }
}
