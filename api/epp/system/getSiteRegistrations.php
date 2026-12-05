<?php
/*
 * Sites: the registrations of one site (BCS_SITE_REGNO), as the old site.php listed them.
 * Request:  GET ?code=<site code>
 * Response: [{refCode, refName, regNo, regDate, usage, display}]
 */

require_once __DIR__ . "/codeTableCommon.php";

try {
    eppCtKind('site', $empCode);
    $code = (string)($_GET['code'] ?? '');
    if ($code === '') {
        apiResponse(false, "Please select a site.", null, 400);
    }

    $rows = multiRec(
        "SELECT R.REF_CODE, C.REG_DESC, R.REG_NO, TO_CHAR(R.REG_DATE, 'DD-Mon-YYYY') AS REG_DATE_TXT,
                R.USAGE_DESC, R.ENABLED
           FROM BCS_SITE_REGNO R
           LEFT JOIN BCS_REG_REF_CODE C ON C.REG_CODE = R.REF_CODE
          WHERE R.SITE_CODE = :p_code
          ORDER BY R.REF_CODE",
        [':p_code' => $code]
    );

    apiResponse(true, "Registrations loaded.", array_map(fn($r) => [
        'refCode' => trim((string)$r['REF_CODE']),
        'refName' => trim((string)($r['REG_DESC'] ?? '')),
        'regNo'   => trim((string)$r['REG_NO']),
        'regDate' => (string)($r['REG_DATE_TXT'] ?? ''),
        'usage'   => trim((string)($r['USAGE_DESC'] ?? '')),
        'display' => trim((string)$r['ENABLED']) === 'Y' ? 'Yes' : 'No',
    ], $rows ?: []));
} catch (Throwable $e) {
    error_log("getSiteRegistrations: " . $e->getMessage());
    apiResponse(false, "Unable to load the registrations.", null, 500);
}
