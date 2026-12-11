<?php
/*
 * Indent: saves the header of a new indent, or of a New one.
 * Request:  POST { indNo?, itemSer, remarks }
 * Response: the indent, as getIndent.php's { indent, lines }
 *
 * A new indent's number comes from utility_proc.get_tranId(site, year, 'IN') (as before); its date is today
 * (or the year's last day), its sites the company's site, its department and requester the user's.
 * The item series can't change once the indent has lines.
 */

require_once __DIR__ . "/indentCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppIndAccess($empCode, true);
    $site = eppIndSite();
    [$year] = eppIndYear();
    $indNo = mb_strtoupper(trim((string)($data['indNo'] ?? '')));
    $itemSer = mb_strtoupper(eppIndText($data['itemSer'] ?? ''));
    $remarks = mb_strtoupper(eppIndText($data['remarks'] ?? ''));

    $old = $indNo !== '' ? eppIndEditable($indNo, $site) : null;
    $hasLines = $old && !empty(multiRec("SELECT 1 AS OK FROM BCS_INDENT_DETAILS WHERE IND_NO = :p_ind AND ROWNUM = 1", [':p_ind' => $indNo]));
    if ($hasLines) {
        $itemSer = trim((string)$old['ITEM_SER']); // fixed once there are lines (they are of this series)
    }

    $errors = [];
    if ($itemSer === '') {
        $errors['itemSer'] = "Please select the item series.";
    } elseif (!$hasLines && !in_array($itemSer, array_column(eppIndItemSeries($site), 'value'), true)) {
        $errors['itemSer'] = "Please select an item series of this company.";
    }
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remark.";
    } elseif (mb_strlen($remarks) > EPP_IND_REMARKS_MAX) {
        $errors['remarks'] = "The remark can be at most " . EPP_IND_REMARKS_MAX . " characters.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    if ($old) {
        eppIndLock($indNo);
        $b = [':p_rem' => $remarks, ':p_ser' => $itemSer, ':p_by' => $by, ':p_ind' => $indNo, ':p_site' => $site];
        eppTaskExec(
            "UPDATE BCS_INDENT SET REMARKS = :p_rem, ITEM_SER = :p_ser, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE IND_NO = :p_ind AND SITE_CODE_ORI = :p_site AND NVL(TRIM(STATUS), 'N') = 'N'",
            $b
        );
        $msg = "Indent {$indNo} updated.";
    } else {
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $no = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'IN') AS IND_NO FROM DUAL", [':p_site' => $site, ':p_yr' => $year]);
        $indNo = trim((string)($no[0]['IND_NO'] ?? ''));
        if ($indNo === '') {
            error_log("saveIndent: utility_proc.get_tranId('{$site}', '{$year}', 'IN') returned no indent number");
            apiResponse(false, "Unable to generate the indent number for {$site} (transaction series IN). "
                . "Please check its number series set-up.", null, 500);
        }
        $emp = multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_emp", [':p_emp' => $empCode]);
        $b = [
            ':p_ind' => $indNo, ':p_dt' => eppIndNewDate(), ':p_site' => $site, ':p_dept' => trim((string)($emp[0]['DEPT_CODE'] ?? '')),
            ':p_req' => $by, ':p_rem' => $remarks, ':p_ser' => $itemSer, ':p_by' => $by,
        ];
        eppTaskExec(
            "INSERT INTO BCS_INDENT (IND_NO, IND_DATE, IND_TYPE, SITE_CODE_ORI, SITE_CODE_DES, SITE_CODE_DEL, SITE_CODE_BIL,
                                     SITE_CODE_ACCT, DEPT_CODE, EMP_CODE_REQ, STATUS, STATUS_DATE, CONFIRMED, REMARKS, ITEM_SER,
                                     CHG_ON, CHG_BY)
             VALUES (:p_ind, TO_DATE(:p_dt, 'YYYY-MM-DD'), 'M', :p_site, :p_site, :p_site, :p_site,
                     :p_site, :p_dept, :p_req, 'N', SYSDATE, 'N', :p_rem, :p_ser, SYSDATE, :p_by)",
            $b
        );
        $msg = "Indent {$indNo} saved. Now add its items.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppIndLoad($indNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveIndent: " . $e->getMessage());
    apiResponse(false, "Unable to save the indent. Please try again.", null, 500);
}
