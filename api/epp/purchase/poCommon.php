<?php
/*
 * EPP > Purchase > Transaction > Purchase Order (old purchase_order.php / purchase_order_details.php /
 * purchase_order_sv.php).
 *
 *   BCS_PURCHASE_ORDER  the order: PURC_ORDER (utility_proc.get_tranId(site, year, 'PO'), or 'PS' for the
 *                       item series in the site parameter SMPL_SER), ORD_DATE, ITEM_SER, SUPP_CODE, PORD_TYPE,
 *                       CR_TERM (the site supplier's), DLV_TERM, SITE_CODE_ORD / _DLV / _BILL, CURR_CODE,
 *                       EXCH_RATE, PRICE_LIST (the supplier's), ORD_AMT / TAX_AMT / TOT_AMT (from its lines),
 *                       REMARKS, STATUS N new / T sent for authorization / O authorized (open) / C closed,
 *                       CONFIRMED Y/N, CONF_DATE, EMP_CODE_APRV.
 *   BCS_PO_DETAILS      its lines: ITEM_CODE, UNIT, QUANTITY, RATE, TAX_CHAP / TAX_CLASS / TAX_ENV, TAX_AMT,
 *                       TOT_AMT, REQ_DATE (expected), LOC_CODE (the item's approved location), DLV_QTY, STATUS 'O'.
 *                       Tax by utility_proc.get_tax(..., 'P-ORD', ...), which also writes BCS_TAX_TRAN.
 *   BCS_PO_ITEM_SPECS   a line's specifications (the site item's, BCS_SITE_ITEM_SPECS, or typed).
 *   BCS_PO_TERMS        terms (BCS_PURCHASE_TERMS or typed); BCS_TRAN_DECLARATION the site's default
 *                       declarations (BCS_SITE_DECLARATION, P-ORD), added with a new order.
 *
 * Flow, as the old page: save the header, add lines and terms, Send For Authorization (task "purc_order").
 * Authorizing sets it Open and, when the supplier is a sister site (BCS_SO_PO_SO), makes that site's sale
 * order for the ordered items; rejecting sets it back to New. An Open order with no receipt can be
 * re-opened (with a reason).
 *
 * Not carried over from the old page:
 * - an order can only be changed while New; item series and supplier can't change once it has lines;
 * - deleting a line deletes only that line (the old page deleted every line of the item);
 * - specifications are kept per line (the old ones added with a line were never replaced, so editing
 *   them doubled them);
 * - the order date must be in the chosen year; the expected date can't be before it;
 * - the inter-company sale order no longer runs the old S4 adjustment (it never found its row).
 */

require_once __DIR__ . "/../item/itemCommon.php";
require_once __DIR__ . "/../common/eppTaskFlow.php";

/**
 * Runs a PL/SQL block in the open transaction. $out: OUT bind names (read back as text, up to 60 chars).
 * Returns the binds after the call. Throws on an Oracle error. (Same as grn/grnCorrectionCommon.php's
 * eppGrnPlsql, which can't be included here: that file checks GRN correction access when loaded.)
 */
function eppPurPlsql(string $sql, array $binds, array $out = []): array
{
    global $sql___func___con;

    $stmt = oci_parse($sql___func___con, $sql);
    if (!$stmt) {
        throw new RuntimeException(oci_error($sql___func___con)['message'] ?? 'Unable to prepare the call.');
    }
    foreach ($out as $name) {
        $binds[$name] = '';
    }
    foreach (array_keys($binds) as $name) {
        oci_bind_by_name($stmt, $name, $binds[$name], in_array($name, $out, true) ? 60 : -1);
    }
    if (!@oci_execute($stmt, OCI_NO_AUTO_COMMIT)) {
        $error = oci_error($stmt) ?: [];
        oci_free_statement($stmt);
        throw new RuntimeException($error['message'] ?? 'Unable to run the call.', (int)($error['code'] ?? 0));
    }
    oci_free_statement($stmt);
    return $binds;
}

const EPP_PO_PROC = 'purchase_order.php';
const EPP_PO_TASK = 'purc_order';
const EPP_PO_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'O' => 'Authorized',
    'C' => 'Closed',
];

/** 'edit' for users with the screen, 'view' for authorizers of the task; stops otherwise. */
function eppPoAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PO_PROC, 'Purchase Order', EPP_PO_TASK, $needEdit);
}

/** The EPP site chosen for this login; stops when none. */
function eppPoSite(): string
{
    $site = eppTaskSite();
    if ($site === '') {
        apiResponse(false, "Please choose the EPP year and company first.", null, 400);
    }
    return $site;
}

/** The chosen accounting year: [code, from YYYY-MM-DD, to YYYY-MM-DD]. */
function eppPoYear(): array
{
    $c = $_SESSION['epp_context'] ?? [];
    return [trim((string)($c['year'] ?? '')), (string)($c['frDate'] ?? ''), (string)($c['toDate'] ?? '')];
}

function eppPoText($value): string
{
    return trim(preg_replace('/\s+/u', ' ', (string)$value));
}

/** A YYYY-MM-DD date, or ''. */
function eppPoDate($value): string
{
    $v = trim((string)$value);
    $d = DateTime::createFromFormat('!Y-m-d', $v);
    return $d && $d->format('Y-m-d') === $v ? $v : '';
}

/** A number >= 0 (or > 0 when $positive) with up to $dec decimals, as text; '' when not one. */
function eppPoNum($value, int $dec = 3, bool $positive = false): string
{
    $v = trim(str_replace(',', '', (string)$value));
    if (!preg_match('/^\d{1,12}(\.\d{1,' . $dec . '})?$/', $v)) {
        return '';
    }
    if ($positive && (float)$v <= 0) {
        return '';
    }
    return $v;
}

