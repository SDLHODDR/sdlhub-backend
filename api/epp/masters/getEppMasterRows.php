<?php
/*
 * Rows of one master.
 * Request:  ?kind=master|code&tab=TABLE_NAME
 * Response: { kind, hasCode, tab, title, codeMax, descMax, rows: [{ id, [code,] description }] }
 */

require_once __DIR__ . "/eppMasterCommon.php";

try {
    $kind = eppMasterKind($_GET['kind'] ?? '');
    $table = eppMasterTable($kind, $empCode, $_GET['tab'] ?? '');

    apiResponse(true, "Master loaded.", [
        "kind"    => $kind,
        "hasCode" => $table['hasCode'],
        "tab"     => $table['tab'],
        "title"   => $table['title'],
        "codeMax" => $table['codeMax'],
        "descMax" => $table['descMax'],
        "rows"    => eppMasterRows($table),
    ]);
} catch (Throwable $e) {
    error_log("getEppMasterRows: " . $e->getMessage());
    apiResponse(false, "Unable to load the master.", null, 500);
}
