<?php
/*
 * EPP > Sales > Transaction > Sales Order (menu 483 sales_order_po.php; old sales_order_po.php / sales_order_sv.php /
 * so_item_details.php / so_address.php). Task "soposo" (PROG_URL sales_order_po.php).
 *
 *   BCS_SALES_ORDER  SALE_ORDER (utility_proc.get_tranId(site, year, ORDER_CAT; SP numbers as SO)), ORDER_CAT (SO sale,
 *                    MO sample, ZO zero, EO online, SP special, BO branch, TO F10 TR), ORDER_DATE, ITEM_SER, ORDER_TYPE
 *                    (BCS_ACCT_INST S-DSP), CUST_CODE = CUST_CODE_BIL (KYC done), CUST_CODE_DLV, CR_TERM, ALLOC_FLAG
 *                    (proforma Y/N), PRICE_LIST / PRICE_LIST_CLG (the site customer's), CURR_CODE / EXCH_RATE (the
 *                    company's), CUST_PORD / PORD_DATE (reference), DIVSN, REMARKS, DISC_FLAG (muhurat discount), BILL_* /
 *                    DLV_* addresses, STATUS N new / T sent / O authorized (open) / C closed / X cancelled, CONFIRMED,
 *                    QUOT_NO (the order it was copied from), PURC_ORDER (the PO it was made from), ORDER_MODE.
 *   BCS_SO_DETAILS   a line: ITEM_CODE, QUANTITY (chargeable + free), UNIT, TAX_CLASS / TAX_CHAP / TAX_ENV, SCHEME_CODE,
 *                    STATUS 'O'.
 *   BCS_SO_ITEMS     the line split: NATURE C (chargeable) and F (free, by the scheme), ITEM_REF = the line's ID.
 *
 * Flow, as the old page: save the order, add lines (one at a time, Update Item for all, or Upload Item from a CSV),
 * Send For Authorization (task "soposo"). Authorizing sets it Open and confirmed, adds it to the month's S4 order total
 * and, when the customer is mapped in BCS_SO_PO_SO, makes the purchase order at the mapped site (and, when the map has
 * a customer, that site's sale order). Rejecting sets it back to New. An Open order with no despatch can be re-opened
 * (with a reason); an order whose proforma despatch was cancelled can be copied to a new order.
 *
 * Not carried over from the old page:
 * - a scheme of n + n (same chargeable and free quantity) was counted as n, so it was offered for any quantity and gave
 *   fractional free quantities: a scheme now needs the quantity to be a multiple of chargeable + free;
 * - a line now needs a tax environment; quantities are whole numbers;
 * - the bill-to telephones overwrote each other, and the bill-to address wasn't saved on update;
 * - re-opening closed every authorized task with the order's number (any task type): now only its "soposo" task;
 * - Update Item read the wrong form for a changed scheme; it now works out chargeable / free on the server;
 * - the S4 row was looked up without the financial entity, and the second order's S4 total was taken off after it
 *   was deleted (so never): both fixed;
 * - Upload Item now only takes items of the order's series and division (as single lines), and reports bad rows;
 * - the order total showed rounded to rupees (not matching its lines): now 2 decimals.
 */

require_once __DIR__ . "/../purchase/poCommon.php"; // eppItemAccess, eppTaskFlow, eppPurPlsql, eppPoTax, eppPo* helpers
require_once __DIR__ . "/../vendor/vendorCommon.php"; // eppVndSizes

const EPP_SO_PROC = 'sales_order_po.php';
const EPP_SO_SCREEN = 'Sales Order';
const EPP_SO_TASK = 'soposo';
const EPP_SO_CATS = [
    'SO' => 'Sale Order',
    'MO' => 'Sample Order',
    'ZO' => 'Zero Order',
    'EO' => 'Online Order',
    'SP' => 'Special Order',
    'BO' => 'Branch Order',
    'TO' => 'F10 TR Order',
];
const EPP_SO_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'O' => 'Authorized',
    'C' => 'Closed',
    'X' => 'Cancelled',
];

function eppSoAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SO_PROC, EPP_SO_SCREEN, EPP_SO_TASK, $needEdit);
}

function eppSoT($v): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)($v ?? '')));
}

function eppSoBy(string $empCode): string
{
    return mb_substr(mb_strtoupper($empCode), 0, 10);
}

/** Text column sizes of the order tables: {TABLE: {COLUMN: length}}. */
function eppSoSizes(): array
{
    return eppVndTextSizes(['BCS_SALES_ORDER', 'BCS_SO_DETAILS']);
}

function eppSoSize(string $column, int $fallback): int
{
    $n = eppSoSizes()['BCS_SALES_ORDER'][$column] ?? 0;
    return $n > 0 ? $n : $fallback;
}

/** A new order's date: today, kept within the chosen year. */
function eppSoDefaultDate(): string
{
    [, $fr, $to] = eppPoYear();
    $today = date('Y-m-d');
    if ($to !== '' && $today > $to) {
        return $to;
    }
    if ($fr !== '' && $today < $fr) {
        return $fr;
    }
    return $today;
}

/** The special order tax environments (BCS_SYS_PARAMS SP_ORD_ENV). */
function eppSoSpEnvs(): array
{
    static $envs = null;
    if ($envs === null) {
        $v = multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'SP_ORD_ENV'")[0]['VALUE'] ?? '';
        $envs = array_values(array_filter(array_map('trim', explode(',', (string)$v)), fn($e) => $e !== ''));
    }
    return $envs;
}

/** The company of a site: [financial entity, currency, exchange rate]. */
function eppSoFin(string $site): array
{
    $r = multiRec(
        "SELECT X.FIN_ENTITY, F.CURR_CODE, TO_CHAR(C.STD_EXCHRT) AS RT
           FROM BCS_SITE X LEFT JOIN BCS_FINENT F ON F.FIN_ENTITY = X.FIN_ENTITY LEFT JOIN BCS_CURRENCY C ON C.CURR_CODE = F.CURR_CODE
          WHERE X.SITE_CODE = :p_s",
        [':p_s' => $site]
    )[0] ?? [];
    return [eppSoT($r['FIN_ENTITY'] ?? ''), eppSoT($r['CURR_CODE'] ?? ''), eppPoNumText($r['RT'] ?? '')];
}

/* ---------------------------------------------------------------- pickers */

/** Sellable item series of the site: [{value, label}]. */
function eppSoItemSeries(string $site): array
{
    return eppPoOptions(
        "SELECT A.ITEM_SER AS V, A.ITEM_SER || ' - ' || A.DESCR AS D
           FROM BCS_ITEMSER A JOIN BCS_SITE_ITEMSER B ON B.ITEM_SER = A.ITEM_SER
          WHERE B.SITE_CODE = :p_site AND B.SELLABLE = 'Y' AND A.STATUS = 'A'
          ORDER BY 1",
        [':p_site' => $site]
    );
}

/** Order types of the item series at the site (accounting set-up for despatches): [{value, label}]. */
function eppSoOrderTypes(string $site, string $itemSer): array
{
    if ($itemSer === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT DISTINCT A.ORD_TYPE AS V, A.ORD_TYPE || ' - ' || P.PORD_DESC AS D
           FROM BCS_ACCT_INST A JOIN BCS_PORD_TYPES P ON P.PORD_CODE = A.ORD_TYPE
          WHERE A.SITE_CODE = :p_site AND A.ITEM_SER = :p_ser AND A.TRAN_REF = 'S-DSP'
          ORDER BY 1",
        [':p_site' => $site, ':p_ser' => $itemSer]
    );
}

/** Customers of the site that can be billed (active, KYC done): [{value, label}]. */
function eppSoBillCustomers(string $site): array
{
    return eppPoOptions(
        "SELECT S.CUST_CODE AS V, S.CUST_CODE || ' - ' || C.CUST_NAME AS D
           FROM BCS_SITE_CUSTOMER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE S.SITE_CODE = :p_site AND C.STATUS = 'A'
            AND S.CUST_CODE IN (SELECT E.SUNDRY_CODE FROM BCS_SUNDRY_EMAIL E WHERE E.KYC_FLAG = 'Y')
          ORDER BY C.CUST_NAME, S.CUST_CODE",
        [':p_site' => $site]
    );
}

