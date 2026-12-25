<?php
/*
 * Dynamic Form: the tables, a table's columns, or a search of its rows.
 *   GET                 -> { tables: [{value, label}], criteria: [{value, label, needsValue}], maxRows }
 *   GET ?table=T        -> { table, editable, reason, keys, columns: [{name, type, size, precision,
 *                            scale, nullable, key, secret, editable, hasDefault, insertable,
 *                            required, searchable}] }
 *   POST { table, column, criteria, value }
 *                       -> { sql (the search as plain SQL), rows: [{COL: text}], more }
 *                          at most EPP_DF_MAX_ROWS rows, by key; field errors in errors.
 * Dates come as YYYY-MM-DD HH24:MI:SS, numbers with "." for decimals; password / OTP columns as null.
 */

require_once __DIR__ . "/dynamicFormCommon.php";

$method = $_SERVER['REQUEST_METHOD'];

try {
    if ($method === 'GET' && !isset($_GET['table'])) {
        apiResponse(true, "OK", [
            'tables'   => array_map(fn($t) => ['value' => $t, 'label' => $t], eppDfTables()),
            'criteria' => array_map(
                fn($code, $c) => ['value' => $code, 'label' => $c[0], 'needsValue' => $c[1]],
                array_keys(EPP_DF_CRITERIA),
                EPP_DF_CRITERIA
            ),
            'maxRows'  => EPP_DF_MAX_ROWS,
        ]);
    }

    if ($method === 'GET') {
        $q = eppDfQuery($_GET['table']);
        eppDeReadOnly();
        $meta = eppDfMeta($q);
        eppDeEnd();
        apiResponse(true, "OK", $meta);
    }

    if ($method !== 'POST') {
        apiResponse(false, "Invalid request method.", null, 405);
    }

    $q = eppDfQuery($data['table'] ?? '');
    $column = strtoupper(trim((string)($data['column'] ?? '')));
    $criteria = (string)($data['criteria'] ?? '');
    $value = trim((string)($data['value'] ?? ''));

    eppDeReadOnly();
    $meta = eppDfMeta($q);
    $cols = array_column($meta['columns'], null, 'name');
    $errors = [];
    if (!isset($cols[$column]) || !$cols[$column]['searchable']) {
        $errors['column'] = "Please pick the column.";
    }
    if (!isset(EPP_DF_CRITERIA[$criteria])) {
        $errors['criteria'] = "Please pick the criteria.";
    } elseif (EPP_DF_CRITERIA[$criteria][1] && $value === '') {
        $errors['value'] = "Please enter the value.";
    } elseif (mb_strlen($value, 'UTF-8') > EPP_DF_MAX_VALUE) {
        $errors['value'] = "The value is too long (up to " . EPP_DF_MAX_VALUE . " characters).";
    }
    $where = '';
    $binds = [];
    $shown = '';
    if (!$errors) {
        [$where, $binds, $shown, $err] = eppDfCondition($cols[$column], $criteria, $value);
        if ($err !== '') {
            $errors['value'] = $err;
        }
    }
    if ($errors) {
        eppDeEnd();
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $order = $meta['keys'] ? ' ORDER BY ' . implode(', ', array_map(fn($k) => '"' . $k . '"', $meta['keys'])) : '';
    $rows = eppDeFetch(
        "SELECT * FROM (SELECT " . eppDfSelect($meta) . ' FROM "' . $q['table'] . "\" WHERE {$where}{$order})
          WHERE ROWNUM <= " . (EPP_DF_MAX_ROWS + 1),
        $binds
    );
    eppDeEnd();
    $more = count($rows) > EPP_DF_MAX_ROWS;
    if ($more) {
        array_pop($rows);
    }
    apiResponse(true, "OK", [
        'sql'  => "SELECT * FROM {$q['table']} WHERE {$shown}",
        'rows' => $rows,
        'more' => $more,
    ]);
} catch (EppDeError $e) {
    eppDeEnd();
    apiResponse(false, $e->getMessage(), null, 400, ['value' => $e->getMessage()]);
} catch (Throwable $e) {
    eppDeEnd();
    error_log("getDynamicForm: " . $e->getMessage());
    apiResponse(false, "Unable to load the data.", null, 500);
}
