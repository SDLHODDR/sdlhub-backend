<?php
/*
 * Audit Log: stops auditing a column and rebuilds the table's trigger (dropped when it was
 * the last column), as before.
 * Request:  POST { table, column }
 * Response: the table, as getAuditTable.php gives it
 */

require_once __DIR__ . "/auditLogCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    $table = eppAuditTable($data['table'] ?? '');
    $column = eppAuditName($data['column'] ?? '');
    if ($column === '') {
        apiResponse(false, "Please select the column.", null, 400);
    }

    $removed = eppAuditExec(
        "DELETE FROM BCS_TRAN_AUDIT_SETUP WHERE TABLE_NAME = :p_tab AND COLUMN_NAME = :p_col",
        [':p_tab' => $table, ':p_col' => $column]
    );
    if ($removed < 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "{$column} is not audited any more. Please reload.", null, 404);
    }
    oci_commit($sql___func___con);

    try {
        eppAuditRebuildTrigger($table);
    } catch (Throwable $e) {
        error_log("deleteAuditColumn trigger {$table}: " . $e->getMessage());
        apiResponse(false, "{$column} was removed, but the audit trigger couldn't be rebuilt. " . $e->getMessage(), null, 500);
    }

    apiResponse(true, "Deleted successfully.", eppAuditTableData($table));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteAuditColumn: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}
