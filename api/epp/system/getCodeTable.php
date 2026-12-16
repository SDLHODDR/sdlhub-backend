<?php
/*
 * Code table screens (State, Station, Country, Currency, Transaction Reference, Dist Order A/c Inst): the form setup, select options and the records.
 * Request:  GET ?kind=state|station|country|currency|tranref|distorder|finent|site|location
 * Response: { config: {kind, title, keyLabel, keyMax, fields: [{name, label, type, required, max, options}]},
 *             options: {name: [{value, label}]}, list: [{code, label}] }
 */

require_once __DIR__ . "/codeTableCommon.php";

try {
    $cfg = eppCtKind($_GET['kind'] ?? '', $empCode);
    apiResponse(true, "Loaded.", [
        'config'  => eppCtPublic($cfg),
        'options' => eppCtOptions($cfg),
        'list'    => eppCtList($cfg),
    ]);
} catch (Throwable $e) {
    error_log("getCodeTable: " . $e->getMessage());
    apiResponse(false, "Unable to load the records.", null, 500);
}
