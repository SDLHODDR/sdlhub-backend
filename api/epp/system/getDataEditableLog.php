<?php
/*
 * Editable: the change log (BCS_INLINE_LOG), latest first.
 *
 * One table (Change History of the table on screen):
 *   Request:  POST { table }
 *   Response: { rows: [{ id, table, column, rowKey, oldValue, newValue, by, byName, on }], limited }
 *
 * All tables (Change Log: who changed what, by date):
 *   Request:  POST { from: YYYY-MM-DD, to: YYYY-MM-DD, by: "" (all) | "me" | emp code, logTable: "" | TABLE }
 *   Response: { me, from, to,
 *               summary: [{ date, changes, records, tables, tableList, users, userList }]  (by date, latest first),
 *               rows: [...as above], limited,
 *               users:  [{ value, label }]   everyone who ever changed data here,
 *               tables: [TABLE]               tables changed in the range }
 *   The range is at most EPP_DE_LOG_DAYS days. The summary counts every change of the range;
 *   rows are the latest EPP_DE_LOG_MAX of them.
 *
 * The changed row's key ("K1=v1, K2=v2") is read from ROW_KEY when the column exists, else
 * from FLD_NAME "COLUMN [K1=v1]" as the screen wrote it before. Entries of the old Editable
 * page have no key (rowKey ""; not counted in records).
 * Read only. Access: the Editable screen (dataEditableCommon.php).
 */

require_once __DIR__ . "/dataEditableCommon.php";

const EPP_DE_LOG_MAX = 1000;
const EPP_DE_LOG_DAYS = 92;

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$tableRe = '/^[A-Z][A-Z0-9_$#]{0,99}$/';
$table = strtoupper(trim((string)($data['table'] ?? '')));
$allMode = $table === '';

if (!$allMode && !preg_match($tableRe, $table)) {
    apiResponse(false, "Invalid table.", null, 400);
}

/** One log row for the page: the column and the row key split out of FLD_NAME when needed. */
function eppDeLogRow(array $r): array
{
    $fld = (string)$r['FLD_NAME'];
    $column = $fld;
    $rowKey = trim((string)($r['ROW_KEY'] ?? ''));
    $pos = strpos($fld, ' [');
    if ($pos !== false) {
        $column = substr($fld, 0, $pos);
        if ($rowKey === '') {
            $rowKey = rtrim(substr($fld, $pos + 2), ']');
        }
    }
    return [
        'id'       => (string)$r['ID'],
        'table'    => (string)$r['TABLE_NAME'],
        'column'   => $column,
        'rowKey'   => $rowKey,
        'oldValue' => (string)($r['OLD_VALUE'] ?? ''),
        'newValue' => (string)($r['NEW_VALUE'] ?? ''),
        'by'       => (string)($r['CHG_BY'] ?? ''),
        'byName'   => trim((string)($r['BY_NAME'] ?? '')),
        'on'       => (string)($r['ON_TXT'] ?? ''),
    ];
}

