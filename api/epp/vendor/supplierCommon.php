<?php
/*
 * EPP > System > Vendor Master > Supplier (old supplier.php, "Supplier Maintenance").
 *
 * BCS_SUPPLIER (key SUPP_CODE) with its sites (BCS_SITE_SUPPLIER, one row per site) and the
 * items it supplies per site (BCS_SUPP_SITE_ITEM, with an Approved flag).
 *
 * Maker-checker: a change on any tab sets the supplier New ('N'); Send For Authorization sends the
 * whole supplier once ('T', the "supplier" task); authorizing sets it Active (vendorCommon.php).
 *
 * Access: users with the Supplier screen (supplier.php) may view and change; users whose
 * profiles hold the supplier task may view (to authorize).
 */

require_once __DIR__ . "/vendorCommon.php";

const EPP_SUPP_TASK = 'supplier';
const EPP_SUPP_TABLES = ['BCS_SUPPLIER', 'BCS_SITE_SUPPLIER', 'BCS_SUPP_SITE_ITEM'];
const EPP_SUPP_MSME_TYPES = ['M' => 'Micro', 'S' => 'Small', 'D' => 'Medium', 'N' => 'Not Applicable'];

/** Basic Info fields of BCS_SUPPLIER: name => [label, type, required]. */
const EPP_SUPP_BASIC = [
    'SUPP_NAME' => ['Supplier Name', 'text', true],
    'CHQ_NAME' => ['Cheque Name', 'text', false],
    'TRADE_NAME' => ['Legal Name', 'text', false],
    'SUPP_TYPE' => ['Supplier Type', 'select', true],
    'ADDR1' => ['Address 1', 'text', false],
    'ADDR2' => ['Address 2', 'text', false],
    'ADDR3' => ['Address 3', 'text', false],
    'CITY' => ['City', 'text', false],
    'STATE_CODE' => ['State', 'select', false],
    'PIN' => ['Pin Code', 'text', false],
    'TELE1' => ['Telephone 1', 'text', false],
    'TELE2' => ['Telephone 2', 'text', false],
    'TELE3' => ['Telephone 3', 'text', false],
    'CORS_ADDR1' => ['Address 1', 'text', false],
    'CORS_ADDR2' => ['Address 2', 'text', false],
    'CORS_ADDR3' => ['Address 3', 'text', false],
    'CORS_CITY' => ['City', 'text', false],
    'CORS_STATE_CODE' => ['State', 'select', false],
    'CORS_PIN' => ['Pin Code', 'text', false],
    'CORS_TELE1' => ['Telephone 1', 'text', false],
    'CORS_TELE2' => ['Telephone 2', 'text', false],
    'CORS_TELE3' => ['Telephone 3', 'text', false],
    'BANK_NAME' => ['Bank Name', 'text', false],
    'AC_BRANCH_NAME' => ['Branch Name', 'text', false],
    'AC_NO' => ['A/c No', 'text', false],
    'AC_IFSC_NO' => ['IFSC Code', 'text', false],
    'ACCT_CODE_AP' => ['A/c Payable', 'select', true],
    'CCTR_CODE_AP' => ['Cost Center Payable', 'select', true],
    'ACCT_CODE_AP_ADV' => ['A/c Advance', 'select', false],
    'CCTR_CODE_AP_ADV' => ['Cost Center Advance', 'select', false],
    'PAN_NO' => ['PAN No', 'text', false],
    'GST_NO' => ['GST No', 'text', false],
    'MSME_REGNO' => ['MSME Reg No', 'text', false],
    'MSME_TYPE' => ['MSME Type', 'select', true],
    'PT_REGNO' => ['P.T. Reg No', 'text', false],
    'ESIC_REGNO' => ['ESIC Reg No', 'text', false],
    'TAN_NO' => ['Tan No.', 'text', false],
    'CIN_NO' => ['CIN No', 'text', false],
    'PRICE_LIST' => ['Price List', 'select', false],
    'PRICE_LIST_CLG' => ['Price List Clearing', 'select', false],
    'BLACK_LIST' => ['Black List', 'select', false],
    'BLACK_LIST_DATE' => ['Black List Date', 'date', false],
    'CONT_PERS' => ['Contact Person', 'text', false],
    'EMAIL_ADDR' => ['Email Id', 'email', false],
    'ITAX_RET' => ['Tax Return', 'select', true],
];

/** 'edit' (has the Supplier screen) or 'view' (may authorize supplier tasks); 403 otherwise. */
function eppSuppAccess(string $empCode, bool $needEdit = false): string
{
    return eppVndAccess($empCode, 'supplier.php', EPP_SUPP_TASK, 'suppliers', $needEdit);
}