/** Active customers of the site matching $q (deliver to), at most 50: [{value, label}]. */
function eppSoDlvCustomers(string $site, string $q, string $exact = ''): array
{
    $q = mb_strtoupper(trim($q));
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    return eppPoOptions(
        "SELECT V, D FROM (
            SELECT S.CUST_CODE AS V, S.CUST_CODE || ' - ' || C.CUST_NAME || NVL2(C.CITY, ' (' || C.CITY || ')', '') AS D
              FROM BCS_SITE_CUSTOMER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
             WHERE S.SITE_CODE = :p_site AND C.STATUS = 'A'
               AND (:p_exact IS NOT NULL AND S.CUST_CODE = :p_exact2
                    OR :p_exact3 IS NULL AND (UPPER(S.CUST_CODE) LIKE :p_q ESCAPE '\\' OR UPPER(C.CUST_NAME) LIKE :p_q2 ESCAPE '\\'))
             ORDER BY CASE WHEN UPPER(S.CUST_CODE) = :p_code THEN 0 ELSE 1 END, C.CUST_NAME, S.CUST_CODE
         ) WHERE ROWNUM <= 50",
        [
            ':p_site' => $site, ':p_exact' => $exact === '' ? null : $exact, ':p_exact2' => $exact, ':p_exact3' => $exact === '' ? null : $exact,
            ':p_q' => $like, ':p_q2' => $like, ':p_code' => $q,
        ]
    );
}

function eppSoCrTerms(): array
{
    return eppPoOptions("SELECT CR_TERM AS V, CR_TERM || ' - ' || DESCR AS D FROM BCS_CREDIT_TERMS WHERE STATUS = 'A' ORDER BY 1");
}

function eppSoStates(): array
{
    return eppPoOptions("SELECT STATE_CODE AS V, STATE_CODE || ' - ' || DESCR AS D FROM BCS_STATE ORDER BY 2");
}

/** The customer's divisions with KYC done: [{value, label}]. */
function eppSoDivisions(string $cust): array
{
    if ($cust === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT DISTINCT D.DIVSN AS V, D.DIVSN AS D FROM BCS_CUSTOMER_ITEM_DIVSN D
          WHERE D.SUNDRY_CODE = :p_c AND D.SUNDRY_TYPE = 'C'
            AND D.DIVSN IN (SELECT E.DIVSN FROM BCS_SUNDRY_EMAIL E WHERE E.SUNDRY_TYPE = 'C' AND E.SUNDRY_CODE = :p_c2 AND E.KYC_FLAG = 'Y')
          ORDER BY 1",
        [':p_c' => $cust, ':p_c2' => $cust]
    );
}

/** A customer address row as the form's fields (prefix bill / dlv). */
function eppSoAddrFields(array $a, string $p): array
{
    $g = fn($k) => eppSoT($a[$k] ?? '');
    return [
        "{$p}Add1" => $g('ADDR1'), "{$p}Add2" => $g('ADDR2'), "{$p}Add3" => $g('ADDR3'), "{$p}City" => $g('CITY'),
        "{$p}State" => $g('STATE_CODE'), "{$p}StateText" => $g('STATE_DESC'), "{$p}Pin" => $g('PIN'),
        "{$p}Email" => trim((string)($a['EMAIL_ADDR'] ?? '')), "{$p}Tele1" => $g('TELE1'), "{$p}Tele2" => $g('TELE2'),
        "{$p}Tele3" => $g('TELE3'), "{$p}Country" => $g('COUNT_CODE'),
    ];
}

/** The customer's addresses: [{ID, ADDR1.., STATE_DESC, BILL_ADDR_FLAG, ...}]. */
function eppSoAddresses(string $cust): array
{
    if ($cust === '') {
        return [];
    }
    return multiRec(
        "SELECT A.ID, A.ADDR1, A.ADDR2, A.ADDR3, A.CITY, A.EMAIL_ADDR, A.GST_NO, A.PIN, A.STATE_CODE, A.TELE1, A.TELE2, A.TELE3,
                A.COUNT_CODE, NVL(A.BILL_ADDR_FLAG, 'N') AS BILL_ADDR_FLAG, S.DESCR AS STATE_DESC
           FROM BCS_CUSTOMER_ADDR A LEFT JOIN BCS_STATE S ON S.STATE_CODE = A.STATE_CODE
          WHERE A.CUST_CODE = :p_c ORDER BY A.ID",
        [':p_c' => $cust]
    ) ?: [];
}

/** The delivery address a deliver-to customer fills in: its only address, else blank (as the old page). */
function eppSoDlvAddress(string $cust): array
{
    $all = eppSoAddresses($cust);
    return eppSoAddrFields(count($all) === 1 ? $all[0] : [], 'dlv');
}

/** The customer's tax class at the site (site customer's, else the customer's). */
function eppSoTaxClass(string $site, string $cust): string
{
    return eppSoT(multiRec(
        "SELECT NVL(A.TAX_CLASS, B.TAX_CLASS) AS TC FROM BCS_SITE_CUSTOMER A JOIN BCS_CUSTOMER B ON B.CUST_CODE = A.CUST_CODE
          WHERE A.CUST_CODE = :p_c AND A.SITE_CODE = :p_s",
        [':p_c' => $cust, ':p_s' => $site]
    )[0]['TC'] ?? '');
}

