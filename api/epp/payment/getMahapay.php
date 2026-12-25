<?php
/*
 * Payment > Mahapay Upload (see mhCommon.php).
 * Request:  GET [?date=YYYY-MM-DD]   { context, access, date, payments: [{id, bank, party, salary, remarks, net, state, statusText,
 *                                      uploaded, pendingWith, canPick, problem}], total }   (default today)
 */

require_once __DIR__ . "/mhCommon.php";

try {
    $access = eppMhAccess($empCode);
    $ctx = eppVchContext();
    apiResponse(true, "", eppMhPage($ctx, $access, eppMhDate($_GET['date'] ?? '')));
} catch (Throwable $e) {
    eppAcFail($e, "getMahapay", "Unable to load the Maha Pay payments.");
}