/** Column sizes of the supplier tables. */
function eppSuppSizes(): array
{
    return eppVndSizes(EPP_SUPP_TABLES);
}

/** The select lists of the page. */
function eppSuppOptions(): array
{
    return [
        'suppTypes'   => eppVndOpts(multiRec("SELECT STYP_CODE AS V, STYP_DESC AS D FROM BCS_SUPP_TYPES ORDER BY STYP_CODE")),
        'states'      => eppVndOpts(multiRec("SELECT STATE_CODE AS V, DESCR AS D FROM BCS_STATE WHERE STATUS = 'A' ORDER BY STATE_CODE")),
        'accounts'    => eppVndOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY ACCT_CODE")),
        'priceLists'  => eppVndOpts(multiRec(
            "SELECT DISTINCT A.PRICE_LIST AS V, B.PLST_DESC AS D FROM BCS_PRICE_LIST A JOIN BCS_PLIST_NAMES B ON B.PLST_CODE = A.PRICE_LIST
              WHERE A.STATUS = 'A' AND A.CONFIRM = 'Y' ORDER BY 1"
        )),
        'taxClasses'  => eppVndOpts(multiRec("SELECT TAX_CLASS AS V, DESCR AS D FROM BCS_TAXCLASS WHERE STATUS = 'A' ORDER BY TAX_CLASS")),
        'creditTerms' => eppVndOpts(multiRec("SELECT CR_TERM AS V, DESCR AS D FROM BCS_CREDIT_TERMS WHERE STATUS = 'A' ORDER BY CR_TERM")),
        'sites'       => eppVndOpts(multiRec("SELECT SITE_CODE AS V, DESCR AS D FROM BCS_SITE WHERE STATUS = 'A' ORDER BY SITE_CODE")),
        'itemSers'    => eppVndOpts(multiRec("SELECT ITEM_SER AS V, DESCR AS D FROM BCS_ITEMSER WHERE STATUS = 'A' ORDER BY ITEM_SER")),
        'msmeTypes'   => eppVndFixed(EPP_SUPP_MSME_TYPES),
        'yesNo'       => eppVndFixed(['Y' => 'Yes', 'N' => 'No']),
    ];
}

/** Suppliers for the picker: [{code, label, status}]. */
function eppSuppList(): array
{
    return array_map(fn($r) => [
        'code'   => trim((string)$r['SUPP_CODE']),
        'label'  => trim((string)$r['SUPP_CODE']) . ' - ' . trim((string)$r['SUPP_NAME']),
        'status' => trim((string)$r['STATUS']),
    ], multiRec("SELECT SUPP_CODE, SUPP_NAME, STATUS FROM BCS_SUPPLIER ORDER BY SUPP_NAME, SUPP_CODE") ?: []);
}

/** One supplier with its basic info and sites; null when not found. */
function eppSuppGet(string $code): ?array
{
    $cols = array_map(
        fn($c) => EPP_SUPP_BASIC[$c][1] === 'date' ? "TO_CHAR({$c}, 'YYYY-MM-DD') AS {$c}" : $c,
        array_keys(EPP_SUPP_BASIC)
    );
    $rows = multiRec(
        "SELECT SUPP_CODE, STATUS, CURR_CODE, TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON_TXT, CHG_BY, " . implode(', ', $cols) . "
           FROM BCS_SUPPLIER WHERE SUPP_CODE = :p_code",
        [':p_code' => $code]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];
    $basic = [];
    foreach (array_keys(EPP_SUPP_BASIC) as $c) {
        $basic[$c] = trim((string)($r[$c] ?? ''));
    }

    $sites = array_map(fn($s) => [
        'id' => trim((string)$s['SITE_CODE']), 'SITE_CODE' => trim((string)$s['SITE_CODE']),
        'siteName' => trim((string)($s['SITE_NAME'] ?? '')), 'TAX_CLASS' => trim((string)$s['TAX_CLASS']),
        'QC_REQD' => trim((string)$s['QC_REQD']), 'SITE_CODE_PAY' => trim((string)$s['SITE_CODE_PAY']),
        'CR_TERM' => trim((string)$s['CR_TERM']),
    ], multiRec(
        "SELECT S.SITE_CODE, T.DESCR AS SITE_NAME, S.TAX_CLASS, S.QC_REQD, S.SITE_CODE_PAY, S.CR_TERM
           FROM BCS_SITE_SUPPLIER S LEFT JOIN BCS_SITE T ON T.SITE_CODE = S.SITE_CODE
          WHERE S.SUPP_CODE = :p_code ORDER BY S.SITE_CODE",
        [':p_code' => $code]
    ) ?: []);

    $supplierCode = trim((string)$r['SUPP_CODE']);
    return [
        'code'      => $supplierCode,
        'status'    => trim((string)$r['STATUS']),
        'currency'  => trim((string)$r['CURR_CODE']),
        'changedOn' => (string)($r['CHG_ON_TXT'] ?? ''),
        'changedBy' => trim((string)($r['CHG_BY'] ?? '')),
        'openTask'  => eppVndOpenTask(EPP_SUPP_TASK, $supplierCode),
        'basic'     => $basic,
        'cctrAp'    => eppVndCctrs($basic['ACCT_CODE_AP']),
        'cctrAdv'   => eppVndCctrs($basic['ACCT_CODE_AP_ADV']),
        'sites'     => $sites,
    ];
}