/** Overdue outstanding of the customer at the company's head site (the old Total Outstanding), or '' (OPL). */
function eppSoOutstanding(string $site, string $cust): string
{
    [$fe] = eppSoFin($site);
    $osSite = ['SHL' => 'SHLHO', 'SDL' => 'SDLHO'][$fe] ?? '';
    if ($osSite === '' || $cust === '') {
        return '';
    }
    $part = "SELECT R.TRAN_ID, R.REF_NO, R.DUE_DATE, R.REF_SER_ORG AS TRAN_SER, ROUND(R.TOT_AMT, 2) AS TOT_AMT,
                    ROUND(get_receivable_adj_amt(R.TRAN_ID, R.REF_NO, TRUNC(SYSDATE), 2), 2) AS ADJ_AMT
               FROM BCS_RECEIVABLES R
              WHERE R.SITE_CODE = %s AND R.CUST_CODE = %s AND %s";
    $r = multiRec(
        "SELECT TO_CHAR(ROUND(NVL(SUM(DECODE(TRAN_SER, 'MDRCRC', -1, 'CRNRCP', -1, 'R-ADV', -1, 1) * (TOT_AMT - NVL(ADJ_AMT, 0))), 0))) AS AMT
           FROM (" . sprintf($part, ':p_s1', ':p_c1', "NVL(R.STAT_DATE, R.REF_DATE) <= TRUNC(SYSDATE) AND ABS(R.TOT_AMT) <> ABS(NVL(R.ADJ_AMT, 0))")
            . " UNION " . sprintf($part, ':p_s2', ':p_c2', "NVL(R.STAT_DATE, R.REF_DATE) >= TRUNC(SYSDATE)") . ")
          WHERE DUE_DATE <= TRUNC(SYSDATE) AND ABS(TOT_AMT) <> ABS(NVL(ADJ_AMT, 0))",
        [':p_s1' => $osSite, ':p_c1' => $cust, ':p_s2' => $osSite, ':p_c2' => $cust]
    );
    return eppPoNumText($r[0]['AMT'] ?? '0') ?: '0';
}

/**
 * Post-dated cheques: {appl (PDC applicable at the customer's receipt site), count (unused), blocked (an order of
 * category SO, not proforma, can't be authorized with fewer than 2)}.
 */
function eppSoPdc(string $site, string $cust, string $cat, string $alloc): array
{
    $appl = eppSoT(multiRec(
        "SELECT MAX(P.PDC_APPL) AS A FROM BCS_SITE_CUSTOMER S JOIN BCS_SITE_CUSTOMER P ON P.CUST_CODE = S.CUST_CODE AND P.SITE_CODE = S.SITE_CODE_RCP
          WHERE S.CUST_CODE = :p_c AND S.SITE_CODE = :p_s AND P.PDC_APPL IS NOT NULL",
        [':p_c' => $cust, ':p_s' => $site]
    )[0]['A'] ?? '') === 'Y' && $cat !== 'SP';
    if (!$appl) {
        return ['appl' => false, 'count' => 0, 'blocked' => false];
    }
    $n = (int)(multiRec(
        "SELECT COUNT(*) AS N FROM BCS_CUST_PDC WHERE CUST_CODE = :p_c AND SEC_FLAG IS NULL AND STATUS = 'A'",
        [':p_c' => $cust]
    )[0]['N'] ?? 0);
    return ['appl' => true, 'count' => $n, 'blocked' => $alloc === 'N' && $cat === 'SO' && $n <= 1];
}

/**
 * What choosing the bill-to customer fills in: price lists, credit term (CR032 for a special order), divisions,
 * bill address (the billing one) and delivery address (as the old page: the only address, or the other of two),
 * outstanding and PDC.
 */
function eppSoCustomerInfo(string $site, string $cust, string $cat): array
{
    $sc = multiRec(
        "SELECT S.PRICE_LIST, S.PRICE_LIST_CLG, C.CR_TERM,
                (SELECT MAX(N.PLST_DESC) FROM BCS_PLIST_NAMES N WHERE N.PLST_CODE = S.PRICE_LIST) AS PL_DESC,
                (SELECT MAX(N.PLST_DESC) FROM BCS_PLIST_NAMES N WHERE N.PLST_CODE = S.PRICE_LIST_CLG) AS PLC_DESC
           FROM BCS_SITE_CUSTOMER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE S.CUST_CODE = :p_c AND S.SITE_CODE = :p_s",
        [':p_c' => $cust, ':p_s' => $site]
    )[0] ?? [];
    $all = eppSoAddresses($cust);
    $bill = null;
    $dlv = [];
    foreach ($all as $a) {
        if ($a['BILL_ADDR_FLAG'] === 'Y') {
            $bill ??= $a;
        }
    }
    if (count($all) === 1) {
        $bill = $all[0];
        $dlv = $all[0];
    } elseif (count($all) === 2) {
        foreach ($all as $a) {
            if ($a['BILL_ADDR_FLAG'] !== 'Y') {
                $dlv = $a;
            }
        }
    }
    $pl = eppSoT($sc['PRICE_LIST'] ?? '');
    $plc = eppSoT($sc['PRICE_LIST_CLG'] ?? '');
    $cr = $cat === 'SP' ? 'CR032' : eppSoT($sc['CR_TERM'] ?? '');
    $crOk = in_array($cr, array_column(eppSoCrTerms(), 'value'), true);
    return array_merge(
        [
            'priceList'        => $pl,
            'priceListText'    => $pl !== '' ? trim($pl . ' - ' . eppSoT($sc['PL_DESC'] ?? ''), ' -') : '',
            'priceListClg'     => $plc,
            'priceListClgText' => $plc !== '' ? trim($plc . ' - ' . eppSoT($sc['PLC_DESC'] ?? ''), ' -') : '',
            'crTerm'           => $crOk ? $cr : '',
            'divisions'        => eppSoDivisions($cust),
            'outstanding'      => eppSoOutstanding($site, $cust),
            'pdc'              => eppSoPdc($site, $cust, $cat, 'N'),
        ],
        eppSoAddrFields($bill ?? [], 'bill'),
        eppSoAddrFields($dlv, 'dlv')
    );
}

/* ---------------------------------------------------------------- items, tax, schemes */

/** Items that can be ordered: site items of the order's series in the customer's division: [{value, label}]. */
function eppSoItemOptions(array $so): array
{
    return eppPoOptions(
        "SELECT DISTINCT A.ITEM_CODE AS V, A.ITEM_CODE || ' - ' || B.DESCR AS D
           FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
           JOIN BCS_CUSTOMER_ITEM_DIVSN D ON D.ITEM_CODE = A.ITEM_CODE
          WHERE B.STATUS = 'A' AND A.SITE_CODE = :p_site AND A.ITEM_SER = :p_ser
            AND D.SUNDRY_CODE = :p_cust AND D.SUNDRY_TYPE = 'C' AND D.DIVSN = :p_div
          ORDER BY 2",
        [':p_site' => eppSoT($so['SITE_CODE']), ':p_ser' => eppSoT($so['ITEM_SER']), ':p_cust' => eppSoT($so['CUST_CODE']), ':p_div' => eppSoT($so['DIVSN'])]
    );
}

/** An item at the site: {unit, taxChap}. */
function eppSoSiteItem(string $site, string $item): array
{
    $r = multiRec(
        "SELECT B.UNIT, NVL(B.TAX_CHAP, A.TAX_CHAP) AS TAX_CHAP FROM BCS_ITEM A JOIN BCS_SITE_ITEMS B ON B.ITEM_CODE = A.ITEM_CODE AND B.SITE_CODE = :p_s
          WHERE A.ITEM_CODE = :p_i",
        [':p_s' => $site, ':p_i' => $item]
    )[0] ?? [];
    return ['unit' => eppSoT($r['UNIT'] ?? ''), 'taxChap' => eppSoT($r['TAX_CHAP'] ?? '')];
}

/**
 * Tax environments for an item on the order: set up for its tax chapter, the customer's tax class, from the site's
 * state to the customer's, active on the order date; a special order only gets the SP_ORD_ENV ones, others never.
 * $offer: '' -> any; else (Upload Item's 4th column) only those whose description has it, or, when null, none with DIWALI.
 * Returns [{value, label}].
 */
function eppSoTaxEnvs(array $so, string $item, ?string $offer = '', array $sizes = []): array
{
    $site = eppSoT($so['SITE_CODE']);
    $chap = eppSoSiteItem($site, $item)['taxChap'];
    $class = eppSoTaxClass($site, eppSoT($so['CUST_CODE']));
    $b = [
        ':p_chap' => $chap === '' ? null : $chap, ':p_cls' => $class === '' ? null : $class, ':p_site' => $site,
        ':p_cust' => eppSoT($so['CUST_CODE']), ':p_date' => (string)$so['ORD_ISO'],
    ];
    $sp = eppSoSpEnvs();
    $names = [];
    foreach ($sp as $i => $e) {
        $names[] = ":p_sp{$i}";
        $b[":p_sp{$i}"] = $e;
    }
    $spSql = '';
    if (eppSoT($so['ORDER_CAT']) === 'SP') {
        $spSql = $names ? ' AND E.TAX_ENV IN (' . implode(', ', $names) . ')' : ' AND 1 = 0';
    } elseif ($names) {
        $spSql = ' AND E.TAX_ENV NOT IN (' . implode(', ', $names) . ')';
    }
    if ($offer === null) {
        $spSql .= " AND UPPER(E.DESCR) NOT LIKE '%DIWALI%'";
    } elseif ($offer !== '') {
        $spSql .= " AND UPPER(E.DESCR) LIKE :p_offer";
        $b[':p_offer'] = '%' . mb_strtoupper($offer) . '%';
    }
    return eppPoOptions(
        "SELECT DISTINCT E.TAX_ENV AS V, E.TAX_ENV || ' - ' || E.DESCR AS D
           FROM BCS_TAX_ENVIRONMENTS E JOIN BCS_TAX_ENV_STATE S ON S.TAX_ENV = E.TAX_ENV
          WHERE S.TAX_CHAP = NVL(:p_chap, S.TAX_CHAP) AND S.TAX_CLASS = NVL(:p_cls, S.TAX_CLASS)
            AND S.STATE_CODE_FR = (SELECT X.STATE_CODE FROM BCS_SITE X WHERE X.SITE_CODE = :p_site)
            AND S.STATE_CODE_TO = (SELECT C.STATE_CODE FROM BCS_CUSTOMER C WHERE C.CUST_CODE = :p_cust)
            AND E.STATUS = 'A' AND NVL(E.STATUS_DATE, DATE '3000-01-01') >= TO_DATE(:p_date, 'YYYY-MM-DD')" . $spSql . "
          ORDER BY 1",
        $b
    );
}

/**
 * Schemes of the item at the site on the order date (authorized, confirmed, the site's): [{code, descr, chg, free}]
 * (chg / free: the scheme's chargeable and free quantities per set).
 */
function eppSoItemSchemes(string $site, string $item, string $dateIso): array
{
    $rows = multiRec(
        "SELECT D.BOM_CODE, MAX(M.DESCR) AS DESCR,
                TO_CHAR(NVL(MAX(CASE WHEN D.NATURE = 'C' THEN D.QTY_PER END), 0)) AS CHG,
                TO_CHAR(NVL(MAX(CASE WHEN D.NATURE = 'F' THEN D.QTY_PER END), 0)) AS FREE
           FROM BCS_SCHEME_DETAILS D
           JOIN BCS_SCHEME_MASTER M ON M.BOM_CODE = D.BOM_CODE
          WHERE D.ITEM_CODE = :p_item AND M.CONFIRMED = 'Y' AND M.STATUS = 'A'
            AND EXISTS (SELECT 1 FROM BCS_SCHEME_SITES S WHERE S.SCHEME_CODE = D.BOM_CODE AND S.SITE_CODE = :p_site)
            AND (TO_DATE(:p_d1, 'YYYY-MM-DD') BETWEEN D.EFF_FROM AND D.VALID_UPTO
                 OR TO_DATE(:p_d2, 'YYYY-MM-DD') BETWEEN M.EFF_FROM AND M.VALID_UPTO)
          GROUP BY D.BOM_CODE
          ORDER BY D.BOM_CODE",
        [':p_item' => $item, ':p_site' => $site, ':p_d1' => $dateIso, ':p_d2' => $dateIso]
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $chg = (float)eppPoNumText($r['CHG']);
        $free = (float)eppPoNumText($r['FREE']);
        if ($chg + $free > 0) {
            $out[] = ['code' => eppSoT($r['BOM_CODE']), 'descr' => eppSoT($r['DESCR']), 'chg' => $chg, 'free' => $free];
        }
    }
    return $out;
}

/** Schemes that fit a quantity (a multiple of chargeable + free): [{value, label, chg, free}]. */
function eppSoSchemesFor(string $site, string $item, string $dateIso, int $qty): array
{
    $out = [];
    foreach (eppSoItemSchemes($site, $item, $dateIso) as $s) {
        $set = $s['chg'] + $s['free'];
        if ($qty > 0 && fmod($qty, $set) == 0) {
            $out[] = [
                'value' => $s['code'],
                'label' => $s['code'] . ' - ' . $s['descr'] . ' (' . eppSoQty($s['chg']) . ' + ' . eppSoQty($s['free']) . ' free)',
                'chg'   => $s['chg'],
                'free'  => $s['free'],
            ];
        }
    }
    return $out;
}

function eppSoQty(float $n): string
{
    return rtrim(rtrim(number_format($n, 3, '.', ''), '0'), '.');
}

/**
 * A line's quantity split by its scheme: [chargeable, free] (whole numbers), or null when the scheme doesn't fit
 * the quantity. No scheme: all chargeable.
 */
function eppSoSplit(string $site, string $item, string $dateIso, int $qty, string $scheme): ?array
{
    if ($scheme === '') {
        return [$qty, 0];
    }
    foreach (eppSoSchemesFor($site, $item, $dateIso, $qty) as $s) {
        if ($s['value'] === $scheme) {
            $free = (int)round($qty / ($s['chg'] + $s['free']) * $s['free']);
            return [$qty - $free, $free];
        }
    }
    return null;
}

/** Upload Item: the only scheme whose chargeable : free matches the row's, or ''. */
function eppSoMatchScheme(string $site, string $item, string $dateIso, int $chg, int $free): string
{
    if ($free <= 0) {
        return '';
    }
    $hits = [];
    foreach (eppSoItemSchemes($site, $item, $dateIso) as $s) {
        if ($s['chg'] > 0 && $s['free'] > 0 && abs($s['chg'] * $free - $s['free'] * $chg) < 0.0001
            && fmod($chg + $free, $s['chg'] + $s['free']) == 0) {
            $hits[] = $s['code'];
        }
    }
    return count($hits) === 1 ? $hits[0] : '';
}

/** Writes a line's BCS_SO_ITEMS rows (chargeable and free), replacing any. */
function eppSoWriteSplit(string $soNo, string $site, string $lineId, string $item, string $unit, string $scheme, int $chg, int $free): void
{
    $b = [':p_so' => $soNo, ':p_ref' => $lineId];
    eppTaskExec("DELETE FROM BCS_SO_ITEMS WHERE SALE_ORDER = :p_so AND ITEM_REF = TO_NUMBER(:p_ref)", $b);
    foreach (['C' => $chg, 'F' => $free] as $nature => $qty) {
        if ($qty <= 0) {
            continue;
        }
        $ib = [
            ':p_so' => $soNo, ':p_site' => $site, ':p_sch' => $scheme === '' ? null : $scheme, ':p_item' => $item,
            ':p_ref' => $lineId, ':p_qty' => (string)$qty, ':p_unit' => $unit, ':p_nat' => $nature,
        ];
        eppTaskExec(
            "INSERT INTO BCS_SO_ITEMS (SALE_ORDER, SITE_CODE, SCHEME_CODE, ITEM_FLAG, ITEM_CODE, ITEM_REF, QUANTITY, UNIT, NATURE)
             VALUES (:p_so, :p_site, :p_sch, '.', :p_item, TO_NUMBER(:p_ref), TO_NUMBER(:p_qty), :p_unit, :p_nat)",
            $ib
        );
    }
}

/** A whole number above 0 as int, or 0. */
function eppSoInt($v): int
{
    $s = trim(str_replace(',', '', (string)$v));
    if (preg_match('/^\d{1,10}(\.0+)?$/', $s)) {
        return (int)$s;
    }
    return 0;
}

/* ---------------------------------------------------------------- the order */

/** The order's header row, or null. */
function eppSoRow(string $soNo): ?array
{
    if ($soNo === '') {
        return null;
    }
    return multiRec(
        "SELECT O.*, TO_CHAR(O.ORDER_DATE, 'YYYY-MM-DD') AS ORD_ISO, TO_CHAR(O.PORD_DATE, 'YYYY-MM-DD') AS PORD_ISO,
                TO_CHAR(O.EXCH_RATE) AS EXCH_TXT, NVL(TRIM(O.STATUS), 'N') AS ST, NVL(TRIM(O.CONFIRMED), 'N') AS CONF,
                C.CUST_NAME, DC.CUST_NAME AS DLV_NAME, SD.DESCR AS DLV_STATE_DESC,
                (SELECT MAX(N.PLST_DESC) FROM BCS_PLIST_NAMES N WHERE N.PLST_CODE = O.PRICE_LIST) AS PL_DESC,
                (SELECT MAX(N.PLST_DESC) FROM BCS_PLIST_NAMES N WHERE N.PLST_CODE = O.PRICE_LIST_CLG) AS PLC_DESC,
                (SELECT MAX(A.STATE_CODE) FROM BCS_CUSTOMER_ADDR A WHERE A.CUST_CODE = O.CUST_CODE_BIL AND A.BILL_ADDR_FLAG = 'Y') AS BILL_STATE,
                (SELECT MAX(S.DESCR) FROM BCS_CUSTOMER_ADDR A JOIN BCS_STATE S ON S.STATE_CODE = A.STATE_CODE
                  WHERE A.CUST_CODE = O.CUST_CODE_BIL AND A.BILL_ADDR_FLAG = 'Y') AS BILL_STATE_DESC
           FROM BCS_SALES_ORDER O
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = O.CUST_CODE
           LEFT JOIN BCS_CUSTOMER DC ON DC.CUST_CODE = O.CUST_CODE_DLV
           LEFT JOIN BCS_STATE SD ON SD.STATE_CODE = O.STATE_CODE_DLV
          WHERE O.SALE_ORDER = :p_so",
        [':p_so' => $soNo]
    )[0] ?? null;
}

/** The order of the request at the login site and New (editable); stops otherwise. */
function eppSoEditable(string $soNo, string $site): array
{
    $so = eppSoRow($soNo);
    if (!$so || eppSoT($so['SITE_CODE']) !== $site) {
        apiResponse(false, "This sale order wasn't found for the chosen company.", null, 404);
    }
    if ($so['ST'] !== 'N') {
        $what = EPP_SO_STATUS[$so['ST']] ?? $so['ST'];
        apiResponse(false, "This sale order is {$what} and can't be changed.", eppSoLoad($soNo), 409);
    }
    return $so;
}

function eppSoLock(string $soNo): void
{
    $b = [':p_so' => $soNo];
    eppTaskExec("UPDATE BCS_SALES_ORDER SET SALE_ORDER = SALE_ORDER WHERE SALE_ORDER = :p_so", $b);
}

/** The company's MIS price list (BCS_FINENT_PARAMS MIS_PLIST, the trade price). */
function eppSoMisList(string $fe): string
{
    return eppSoT(multiRec(
        "SELECT MAX(PARAM_VALUE) AS V FROM BCS_FINENT_PARAMS WHERE FIN_ENTITY = :p_fe AND PARAM_NAME = 'MIS_PLIST' AND STATUS = 'A'",
        [':p_fe' => $fe]
    )[0]['V'] ?? '');
}

/** SQL for an item's latest active rate on a price list (bind names given). */
function eppSoRateSql(string $plBind, string $itemExpr): string
{
    return "(SELECT MAX(R.RATE) KEEP (DENSE_RANK LAST ORDER BY R.SLAB_NO) FROM BCS_PRICE_LIST_DETAILS R
              WHERE R.PRICE_LIST = {$plBind} AND R.ITEM_CODE = {$itemExpr} AND R.STATUS = 'A')";
}

