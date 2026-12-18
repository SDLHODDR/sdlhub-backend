<?php
/*
 * EPP > System > Masters > Audit Log (old audit_log.php / audit_log_sv.php).
 *
 * Picks the columns of a table whose changes are logged. Setup rows live in
 * BCS_TRAN_AUDIT_SETUP (one row per audited column, with the table's group name,
 * description and row-key columns). After every change the table's trigger LOG_<table>
 * is rebuilt (or dropped when no column is left); the trigger writes inserts, deletes
 * and changes of the audited columns to BCS_TRAN_AUDIT_LOG, as before.
 *
 * The log (BCS_TRAN_AUDIT_LOG: OBJECT_NAME, OBJ_COL_NAME, OLD_VALUE, NEW_VALUE, OPERATION
 * I / U / D, COLUMN_VALUE_PK = the row key, CHG_BY, CHG_ON) is shown per table: each audited
 * column's latest change, and the table's change history.
 *
 * Only users whose EPP profiles have the Audit Log screen may use these APIs (they
 * create triggers). Table and column names are taken only from the data dictionary
 * (USER_TABLES / USER_TAB_COLUMNS) and checked against a strict name pattern; values
 * are bind variables.
 */

require_once __DIR__ . "/../common/eppHead.php";

const EPP_AUDIT_NAME = '/^[A-Z][A-Z0-9_$#]{0,127}$/';
const EPP_AUDIT_CHG_COLS = ['CHG_ON', 'CHG_BY', 'CHG_USER', 'CHG_DATE'];
// Types a trigger can compare with != and write into the log as text.
const EPP_AUDIT_SKIP_TYPES = ['CLOB', 'NCLOB', 'BLOB', 'BFILE', 'LONG', 'LONG RAW', 'RAW', 'XMLTYPE'];

/* ---------- access ---------- */
$auditAccess = multiRec(
    "SELECT 1 AS OK
       FROM BCS_USER_RIGHTS B
       JOIN BCS_PROFILE_MENU C ON C.PROFILE_ID = B.PROFILE_ID AND C.STATUS = 'A'
       JOIN BCS_SUBMENU F ON F.ID = C.SUB_MENU_ID AND F.STATUS = 'A'
      WHERE TRIM(B.USER_CODE) = :p_emp_code AND NVL(B.STATUS, 'A') = 'A'
        AND LOWER(TRIM(F.PROC)) LIKE 'audit_log.php%'
        AND ROWNUM = 1",
    [':p_emp_code' => $empCode]
);
if (empty($auditAccess)) {
    apiResponse(false, "You don't have access to Audit Log.", null, 403);
}

/** 400 (or $status) with the message under the field. */
function eppAuditFieldError(string $field, string $message, int $status = 400): void
{
    apiResponse(false, $message, null, $status, [$field => $message]);
}

/** Upper-cased name, or '' when it isn't a plain Oracle name. */
function eppAuditName($name): string
{
    $name = strtoupper(trim((string)$name));
    return preg_match(EPP_AUDIT_NAME, $name) ? $name : '';
}

/** Tables that can be audited: own tables with a CHG_ON / CHG_BY / CHG_USER / CHG_DATE column. */
function eppAuditCandidateTables(): array
{
    $rows = multiRec(
        "SELECT DISTINCT A.TABLE_NAME
           FROM USER_TABLES A
           JOIN USER_TAB_COLUMNS B ON B.TABLE_NAME = A.TABLE_NAME
          WHERE B.COLUMN_NAME IN ('CHG_ON', 'CHG_BY', 'CHG_USER', 'CHG_DATE')
          ORDER BY A.TABLE_NAME"
    );
    return array_values(array_filter(
        array_map(fn($r) => (string)$r['TABLE_NAME'], $rows),
        fn($t) => preg_match(EPP_AUDIT_NAME, $t)
    ));
}

/** Columns of an own table, in order: [{name, type, pk, auditable}]; [] when not found. */
function eppAuditTableColumns(string $table): array
{
    $cols = multiRec(
        "SELECT COLUMN_NAME, DATA_TYPE FROM USER_TAB_COLUMNS WHERE TABLE_NAME = :p_tab ORDER BY COLUMN_ID",
        [':p_tab' => $table]
    );
    $pk = eppAuditPkColumns($table);

    $out = [];
    foreach ($cols as $c) {
        $name = (string)$c['COLUMN_NAME'];
        if (!preg_match(EPP_AUDIT_NAME, $name)) {
            continue;
        }
        $type = (string)$c['DATA_TYPE'];
        $out[] = [
            "name"      => $name,
            "type"      => $type,
            "pk"        => in_array($name, $pk, true),
            "auditable" => $name !== 'ID' && !in_array($name, EPP_AUDIT_CHG_COLS, true)
                && !in_array(strtoupper($type), EPP_AUDIT_SKIP_TYPES, true),
        ];
    }
    return $out;
}

