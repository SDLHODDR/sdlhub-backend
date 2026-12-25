<?php
/*
 * EPP > System > Data Process > Editable (old data_editable.php / data_editable_sv.php).
 *
 * The user types a SELECT on an EPP table, browses the rows (paged, searched, sorted on the
 * server) and can correct a row's values. As the old page, but made safe:
 * - Only users whose EPP profiles have the screen (data_editable.php) may use it (the old
 *   save page checked nothing but the login).
 * - One SELECT only: no ";", comments, database links, FOR UPDATE / INTO, or DBMS_ / UTL_
 *   packages. The query, its count and its pages run in a READ ONLY transaction, so they
 *   can't change data.
 * - The main table must be a table or view of the EPP schema.
 * - Password / OTP columns (PASSWD, PWD, OTP, ...) are never shown or changed, and the query
 *   may not name them (else "WHERE PASS_WD = ..." could test passwords).
 * - A row can be changed only when the query reads one table (no join, GROUP BY, DISTINCT,
 *   UNION) whose primary key columns are all in the result. Only columns selected as they
 *   are ("*", "A.*", "COL" or "A.COL") can be changed; the key never.
 * - A change is saved only if the row is still in the query's result and still holds the
 *   values the user saw (else "changed meanwhile, reload"). Values are bind variables and
 *   checked against the column's type and size. Each changed column is logged in
 *   BCS_INLINE_LOG (as before, now with the row's key).
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_DE_PROC = 'data_editable.php';
const EPP_DE_MAX_QUERY = 4000;
const EPP_DE_PAGE_SIZES = [10, 25, 50, 100];
const EPP_DE_TIMEOUT_MS = 60000;
const EPP_DE_SECRET = '/(^|_)(PASSWD|PASS_WD|USER_PASS|PWD|PASSWORD|OTP|SECRET)($|_)/';
const EPP_DE_NUM_FMT = "'TM9', 'NLS_NUMERIC_CHARACTERS=''.,'''";

// Access check. Run here rather than with multiRec, which returns [] on a database error
// too: a network drop to the database must not be reported as "no access". A screen built on
// these functions (Dynamic Form) defines EPP_DE_ACCESS_PROC / EPP_DE_ACCESS_TITLE first, and is
// checked for its own menu entry.
(function () use ($empCode) {
    global $sql___func___con;
    $down = fn() => apiResponse(false, "The database can't be reached right now. Please try again in a moment.", null, 503);
    if (!$sql___func___con) {
        $down();
    }
    $s = @oci_parse(
        $sql___func___con,
        "SELECT 1 AS OK
           FROM BCS_USER_RIGHTS B
           JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
           JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
          WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
            AND LOWER(TRIM(F.PROC)) LIKE :p_proc AND ROWNUM = 1"
    );
    $emp = (string)$empCode;
    $proc = (defined('EPP_DE_ACCESS_PROC') ? EPP_DE_ACCESS_PROC : EPP_DE_PROC) . '%';
    if (!$s || !oci_bind_by_name($s, ':p_emp_code', $emp) || !oci_bind_by_name($s, ':p_proc', $proc)
        || !@oci_execute($s, OCI_NO_AUTO_COMMIT)) {
        $e = $s ? oci_error($s) : oci_error($sql___func___con);
        error_log("dataEditable access check: " . ($e['message'] ?? 'failed'));
        $down();
    }
    $ok = oci_fetch_assoc($s);
    oci_free_statement($s);
    if (!$ok) {
        $title = defined('EPP_DE_ACCESS_TITLE') ? EPP_DE_ACCESS_TITLE : 'Editable';
        apiResponse(false, "You don't have access to the {$title} screen.", null, 403);
    }
})();

/** Error raised for the user (message shown as is). */
class EppDeError extends RuntimeException {}

/** The query with its string literals emptied ('...' -> ''), to check its words safely. */
function eppDeStripLiterals(string $sql): string
{
    $out = preg_replace("/'(?:[^']|'')*'/s", "''", $sql);
    if ($out === null || substr_count($out, "'") % 2 !== 0) {
        throw new EppDeError("A text value in the query isn't closed with '.");
    }
    return $out;
}

