<?php
/*
 * Sales Order: saves the header of a new order, or of a New one.
 * Request:  POST { soNo?, orderCat, itemSer, ordType, billCust, dlvCust, crTerm, allocFlag, custPord, pordDate, divsn,
 *                  remarks, discFlag, bill* (Add1-3, City, Pin, Email, Tele1-3), dlv* (Add1-3, City, State, Pin, Email,
 *                  Tele1-3, Country) }
 * Response: the order, as getSalesOrder.php's { so, lines }
 *
 * The date is today (within the year) for a new order and isn't changed later (Change Order Date is its own screen).
 * Price lists are the site customer's, tax class the customer's, currency the company's. Number:
 * utility_proc.get_tranId(site, year, category; a special order numbers as SO). Category, item series, bill-to and
 * division can't change once the order has lines.
 */

require_once __DIR__ . "/soCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

try {
    eppSoAccess($empCode, true);
    $site = eppPoSite();
    [$year] = eppPoYear();
    $soNo = mb_strtoupper(trim((string)($data['soNo'] ?? '')));
    $up = fn($k) => mb_strtoupper(eppSoT($data[$k] ?? ''));
    $raw = fn($k) => trim((string)($data[$k] ?? ''));

    $old = $soNo !== '' ? eppSoEditable($soNo, $site) : null;
    $hasLines = $old && !empty(multiRec("SELECT 1 AS OK FROM BCS_SO_DETAILS WHERE SALE_ORDER = :p_so AND ROWNUM = 1", [':p_so' => $soNo]));

    $v = [
        'orderCat' => $up('orderCat'), 'itemSer' => $up('itemSer'), 'ordType' => $up('ordType'), 'billCust' => $up('billCust'),
        'dlvCust' => $up('dlvCust'), 'crTerm' => $up('crTerm'), 'allocFlag' => $up('allocFlag') === 'Y' ? 'Y' : 'N',
        'custPord' => $up('custPord'), 'pordDate' => eppPoDate($data['pordDate'] ?? ''), 'divsn' => eppSoT($data['divsn'] ?? ''),
        'remarks' => $up('remarks'), 'discFlag' => $up('discFlag') === 'Y' ? 'Y' : null,
    ];
    if ($hasLines) {
        foreach (['orderCat' => 'ORDER_CAT', 'itemSer' => 'ITEM_SER', 'billCust' => 'CUST_CODE', 'divsn' => 'DIVSN'] as $k => $c) {
            $v[$k] = eppSoT($old[$c]);
        }
    }
    $addr = [];
    foreach (['bill', 'dlv'] as $p) {
        foreach (['Add1', 'Add2', 'Add3', 'City', 'Pin', 'Tele1', 'Tele2', 'Tele3'] as $f) {
            $addr["{$p}{$f}"] = $up("{$p}{$f}");
        }
        $addr["{$p}Email"] = $raw("{$p}Email");
    }
    $addr['dlvState'] = $up('dlvState');
    $addr['dlvCountry'] = $up('dlvCountry');

    $in = fn($val, $opts) => in_array($val, array_column($opts, 'value'), true);
    $errors = [];
    if (!isset(EPP_SO_CATS[$v['orderCat']])) {
        $errors['orderCat'] = "Please select the category.";
    }
    if ($v['itemSer'] === '') {
        $errors['itemSer'] = "Please select the item series.";
    } elseif (!$hasLines && !$in($v['itemSer'], eppSoItemSeries($site))) {
        $errors['itemSer'] = "Please select a sellable item series of this company.";
    }
    if ($v['ordType'] === '') {
        $errors['ordType'] = "Please select the order type.";
    } elseif ($v['itemSer'] !== '' && !$in($v['ordType'], eppSoOrderTypes($site, $v['itemSer']))) {
        $errors['ordType'] = "Please select an order type of this item series.";
    }
    if ($v['billCust'] === '') {
        $errors['billCust'] = "Please select the bill-to customer.";
    } elseif (!$hasLines && !$in($v['billCust'], eppSoBillCustomers($site))) {
        $errors['billCust'] = "This customer can't be billed from this company (inactive, or KYC not done).";
    }
    if ($v['dlvCust'] === '') {
        $errors['dlvCust'] = "Please select the deliver-to customer.";
    } elseif (!$in($v['dlvCust'], eppSoDlvCustomers($site, '', $v['dlvCust']))) {
        $errors['dlvCust'] = "Please select an active customer of this company.";
    }
    if ($v['crTerm'] === '' || !$in($v['crTerm'], eppSoCrTerms())) {
        $errors['crTerm'] = "Please select the credit term.";
    }
    if ($v['divsn'] === '') {
        $errors['divsn'] = "Please select the division.";
    } elseif (!$hasLines && $v['billCust'] !== '' && !$in($v['divsn'], eppSoDivisions($v['billCust']))) {
        $errors['divsn'] = "Please select a division of this customer with KYC done.";
    }
    if ($raw('pordDate') !== '' && $v['pordDate'] === '') {
        $errors['pordDate'] = "Please enter a valid reference date.";
    }
    if ($addr['dlvAdd1'] === '') {
        $errors['dlvAdd1'] = "Please enter the delivery address.";
    }
    if ($addr['dlvCity'] === '') {
        $errors['dlvCity'] = "Please enter the delivery city.";
    }
    if ($addr['dlvTele1'] === '') {
        $errors['dlvTele1'] = "Please enter the delivery telephone.";
    }
    if ($addr['dlvState'] !== '' && !$in($addr['dlvState'], eppSoStates())) {
        $errors['dlvState'] = "Please select a valid state.";
    }
    foreach (['dlvEmail', 'billEmail'] as $k) {
        if ($addr[$k] !== '' && !filter_var($addr[$k], FILTER_VALIDATE_EMAIL)) {
            $errors[$k] = "Please enter a valid email address.";
        }
    }
    $cols = [
        'custPord' => 'CUST_PORD', 'remarks' => 'REMARKS',
        'billAdd1' => 'BILL_ADD1', 'billAdd2' => 'BILL_ADD2', 'billAdd3' => 'BILL_ADD3', 'billCity' => 'BILL_CITY', 'billPin' => 'BILL_PIN',
        'billEmail' => 'BILL_EMAIL', 'billTele1' => 'BILL_TELE1', 'billTele2' => 'BILL_TELE2', 'billTele3' => 'BILL_TELE3',
        'dlvAdd1' => 'DLV_ADD1', 'dlvAdd2' => 'DLV_ADD2', 'dlvAdd3' => 'DLV_ADD3', 'dlvCity' => 'DLV_CITY', 'dlvPin' => 'DLV_PIN',
        'dlvEmail' => 'DLV_EMAIL', 'dlvTele1' => 'DLV_TELE1', 'dlvTele2' => 'DLV_TELE2', 'dlvTele3' => 'DLV_TELE3',
    ];
    $all = $v + $addr;
    foreach ($cols as $k => $c) {
        $max = eppSoSize($c, 0);
        if ($max > 0 && mb_strlen((string)$all[$k]) > $max && !isset($errors[$k])) {
            $errors[$k] = "At most {$max} characters.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }

    $info = multiRec(
        "SELECT PRICE_LIST, PRICE_LIST_CLG FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_c AND SITE_CODE = :p_s",
        [':p_c' => $v['billCust'], ':p_s' => $site]
    )[0] ?? [];
    [, $curr, $rt] = eppSoFin($site);
    $by = eppSoBy($empCode);
    $nul = fn($x) => $x === '' ? null : $x;
    $b = [
        ':p_type' => $v['ordType'], ':p_cat' => $v['orderCat'], ':p_cust' => $v['billCust'], ':p_dlv' => $v['dlvCust'],
        ':p_ser' => $v['itemSer'], ':p_pord' => $nul($v['custPord']), ':p_pdate' => $nul($v['pordDate']),
        ':p_tcls' => $nul(eppSoTaxClass($site, $v['billCust'])), ':p_pl' => $nul(eppSoT($info['PRICE_LIST'] ?? '')),
        ':p_plc' => $nul(eppSoT($info['PRICE_LIST_CLG'] ?? '')), ':p_cr' => $v['crTerm'], ':p_site' => $site,
        ':p_curr' => $nul($curr), ':p_rt' => $nul($rt), ':p_rem' => $nul($v['remarks']), ':p_alloc' => $v['allocFlag'],
        ':p_disc' => $v['discFlag'], ':p_div' => $v['divsn'], ':p_by' => $by,
    ];
    $map = [
        'DLV_ADD1' => 'dlvAdd1', 'DLV_ADD2' => 'dlvAdd2', 'DLV_ADD3' => 'dlvAdd3', 'DLV_CITY' => 'dlvCity', 'STATE_CODE_DLV' => 'dlvState',
        'COUNT_CODE_DLV' => 'dlvCountry', 'DLV_PIN' => 'dlvPin', 'DLV_EMAIL' => 'dlvEmail', 'DLV_TELE1' => 'dlvTele1',
        'DLV_TELE2' => 'dlvTele2', 'DLV_TELE3' => 'dlvTele3', 'BILL_ADD1' => 'billAdd1', 'BILL_ADD2' => 'billAdd2',
        'BILL_ADD3' => 'billAdd3', 'BILL_CITY' => 'billCity', 'BILL_PIN' => 'billPin', 'BILL_EMAIL' => 'billEmail',
        'BILL_TELE1' => 'billTele1', 'BILL_TELE2' => 'billTele2', 'BILL_TELE3' => 'billTele3',
    ];
    $i = 0;
    $set = [];
    foreach ($map as $col => $k) {
        $b[":p_a{$i}"] = $nul((string)$addr[$k]);
        $set[$col] = ":p_a{$i}";
        $i++;
    }
    $rtSql = eppItemNumSql(':p_rt');

    if ($old) {
        eppSoLock($soNo);
        $b[':p_so'] = $soNo;
        $addrSet = implode(', ', array_map(fn($c, $bind) => "{$c} = {$bind}", array_keys($set), $set));
        eppTaskExec(
            "UPDATE BCS_SALES_ORDER
                SET ORDER_TYPE = :p_type, ORDER_CAT = :p_cat, CUST_CODE = :p_cust, CUST_CODE_BIL = :p_cust, CUST_CODE_DLV = :p_dlv,
                    ITEM_SER = :p_ser, CUST_PORD = :p_pord, PORD_DATE = TO_DATE(:p_pdate, 'YYYY-MM-DD'), TAX_CLASS = :p_tcls,
                    PRICE_LIST = :p_pl, PRICE_LIST_CLG = :p_plc, CR_TERM = :p_cr, CURR_CODE = :p_curr, EXCH_RATE = {$rtSql},
                    REMARKS = :p_rem, ALLOC_FLAG = :p_alloc, DISC_FLAG = :p_disc, DIVSN = :p_div, {$addrSet},
                    CONFIRMED = 'N', STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE SALE_ORDER = :p_so AND SITE_CODE = :p_site AND NVL(TRIM(STATUS), 'N') = 'N'",
            $b
        );
        $msg = "Sale order {$soNo} updated.";
    } else {
        if ($year === '') {
            apiResponse(false, "Please choose the EPP year first.", null, 400);
        }
        $ref = $v['orderCat'] === 'SP' ? 'SO' : $v['orderCat'];
        try {
            $soNo = eppSoTranId($site, $ref);
        } catch (RuntimeException $e) {
            error_log("saveSalesOrder: " . $e->getMessage());
            apiResponse(false, "Unable to generate the sale order number for {$site} (transaction series {$ref}). "
                . "Please check its number series set-up.", null, 500);
        }
        $b[':p_so'] = $soNo;
        $b[':p_date'] = eppSoDefaultDate();
        eppTaskExec(
            "INSERT INTO BCS_SALES_ORDER (SALE_ORDER, ORDER_TYPE, ORDER_CAT, ORDER_DATE, CUST_CODE, CUST_CODE_DLV, CUST_CODE_BIL, ITEM_SER,
                                          CUST_PORD, PORD_DATE, TAX_CLASS, PRICE_LIST, PRICE_LIST_CLG, CR_TERM, SITE_CODE, CONFIRMED,
                                          CURR_CODE, EXCH_RATE, REMARKS, STATUS, STATUS_DATE, ALLOC_FLAG, SITE_CODE_SHIP, DISC_FLAG, DIVSN,
                                          " . implode(', ', array_keys($set)) . ", CHG_ON, CHG_BY)
             VALUES (:p_so, :p_type, :p_cat, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_cust, :p_dlv, :p_cust, :p_ser,
                     :p_pord, TO_DATE(:p_pdate, 'YYYY-MM-DD'), :p_tcls, :p_pl, :p_plc, :p_cr, :p_site, 'N',
                     :p_curr, {$rtSql}, :p_rem, 'N', SYSDATE, :p_alloc, :p_site, :p_disc, :p_div,
                     " . implode(', ', $set) . ", SYSDATE, :p_by)",
            $b
        );
        $msg = "Sale order {$soNo} saved. Now add its items on the Sale Order Details tab.";
    }
    oci_commit($sql___func___con);
    apiResponse(true, $msg, eppSoLoad($soNo));
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveSalesOrder: " . $e->getMessage());
    apiResponse(false, "Unable to save the sale order. Please try again.", null, 500);
}