/** The order's lines: [...]; amount = chargeable x trade price (MIS list, else the order's price list). */
function eppSoLines(array $so): array
{
    [$fe] = eppSoFin(eppSoT($so['SITE_CODE']));
    $soNo = eppSoT($so['SALE_ORDER']);
    return array_map(function ($r) {
        $qty = (float)eppPoNumText($r['QUANTITY']);
        $free = (float)eppPoNumText($r['FREE']);
        $rate = (float)eppPoNumText($r['TP']);
        return [
            'id'         => (string)$r['ID'],
            'itemCode'   => eppSoT($r['ITEM_CODE']),
            'descr'      => eppSoT($r['DESCR']),
            'unit'       => eppSoT($r['UNIT']),
            'quantity'   => eppSoQty($qty),
            'chargeable' => eppSoQty($qty - $free),
            'free'       => eppSoQty($free),
            'rate'       => eppPoNumText($r['TP']),
            'amount'     => (string)round(($qty - $free) * $rate, 2),
            'taxEnv'     => eppSoT($r['TAX_ENV']),
            'taxEnvText' => eppSoT($r['ENV_DESC']),
            'scheme'     => eppSoT($r['SCHEME_CODE']),
            'schemeText' => eppSoT($r['SCH_DESC']),
        ];
    }, multiRec(
        "SELECT D.ID, D.ITEM_CODE, B.DESCR, D.UNIT, TO_CHAR(NVL(D.QUANTITY, 0)) AS QUANTITY, D.TAX_ENV, D.SCHEME_CODE,
                (SELECT MAX(E.DESCR) FROM BCS_TAX_ENVIRONMENTS E WHERE E.TAX_ENV = D.TAX_ENV) AS ENV_DESC,
                (SELECT MAX(M.DESCR) FROM BCS_SCHEME_MASTER M WHERE M.BOM_CODE = D.SCHEME_CODE) AS SCH_DESC,
                (SELECT TO_CHAR(NVL(SUM(I.QUANTITY), 0)) FROM BCS_SO_ITEMS I
                  WHERE I.SALE_ORDER = D.SALE_ORDER AND I.ITEM_REF = D.ID AND I.NATURE = 'F') AS FREE,
                TO_CHAR(NVL(NULLIF(" . eppSoRateSql(':p_mis', 'D.ITEM_CODE') . ", 0), " . eppSoRateSql(':p_pl', 'D.ITEM_CODE') . ")) AS TP
           FROM BCS_SO_DETAILS D JOIN BCS_ITEM B ON B.ITEM_CODE = D.ITEM_CODE
          WHERE D.SALE_ORDER = :p_so
          ORDER BY D.ID",
        [':p_so' => $soNo, ':p_mis' => eppSoMisList($fe), ':p_pl' => eppSoT($so['PRICE_LIST'])]
    ) ?: []);
}

