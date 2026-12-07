<?php
/*
 * Deletes a row of a list: envState / envSeq (key = the environment) or baseSeq (key = the
 * tax code). Rates are kept (they are the tax set's history).
 * Request:  POST { section, key, id }
 * Response: { env } or { taxCode }
 */

require_once __DIR__ . "/taxSetupCommon.php";

const EPP_TAX_DELETABLE = [
    'envState' => ['BCS_TAX_ENV_STATE', 'TAX_ENV', 'State row'],
    'envSeq'   => ['BCS_TAX_ENV_SEQ', 'TAX_ENV', 'Sequence row'],
    'baseSeq'  => ['BCS_TAX_BASED_SEQ', 'TAX_BASE', 'Tax base sequence row'],
];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppTaxAccess($empCode, true);
    $section = (string)($data['section'] ?? '');
    $key = mb_strtoupper(trim((string)($data['key'] ?? '')));
    $id = trim((string)($data['id'] ?? ''));
    if (!isset(EPP_TAX_DELETABLE[$section]) || $key === '' || !ctype_digit($id)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    [$table, $keyCol, $noun] = EPP_TAX_DELETABLE[$section];

    $binds = [':p_id' => $id, ':p_key' => $key];
    $n = eppTaxExec("DELETE FROM {$table} WHERE ID = TO_NUMBER(:p_id) AND {$keyCol} = :p_key", $binds);
    if ($n !== 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This row no longer exists. Please reload.", null, 404);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "{$noun} deleted.", $section === 'baseSeq' ? ['taxCode' => eppTaxCodeGet($key)] : ['env' => eppTaxEnvGet($key)]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("deleteTaxRow: " . $e->getMessage());
    apiResponse(false, "Unable to delete. Please try again.", null, 500);
}