/** The supplier exists (404 otherwise); returns its name. */
function eppSuppRequire(string $code): string
{
    $row = multiRec("SELECT SUPP_NAME FROM BCS_SUPPLIER WHERE SUPP_CODE = :p_code", [':p_code' => $code]);
    if (empty($row)) {
        apiResponse(false, "This supplier no longer exists. Please reload.", null, 404);
    }
    return trim((string)$row[0]['SUPP_NAME']);
}

/** The supplier has this site (Site Supplier tab). */
function eppSuppHasSite(string $code, string $site): bool
{
    return !empty(multiRec(
        "SELECT 1 AS X FROM BCS_SITE_SUPPLIER WHERE SUPP_CODE = :p_code AND SITE_CODE = :p_site",
        [':p_code' => $code, ':p_site' => $site]
    ));
}

/**
 * Supplier items of a site (optionally one item series), as the old list: [{ITEM_SER, ITEM_CODE,
 * DESCR, APPROVED}]. With $all (Add Item popup): every item of the site + series
 * (BCS_SITE_ITEMS), with whether it is mapped to the supplier and approved.
 */
function eppSuppItems(string $code, string $site, string $itemSer, bool $all): array
{
    if ($all) {
        return array_map(fn($r) => [
            'ITEM_CODE' => trim((string)$r['ITEM_CODE']), 'DESCR' => trim((string)$r['DESCR']),
            'mapped' => $r['MAPPED'] !== null, 'APPROVED' => trim((string)$r['MAPPED']) === 'Y' ? 'Y' : 'N',
        ], multiRec(
            "SELECT I.ITEM_CODE, I.DESCR,
                    CASE WHEN M.ITEM_CODE IS NULL THEN NULL ELSE NVL(M.APPROVED, 'N') END AS MAPPED
               FROM BCS_SITE_ITEMS S
               JOIN BCS_ITEM I ON I.ITEM_CODE = S.ITEM_CODE
               LEFT JOIN BCS_SUPP_SITE_ITEM M ON M.SUPP_CODE = :p_code AND M.SITE_CODE = S.SITE_CODE AND M.ITEM_CODE = S.ITEM_CODE
              WHERE S.SITE_CODE = :p_site AND S.ITEM_SER = :p_ser
              ORDER BY I.DESCR",
            [':p_code' => $code, ':p_site' => $site, ':p_ser' => $itemSer]
        ) ?: []);
    }
    $binds = [':p_code' => $code, ':p_site' => $site];
    $serFilter = '';
    if ($itemSer !== '') {
        $serFilter = ' AND M.ITEM_SER = :p_ser';
        $binds[':p_ser'] = $itemSer;
    }
    return array_map(fn($r) => [
        'id' => trim((string)$r['ITEM_SER']) . '|' . trim((string)$r['ITEM_CODE']),
        'ITEM_SER' => trim((string)$r['ITEM_SER']), 'ITEM_CODE' => trim((string)$r['ITEM_CODE']),
        'DESCR' => trim((string)$r['DESCR']), 'APPROVED' => trim((string)$r['APPROVED']) === 'Y' ? 'Y' : 'N',
    ], multiRec(
        "SELECT M.ITEM_SER, M.ITEM_CODE, I.DESCR, M.APPROVED
           FROM BCS_SUPP_SITE_ITEM M JOIN BCS_ITEM I ON I.ITEM_CODE = M.ITEM_CODE
          WHERE M.SUPP_CODE = :p_code AND M.SITE_CODE = :p_site{$serFilter}
          ORDER BY M.ITEM_SER, I.DESCR",
        $binds
    ) ?: []);
}