try {
    $hasRowKey = eppDeLogHasRowKey();
    $keyCol = $hasRowKey ? "ROW_KEY" : "NULL";
    $cols = "ID, TABLE_NAME, FLD_NAME, {$keyCol} AS ROW_KEY, OLD_VALUE, NEW_VALUE, TRIM(CHG_BY) AS CHG_BY,
             NVL(GET_EMP_NAME(TRIM(CHG_BY)), TRIM(CHG_BY)) AS BY_NAME,
             TO_CHAR(CHG_ON, 'YYYY-MM-DD HH24:MI:SS') AS ON_TXT";

    if (!$allMode) {
        $rows = multiRec(
            "SELECT * FROM (
                SELECT {$cols} FROM BCS_INLINE_LOG WHERE TABLE_NAME = :p_tab
                 ORDER BY CHG_ON DESC, ID DESC)
              WHERE ROWNUM <= " . (EPP_DE_LOG_MAX + 1),
            [':p_tab' => $table]
        ) ?: [];
        apiResponse(true, "OK", [
            'rows'    => array_map('eppDeLogRow', array_slice($rows, 0, EPP_DE_LOG_MAX)),
            'limited' => count($rows) > EPP_DE_LOG_MAX,
        ]);
    }

    // ---- All tables: filters ----
    $errors = [];
    $from = trim((string)($data['from'] ?? ''));
    $to = trim((string)($data['to'] ?? ''));
    $fromD = DateTime::createFromFormat('!Y-m-d', $from);
    $toD = DateTime::createFromFormat('!Y-m-d', $to);
    if (!$fromD || $fromD->format('Y-m-d') !== $from) {
        $errors['from'] = "Please select the from date.";
    }
    if (!$toD || $toD->format('Y-m-d') !== $to) {
        $errors['to'] = "Please select the to date.";
    }
    if (!$errors) {
        if ($toD < $fromD) {
            $errors['to'] = "The to date can't be before the from date.";
        } elseif ((int)$fromD->diff($toD)->days >= EPP_DE_LOG_DAYS) {
            $errors['to'] = "Please choose at most " . EPP_DE_LOG_DAYS . " days.";
        }
    }
    $me = trim((string)$empCode);
    $by = trim((string)($data['by'] ?? ''));
    if (strtolower($by) === 'me') {
        $by = $me;
    }
    if ($by !== '' && !preg_match('/^[A-Za-z0-9]{1,10}$/', $by)) {
        $errors['by'] = "Invalid user.";
    }
    $logTable = strtoupper(trim((string)($data['logTable'] ?? '')));
    if ($logTable !== '' && !preg_match($tableRe, $logTable)) {
        $errors['logTable'] = "Invalid table.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $where = "CHG_ON >= TO_DATE(:p_from, 'YYYY-MM-DD') AND CHG_ON < TO_DATE(:p_to, 'YYYY-MM-DD') + 1";
    $binds = [':p_from' => $from, ':p_to' => $to];
    if ($by !== '') {
        $where .= " AND TRIM(CHG_BY) = :p_by";
        $binds[':p_by'] = $by;
    }
    $rangeWhere = $where;          // tables list: not narrowed by the table filter
    $rangeBinds = $binds;
    if ($logTable !== '') {
        $where .= " AND TABLE_NAME = :p_tab";
        $binds[':p_tab'] = $logTable;
    }

    // The changed record: table + key (keyless old entries are not counted).
    $fldKey = "CASE WHEN INSTR(FLD_NAME, ' [') > 0 THEN SUBSTR(FLD_NAME, INSTR(FLD_NAME, ' [') + 2) END";
    $recKey = $hasRowKey ? "NVL(ROW_KEY, {$fldKey})" : $fldKey;

    // ---- Summary by date (every change of the range) ----
    $sumRows = multiRec(
        "SELECT TO_CHAR(D, 'YYYY-MM-DD') AS D, CHANGES, RECORDS, TABLES, USERS, TABLE_LIST, USER_LIST
           FROM (
             SELECT TRUNC(CHG_ON) AS D,
                    COUNT(*) AS CHANGES,
                    COUNT(DISTINCT CASE WHEN {$recKey} IS NOT NULL THEN TABLE_NAME || '|' || {$recKey} END) AS RECORDS,
                    COUNT(DISTINCT TABLE_NAME) AS TABLES,
                    COUNT(DISTINCT TRIM(CHG_BY)) AS USERS
               FROM BCS_INLINE_LOG WHERE {$where}
              GROUP BY TRUNC(CHG_ON)
           ) S
           LEFT JOIN (
             SELECT D2, SUBSTR(LISTAGG(TABLE_NAME || ' (' || N || ')', ', ') WITHIN GROUP (ORDER BY N DESC, TABLE_NAME), 1, 1000) AS TABLE_LIST
               FROM (SELECT TRUNC(CHG_ON) AS D2, TABLE_NAME, COUNT(*) AS N FROM BCS_INLINE_LOG WHERE {$where} GROUP BY TRUNC(CHG_ON), TABLE_NAME)
              GROUP BY D2
           ) T ON T.D2 = S.D
           LEFT JOIN (
             SELECT D3, SUBSTR(LISTAGG(U, ', ') WITHIN GROUP (ORDER BY U), 1, 1000) AS USER_LIST
               FROM (SELECT DISTINCT TRUNC(CHG_ON) AS D3, TRIM(CHG_BY) AS U FROM BCS_INLINE_LOG WHERE {$where})
              GROUP BY D3
           ) U ON U.D3 = S.D
          ORDER BY S.D DESC",
        $binds
    ) ?: [];
    $summary = array_map(fn($r) => [
        'date'      => (string)$r['D'],
        'changes'   => (int)$r['CHANGES'],
        'records'   => (int)$r['RECORDS'],
        'tables'    => (int)$r['TABLES'],
        'users'     => (int)$r['USERS'],
        'tableList' => (string)($r['TABLE_LIST'] ?? ''),
        'userList'  => (string)($r['USER_LIST'] ?? ''),
    ], $sumRows);

    // ---- The changes (latest first) ----
    $rows = multiRec(
        "SELECT * FROM (
            SELECT {$cols} FROM BCS_INLINE_LOG WHERE {$where}
             ORDER BY CHG_ON DESC, ID DESC)
          WHERE ROWNUM <= " . (EPP_DE_LOG_MAX + 1),
        $binds
    ) ?: [];

    // ---- Filter options ----
    $users = array_map(fn($r) => [
        'value' => (string)$r['U'],
        'label' => trim((string)$r['N']) !== '' && trim((string)$r['N']) !== (string)$r['U']
            ? trim((string)$r['N']) . ' (' . $r['U'] . ')'
            : (string)$r['U'],
    ], multiRec(
        "SELECT U, NVL(GET_EMP_NAME(U), U) AS N
           FROM (SELECT DISTINCT TRIM(CHG_BY) AS U FROM BCS_INLINE_LOG WHERE CHG_BY IS NOT NULL)
          ORDER BY 2"
    ) ?: []);
    $tables = array_column(multiRec(
        "SELECT DISTINCT TABLE_NAME AS T FROM BCS_INLINE_LOG WHERE {$rangeWhere} ORDER BY 1",
        $rangeBinds
    ) ?: [], 'T');

    apiResponse(true, "OK", [
        'me'      => $me,
        'from'    => $from,
        'to'      => $to,
        'summary' => $summary,
        'rows'    => array_map('eppDeLogRow', array_slice($rows, 0, EPP_DE_LOG_MAX)),
        'limited' => count($rows) > EPP_DE_LOG_MAX,
        'users'   => $users,
        'tables'  => $tables,
    ]);
} catch (Throwable $e) {
    error_log("getDataEditableLog: " . $e->getMessage());
    apiResponse(false, "Unable to load the change log. Please try again.", null, 500);
}
