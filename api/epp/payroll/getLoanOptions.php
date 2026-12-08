<?php
/*
 * Lists that depend on another field.
 * Request: GET ?kind=scheme&scheme=  -> { interest, acct, cctr, cctrs }  (the scheme's defaults)
 *          GET ?kind=cctr&acct=      -> [{value, label}]                 (the account's cost centers)
 */

require_once __DIR__ . "/loanCommon.php";

try {
    eppLoanAccess($empCode);
    $kind = (string)($_GET['kind'] ?? '');
    if ($kind === 'scheme') {
        $scheme = eppLoanScheme(mb_strtoupper(trim((string)($_GET['scheme'] ?? ''))));
        if (!$scheme) {
            apiResponse(false, "Scheme not found.", null, 404);
        }
        apiResponse(true, "OK", [
            'interest' => $scheme['interest'], 'acct' => $scheme['acct'], 'cctr' => $scheme['cctr'],
            'cctrs'    => eppVndCctrs($scheme['acct']),
        ]);
    }
    if ($kind === 'cctr') {
        apiResponse(true, "OK", eppVndCctrs(mb_strtoupper(trim((string)($_GET['acct'] ?? '')))));
    }
    apiResponse(false, "Invalid request.", null, 400);
} catch (Throwable $e) {
    error_log("getLoanOptions: " . $e->getMessage());
    apiResponse(false, "Unable to load the list. Please try again.", null, 500);
}
