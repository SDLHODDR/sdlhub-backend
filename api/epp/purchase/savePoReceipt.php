<?php
/*
 * Purchase Receipt: save the header (multipart, for the invoice copy).
 * Request:  POST { tranId?, tranDate, poNo, lorryNo, dcNo, dcDate, lrNo, lrDate, ewaybNo, ewaybDate, currency, exchRate,
 *                  analCode, remarks } + file "document" (invoice copy: PDF / JPG / PNG, up to 2 MB)
 * Response: as getPoReceipt.php's { receipt, items, docs }
 *
 * A new receipt's number: utility_proc.get_tranId(site, year, 'MR' for the item series in SMPL_SER, else 'GR').
 * An invoice no. that is a despatch of the sister site fills the lots from it (as the old page).
 */

require_once __DIR__ . "/prcCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

$storedPath = '';
try {
    eppPrcAccess($empCode, true);
    $site = eppPoSite();
    [$year, $fr, $to] = eppPoYear();
    $in = !empty($_POST) ? $_POST : $data;
    $text = fn($k) => eppPoText($in[$k] ?? '');
    $tranId = mb_strtoupper($text('tranId'));
    $v = [
        'tranDate' => eppPoDate($in['tranDate'] ?? ''),
        'poNo'     => mb_strtoupper($text('poNo')),
        'lorryNo'  => mb_strtoupper($text('lorryNo')),
        'dcNo'     => mb_strtoupper($text('dcNo')),
        'dcDate'   => eppPoDate($in['dcDate'] ?? ''),
        'lrNo'     => mb_strtoupper($text('lrNo')),
        'lrDate'   => eppPoDate($in['lrDate'] ?? ''),
        'ewaybNo'  => mb_strtoupper($text('ewaybNo')),
        'ewaybDate' => eppPoDate($in['ewaybDate'] ?? ''),
        'currency' => mb_strtoupper($text('currency')),
        'exchRate' => eppPoNum($in['exchRate'] ?? '', 4, true),
        'analCode' => mb_strtoupper($text('analCode')),
        'remarks'  => $text('remarks'),
    ];

    $old = $tranId !== '' ? eppPrcEditable($tranId, $site) : null;
    $errors = [];
    if ($v['tranDate'] === '') {
        $errors['tranDate'] = "Please enter the receipt date.";
    } elseif ($fr !== '' && ($v['tranDate'] < $fr || $v['tranDate'] > $to)) {
        $errors['tranDate'] = "The receipt date must be in the chosen year.";
    }
    $po = $v['poNo'] === '' ? null : eppPrcOrder($v['poNo']);
    $keep = $old ? trim((string)$old['PURC_ORDER']) : '';
    if ($v['poNo'] === '') {
        $errors['poNo'] = "Please select the purchase order.";
    } elseif (!$po || $po['site'] !== $site || (($po['status'] !== 'O' || $po['confirmed'] !== 'Y') && $po['poNo'] !== $keep)) {
        $errors['poNo'] = "Purchase order {$v['poNo']} isn't an authorized, open order of this company.";
    } elseif ($v['tranDate'] !== '' && $v['tranDate'] < $po['ordDate']) {
        $errors['tranDate'] = "The receipt date can't be before the order date (" . date('d-M-Y', strtotime($po['ordDate'])) . ").";
    }
    if ($old && $po && $po['poNo'] !== $keep) {
        $has = multiRec("SELECT 1 AS X FROM BCS_PO_RECEIPT_DETAILS WHERE TRAN_ID = :p_id AND ROWNUM = 1", [':p_id' => $tranId]);
        if ($has) {
            $errors['poNo'] = "The purchase order can't change once lots are entered.";
        }
    }
    foreach (['dcDate' => 'invoice', 'lrDate' => 'LR', 'ewaybDate' => 'e-way bill'] as $k => $what) {
        if (trim((string)($in[$k] ?? '')) !== '' && $v[$k] === '') {
            $errors[$k] = "Please enter a valid {$what} date.";
        }
    }
    if ($v['ewaybNo'] !== '' && !ctype_digit($v['ewaybNo'])) {
        $errors['ewaybNo'] = "The e-way bill no. can only have digits.";
    }
    if ($v['currency'] === '') {
        $errors['currency'] = "Please select the currency.";
    } elseif (!in_array($v['currency'], array_column(eppPoCurrencies(), 'value'), true)) {
        $errors['currency'] = "Please select an active currency.";
    }
    if ($v['exchRate'] === '') {
        $errors['exchRate'] = "Please enter an exchange rate above 0 (up to 4 decimals).";
    }
    if ($v['analCode'] !== '' && !in_array($v['analCode'], array_column(eppPrcAnalCodes(), 'value'), true)) {
        $errors['analCode'] = "Please select an active analysis code.";
    } elseif ($v['analCode'] === '' && $po && in_array($po['itemSer'], eppPrcAnalSeries(), true)) {
        $errors['analCode'] = "Please select the analysis code (needed for item series {$po['itemSer']}).";
    }
    $sizes = [
        'lorryNo' => ['LORRY_NO', 20, 'Lorry no.'], 'dcNo' => ['DC_NO', 15, 'Invoice no.'], 'lrNo' => ['LR_NO', 25, 'LR no.'],
        'ewaybNo' => ['EWAYB_NO', 16, 'E-way bill no.'], 'remarks' => ['REMARKS', 100, 'Remarks'],
    ];
    foreach ($sizes as $k => [$col, $fb, $label]) {
        $max = eppPoSize('BCS_PO_RECEIPT', $col, $fb);
        if (mb_strlen($v[$k]) > $max) {
            $errors[$k] = "{$label} can be at most {$max} characters.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    $doc = eppPrcUploaded('document', EPP_PRC_INVOICE_TYPES);

    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $num = fn($b) => eppItemNumSql($b);
    $b = [
        ':p_date' => $v['tranDate'], ':p_type' => $po['ordType'] === '' ? null : $po['ordType'], ':p_site' => $site, ':p_po' => $po['poNo'],
        ':p_supp' => $po['suppCode'], ':p_dc' => $v['dcNo'] ?: null, ':p_dcdt' => $v['dcDate'] ?: null, ':p_anal' => $v['analCode'] ?: null,
        ':p_lr' => $v['lrNo'] ?: null, ':p_lrdt' => $v['lrDate'] ?: null, ':p_lorry' => $v['lorryNo'] ?: null, ':p_curr' => $v['currency'],
        ':p_exch' => $v['exchRate'], ':p_ser' => $po['itemSer'] ?: null, ':p_by' => $by, ':p_rem' => $v['remarks'] ?: null,
        ':p_ew' => $v['ewaybNo'] ?: null, ':p_ewdt' => $v['ewaybDate'] ?: null,
    ];
    if ($old) {
        eppPrcLock($tranId);
        $b[':p_id'] = $tranId;
        eppTaskExec(
            "UPDATE BCS_PO_RECEIPT
                SET TRAN_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), EFF_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), TRAN_TYPE = :p_type,
                    SITE_CODE = :p_site, PURC_ORDER = :p_po, SUPP_CODE = :p_supp, DC_NO = :p_dc, DC_DATE = TO_DATE(:p_dcdt, 'YYYY-MM-DD'),
                    ANAL_CODE = :p_anal, LR_NO = :p_lr, LR_DATE = TO_DATE(:p_lrdt, 'YYYY-MM-DD'), LORRY_NO = :p_lorry,
                    CURR_CODE = :p_curr, EXCH_RATE = {$num(':p_exch')}, ITEM_SER = :p_ser, CHG_ON = SYSDATE, CHG_BY = :p_by,
                    REMARKS = :p_rem, EWAYB_NO = :p_ew, EWAYB_DATE = TO_DATE(:p_ewdt, 'YYYY-MM-DD')
              WHERE TRAN_ID = :p_id AND STATUS = 'N'",
            $b
        );
    } else {
        $smpl = multiRec(
            "SELECT PARAM_VALUE FROM BCS_SITE_PARAMS WHERE SITE_CODE = :p_site AND PARAM_NAME = 'SMPL_SER' AND STATUS = 'A'",
            [':p_site' => $site]
        )[0]['PARAM_VALUE'] ?? '';
        $ref = in_array($po['itemSer'], array_map('trim', explode(',', (string)$smpl)), true) ? 'MR' : 'GR';
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $no = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ref) AS T FROM DUAL", [':p_site' => $site, ':p_yr' => $year, ':p_ref' => $ref]);
        $tranId = trim((string)($no[0]['T'] ?? ''));
        if ($tranId === '') {
            error_log("savePoReceipt: utility_proc.get_tranId('{$site}', '{$year}', '{$ref}') returned no number");
            apiResponse(false, "Unable to generate the receipt number for {$site} (transaction series {$ref}). "
                . "Please ask the administrator to set up the series for this year.", null, 500);
        }
        $b[':p_id'] = $tranId;
        eppTaskExec(
            "INSERT INTO BCS_PO_RECEIPT (TRAN_ID, TRAN_DATE, EFF_DATE, TRAN_TYPE, SITE_CODE, PURC_ORDER, SUPP_CODE, DC_NO, DC_DATE, ANAL_CODE,
                                         AMOUNT, TAX, NET_AMT, TRAN_SER, LR_NO, CONFIRMED, LR_DATE, LORRY_NO, VOUCH_CREATED, STATUS,
                                         CHG_ON, CURR_CODE, EXCH_RATE, ITEM_SER, CHG_BY, REMARKS, EWAYB_NO, EWAYB_DATE)
             VALUES (:p_id, TO_DATE(:p_date, 'YYYY-MM-DD'), TO_DATE(:p_date, 'YYYY-MM-DD'), :p_type, :p_site, :p_po, :p_supp, :p_dc,
                     TO_DATE(:p_dcdt, 'YYYY-MM-DD'), :p_anal, 0, 0, 0, 'P-RCP', :p_lr, 'N', TO_DATE(:p_lrdt, 'YYYY-MM-DD'), :p_lorry,
                     'N', 'N', SYSDATE, :p_curr, {$num(':p_exch')}, :p_ser, :p_by, :p_rem, :p_ew, TO_DATE(:p_ewdt, 'YYYY-MM-DD'))",
            $b
        );
    }

    // An invoice no. that is a despatch of this order's sale order: its lots come in.
    $filled = eppPrcFillFromDespatch($tranId, $v['dcNo'], $empCode);
    if ($filled === false) {
        oci_rollback($sql___func___con);
        apiResponse(false, "Unable to work out the tax for the despatch's items. Nothing was saved.", null, 400);
    }

    $oldDoc = null;
    if ($doc) {
        $oldDoc = multiRec(
            "SELECT ID, DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = 'P-RCP' AND REF_ID IS NULL",
            [':p_id' => $tranId]
        );
        $db = [':p_id' => $tranId];
        eppTaskExec("DELETE FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = 'P-RCP' AND REF_ID IS NULL", $db);
        $storedPath = eppPrcStore($doc);
        eppPrcAddDoc($tranId, null, $doc['name'], $storedPath, $empCode);
    }
    oci_commit($sql___func___con);
    foreach ($oldDoc ?: [] as $od) {
        eppPrcDeleteFile(trim((string)$od['DOC_PATH']));
    }

    $msg = $old ? "Receipt {$tranId} updated." : "Receipt {$tranId} saved.";
    if ($filled === true) {
        $msg .= " The lots were filled from despatch {$v['dcNo']}.";
    }
    apiResponse(true, $msg, eppPrcLoad($tranId, $site));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    if ($storedPath !== '') {
        eppPrcDeleteFile($storedPath);
    }
    error_log("savePoReceipt: " . $e->getMessage());
    apiResponse(false, "Unable to save the receipt. Please try again.", null, 500);
}