/** Primary-key columns of an own table, by position. */
function eppAuditPkColumns(string $table): array
{
    $rows = multiRec(
        "SELECT B.COLUMN_NAME
           FROM USER_CONSTRAINTS A
           JOIN USER_CONS_COLUMNS B ON B.CONSTRAINT_NAME = A.CONSTRAINT_NAME
          WHERE A.CONSTRAINT_TYPE = 'P' AND A.TABLE_NAME = :p_tab
          ORDER BY B.POSITION",
        [':p_tab' => $table]
    );
    return array_map(fn($r) => (string)$r['COLUMN_NAME'], $rows);
}

/** The table the request names, if it can be audited; stops with a field error otherwise. */
function eppAuditTable($table): string
{
    $table = eppAuditName($table);
    if ($table === '' || !in_array($table, eppAuditCandidateTables(), true)) {
        eppAuditFieldError('table', "Please select a valid table.");
    }
    return $table;
}

/** Setup rows of a table, by ID. */
function eppAuditSetup(string $table): array
{
    return multiRec(
        "SELECT ID, TABLE_NAME, TABLE_GROUP_NAME, TABLE_DESC, COLUMN_NAME, COLUMN_DESC, COLUMN_NAME_PK,
                TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS SET_ON, CHG_BY,
                NVL(GET_EMP_NAME(CHG_BY), CHG_BY) AS SET_BY_NAME
           FROM BCS_TRAN_AUDIT_SETUP
          WHERE TABLE_NAME = :p_tab
          ORDER BY ID",
        [':p_tab' => $table]
    );
}

/** Trigger LOG_<table>: {name, exists, status, enabled}. */
function eppAuditTrigger(string $table): array
{
    $name = "LOG_" . $table;
    $rows = multiRec(
        "SELECT T.STATUS AS ENABLED, O.STATUS
           FROM USER_TRIGGERS T
           LEFT JOIN USER_OBJECTS O ON O.OBJECT_NAME = T.TRIGGER_NAME AND O.OBJECT_TYPE = 'TRIGGER'
          WHERE T.TRIGGER_NAME = :p_name",
        [':p_name' => $name]
    );
    return [
        "name"    => $name,
        "exists"  => !empty($rows),
        "status"  => (string)($rows[0]['STATUS'] ?? ''),
        "enabled" => ($rows[0]['ENABLED'] ?? '') === 'ENABLED',
    ];
}

/** Runs one bound statement without committing; returns the rows changed. Throws on failure. */
function eppAuditExec(string $sql, array $binds = []): int
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the query.');
    }
    foreach ($binds as $name => $value) {
        oci_bind_by_name($stmt, $name, $binds[$name]);
    }
    if (!oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt);
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to save.');
    }
    $count = oci_num_rows($stmt);
    oci_free_statement($stmt);

    return $count;
}

/**
 * Rebuilds trigger LOG_<table> from the setup rows, or drops it when there are none.
 * DDL commits, so call this only after the setup change is committed.
 * Throws with Oracle's message when the trigger can't be created.
 */