/** Orders linked to this one: [{label, value}] (the PO made from it and that PO's sale order, or the PO it came from). */
function eppSoLinks(array $so): array
{
    $soNo = eppSoT($so['SALE_ORDER']);
    $out = [];
    $po = multiRec("SELECT PURC_ORDER, SITE_CODE_ORD FROM BCS_PURCHASE_ORDER WHERE SALE_ORDER = :p_so AND ROWNUM = 1", [':p_so' => $soNo])[0] ?? null;
    if ($po) {
        $poNo = eppSoT($po['PURC_ORDER']);
        $out[] = ['label' => 'Purchase Order', 'value' => $poNo . ' (' . eppSoT($po['SITE_CODE_ORD']) . ')'];
        $next = multiRec("SELECT SALE_ORDER, SITE_CODE FROM BCS_SALES_ORDER WHERE PURC_ORDER = :p_po AND ROWNUM = 1", [':p_po' => $poNo])[0] ?? null;
        if ($next) {
            $out[] = ['label' => 'Sale Order', 'value' => eppSoT($next['SALE_ORDER']) . ' (' . eppSoT($next['SITE_CODE']) . ')'];
        }
    } elseif (eppSoT($so['PURC_ORDER']) !== '') {
        $from = multiRec("SELECT SALE_ORDER, SITE_CODE_ORD FROM BCS_PURCHASE_ORDER WHERE PURC_ORDER = :p_po", [':p_po' => eppSoT($so['PURC_ORDER'])])[0] ?? null;
        $out[] = ['label' => 'Purchase Order', 'value' => eppSoT($so['PURC_ORDER']) . ($from ? ' (' . eppSoT($from['SITE_CODE_ORD']) . ')' : '')];
        if ($from && eppSoT($from['SALE_ORDER']) !== '') {
            $out[] = ['label' => 'Sale Order', 'value' => eppSoT($from['SALE_ORDER']) . ' (' . eppSoT($from['SITE_CODE_ORD']) . ')'];
        }
    }
    if (eppSoT($so['QUOT_NO']) !== '') {
        $out[] = ['label' => 'Copied From', 'value' => eppSoT($so['QUOT_NO'])];
    }
    return $out;
}

/** The order made from it by BCS_SO_PO_SO (through its purchase order), or ''. */
function eppSoChainOrder(string $soNo): string
{
    return eppSoT(multiRec(
        "SELECT MAX(S.SALE_ORDER) AS SO FROM BCS_PURCHASE_ORDER P JOIN BCS_SALES_ORDER S ON S.PURC_ORDER = P.PURC_ORDER
          WHERE P.SALE_ORDER = :p_so",
        [':p_so' => $soNo]
    )[0]['SO'] ?? '');
}

/** Despatches of an order: {any, cancelled}. */
function eppSoDespatches(string $soNo): array
{
    if ($soNo === '') {
        return ['any' => false, 'cancelled' => false];
    }
    $r = multiRec(
        "SELECT COUNT(*) AS N, SUM(CASE WHEN STATUS = 'X' THEN 1 ELSE 0 END) AS X FROM BCS_SO_DESPATCH WHERE SORD_NO = :p_so",
        [':p_so' => $soNo]
    )[0] ?? [];
    return ['any' => (int)($r['N'] ?? 0) > 0, 'cancelled' => (int)($r['X'] ?? 0) > 0];
}

/** The whole order for the page: {so, lines}. */
function eppSoLoad(string $soNo): ?array
{
    $o = eppSoRow($soNo);
    if (!$o) {
        return null;
    }
    $site = eppSoT($o['SITE_CODE']);
    $cat = eppSoT($o['ORDER_CAT']);
    $lines = eppSoLines($o);
    $pl = eppSoT($o['PRICE_LIST']);
    $plc = eppSoT($o['PRICE_LIST_CLG']);
    $desp = eppSoDespatches($soNo);
    $chain = eppSoChainOrder($soNo);
    $copied = eppSoT(multiRec("SELECT MAX(SALE_ORDER) AS SO FROM BCS_SALES_ORDER WHERE QUOT_NO = :p_so", [':p_so' => $soNo])[0]['SO'] ?? '');
    $value = array_sum(array_map(fn($l) => (float)$l['amount'], $lines));
    $g = fn($k) => eppSoT($o[$k] ?? '');
    return [
        'so' => array_merge([
            'soNo'             => eppSoT($o['SALE_ORDER']),
            'site'             => $site,
            'orderDate'        => (string)$o['ORD_ISO'],
            'orderCat'         => $cat,
            'catText'          => EPP_SO_CATS[$cat] ?? $cat,
            'itemSer'          => $g('ITEM_SER'),
            'ordType'          => $g('ORDER_TYPE'),
            'billCust'         => $g('CUST_CODE_BIL') ?: $g('CUST_CODE'),
            'billName'         => $g('CUST_NAME'),
            'dlvCust'          => $g('CUST_CODE_DLV'),
            'dlvName'          => $g('DLV_NAME'),
            'crTerm'           => $g('CR_TERM'),
            'allocFlag'        => $g('ALLOC_FLAG') ?: 'N',
            'priceList'        => $pl,
            'priceListText'    => $pl !== '' ? trim($pl . ' - ' . $g('PL_DESC'), ' -') : '',
            'priceListClg'     => $plc,
            'priceListClgText' => $plc !== '' ? trim($plc . ' - ' . $g('PLC_DESC'), ' -') : '',
            'currency'         => $g('CURR_CODE'),
            'exchRate'         => eppPoNumText($o['EXCH_TXT']),
            'custPord'         => $g('CUST_PORD'),
            'pordDate'         => (string)$o['PORD_ISO'],
            'divsn'            => $g('DIVSN'),
            'remarks'          => $g('REMARKS'),
            'discFlag'         => $g('DISC_FLAG') === 'Y' ? 'Y' : 'N',
            'billAdd1' => $g('BILL_ADD1'), 'billAdd2' => $g('BILL_ADD2'), 'billAdd3' => $g('BILL_ADD3'), 'billCity' => $g('BILL_CITY'),
            'billState' => $g('BILL_STATE'), 'billStateText' => $g('BILL_STATE_DESC'), 'billPin' => $g('BILL_PIN'),
            'billEmail' => trim((string)($o['BILL_EMAIL'] ?? '')), 'billTele1' => $g('BILL_TELE1'), 'billTele2' => $g('BILL_TELE2'),
            'billTele3' => $g('BILL_TELE3'), 'billCountry' => '',
            'dlvAdd1' => $g('DLV_ADD1'), 'dlvAdd2' => $g('DLV_ADD2'), 'dlvAdd3' => $g('DLV_ADD3'), 'dlvCity' => $g('DLV_CITY'),
            'dlvState' => $g('STATE_CODE_DLV'), 'dlvStateText' => $g('DLV_STATE_DESC'), 'dlvPin' => $g('DLV_PIN'),
            'dlvEmail' => trim((string)($o['DLV_EMAIL'] ?? '')), 'dlvTele1' => $g('DLV_TELE1'), 'dlvTele2' => $g('DLV_TELE2'),
            'dlvTele3' => $g('DLV_TELE3'), 'dlvCountry' => $g('COUNT_CODE_DLV'),
        ], [
            'status'      => $o['ST'],
            'statusText'  => EPP_SO_STATUS[$o['ST']] ?? $o['ST'],
            'confirmed'   => $o['CONF'] === 'Y',
            'orderValue'  => (string)round($value, 2),
            'links'       => eppSoLinks($o),
            'outstanding' => eppSoOutstanding($site, $g('CUST_CODE')),
            'pdc'         => eppSoPdc($site, $g('CUST_CODE'), $cat, $g('ALLOC_FLAG') ?: 'N'),
            'canReopen'   => $o['ST'] === 'O' && $o['CONF'] === 'Y' && !$desp['any'] && !eppSoDespatches($chain)['any'],
            'canCopy'     => $desp['cancelled'] && $copied === '',
        ]),
        'lines' => $lines,
    ];
}