/** Splits text on commas that aren't inside brackets. */
function eppDeSplitTop(string $text): array
{
    $parts = [];
    $depth = 0;
    $cur = '';
    foreach (str_split($text) as $ch) {
        if ($ch === '(') {
            $depth++;
        } elseif ($ch === ')') {
            $depth--;
        }
        if ($ch === ',' && $depth === 0) {
            $parts[] = trim($cur);
            $cur = '';
        } else {
            $cur .= $ch;
        }
    }
    $parts[] = trim($cur);
    return $parts;
}

/**
 * Checks the typed query. Returns:
 * { sql, table, kind (TABLE|VIEW), simple (one table, no grouping), alias, selectAll,
 *   plainCols: [COL] selected as they are }.
 */
function eppDeParse(string $sql): array
{
    $sql = trim(preg_replace('/;\s*$/', '', trim($sql)));
    if ($sql === '') {
        throw new EppDeError("Please enter a SELECT query.");
    }
    if (strlen($sql) > EPP_DE_MAX_QUERY) {
        throw new EppDeError("The query is too long (up to " . EPP_DE_MAX_QUERY . " characters).");
    }
    $bare = eppDeStripLiterals($sql);
    $flat = strtoupper(preg_replace('/\s+/', ' ', $bare));

    if (!preg_match('/^SELECT\s/', $flat)) {
        throw new EppDeError("Only a SELECT query can be run.");
    }
    if (str_contains($flat, ';')) {
        throw new EppDeError("Only one query can be run (no ;).");
    }
    if (str_contains($flat, '--') || str_contains($flat, '/*')) {
        throw new EppDeError("Comments aren't allowed in the query.");
    }
    if (str_contains($flat, '@')) {
        throw new EppDeError("Database links (@) aren't allowed.");
    }
    if (str_contains($flat, '"')) {
        throw new EppDeError("Quoted names (\"...\") aren't allowed in the query.");
    }
    if (preg_match('/\bFOR UPDATE\b|\bINTO\b|\bDBMS_\w*|\bUTL_\w*|\bHTTPURITYPE\b|\bSYS\.|\bLOCK\b/', $flat, $m)) {
        throw new EppDeError("\"" . trim($m[0]) . "\" isn't allowed in the query.");
    }
    preg_match_all('/[A-Z][A-Z0-9_$#]*/', $flat, $words);
    foreach (array_unique($words[0]) as $word) {
        if (preg_match(EPP_DE_SECRET, $word)) {
            throw new EppDeError("Password / OTP columns can't be used in the query ({$word}).");
        }
    }

    // Main FROM: the first FROM outside brackets.
    $depth = 0;
    $fromAt = -1;
    $len = strlen($flat);
    for ($i = 0; $i < $len; $i++) {
        $ch = $flat[$i];
        if ($ch === '(') {
            $depth++;
        } elseif ($ch === ')') {
            $depth--;
        } elseif ($depth === 0 && substr($flat, $i, 6) === ' FROM ') {
            $fromAt = $i;
            break;
        }
    }
    if ($fromAt < 0 || !preg_match('/^ FROM ([A-Z][A-Z0-9_$#]*)(?:\.([A-Z][A-Z0-9_$#]*))?(.*)$/', substr($flat, $fromAt), $fm)) {
        throw new EppDeError("Please give the table after FROM (e.g. SELECT * FROM BCS_ITEM WHERE ...).");
    }
    if (($fm[2] ?? '') !== '') {
        throw new EppDeError("Please use the table name without a schema (e.g. BCS_ITEM).");
    }
    $table = $fm[1];
    $rest = $fm[3];

    $obj = multiRec(
        "SELECT 'TABLE' AS KIND FROM USER_TABLES WHERE TABLE_NAME = :p_t
         UNION ALL SELECT 'VIEW' FROM USER_VIEWS WHERE VIEW_NAME = :p_t",
        [':p_t' => $table]
    );
    if (empty($obj)) {
        throw new EppDeError("{$table} isn't a table of EPP.");
    }

    // One table with an optional alias, then only WHERE / ORDER BY.
    $alias = '';
    $simple = false;
    if (preg_match('/^(?: (?!WHERE\b|ORDER\b|GROUP\b|UNION\b|MINUS\b|INTERSECT\b|CONNECT\b|START\b|HAVING\b|JOIN\b|INNER\b|LEFT\b|RIGHT\b|FULL\b|CROSS\b|NATURAL\b)([A-Z][A-Z0-9_$#]*))?( WHERE .*?)?( ORDER BY .*)?$/', $rest, $am)) {
        $alias = $am[1] ?? '';
        $outside = preg_replace('/\([^()]*\)/', '()', $rest);
        while ($outside !== ($next = preg_replace('/\([^()]*\)/', '()', $outside))) {
            $outside = $next;
        }
        $simple = !preg_match('/\b(UNION|MINUS|INTERSECT|GROUP BY|HAVING|CONNECT BY|JOIN)\b|,/', $outside);
    }

    $selectList = trim(substr($flat, 7, $fromAt - 7));
    if (preg_match('/^(DISTINCT|UNIQUE)\b/', $selectList)) {
        $simple = false;
    }
    $selectAll = false;
    $plain = [];
    foreach (eppDeSplitTop($selectList) as $item) {
        if ($item === '*' || ($alias !== '' && $item === "{$alias}.*") || $item === "{$table}.*") {
            $selectAll = true;
        } elseif (preg_match('/^(?:([A-Z][A-Z0-9_$#]*)\.)?([A-Z][A-Z0-9_$#]*)$/', $item, $cm)
            && (($cm[1] ?? '') === '' || $cm[1] === $alias || $cm[1] === $table)) {
            $plain[] = $cm[2];
        }
    }

    return [
        'sql' => $sql, 'table' => $table, 'kind' => $obj[0]['KIND'], 'simple' => $simple,
        'selectAll' => $selectAll, 'plainCols' => $plain,
    ];
}