function eppAuditRebuildTrigger(string $table): void
{
    $setup = eppAuditSetup($table);
    $trigger = "LOG_" . $table;

    if (empty($setup)) {
        if (eppAuditTrigger($table)['exists']) {
            eppAuditExec("DROP TRIGGER {$trigger}");
        }
        return;
    }

    $columns = array_column(eppAuditTableColumns($table), null, 'name');

    // Columns that identify the row in the log, e.g. ID='12' and SITE='HO' (as before).
    $keys = array_values(array_filter(
        array_map('trim', explode(',', (string)$setup[0]['COLUMN_NAME_PK'])),
        fn($c) => isset($columns[$c])
    ));
    if (empty($keys)) {
        $keys = eppAuditPkColumns($table);
    }
    if (empty($keys)) {
        throw new RuntimeException("No row key columns for {$table}.");
    }
    $keyExpr = fn(string $rec) => implode(" || ' and ' || ", array_map(
        fn($k) => "'{$k}=''' || :{$rec}.{$k} || ''''",
        $keys
    ));

    // Who made the change, from the table's own CHG_BY / CHG_USER column.
    $byCol = isset($columns['CHG_BY']) ? 'CHG_BY' : (isset($columns['CHG_USER']) ? 'CHG_USER' : null);
    $byNew = $byCol ? ":new.{$byCol}" : "NULL";
    $byOld = $byCol ? ":old.{$byCol}" : "NULL";

    $audited = [];
    foreach ($setup as $row) {
        $col = strtoupper(trim((string)$row['COLUMN_NAME']));
        if (isset($columns[$col]) && !in_array($col, $audited, true)) {
            $audited[] = $col;
        }
    }
    if (empty($audited)) {
        throw new RuntimeException("None of the audited columns of {$table} exist any more.");
    }

    $updates = '';
    foreach ($audited as $col) {
        $updates .= "
        IF (:old.{$col} <> :new.{$col})
           OR (:old.{$col} IS NULL AND :new.{$col} IS NOT NULL)
           OR (:old.{$col} IS NOT NULL AND :new.{$col} IS NULL) THEN
            INSERT INTO BCS_TRAN_AUDIT_LOG VALUES
                (NULL, '{$table}', '{$col}', :old.{$col}, :new.{$col}, 'U', {$keyExpr('old')}, {$byNew}, SYSDATE);
        END IF;";
    }

    $columnList = implode(', ', $audited);
    eppAuditExec("CREATE OR REPLACE TRIGGER {$trigger}
    AFTER INSERT OR DELETE OR UPDATE OF {$columnList} ON {$table}
    REFERENCING NEW AS NEW OLD AS OLD
    FOR EACH ROW
DECLARE
    ErrorCode VARCHAR2(4000);
BEGIN
    IF DELETING THEN
        INSERT INTO BCS_TRAN_AUDIT_LOG VALUES
            (NULL, '{$table}', NULL, NULL, NULL, 'D', {$keyExpr('old')}, {$byOld}, SYSDATE);
    END IF;

    IF UPDATING THEN{$updates}
    END IF;

    IF INSERTING THEN
        INSERT INTO BCS_TRAN_AUDIT_LOG VALUES
            (NULL, '{$table}', NULL, NULL, NULL, 'I', {$keyExpr('new')}, {$byNew}, SYSDATE);
    END IF;
EXCEPTION
    WHEN OTHERS THEN ErrorCode := SQLCODE;
END;");

    // CREATE TRIGGER succeeds even when the body doesn't compile.
    $state = eppAuditTrigger($table);
    if ($state['status'] !== 'VALID') {
        $errors = multiRec(
            "SELECT TEXT FROM USER_ERRORS WHERE NAME = :p_name AND TYPE = 'TRIGGER' ORDER BY SEQUENCE",
            [':p_name' => $trigger]
        );
        throw new RuntimeException("Trigger {$trigger} is invalid: " . trim((string)($errors[0]['TEXT'] ?? 'unknown error')));
    }
}

/** Latest logged change of each audited column of a table: {COLUMN: {oldValue, newValue, by, byName, on}}. */
function eppAuditLastChanges(string $table): array
{
    $rows = multiRec(
        "SELECT OBJ_COL_NAME, OLD_VALUE, NEW_VALUE, CHG_BY,
                NVL(GET_EMP_NAME(CHG_BY), CHG_BY) AS BY_NAME,
                TO_CHAR(CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS ON_TXT
           FROM (SELECT L.OBJ_COL_NAME, L.OLD_VALUE, L.NEW_VALUE, L.CHG_BY, L.CHG_ON,
                        ROW_NUMBER() OVER (PARTITION BY L.OBJ_COL_NAME ORDER BY L.CHG_ON DESC) AS RN
                   FROM BCS_TRAN_AUDIT_LOG L
                  WHERE L.OBJECT_NAME = :p_tab AND L.OPERATION = 'U')
          WHERE RN = 1",
        [':p_tab' => $table]
    );
    $out = [];
    foreach ($rows ?: [] as $r) {
        $out[strtoupper(trim((string)$r['OBJ_COL_NAME']))] = [
            "oldValue" => (string)($r['OLD_VALUE'] ?? ''),
            "newValue" => (string)($r['NEW_VALUE'] ?? ''),
            "by"       => trim((string)($r['CHG_BY'] ?? '')),
            "byName"   => trim((string)($r['BY_NAME'] ?? '')),
            "on"       => (string)($r['ON_TXT'] ?? ''),
        ];
    }
    return $out;
}

/** Everything the screen shows for one table. */
function eppAuditTableData(string $table): array
{
    $setup = eppAuditSetup($table);
    $columns = eppAuditTableColumns($table);
    $pk = eppAuditPkColumns($table);
    $audited = array_map(fn($r) => strtoupper(trim((string)$r['COLUMN_NAME'])), $setup);
    $last = !empty($setup) ? eppAuditLastChanges($table) : [];

    $keys = !empty($setup)
        ? array_values(array_filter(array_map('trim', explode(',', (string)$setup[0]['COLUMN_NAME_PK']))))
        : $pk;

    return [
        "table"       => $table,
        "group"       => trim((string)($setup[0]['TABLE_GROUP_NAME'] ?? '')),
        "description" => trim((string)($setup[0]['TABLE_DESC'] ?? '')),
        "configured"  => !empty($setup),
        "columns"     => $columns,
        "pkColumns"   => $pk,
        "keyColumns"  => $keys,
        "available"   => array_values(array_map(
            fn($c) => $c['name'],
            array_filter($columns, fn($c) => $c['auditable'] && !in_array($c['name'], $audited, true))
        )),
        "audited"     => array_map(fn($r) => [
            "column"      => strtoupper(trim((string)$r['COLUMN_NAME'])),
            "description" => trim((string)$r['COLUMN_DESC']),
            // When / by whom auditing was set on the column, and the key columns its changes are logged by.
            "setOn"       => $r['SET_ON'],
            "setBy"       => trim((string)($r['SET_BY_NAME'] ?? '')),
            "queryCols"   => implode(', ', array_filter(array_map('trim', explode(',', (string)$r['COLUMN_NAME_PK'])))),
            "lastChange"  => $last[strtoupper(trim((string)$r['COLUMN_NAME']))] ?? null,
        ], $setup),
        "trigger"     => eppAuditTrigger($table),
    ];
}
