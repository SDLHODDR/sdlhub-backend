<?php
/*
 * GRN correction: posts the GRN to the GL again (old po_receipt_sv.php?grnCorrection), in one
 * transaction: the old posting is reversed (bcs_gentran.gentran_reverse), the posting values are
 * read (getInv_Param_Val) and the GRN posted again (gentran) for the EPP year, the period of the
 * GRN date and the company's currency.
 * Request:  POST { tranId }
 * Response: the GRN reloaded.
 */

require_once __DIR__ . "/grnCorrectionCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    [$site, , , $year] = eppGrnContext();
    $tranId = eppItemText($data['tranId'] ?? '');
    $grn = $tranId === '' ? null : eppGrnGet($tranId);
    if (!$grn) {
        apiResponse(false, "This GRN can't be corrected any more. Please reload.", null, 404);
    }

    eppGrnLock($tranId);
    $rcp = multiRec(
        "SELECT TO_CHAR(R.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_ISO, R.ITEM_SER, R.TRAN_TYPE, R.PURC_ORDER,
                (SELECT P.CODE FROM BCS_PERIOD P WHERE TRUNC(R.TRAN_DATE) BETWEEN P.FR_DATE AND P.TO_DATE
                    AND P.ACCT_PRD = :p_year AND ROWNUM = 1) AS PRD_CODE,
                (SELECT F.CURR_CODE FROM BCS_SITE S JOIN BCS_FINENT F ON F.FIN_ENTITY = S.FIN_ENTITY
                  WHERE S.SITE_CODE = :p_site) AS CURR_CODE
           FROM BCS_PO_RECEIPT R WHERE R.TRAN_ID = :p_id",
        [':p_id' => $tranId, ':p_year' => $year, ':p_site' => $site]
    )[0] ?? null;
    if (!$rcp) {
        oci_rollback($sql___func___con);
        apiResponse(false, "This GRN can't be corrected any more. Please reload.", null, 404);
    }
    if (trim((string)$rcp['PRD_CODE']) === '') {
        oci_rollback($sql___func___con);
        apiResponse(false, "No accounting period of year {$year} covers the GRN date.", null, 400);
    }

    $amounts = implode(', ', array_map(fn($i) => "v{$i}", range(6, 20)));
    $sumAmounts = implode(' + ', array_map(fn($i) => "NVL(v{$i}, 0)", range(6, 20)));
    $declare = implode(' ', array_map(fn($i) => "v{$i} NUMBER;", range(6, 20)));
    $res = eppGrnPlsql(
        "DECLARE {$declare} vparam NUMBER; vgen NUMBER; vp2 NUMBER; vdate DATE := TO_DATE(:p_date, 'YYYY-MM-DD');
         BEGIN
           bcs_gentran.gentran_reverse(:p_id, vdate, 'P-RCP');
           bcs_gentran.getInv_Param_Val('P-RCP', :p_id, :p_site, :p_ser, :p_type, {$amounts}, vparam);
           :o_param := TO_CHAR(vparam);
           IF vparam = -1 THEN
             RETURN;
           END IF;
           SELECT NVL(SUM(NET_AMT), 0) INTO vp2 FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id;
           bcs_gentran.gentran('P-RCP', :p_id, vdate, :p_site, :p_ser, :p_year, :p_prd, NULL, NULL, :p_curr, :p_type,
                               :p_remark, :p_user, vp2 - ({$sumAmounts}), vp2, NULL, NULL, NULL, {$amounts}, vgen);
           :o_gen := TO_CHAR(vgen);
         END;",
        [
            ':p_id' => $tranId, ':p_date' => $rcp['TRAN_ISO'], ':p_site' => $site, ':p_ser' => $rcp['ITEM_SER'],
            ':p_type' => $rcp['TRAN_TYPE'], ':p_year' => $year, ':p_prd' => $rcp['PRD_CODE'], ':p_curr' => $rcp['CURR_CODE'],
            ':p_remark' => 'Against purchase order no. ' . trim((string)$rcp['PURC_ORDER']),
            ':p_user' => eppItemBy($empCode, 'BCS_ITEM', 'CHG_USER'),
        ],
        [':o_param', ':o_gen']
    );

    if ((string)$res[':o_param'] === '-1') {
        oci_rollback($sql___func___con);
        apiResponse(false, "Unable to read the GL posting values for this GRN. Nothing was changed.", null, 400);
    }
    $gen = (string)$res[':o_gen'];
    if ($gen !== '1') {
        oci_rollback($sql___func___con);
        apiResponse(false, $gen === '-1'
            ? "GL posting failed: debit and credit don't tally, or the period doesn't match the year. Nothing was changed."
            : "GL posting failed. Nothing was changed.", null, 400);
    }
    oci_commit($sql___func___con);

    apiResponse(true, "Transaction processed: GL posted again.", eppGrnGet($tranId));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("processGrnCorrection: " . $e->getMessage());
    apiResponse(false, "Unable to process the transaction. Nothing was changed.", null, 500);
}
