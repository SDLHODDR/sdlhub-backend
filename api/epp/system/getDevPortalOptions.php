<?php
/*
 * Development Portal: form options.
 * Response: { types: [{value,label}], statuses: [{value,label}], isAdmin,
 *             mine: [{value, label "ID - TYPE - TITLE"}] (own points, newest first, for the search box),
 *             titleMax, descMax }
 */

require_once __DIR__ . "/devPortalCommon.php";

try {
    $mine = multiRec(
        "SELECT ID, QTYPE, QLABEL FROM BCS_SUPPORT_Q WHERE TRIM(CHG_BY) = :p_emp_code ORDER BY ID DESC",
        [':p_emp_code' => $empCode]
    );
    $toOptions = fn(array $map) => array_map(fn($v, $l) => ["value" => $v, "label" => $l], array_keys($map), $map);

    apiResponse(true, "Options loaded.", [
        "types"    => $toOptions(DEV_TYPES),
        "statuses" => $toOptions(DEV_STATUS),
        "isAdmin"  => devIsAdmin($empCode),
        "mine"     => array_map(fn($r) => [
            "value" => (int)$r['ID'],
            "label" => $r['ID'] . " - " . $r['QTYPE'] . " - " . trim((string)$r['QLABEL']),
        ], $mine),
        "titleMax" => eppMasterColumnSize('BCS_SUPPORT_Q', 'QLABEL') ?: 100,
        "descMax"  => eppMasterColumnSize('BCS_SUPPORT_Q_LOG', 'QDESCR') ?: 1000,
        "docMaxFiles" => DEV_DOC_MAX_FILES,
    ]);
} catch (Throwable $e) {
    error_log("getDevPortalOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the development portal.", null, 500);
}
