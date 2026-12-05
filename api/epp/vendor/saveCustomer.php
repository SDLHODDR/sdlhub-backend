<?php
/*
 * Saves one part of a customer (old customer_sv.php). Every save sets the customer pending
 * ('T') and raises its "customer" task, as before (a further change while it is pending
 * refreshes the same open task).
 *
 * Request: POST { section, code, row }
 *   basic    row = Basic Info fields (+ EMP_CODE); code '' creates the customer
 *            (code from utility_proc.get_cust_code for the login site)
 *   address  row = { id, ADDR1..3, CITY, STATE_CODE, COUNT_CODE, PIN, TELE1..3, EMAIL_ADDR, GST_NO, BILL_ADDR_FLAG }
 *            the billing address (Y) is the only one, and is copied onto the customer
 *   site     row = { id, SITE_CODE, TAX_CLASS, PRICE_LIST, PRICE_LIST_CLG, SITE_CODE_RCP,
 *                    GST_STATE_CODE, REPT_GRP, EWAYBILL_DISTANCE, PDC_APPL }   (one row per site)
 *   email    row = { id, DIVSN, DIVSN_STATE_CODE, EMAIL_ID, KYC_FLAG }
 *   link     row = SO-PO-SO { id, SITE_CODE, SITE_CODE_PO, SUPP_CODE_PO, ITEM_SER_PO, ORD_TYPE_PO,
 *                    DLV_TERM_PO, SITE_CODE_SO, CUST_CODE_SO, CUST_CODE_DLV_SO, ITEM_SER_SO,
 *                    ORD_TYPE_SO, ORDER_CAT }
 * Response: { customer (reloaded), customers (picker list, after a basic save) }
 * Field errors come back in `errors` (400).
 *
 * Not carried over from the old page: an update no longer resets the currency or blanks the
 * columns the form doesn't show, the HO manager can be cleared, and site rows keep their status.
 */

require_once __DIR__ . "/customerCommon.php";

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    apiResponse(false, "Invalid request method.", null, 405);
}

/** Stops with the field errors, if any. */
function eppCustStopOnErrors(array $errors): void
{
    if (!empty($errors)) {
        apiResponse(false, "Please correct the highlighted fields.", null, 400, $errors);
    }
}

/** Builds "COL = :p_col" / binds for the given values; dates and numbers converted. */
function eppCustSetList(array $values, array $types, array &$binds): array
{
    $sets = [];
    foreach ($values as $col => $value) {
        $bind = ':p_' . strtolower($col);
        $binds[$bind] = $value;
        $type = $types[$col] ?? 'text';
        $sets[$col] = $type === 'date' ? "TO_DATE({$bind}, 'YYYY-MM-DD')" : ($type === 'number' ? "TO_NUMBER({$bind})" : $bind);
    }
    return $sets;
}