/** Starts a READ ONLY transaction (ends with eppDeEnd). */
function eppDeReadOnly(): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
    if (function_exists('oci_set_call_timeout')) {
        @oci_set_call_timeout($sql___func___con, EPP_DE_TIMEOUT_MS);
    }
    $s = oci_parse($sql___func___con, "SET TRANSACTION READ ONLY");
    if (!$s || !@oci_execute($s, OCI_NO_AUTO_COMMIT)) {
        throw new RuntimeException("Unable to start a read-only transaction.");
    }
    oci_free_statement($s);
}

function eppDeEnd(): void
{
    global $sql___func___con;
    oci_rollback($sql___func___con);
}

/** The Oracle error's first line, for the user. */
function eppDeOraMessage($res): string
{
    $e = oci_error($res) ?: [];
    $msg = trim(strtok((string)($e['message'] ?? 'The query failed.'), "\n"));
    return $msg === '' ? 'The query failed.' : $msg;
}

/** Runs a read statement; returns rows (LOBs as text). Throws EppDeError with the ORA message. */
function eppDeFetch(string $sql, array $binds = []): array
{
    global $sql___func___con;
    $s = @oci_parse($sql___func___con, $sql);
    if (!$s) {
        throw new EppDeError(eppDeOraMessage($sql___func___con));
    }
    foreach ($binds as $k => $v) {
        $binds[$k] = (string)$v;
        oci_bind_by_name($s, $k, $binds[$k]);
    }
    oci_set_prefetch($s, 200);
    if (!@oci_execute($s, OCI_NO_AUTO_COMMIT)) {
        $msg = eppDeOraMessage($s);
        oci_free_statement($s);
        throw new EppDeError($msg);
    }
    $rows = [];
    while ($r = oci_fetch_array($s, OCI_ASSOC | OCI_RETURN_NULLS | OCI_RETURN_LOBS)) {
        $rows[] = $r;
    }
    oci_free_statement($s);
    return $rows;
}

/**
 * The query's columns and what can be changed:
 * { table, editable, reason, keys: [COL], columns: [{name, type, size, precision, scale,
 *   nullable, key, secret, editable}] }.
 */
