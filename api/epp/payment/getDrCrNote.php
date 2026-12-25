<?php
/*
 * Payment > Debit / Credit Note Pay (see dnCommon.php).
 * Request:  GET                  { context, access, suppliers }
 *           GET ?supp=<code>     the same with supp, notes
 *           GET ?id=<TRAN_ID>    { note {..., lines} }   the details popup
 */

require_once __DIR__ . "/dnCommon.php";

try {
    $access = eppDnAccess($empCode);
    $ctx = eppVchContext();
    if (isset($_GET['id'])) {
        $dn = eppDnRow(eppItemText($_GET['id']), $ctx['site']);
        if (!$dn) {
            apiResponse(false, "This note isn't one of {$ctx['site']}'s.", null, 404);
        }
        apiResponse(true, "", ['note' => eppDnView($dn, $access, $ctx)]);
    }
    apiResponse(true, "", eppDnPage($ctx, $access, eppItemText($_GET['supp'] ?? '')));
} catch (Throwable $e) {
    eppAcFail($e, "getDrCrNote", "Unable to load the debit notes.");
}
