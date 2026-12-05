<?php
/*
 * Masters the logged-in user may edit (their EPP profiles).
 * Request:  ?kind=master|code   (default master)
 * Response: { kind, hasCode, tables: [{ tab, title }] }
 */

require_once __DIR__ . "/eppMasterCommon.php";

try {
    $kind = eppMasterKind($_GET['kind'] ?? '');

    apiResponse(true, "Masters loaded.", [
        "kind"    => $kind,
        "hasCode" => EPP_MASTER_KINDS[$kind]['hasCode'],
        "tables"  => eppMasterTables($kind, $empCode),
    ]);
} catch (Throwable $e) {
    error_log("getEppMasterTables: " . $e->getMessage());
    apiResponse(false, "Unable to load the masters.", null, 500);
}
