<?php
/*
 * Saves the limits changed in the list (old it_return_setup_sv.php?saveAgeData, which saved
 * every row). A blank limit clears it.
 * Request: POST { limits: { id: value } }
 * Response: { rows }. Errors per row come back in `errors` ({id: message}, 400).
 */

require_once __DIR__ . "/itSetupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppItsAccess($empCode, true);
    $limits = is_array($data['limits'] ?? null) ? $data['limits'] : [];
    if (!$limits) {
        apiResponse(false, "No limit was changed.", null, 400);
    }
    $size = eppVndSizes([EPP_ITS_TABLE])[EPP_ITS_TABLE]['LIMIT'] ?? null;
    $errors = [];
    $values = [];
    foreach ($limits as $id => $raw) {
        $id = trim((string)$id);
        if (!ctype_digit($id)) {
            apiResponse(false, "Invalid request.", null, 400);
        }
        $values[$id] = eppVndValue($errors, $id, 'Limit', $raw, $size, 'number');
    }
    eppVndStopOnErrors($errors);

    $done = 0;
    foreach ($values as $id => $value) {
        $binds = [':p_limit' => $value, ':p_row_id' => $id];
        $done += eppTaskExec("UPDATE " . EPP_ITS_TABLE . " SET LIMIT = TO_NUMBER(:p_limit) WHERE ID = :p_row_id", $binds);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "{$done} limit(s) saved.", ['rows' => eppItsRows()]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveItLimits: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
