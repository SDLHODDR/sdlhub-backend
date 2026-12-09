<?php
/*
 * Enquiry: saves the header of a new enquiry, or of a New one.
 * Request:  POST { enqNo?, itemSer, validUpto (YYYY-MM-DD), siteDlv, remarks }
 * Response: the enquiry, as getEnquiry.php's { enquiry, items, suppliers }
 *
 * A new enquiry's number comes from utility_proc.get_tranId(site, year, 'EQ') (as before).
 * The item series and delivery site can't change once the enquiry has items.
 */

require_once __DIR__ . "/enquiryCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppEnqAccess($empCode, true);
    $site = eppEnqSite();
    $year = trim((string)($_SESSION['epp_context']['year'] ?? ''));
    $enqNo = mb_strtoupper(trim((string)($data['enqNo'] ?? '')));
    $v = [
        'itemSer'   => mb_strtoupper(eppEnqText($data['itemSer'] ?? '')),
        'validUpto' => eppEnqDate($data['validUpto'] ?? ''),
        'siteDlv'   => mb_strtoupper(eppEnqText($data['siteDlv'] ?? '')),
        'remarks'   => mb_strtoupper(eppEnqText($data['remarks'] ?? '')),
    ];

    $old = $enqNo !== '' ? eppEnqEditable($enqNo, $site) : null;
    $hasItems = $old && !empty(multiRec("SELECT 1 AS OK FROM BCS_ENQUIRY_DETAILS WHERE ENQ_NO = :p_enq AND ROWNUM = 1", [':p_enq' => $enqNo]));
    if ($hasItems) {
        // Fixed once there are items (they were picked for this series and site).
        $v['itemSer'] = trim((string)$old['ITEM_SER']);
        $v['siteDlv'] = trim((string)$old['SITE_CODE_DLV']);
    }

    $errors = [];
    if ($v['itemSer'] === '') {
        $errors['itemSer'] = "Please select the item series.";
    } elseif (!$hasItems && !in_array($v['itemSer'], array_column(eppEnqItemSeries($site), 'value'), true)) {
        $errors['itemSer'] = "Please select an item series of this company.";
    }
    if (trim((string)($data['validUpto'] ?? '')) === '') {
        $errors['validUpto'] = "Please enter the valid up to date.";
    } elseif ($v['validUpto'] === '') {
        $errors['validUpto'] = "Please enter a valid date.";
    } elseif ($v['validUpto'] < date('Y-m-d')) {
        $errors['validUpto'] = "The valid up to date can't be in the past.";
    }
    if ($v['siteDlv'] === '') {
        $errors['siteDlv'] = "Please select the delivery site.";
    } elseif (!$hasItems && !in_array($v['siteDlv'], array_column(eppEnqDlvSites($site), 'value'), true)) {
        $errors['siteDlv'] = "Please select a site of this company.";
    }
    if ($v['remarks'] === '') {
        $errors['remarks'] = "Please enter the remarks.";
    } elseif (mb_strlen($v['remarks']) > EPP_ENQ_REMARKS_MAX) {
        $errors['remarks'] = "Remarks can be at most " . EPP_ENQ_REMARKS_MAX . " characters.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $emp = multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_emp", [':p_emp' => $empCode]);
    $b = [
        ':p_site' => $site, ':p_valid' => $v['validUpto'], ':p_dept' => trim((string)($emp[0]['DEPT_CODE'] ?? '')),
        ':p_emp' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_rem' => $v['remarks'], ':p_ser' => $v['itemSer'],
        ':p_dlv' => $v['siteDlv'],
    ];

    if ($old) {
        eppEnqLock($enqNo);
        $b[':p_enq'] = $enqNo;
        eppTaskExec(
            "UPDATE BCS_ENQUIRY
                SET VALID_UPTO = TO_DATE(:p_valid, 'YYYY-MM-DD'), REMARKS = :p_rem, ITEM_SER = :p_ser, SITE_CODE_DLV = :p_dlv,
                    CHG_ON = SYSDATE, CHG_BY = :p_emp
              WHERE ENQ_NO = :p_enq AND SITE_CODE = :p_site AND NVL(TRIM(STATUS), 'N') = 'N'",
            $b
        );
        // Keep the items' delivery site in step (only changes while there are none, but harmless).
        $db = [':p_dlv' => $v['siteDlv'], ':p_enq' => $enqNo];
        eppTaskExec("UPDATE BCS_ENQUIRY_DETAILS SET SITE_CODE_DLV = :p_dlv WHERE ENQ_NO = :p_enq", $db);
        $msg = "Enquiry {$enqNo} updated.";
    } else {
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $no = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'EQ') AS ENQ_NO FROM DUAL", [':p_site' => $site, ':p_yr' => $year]);
        $enqNo = trim((string)($no[0]['ENQ_NO'] ?? ''));
        if ($enqNo === '') {
            error_log("saveEnquiry: utility_proc.get_tranId('{$site}', '{$year}', 'EQ') returned no enquiry number");
            apiResponse(false, "Unable to generate the enquiry number for {$site} (transaction series EQ). "
                . "Please check its number series set-up.", null, 500);
        }
        $b[':p_enq'] = $enqNo;
        eppTaskExec(
            "INSERT INTO BCS_ENQUIRY (ENQ_NO, ENQ_DATE, SITE_CODE, VALID_UPTO, STATUS, STATUS_DATE, DEPT_CODE, EMP_CODE, REMARKS,
                                      ITEM_SER, CONFIRMED, CHG_ON, CHG_BY, SITE_CODE_DLV)
             VALUES (:p_enq, SYSDATE, :p_site, TO_DATE(:p_valid, 'YYYY-MM-DD'), 'N', SYSDATE, :p_dept, :p_emp, :p_rem,
                     :p_ser, 'N', SYSDATE, :p_emp, :p_dlv)",
            $b
        );
        $msg = "Enquiry {$enqNo} saved. Now add its items.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppEnqLoad($enqNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveEnquiry: " . $e->getMessage());
    apiResponse(false, "Unable to save the enquiry. Please try again.", null, 500);
}