/** Numbers from Oracle as plain text ('' for null). */
function eppPoNumText($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    $s = str_replace(',', '.', (string)$v);
    if ($s[0] === '.') {
        $s = '0' . $s;
    } elseif (str_starts_with($s, '-.')) {
        $s = '-0' . substr($s, 1);
    }
    return $s;
}

/** Column sizes of the order's text columns: {TABLE: {COLUMN: length}}. */
function eppPoSizes(): array
{
    static $sizes = null;
    if ($sizes !== null) {
        return $sizes;
    }
    $sizes = [];
    foreach (multiRec(
        "SELECT TABLE_NAME, COLUMN_NAME, CHAR_LENGTH FROM ALL_TAB_COLUMNS
          WHERE OWNER = SYS_CONTEXT('USERENV', 'CURRENT_SCHEMA') AND TABLE_NAME IN ('BCS_PURCHASE_ORDER', 'BCS_PO_TERMS', 'BCS_PO_ITEM_SPECS', 'BCS_PO_AMND', 'BCS_PO_RECEIPT', 'BCS_PO_RECEIPT_DETAILS')
            AND DATA_TYPE IN ('VARCHAR2', 'CHAR', 'NVARCHAR2')"
    ) ?: [] as $c) {
        $sizes[$c['TABLE_NAME']][$c['COLUMN_NAME']] = (int)$c['CHAR_LENGTH'];
    }
    return $sizes;
}

function eppPoSize(string $table, string $column, int $fallback): int
{
    $n = eppPoSizes()[$table][$column] ?? 0;
    return $n > 0 ? $n : $fallback;
}

/* ---------------------------------------------------------------- pickers */

/** Purchasable item series of the site: [{value, label}]. */
function eppPoItemSeries(string $site): array
{
    return eppPoOptions(
        "SELECT B.ITEM_SER AS V, B.ITEM_SER || ' - ' || A.DESCR AS D
           FROM BCS_ITEMSER A JOIN BCS_SITE_ITEMSER B ON B.ITEM_SER = A.ITEM_SER
          WHERE A.STATUS = 'A' AND B.SITE_CODE = :p_site AND B.PURCHASABLE = 'Y'
          ORDER BY 1",
        [':p_site' => $site]
    );
}

/** The site's active, not black-listed suppliers: [{value, label}]. */
function eppPoSuppliers(string $site): array
{
    return eppPoOptions(
        "SELECT S.SUPP_CODE AS V, S.SUPP_CODE || ' - ' || S.SUPP_NAME || NVL2(S.CITY, ' (' || S.CITY || ')', '') AS D
           FROM BCS_SUPPLIER S JOIN BCS_SITE_SUPPLIER SS ON SS.SUPP_CODE = S.SUPP_CODE
          WHERE S.STATUS = 'A' AND NVL(S.BLACK_LIST, 'N') = 'N' AND SS.SITE_CODE = :p_site
          ORDER BY 2",
        [':p_site' => $site]
    );
}

/** Order types of the item series at the site (accounting set-up for receipts): [{value, label}]. */
function eppPoOrderTypes(string $site, string $itemSer): array
{
    if ($itemSer === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT DISTINCT A.ORD_TYPE AS V, A.ORD_TYPE || ' - ' || P.PORD_DESC AS D
           FROM BCS_ACCT_INST A JOIN BCS_PORD_TYPES P ON P.PORD_CODE = A.ORD_TYPE
          WHERE A.SITE_CODE = :p_site AND A.ITEM_SER = :p_ser AND A.TRAN_REF = 'P-RCP'
          ORDER BY 1",
        [':p_site' => $site, ':p_ser' => $itemSer]
    );
}

/** Sites of the company: [{value, label}]. */
function eppPoSites(string $site): array
{
    return eppPoOptions(
        "SELECT S.SITE_CODE AS V, S.SITE_CODE || ' - ' || NVL(S.SH_DESCR, S.DESCR) AS D
           FROM BCS_SITE S
          WHERE S.STATUS = 'A' AND S.FIN_ENTITY = (SELECT X.FIN_ENTITY FROM BCS_SITE X WHERE X.SITE_CODE = :p_site)
          ORDER BY 1",
        [':p_site' => $site]
    );
}

function eppPoDlvTerms(): array
{
    return eppPoOptions("SELECT DLV_TERM AS V, DLV_TERM || ' - ' || DESCR AS D FROM BCS_DELIVERY_TERMS WHERE STATUS = 'A' ORDER BY 1");
}

function eppPoCurrencies(): array
{
    return eppPoOptions("SELECT CURR_CODE AS V, CURR_CODE || ' - ' || DESCR AS D FROM BCS_CURRENCY WHERE STATUS = 'A' ORDER BY 1");
}

function eppPoTaxChaps(): array
{
    return eppPoOptions("SELECT TAX_CHAP AS V, TAX_CHAP || ' - ' || DESCR AS D FROM BCS_TAXCHAP WHERE STATUS = 'A' ORDER BY 1");
}

function eppPoTaxClasses(): array
{
    return eppPoOptions("SELECT TAX_CLASS AS V, TAX_CLASS || ' - ' || SH_DESCR AS D FROM BCS_TAXCLASS WHERE STATUS = 'A' ORDER BY 1");
}

/** Active tax environments (all, or those set up for a tax chapter + class): [{value, label}]. */
function eppPoTaxEnvs(string $chap = '', string $class = '', bool $filtered = false): array
{
    if (!$filtered) {
        return eppPoOptions("SELECT TAX_ENV AS V, TAX_ENV || ' - ' || DESCR AS D FROM BCS_TAX_ENVIRONMENTS WHERE STATUS = 'A' ORDER BY 1");
    }
    return eppPoOptions(
        "SELECT DISTINCT E.TAX_ENV AS V, E.TAX_ENV || ' - ' || E.DESCR AS D
           FROM BCS_TAX_ENVIRONMENTS E JOIN BCS_TAX_ENV_STATE S ON S.TAX_ENV = E.TAX_ENV
          WHERE S.TAX_CHAP = NVL(:p_chap, S.TAX_CHAP) AND S.TAX_CLASS = NVL(:p_class, S.TAX_CLASS) AND E.STATUS = 'A'
          ORDER BY 1",
        [':p_chap' => $chap === '' ? null : $chap, ':p_class' => $class === '' ? null : $class]
    );
}

