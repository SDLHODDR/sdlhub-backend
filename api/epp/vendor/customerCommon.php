<?php
/*
 * EPP > System > Vendor Master > Customer (old customer.php, "Customer Maintenance").
 *
 * BCS_CUSTOMER (key CUST_CODE) with its addresses (BCS_CUSTOMER_ADDR), sites
 * (BCS_SITE_CUSTOMER, one per site), division emails (BCS_SUNDRY_EMAIL, type C), SO-PO-SO
 * links (BCS_SO_PO_SO) and HO manager (BCS_CUST_EMP). IDs of the child tables come from
 * their triggers.
 *
 * Maker-checker, as before: every change sets the customer pending ('T') and raises (or
 * refreshes) the "customer" task (common/eppTaskFlow.php); authorizing sets it Active again.
 *
 * Access: users with the Customer screen (customer.php) may view and change; users whose
 * profiles hold the customer task may view (to authorize). Text is saved in capitals
 * (emails as typed); sizes come from the data dictionary.
 */

require_once __DIR__ . "/vendorCommon.php";

const EPP_CUST_TASK = 'customer';
const EPP_CUST_TABLES = ['BCS_CUSTOMER', 'BCS_CUSTOMER_ADDR', 'BCS_SITE_CUSTOMER', 'BCS_SUNDRY_EMAIL', 'BCS_SO_PO_SO'];
const EPP_CUST_TAX_TYPES = ['N' => 'No', 'F' => 'TCS', 'K' => 'TDS'];
const EPP_CUST_ORDER_CATS = ['SO' => 'Sale Order', 'MO' => 'Sample Order', 'ZO' => 'Zero Order', 'EO' => 'Online Order'];

/** 'edit' (has the Customer screen) or 'view' (may authorize customer tasks); 403 otherwise. */
function eppCustAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, 'customer.php', EPP_CUST_TASK, 'customers', $needEdit);
}

/** Column sizes of the customer tables: {TABLE: {COLUMN: length or [precision, scale]}}. */
function eppCustSizes(): array
{
    return eppVndSizes(EPP_CUST_TABLES);
}

function eppCustOpts(array $rows, bool $plain = false): array
{
    return eppVndOpts($rows, $plain);
}

function eppCustFixed(array $map): array
{
    return eppVndFixed($map);
}

/** The select lists of the page (the SO-PO-SO ones that depend on a site come from getCustomerOptions.php). */
function eppCustOptions(): array
{
    return [
        'custTypes'   => eppCustOpts(multiRec("SELECT CUST_CODE AS V, CUST_DESC AS D FROM BCS_CUST_TYPE ORDER BY CUST_DESC")),
        'accounts'    => eppCustOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
        'busTypes'    => eppCustOpts(multiRec("SELECT TO_CHAR(BTYP_ID) AS V, BTYP_DESC AS D FROM BCS_BUSINESS_TYPES ORDER BY BTYP_DESC"), true),
        'supplyTypes' => eppCustOpts(multiRec("SELECT SUPPLY_CODE AS V, SUPPLY_DESC AS D FROM BCS_SUPPLY_TYPE ORDER BY SUPPLY_DESC"), true),
        'creditTerms' => eppCustOpts(multiRec("SELECT CR_TERM AS V, DESCR AS D FROM BCS_CREDIT_TERMS WHERE STATUS = 'A' ORDER BY CR_TERM")),
        'employees'   => eppCustOpts(multiRec(
            "SELECT EMP_CODE AS V, TRIM(EMP_FNAME || ' ' || EMP_MNAME || ' ' || EMP_LNAME) AS D FROM BCS_EMPLOYEE WHERE STATUS = 'A' ORDER BY EMP_CODE"
        )),
        'states'      => eppCustOpts(multiRec("SELECT STATE_CODE AS V, DESCR AS D FROM BCS_STATE WHERE STATUS = 'A' ORDER BY STATE_CODE")),
        'countries'   => eppCustOpts(multiRec("SELECT COUNT_CODE AS V, DESCR AS D FROM BCS_COUNTRY WHERE STATUS = 'A' ORDER BY COUNT_CODE")),
        'divisions'   => eppCustOpts(multiRec("SELECT DISTINCT DIVSN AS V, NULL AS D FROM BCS_ITEM_DIVISIONS WHERE DIVSN IS NOT NULL ORDER BY 1")),
        'taxClasses'  => eppCustOpts(multiRec("SELECT TAX_CLASS AS V, DESCR AS D FROM BCS_TAXCLASS WHERE STATUS = 'A' ORDER BY TAX_CLASS")),
        'priceLists'  => eppCustOpts(multiRec("SELECT DISTINCT PRICE_LIST AS V, NULL AS D FROM BCS_PRICE_LIST WHERE STATUS = 'A' AND CONFIRM = 'Y' ORDER BY 1")),
        'sites'       => eppCustOpts(multiRec("SELECT SITE_CODE AS V, DESCR AS D FROM BCS_SITE WHERE STATUS = 'A' ORDER BY SITE_CODE")),
        'gstStates'   => eppCustOpts(multiRec("SELECT GSTAT_CODE AS V, GSTAT_DESC AS D FROM BCS_GST_STATES ORDER BY GSTAT_CODE")),
        'dlvTerms'    => eppCustOpts(multiRec("SELECT DLV_TERM AS V, DESCR AS D FROM BCS_DELIVERY_TERMS WHERE STATUS = 'A' ORDER BY DLV_TERM")),
        'taxTypes'    => eppCustFixed(EPP_CUST_TAX_TYPES),
        'orderCats'   => eppCustFixed(EPP_CUST_ORDER_CATS),
        'yesNo'       => eppCustFixed(['Y' => 'Yes', 'N' => 'No']),
    ];
}