/** The site's orders of the year for the picker, latest first: [{value, label}]. */
function eppSoList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT S.SALE_ORDER AS V, S.SALE_ORDER || ' - ' || S.CUST_CODE || ' - ' || C.CUST_NAME AS D
           FROM BCS_SALES_ORDER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE S.SITE_CODE = :p_site AND S.ORDER_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY S.ORDER_DATE DESC, S.SALE_ORDER",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
}

/** The site's orders of one month (old BCS_LIST_QUERY "so"): [{soNo, date, customer, cat, itemSer, confirmed, status, statusText}]. */
function eppSoMonth(string $site, string $month): array
{
    return eppSoRows("S.SITE_CODE = :p_site AND TRUNC(S.ORDER_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')", [':p_site' => $site, ':p_mon' => $month]);
}

/** The site's orders of the EPP year (table view), as eppSoMonth's rows with the last change. */
function eppSoYearList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppSoRows(
        "S.SITE_CODE = :p_site AND S.ORDER_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to],
        true
    );
}

/** Order rows for the lists: [{soNo, date, customer, cat, itemSer, confirmed, status, statusText[, changedOn, changedBy, changedKey]}]. */
function eppSoRows(string $where, array $binds, bool $changed = false): array
{
    $chg = $changed
        ? ", TO_CHAR(S.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(S.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(S.CHG_BY), S.CHG_BY) AS BY_NAME"
        : '';
    return array_map(fn($r) => [
        'soNo'       => eppSoT($r['SALE_ORDER']),
        'date'       => (string)$r['DT'],
        'customer'   => eppSoT($r['CUST_NAME']) . ' (' . eppSoT($r['CUST_CODE']) . ')',
        'cat'        => EPP_SO_CATS[eppSoT($r['ORDER_CAT'])] ?? eppSoT($r['ORDER_CAT']),
        'itemSer'    => eppSoT($r['ITEM_SER']),
        'confirmed'  => eppSoT($r['CONFIRMED']) === 'Y' ? 'Yes' : 'No',
        'status'     => eppSoT($r['ST']),
        'statusText' => EPP_SO_STATUS[eppSoT($r['ST'])] ?? eppSoT($r['ST']),
    ] + ($changed ? [
        'changedOn'  => eppSoT($r['CHG_TXT'] ?? ''),
        'changedBy'  => eppSoT($r['BY_NAME'] ?? ''),
        'changedKey' => eppSoT($r['CHG_KEY'] ?? ''),
    ] : []), multiRec(
        "SELECT S.SALE_ORDER, TO_CHAR(S.ORDER_DATE, 'YYYY-MM-DD') AS DT, S.CUST_CODE, C.CUST_NAME, S.ORDER_CAT, S.ITEM_SER,
                S.CONFIRMED, NVL(TRIM(S.STATUS), 'N') AS ST{$chg}
           FROM BCS_SALES_ORDER S JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE {$where}
          ORDER BY S.SALE_ORDER DESC",
        $binds
    ) ?: []);
}

/* ---------------------------------------------------------------- S4, authorization, PO-SO */

/**
 * Adds ($sign 1) or takes off (-1) the order's value at the trade price (quantity incl. free x MIS list rate, as the
 * old page) to the customer's S4 row of the order month (BCS_S4_DATA TOT_ORDER), when that row exists.
 */
function eppSoS4(string $soNo, int $sign): void
{
    $o = multiRec(
        "SELECT O.CUST_CODE, O.SITE_CODE, (SELECT MAX(P.CODE) FROM BCS_PERIOD P WHERE O.ORDER_DATE BETWEEN P.FR_DATE AND P.TO_DATE) AS PRD
           FROM BCS_SALES_ORDER O WHERE O.SALE_ORDER = :p_so",
        [':p_so' => $soNo]
    )[0] ?? null;
    if (!$o || eppSoT($o['PRD']) === '') {
        return;
    }
    [$fe] = eppSoFin(eppSoT($o['SITE_CODE']));
    $sum = multiRec(
        "SELECT TO_CHAR(ROUND(NVL(SUM(D.QUANTITY * NVL(" . eppSoRateSql(':p_pl', 'D.ITEM_CODE') . ", 0)), 0), 2), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''') AS S
           FROM BCS_SO_DETAILS D WHERE D.SALE_ORDER = :p_so",
        [':p_pl' => eppSoMisList($fe), ':p_so' => $soNo]
    )[0]['S'] ?? '0';
    $b = [
        ':p_amt' => eppPoNumText($sum) ?: '0', ':p_sign' => (string)$sign, ':p_fe' => $fe,
        ':p_prd' => eppSoT($o['PRD']), ':p_cust' => eppSoT($o['CUST_CODE']),
    ];
    eppTaskExec(
        "UPDATE BCS_S4_DATA SET TOT_ORDER = NVL(TOT_ORDER, 0) + TO_NUMBER(:p_sign) * " . eppItemNumSql(':p_amt') . "
          WHERE FIN_ENTITY = :p_fe AND PRD_CODE = :p_prd AND CUST_CODE = :p_cust",
        $b
    );
}