/** Purchase terms to pick from: [{value, label}]. */
function eppPoTermOptions(): array
{
    return eppPoOptions("SELECT TERM_CODE AS V, DESCR AS D FROM BCS_PURCHASE_TERMS WHERE STATUS = 'A' ORDER BY 1");
}

/** [{value, label}] from a V / D query. */
function eppPoOptions(string $sql, array $binds = []): array
{
    return array_map(fn($r) => ['value' => trim((string)$r['V']), 'label' => trim((string)$r['D'])], multiRec($sql, $binds) ?: []);
}

/** The site's orders of the year for the picker, latest first: [{value, label}]. */
function eppPoList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT P.PURC_ORDER AS V, P.PURC_ORDER || ' - ' || S.SUPP_NAME AS D
           FROM BCS_PURCHASE_ORDER P JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.SITE_CODE_ORD = :p_site AND P.ORD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY P.PURC_ORDER DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
}

/** The site's orders of one month (the old list): [{poNo, date, supplier, itemSer, amount, taxAmt, total, status, statusText}]. */
function eppPoMonth(string $site, string $month): array
{
    return array_map(fn($r) => [
        'poNo'       => trim((string)$r['PURC_ORDER']),
        'date'       => (string)$r['DT'],
        'supplier'   => trim((string)$r['SUPP_NAME']) . ' (' . trim((string)$r['SUPP_CODE']) . ')',
        'itemSer'    => trim((string)$r['ITEM_SER']),
        'amount'     => eppPoNumText($r['ORD_AMT']),
        'taxAmt'     => eppPoNumText($r['TAX_AMT']),
        'total'      => eppPoNumText($r['TOT_AMT']),
        'status'     => trim((string)$r['ST']),
        'statusText' => EPP_PO_STATUS[trim((string)$r['ST'])] ?? trim((string)$r['ST']),
    ], multiRec(
        "SELECT P.PURC_ORDER, TO_CHAR(P.ORD_DATE, 'YYYY-MM-DD') AS DT, P.SUPP_CODE, S.SUPP_NAME, P.ITEM_SER,
                TO_CHAR(NVL(P.ORD_AMT, 0)) AS ORD_AMT, TO_CHAR(NVL(P.TAX_AMT, 0)) AS TAX_AMT, TO_CHAR(NVL(P.TOT_AMT, 0)) AS TOT_AMT,
                NVL(TRIM(P.STATUS), 'N') AS ST
           FROM BCS_PURCHASE_ORDER P JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.SITE_CODE_ORD = :p_site AND TRUNC(P.ORD_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')
          ORDER BY P.ORD_DATE DESC, P.PURC_ORDER DESC",
        [':p_site' => $site, ':p_mon' => $month]
    ) ?: []);
}

/* ---------------------------------------------------------------- supplier / item defaults */

/**
 * What choosing a supplier fills in: {crTerm, crTermText, currency, exchRate, priceList, priceListText, taxClass}.
 * Currency: the supplier's, else the company's.
 */
function eppPoSupplierInfo(string $site, string $suppCode): array
{
    $r = multiRec(
        "SELECT S.CURR_CODE, S.PRICE_LIST, SS.CR_TERM, SS.TAX_CLASS,
                (SELECT MAX(C.SH_DESCR) FROM BCS_CREDIT_TERMS C WHERE C.CR_TERM = SS.CR_TERM AND C.STATUS = 'A') AS CR_DESC,
                (SELECT MAX(N.PLST_DESC) FROM BCS_PRICE_LIST L JOIN BCS_PLIST_NAMES N ON N.PLST_CODE = L.PRICE_LIST
                  WHERE L.PRICE_LIST = S.PRICE_LIST AND L.STATUS = 'A' AND L.CONFIRM = 'Y') AS PL_DESC,
                (SELECT F.CURR_CODE FROM BCS_SITE X JOIN BCS_FINENT F ON F.FIN_ENTITY = X.FIN_ENTITY WHERE X.SITE_CODE = :p_site) AS FIN_CURR
           FROM BCS_SUPPLIER S JOIN BCS_SITE_SUPPLIER SS ON SS.SUPP_CODE = S.SUPP_CODE AND SS.SITE_CODE = :p_site2
          WHERE S.SUPP_CODE = :p_supp",
        [':p_site' => $site, ':p_site2' => $site, ':p_supp' => $suppCode]
    )[0] ?? null;
    if (!$r) {
        return ['crTerm' => '', 'crTermText' => '', 'currency' => '', 'exchRate' => '', 'priceList' => '', 'priceListText' => '', 'taxClass' => ''];
    }
    $curr = trim((string)$r['CURR_CODE']) ?: trim((string)$r['FIN_CURR']);
    $cr = trim((string)$r['CR_TERM']);
    $crDesc = trim((string)$r['CR_DESC']);
    $pl = trim((string)$r['PRICE_LIST']);
    return [
        'crTerm'        => $crDesc !== '' ? $cr : '',
        'crTermText'    => $crDesc !== '' ? "{$cr} - {$crDesc}" : '',
        'currency'      => $curr,
        'exchRate'      => eppPoExchRate($curr),
        'priceList'     => $pl,
        'priceListText' => $pl !== '' && trim((string)$r['PL_DESC']) !== '' ? $pl . ' - ' . trim((string)$r['PL_DESC']) : $pl,
        'taxClass'      => trim((string)$r['TAX_CLASS']),
    ];
}

/** The currency's standard exchange rate ('' when not found). */
function eppPoExchRate(string $curr): string
{
    if ($curr === '') {
        return '';
    }
    $r = multiRec("SELECT TO_CHAR(STD_EXCHRT) AS R FROM BCS_CURRENCY WHERE CURR_CODE = :p_c", [':p_c' => $curr]);
    return eppPoNumText($r[0]['R'] ?? '');
}

/** Items that can be added to the order (site items of its series, not on it yet): [{value, label}]. */
function eppPoItemOptions(array $po): array
{
    return eppPoOptions(
        "SELECT DISTINCT A.ITEM_CODE AS V, A.ITEM_CODE || ' - ' || B.DESCR AS D
           FROM BCS_SITE_ITEMS A JOIN BCS_ITEM B ON B.ITEM_CODE = A.ITEM_CODE
          WHERE A.STATUS = 'A' AND B.STATUS = 'A' AND NVL(A.ACTIVE, 'Y') = 'Y' AND NVL(B.STOP_BUSINESS, 'N') = 'N'
            AND A.SITE_CODE = :p_site AND A.ITEM_SER = :p_ser
            AND A.ITEM_CODE NOT IN (SELECT X.ITEM_CODE FROM BCS_PO_DETAILS X WHERE X.PURC_ORDER = :p_po)
          ORDER BY 2",
        [':p_site' => trim((string)$po['SITE_CODE_ORD']), ':p_ser' => trim((string)$po['ITEM_SER']), ':p_po' => trim((string)$po['PURC_ORDER'])]
    );
}

/**
 * An item's defaults on the order: {unit, rate (supplier's price list on the order date), taxChap, taxClass,
 * taxEnv (first set up for them), taxEnvs}.
 */
function eppPoItemDefaults(array $po, string $itemCode): array
{
    $site = trim((string)$po['SITE_CODE_ORD']);
    $r = multiRec(
        "SELECT B.UNIT, NVL(B.TAX_CHAP, A.TAX_CHAP) AS TAX_CHAP,
                (SELECT SS.TAX_CLASS FROM BCS_SITE_SUPPLIER SS WHERE SS.SUPP_CODE = :p_supp AND SS.SITE_CODE = :p_site) AS TAX_CLASS,
                (SELECT TO_CHAR(MAX(D.RATE) KEEP (DENSE_RANK LAST ORDER BY D.SLAB_NO))
                   FROM BCS_PRICE_LIST_DETAILS D JOIN BCS_SUPPLIER S ON S.PRICE_LIST = D.PRICE_LIST
                  WHERE S.SUPP_CODE = :p_supp2 AND D.ITEM_CODE = A.ITEM_CODE
                    AND TO_DATE(:p_date, 'YYYY-MM-DD') BETWEEN D.EFF_FROM AND D.EFF_TO) AS RATE
           FROM BCS_ITEM A JOIN BCS_SITE_ITEMS B ON B.ITEM_CODE = A.ITEM_CODE AND B.SITE_CODE = :p_site2
          WHERE A.ITEM_CODE = :p_item",
        [
            ':p_supp' => trim((string)$po['SUPP_CODE']), ':p_site' => $site, ':p_supp2' => trim((string)$po['SUPP_CODE']),
            ':p_date' => (string)$po['ORD_ISO'], ':p_site2' => $site, ':p_item' => $itemCode,
        ]
    )[0] ?? [];
    $chap = trim((string)($r['TAX_CHAP'] ?? ''));
    $class = trim((string)($r['TAX_CLASS'] ?? ''));
    $env = $chap !== '' && $class !== '' ? (multiRec(
        "SELECT MIN(TAX_ENV) AS E FROM BCS_TAX_ENV_STATE WHERE TAX_CHAP = :p_chap AND TAX_CLASS = :p_class",
        [':p_chap' => $chap, ':p_class' => $class]
    )[0]['E'] ?? '') : '';
    return [
        'unit'     => trim((string)($r['UNIT'] ?? '')),
        'rate'     => eppPoNumText($r['RATE'] ?? ''),
        'taxChap'  => $chap,
        'taxClass' => $class,
        'taxEnv'   => trim((string)$env),
        'taxEnvs'  => eppPoTaxEnvs($chap, $class, true),
    ];
}

/* ---------------------------------------------------------------- the order */

/** The order's header row, or null. */
function eppPoRow(string $poNo): ?array
{
    if ($poNo === '') {
        return null;
    }
    $rows = multiRec(
        "SELECT P.PURC_ORDER, P.SITE_CODE_ORD, P.ITEM_SER, P.SUPP_CODE, P.PORD_TYPE, P.CR_TERM, P.DLV_TERM, P.SITE_CODE_DLV,
                P.SITE_CODE_BILL, P.CURR_CODE, TO_CHAR(P.EXCH_RATE) AS EXCH_RATE, P.PRICE_LIST, P.REMARKS,
                TO_CHAR(NVL(P.ORD_AMT, 0)) AS ORD_AMT, TO_CHAR(NVL(P.TAX_AMT, 0)) AS TAX_AMT, TO_CHAR(NVL(P.TOT_AMT, 0)) AS TOT_AMT,
                NVL(TRIM(P.STATUS), 'N') AS STATUS, TO_CHAR(P.ORD_DATE, 'YYYY-MM-DD') AS ORD_ISO, TO_CHAR(P.ORD_DATE, 'DD-Mon-YYYY') AS ORD_TXT,
                S.SUPP_NAME, NVL(GET_EMP_NAME(P.EMP_CODE), P.EMP_CODE) AS EMP_NAME,
                (SELECT MAX(C.SH_DESCR) FROM BCS_CREDIT_TERMS C WHERE C.CR_TERM = P.CR_TERM) AS CR_DESC,
                (SELECT MAX(N.PLST_DESC) FROM BCS_PLIST_NAMES N WHERE N.PLST_CODE = P.PRICE_LIST) AS PL_DESC,
                (SELECT MAX(O.SALE_ORDER || ' (' || O.SITE_CODE || ')') FROM BCS_SALES_ORDER O WHERE O.PURC_ORDER = P.PURC_ORDER) AS SALE_ORDER,
                (SELECT COUNT(*) FROM BCS_PO_RECEIPT R WHERE R.PURC_ORDER = P.PURC_ORDER) AS RCPT
           FROM BCS_PURCHASE_ORDER P LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
          WHERE P.PURC_ORDER = :p_po",
        [':p_po' => $poNo]
    );
    return $rows[0] ?? null;
}

/** The order of the request at the login site and New (editable); stops otherwise. */
function eppPoEditable(string $poNo, string $site): array
{
    $po = eppPoRow($poNo);
    if (!$po || trim((string)$po['SITE_CODE_ORD']) !== $site) {
        apiResponse(false, "This purchase order wasn't found for the chosen company.", null, 404);
    }
    if ($po['STATUS'] !== 'N') {
        $what = EPP_PO_STATUS[$po['STATUS']] ?? $po['STATUS'];
        apiResponse(false, "This purchase order is {$what} and can't be changed.", null, 409);
    }
    return $po;
}

/** Locks the order's row for the rest of the transaction. */
function eppPoLock(string $poNo): void
{
    $b = [':p_po' => $poNo];
    eppTaskExec("UPDATE BCS_PURCHASE_ORDER SET PURC_ORDER = PURC_ORDER WHERE PURC_ORDER = :p_po", $b);
}

/** The order's lines: [...]. */
function eppPoLines(string $poNo, string $site): array
{
    return array_map(fn($r) => [
        'id'        => (string)$r['ID'],
        'itemCode'  => trim((string)$r['ITEM_CODE']),
        'descr'     => trim((string)$r['DESCR']),
        'unit'      => trim((string)$r['UNIT']),
        'quantity'  => eppPoNumText($r['QUANTITY']),
        'rate'      => eppPoNumText($r['RATE']),
        'amount'    => eppPoNumText($r['AMT']),
        'taxAmt'    => eppPoNumText($r['TAX_AMT']),
        'total'     => eppPoNumText($r['TOT_AMT']),
        'taxChap'   => trim((string)$r['TAX_CHAP']),
        'taxClass'  => trim((string)$r['TAX_CLASS']),
        'taxEnv'    => trim((string)$r['TAX_ENV']),
        'reqDate'   => (string)$r['REQ_ISO'],
        'dlvQty'    => eppPoNumText($r['DLV_QTY']),
        'hasSpecs'  => (int)$r['SPECS'] > 0,
        'specCount' => (int)$r['SPEC_N'],
    ], multiRec(
        "SELECT D.ID, D.ITEM_CODE, B.DESCR, D.UNIT, TO_CHAR(D.QUANTITY) AS QUANTITY, TO_CHAR(D.RATE) AS RATE,
                TO_CHAR(ROUND(NVL(D.QUANTITY, 0) * NVL(D.RATE, 0), 2)) AS AMT, TO_CHAR(NVL(D.TAX_AMT, 0)) AS TAX_AMT,
                TO_CHAR(NVL(D.TOT_AMT, 0)) AS TOT_AMT, D.TAX_CHAP, D.TAX_CLASS, D.TAX_ENV, TO_CHAR(D.REQ_DATE, 'YYYY-MM-DD') AS REQ_ISO,
                TO_CHAR(NVL(D.DLV_QTY, 0)) AS DLV_QTY,
                (SELECT COUNT(*) FROM BCS_SITE_ITEM_SPECS SP WHERE SP.ITEM_CODE = D.ITEM_CODE AND SP.SITE_CODE = :p_site) AS SPECS,
                (SELECT COUNT(*) FROM BCS_PO_ITEM_SPECS PS
                  WHERE PS.PURC_ORDER = D.PURC_ORDER AND PS.ITEM_CODE = D.ITEM_CODE AND NVL(PS.DET_ID, D.ID) = D.ID) AS SPEC_N
           FROM BCS_PO_DETAILS D JOIN BCS_ITEM B ON B.ITEM_CODE = D.ITEM_CODE
          WHERE D.PURC_ORDER = :p_po
          ORDER BY D.ID",
        [':p_po' => $poNo, ':p_site' => $site]
    ) ?: []);
}

/** Declarations (fixed) then the order's terms: [{id ('' for a declaration), code, descr}]. */
function eppPoTerms(string $poNo): array
{
    $decl = array_map(fn($r) => ['id' => '', 'code' => '', 'descr' => trim((string)$r['DESCR']), 'fixed' => true], multiRec(
        "SELECT DESCR FROM BCS_TRAN_DECLARATION WHERE TRAN_ID = :p_po ORDER BY DECL_ID",
        [':p_po' => $poNo]
    ) ?: []);
    $terms = array_map(fn($r) => ['id' => (string)$r['ID'], 'code' => trim((string)$r['TERM_CODE']), 'descr' => trim((string)$r['DESCR']), 'fixed' => false], multiRec(
        "SELECT ID, TERM_CODE, DESCR FROM BCS_PO_TERMS WHERE PURC_ORDER = :p_po ORDER BY ID",
        [':p_po' => $poNo]
    ) ?: []);
    return array_merge($decl, $terms);
}

/** The whole order for the page: {po, lines, terms}. */
function eppPoLoad(string $poNo): ?array
{
    $p = eppPoRow($poNo);
    if (!$p) {
        return null;
    }
    $site = trim((string)$p['SITE_CODE_ORD']);
    $cr = trim((string)$p['CR_TERM']);
    $pl = trim((string)$p['PRICE_LIST']);
    return [
        'po' => [
            'poNo'          => trim((string)$p['PURC_ORDER']),
            'site'          => $site,
            'ordDate'       => (string)$p['ORD_ISO'],
            'itemSer'       => trim((string)$p['ITEM_SER']),
            'suppCode'      => trim((string)$p['SUPP_CODE']),
            'suppName'      => trim((string)$p['SUPP_NAME']),
            'ordType'       => trim((string)$p['PORD_TYPE']),
            'crTerm'        => $cr,
            'crTermText'    => $cr !== '' ? trim($cr . ' - ' . trim((string)$p['CR_DESC']), ' -') : '',
            'dlvTerm'       => trim((string)$p['DLV_TERM']),
            'siteDlv'       => trim((string)$p['SITE_CODE_DLV']),
            'siteBill'      => trim((string)$p['SITE_CODE_BILL']),
            'currency'      => trim((string)$p['CURR_CODE']),
            'exchRate'      => eppPoNumText($p['EXCH_RATE']),
            'priceList'     => $pl,
            'priceListText' => $pl !== '' ? trim($pl . ' - ' . trim((string)$p['PL_DESC']), ' -') : '',
            'remarks'       => trim((string)$p['REMARKS']),
            'amount'        => eppPoNumText($p['ORD_AMT']),
            'taxAmt'        => eppPoNumText($p['TAX_AMT']),
            'total'         => eppPoNumText($p['TOT_AMT']),
            'createdBy'     => trim((string)$p['EMP_NAME']),
            'saleOrder'     => trim((string)$p['SALE_ORDER']),
            'status'        => $p['STATUS'],
            'statusText'    => EPP_PO_STATUS[$p['STATUS']] ?? $p['STATUS'],
            'canReopen'     => $p['STATUS'] === 'O' && (int)$p['RCPT'] === 0,
        ],
        'lines' => eppPoLines($poNo, $site),
        'terms' => eppPoTerms($poNo),
    ];
}

/** Puts the order's totals back in step with its lines (old updateTotal). */
function eppPoUpdateTotals(string $poNo): void
{
    $b = [':p_po' => $poNo];
    eppTaskExec(
        "UPDATE BCS_PURCHASE_ORDER P
            SET (ORD_AMT, TAX_AMT, TOT_AMT) = (
                SELECT NVL(SUM(D.TOT_AMT), 0) - NVL(SUM(D.TAX_AMT), 0), NVL(SUM(D.TAX_AMT), 0), NVL(SUM(D.TOT_AMT), 0)
                  FROM BCS_PO_DETAILS D WHERE D.PURC_ORDER = P.PURC_ORDER)
          WHERE P.PURC_ORDER = :p_po",
        $b
    );
}

/**
 * utility_proc.get_tax for a line ($ref: 'P-ORD', or 'P-AMD' for an amendment line, whose $po is
 * ['PURC_ORDER' => amendment no, 'ORD_ISO' => its date]): {tax, total, amount} as text, or null when it fails (res -1).
 * $lineId: the line the tax rows (BCS_TAX_TRAN) are written for; '' to only work it out.
 */
function eppPoTax(array $po, string $itemCode, string $chap, string $class, string $env, string $qty, string $rate, string $lineId, string $empCode, string $ref = 'P-ORD'): ?array
{
    $num = fn($b) => eppItemNumSql($b);
    $res = eppPurPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax(:p_po, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_item, :p_ref, :p_chap, :p_class, :p_env,
                                {$num(':p_qty')}, {$num(':p_rate')}, NULL, :p_user, :p_line,
                                vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
           :o_amt := TO_CHAR(vamt, 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [
            ':p_po' => trim((string)$po['PURC_ORDER']), ':p_date' => (string)$po['ORD_ISO'], ':p_item' => $itemCode, ':p_ref' => $ref,
            ':p_chap' => $chap === '' ? null : $chap, ':p_class' => $class === '' ? null : $class,
            ':p_env' => $env === '' ? null : $env, ':p_qty' => $qty, ':p_rate' => $rate,
            ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_line' => $lineId === '' ? null : $lineId,
        ],
        [':o_ret', ':o_tax', ':o_amt']
    );
    if ((string)$res[':o_ret'] === '-1') {
        return null;
    }
    $tax = eppPoNumText($res[':o_tax']) ?: '0';
    $amount = round((float)$qty * (float)$rate, 2);
    $total = eppPoNumText($res[':o_amt']);
    if ($total === '') {
        $total = (string)round($amount + (float)$tax, 2);
    }
    return ['tax' => $tax, 'total' => $total, 'amount' => (string)$amount];
}

/** Adds the site item's printed specifications to a new line. */
function eppPoAddDefaultSpecs(string $poNo, string $itemCode, string $lineId, string $site): void
{
    $b = [':p_po' => $poNo, ':p_item' => $itemCode, ':p_line' => $lineId, ':p_site' => $site];
    eppTaskExec(
        "INSERT INTO BCS_PO_ITEM_SPECS (PURC_ORDER, ITEM_CODE, DET_ID, SPECS_ID, SPECS)
         SELECT :p_po, :p_item, TO_NUMBER(:p_line), SP.ID, TRIM(SP.SPECS)
           FROM BCS_SITE_ITEM_SPECS SP
          WHERE SP.ITEM_CODE = :p_item AND SP.SITE_CODE = :p_site AND SP.PRINT = 'Y'",
        $b
    );
}

/* ---------------------------------------------------------------- authorization */

/** Before deciding a "purc_order" task: the order must be pending and at the login site. Stops otherwise. */
function eppPoCheckDecide(string $poNo): void
{
    $po = eppPoRow($poNo);
    if (!$po) {
        apiResponse(false, "This purchase order no longer exists.", null, 404);
    }
    if ($po['STATUS'] !== 'T') {
        $what = EPP_PO_STATUS[$po['STATUS']] ?? $po['STATUS'];
        apiResponse(false, "This purchase order is {$what}, not pending authorization.", null, 409);
    }
    $site = trim((string)$po['SITE_CODE_ORD']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This purchase order belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
}

/**
 * The "purc_order" task was decided. Reject ('X'): back to New. Authorize ('C'): Open and confirmed, and
 * the sister site's sale order made (again) when the supplier is one. Runs inside the caller's transaction.
 */
function eppPoDecided(string $poNo, string $decision, string $empCode): void
{
    $po = eppPoRow($poNo);
    if (!$po) {
        return;
    }
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);
    $b = [':p_po' => $poNo];
    if ($decision !== 'C') {
        eppTaskExec("UPDATE BCS_PURCHASE_ORDER SET STATUS = 'N', STATUS_DATE = SYSDATE WHERE PURC_ORDER = :p_po", $b);
        return;
    }
    $b[':p_by'] = $by;
    eppTaskExec(
        "UPDATE BCS_PURCHASE_ORDER SET STATUS = 'O', STATUS_DATE = SYSDATE, CONFIRMED = 'Y', CONF_DATE = SYSDATE, EMP_CODE_APRV = :p_by
          WHERE PURC_ORDER = :p_po",
        $b
    );
    eppPoSisterSaleOrder($po, $empCode);
}

/**
 * PO to SO (old purchase_order_sv.php auth): when the supplier is mapped to a sister site (BCS_SO_PO_SO,
 * no customer, for this site), that site gets a confirmed sale order for the ordered items (quantities
 * summed per item). A re-authorized order replaces its earlier sale order, keeping the number.
 */
function eppPoSisterSaleOrder(array $po, string $empCode): void
{
    $poNo = trim((string)$po['PURC_ORDER']);
    $site = trim((string)$po['SITE_CODE_ORD']);
    $map = multiRec(
        "SELECT SITE_CODE_SO, CUST_CODE_SO, ORD_TYPE_SO, ITEM_SER_SO, ORDER_CAT
           FROM BCS_SO_PO_SO WHERE CUST_CODE IS NULL AND SUPP_CODE_PO = :p_supp AND SITE_CODE = :p_site",
        [':p_supp' => trim((string)$po['SUPP_CODE']), ':p_site' => $site]
    )[0] ?? null;
    if (!$map || trim((string)$map['SITE_CODE_SO']) === '') {
        return;
    }
    $soSite = trim((string)$map['SITE_CODE_SO']);
    $cust = trim((string)$map['CUST_CODE_SO']);
    $by = mb_substr(mb_strtoupper($empCode), 0, 10);

    $custDet = multiRec("SELECT CR_TERM, STATE_CODE FROM BCS_CUSTOMER WHERE CUST_CODE = :p_c", [':p_c' => $cust])[0] ?? [];
    $siteCust = multiRec(
        "SELECT PRICE_LIST, PRICE_LIST_CLG, TAX_CLASS FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_c AND SITE_CODE = :p_s",
        [':p_c' => $cust, ':p_s' => $soSite]
    )[0] ?? [];
    $frState = trim((string)(multiRec("SELECT STATE_CODE FROM BCS_SITE WHERE SITE_CODE = :p_s", [':p_s' => $soSite])[0]['STATE_CODE'] ?? ''));
    $curr = multiRec(
        "SELECT F.CURR_CODE, TO_CHAR(C.STD_EXCHRT) AS RT
           FROM BCS_SITE X JOIN BCS_FINENT F ON F.FIN_ENTITY = X.FIN_ENTITY LEFT JOIN BCS_CURRENCY C ON C.CURR_CODE = F.CURR_CODE
          WHERE X.SITE_CODE = :p_s",
        [':p_s' => $site]
    )[0] ?? [];

    $old = trim((string)(multiRec("SELECT MAX(SALE_ORDER) AS SO FROM BCS_SALES_ORDER WHERE PURC_ORDER = :p_po", [':p_po' => $poNo])[0]['SO'] ?? ''));
    if ($old !== '') {
        $soNo = $old;
        foreach (['BCS_SO_ITEMS', 'BCS_SO_DETAILS', 'BCS_SALES_ORDER'] as $t) {
            $db = [':p_so' => $old];
            eppTaskExec("DELETE FROM {$t} WHERE SALE_ORDER = :p_so", $db);
        }
    } else {
        [$year] = eppPoYear();
        $soNo = trim((string)(multiRec(
            "SELECT utility_proc.get_tranId(:p_s, :p_yr, :p_cat) AS SO FROM DUAL",
            [':p_s' => $soSite, ':p_yr' => $year, ':p_cat' => trim((string)$map['ORDER_CAT'])]
        )[0]['SO'] ?? ''));
        if ($soNo === '') {
            throw new RuntimeException("utility_proc.get_tranId('{$soSite}', '{$year}', '{$map['ORDER_CAT']}') returned no sale order number");
        }
    }

    $addr = multiRec(
        "SELECT ADDR1, ADDR2, ADDR3, CITY, STATE_CODE, PIN, TELE1, TELE2, TELE3, COUNT_CODE
           FROM BCS_CUSTOMER_ADDR WHERE CUST_CODE = :p_c AND BILL_ADDR_FLAG = 'Y' AND ROWNUM = 1",
        [':p_c' => $cust]
    )[0] ?? [];
    $sb = [
        ':p_so' => $soNo, ':p_type' => trim((string)$map['ORD_TYPE_SO']), ':p_cat' => trim((string)$map['ORDER_CAT']),
        ':p_date' => (string)$po['ORD_ISO'], ':p_cust' => $cust, ':p_ser' => trim((string)$map['ITEM_SER_SO']), ':p_po' => $poNo,
        ':p_tcls' => (string)($siteCust['TAX_CLASS'] ?? ''), ':p_pl' => (string)($siteCust['PRICE_LIST'] ?? ''),
        ':p_cr' => (string)($custDet['CR_TERM'] ?? ''), ':p_site' => $soSite, ':p_curr' => (string)($curr['CURR_CODE'] ?? ''),
        ':p_rt' => eppPoNumText($curr['RT'] ?? ''), ':p_a1' => $addr['ADDR1'] ?? null, ':p_a2' => $addr['ADDR2'] ?? null,
        ':p_a3' => $addr['ADDR3'] ?? null, ':p_t1' => $addr['TELE1'] ?? null, ':p_t2' => $addr['TELE2'] ?? null,
        ':p_t3' => $addr['TELE3'] ?? null, ':p_city' => $addr['CITY'] ?? null, ':p_st' => $addr['STATE_CODE'] ?? null,
        ':p_cn' => $addr['COUNT_CODE'] ?? null, ':p_pin' => $addr['PIN'] ?? null,
        ':p_plc' => (string)($siteCust['PRICE_LIST_CLG'] ?? ''), ':p_by' => $by,
    ];
    eppTaskExec(
        "INSERT INTO BCS_SALES_ORDER (SALE_ORDER, ORDER_TYPE, ORDER_CAT, ORDER_DATE, CUST_CODE, CUST_CODE_DLV, CUST_CODE_BIL, ITEM_SER,
                                      CUST_PORD, PORD_DATE, TAX_CLASS, PRICE_LIST, CR_TERM, SITE_CODE, CONFIRMED, CONF_DATE,
                                      CURR_CODE, EXCH_RATE, DLV_ADD1, DLV_ADD2, DLV_ADD3, DLV_TELE1, DLV_TELE2, DLV_TELE3, DLV_CITY,
                                      STATE_CODE_DLV, COUNT_CODE_DLV, DLV_PIN, STATUS, STATUS_DATE, ORD_AMT, TAX_AMT, TOT_AMT,
                                      PURC_ORDER, SITE_CODE_SHIP, PRICE_LIST_CLG, ORDER_MODE, CHG_ON, CHG_BY)
         VALUES (:p_so, :p_type, :p_cat, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_cust, :p_cust, :p_cust, :p_ser,
                 :p_po, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_tcls, :p_pl, :p_cr, :p_site, 'Y', SYSDATE,
                 :p_curr, " . eppItemNumSql(':p_rt') . ", :p_a1, :p_a2, :p_a3, :p_t1, :p_t2, :p_t3, :p_city,
                 :p_st, :p_cn, :p_pin, 'O', SYSDATE, 0, 0, 0,
                 :p_po, :p_site, :p_plc, 'P', SYSDATE, :p_by)",
        $sb
    );

    $items = multiRec(
        "SELECT D.ITEM_CODE, TO_CHAR(SUM(D.QUANTITY)) AS QTY,
                (SELECT MAX(NVL(B.TAX_CHAP, A.TAX_CHAP)) FROM BCS_ITEM A JOIN BCS_SITE_ITEMS B ON B.ITEM_CODE = A.ITEM_CODE AND B.SITE_CODE = :p_s
                  WHERE A.ITEM_CODE = D.ITEM_CODE) AS CHAP,
                (SELECT MAX(B.UNIT) FROM BCS_SITE_ITEMS B WHERE B.ITEM_CODE = D.ITEM_CODE AND B.SITE_CODE = :p_s2) AS UNIT
           FROM BCS_PO_DETAILS D WHERE D.PURC_ORDER = :p_po GROUP BY D.ITEM_CODE",
        [':p_s' => $soSite, ':p_s2' => $soSite, ':p_po' => $poNo]
    ) ?: [];
    foreach ($items as $it) {
        $chap = trim((string)$it['CHAP']);
        $env = trim((string)(multiRec(
            "SELECT MAX(B.TAX_ENV) KEEP (DENSE_RANK LAST ORDER BY B.ID) AS E
               FROM BCS_TAX_ENVIRONMENTS A JOIN BCS_TAX_ENV_STATE B ON B.TAX_ENV = A.TAX_ENV
              WHERE B.STATE_CODE_FR = :p_fr AND B.STATE_CODE_TO = :p_to AND B.TAX_CHAP = :p_chap AND B.TAX_CLASS = :p_cls AND A.STATUS = 'A'",
            [':p_fr' => $frState, ':p_to' => (string)($custDet['STATE_CODE'] ?? ''), ':p_chap' => $chap, ':p_cls' => (string)($siteCust['TAX_CLASS'] ?? '')]
        )[0]['E'] ?? ''));
        $db = [
            ':p_so' => $soNo, ':p_item' => trim((string)$it['ITEM_CODE']), ':p_site' => $soSite, ':p_qty' => eppPoNumText($it['QTY']),
            ':p_unit' => trim((string)$it['UNIT']), ':p_cls' => (string)($siteCust['TAX_CLASS'] ?? ''), ':p_chap' => $chap,
            ':p_env' => $env === '' ? null : $env, ':p_by' => $by, ':o_id' => '',
        ];
        eppTaskExec(
            "INSERT INTO BCS_SO_DETAILS (SALE_ORDER, ITEM_CODE, SITE_CODE, QUANTITY, UNIT, TAX_CLASS, TAX_CHAP, TAX_ENV, STATUS, STATUS_DATE, CHG_ON, CHG_BY)
             VALUES (:p_so, :p_item, :p_site, " . eppItemNumSql(':p_qty') . ", :p_unit, :p_cls, :p_chap, :p_env, 'O', SYSDATE, SYSDATE, :p_by)
             RETURNING TO_CHAR(ID) INTO :o_id",
            $db,
            [':o_id']
        );
        $ib = [
            ':p_so' => $soNo, ':p_site' => $soSite, ':p_item' => trim((string)$it['ITEM_CODE']), ':p_ref' => (string)$db[':o_id'],
            ':p_qty' => eppPoNumText($it['QTY']), ':p_unit' => trim((string)$it['UNIT']),
        ];
        eppTaskExec(
            "INSERT INTO BCS_SO_ITEMS (SALE_ORDER, SITE_CODE, SCHEME_CODE, ITEM_FLAG, ITEM_CODE, ITEM_REF, QUANTITY, UNIT, NATURE)
             VALUES (:p_so, :p_site, NULL, '.', :p_item, TO_NUMBER(:p_ref), " . eppItemNumSql(':p_qty') . ", :p_unit, 'C')",
            $ib
        );
    }
}