function eppCustCctrs(string $acct): array
{
    return eppVndCctrs($acct);
}

/** SO-PO-SO lists that depend on a site (and item series): $kind po | so. */
function eppCustSiteOptions(string $kind, string $site, string $itemSer = ''): array
{
    if ($site === '') {
        return ['parties' => [], 'itemSers' => [], 'ordTypes' => []];
    }
    $isPo = $kind === 'po';
    $parties = $isPo
        ? multiRec(
            "SELECT S.SUPP_CODE AS V, P.SUPP_NAME AS D FROM BCS_SITE_SUPPLIER S JOIN BCS_SUPPLIER P ON P.SUPP_CODE = S.SUPP_CODE
              WHERE S.SITE_CODE = :p_site ORDER BY P.SUPP_NAME",
            [':p_site' => $site]
        )
        : multiRec(
            "SELECT S.CUST_CODE AS V, C.CUST_NAME AS D FROM BCS_SITE_CUSTOMER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
              WHERE S.SITE_CODE = :p_site ORDER BY C.CUST_NAME",
            [':p_site' => $site]
        );
    $itemSers = multiRec(
        "SELECT A.ITEM_SER AS V, A.DESCR AS D FROM BCS_ITEMSER A JOIN BCS_SITE_ITEMSER B ON B.ITEM_SER = A.ITEM_SER
          WHERE A.STATUS = 'A' AND B.SITE_CODE = :p_site AND " . ($isPo ? "B.PURCHASABLE = 'Y'" : "B.SELLABLE = 'Y'") . "
          ORDER BY A.ITEM_SER",
        [':p_site' => $site]
    );
    $ordTypes = $itemSer === '' ? [] : multiRec(
        "SELECT DISTINCT A.ORD_TYPE AS V, P.PORD_DESC AS D FROM BCS_ACCT_INST A JOIN BCS_PORD_TYPES P ON P.PORD_CODE = A.ORD_TYPE
          WHERE A.SITE_CODE = :p_site AND A.ITEM_SER = :p_ser AND A.TRAN_REF = :p_ref ORDER BY 1",
        [':p_site' => $site, ':p_ser' => $itemSer, ':p_ref' => $isPo ? 'P-RCP' : 'S-DSP']
    );
    return ['parties' => eppCustOpts($parties), 'itemSers' => eppCustOpts($itemSers), 'ordTypes' => eppCustOpts($ordTypes)];
}

/** Customers for the picker, by name: [{code, label, status}]. */
function eppCustList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['CUST_CODE']),
        'label'  => trim((string)$r['CUST_CODE']) . ' - ' . trim((string)$r['CUST_NAME']),
        'status' => trim((string)$r['STATUS']),
    ], multiRec("SELECT CUST_CODE, CUST_NAME, STATUS FROM BCS_CUSTOMER ORDER BY CUST_NAME, CUST_CODE") ?: []);
}

