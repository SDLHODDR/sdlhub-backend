<?php
/*
 * Editable: runs the typed SELECT (read only) and returns one page of its rows.
 * Request:  POST { query, first, rows (10|25|50|100), search, sortField, sortDesc }
 * Response: { table, editable, reason, keys, columns: [{name, type, size, precision, scale,
 *             nullable, key, secret, editable}], total, filtered, rows: [{COL: text}] }
 *           Dates come as YYYY-MM-DD HH24:MI:SS, numbers with "." for decimals; password /
 *           OTP columns as null. Query errors: 400 with errors.query (the Oracle message).
 */

require_once __DIR__ . "/dataEditableCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$q = eppDeQueryFromRequest($data);
$size = (int)($data['rows'] ?? 25);
if (!in_array($size, EPP_DE_PAGE_SIZES, true)) {
    $size = 25;
}
$first = max(0, (int)($data['first'] ?? 0));
$search = trim((string)($data['search'] ?? ''));
$sortField = (string)($data['sortField'] ?? '');
$sortDesc = !empty($data['sortDesc']);

try {
    eppDeReadOnly();
    $meta = eppDeDescribe($q);

    $select = [];
    $searchable = [];
    $byName = [];
    foreach ($meta['columns'] as $col) {
        $ref = 'EPP_DE_Q."' . $col['name'] . '"';
        $byName[$col['name']] = $col;
        if ($col['secret']) {
            $select[] = 'NULL AS "' . $col['name'] . '"';
            continue;
        }
        $expr = eppDeExpr($col, $ref);
        $select[] = $expr . ' AS "' . $col['name'] . '"';
        if ($expr !== $ref || in_array($col['type'], ['VARCHAR2', 'NVARCHAR2', 'CHAR', 'NCHAR', 'VARCHAR'], true)) {
            if (!str_starts_with($expr, "'(")) {
                $searchable[] = "LOWER({$expr}) LIKE :p_search";
            }
        }
    }

    $from = "FROM ({$q['sql']}) EPP_DE_Q";
    $where = '';
    $binds = [];
    if ($search !== '' && $searchable) {
        $where = ' WHERE (' . implode(' OR ', $searchable) . ')';
        $binds[':p_search'] = '%' . mb_strtolower($search) . '%';
    }

    $total = (int)(eppDeFetch("SELECT COUNT(*) AS N {$from}")[0]['N'] ?? 0);
    $filtered = $where === '' ? $total : (int)(eppDeFetch("SELECT COUNT(*) AS N {$from}{$where}", $binds)[0]['N'] ?? 0);

    $order = '';
    if ($sortField !== '' && isset($byName[$sortField]) && !$byName[$sortField]['secret']) {
        // Sorted by the column itself (numbers and dates in their own order).
        $order = ' ORDER BY EPP_DE_Q."' . $sortField . '" ' . ($sortDesc ? 'DESC NULLS LAST' : 'ASC NULLS FIRST');
    }
    $page = eppDeFetch(
        "SELECT * FROM (
            SELECT EPP_DE_P.*, ROWNUM AS EPP_DE_RN FROM (
                SELECT " . implode(', ', $select) . " {$from}{$where}{$order}
            ) EPP_DE_P WHERE ROWNUM <= :p_hi
         ) WHERE EPP_DE_RN > :p_lo",
        $binds + [':p_hi' => $first + $size, ':p_lo' => $first]
    );
    eppDeEnd();

    $rows = array_map(function ($r) {
        unset($r['EPP_DE_RN']);
        return $r;
    }, $page);

    apiResponse(true, "OK", $meta + ['total' => $total, 'filtered' => $filtered, 'rows' => $rows]);
} catch (EppDeError $e) {
    eppDeEnd();
    apiResponse(false, $e->getMessage(), null, 400, ['query' => $e->getMessage()]);
} catch (Throwable $e) {
    eppDeEnd();
    error_log("getDataEditableRows: " . $e->getMessage());
    apiResponse(false, "Unable to run the query. Please try again.", null, 500);
}