function eppDeDescribe(array $q): array
{
    global $sql___func___con;
    $s = @oci_parse($sql___func___con, "SELECT * FROM ({$q['sql']}) EPP_DE_Q");
    if (!$s) {
        throw new EppDeError(eppDeOraMessage($sql___func___con));
    }
    if (!@oci_execute($s, OCI_DESCRIBE_ONLY)) {
        $msg = eppDeOraMessage($s);
        oci_free_statement($s);
        throw new EppDeError($msg);
    }
    $fields = [];
    $n = oci_num_fields($s);
    for ($i = 1; $i <= $n; $i++) {
        $name = (string)oci_field_name($s, $i);
        if (isset($fields[$name])) {
            oci_free_statement($s);
            throw new EppDeError("Column {$name} is in the result twice; please give one of them another name.");
        }
        if (str_contains($name, '"')) {
            oci_free_statement($s);
            throw new EppDeError("Column names can't contain \".");
        }
        $fields[$name] = strtoupper((string)oci_field_type($s, $i));
    }
    oci_free_statement($s);

    $tabCols = [];
    foreach (multiRec(
        "SELECT COLUMN_NAME, DATA_TYPE, DATA_LENGTH, CHAR_LENGTH, CHAR_USED, DATA_PRECISION, DATA_SCALE, NULLABLE
           FROM USER_TAB_COLUMNS WHERE TABLE_NAME = :p_t",
        [':p_t' => $q['table']]
    ) as $c) {
        $tabCols[$c['COLUMN_NAME']] = $c;
    }
    $keys = $q['kind'] === 'TABLE' ? array_column(multiRec(
        "SELECT C.COLUMN_NAME FROM USER_CONSTRAINTS K
           JOIN USER_CONS_COLUMNS C ON C.CONSTRAINT_NAME = K.CONSTRAINT_NAME
          WHERE K.TABLE_NAME = :p_t AND K.CONSTRAINT_TYPE = 'P' ORDER BY C.POSITION",
        [':p_t' => $q['table']]
    ), 'COLUMN_NAME') : [];

    // Where the result's columns are the table's own.
    $own = fn($name) => isset($tabCols[$name]) && ($q['selectAll'] || in_array($name, $q['plainCols'], true));

    $reason = '';
    if ($q['table'] === 'BCS_INLINE_LOG') {
        $reason = "This is the change log of this screen: it can't be changed.";
    } elseif ($q['kind'] !== 'TABLE') {
        $reason = "{$q['table']} is a view: its rows can't be changed here.";
    } elseif (!$q['simple']) {
        $reason = "Rows can be changed only when the query reads one table (no join, GROUP BY, DISTINCT or UNION).";
    } elseif (!$keys) {
        $reason = "{$q['table']} has no primary key, so a row can't be picked out safely: view only.";
    } else {
        $missing = array_values(array_filter($keys, fn($k) => !isset($fields[$k]) || !$own($k)));
        if ($missing) {
            $reason = "Add the key column" . (count($missing) > 1 ? 's ' : ' ') . implode(', ', $missing) . " to the query to change rows.";
        }
    }
    $editable = $reason === '';

    $columns = [];
    foreach ($fields as $name => $ociType) {
        $c = $tabCols[$name] ?? null;
        $type = $c ? (string)$c['DATA_TYPE'] : $ociType;
        $type = preg_replace('/\(.*$/', '', $type);
        $secret = (bool)preg_match(EPP_DE_SECRET, $name);
        $isKey = in_array($name, $keys, true);
        $changeable = $editable && !$secret && !$isKey && $own($name)
            && in_array($type, ['VARCHAR2', 'NVARCHAR2', 'CHAR', 'NCHAR', 'NUMBER', 'FLOAT', 'DATE'], true);
        $columns[] = [
            'name'      => $name,
            'type'      => $type,
            'size'      => $c ? (int)(($c['CHAR_USED'] ?? '') === 'C' ? $c['CHAR_LENGTH'] : $c['DATA_LENGTH']) : null,
            'precision' => $c && $c['DATA_PRECISION'] !== '' ? (int)$c['DATA_PRECISION'] : null,
            'scale'     => $c && $c['DATA_SCALE'] !== '' ? (int)$c['DATA_SCALE'] : null,
            'nullable'  => !$c || $c['NULLABLE'] !== 'N',
            'key'       => $isKey && $editable,
            'secret'    => $secret,
            'editable'  => $changeable,
        ];
    }

    return [
        'table' => $q['table'], 'editable' => $editable, 'reason' => $reason,
        'keys' => $editable ? $keys : [], 'columns' => $columns,
    ];
}

