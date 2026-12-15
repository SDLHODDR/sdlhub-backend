<?php
/*
 * Annual Appraisal: Save / Authorize the HOD's or MD's figures of a site / group
 * (old increment_projection_sv.php saveDataHod / submitDataHod / saveDataMd / submitDataMd).
 * Request:  POST { site, group, submit: bool, rows: [{emp, amount, date?, remark?}] }
 *           (HOD: amount, increment date and remark; MD: amount)
 * Response: { rows } reloaded
 *
 * Rows with no amount are skipped. Save keeps a row open (1); Authorize locks it (2).
 * Locked rows aren't changed, and an MD figure once entered stays as it is (as before).
 */

require_once __DIR__ . "/appraisalCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}
eppItemAccess($empCode, EPP_APR_INC_PROC, EPP_APR_INC_SCREEN, null, true);

try {
    $role = eppAprRole($empCode);
    if ($role === 'view') {
        apiResponse(false, "Only the HOD and the MD can enter the appraisal figures.", null, 403);
    }
    $site = trim((string)($data['site'] ?? ''));
    $group = trim((string)($data['group'] ?? ''));
    $submit = !empty($data['submit']);
    if (!array_filter(eppAprIncGroups($empCode), fn($g) => $g['site'] === $site && $g['group'] === $group)) {
        apiResponse(false, "You don't handle this site and group.", null, 403);
    }
    $year = eppAprYear()['prd'];
    if ($year === '') {
        apiResponse(false, "The current accounting year isn't set up in EPP.", null, 400);
    }
    $current = [];
    foreach (eppAprIncRows($site, $group) as $r) {
        $current[$r['emp']] = $r;
    }

    $errors = [];
    $todo = [];
    foreach ((array)($data['rows'] ?? []) as $in) {
        $emp = trim((string)($in['emp'] ?? ''));
        if (!isset($current[$emp])) {
            continue;
        }
        $cur = $current[$emp];
        $amount = trim((string)($in['amount'] ?? ''));
        if ($role === 'hod') {
            if ($cur['hod']['locked']) {
                continue;
            }
            if ($amount === '') {
                continue;
            }
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount)) {
                $errors["amount_{$emp}"] = "Enter the amount as a number.";
                continue;
            }
            $date = $cur['hod']['dateLocked'] ? $cur['hod']['date'] : trim((string)($in['date'] ?? ''));
            $dt = DateTime::createFromFormat('!Y-m-d', $date);
            if (!$dt || $dt->format('Y-m-d') !== $date) {
                $errors["date_{$emp}"] = "Please enter the increment date.";
                continue;
            }
            $remark = trim(preg_replace('/\s+/u', ' ', (string)($in['remark'] ?? '')));
            if (mb_strlen($remark) > 3000) {
                $errors["remark_{$emp}"] = "Remark can be at most 3000 characters.";
                continue;
            }
            $todo[] = ['emp' => $emp, 'amount' => $amount, 'date' => $date, 'remark' => $remark];
        } else {
            if ($cur['md']['flag'] === '2') {
                continue;
            }
            // Once entered, the MD figure stays (the old field turned read-only); Authorize locks it.
            if ($cur['md']['locked']) {
                $amount = $cur['md']['amount'];
            }
            if ($amount === '') {
                continue;
            }
            if (!preg_match('/^\d{1,10}(\.\d{1,2})?$/', $amount)) {
                $errors["amount_{$emp}"] = "Enter the amount as a number.";
                continue;
            }
            $todo[] = ['emp' => $emp, 'amount' => $amount];
        }
    }
    if ($errors) {
        apiResponse(false, "Please correct the highlighted rows.", null, 400, $errors);
    }
    if (!$todo) {
        apiResponse(false, "There is nothing to save: enter the amount for at least one employee.", null, 400);
    }

    $flag = $submit ? '2' : '1';
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    foreach ($todo as $t) {
        $num = eppItemNumSql(':p_amt');
        if ($role === 'hod') {
            $b = [':p_emp' => $t['emp'], ':p_prd' => $year, ':p_amt' => $t['amount'], ':p_date' => $t['date'], ':p_rmk' => $t['remark'], ':p_flag' => $flag, ':p_by' => $by];
            $n = eppItemExec(
                "UPDATE BCS_ANNUAL_APPRAISAL SET HOD_RECO = {$num}, INCREM_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), HOD_RMK = :p_rmk,
                        AUTHORIZE_HOD = :p_flag, CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE EMP_CODE = :p_emp AND PRD_CODE = :p_prd AND NVL(AUTHORIZE_HOD, '0') <> '2'",
                $b
            );
            if ($n === 0) {
                eppItemExec(
                    "INSERT INTO BCS_ANNUAL_APPRAISAL (EMP_CODE, PRD_CODE, HOD_RECO, INCREM_DATE, HOD_RMK, AUTHORIZE_HOD, CHG_ON, CHG_BY)
                     SELECT :p_emp, :p_prd, {$num}, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_rmk, :p_flag, SYSDATE, :p_by FROM DUAL
                      WHERE NOT EXISTS (SELECT 1 FROM BCS_ANNUAL_APPRAISAL WHERE EMP_CODE = :p_emp AND PRD_CODE = :p_prd)",
                    $b
                );
            }
        } else {
            $b = [':p_emp' => $t['emp'], ':p_prd' => $year, ':p_amt' => $t['amount'], ':p_flag' => $flag, ':p_by' => $by];
            $n = eppItemExec(
                "UPDATE BCS_ANNUAL_APPRAISAL SET MD_RECO = {$num}, AUTHORIZE_MD = :p_flag, CHG_ON = SYSDATE, CHG_BY = :p_by
                  WHERE EMP_CODE = :p_emp AND PRD_CODE = :p_prd AND NVL(AUTHORIZE_MD, '0') <> '2'",
                $b
            );
            if ($n === 0) {
                eppItemExec(
                    "INSERT INTO BCS_ANNUAL_APPRAISAL (EMP_CODE, PRD_CODE, MD_RECO, AUTHORIZE_MD, CHG_ON, CHG_BY)
                     SELECT :p_emp, :p_prd, {$num}, :p_flag, SYSDATE, :p_by FROM DUAL
                      WHERE NOT EXISTS (SELECT 1 FROM BCS_ANNUAL_APPRAISAL WHERE EMP_CODE = :p_emp AND PRD_CODE = :p_prd)",
                    $b
                );
            }
        }
    }
    oci_commit($sql___func___con);
    apiResponse(true, $submit ? "Authorized successfully." : "Saved successfully.", ['rows' => eppAprIncRows($site, $group)]);
} catch (Throwable $e) {
    oci_rollback($sql___func___con);
    error_log("saveIncrementProjection: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
