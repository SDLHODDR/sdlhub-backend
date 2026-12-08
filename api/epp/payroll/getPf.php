<?php
/*
 * An employee's PF ledger.
 * Request: GET ?emp=
 * Response: { employee, hasOpening, rows: [{id, opening, prd, label, rate, pf, epf, wpf, wepf, efpf}],
 *             totals: {pf, epf, wpf, wepf, efpf}, lastMonth, monthRows, uptoOptions, upto }
 */

require_once __DIR__ . "/pfCommon.php";

try {
    eppPfAccess($empCode);
    apiResponse(true, "OK", eppPfGet(eppPfRequireEmployee($_GET['emp'] ?? '', $empCode)));
} catch (Throwable $e) {
    error_log("getPf: " . $e->getMessage());
    apiResponse(false, "Unable to load the PF details. Please try again.", null, 500);
}
