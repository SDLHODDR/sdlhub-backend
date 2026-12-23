<?php
/*
 * Expense Setup: the setups and the form's lists, one setup, or an account's cost centres.
 * Request:  GET                -> { list, options, sizes }
 *           GET ?id=           -> { setup: { id, descr, type, accounts, columns } }
 *           GET ?cctrs=<acct>  -> { cctrs }
 */

require_once __DIR__ . "/expSetupCommon.php";

try {
    if (isset($_GET['cctrs'])) {
        apiResponse(true, "Loaded.", ['cctrs' => eppItemCctrs(eppItemText($_GET['cctrs']))]);
    }
    if (isset($_GET['id'])) {
        apiResponse(true, "Loaded.", ['setup' => eppExpNeedSetup(trim((string)$_GET['id']))]);
    }
    apiResponse(true, "Loaded.", ['list' => eppExpList(), 'options' => eppExpOptions(), 'sizes' => eppExpSizes()]);
} catch (Throwable $e) {
    eppAcFail($e, "getExpSetup", "Unable to load the expense setup.");
}
