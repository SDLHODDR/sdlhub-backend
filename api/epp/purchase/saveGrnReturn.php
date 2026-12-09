<?php
/*
 * GRN Return: save the header; a new return, or a changed receipt, gets every lot of the receipt (full quantity).
 * Request:  POST { tranId?, tranDate, poNo, grnNo, remarks }
 * Response: as getGrnReturn.php's { ret, lines, grns }
 * A new return's number: utility_proc.get_tranId(site, year, 'GN').
 */

require_once __DIR__ . "/grnRetCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppGrtAccess($empCode, true);
    $site = eppPoSite();
    [$year, $fr, $to] = eppPoYear();
    $tranId = mb_strtoupper(trim((string)($data['tranId'] ?? '')));
    $date = eppPoDate($data['tranDate'] ?? '');
    $poNo = mb_strtoupper(trim((string)($data['poNo'] ?? '')));
    $grnNo = mb_strtoupper(trim((string)($data['grnNo'] ?? '')));
    $remarks = eppPoText($data['remarks'] ?? '');

    $old = $tranId !== '' ? eppGrtEditable($tranId, $site) : null;
    $errors = [];
    if ($date === '') {
        $errors['tranDate'] = "Please enter the return date.";
    } elseif ($fr !== '' && ($date < $fr || $date > $to)) {
        $errors['tranDate'] = "The return date must be in the chosen year.";
    }
    if ($poNo === '') {
        $errors['poNo'] = "Please select the purchase order.";
    }
    $grns = $poNo === '' ? [] : array_column(eppGrtGrns($poNo, $site, $tranId), null, 'value');
    if ($grnNo === '') {
        $errors['grnNo'] = "Please select the purchase receipt.";
    } elseif (!isset($grns[$grnNo])) {
        $errors['grnNo'] = "Receipt {$grnNo} isn't an authorized receipt of {$poNo} without a voucher, or it is already on another return.";
    } elseif ($date !== '' && $date < $grns[$grnNo]['date']) {
        $errors['tranDate'] = "The return date can't be before the receipt date (" . date('d-M-Y', strtotime($grns[$grnNo]['date'])) . ").";
    }
    $remMax = eppPoSize('BCS_PO_RECEIPT', 'REMARKS', 100);
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remarks.";
    } elseif (mb_strlen($remarks) > $remMax) {
        $errors['remarks'] = "Remarks can be at most {$remMax} characters.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $g = multiRec(
        "SELECT SUPP_CODE, DC_NO, TO_CHAR(DC_DATE, 'YYYY-MM-DD') AS DC_ISO, TRAN_TYPE, CURR_CODE, TO_CHAR(EXCH_RATE) AS EXCH,
                ITEM_SER, ANAL_CODE
           FROM BCS_PO_RECEIPT WHERE TRAN_ID = :p_g",
        [':p_g' => $grnNo]
    )[0];
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $num = fn($x) => eppItemNumSql($x);
    $b = [
        ':p_date' => $date, ':p_site' => $site, ':p_po' => $poNo, ':p_supp' => trim((string)$g['SUPP_CODE']),
        ':p_dc' => trim((string)$g['DC_NO']) ?: null, ':p_dcdt' => (string)$g['DC_ISO'] ?: null, ':p_emp' => $by, ':p_by' => $by,
        ':p_rem' => $remarks, ':p_ref' => $grnNo, ':p_type' => $g['TRAN_TYPE'], ':p_curr' => $g['CURR_CODE'],
        ':p_exch' => eppPoNumText($g['EXCH']) ?: null, ':p_ser' => $g['ITEM_SER'], ':p_anal' => $g['ANAL_CODE'],
    ];
    $recopy = true;
    if ($old) {
        eppPrtLock($tranId);
        $recopy = trim((string)$old['TRAN_ID_REF']) !== $grnNo;
        $b[':p_id'] = $tranId;
        eppTaskExec(
            "UPDATE BCS_PO_RECEIPT
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), SITE_CODE = :p_site,
                    PURC_ORDER = :p_po, SUPP_CODE = :p_supp, DC_NO = :p_dc, DC_DATE = TO_DATE(:p_dcdt, 'YYYY-MM-DD'),
                    TRAN_TYPE = :p_type, CURR_CODE = :p_curr, EXCH_RATE = {$num(':p_exch')}, ITEM_SER = :p_ser, ANAL_CODE = :p_anal,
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
            error_log("saveGrnReturn: utility_proc.get_tranId('{$site}', '{$year}', 'GN') returned no number");
            apiResponse(false, "Unable to generate the return number for {$site} (transaction series GN). "
                . "Please ask the administrator to set up the series for this year.", null, 500);
        }
        $b[':p_id'] = $tranId;
        eppTaskExec(
            "INSERT INTO BCS_PO_RECEIPT (TRAN_ID, TRAN_DATE, EFF_DATE, SITE_CODE, PURC_ORDER, SUPP_CODE, DC_NO, DC_DATE, AMOUNT, TAX, NET_AMT,
                                         TRAN_SER, CONFIRMED, TRAN_TYPE, CURR_CODE, EXCH_RATE, ITEM_SER, ANAL_CODE, VOUCH_CREATED,
                                         STATUS, CHG_ON, EMP_CODE, CHG_BY, REMARKS, TRAN_ID_REF)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_site, :p_po, :p_supp, :p_dc,
                     TO_DATE(:p_dcdt, 'YYYY-MM-DD'), 0, 0, 0, 'P-RET', 'N', :p_type, :p_curr, {$num(':p_exch')}, :p_ser, :p_anal, 'N',
                     'N', SYSDATE, :p_emp, :p_by, :p_rem, :p_ref)",
            $b
        );
    }
    // A new return, or a changed receipt: the receipt's lots (replacing any).
    if ($recopy) {
        $bad = eppGrtCopyLots($tranId, $grnNo, $poNo, $date, $empCode);
        if ($bad !== null) {
            oci_rollback($sql___func___con);
            apiResponse(false, "Unable to work out the tax for {$bad}. Nothing was saved.", null, 400);
        }
    }
    oci_commit($sql___func___con);
    apiResponse(true, $old ? "GRN return {$tranId} updated." : "GRN return {$tranId} saved.", eppGrtLoad($tranId, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveGrnReturn: " . $e->getMessage());
    apiResponse(false, "Unable to save the GRN return. Please try again.", null, 500);
}
