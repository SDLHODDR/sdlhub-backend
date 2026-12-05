<?php
/*
 * Audit Log: one table.
 * Request:  GET ?table=
 * Response: { table, group, description, configured, columns: [{ name, type, pk, auditable }],
 *             pkColumns, keyColumns, available: [column],
 *             audited: [{ column, description, lastChange: { oldValue, newValue, by, byName, on } | null }],
 *             trigger: { name, exists, status, enabled } }
 */

require_once __DIR__ . "/auditLogCommon.php";

try {
    $table = eppAuditTable($_GET['table'] ?? '');
    apiResponse(true, "Table loaded.", eppAuditTableData($table));
} catch (Throwable $e) {
    error_log("getAuditTable: " . $e->getMessage());
    apiResponse(false, "Unable to load the table.", null, 500);
}