/** Before deciding a "soposo" task: pending, at the login site, and (to authorize) enough PDC. Stops otherwise. */
function eppSoCheckDecide(string $soNo, string $decision): void
{
    $so = eppSoRow($soNo);
    if (!$so) {
        apiResponse(false, "This sale order no longer exists.", null, 404);
    }
    if ($so['ST'] !== 'T') {
        $what = EPP_SO_STATUS[$so['ST']] ?? $so['ST'];
        apiResponse(false, "This sale order is {$what}, not pending authorization.", null, 409);
    }
    $site = eppSoT($so['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This sale order belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    if ($decision === 'C' && eppSoPdc($site, eppSoT($so['CUST_CODE']), eppSoT($so['ORDER_CAT']), eppSoT($so['ALLOC_FLAG']) ?: 'N')['blocked']) {
        apiResponse(false, "This customer doesn't have enough post-dated cheques (PDC) available, so the order can't be authorized.", null, 400);
    }
}

/**
 * The "soposo" task was decided. Reject ('X'): back to New. Authorize ('C'): Open and confirmed, the S4 order total,
 * and the SO-PO-SO orders. Runs inside the caller's transaction.
 */
function eppSoDecided(string $soNo, string $decision, string $empCode): void
{
    $b = [':p_so' => $soNo];
    if ($decision !== 'C') {
        eppTaskExec("UPDATE BCS_SALES_ORDER SET CONFIRMED = 'N', CONF_DATE = SYSDATE, STATUS = 'N', STATUS_DATE = SYSDATE WHERE SALE_ORDER = :p_so", $b);
        return;
    }
    eppTaskExec("UPDATE BCS_SALES_ORDER SET CONFIRMED = 'Y', CONF_DATE = SYSDATE, STATUS = 'O', STATUS_DATE = SYSDATE WHERE SALE_ORDER = :p_so", $b);
    eppSoS4($soNo, 1);
    eppSoPoChain($soNo, $empCode);
}

/** A new number from utility_proc.get_tranId; throws when there is none (series not set up). */
function eppSoTranId(string $site, string $ref): string
{
    [$year] = eppPoYear();
    $no = eppSoT(multiRec(
        "SELECT utility_proc.get_tranId(:p_s, :p_yr, :p_ref) AS NO FROM DUAL",
        [':p_s' => $site, ':p_yr' => $year, ':p_ref' => $ref]
    )[0]['NO'] ?? '');
    if ($no === '') {
        throw new RuntimeException("utility_proc.get_tranId('{$site}', '{$year}', '{$ref}') returned no number");
    }
    return $no;
}

/**
 * SO-PO-SO (old authSOPOSO): when the customer is mapped (BCS_SO_PO_SO, for this site: the same item series at this
 * site, or another site), the mapped site gets a confirmed purchase order for the ordered items (summed per item,
 * the supplier's price list on the order date, tax by utility_proc.get_tax), and, when the map has a customer, the
 * sale order at its site. Re-authorizing replaces both, keeping their numbers. An order to another site is a branch
 * order (ORDER_MODE B).
 */
function eppSoPoChain(string $soNo, string $empCode): void
{
    $so = eppSoRow($soNo);
    $site = eppSoT($so['SITE_CODE']);
    $map = multiRec(
        "SELECT * FROM (
            SELECT SITE_CODE, SITE_CODE_PO, SUPP_CODE_PO, ORD_TYPE_PO, ITEM_SER_PO, DLV_TERM_PO, SITE_CODE_SO, CUST_CODE_SO,
                   ORD_TYPE_SO, ITEM_SER_SO, ORDER_CAT, CASE WHEN SITE_CODE = SITE_CODE_PO THEN 0 ELSE 1 END AS K
              FROM BCS_SO_PO_SO
             WHERE CUST_CODE = :p_cust AND SITE_CODE = :p_site
               AND (SITE_CODE = SITE_CODE_PO AND ITEM_SER_PO = :p_ser OR SITE_CODE <> SITE_CODE_PO)
             ORDER BY K, ID
         ) WHERE ROWNUM = 1",
        [':p_cust' => eppSoT($so['CUST_CODE']), ':p_site' => $site, ':p_ser' => eppSoT($so['ITEM_SER'])]
    )[0] ?? null;
    if (!$map || eppSoT($map['SITE_CODE_PO']) === '') {
        return;
    }
    $by = eppSoBy($empCode);
    $poSite = eppSoT($map['SITE_CODE_PO']);
    $supp = eppSoT($map['SUPP_CODE_PO']);
    $date = (string)$so['ORD_ISO'];
    if ($poSite !== $site) {
        $b = [':p_so' => $soNo];
        eppTaskExec("UPDATE BCS_SALES_ORDER SET ORDER_MODE = 'B' WHERE SALE_ORDER = :p_so", $b);
    }

    // ---- purchase order at the mapped site
    $suppDet = multiRec("SELECT PRICE_LIST, PRICE_LIST_CLG FROM BCS_SUPPLIER WHERE SUPP_CODE = :p_s", [':p_s' => $supp])[0] ?? [];
    $siteSupp = multiRec(
        "SELECT TAX_CLASS, CR_TERM FROM BCS_SITE_SUPPLIER WHERE SUPP_CODE = :p_s AND SITE_CODE = :p_site",
        [':p_s' => $supp, ':p_site' => $poSite]
    )[0] ?? [];
    $poNo = eppSoT(multiRec("SELECT MAX(PURC_ORDER) AS PO FROM BCS_PURCHASE_ORDER WHERE SALE_ORDER = :p_so", [':p_so' => $soNo])[0]['PO'] ?? '');
    if ($poNo !== '') {
        foreach (["DELETE FROM BCS_TRAN_DECLARATION WHERE TRAN_ID = :p_po", "DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_po",
                  "DELETE FROM BCS_PO_DETAILS WHERE PURC_ORDER = :p_po", "DELETE FROM BCS_PURCHASE_ORDER WHERE PURC_ORDER = :p_po"] as $sql) {
            $db = [':p_po' => $poNo];
            eppTaskExec($sql, $db);
        }
    } else {
        $smpl = multiRec(
            "SELECT PARAM_VALUE FROM BCS_SITE_PARAMS WHERE SITE_CODE = :p_site AND PARAM_NAME = 'SMPL_SER' AND STATUS = 'A'",
            [':p_site' => $poSite]
        )[0]['PARAM_VALUE'] ?? '';
        $ref = in_array(eppSoT($map['ITEM_SER_PO']), array_map('trim', explode(',', (string)$smpl)), true) ? 'PS' : 'PO';
        $poNo = eppSoTranId($poSite, $ref);
    }
    [, $curr, $rt] = eppSoFin($site);
    $dept = eppSoT(multiRec("SELECT DEPT_CODE FROM BCS_EMPLOYEE WHERE EMP_CODE = :p_e", [':p_e' => $empCode])[0]['DEPT_CODE'] ?? '');
    $remarks = mb_substr(eppSoT($so['CUST_NAME']) . ' - ' . $soNo . ' - ' . eppSoT($so['REMARKS']), 0, eppPoSize('BCS_PURCHASE_ORDER', 'REMARKS', 300));
    $pb = [
        ':p_po' => $poNo, ':p_date' => $date, ':p_type' => eppSoT($map['ORD_TYPE_PO']), ':p_supp' => $supp, ':p_site' => $poSite,
        ':p_so' => $soNo, ':p_dept' => $dept, ':p_emp' => $by, ':p_ser' => eppSoT($map['ITEM_SER_PO']),
        ':p_cr' => eppSoT($siteSupp['CR_TERM'] ?? ''), ':p_curr' => $curr, ':p_rt' => $rt ?: '1',
        ':p_dt' => eppSoT($map['DLV_TERM_PO']) ?: null, ':p_pl' => eppSoT($suppDet['PRICE_LIST'] ?? '') ?: null,
        ':p_plc' => eppSoT($suppDet['PRICE_LIST_CLG'] ?? '') ?: null, ':p_rem' => $remarks,
    ];
    eppTaskExec(
        "INSERT INTO BCS_PURCHASE_ORDER (PURC_ORDER, ORD_DATE, PORD_TYPE, SUPP_CODE, SITE_CODE_DLV, SITE_CODE_ORD, SALE_ORDER, SITE_CODE_BILL,
                                         STATUS, STATUS_DATE, DEPT_CODE, EMP_CODE, ITEM_SER, CR_TERM, ORD_AMT, TAX_AMT, TOT_AMT, CURR_CODE,
                                         EXCH_RATE, CONFIRMED, CONF_DATE, DLV_TERM, PRICE_LIST, PRICE_LIST_CLG, REMARKS, CHG_ON, CHG_BY)
         VALUES (:p_po, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_type, :p_supp, :p_site, :p_site, :p_so, :p_site,
                 'O', SYSDATE, :p_dept, :p_emp, :p_ser, :p_cr, 0, 0, 0, :p_curr,
                 " . eppItemNumSql(':p_rt') . ", 'Y', SYSDATE, :p_dt, :p_pl, :p_plc, :p_rem, SYSDATE, :p_emp)",
        $pb
    );
    $decl = [':p_po' => $poNo, ':p_site' => $poSite];
    eppTaskExec(
        "INSERT INTO BCS_TRAN_DECLARATION (TRAN_ID, DESCR, DECL_ID)
         SELECT :p_po, DESCR, ID FROM BCS_SITE_DECLARATION
          WHERE STATUS = 'A' AND DEFAULT_PRINT = 'Y' AND SITE_CODE = :p_site AND TRAN_REF = 'P-ORD'",
        $decl
    );
    $items = multiRec(
        "SELECT ITEM_CODE, TO_CHAR(SUM(QUANTITY)) AS QTY FROM BCS_SO_DETAILS WHERE SALE_ORDER = :p_so GROUP BY ITEM_CODE ORDER BY ITEM_CODE",
        [':p_so' => $soNo]
    ) ?: [];
    $taxClass = eppSoT($siteSupp['TAX_CLASS'] ?? '');
    $rateOn = fn($pl, $item) => $pl === null ? '' : eppPoNumText(multiRec(
        "SELECT TO_CHAR(MAX(A.RATE) KEEP (DENSE_RANK LAST ORDER BY A.SLAB_NO)) AS R
           FROM BCS_PRICE_LIST_DETAILS A JOIN BCS_PRICE_LIST B ON B.PRICE_LIST = A.PRICE_LIST
          WHERE TO_DATE(:p_d, 'YYYY-MM-DD') BETWEEN A.EFF_FROM AND A.EFF_TO AND A.ITEM_CODE = :p_i AND A.PRICE_LIST = :p_pl",
        [':p_d' => $date, ':p_i' => $item, ':p_pl' => $pl]
    )[0]['R'] ?? '');
    $poRow = ['PURC_ORDER' => $poNo, 'ORD_ISO' => $date];
    foreach ($items as $it) {
        $item = eppSoT($it['ITEM_CODE']);
        $qty = eppPoNumText($it['QTY']);
        $si = eppSoSiteItem($poSite, $item);
        $rate = $rateOn($pb[':p_pl'], $item) ?: '0';
        $clg = $rateOn($pb[':p_plc'], $item);
        $env = eppSoT(multiRec(
            "SELECT MIN(TAX_ENV) AS E FROM BCS_TAX_ENV_STATE WHERE TAX_CHAP = :p_c AND TAX_CLASS = :p_cl",
            [':p_c' => $si['taxChap'], ':p_cl' => $taxClass]
        )[0]['E'] ?? '');
        $db = [
            ':p_po' => $poNo, ':p_site' => $poSite, ':p_item' => $item, ':p_qty' => $qty, ':p_unit' => $si['unit'], ':p_rate' => $rate,
            ':p_cls' => $taxClass ?: null, ':p_chap' => $si['taxChap'] ?: null, ':p_env' => $env ?: null,
            ':p_clg' => $clg === '' ? null : $clg, ':o_id' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_PO_DETAILS (PURC_ORDER, SITE_CODE, ITEM_CODE, QUANTITY, UNIT, RATE, TAX_AMT, TOT_AMT, LOC_CODE, DLV_QTY, STATUS,
                                         STATUS_DATE, TAX_CLASS, TAX_CHAP, TAX_ENV, UNIT_RATE, UNIT_STD, RATE_STDUOM, RATE_CLG, STD_RATE)
             VALUES (:p_po, :p_site, :p_item, " . eppItemNumSql(':p_qty') . ", :p_unit, " . eppItemNumSql(':p_rate') . ", 0, 0,
                     (SELECT MAX(L.LOC_CODE_APRV) FROM BCS_SITE_ITEMS L WHERE L.ITEM_CODE = :p_item AND L.SITE_CODE = :p_site),
                     0, 'O', SYSDATE, :p_cls, :p_chap, :p_env, :p_unit, :p_unit, " . eppItemNumSql(':p_rate') . ",
                     " . eppItemNumSql(':p_clg') . ", " . eppItemNumSql(':p_rate') . ")
             RETURNING TO_CHAR(ID) INTO :o_id",
            $db,
            [':o_id']
        );
        $tax = eppPoTax($poRow, $item, $si['taxChap'], $taxClass, $env, $qty, $rate, (string)$db[':o_id'], $empCode);
        if (!$tax) {
            throw new RuntimeException("eppSoPoChain: tax calculation failed for {$item} on {$poNo}");
        }
        $ub = [':p_tax' => $tax['tax'], ':p_tot' => $tax['total'], ':p_id' => (string)$db[':o_id']];
        eppTaskExec("UPDATE BCS_PO_DETAILS SET TAX_AMT = " . eppItemNumSql(':p_tax') . ", TOT_AMT = " . eppItemNumSql(':p_tot') . " WHERE ID = TO_NUMBER(:p_id)", $ub);
    }
    eppPoUpdateTotals($poNo);

    // ---- sale order at the map's site, to its customer
    $cust = eppSoT($map['CUST_CODE_SO']);
    $soSite = eppSoT($map['SITE_CODE_SO']);
    if ($cust === '' || $soSite === '') {
        return;
    }
    $next = eppSoT(multiRec("SELECT MAX(SALE_ORDER) AS SO FROM BCS_SALES_ORDER WHERE PURC_ORDER = :p_po", [':p_po' => $poNo])[0]['SO'] ?? '');
    if ($next !== '') {
        eppSoS4($next, -1);
        foreach (['BCS_SO_ITEMS', 'BCS_SO_DETAILS', 'BCS_SALES_ORDER'] as $t) {
            $db = [':p_so' => $next];
            eppTaskExec("DELETE FROM {$t} WHERE SALE_ORDER = :p_so", $db);
        }
    } else {
        $next = eppSoTranId($soSite, eppSoT($map['ORDER_CAT']));
    }
    $custDet = multiRec("SELECT CR_TERM, STATE_CODE FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => $cust])[0] ?? [];
    $siteCust = multiRec(
        "SELECT PRICE_LIST, PRICE_LIST_CLG, TAX_CLASS FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_c AND SITE_CODE = :p_s",
        [':p_c' => $cust, ':p_s' => $soSite]
    )[0] ?? [];
    $remSo = mb_substr(eppSoT($so['CUST_NAME']) . ' - ' . $poNo . ' - ' . eppSoT($so['REMARKS']), 0, eppSoSize('REMARKS', 100));
    $sb = [
        ':p_so' => $next, ':p_type' => eppSoT($map['ORD_TYPE_SO']), ':p_cat' => eppSoT($map['ORDER_CAT']), ':p_date' => $date,
        ':p_cust' => $cust, ':p_dlv' => eppSoT($so['CUST_CODE_DLV']), ':p_ser' => eppSoT($map['ITEM_SER_SO']), ':p_po' => $poNo,
        ':p_tcls' => eppSoT($siteCust['TAX_CLASS'] ?? '') ?: null, ':p_div' => eppSoT($so['DIVSN']) ?: null,
        ':p_pl' => eppSoT($siteCust['PRICE_LIST'] ?? '') ?: null, ':p_cr' => eppSoT($custDet['CR_TERM'] ?? '') ?: null,
        ':p_site' => $soSite, ':p_curr' => $curr, ':p_rt' => $rt ?: '1', ':p_rem' => $remSo,
        ':p_plc' => eppSoT($siteCust['PRICE_LIST_CLG'] ?? '') ?: null, ':p_by' => $by, ':p_from' => $soNo,
    ];
    eppTaskExec(
        "INSERT INTO BCS_SALES_ORDER (SALE_ORDER, ORDER_TYPE, ORDER_CAT, ORDER_DATE, CUST_CODE, CUST_CODE_DLV, CUST_CODE_BIL, ITEM_SER, CUST_PORD,
                                      PORD_DATE, TAX_CLASS, DIVSN, PRICE_LIST, CR_TERM, SITE_CODE, CONFIRMED, CONF_DATE, CURR_CODE, EXCH_RATE,
                                      REMARKS, DLV_ADD1, DLV_ADD2, DLV_ADD3, DLV_TELE1, DLV_TELE2, DLV_TELE3, DLV_CITY, STATE_CODE_DLV,
                                      COUNT_CODE_DLV, DLV_PIN, DLV_TO, BILL_ADD1, BILL_ADD2, BILL_ADD3, BILL_CITY, BILL_PIN, BILL_TELE1,
                                      BILL_TELE2, BILL_TELE3, BILL_EMAIL, STATUS, STATUS_DATE, ORD_AMT, TAX_AMT, TOT_AMT, PURC_ORDER,
                                      SITE_CODE_SHIP, PRICE_LIST_CLG, ORDER_MODE, CHG_ON, CHG_BY)
         SELECT :p_so, :p_type, :p_cat, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_cust, :p_dlv, :p_cust, :p_ser, :p_po,
                TO_DATE(:p_date, 'YYYY-MM-DD'), :p_tcls, :p_div, :p_pl, :p_cr, :p_site, 'Y', SYSDATE, :p_curr, " . eppItemNumSql(':p_rt') . ",
                :p_rem, O.DLV_ADD1, O.DLV_ADD2, O.DLV_ADD3, O.DLV_TELE1, O.DLV_TELE2, O.DLV_TELE3, O.DLV_CITY, O.STATE_CODE_DLV,
                O.COUNT_CODE_DLV, O.DLV_PIN, O.DLV_TO, O.BILL_ADD1, O.BILL_ADD2, O.BILL_ADD3, O.BILL_CITY, O.BILL_PIN, O.BILL_TELE1,
                O.BILL_TELE2, O.BILL_TELE3, O.BILL_EMAIL, 'O', SYSDATE, 0, 0, 0, :p_po,
                :p_site, :p_plc, 'A', SYSDATE, :p_by
           FROM BCS_SALES_ORDER O WHERE O.SALE_ORDER = :p_from",
        $sb
    );
    $frState = eppSoT(multiRec("SELECT STATE_CODE FROM BCS_SITE WHERE SITE_CODE = :p_s", [':p_s' => $soSite])[0]['STATE_CODE'] ?? '');
    $cls = eppSoT($siteCust['TAX_CLASS'] ?? '');
    foreach ($items as $it) {
        $item = eppSoT($it['ITEM_CODE']);
        $qty = (int)round((float)eppPoNumText($it['QTY']));
        $si = eppSoSiteItem($soSite, $item);
        $env = eppSoT(multiRec(
            "SELECT MAX(B.TAX_ENV) KEEP (DENSE_RANK LAST ORDER BY B.ID) AS E
               FROM BCS_TAX_ENVIRONMENTS A JOIN BCS_TAX_ENV_STATE B ON B.TAX_ENV = A.TAX_ENV
              WHERE B.STATE_CODE_FR = :p_fr AND B.STATE_CODE_TO = :p_to AND B.TAX_CHAP = :p_chap AND B.TAX_CLASS = :p_cls AND A.STATUS = 'A'",
            [':p_fr' => $frState, ':p_to' => eppSoT($custDet['STATE_CODE'] ?? ''), ':p_chap' => $si['taxChap'], ':p_cls' => $cls]
        )[0]['E'] ?? '');
        $db = [
            ':p_so' => $next, ':p_item' => $item, ':p_site' => $soSite, ':p_qty' => eppPoNumText($it['QTY']), ':p_unit' => $si['unit'],
            ':p_cls' => $cls ?: null, ':p_chap' => $si['taxChap'] ?: null, ':p_env' => $env ?: null, ':p_by' => $by, ':o_id' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_SO_DETAILS (SALE_ORDER, ITEM_CODE, SITE_CODE, QUANTITY, UNIT, TAX_CLASS, TAX_CHAP, TAX_ENV, STATUS, STATUS_DATE, CHG_ON, CHG_BY)
             VALUES (:p_so, :p_item, :p_site, " . eppItemNumSql(':p_qty') . ", :p_unit, :p_cls, :p_chap, :p_env, 'O', SYSDATE, SYSDATE, :p_by)
             RETURNING TO_CHAR(ID) INTO :o_id",
            $db,
            [':o_id']
        );
        eppSoWriteSplit($next, $soSite, (string)$db[':o_id'], $item, $si['unit'], '', $qty, 0);
    }
    eppSoS4($next, 1);
}
