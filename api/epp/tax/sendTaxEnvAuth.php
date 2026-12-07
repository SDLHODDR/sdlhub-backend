<?php
/*
 * Sends a tax environment for authorization: raises (or refreshes) its tax_environments task.
 * The task covers the environment and every pending tax code (with its base, set and rates)
 * in its sequence; authorizing sets them Active (eppTaskFlow.php, EPP_TASK_RECORDS).
 * Request:  POST { code }
 * Response: { env }
 */

require_once __DIR__ . "/taxSetupCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppTaxAccess($empCode, true);
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $env = $code === '' ? null : eppTaxEnvGet($code);
    if (!$env) {
        apiResponse(false, "This tax environment no longer exists. Please reload.", null, 404);
    }
    if (empty($env['seqs'])) {
        apiResponse(false, "Add the tax code sequence before sending the environment for authorization.", null, 400);
    }

    $taskId = eppTaskRaise(EPP_TAX_TASK, $env['code'], $env['code'] . ' - ' . $env['descr'], $empCode);
    if ($taskId === null) {
        oci_rollback($sql___func___con);
        apiResponse(false, "The Tax Environments authorization task isn't set up. Please contact IT.", null, 500);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Sent for authorization.", ['env' => eppTaxEnvGet($env['code'])]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("sendTaxEnvAuth: " . $e->getMessage());
    apiResponse(false, "Unable to send for authorization. Please try again.", null, 500);
}
