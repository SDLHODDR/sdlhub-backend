<?php
/*
 * EPP > System > Data Process > Dynamic Form (old dynamic_form.php / dynamicform_sv.php).
 *
 * Pick an EPP table with a primary key, find its rows by one column (Exactly, Starts with,
 * Contains, Greater Than, Is Null, ...), then change a row or add a new one. As the old page,
 * but made safe (built on the Editable screen's functions, dataEditableCommon.php):
 * - Only users whose EPP profiles have the screen (dynamic_form.php) may use it (the old save
 *   page checked nothing but the login).
 * - Table and column names must be the EPP schema's own; values are bind variables, checked
 *   against the column's type and size (the old page put the typed text into the SQL).
 * - A row is changed by its primary key only, and only if it still holds the values shown
 *   (else "changed meanwhile, reload"); the key can't be changed. A new row must have a key
 *   no other row has.
 * - Password / OTP columns are never shown or changed; BCS_INLINE_LOG can't be changed.
 * - Every change, and every value of a new row, is logged in BCS_INLINE_LOG with the row's key.
 * - Searches run READ ONLY and show at most EPP_DF_MAX_ROWS rows.
 */

const EPP_DE_ACCESS_PROC = 'dynamic_form.php';
const EPP_DE_ACCESS_TITLE = 'Dynamic Form';
require_once __DIR__ . "/dataEditableSave.php";

const EPP_DF_MAX_ROWS = 500;
const EPP_DF_MAX_VALUE = 200;
// Search criteria (as the old page): code => [label, needs a value].
const EPP_DF_CRITERIA = [
    'EQ'          => ['Exactly', true],
    'STARTS'      => ['Starts with', true],
    'ENDS'        => ['Ends with', true],
    'CONTAINS'    => ['Contains', true],
    'NE'          => ['Not Exactly', true],
    'NOTCONTAINS' => ['Not Contains', true],
    'GT'          => ['Greater Than', true],
    'GE'          => ['Greater Than or Equal To', true],
    'LT'          => ['Less Than', true],
    'LE'          => ['Less Than or Equal To', true],
    'NULL'        => ['Is Null', false],
    'NOTNULL'     => ['Is Not Null', false],
];
const EPP_DF_TYPES = ['VARCHAR2', 'NVARCHAR2', 'CHAR', 'NCHAR', 'NUMBER', 'FLOAT', 'DATE'];

/** The EPP tables that have a primary key, by name. */
function eppDfTables(): array
{
    return array_column(multiRec(
        "SELECT T.TABLE_NAME FROM USER_TABLES T
          WHERE EXISTS (SELECT 1 FROM USER_CONSTRAINTS K WHERE K.TABLE_NAME = T.TABLE_NAME AND K.CONSTRAINT_TYPE = 'P')
          ORDER BY T.TABLE_NAME"
    ), 'TABLE_NAME');
}

/** The table's query for the Editable functions (SELECT * FROM table). Stops with 400 if it isn't one. */
function eppDfQuery($table): array
{
    $table = strtoupper(trim((string)$table));
    if ($table === '' || !preg_match('/^[A-Z][A-Z0-9_$#]{0,127}$/', $table)) {
        apiResponse(false, "Please pick a table.", null, 400, ['table' => "Please pick a table."]);
    }
    if (empty(multiRec(
        "SELECT 1 AS X FROM USER_CONSTRAINTS WHERE TABLE_NAME = :p_t AND CONSTRAINT_TYPE = 'P' AND ROWNUM = 1",
        [':p_t' => $table]
    ))) {
        apiResponse(false, "{$table} isn't a table of EPP with a primary key.", null, 400, ['table' => "{$table} isn't a table of EPP with a primary key."]);
    }
    return [
        'sql' => 'SELECT * FROM ' . $table, 'table' => $table, 'kind' => 'TABLE', 'simple' => true,
        'selectAll' => true, 'plainCols' => [],
    ];
}

/**
 * The table's columns in table order (eppDeDescribe), each also with:
 * hasDefault, insertable (can be given on a new row), required (needed on a new row),
 * searchable. Run inside eppDeReadOnly().
 */
function eppDfMeta(array $q): array
{
    $meta = eppDeDescribe($q);
    $defaults = [];
    foreach (multiRec(
        "SELECT COLUMN_NAME, NVL(DEFAULT_LENGTH, 0) AS DL FROM USER_TAB_COLUMNS WHERE TABLE_NAME = :p_t",
        [':p_t' => $q['table']]
    ) as $c) {
        $defaults[$c['COLUMN_NAME']] = (int)$c['DL'] > 0;
    }
    foreach ($meta['columns'] as &$c) {
        $supported = in_array($c['type'], EPP_DF_TYPES, true);
        $c['hasDefault'] = $defaults[$c['name']] ?? false;
        $c['insertable'] = $meta['editable'] && !$c['secret'] && $supported && ($c['editable'] || $c['key']);
        $c['required'] = $c['insertable'] && !$c['nullable'] && !$c['hasDefault'];
        $c['searchable'] = !$c['secret'];
    }
    unset($c);
    return $meta;
}

/** The select list of a row as text (eppDeExpr), password columns as NULL. */
function eppDfSelect(array $meta, string $prefix = ''): string
{
    return implode(', ', array_map(
        fn($c) => ($c['secret'] ? 'NULL' : eppDeExpr($c, $prefix . '"' . $c['name'] . '"')) . ' AS "' . $c['name'] . '"',
        $meta['columns']
    ));
}

