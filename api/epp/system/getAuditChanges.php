<?php
/*
 * Audit Log: the logged changes of one table, latest first (at most 1000).
 * Request:  GET ?table=&column=&operation=I|U|D&from=YYYY-MM-DD&to=YYYY-MM-DD   (all but table optional)
 * Response: { rows: [{ operation, column, columnDesc, rowKey, oldValue, newValue, by, byName, on }],
 *             limited: true when there are more than 1000 }
 *
 * Inserts and deletes are logged once per row (no column); updates once per changed column.
 */

require_once __DIR__ . "/auditLogCommon.php";

const EPP_AUDIT_CHANGES_MAX = 1000;

try {
    $table = eppAuditTable($_GET['table'] ?? '');
    $column = eppAuditName($_GET['column'] ?? '');
    $operation = strtoupper(trim((string)($_GET['operation'] ?? '')));
    $from = trim((string)($_GET['from'] ?? ''));
    $to = trim((string)($_GET['to'] ?? ''));
    $isDate = fn($d) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));

    $where = ["L.OBJECT_NAME = :p_tab"];
    $binds = [':p_tab' => $table];
    if ($column !== '') {
        $where[] = "L.OBJ_COL_NAME = :p_col";
        $binds[':p_col'] = $column;
    }
    if (in_array($operation, ['I', 'U', 'D'], true)) {
        $where[] = "L.OPERATION = :p_op";
        $binds[':p_op'] = $operation;
    }
    if ($from !== '' && $isDate($from)) {
        $where[] = "L.CHG_ON >= TO_DATE(:p_from, 'YYYY-MM-DD')";
        $binds[':p_from'] = $from;
    }
    if ($to !== '' && $isDate($to)) {
        $where[] = "L.CHG_ON < TO_DATE(:p_upto, 'YYYY-MM-DD') + 1";
        $binds[':p_upto'] = $to;
    }

    // One row more than shown, to know whether the list is cut.
    $rows = multiRec(
        "SELECT X.*, NVL(GET_EMP_NAME(X.CHG_BY), X.CHG_BY) AS BY_NAME
           FROM (SELECT L.OPERATION, L.OBJ_COL_NAME, S.COLUMN_DESC, L.COLUMN_VALUE_PK, L.OLD_VALUE, L.NEW_VALUE,
                        L.CHG_BY, L.CHG_ON, TO_CHAR(L.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS ON_TXT
                   FROM BCS_TRAN_AUDIT_LOG L
                   LEFT JOIN BCS_TRAN_AUDIT_SETUP S ON S.TABLE_NAME = L.OBJECT_NAME AND S.COLUMN_NAME = L.OBJ_COL_NAME
                  WHERE " . implode(' AND ', $where) . "
                  ORDER BY L.CHG_ON DESC) X
          WHERE ROWNUM <= " . (EPP_AUDIT_CHANGES_MAX + 1),
        $binds
    );
    $limited = count($rows) > EPP_AUDIT_CHANGES_MAX;
    $rows = array_slice($rows ?: [], 0, EPP_AUDIT_CHANGES_MAX);

    apiResponse(true, "Changes loaded.", [
        "rows" => array_map(fn($r) => [
            "operation"  => trim((string)$r['OPERATION']),
            "column"     => trim((string)($r['OBJ_COL_NAME'] ?? '')),
            "columnDesc" => trim((string)($r['COLUMN_DESC'] ?? '')),
            "rowKey"     => trim((string)($r['COLUMN_VALUE_PK'] ?? '')),
            "oldValue"   => (string)($r['OLD_VALUE'] ?? ''),
            "newValue"   => (string)($r['NEW_VALUE'] ?? ''),
            "by"         => trim((string)($r['CHG_BY'] ?? '')),
            "byName"     => trim((string)($r['BY_NAME'] ?? '')),
            "on"         => (string)($r['ON_TXT'] ?? ''),
        ], $rows),
        "limited" => $limited,
    ]);
} catch (Throwable $e) {
    error_log("getAuditChanges: " . $e->getMessage());
    apiResponse(false, "Unable to load the changes.", null, 500);
}
