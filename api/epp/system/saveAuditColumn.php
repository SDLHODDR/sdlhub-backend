<?php
/*
 * Audit Log: adds an audited column to a table and rebuilds the table's trigger.
 * Request:  POST { table, group, description, column, columnDesc, keyColumns: [column] }
 * Response: the table, as getAuditTable.php gives it
 *
 * Group name, table description and row-key columns belong to the table: saving them
 * updates every setup row of the table, so they stay the same for all its columns.
 * Primary-key columns are always part of the row key (as before).
 */

require_once __DIR__ . "/auditLogCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $clean = fn($v) => trim(preg_replace('/\s+/u', ' ', (string)$v));

    $table = eppAuditTable($data['table'] ?? '');
    $group = $clean($data['group'] ?? '');
    $description = $clean($data['description'] ?? '');
    $column = eppAuditName($data['column'] ?? '');
    $columnDesc = $clean($data['columnDesc'] ?? '');

    /* ---------- checks ---------- */
    $sizes = array_column(multiRec(
        "SELECT COLUMN_NAME, CHAR_LENGTH FROM ALL_TAB_COLUMNS
          WHERE TABLE_NAME = 'BCS_TRAN_AUDIT_SETUP'
            AND OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA')"
    ), 'CHAR_LENGTH', 'COLUMN_NAME');
    $tooLong = fn($col, $value) => !empty($sizes[$col]) && mb_strlen($value) > (int)$sizes[$col];

    $errors = [];
    if ($group === '') {
        $errors['group'] = "Please enter the table group name.";
    } elseif ($tooLong('TABLE_GROUP_NAME', $group)) {
        $errors['group'] = "Group name can be at most {$sizes['TABLE_GROUP_NAME']} characters.";
    }
    if ($description === '') {
        $errors['description'] = "Please enter the table description.";
    } elseif ($tooLong('TABLE_DESC', $description)) {
        $errors['description'] = "Table description can be at most {$sizes['TABLE_DESC']} characters.";
    }

    $tableData = eppAuditTableData($table);
    if ($column === '') {
        $errors['column'] = "Please select the column.";
    } elseif (!in_array($column, $tableData['available'], true)) {
        $errors['column'] = in_array($column, array_column($tableData['audited'], 'column'), true)
            ? "{$column} is already audited."
            : "{$column} can't be audited.";
    }
    if ($columnDesc === '') {
        $errors['columnDesc'] = "Please enter the column description.";
    } elseif ($tooLong('COLUMN_DESC', $columnDesc)) {
        $errors['columnDesc'] = "Column description can be at most {$sizes['COLUMN_DESC']} characters.";
    }

    // Row key: the primary key plus the ticked columns, in table order.
    $names = array_column($tableData['columns'], 'name');
    $picked = array_map('eppAuditName', (array)($data['keyColumns'] ?? []));
    $keys = array_values(array_filter(
        $names,
        fn($n) => in_array($n, $tableData['pkColumns'], true) || in_array($n, $picked, true)
    ));
    $keyList = implode(',', $keys);
    if (empty($keys)) {
        $errors['keyColumns'] = "Please tick at least one column that identifies a row.";
    } elseif ($tooLong('COLUMN_NAME_PK', $keyList)) {
        $errors['keyColumns'] = "Too many row key columns.";
    }

    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    /* ---------- save ---------- */
    eppAuditExec(
        "INSERT INTO BCS_TRAN_AUDIT_SETUP
             (TABLE_NAME, TABLE_GROUP_NAME, COLUMN_NAME, TABLE_DESC, COLUMN_DESC, CHG_ON, CHG_BY, COLUMN_NAME_PK)
         VALUES (:p_tab, :p_group, :p_col, :p_tab_desc, :p_col_desc, SYSDATE, :p_emp_code, :p_keys)",
        [
            ':p_tab' => $table, ':p_group' => $group, ':p_col' => $column, ':p_tab_desc' => $description,
            ':p_col_desc' => $columnDesc, ':p_emp_code' => $empCode, ':p_keys' => $keyList,
        ]
    );
    eppAuditExec(
        "UPDATE BCS_TRAN_AUDIT_SETUP
            SET TABLE_GROUP_NAME = :p_group, TABLE_DESC = :p_tab_desc, COLUMN_NAME_PK = :p_keys
          WHERE TABLE_NAME = :p_tab",
        [':p_group' => $group, ':p_tab_desc' => $description, ':p_keys' => $keyList, ':p_tab' => $table]
    );
    oci_commit($sql___func___con);

    try {
        eppAuditRebuildTrigger($table);
    } catch (Throwable $e) {
        // Take the column back out so the setup matches the trigger, then report.
        error_log("saveAuditColumn trigger {$table}: " . $e->getMessage());
        eppAuditExec(
            "DELETE FROM BCS_TRAN_AUDIT_SETUP WHERE TABLE_NAME = :p_tab AND COLUMN_NAME = :p_col",
            [':p_tab' => $table, ':p_col' => $column]
        );
        oci_commit($sql___func___con);
        try {
            eppAuditRebuildTrigger($table);
        } catch (Throwable $ignored) {
            error_log("saveAuditColumn restore {$table}: " . $ignored->getMessage());
        }
        apiResponse(false, "The audit trigger couldn't be created, so {$column} was not added. " . $e->getMessage(), null, 500);
    }

    apiResponse(true, "Saved successfully.", eppAuditTableData($table));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveAuditColumn: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
