<?php
/*
 * Purchase Return: save the header.
 * Request:  POST { tranId?, tranDate, poNo, grnNo, remarks }
 * Response: as getPoReturn.php's { ret, lines, grns, lots }
 * A new return's number: utility_proc.get_tranId(site, year, 'GN'). Order and GRN can't change once items are added.
 */

require_once __DIR__ . "/pretCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPrtAccess($empCode, true);
    $site = eppPoSite();
    [$year, $fr, $to] = eppPoYear();
    $tranId = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $date = eppPoDate($data['tranDate'] ?? '');
    $poNo = mb_strtoupper(trim((string)($data['poNo'] ?? '')));
    $grnNo = mb_strtoupper(trim((string)($data['grnNo'] ?? '')));
    $remarks = eppPoText($data['remarks'] ?? '');

    $old = $tranId !== '' ? eppPrtEditable($tranId, $site) : null;
    $errors = [];
    if ($date === '') {
        $errors['tranDate'] = "Please enter the return date.";
    } elseif ($fr !== '' && ($date < $fr || $date > $to)) {
        $errors['tranDate'] = "The return date must be in the chosen year.";
    }
    if ($poNo === '') {
        $errors['poNo'] = "Please select the purchase order.";
    }
    $grns = $poNo === '' ? [] : array_column(eppPrtGrns($poNo, $site), null, 'value');
    if ($grnNo === '') {
        $errors['grnNo'] = "Please select the purchase receipt.";
    } elseif (!isset($grns[$grnNo])) {
        $errors['grnNo'] = "Receipt {$grnNo} isn't an authorized receipt of {$poNo} with its voucher made.";
    } elseif ($date !== '' && $date < $grns[$grnNo]['date']) {
        $errors['tranDate'] = "The return date can't be before the receipt date (" . date('d-M-Y', strtotime($grns[$grnNo]['date'])) . ").";
    }
    $remMax = eppPoSize('BCS_PO_RECEIPT', 'REMARKS', 100);
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remarks.";
    } elseif (mb_strlen($remarks) > $remMax) {
        $errors['remarks'] = "Remarks can be at most {$remMax} characters.";
    }
    if ($old && (trim((string)$old['PURC_ORDER']) !== $poNo || trim((string)$old['TRAN_ID_REF']) !== $grnNo)) {
        $has = multiRec("SELECT 1 AS X FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id AND ROWNUM = 1", [':p_id' => $tranId]);
        if ($has) {
            $errors['grnNo'] = "The order and receipt can't change once items are added.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $g = multiRec(
        "SELECT SUPP_CODE, DC_NO, TO_CHAR(DC_DATE, 'YYYY-MM-DD') AS DC_ISO FROM BCS_PO_RECEIPT WHERE TRAN_ID = :p_g",
        [':p_g' => $grnNo]
    )[0];
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [
        ':p_date' => $date, ':p_site' => $site, ':p_po' => $poNo, ':p_supp' => trim((string)$g['SUPP_CODE']),
        ':p_dc' => trim((string)$g['DC_NO']) ?: null, ':p_dcdt' => (string)$g['DC_ISO'] ?: null, ':p_emp' => $by, ':p_by' => $by,
        ':p_rem' => $remarks, ':p_ref' => $grnNo,
    ];
    if ($old) {
        eppPrtLock($tranId);
        $b[':p_id'] = $tranId;
        eppTaskExec(
            "UPDATE BCS_PO_RECEIPT
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), SITE_CODE = :p_site,
                    PURC_ORDER = :p_po, SUPP_CODE = :p_supp, DC_NO = :p_dc, DC_DATE = TO_DATE(:p_dcdt, 'YYYY-MM-DD'),
                    CHG_ON = SYSDATE, EMP_CODE = :p_emp, CHG_BY = :p_by, REMARKS = :p_rem, TRAN_ID_REF = :p_ref
              WHERE TRAN_ID = :p_id AND STATUS = 'N'",
            $b
        );
    } else {
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $no = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, 'GN') AS T FROM DUAL", [':p_site' => $site, ':p_yr' => $year]);
        $tranId = trim((string)($no[0]['T'] ?? ''));
        if ($tranId === '') {
            error_log("savePoReturn: utility_proc.get_tranId('{$site}', '{$year}', 'GN') returned no number");
            apiResponse(false, "Unable to generate the return number for {$site} (transaction series GN). "
                . "Please ask the administrator to set up the series for this year.", null, 500);
        }
        $b[':p_id'] = $tranId;
        eppTaskExec(
            "INSERT INTO BCS_PO_RECEIPT (TRAN_ID, TRAN_DATE, EFF_DATE, SITE_CODE, PURC_ORDER, SUPP_CODE, DC_NO, DC_DATE, AMOUNT, TAX, NET_AMT,
                                         TRAN_SER, CONFIRMED, VOUCH_CREATED, STATUS, CHG_ON, EMP_CODE, CHG_BY, REMARKS, TRAN_ID_REF)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_po, :p_supp, :p_dc,
                     TO_DATE(:p_dcdt, 'YYYY-MM-DD'), 0, 0, 0, 'P-RET', 'N', 'N', 'N', SYSDATE, :p_emp, :p_by, :p_rem, :p_ref)",
            $b
        );
    }
    oci_commit($sql___func___con);
    apiResponse(true, $old ? "Return {$tranId} updated." : "Return {$tranId} saved.", eppPrtLoad($tranId, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePoReturn: " . $e->getMessage());
    apiResponse(false, "Unable to save the return. Please try again.", null, 500);
}
