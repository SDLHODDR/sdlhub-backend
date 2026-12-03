<?php
/*
 * Audit Log: the tables.
 * Response: { audited: [{ table, description, group, count }], candidates: [table] }
 *   audited     tables with audited columns (BCS_TRAN_AUDIT_SETUP), by table name
 *   candidates  own tables that can be audited (have a CHG_ON / CHG_BY / CHG_USER / CHG_DATE column)
 */

require_once __DIR__ . "/auditLogCommon.php";

try {
    $rows = multiRec(
        "SELECT TABLE_NAME,
                MAX(TABLE_DESC) AS TABLE_DESC,
                MAX(TABLE_GROUP_NAME) AS TABLE_GROUP_NAME,
                COUNT(*) AS CNT
           FROM BCS_TRAN_AUDIT_SETUP
          GROUP BY TABLE_NAME
          ORDER BY TABLE_NAME"
    );

    apiResponse(true, "Tables loaded.", [
        "audited" => array_map(fn($r) => [
            "table"       => trim((string)$r['TABLE_NAME']),
            "description" => trim((string)$r['TABLE_DESC']),
            "group"       => trim((string)$r['TABLE_GROUP_NAME']),
            "count"       => (int)$r['CNT'],
        ], $rows),
        "candidates" => eppAuditCandidateTables(),
    ]);
} catch (Throwable $e) {
    error_log("getAuditTables: " . $e->getMessage());
    apiResponse(false, "Unable to load the tables.", null, 500);
}