try {
    $section = strtolower(trim((string)($data['section'] ?? '')));
    $code = mb_strtoupper(trim((string)($data['code'] ?? '')));
    $row = is_array($data['row'] ?? null) ? $data['row'] : [];
    if (!in_array($section, ['basic', 'address', 'site', 'email', 'link'], true)) {
        apiResponse(false, "Invalid request.", null, 400);
    }
    if ($section !== 'basic' && $code === '') {
        apiResponse(false, "Please save the customer's basic info first.", null, 400);
    }
    $name = eppCustCanChange($empCode, $code);
    $by = mb_substr($empCode, 0, 10);
    $options = eppCustOptions();
    $errors = [];

    if ($section === 'basic') {
        $current = $code !== '' ? (eppCustGet($code)['basic'] ?? []) : [];
        $labels = [
            'CUST_NAME' => 'Customer Name', 'CHQ_NAME' => 'Cheque Name', 'CUST_TYPE' => 'Customer Type',
            'LEGAL_NAME' => 'Legal Name', 'BANK_NAME' => 'Bank Name', 'AC_BRANCH_NAME' => 'Branch Name',
            'AC_NO' => 'Account No.', 'AC_IFSC_NO' => 'IFSC Code', 'ACCT_CODE_AR' => 'A/c Code Receivable',
            'CCTR_CODE_AR' => 'Cost Centre Receivable', 'BUS_TYPE' => 'Business Type', 'BUS_SINCE' => 'Business Since',
            'SUPPLY_TYPE' => 'Supply Type', 'CONT_PERS' => 'Contact Person', 'CONT_PERS_TELE1' => 'Contact No.',
            'EMAIL_ADDR' => 'Email', 'PAN_NO' => 'PAN No.', 'CR_TERM' => 'Credit Term', 'BLACK_LISTED' => 'Black Listed',
            'BLACK_LISTED_DATE' => 'Black Listed Date', 'TAX_TYPE' => 'Tax Type', 'PARTY_CODE_SFM' => 'SFM Code',
            'ACCT_CODE_ADV' => 'A/c Code Advance', 'CCTR_CODE_ADV' => 'Cost Centre Advance',
        ];
        $values = [];
        foreach (EPP_CUST_BASIC as $col => $type) {
            $values[$col] = eppCustValue(
                $errors, $col, $labels[$col], $row[$col] ?? null, 'BCS_CUSTOMER', $col,
                $type === 'select' ? 'select' : $type, in_array($col, EPP_CUST_BASIC_REQUIRED, true)
            );
        }
        if (($values['BLACK_LISTED'] ?? null) !== 'Y') {
            $values['BLACK_LISTED_DATE'] = null;
        }
        if ($values['PAN_NO'] !== null && $values['PAN_NO'] !== ($current['PAN_NO'] ?? null) && !isset($errors['PAN_NO'])
            && !preg_match('/^[A-Z]{5}[0-9]{4}[A-Z]$/', $values['PAN_NO'])) {
            $errors['PAN_NO'] = "Please enter a valid PAN (e.g. ABCDE1234F).";
        }
        $lists = [
            'CUST_TYPE' => $options['custTypes'], 'ACCT_CODE_AR' => $options['accounts'],
            'CCTR_CODE_AR' => eppCustCctrs((string)$values['ACCT_CODE_AR']), 'BUS_TYPE' => $options['busTypes'],
            'SUPPLY_TYPE' => $options['supplyTypes'], 'CR_TERM' => $options['creditTerms'], 'BLACK_LISTED' => $options['yesNo'],
            'TAX_TYPE' => $options['taxTypes'], 'ACCT_CODE_ADV' => $options['accounts'],
            'CCTR_CODE_ADV' => eppCustCctrs((string)$values['ACCT_CODE_ADV']),
        ];
        foreach ($lists as $col => $list) {
            eppCustInList($errors, $col, $labels[$col], $values[$col], $list, $current[$col] ?? null);
        }
        $emp = eppCustValue($errors, 'EMP_CODE', 'Concern HO Manager', $row['EMP_CODE'] ?? null, 'BCS_CUSTOMER', 'CHG_BY', 'select');
        eppCustInList($errors, 'EMP_CODE', 'Concern HO Manager', $emp, $options['employees'], $current['EMP_CODE'] ?? null);
        eppCustStopOnErrors($errors);

        $binds = [];
        $sets = eppCustSetList($values, array_merge(EPP_CUST_BASIC, ['BUS_TYPE' => 'number']), $binds);
        $binds[':p_chg_by'] = $by;
        if ($code === '') {
            $login = eppCustLoginSite();
            $code = eppCustNewCode($login, $values['CUST_NAME']);
            $binds[':p_cust_code'] = $code;
            $binds[':p_curr_code'] = $login['currency'] !== '' ? $login['currency'] : null;
            eppCustExec(
                "INSERT INTO BCS_CUSTOMER (CUST_CODE, SH_NAME, GROUP_CODE, CUST_CODE_BIL, CURR_CODE, STATUS, CHG_DATE, CHG_USER, CHG_ON, CHG_BY, "
                    . implode(', ', array_keys($sets)) . ")
                 VALUES (:p_cust_code, :p_cust_name, :p_cust_code, :p_cust_code, :p_curr_code, 'T', SYSDATE, :p_chg_by, SYSDATE, :p_chg_by, "
                    . implode(', ', $sets) . ")",
                $binds
            );
        } else {
            $binds[':p_cust_code'] = $code;
            $assign = array_map(fn($c, $v) => "{$c} = {$v}", array_keys($sets), $sets);
            eppCustExec(
                "UPDATE BCS_CUSTOMER SET " . implode(', ', $assign) . ", SH_NAME = :p_cust_name,
                        CHG_DATE = SYSDATE, CHG_USER = :p_chg_by, CHG_ON = SYSDATE, CHG_BY = :p_chg_by
                  WHERE CUST_CODE = :p_cust_code",
                $binds
            );
        }
        $name = $values['CUST_NAME'];

        // Concern HO manager: one row, or none when cleared.
        $empBinds = [':p_cust_code' => $code];
        $currentEmp = $current['EMP_CODE'] ?? '';
        if (($emp ?? '') !== $currentEmp) {
            eppCustExec("DELETE FROM BCS_CUST_EMP WHERE CUST_CODE = :p_cust_code", $empBinds);
            if ($emp !== null) {
                $empBinds = [':p_cust_code' => $code, ':p_emp' => $emp];
                eppCustExec("INSERT INTO BCS_CUST_EMP (CUST_CODE, EMP_CODE) VALUES (:p_cust_code, :p_emp)", $empBinds);
            }
        }
    } elseif ($section === 'address') {
        $id = eppCustRowId($row['id'] ?? '');
        $fields = [
            'ADDR1' => ['Address Line 1', 'text', true], 'ADDR2' => ['Address Line 2', 'text', false],
            'ADDR3' => ['Address Line 3', 'text', false], 'CITY' => ['City', 'text', true],
            'STATE_CODE' => ['State', 'select', true], 'COUNT_CODE' => ['Country', 'select', false],
            'PIN' => ['Pin Code', 'text', true], 'TELE1' => ['Telephone 1', 'text', true],
            'TELE2' => ['Telephone 2', 'text', false], 'TELE3' => ['Telephone 3', 'text', false],
            'GST_NO' => ['GST No.', 'text', false], 'EMAIL_ADDR' => ['Email', 'email', false],
        ];
        $values = [];
        foreach ($fields as $col => [$label, $type, $required]) {
            $values[$col] = eppCustValue($errors, $col, $label, $row[$col] ?? null, 'BCS_CUSTOMER_ADDR', $col, $type, $required);
        }
        $existing = $id === '' ? null : (multiRec(
            "SELECT STATE_CODE, COUNT_CODE FROM BCS_CUSTOMER_ADDR WHERE ID = :p_id AND CUST_CODE = :p_cust_code",
            [':p_id' => $id, ':p_cust_code' => $code]
        )[0] ?? null);
        if ($id !== '' && !$existing) {
            apiResponse(false, "This address no longer exists. Please reload.", null, 404);
        }
        eppCustInList($errors, 'STATE_CODE', 'State', $values['STATE_CODE'], $options['states'], trim((string)($existing['STATE_CODE'] ?? '')) ?: null);
        eppCustInList($errors, 'COUNT_CODE', 'Country', $values['COUNT_CODE'], $options['countries'], trim((string)($existing['COUNT_CODE'] ?? '')) ?: null);
        if ($values['PIN'] !== null && !isset($errors['PIN']) && !preg_match('/^[0-9A-Z -]+$/', $values['PIN'])) {
            $errors['PIN'] = "Please enter a valid pin code.";
        }
        eppCustStopOnErrors($errors);
        $bill = ($row['BILL_ADDR_FLAG'] ?? '') === 'Y' ? 'Y' : null;

        if ($bill === 'Y') {
            $b = [':p_cust_code' => $code];
            eppCustExec("UPDATE BCS_CUSTOMER_ADDR SET BILL_ADDR_FLAG = NULL WHERE CUST_CODE = :p_cust_code AND BILL_ADDR_FLAG IS NOT NULL", $b);
        }
        $binds = [];
        $sets = eppCustSetList($values + ['BILL_ADDR_FLAG' => $bill], [], $binds);
        $binds[':p_chg_by'] = $by;
        $binds[':p_cust_code'] = $code;
        if ($id === '') {
            eppCustExec(
                "INSERT INTO BCS_CUSTOMER_ADDR (CUST_CODE, CHG_ON, CHG_BY, " . implode(', ', array_keys($sets)) . ")
                 VALUES (:p_cust_code, SYSDATE, :p_chg_by, " . implode(', ', $sets) . ")",
                $binds
            );
        } else {
            $binds[':p_id'] = $id;
            $assign = array_map(fn($c, $v) => "{$c} = {$v}", array_keys($sets), $sets);
            eppCustExec(
                "UPDATE BCS_CUSTOMER_ADDR SET " . implode(', ', $assign) . ", CHG_ON = SYSDATE, CHG_BY = :p_chg_by
                  WHERE ID = :p_id AND CUST_CODE = :p_cust_code",
                $binds
            );
        }
        if ($bill === 'Y') {
            // The billing address is also the customer's own address (as before; now with the country).
            $copy = ['ADDR1', 'ADDR2', 'ADDR3', 'CITY', 'STATE_CODE', 'COUNT_CODE', 'PIN', 'TELE1', 'TELE2', 'TELE3', 'GST_NO'];
            $b = [':p_cust_code' => $code];
            $copySets = eppCustSetList(array_intersect_key($values, array_flip($copy)), [], $b);
            eppCustExec(
                "UPDATE BCS_CUSTOMER SET " . implode(', ', array_map(fn($c, $v) => "{$c} = {$v}", array_keys($copySets), $copySets)) . "
                  WHERE CUST_CODE = :p_cust_code",
                $b
            );
        }
    } elseif ($section === 'site') {
        $id = eppCustRowId($row['id'] ?? '');
        $existing = $id === '' ? null : (multiRec(
            "SELECT SITE_CODE, TAX_CLASS, PRICE_LIST, PRICE_LIST_CLG, SITE_CODE_RCP, GST_STATE_CODE FROM BCS_SITE_CUSTOMER
              WHERE ID = :p_id AND CUST_CODE = :p_cust_code",
            [':p_id' => $id, ':p_cust_code' => $code]
        )[0] ?? null);
        if ($id !== '' && !$existing) {
            apiResponse(false, "This site row no longer exists. Please reload.", null, 404);
        }
        $site = $existing ? trim((string)$existing['SITE_CODE'])
            : eppCustValue($errors, 'SITE_CODE', 'Site', $row['SITE_CODE'] ?? null, 'BCS_SITE_CUSTOMER', 'SITE_CODE', 'select', true);
        if (!$existing) {
            eppCustInList($errors, 'SITE_CODE', 'Site', $site, $options['sites']);
            if ($site !== null && !isset($errors['SITE_CODE']) && !empty(multiRec(
                "SELECT 1 AS X FROM BCS_SITE_CUSTOMER WHERE SITE_CODE = :p_site AND CUST_CODE = :p_cust_code",
                [':p_site' => $site, ':p_cust_code' => $code]
            ))) {
                $errors['SITE_CODE'] = "This customer is already added for site {$site}.";
            }
        }
        $fields = [
            'TAX_CLASS' => ['Tax Class', 'select', $options['taxClasses']], 'PRICE_LIST' => ['Price List', 'select', $options['priceLists']],
            'PRICE_LIST_CLG' => ['Price List Clg', 'select', $options['priceLists']], 'SITE_CODE_RCP' => ['Receivable Site', 'select', $options['sites']],
            'GST_STATE_CODE' => ['GST State', 'select', $options['gstStates']], 'REPT_GRP' => ['Group Company', 'text', null],
            'EWAYBILL_DISTANCE' => ['E-Way Distance', 'number', null],
        ];
        $values = [];
        foreach ($fields as $col => [$label, $type, $list]) {
            $values[$col] = eppCustValue($errors, $col, $label, $row[$col] ?? null, 'BCS_SITE_CUSTOMER', $col, $type);
            if ($list !== null) {
                eppCustInList($errors, $col, $label, $values[$col], $list, trim((string)($existing[$col] ?? '')) ?: null);
            }
        }
        eppCustStopOnErrors($errors);
        $values['PDC_APPL'] = ($row['PDC_APPL'] ?? '') === 'Y' ? 'Y' : 'N';

        $binds = [];
        $sets = eppCustSetList($values, ['EWAYBILL_DISTANCE' => 'number'], $binds);
        $binds[':p_chg_by'] = $by;
        $binds[':p_cust_code'] = $code;
        if (!$existing) {
            $binds[':p_site'] = $site;
            eppCustExec(
                "INSERT INTO BCS_SITE_CUSTOMER (SITE_CODE, CUST_CODE, CHG_DATE, CHG_USER, CHG_TERM, CHG_ON, CHG_BY, " . implode(', ', array_keys($sets)) . ")
                 VALUES (:p_site, :p_cust_code, SYSDATE, :p_chg_by, '.', SYSDATE, :p_chg_by, " . implode(', ', $sets) . ")",
                $binds
            );
        } else {
            $binds[':p_id'] = $id;
            $assign = array_map(fn($c, $v) => "{$c} = {$v}", array_keys($sets), $sets);
            eppCustExec(
                "UPDATE BCS_SITE_CUSTOMER SET " . implode(', ', $assign) . ",
                        CHG_DATE = SYSDATE, CHG_USER = :p_chg_by, CHG_TERM = '.', CHG_ON = SYSDATE, CHG_BY = :p_chg_by
                  WHERE ID = :p_id AND CUST_CODE = :p_cust_code",
                $binds
            );
        }
    } elseif ($section === 'email') {
        $id = eppCustRowId($row['id'] ?? '');
        $existing = $id === '' ? null : (multiRec(
            "SELECT DIVSN, DIVSN_STATE_CODE FROM BCS_SUNDRY_EMAIL WHERE ID = :p_id AND SUNDRY_TYPE = 'C' AND SUNDRY_CODE = :p_cust_code",
            [':p_id' => $id, ':p_cust_code' => $code]
        )[0] ?? null);
        if ($id !== '' && !$existing) {
            apiResponse(false, "This email row no longer exists. Please reload.", null, 404);
        }
        $values = [
            'DIVSN' => eppCustValue($errors, 'DIVSN', 'Division', $row['DIVSN'] ?? null, 'BCS_SUNDRY_EMAIL', 'DIVSN', 'select', true),
            'DIVSN_STATE_CODE' => eppCustValue($errors, 'DIVSN_STATE_CODE', 'State', $row['DIVSN_STATE_CODE'] ?? null, 'BCS_SUNDRY_EMAIL', 'DIVSN_STATE_CODE', 'select'),
            'EMAIL_ID' => eppCustValue($errors, 'EMAIL_ID', 'Email', $row['EMAIL_ID'] ?? null, 'BCS_SUNDRY_EMAIL', 'EMAIL_ID', 'email', true),
        ];
        eppCustInList($errors, 'DIVSN', 'Division', $values['DIVSN'], $options['divisions'], trim((string)($existing['DIVSN'] ?? '')) ?: null);
        eppCustInList($errors, 'DIVSN_STATE_CODE', 'State', $values['DIVSN_STATE_CODE'], $options['states'], trim((string)($existing['DIVSN_STATE_CODE'] ?? '')) ?: null);
        eppCustStopOnErrors($errors);
        $values['KYC_FLAG'] = ($row['KYC_FLAG'] ?? '') === 'Y' ? 'Y' : 'N';

        $binds = [];
        $sets = eppCustSetList($values, [], $binds);
        $binds[':p_chg_by'] = mb_substr($empCode, 0, 15);
        $binds[':p_cust_code'] = $code;
        if ($id === '') {
            eppCustExec(
                "INSERT INTO BCS_SUNDRY_EMAIL (SUNDRY_TYPE, SUNDRY_CODE, CHG_ON, CHG_BY, " . implode(', ', array_keys($sets)) . ")
                 VALUES ('C', :p_cust_code, SYSDATE, :p_chg_by, " . implode(', ', $sets) . ")",
                $binds
            );
        } else {
            $binds[':p_id'] = $id;
            $assign = array_map(fn($c, $v) => "{$c} = {$v}", array_keys($sets), $sets);
            eppCustExec(
                "UPDATE BCS_SUNDRY_EMAIL SET " . implode(', ', $assign) . ", CHG_ON = SYSDATE, CHG_BY = :p_chg_by
                  WHERE ID = :p_id AND SUNDRY_TYPE = 'C' AND SUNDRY_CODE = :p_cust_code",
                $binds
            );
        }
    } else { // link (SO-PO-SO)
        $id = eppCustRowId($row['id'] ?? '');
        $existing = $id === '' ? null : (multiRec(
            "SELECT * FROM BCS_SO_PO_SO WHERE ID = :p_id AND CUST_CODE = :p_cust_code",
            [':p_id' => $id, ':p_cust_code' => $code]
        )[0] ?? null);
        if ($id !== '' && !$existing) {
            apiResponse(false, "This SO-PO-SO row no longer exists. Please reload.", null, 404);
        }
        $old = fn($col) => trim((string)($existing[$col] ?? '')) ?: null;
        $fields = [
            'SITE_CODE' => ['Site', true], 'SITE_CODE_PO' => ['PO Site', true], 'SUPP_CODE_PO' => ['Supplier', true],
            'ITEM_SER_PO' => ['PO Item Series', true], 'ORD_TYPE_PO' => ['PO Order Type', true], 'DLV_TERM_PO' => ['Delivery Term', true],
            'SITE_CODE_SO' => ['SO Site', true], 'CUST_CODE_SO' => ['SO Customer', false], 'CUST_CODE_DLV_SO' => ['Delivery Customer', false],
            'ITEM_SER_SO' => ['SO Item Series', false], 'ORD_TYPE_SO' => ['SO Order Type', false], 'ORDER_CAT' => ['Order Category', false],
        ];
        $values = [];
        foreach ($fields as $col => [$label, $required]) {
            $values[$col] = eppCustValue($errors, $col, $label, $row[$col] ?? null, 'BCS_SO_PO_SO', $col, 'select', $required);
        }
        $custSites = array_map(fn($s) => ['value' => $s['SITE_CODE']], eppCustGet($code)['sites'] ?? []);
        eppCustInList($errors, 'SITE_CODE', 'Site', $values['SITE_CODE'], $custSites, $old('SITE_CODE'));
        eppCustInList($errors, 'SITE_CODE_PO', 'PO Site', $values['SITE_CODE_PO'], $options['sites'], $old('SITE_CODE_PO'));
        eppCustInList($errors, 'SITE_CODE_SO', 'SO Site', $values['SITE_CODE_SO'], $options['sites'], $old('SITE_CODE_SO'));
        eppCustInList($errors, 'DLV_TERM_PO', 'Delivery Term', $values['DLV_TERM_PO'], $options['dlvTerms'], $old('DLV_TERM_PO'));
        eppCustInList($errors, 'ORDER_CAT', 'Order Category', $values['ORDER_CAT'], $options['orderCats'], $old('ORDER_CAT'));
        foreach (['po' => ['SITE_CODE_PO', 'SUPP_CODE_PO', 'ITEM_SER_PO', 'ORD_TYPE_PO'], 'so' => ['SITE_CODE_SO', 'CUST_CODE_SO', 'ITEM_SER_SO', 'ORD_TYPE_SO']] as $kind => [$siteCol, $partyCol, $serCol, $ordCol]) {
            if ($values[$siteCol] === null || isset($errors[$siteCol])) {
                continue;
            }
            $lists = eppCustSiteOptions($kind, $values[$siteCol], (string)$values[$serCol]);
            eppCustInList($errors, $partyCol, $fields[$partyCol][0], $values[$partyCol], $lists['parties'], $old($partyCol));
            if ($kind === 'so') {
                eppCustInList($errors, 'CUST_CODE_DLV_SO', 'Delivery Customer', $values['CUST_CODE_DLV_SO'], $lists['parties'], $old('CUST_CODE_DLV_SO'));
            }
            eppCustInList($errors, $serCol, $fields[$serCol][0], $values[$serCol], $lists['itemSers'], $old($serCol));
            eppCustInList($errors, $ordCol, $fields[$ordCol][0], $values[$ordCol], $lists['ordTypes'], $old($ordCol));
        }
        eppCustStopOnErrors($errors);

        $binds = [];
        $sets = eppCustSetList($values, [], $binds);
        $binds[':p_chg_by'] = $by;
        $binds[':p_cust_code'] = $code;
        if ($id === '') {
            eppCustExec(
                "INSERT INTO BCS_SO_PO_SO (CUST_CODE, CHG_ON, CHG_BY, " . implode(', ', array_keys($sets)) . ")
                 VALUES (:p_cust_code, SYSDATE, :p_chg_by, " . implode(', ', $sets) . ")",
                $binds
            );
        } else {
            $binds[':p_id'] = $id;
            $assign = array_map(fn($c, $v) => "{$c} = {$v}", array_keys($sets), $sets);
            eppCustExec(
                "UPDATE BCS_SO_PO_SO SET " . implode(', ', $assign) . ", CHG_ON = SYSDATE, CHG_BY = :p_chg_by
                  WHERE ID = :p_id AND CUST_CODE = :p_cust_code",
                $binds
            );
        }
    }

    eppCustPending($code, $name, $empCode);
    oci_commit($sql___func___con);

    apiResponse(true, "Saved. The customer is sent for authorization.", [
        'customer'  => eppCustGet($code),
        'customers' => $section === 'basic' ? eppCustList() : null,
    ]);
} catch (Throwable $e) {
    if (isset($sql___func___con)) {
        oci_rollback($sql___func___con);
    }
    error_log("saveCustomer: " . $e->getMessage());
    apiResponse(false, "Unable to save. Please try again.", null, 500);
}