/** The column as text, the same way for display and for the "unchanged" check. */
function eppDeExpr(array $col, string $ref): string
{
    switch ($col['type']) {
        case 'DATE':
            return "TO_CHAR({$ref}, 'YYYY-MM-DD HH24:MI:SS')";
        case 'NUMBER':
        case 'FLOAT':
        case 'BINARY_FLOAT':
        case 'BINARY_DOUBLE':
            return "TO_CHAR({$ref}, " . EPP_DE_NUM_FMT . ")";
        case 'CLOB':
        case 'NCLOB':
            return "TO_CHAR(SUBSTR({$ref}, 1, 1000))";
        case 'VARCHAR2':
        case 'NVARCHAR2':
        case 'CHAR':
        case 'NCHAR':
        case 'VARCHAR':
            return $ref;
        default:
            if (str_starts_with($col['type'], 'TIMESTAMP')) {
                return "TO_CHAR({$ref}, 'YYYY-MM-DD HH24:MI:SS.FF3')";
            }
            return "'(" . strtolower(preg_replace('/[^A-Z0-9 ]/', '', $col['type'])) . ")'";
    }
}

/** A text value as the column's type: [sql, error]. $bind is the bind name. */
function eppDeValueSql(array $col, string $value, string $bind): array
{
    if ($value === '') {
        return [$col['nullable'] ? 'NULL' : '', $col['nullable'] ? '' : "{$col['name']} can't be empty."];
    }
    switch ($col['type']) {
        case 'DATE':
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
                $value .= ' 00:00:00';
            }
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/', $value, $d)
                || !checkdate((int)$d[2], (int)$d[3], (int)$d[1]) || $d[4] > 23 || $d[5] > 59 || $d[6] > 59) {
                return ['', "{$col['name']}: please enter a valid date."];
            }
            return ["TO_DATE({$bind}, 'YYYY-MM-DD HH24:MI:SS')", ''];
        case 'NUMBER':
        case 'FLOAT':
            if (!preg_match('/^-?(\d+)(?:\.(\d+))?$/', $value, $m)) {
                return ['', "{$col['name']}: please enter a number."];
            }
            $p = $col['precision'];
            $sc = $col['scale'];
            $int = ltrim($m[1], '0');
            $dec = rtrim($m[2] ?? '', '0');
            if ($sc !== null && strlen($dec) > max($sc, 0)) {
                return ['', "{$col['name']}: up to {$sc} decimal places."];
            }
            if ($p !== null && $col['type'] === 'NUMBER' && strlen($int) > $p - (int)$sc) {
                return ['', "{$col['name']}: the number is too large."];
            }
            // Format as typed (digits before / after the point), so it doesn't depend on NLS.
            // The bind holds the value without its sign (see eppDeBindValue).
            $fmt = str_repeat('9', max(strlen($m[1]), 1)) . (($m[2] ?? '') !== '' ? 'D' . str_repeat('9', strlen($m[2])) : '');
            $sign = str_starts_with($value, '-') ? '-' : '';
            return ["{$sign}TO_NUMBER({$bind}, '{$fmt}', 'NLS_NUMERIC_CHARACTERS=''.,''')", ''];
        default:
            if ($col['size'] && strlen($value) > $col['size']) {
                return ['', "{$col['name']}: up to {$col['size']} characters."];
            }
            return [$bind, ''];
    }
}

/** The value bound for eppDeValueSql (numbers without their sign). */
function eppDeBindValue(array $col, string $value): string
{
    if (in_array($col['type'], ['NUMBER', 'FLOAT'], true)) {
        return ltrim($value, '-');
    }
    if ($col['type'] === 'DATE' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return $value . ' 00:00:00';
    }
    return $value;
}

/** Reads the request's query; stops with 400 when it isn't allowed. Returns eppDeParse's result. */
function eppDeQueryFromRequest(array $data): array
{
    try {
        return eppDeParse((string)($data['query'] ?? ''));
    } catch (EppDeError $e) {
        apiResponse(false, $e->getMessage(), null, 400, ['query' => $e->getMessage()]);
    }
}

/** Whether BCS_INLINE_LOG has the ROW_KEY column (sql/epp/2026-12-07_bcs_inline_log_row_key.sql). */
function eppDeLogHasRowKey(): bool
{
    static $has = null;
    if ($has === null) {
        $has = !empty(multiRec(
            "SELECT 1 AS X FROM USER_TAB_COLUMNS WHERE TABLE_NAME = 'BCS_INLINE_LOG' AND COLUMN_NAME = 'ROW_KEY'"
        ));
    }
    return $has;
}

