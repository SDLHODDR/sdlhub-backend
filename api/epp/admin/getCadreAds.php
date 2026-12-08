<?php
/*
 * A pay table + cadre's allowances and deductions.
 * Request: GET ?payTable=&cadre=
 * Response: { payTable, cadre, rows: [{id, AD_CODE, DESCR, EFF_DATE, EXP_DATE, AMOUNT, confirmed, status}],
 *             available: AD codes that can be added }
 */

require_once __DIR__ . "/cadreAdCommon.php";

try {
    eppCadAccess($empCode);
    [$payTable, $cadre] = eppCadPair(
        mb_strtoupper(trim((string)($_GET['payTable'] ?? ''))),
        mb_strtoupper(trim((string)($_GET['cadre'] ?? '')))
    );
    apiResponse(true, "OK", eppCadGet($payTable, $cadre));
} catch (Throwable $e) {
    error_log("getCadreAds: " . $e->getMessage());
    apiResponse(false, "Unable to load the data. Please try again.", null, 500);
}
