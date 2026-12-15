<?php
/*
 * Income Tax Verify: Send Remarks / Verify of one employee's year (old it_verify_sv.php).
 * Request:  POST { fy, emp, action: "remarks" | "verify", remarks }
 *   remarks: saves REMARKS and ACTIONED_BY = the user;
 *   verify:  sets STATUS 'A' (the remarks are kept as they are, as the old page).
 * Only for an employee of the user's list, not verified yet.
 * Response: { row }
 */

require_once __DIR__ . "/itaxCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_ITV_PROC, EPP_ITV_SCREEN, null, true);

$fy = trim((string)($data['fy'] ?? ''));
$emp = trim((string)($data['emp'] ?? ''));
$action = trim((string)($data['action'] ?? ''));
$remarks = trim((string)($data['remarks'] ?? ''));
if (!in_array($action, ['remarks', 'verify'], true)) {
    apiResponse(false, "Invalid action.", null, 400);
}
if (!in_array($fy, eppItvYears(), true)) {
    apiResponse(false, "Please select a financial year.", null, 400);
}
$row = $emp !== '' ? (eppItvRows($fy, $empCode, $emp)[0] ?? null) : null;
if (!$row) {
    apiResponse(false, "This employee is not in your list. Please reload.", null, 404);
}
if ($row['verified']) {
    apiResponse(false, "This employee's income tax is already verified.", null, 409);
}
if ($action === 'remarks') {
    if ($remarks === '') {
        apiResponse(false, "Please enter the remarks.", null, 400, ['remarks' => "Please enter the remarks."]);
    }
    if (mb_strlen($remarks) > 500) {
        apiResponse(false, "Remarks can be at most 500 characters.", null, 400, ['remarks' => "Remarks can be at most 500 characters."]);
    }
}

try {
    $b = [':p_fy' => $fy, ':p_emp' => $emp];
    if ($action === 'remarks') {
        $b += [':p_rem' => $remarks, ':p_by' => mb_substr($empCode, 0, 20)];
        $sql = "UPDATE BCS_ITAX_EMP_REGIME SET REMARKS = :p_rem, ACTIONED_BY = :p_by";
    } else {
        $sql = "UPDATE BCS_ITAX_EMP_REGIME SET STATUS = 'A'";
    }
    $sql .= " WHERE TRIM(FY) = :p_fy AND EMP_ID = (SELECT ID FROM BCS_EMPLOYEE WHERE TRIM(EMP_CODE) = :p_emp)
                AND NVL(STATUS, ' ') <> 'A'";
    if (eppItemExec($sql, $b) < 1) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This employee was just changed by someone else. Please reload.", null, 409);
    }
    if (!oci_commit($sql___func___con)) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Commit failed.');
    }
    apiResponse(true, $action === 'verify' ? "Verified." : "Remarks sent.", ['row' => eppItvRows($fy, $empCode, $emp)[0] ?? null]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveItVerify: " . $e->getMessage());
    apiResponse(false, "Unable to save.", null, 500);
}
