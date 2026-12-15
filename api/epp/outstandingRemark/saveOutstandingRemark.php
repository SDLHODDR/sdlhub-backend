<?php
/*
 * Outstanding Remarks: save the remarks entered today.
 * Request:  POST { asOn, cutoff, manager, remarks: { <cust code>: "text" } }  (changed ones)
 * For each customer, as the old page: today's rows of this user are replaced; when the
 * remark is not empty two rows are added (cut-off: overdue amount, no remark; As On:
 * current amount + remark). Amounts are worked out again here. All or nothing.
 * Response: the list again (same shape as getOutstandingRemark.php with load=1).
 */

require_once __DIR__ . "/outstandingRemarkCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_OSR_PROC, EPP_OSR_SCREEN, null, true);
$ctx = eppOsrContext();
$site = (string)$ctx['site'];

$asOn = eppOsrDate($data['asOn'] ?? '');
$cutoff = eppOsrDate($data['cutoff'] ?? '');
eppOsrCheckDates($cutoff, $asOn);

$remarks = is_array($data['remarks'] ?? null) ? $data['remarks'] : [];
if (!$remarks) {
    apiResponse(false, "No remark was changed.", null, 400);
}
if (count($remarks) > 2000) {
    apiResponse(false, "Too many customers at a time.", null, 400);
}
$clean = [];
foreach ($remarks as $code => $text) {
    $code = trim((string)$code);
    $text = trim(str_replace("\r\n", "\n", (string)$text));
    if ($code === '' || mb_strlen($code) > 10) {
        apiResponse(false, "Invalid customer.", null, 400);
    }
    if (strlen($text) > EPP_OSR_REMARK_MAX) {
        apiResponse(false, "A remark can be at most " . EPP_OSR_REMARK_MAX . " characters ({$code}).", null, 400, ["remark_{$code}" => "At most " . EPP_OSR_REMARK_MAX . " characters."]);
    }
    $clean[$code] = $text;
}

try {
    $ownOnly = eppOsrHasOwn($empCode);
    $manager = $ownOnly ? $empCode : trim((string)($data['manager'] ?? ''));

    // Only customers of the list (the manager's, or all for All).
    $allowed = array_column(multiRec(
        "SELECT DISTINCT TRIM(CUST_CODE) AS C FROM BCS_CUST_EMP WHERE EMP_CODE = NVL(:p_mgr, EMP_CODE)",
        [':p_mgr' => $manager]
    ) ?: [], 'C');
    $bad = array_diff(array_keys($clean), $allowed);
    if ($bad) {
        apiResponse(false, "Customer " . reset($bad) . " is not in the list. Please reload.", null, 409);
    }

    $amounts = eppOsrAmounts($site, $manager, $cutoff, $asOn, array_keys($clean));
    $by = mb_substr($empCode, 0, 10);

    foreach ($clean as $code => $text) {
        $b = [':p_emp' => $by, ':p_cust' => $code];
        eppItemExec("DELETE FROM BCS_CUST_EMP_REMARKS WHERE REM_DATE = TRUNC(SYSDATE) AND EMP_CODE = :p_emp AND CUST_CODE = :p_cust", $b);
        if ($text === '') {
            continue;
        }
        [$over, $cur] = $amounts[$code] ?? [0, 0];
        $r1 = [':p_cust' => $code, ':p_emp' => $by, ':p_bal' => $cutoff, ':p_amt' => (string)round($over)];
        eppItemExec(
            "INSERT INTO BCS_CUST_EMP_REMARKS (CUST_CODE, EMP_CODE, BAL_DATE, REMARKS, AMOUNT, REM_DATE)
             VALUES (:p_cust, :p_emp, TO_DATE(:p_bal, 'YYYY-MM-DD'), NULL, TO_NUMBER(:p_amt), TRUNC(SYSDATE))",
            $r1
        );
        $r2 = [':p_cust' => $code, ':p_emp' => $by, ':p_bal' => $asOn, ':p_rem' => $text, ':p_amt' => (string)round($cur)];
        eppItemExec(
            "INSERT INTO BCS_CUST_EMP_REMARKS (CUST_CODE, EMP_CODE, BAL_DATE, REMARKS, AMOUNT, REM_DATE)
             VALUES (:p_cust, :p_emp, TO_DATE(:p_bal, 'YYYY-MM-DD'), :p_rem, TO_NUMBER(:p_amt), TRUNC(SYSDATE))",
            $r2
        );
    }
    oci_commit($sql___func___con);

    $n = count($clean);
    apiResponse(true, $n === 1 ? "1 remark saved." : "{$n} remarks saved.", [
        'loaded' => true,
        'asOn'   => $asOn,
        'cutoff' => $cutoff,
        'manager'=> $manager,
        'rows'   => eppOsrRows($site, $manager, $cutoff, $asOn, $empCode),
    ]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveOutstandingRemark: " . $e->getMessage());
    apiResponse(false, "Unable to save the remarks. Nothing was changed.", null, 500);
}