/** Basic Info fields of BCS_CUSTOMER: name => type (text | email | date | select | number). */
const EPP_CUST_BASIC = [
    'CUST_NAME' => 'text', 'CHQ_NAME' => 'text', 'CUST_TYPE' => 'select', 'LEGAL_NAME' => 'text',
    'BANK_NAME' => 'text', 'AC_BRANCH_NAME' => 'text', 'AC_NO' => 'text', 'AC_IFSC_NO' => 'text',
    'ACCT_CODE_AR' => 'select', 'CCTR_CODE_AR' => 'select', 'BUS_TYPE' => 'select', 'BUS_SINCE' => 'date',
    'SUPPLY_TYPE' => 'select', 'CONT_PERS' => 'text', 'CONT_PERS_TELE1' => 'text', 'EMAIL_ADDR' => 'email',
    'PAN_NO' => 'text', 'CR_TERM' => 'select', 'BLACK_LISTED' => 'select', 'BLACK_LISTED_DATE' => 'date',
    'TAX_TYPE' => 'select', 'PARTY_CODE_SFM' => 'text', 'ACCT_CODE_ADV' => 'select', 'CCTR_CODE_ADV' => 'select',
];
const EPP_CUST_BASIC_REQUIRED = ['CUST_NAME', 'CUST_TYPE', 'LEGAL_NAME', 'ACCT_CODE_AR', 'PARTY_CODE_SFM'];

