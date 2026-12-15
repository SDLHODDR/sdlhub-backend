<?php
/*
 * Outstanding Remarks: the remarks history of one customer (old cust_rem_log.php), newest
 * first. Amount = the remark row's amount plus the overdue row saved with it.
 * Request:  GET ?cust=<cust code>
 * Response: { custCode, custName, rows: [{balDate, remDate, empCode, empName, amount, remark}] }
 */

require_once __DIR__ . "/outstandingRemarkCommon.php";

eppItemAccess($empCode, EPP_OSR_PROC, EPP_OSR_SCREEN);
$cust = trim((string)($_GET['cust'] ?? ''));
if ($cust === '' || mb_strlen($cust) > 10) {
    apiResponse(false, "Invalid customer.", null, 400);
}

try {
    $c = multiRec("SELECT CUST_NAME FROM BCS_CUSTOMER WHERE CUST_CODE = :p_cust", [':p_cust' => $cust])[0] ?? null;
    $rows = multiRec(
        "SELECT TO_CHAR(R.BAL_DATE, 'YYYY-MM-DD') AS BAL, TO_CHAR(R.REM_DATE, 'YYYY-MM-DD') AS REM, R.EMP_CODE, R.REMARKS,
                NVL(R.AMOUNT, 0) + NVL((SELECT SUM(D.AMOUNT) FROM BCS_CUST_EMP_REMARKS D
                                         WHERE D.CUST_CODE = R.CUST_CODE AND D.EMP_CODE = R.EMP_CODE
                                           AND D.REM_DATE = R.REM_DATE AND D.REMARKS IS NULL), 0) AS AMT,
                (SELECT MAX(TRIM(E.EMP_FNAME || ' ' || E.EMP_LNAME)) FROM BCS_EMPLOYEE E WHERE E.EMP_CODE = R.EMP_CODE) AS EMP_NAME
           FROM BCS_CUST_EMP_REMARKS R
          WHERE R.CUST_CODE = :p_cust AND R.REMARKS IS NOT NULL
          ORDER BY R.REM_DATE DESC, R.ID DESC",
        [':p_cust' => $cust]
    ) ?: [];
    apiResponse(true, "OK", [
        'custCode' => $cust,
        'custName' => html_entity_decode(trim((string)($c['CUST_NAME'] ?? '')), ENT_QUOTES, 'UTF-8'),
        'rows'     => array_map(fn($r) => [
            'balDate' => (string)$r['BAL'],
            'remDate' => (string)$r['REM'],
            'empCode' => trim((string)$r['EMP_CODE']),
            'empName' => html_entity_decode(trim((string)($r['EMP_NAME'] ?? '')), ENT_QUOTES, 'UTF-8'),
            'amount'  => round((float)$r['AMT'], 2),
            'remark'  => html_entity_decode((string)$r['REMARKS'], ENT_QUOTES, 'UTF-8'),
        ], $rows),
    ]);
} catch (Throwable $e) {
    error_log("getOutstandingRemarkLog: " . $e->getMessage());
    apiResponse(false, "Unable to load the remarks history.", null, 500);
}
