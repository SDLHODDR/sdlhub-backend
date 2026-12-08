<?php
/*
 * The amounts already saved for a period + AD code (shown before / instead of an upload).
 * Request: GET ?period=&adCode=
 * Response: { period, adCode, rows: [{code, name, amount, confirmed, changedOn, changedBy}] }
 */

require_once __DIR__ . "/monthAdCommon.php";

try {
    eppMadAccess($empCode);
    [$period, $adCode] = eppMadPick($_GET);
    $rows = array_map(fn($r) => [
        'code'      => trim((string)$r['EMP_CODE']),
        'name'      => trim((string)($r['NAME'] ?? '')),
        'amount'    => eppMadNum($r['AMOUNT']),
        'confirmed' => trim((string)($r['CONFIRMED'] ?? '')) === 'Y',
        'changedOn' => (string)($r['CHANGED_ON'] ?? ''),
        'changedBy' => trim((string)($r['CHANGED_BY'] ?? '')),
    ], multiRec(
        "SELECT M.EMP_CODE, TRIM(E.EMP_FNAME) || ' ' || TRIM(E.EMP_LNAME) AS NAME, M.AMOUNT, M.CONFIRMED,
                TO_CHAR(M.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHANGED_ON, NVL(GET_EMP_NAME(M.CHG_BY), M.CHG_BY) AS CHANGED_BY
           FROM " . EPP_MAD_TABLE . " M
           LEFT JOIN BCS_EMPLOYEE E ON TRIM(E.EMP_CODE) = TRIM(M.EMP_CODE)
          WHERE TRIM(M.MONTH_CODE) = :p_prd AND TRIM(M.AD_CODE) = :p_ad
          ORDER BY M.EMP_CODE",
        [':p_prd' => $period, ':p_ad' => $adCode]
    ) ?: []);
    apiResponse(true, "OK", ['period' => $period, 'adCode' => $adCode, 'rows' => $rows]);
} catch (Throwable $e) {
    error_log("getMonthAdSaved: " . $e->getMessage());
    apiResponse(false, "Unable to load the saved amounts. Please try again.", null, 500);
}