/** One customer with everything the tabs show; null when not found. */
function eppCustGet(string $code): ?array
{
    $dateCols = ['BUS_SINCE', 'BLACK_LISTED_DATE'];
    $cols = array_map(
        fn($c) => in_array($c, $dateCols, true) ? "TO_CHAR({$c}, 'YYYY-MM-DD') AS {$c}" : ($c === 'BUS_TYPE' ? "TO_CHAR(BUS_TYPE) AS BUS_TYPE" : $c),
        array_keys(EPP_CUST_BASIC)
    );
    $rows = multiRec(
        "SELECT CUST_CODE, STATUS, CURR_CODE, TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, CHG_BY, " . implode(', ', $cols) . "
           FROM BCS_CUSTOMER WHERE CUST_CODE = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $basic = [];
    foreach (array_keys(EPP_CUST_BASIC) as $c) {
        $basic[$c] = trim((string)($r[$c] ?? ''));
    }
    $emp = multiRec("SELECT MAX(EMP_CODE) AS EMP_CODE FROM BCS_CUST_EMP WHERE CUST_CODE = :p_code", [':p_code' => $code]);
    $basic['EMP_CODE'] = trim((string)($emp[0]['EMP_CODE'] ?? ''));

    $addresses = array_map(fn($a) => [
        'id' => (string)$a['ID'], 'ADDR1' => trim((string)$a['ADDR1']), 'ADDR2' => trim((string)$a['ADDR2']),
        'ADDR3' => trim((string)$a['ADDR3']), 'CITY' => trim((string)$a['CITY']), 'STATE_CODE' => trim((string)$a['STATE_CODE']),
        'stateName' => trim((string)($a['STATE_NAME'] ?? '')), 'COUNT_CODE' => trim((string)$a['COUNT_CODE']),
        'PIN' => trim((string)$a['PIN']), 'TELE1' => trim((string)$a['TELE1']), 'TELE2' => trim((string)$a['TELE2']),
        'TELE3' => trim((string)$a['TELE3']), 'EMAIL_ADDR' => trim((string)$a['EMAIL_ADDR']),
        'GST_NO' => trim((string)$a['GST_NO']), 'BILL_ADDR_FLAG' => trim((string)$a['BILL_ADDR_FLAG']) === 'Y' ? 'Y' : 'N',
    ], multiRec(
        "SELECT A.ID, A.ADDR1, A.ADDR2, A.ADDR3, A.CITY, A.STATE_CODE, S.DESCR AS STATE_NAME, A.COUNT_CODE, A.PIN,
                A.TELE1, A.TELE2, A.TELE3, A.EMAIL_ADDR, A.GST_NO, A.BILL_ADDR_FLAG
           FROM BCS_CUSTOMER_ADDR A LEFT JOIN BCS_STATE S ON S.STATE_CODE = A.STATE_CODE
          WHERE A.CUST_CODE = :p_code ORDER BY NVL(A.BILL_ADDR_FLAG, 'N') DESC, A.ID",
        [':p_code' => $code]
    ) ?: []);

    $sites = array_map(fn($s) => [
        'id' => (string)$s['ID'], 'SITE_CODE' => trim((string)$s['SITE_CODE']), 'TAX_CLASS' => trim((string)$s['TAX_CLASS']),
        'PRICE_LIST' => trim((string)$s['PRICE_LIST']), 'PRICE_LIST_CLG' => trim((string)$s['PRICE_LIST_CLG']),
        'SITE_CODE_RCP' => trim((string)$s['SITE_CODE_RCP']), 'GST_STATE_CODE' => trim((string)$s['GST_STATE_CODE']),
        'REPT_GRP' => trim((string)$s['REPT_GRP']), 'EWAYBILL_DISTANCE' => trim((string)$s['EWAYBILL_DISTANCE']),
        'PDC_APPL' => trim((string)$s['PDC_APPL']) === 'Y' ? 'Y' : 'N', 'status' => trim((string)$s['STATUS']),
    ], multiRec(
        "SELECT ID, SITE_CODE, TAX_CLASS, PRICE_LIST, PRICE_LIST_CLG, SITE_CODE_RCP, GST_STATE_CODE, REPT_GRP,
                TO_CHAR(EWAYBILL_DISTANCE, 'FM999999999990.999') AS EWAYBILL_DISTANCE, PDC_APPL, STATUS
           FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_code ORDER BY SITE_CODE",
        [':p_code' => $code]
    ) ?: []);
    foreach ($sites as &$s) {
        $s['EWAYBILL_DISTANCE'] = rtrim(rtrim($s['EWAYBILL_DISTANCE'], '0'), '.');
    }
    unset($s);

    $emails = array_map(fn($e) => [
        'id' => (string)$e['ID'], 'DIVSN' => trim((string)$e['DIVSN']), 'DIVSN_STATE_CODE' => trim((string)$e['DIVSN_STATE_CODE']),
        'EMAIL_ID' => trim((string)$e['EMAIL_ID']), 'KYC_FLAG' => trim((string)$e['KYC_FLAG']) === 'Y' ? 'Y' : 'N',
    ], multiRec(
        "SELECT ID, DIVSN, DIVSN_STATE_CODE, EMAIL_ID, KYC_FLAG FROM BCS_SUNDRY_EMAIL
          WHERE SUNDRY_TYPE = 'C' AND SUNDRY_CODE = :p_code ORDER BY DIVSN, ID",
        [':p_code' => $code]
    ) ?: []);

    $links = array_map(fn($l) => [
        'id' => (string)$l['ID'], 'SITE_CODE' => trim((string)$l['SITE_CODE']),
        'SITE_CODE_PO' => trim((string)$l['SITE_CODE_PO']), 'SUPP_CODE_PO' => trim((string)$l['SUPP_CODE_PO']),
        'suppName' => trim((string)($l['SUPP_NAME'] ?? '')), 'ORD_TYPE_PO' => trim((string)$l['ORD_TYPE_PO']),
        'ITEM_SER_PO' => trim((string)$l['ITEM_SER_PO']), 'DLV_TERM_PO' => trim((string)$l['DLV_TERM_PO']),
        'SITE_CODE_SO' => trim((string)$l['SITE_CODE_SO']), 'CUST_CODE_SO' => trim((string)$l['CUST_CODE_SO']),
        'custName' => trim((string)($l['CUST_NAME_SO'] ?? '')), 'CUST_CODE_DLV_SO' => trim((string)$l['CUST_CODE_DLV_SO']),
        'custDlvName' => trim((string)($l['CUST_NAME_DLV'] ?? '')), 'ORD_TYPE_SO' => trim((string)$l['ORD_TYPE_SO']),
        'ITEM_SER_SO' => trim((string)$l['ITEM_SER_SO']), 'ORDER_CAT' => trim((string)$l['ORDER_CAT']),
    ], multiRec(
        "SELECT L.ID, L.SITE_CODE, L.SITE_CODE_PO, L.SUPP_CODE_PO, P.SUPP_NAME, L.ORD_TYPE_PO, L.ITEM_SER_PO, L.DLV_TERM_PO,
                L.SITE_CODE_SO, L.CUST_CODE_SO, C1.CUST_NAME AS CUST_NAME_SO, L.CUST_CODE_DLV_SO, C2.CUST_NAME AS CUST_NAME_DLV,
                L.ORD_TYPE_SO, L.ITEM_SER_SO, L.ORDER_CAT
           FROM BCS_SO_PO_SO L
           LEFT JOIN BCS_SUPPLIER P ON P.SUPP_CODE = L.SUPP_CODE_PO
           LEFT JOIN BCS_CUSTOMER C1 ON C1.CUST_CODE = L.CUST_CODE_SO
           LEFT JOIN BCS_CUSTOMER C2 ON C2.CUST_CODE = L.CUST_CODE_DLV_SO
          WHERE L.CUST_CODE = :p_code ORDER BY L.SITE_CODE, L.ID",
        [':p_code' => $code]
    ) ?: []);

    return [
        'code'      => trim((string)$r['CUST_CODE']),
        'status'    => trim((string)$r['STATUS']),
        'currency'  => trim((string)$r['CURR_CODE']),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'openTask'  => eppCustOpenTask(trim((string)$r['CUST_CODE'])),
        'basic'     => $basic,
        'cctrAr'    => eppCustCctrs($basic['ACCT_CODE_AR']),
        'cctrAdv'   => eppCustCctrs($basic['ACCT_CODE_ADV']),
        'addresses' => $addresses,
        'sites'     => $sites,
        'emails'    => $emails,
        'links'     => $links,
    ];
}

function eppCustExec(string $sql, array &$binds, array $out = []): int
{
    return eppTaskExec($sql, $binds, $out);
}

/** The customer exists (404 otherwise); returns its name. */
function eppCustRequire(string $code): string
{
    $row = multiRec("SELECT CUST_NAME FROM BCS_CUSTOMER WHERE CUST_CODE = :p_code", [':p_code' => $code]);
    if (empty($row)) {
        apiResponse(false, "This customer no longer exists. Please reload.", null, 404);
    }
    return trim((string)$row[0]['CUST_NAME']);
}

/** A change was made: the customer goes pending and its task is raised (as before). */
function eppCustPending(string $code, string $name, string $empCode): void
{
    eppVndPending('BCS_CUSTOMER', 'CUST_CODE', EPP_CUST_TASK, $code, $name, $empCode);
}

/** eppVndValue() with the size of $table.$col. */
function eppCustValue(array &$errors, string $field, string $label, $raw, string $table, string $col, string $type = 'text', bool $required = false): ?string
{
    return eppVndValue($errors, $field, $label, $raw, eppCustSizes()[$table][$col] ?? null, $type, $required);
}

function eppCustInList(array &$errors, string $field, string $label, ?string $value, array $options, ?string $current = null): void
{
    eppVndInList($errors, $field, $label, $value, $options, $current);
}

/** ID of the customer's open (awaiting authorization) task, or ''. */
function eppCustOpenTask(string $code): string
{
    return eppVndOpenTask(EPP_CUST_TASK, $code);
}

/**
 * Changes are allowed: the user has the screen and the customer (when given) exists.
 * A pending customer can still be changed (the old page locked it until authorized, which
 * blocked adding addresses / sites to a new customer); each change refreshes its open task.
 * Returns the customer's name ('' for a new one).
 */
function eppCustCanChange(string $empCode, string $code): string
{
    eppCustAccess($empCode, true);
    return $code === '' ? '' : eppCustRequire($code);
}

function eppCustLoginSite(): array
{
    return eppVndLoginSite('customer');
}

/** A new customer code from utility_proc.get_cust_code (as before). */
function eppCustNewCode(array $login, string $name): string
{
    return eppVndNewCode('GET_CUST_CODE', $login, $name);
}

function eppCustRowId($raw): string
{
    return eppVndRowId($raw);
}
