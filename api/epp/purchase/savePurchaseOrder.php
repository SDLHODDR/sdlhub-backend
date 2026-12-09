<?php
/*
 * Purchase Order: saves the header of a new order, or of a New one.
 * Request:  POST { poNo?, ordDate, itemSer, suppCode, ordType, dlvTerm, siteDlv, siteBill, currency, exchRate, remarks }
 * Response: the order, as getPurchaseOrder.php's { po, lines, terms }
 *
 * Credit term and price list are the supplier's. A new order's number: utility_proc.get_tranId(site, year,
 * 'PS' for the item series in the site parameter SMPL_SER, else 'PO'); it gets the site's default
 * declarations (BCS_SITE_DECLARATION, P-ORD). Item series and supplier can't change once it has lines.
 */

require_once __DIR__ . "/poCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppPoAccess($empCode, true);
    $site = eppPoSite();
    [$year, $fr, $to] = eppPoYear();
    $poNo = mb_strtoupper(trim((string)($data['poNo'] ?? '')));
    $up = fn($k) => mb_strtoupper(eppPoText($data[$k] ?? ''));
    $v = [
        'ordDate'  => eppPoDate($data['ordDate'] ?? ''),
        'itemSer'  => $up('itemSer'),
        'suppCode' => $up('suppCode'),
        'ordType'  => $up('ordType'),
        'dlvTerm'  => $up('dlvTerm'),
        'siteDlv'  => $up('siteDlv'),
        'siteBill' => $up('siteBill'),
        'currency' => $up('currency'),
        'exchRate' => eppPoNum($data['exchRate'] ?? '', 4, true),
        'remarks'  => $up('remarks'),
    ];

    $old = $poNo !== '' ? eppPoEditable($poNo, $site) : null;
    $hasLines = $old && !empty(multiRec("SELECT 1 AS OK FROM BCS_PO_DETAILS WHERE PURC_ORDER = :p_po AND ROWNUM = 1", [':p_po' => $poNo]));
    if ($hasLines) {
        $v['itemSer'] = trim((string)$old['ITEM_SER']);
        $v['suppCode'] = trim((string)$old['SUPP_CODE']);
    }

    $in = fn($val, $opts) => in_array($val, array_column($opts, 'value'), true);
    $errors = [];
    if (trim((string)($data['ordDate'] ?? '')) === '' || $v['ordDate'] === '') {
        $errors['ordDate'] = "Please enter the order date.";
    } elseif ($fr !== '' && ($v['ordDate'] < $fr || $v['ordDate'] > $to)) {
        $errors['ordDate'] = "The order date must be in the chosen year (" . date('d-M-Y', strtotime($fr)) . " to " . date('d-M-Y', strtotime($to)) . ").";
    }
    if ($v['itemSer'] === '') {
        $errors['itemSer'] = "Please select the item series.";
    } elseif (!$hasLines && !$in($v['itemSer'], eppPoItemSeries($site))) {
        $errors['itemSer'] = "Please select a purchasable item series of this company.";
    }
    if ($v['suppCode'] === '') {
        $errors['suppCode'] = "Please select the supplier.";
    } elseif (!$hasLines && !$in($v['suppCode'], eppPoSuppliers($site))) {
        $errors['suppCode'] = "Please select an active supplier of this company.";
    }
    if ($v['ordType'] === '') {
        $errors['ordType'] = "Please select the order type.";
    } elseif ($v['itemSer'] !== '' && !$in($v['ordType'], eppPoOrderTypes($site, $v['itemSer']))) {
        $errors['ordType'] = "Please select an order type of this item series.";
    }
    if ($v['dlvTerm'] !== '' && !$in($v['dlvTerm'], eppPoDlvTerms())) {
        $errors['dlvTerm'] = "Please select a valid delivery term.";
    }
    $sites = eppPoSites($site);
    if ($v['siteDlv'] === '' || !$in($v['siteDlv'], $sites)) {
        $errors['siteDlv'] = "Please select the delivery site.";
    }
    if ($v['siteBill'] === '' || !$in($v['siteBill'], $sites)) {
        $errors['siteBill'] = "Please select the billing site.";
    }
    if ($v['currency'] === '' || !$in($v['currency'], eppPoCurrencies())) {
        $errors['currency'] = "Please select the currency.";
    }
    if ($v['exchRate'] === '') {
        $errors['exchRate'] = trim((string)($data['exchRate'] ?? '')) === '' ? "Please enter the exchange rate." : "Please enter a rate above 0 (up to 4 decimals).";
    }
    $remMax = eppPoSize('BCS_PURCHASE_ORDER', 'REMARKS', 300);
    if (mb_strlen($v['remarks']) > $remMax) {
        $errors['remarks'] = "Remarks can be at most {$remMax} characters.";
    }
    $supp = $v['suppCode'] !== '' ? eppPoSupplierInfo($site, $v['suppCode']) : null;
    if (!$errors && $supp && $supp['crTerm'] === '') {
        $errors['suppCode'] = "This supplier has no active credit term for {$site}. Please set it in the supplier master.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $emp = multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_emp", [':p_emp' => $empCode]);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [
        ':p_date' => $v['ordDate'], ':p_type' => $v['ordType'], ':p_supp' => $v['suppCode'], ':p_dlv' => $v['siteDlv'],
        ':p_site' => $site, ':p_bill' => $v['siteBill'], ':p_dept' => trim((string)($emp[0]['DEPT_CODE'] ?? '')), ':p_emp' => $by,
        ':p_ser' => $v['itemSer'], ':p_cr' => $supp['crTerm'], ':p_curr' => $v['currency'], ':p_rt' => $v['exchRate'],
        ':p_dt' => $v['dlvTerm'] === '' ? null : $v['dlvTerm'], ':p_rem' => $v['remarks'] === '' ? null : $v['remarks'],
        ':p_pl' => $supp['priceList'] === '' ? null : $supp['priceList'],
    ];
    $rt = eppItemNumSql(':p_rt');

    if ($old) {
        eppPoLock($poNo);
        $b[':p_po'] = $poNo;
        eppTaskExec(
            "UPDATE BCS_PURCHASE_ORDER
                SET ORD_DATE = TO_DATE(:p_date, 'YYYY-MM-DD'), PORD_TYPE = :p_type, SUPP_CODE = :p_supp, SITE_CODE_DLV = :p_dlv,
                    SITE_CODE_BILL = :p_bill, STATUS_DATE = SYSDATE, DEPT_CODE = :p_dept, EMP_CODE = :p_emp, ITEM_SER = :p_ser,
                    CR_TERM = :p_cr, CURR_CODE = :p_curr, EXCH_RATE = {$rt}, DLV_TERM = :p_dt, REMARKS = :p_rem,
                    PRICE_LIST = :p_pl, CHG_ON = SYSDATE, CHG_BY = :p_emp
              WHERE PURC_ORDER = :p_po AND SITE_CODE_ORD = :p_site AND NVL(TRIM(STATUS), 'N') = 'N'",
            $b
        );
        $msg = "Purchase order {$poNo} updated.";
    } else {
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $smpl = multiRec(
            "SELECT PARAM_VALUE FROM BCS_SITE_PARAMS WHERE SITE_CODE = :p_site AND PARAM_NAME = 'SMPL_SER' AND STATUS = 'A'",
            [':p_site' => $site]
        )[0]['PARAM_VALUE'] ?? '';
        $ref = in_array($v['itemSer'], array_map('trim', explode(',', (string)$smpl)), true) ? 'PS' : 'PO';
        $no = multiRec("SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ref) AS PO FROM DUAL", [':p_site' => $site, ':p_yr' => $year, ':p_ref' => $ref]);
        $poNo = trim((string)($no[0]['PO'] ?? ''));
        if ($poNo === '') {
            error_log("savePurchaseOrder: utility_proc.get_tranId('{$site}', '{$year}', '{$ref}') returned no number");
            apiResponse(false, "Unable to generate the purchase order number for {$site} (transaction series {$ref}). "
                . "Please check its number series set-up.", null, 500);
        }
        $b[':p_po'] = $poNo;
        eppTaskExec(
            "INSERT INTO BCS_PURCHASE_ORDER (PURC_ORDER, ORD_DATE, PORD_TYPE, SUPP_CODE, SITE_CODE_DLV, SITE_CODE_ORD, SITE_CODE_BILL,
                                             STATUS, STATUS_DATE, DEPT_CODE, EMP_CODE, ITEM_SER, CR_TERM, ORD_AMT, TAX_AMT, TOT_AMT,
                                             CURR_CODE, EXCH_RATE, CONFIRMED, DLV_TERM, REMARKS, PRICE_LIST, CHG_ON, CHG_BY)
             VALUES (:p_po, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_type, :p_supp, :p_dlv, :p_site, :p_bill,
                     'N', SYSDATE, :p_dept, :p_emp, :p_ser, :p_cr, 0, 0, 0,
                     :p_curr, {$rt}, 'N', :p_dt, :p_rem, :p_pl, SYSDATE, :p_emp)",
            $b
        );
        $db = [':p_po' => $poNo, ':p_site' => $site];
        eppTaskExec(
            "INSERT INTO BCS_TRAN_DECLARATION (TRAN_ID, DESCR, DECL_ID)
             SELECT :p_po, DESCR, ID FROM BCS_SITE_DECLARATION
              WHERE STATUS = 'A' AND DEFAULT_PRINT = 'Y' AND SITE_CODE = :p_site AND TRAN_REF = 'P-ORD'",
            $db
        );
        $msg = "Purchase order {$poNo} saved. Now add its items and terms.";
    }
    oci_commit($sql___func___con);

    apiResponse(true, $msg, eppPoLoad($poNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("savePurchaseOrder: " . $e->getMessage());
    apiResponse(false, "Unable to save the purchase order. Please try again.", null, 500);
}
