<?php
/*
 * Income Tax Other Heads: the list.
 * Request:  GET  -> { types: [{value, label}], rows }
 */

require_once __DIR__ . "/itaxCommon.php";

eppItemAccess($empCode, EPP_ITH_PROC, EPP_ITH_SCREEN);
try {
    $types = [['value' => 'A', 'label' => 'Allowance'], ['value' => 'D', 'label' => 'Deduction']];
    apiResponse(true, EPP_ITH_SCREEN, ['types' => $types, 'rows' => eppIthList()]);
} catch (Throwable $e) {
    error_log("getItaxHeads: " . $e->getMessage());
    apiResponse(false, "Unable to load the income tax heads.", null, 500);
}