/** Key condition and binds for a row's key {COL: value}: [where, binds, "COL=v, ..."]. Stops with 400 if a key is missing. */
function eppDfKeyWhere(array $meta, array $keyIn, string $prefix = ''): array
{
    $cols = array_column($meta['columns'], null, 'name');
    $where = [];
    $binds = [];
    $text = [];
    foreach ($meta['keys'] as $i => $k) {
        $value = trim((string)($keyIn[$k] ?? ''));
        [$sql, $err] = $value === '' ? ['', 'missing'] : eppDeValueSql(['nullable' => true, 'size' => null] + $cols[$k], $value, ":k{$i}");
        if ($err !== '' || $sql === '') {
            return [null, null, $k];
        }
        $where[] = $prefix . '"' . $k . '" = ' . $sql;
        $binds[":k{$i}"] = eppDeBindValue($cols[$k], $value);
        $text[] = "{$k}={$value}";
    }
    return [implode(' AND ', $where), $binds, implode(', ', $text)];
}

/** dd-Mon-yyyy (or yyyy-mm-dd) as yyyy-mm-dd, for date searches; '' if neither. */
function eppDfDate(string $v): string
{
    if (preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $v)) {
        return $v;
    }
    $d = DateTime::createFromFormat('!d-M-Y', $v);
    return $d && strtolower($d->format('d-M-Y')) === strtolower($v) ? $d->format('Y-m-d') : '';
}

/** A value for showing in the SQL line: 'text' with quotes doubled. */
function eppDfLiteral(string $v): string
{
    return "'" . str_replace("'", "''", $v) . "'";
}

/**
 * The search condition: [where (with :s0), binds, shown (the same in plain SQL), error].
 * Text columns are compared ignoring case (as the old page); numbers and dates as such, so
 * "Greater Than 9" means more than 9, and their index can be used for Exactly.
 */
function eppDfCondition(array $col, string $criteria, string $value): array
{
    $ref = '"' . $col['name'] . '"';
    $show = $col['name'];
    if ($criteria === 'NULL' || $criteria === 'NOTNULL') {
        $op = $criteria === 'NULL' ? 'IS NULL' : 'IS NOT NULL';
        return ["{$ref} {$op}", [], "{$show} {$op}", ''];
    }
    $numeric = in_array($col['type'], ['NUMBER', 'FLOAT'], true);
    $isDate = $col['type'] === 'DATE';
    $text = in_array($col['type'], ['VARCHAR2', 'NVARCHAR2', 'CHAR', 'NCHAR'], true);
    $like = ['STARTS' => [true, false], 'ENDS' => [false, true], 'CONTAINS' => [true, true], 'NOTCONTAINS' => [true, true]];
    if (isset($like[$criteria])) {
        if (!$text && !$numeric && !$isDate) {
            return ['', [], '', "{$col['name']} can only be searched with Is Null / Is Not Null."];
        }
        [$before, $after] = [$like[$criteria][1] ? '%' : '', $like[$criteria][0] ? '%' : ''];
        $pattern = $before . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($value, 'UTF-8')) . $after;
        $not = $criteria === 'NOTCONTAINS' ? 'NOT ' : '';
        $expr = $text ? "LOWER({$ref})" : 'LOWER(' . eppDeExpr($col, $ref) . ')';
        $shownExpr = $text ? "LOWER({$show})" : 'LOWER(' . eppDeExpr($col, $show) . ')';
        return [
            "{$expr} {$not}LIKE :s0 ESCAPE '\\'", [':s0' => $pattern],
            "{$shownExpr} {$not}LIKE " . eppDfLiteral($pattern) . ($pattern !== str_replace('\\', '', $pattern) ? " ESCAPE '\\'" : ''), '',
        ];
    }
    $ops = ['EQ' => '=', 'NE' => '<>', 'GT' => '>', 'GE' => '>=', 'LT' => '<', 'LE' => '<='];
    $op = $ops[$criteria];
    if ($numeric || $isDate) {
        $typed = $isDate ? eppDfDate($value) : $value;
        if ($typed === '') {
            return ['', [], '', "Please enter the date as dd-Mon-yyyy (e.g. 25-Dec-2026)."];
        }
        [$sql, $err] = eppDeValueSql(['nullable' => true, 'size' => null] + $col, $typed, ':s0');
        if ($err !== '') {
            return ['', [], '', $numeric ? "Please enter a number for {$col['name']}." : $err];
        }
        $bound = eppDeBindValue($col, $typed);
        $shownValue = $isDate ? "TO_DATE(" . eppDfLiteral($bound) . ", 'YYYY-MM-DD HH24:MI:SS')" : $typed;
        return ["{$ref} {$op} {$sql}", [':s0' => $bound], "{$show} {$op} {$shownValue}", ''];
    }
    if (!$text) {
        return ['', [], '', "{$col['name']} can only be searched with Is Null / Is Not Null."];
    }
    // CHAR columns come padded with spaces: compared without them.
    $expr = in_array($col['type'], ['CHAR', 'NCHAR'], true) ? "LOWER(RTRIM({$ref}))" : "LOWER({$ref})";
    $shownExpr = str_replace($ref, $show, $expr);
    $v = mb_strtolower($value, 'UTF-8');
    return ["{$expr} {$op} :s0", [':s0' => $v], "{$shownExpr} {$op} " . eppDfLiteral($v), ''];
}
