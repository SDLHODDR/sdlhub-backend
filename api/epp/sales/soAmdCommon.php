<?php
/*
 * EPP > Sales > Transaction > SO Amendment (menu 121 so_amd.php; old so_amd.php + sales_order_sv.php saveDataAmd /
 * saveDetAmd / delItemDetAmd / sendAuthAmd / authAmd / getSOItemDetails). Task "so_amd" (93, PROG_URL so_amd.php).
 *
 *   BCS_SO_AMD      the amendment (AMD_NO from series OA) of one open, confirmed sale order of the site; the order's
 *                   type, customers, credit term, delivery address and price lists are copied in; REMARKS.
 *                   STATUS N new -> T sent -> C authorized (CONFIRMED Y); a rejected one goes back to N.
 *   BCS_SO_AMD_DET  its lines: one per order line amended (SO_DETID = BCS_SO_DETAILS.ID) with the new quantity, scheme
 *                   and tax environment, and the line's values before (QUANTITY_OLD, SCHEME_CODE_OLD, TAX_ENV_OLD).
 *
 * Authorizing (as the old page): each amended order line takes the new quantity, scheme and tax environment, and its
 * chargeable / free rows (BCS_SO_ITEMS) the new split; the customer's S4 order total of the order month moves by the
 * change in value (quantity x MIS rate); the purchase order made from the order (SO-PO-SO) takes the new quantity per
 * item with its tax worked out again, and that purchase order's sale order the same quantity.
 *
 * Not carried over (old bugs):
 * - the order line was looked up with a scheme variable not yet set, and the order's lines were updated by item code
 *   (every line of the item): now the amended line (SO_DETID) only;
 * - the chargeable / free split used the order's old scheme, not the amendment's: now the new one;
 * - the S4 change compared the new quantity with itself (the line already pointed at the amendment), so S4 never
 *   moved: now new less old quantity, at the MIS rate;
 * - the second sale order got the last line's quantity for every item: now each item's own;
 * - a line's quantity could be below what was despatched of its chargeable or free part (only the total was checked,
 *   in the browser): checked on the server, for each part, and for the second order;
 * - the order could be changed after lines were added (the lines then belonged to another order), and an order could
 *   have two amendments pending at once (the second undid the first): both refused now.
 */

require_once __DIR__ . "/soCommon.php";
require_once __DIR__ . "/despCommon.php"; // eppSdpToday, eppSdpMoney, eppSdpNumSql

const EPP_SAM_PROC = 'so_amd.php';
const EPP_SAM_SCREEN = 'SO Amendment';
const EPP_SAM_TASK = 'so_amd';
const EPP_SAM_STATUS = [
    'N' => 'New',
    'T' => 'Pending Authorization',
    'C' => 'Authorized',
];

function eppSamAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_SAM_PROC, EPP_SAM_SCREEN, EPP_SAM_TASK, $needEdit);
}

function eppSamSize(string $column, int $fallback): int
{
    $s = eppVndSizes(['BCS_SO_AMD'])['BCS_SO_AMD'] ?? [];
    return (int)($s[$column] ?? $fallback) ?: $fallback;
}

/* ---------------------------------------------------------------- pickers and lists */

/** The site's amendments of the EPP year for the picker, latest first: [{value, label}]. */
function eppSamList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT A.AMD_NO AS V, A.AMD_NO || ' - ' || A.SALE_ORDER || ' - ' || NVL(C.CUST_NAME, S.CUST_CODE) AS D
           FROM BCS_SO_AMD A JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = A.SALE_ORDER
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE S.SITE_CODE = :p_site AND A.AMD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY A.ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
}

/** The site's open, confirmed sale orders (plus $keep): [{value, label}]. */
function eppSamOrders(string $site, string $keep = ''): array
{
    return eppPoOptions(
        "SELECT S.SALE_ORDER AS V, S.SALE_ORDER || ' - ' || NVL(C.CUST_NAME, S.CUST_CODE) AS D
           FROM BCS_SALES_ORDER S LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE S.SITE_CODE = :p_site AND (S.STATUS = 'O' AND S.CONFIRMED = 'Y' OR S.SALE_ORDER = :p_keep)
          ORDER BY S.SALE_ORDER DESC",
        [':p_site' => $site, ':p_keep' => $keep]
    );
}

/** Rows for the month list / table view. */
function eppSamRows(string $where, array $binds, bool $changed = false): array
{
    $chg = $changed
        ? ", TO_CHAR(A.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(A.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME"
        : '';
    return array_map(function ($r) use ($changed) {
        $st = eppSoT($r['ST']);
        return [
            'amdNo'      => eppSoT($r['AMD_NO']),
            'date'       => (string)$r['DT'],
            'saleOrder'  => eppSoT($r['SALE_ORDER']),
            'customer'   => eppSoT($r['CUST_NAME']) . ' (' . eppSoT($r['CUST_CODE']) . ')',
            'lines'      => (string)(int)$r['LINES'],
            'remarks'    => eppSoT($r['REMARKS']),
            'status'     => $st,
            'statusText' => EPP_SAM_STATUS[$st] ?? $st,
        ] + ($changed ? [
            'changedOn'  => eppSoT($r['CHG_TXT'] ?? ''),
            'changedBy'  => eppSoT($r['BY_NAME'] ?? ''),
            'changedKey' => eppSoT($r['CHG_KEY'] ?? ''),
        ] : []);
    }, multiRec(
        "SELECT A.AMD_NO, TO_CHAR(A.AMD_DATE, 'YYYY-MM-DD') AS DT, A.SALE_ORDER, S.CUST_CODE, C.CUST_NAME, A.REMARKS,
                NVL(TRIM(A.STATUS), 'N') AS ST,
                (SELECT COUNT(*) FROM BCS_SO_AMD_DET D WHERE D.AMD_NO = A.AMD_NO) AS LINES{$chg}
           FROM BCS_SO_AMD A JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = A.SALE_ORDER
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE {$where}
          ORDER BY A.AMD_DATE DESC, A.ID DESC",
        $binds
    ) ?: []);
}

/** The site's amendments of a month. */
function eppSamMonth(string $site, string $month): array
{
    return eppSamRows("S.SITE_CODE = :p_site AND TRUNC(A.AMD_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')", [':p_site' => $site, ':p_mon' => $month]);
}

/** The site's amendments of the EPP year (table view), with the last change. */
function eppSamYearList(string $site): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppSamRows(
        "S.SITE_CODE = :p_site AND A.AMD_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to],
        true
    );
}

/* ---------------------------------------------------------------- the amendment */

/** The amendment's row (with its order's site, customer and date), or null. */
function eppSamRow(string $amdNo): ?array
{
    if ($amdNo === '') {
        return null;
    }
    return multiRec(
        "SELECT A.AMD_NO, A.SALE_ORDER, A.REMARKS, TO_CHAR(A.AMD_DATE, 'YYYY-MM-DD') AS AMD_ISO, NVL(TRIM(A.STATUS), 'N') AS ST,
                NVL(TRIM(A.CONFIRMED), 'N') AS CONF, TO_CHAR(A.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME, S.SITE_CODE, S.CUST_CODE, C.CUST_NAME,
                TO_CHAR(S.ORDER_DATE, 'YYYY-MM-DD') AS ORD_ISO, NVL(TRIM(S.STATUS), 'N') AS SO_ST
           FROM BCS_SO_AMD A JOIN BCS_SALES_ORDER S ON S.SALE_ORDER = A.SALE_ORDER
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = S.CUST_CODE
          WHERE A.AMD_NO = :p_no",
        [':p_no' => $amdNo]
    )[0] ?? null;
}

/** Despatched quantities of an order line: {C, F, total}. */
function eppSamDespatched(string $soNo, string $lineId): array
{
    $out = ['C' => 0.0, 'F' => 0.0];
    foreach (multiRec(
        "SELECT NATURE, " . eppSdpNumSql('NVL(SUM(QTY_DESP), 0)') . " AS Q FROM BCS_SO_ITEMS
          WHERE SALE_ORDER = :p_so AND ITEM_REF = TO_NUMBER(:p_ref) GROUP BY NATURE",
        [':p_so' => $soNo, ':p_ref' => $lineId]
    ) ?: [] as $r) {
        $n = eppSoT($r['NATURE']) === 'F' ? 'F' : 'C';
        $out[$n] += (float)eppPoNumText($r['Q']);
    }
    $out['total'] = $out['C'] + $out['F'];
    return $out;
}

/** The amendment's lines: [...] (old / new quantity, scheme, tax environment; the new split; despatched). */
function eppSamLines(array $a): array
{
    $site = eppSoT($a['SITE_CODE']);
    $soNo = eppSoT($a['SALE_ORDER']);
    return array_map(function ($r) use ($site, $soNo, $a) {
        $qty = (int)round((float)eppPoNumText($r['QTY']));
        $scheme = eppSoT($r['SCHEME_CODE']);
        $split = eppSoSplit($site, eppSoT($r['ITEM_CODE']), (string)$a['ORD_ISO'], $qty, $scheme);
        $desp = eppSamDespatched($soNo, (string)$r['SO_DETID']);
        return [
            'id'         => (string)$r['ID'],
            'soLineId'   => (string)$r['SO_DETID'],
            'itemCode'   => eppSoT($r['ITEM_CODE']),
            'descr'      => eppSoT($r['DESCR']),
            'unit'       => eppSoT($r['UNIT']),
            'oldQty'     => eppSoQty((float)eppPoNumText($r['QTY_OLD'])),
            'qty'        => eppSoQty($qty),
            'chargeable' => $split ? eppSoQty($split[0]) : '',
            'free'       => $split ? eppSoQty($split[1]) : '',
            'despatched' => eppSoQty($desp['total']),
            'oldScheme'  => eppSoT($r['SCHEME_CODE_OLD']),
            'oldSchemeText' => eppSoT($r['OLD_SCH']),
            'scheme'     => $scheme,
            'schemeText' => eppSoT($r['NEW_SCH']),
            'oldTaxEnv'  => eppSoT($r['TAX_ENV_OLD']),
            'oldTaxEnvText' => eppSoT($r['OLD_ENV']),
            'taxEnv'     => eppSoT($r['TAX_ENV']),
            'taxEnvText' => eppSoT($r['NEW_ENV']),
            'fits'       => $split !== null,
        ];
    }, multiRec(
        "SELECT D.ID, D.SO_DETID, D.ITEM_CODE, B.DESCR, D.UNIT, " . eppSdpNumSql('NVL(D.QUANTITY, 0)') . " AS QTY,
                " . eppSdpNumSql('NVL(D.QUANTITY_OLD, 0)') . " AS QTY_OLD, D.SCHEME_CODE, D.SCHEME_CODE_OLD, D.TAX_ENV, D.TAX_ENV_OLD,
                (SELECT MAX(M.DESCR) FROM BCS_SCHEME_MASTER M WHERE M.BOM_CODE = D.SCHEME_CODE_OLD) AS OLD_SCH,
                (SELECT MAX(M.DESCR) FROM BCS_SCHEME_MASTER M WHERE M.BOM_CODE = D.SCHEME_CODE) AS NEW_SCH,
                (SELECT MAX(E.DESCR) FROM BCS_TAX_ENVIRONMENTS E WHERE E.TAX_ENV = D.TAX_ENV_OLD) AS OLD_ENV,
                (SELECT MAX(E.DESCR) FROM BCS_TAX_ENVIRONMENTS E WHERE E.TAX_ENV = D.TAX_ENV) AS NEW_ENV
           FROM BCS_SO_AMD_DET D LEFT JOIN BCS_ITEM B ON B.ITEM_CODE = D.ITEM_CODE
          WHERE D.AMD_NO = :p_no
          ORDER BY D.ID",
        [':p_no' => eppSoT($a['AMD_NO'])]
    ) ?: []);
}

/** The order's lines not yet in the amendment: [{value, label}]. */
function eppSamLineOptions(array $a): array
{
    $soNo = eppSoT($a['SALE_ORDER']);
    return array_map(function ($r) use ($soNo) {
        $desp = eppSamDespatched($soNo, (string)$r['ID']);
        return [
            'value' => (string)$r['ID'],
            'label' => eppSoT($r['ITEM_CODE']) . ' - ' . eppSoT($r['DESCR']) . ' (Qty: ' . eppSoQty((float)eppPoNumText($r['QTY']))
                . ', Despatched: ' . eppSoQty($desp['total']) . ')',
        ];
    }, multiRec(
        "SELECT D.ID, D.ITEM_CODE, B.DESCR, " . eppSdpNumSql('NVL(D.QUANTITY, 0)') . " AS QTY
           FROM BCS_SO_DETAILS D JOIN BCS_ITEM B ON B.ITEM_CODE = D.ITEM_CODE
          WHERE D.SALE_ORDER = :p_so
            AND NOT EXISTS (SELECT 1 FROM BCS_SO_AMD_DET X WHERE X.AMD_NO = :p_no AND X.SO_DETID = D.ID)
          ORDER BY D.ID",
        [':p_so' => $soNo, ':p_no' => eppSoT($a['AMD_NO'])]
    ) ?: []);
}

/** An order line with what the item form needs: {item, descr, unit, qty, scheme, taxEnv, despatched, despC, despF, taxEnvs}. */
function eppSamOrderLine(array $a, string $lineId): ?array
{
    $soNo = eppSoT($a['SALE_ORDER']);
    $r = multiRec(
        "SELECT D.ID, D.ITEM_CODE, B.DESCR, D.UNIT, " . eppSdpNumSql('NVL(D.QUANTITY, 0)') . " AS QTY, D.SCHEME_CODE, D.TAX_ENV
           FROM BCS_SO_DETAILS D JOIN BCS_ITEM B ON B.ITEM_CODE = D.ITEM_CODE
          WHERE D.SALE_ORDER = :p_so AND D.ID = TO_NUMBER(:p_id)",
        [':p_so' => $soNo, ':p_id' => $lineId]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    $so = eppSoRow($soNo);
    $item = eppSoT($r['ITEM_CODE']);
    $env = eppSoT($r['TAX_ENV']);
    $envs = eppSoTaxEnvs($so, $item);
    if ($env !== '' && !in_array($env, array_column($envs, 'value'), true)) {
        $desc = eppSoT(multiRec("SELECT MAX(DESCR) AS D FROM BCS_TAX_ENVIRONMENTS WHERE TAX_ENV = :p_e", [':p_e' => $env])[0]['D'] ?? '');
        array_unshift($envs, ['value' => $env, 'label' => $env . ' - ' . $desc]);
    }
    $desp = eppSamDespatched($soNo, $lineId);
    return [
        'lineId'     => (string)$r['ID'],
        'item'       => $item,
        'descr'      => eppSoT($r['DESCR']),
        'unit'       => eppSoT($r['UNIT']),
        'qty'        => eppSoQty((float)eppPoNumText($r['QTY'])),
        'scheme'     => eppSoT($r['SCHEME_CODE']),
        'taxEnv'     => $env,
        'despatched' => eppSoQty($desp['total']),
        'despC'      => $desp['C'],
        'despF'      => $desp['F'],
        'taxEnvs'    => $envs,
    ];
}

/** The schemes for a quantity of the item on the order's date: [{value, label, chg, free}]. */
function eppSamSchemes(array $a, string $item, int $qty): array
{
    return eppSoSchemesFor(eppSoT($a['SITE_CODE']), $item, (string)$a['ORD_ISO'], $qty);
}

/** The whole amendment for the page: {amd, lines, lineOptions}. */
function eppSamLoad(string $amdNo): ?array
{
    $a = eppSamRow($amdNo);
    if (!$a) {
        return null;
    }
    $st = $a['ST'];
    return [
        'amd' => [
            'amdNo'      => eppSoT($a['AMD_NO']),
            'date'       => (string)$a['AMD_ISO'],
            'saleOrder'  => eppSoT($a['SALE_ORDER']),
            'customer'   => eppSoT($a['CUST_NAME']) . ' (' . eppSoT($a['CUST_CODE']) . ')',
            'orderDate'  => (string)$a['ORD_ISO'],
            'remarks'    => eppSoT($a['REMARKS']),
            'site'       => eppSoT($a['SITE_CODE']),
            'status'     => $st,
            'statusText' => EPP_SAM_STATUS[$st] ?? $st,
            'orderOpen'  => $a['SO_ST'] === 'O',
            'changedOn'  => eppSoT($a['CHG_TXT']),
            'changedBy'  => eppSoT($a['BY_NAME']),
        ],
        'lines'       => eppSamLines($a),
        'lineOptions' => $st === 'N' ? eppSamLineOptions($a) : [],
    ];
}

/** The amendment of the request at the login site and New (editable); stops otherwise. */
function eppSamEditable(string $amdNo, string $site): array
{
    $a = eppSamRow($amdNo);
    if (!$a || eppSoT($a['SITE_CODE']) !== $site) {
        apiResponse(false, "This amendment wasn't found for the chosen company.", null, 404);
    }
    if ($a['ST'] !== 'N') {
        $what = EPP_SAM_STATUS[$a['ST']] ?? $a['ST'];
        apiResponse(false, "This amendment is {$what} and can't be changed.", eppSamLoad($amdNo), 409);
    }
    $b = [':p_no' => $amdNo];
    eppTaskExec("UPDATE BCS_SO_AMD SET AMD_NO = AMD_NO WHERE AMD_NO = :p_no", $b); // lock
    return $a;
}

/** Another amendment of the order still New or pending, or ''. */
function eppSamOpenFor(string $soNo, string $exceptAmd = ''): string
{
    return eppSoT(multiRec(
        "SELECT MAX(AMD_NO) AS N FROM BCS_SO_AMD WHERE SALE_ORDER = :p_so AND NVL(TRIM(STATUS), 'N') IN ('N', 'T') AND AMD_NO <> NVL(:p_ex, '~')",
        [':p_so' => $soNo, ':p_ex' => $exceptAmd === '' ? null : $exceptAmd]
    )[0]['N'] ?? '');
}

/**
 * Saves the header: a new amendment (number from series OA, the order's details copied in) or the remarks / order of
 * a New one (the order only while it has no lines). Returns the amendment number.
 */
function eppSamSave(array $in, string $site, string $empCode): string
{
    $amdNo = mb_strtoupper(trim((string)($in['id'] ?? '')));
    $soNo = mb_strtoupper(trim((string)($in['saleOrder'] ?? '')));
    $remarks = trim(preg_replace('/\s+/', ' ', (string)($in['remarks'] ?? '')));
    $errors = [];
    if ($soNo === '') {
        $errors['saleOrder'] = "Please select the sale order.";
    }
    $max = eppSamSize('REMARKS', 500);
    if ($remarks === '') {
        $errors['remarks'] = "Please enter the remarks.";
    } elseif (mb_strlen($remarks) > $max) {
        $errors['remarks'] = "Remarks can be at most {$max} characters.";
    }
    $current = $amdNo !== '' ? eppSamEditable($amdNo, $site) : null;
    if (!isset($errors['saleOrder'])) {
        $so = eppSoRow($soNo);
        $same = $current && eppSoT($current['SALE_ORDER']) === $soNo;
        if (!$so || eppSoT($so['SITE_CODE']) !== $site) {
            $errors['saleOrder'] = "This sale order wasn't found for the chosen company.";
        } elseif (!$same && ($so['ST'] !== 'O' || $so['CONF'] !== 'Y')) {
            $errors['saleOrder'] = "Only an authorized, open sale order can be amended.";
        } elseif (!$same && ($other = eppSamOpenFor($soNo, $amdNo)) !== '') {
            $errors['saleOrder'] = "Sale order {$soNo} already has amendment {$other} not yet authorized. Please finish that one first.";
        } elseif ($current && !$same && multiRec("SELECT 1 AS X FROM BCS_SO_AMD_DET WHERE AMD_NO = :p_no AND ROWNUM = 1", [':p_no' => $amdNo])) {
            $errors['saleOrder'] = "Delete this amendment's items before choosing another sale order.";
        }
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    $by = eppSoBy($empCode);
    if ($current) {
        $b = [':p_no' => $amdNo, ':p_so' => $soNo, ':p_rem' => $remarks, ':p_by' => $by];
        eppTaskExec(
            "UPDATE BCS_SO_AMD A
                SET (AMD_TYPE, SALE_ORDER, CUST_CODE_DLV, CUST_CODE_BIL, CR_TERM, DLV_ADD1, DLV_ADD2, DLV_ADD3, DLV_CITY,
                     COUNT_CODE_DLV, DLV_PIN, SITE_CODE, PRICE_LIST, PRICE_LIST_DISC) = (
                    SELECT S.ORDER_TYPE, S.SALE_ORDER, S.CUST_CODE_DLV, S.CUST_CODE_BIL, S.CR_TERM, S.DLV_ADD1, S.DLV_ADD2, S.DLV_ADD3,
                           S.DLV_CITY, S.COUNT_CODE_DLV, S.DLV_PIN, S.SITE_CODE, S.PRICE_LIST, S.PRICE_LIST_CLG
                      FROM BCS_SALES_ORDER S WHERE S.SALE_ORDER = :p_so),
                    REMARKS = :p_rem, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE A.AMD_NO = :p_no",
            $b
        );
        return $amdNo;
    }
    $date = eppSdpToday();
    if ($date === '') {
        apiResponse(false, "Today isn't in the chosen EPP year. Please choose the current year to add an amendment.", null, 400);
    }
    $amdNo = eppSoTranId($site, 'OA');
    $b = [':p_no' => $amdNo, ':p_date' => $date, ':p_so' => $soNo, ':p_rem' => $remarks, ':p_by' => $by];
    eppTaskExec(
        "INSERT INTO BCS_SO_AMD (AMD_NO, AMD_DATE, AMD_TYPE, SALE_ORDER, CUST_CODE_DLV, CUST_CODE_BIL, CR_TERM, DLV_ADD1, DLV_ADD2,
                                 DLV_ADD3, DLV_CITY, COUNT_CODE_DLV, DLV_PIN, SITE_CODE, CONFIRMED, PRICE_LIST, PRICE_LIST_DISC,
                                 REMARKS, STATUS, STATUS_DATE, CHG_ON, CHG_BY)
         SELECT :p_no, TO_DATE(:p_date, 'YYYY-MM-DD'), S.ORDER_TYPE, S.SALE_ORDER, S.CUST_CODE_DLV, S.CUST_CODE_BIL, S.CR_TERM,
                S.DLV_ADD1, S.DLV_ADD2, S.DLV_ADD3, S.DLV_CITY, S.COUNT_CODE_DLV, S.DLV_PIN, S.SITE_CODE, 'N', S.PRICE_LIST,
                S.PRICE_LIST_CLG, :p_rem, 'N', SYSDATE, SYSDATE, :p_by
           FROM BCS_SALES_ORDER S WHERE S.SALE_ORDER = :p_so",
        $b
    );
    return $amdNo;
}

/**
 * Checks an item's new values against its order line: {qty, scheme, taxEnv} or stops with the field errors.
 * The quantity: a whole number, not below what was despatched of the chargeable or the free part under the new split.
 */
function eppSamCheckLine(array $a, array $line, $qtyIn, string $scheme, string $env): array
{
    $errors = [];
    $raw = trim(str_replace(',', '', (string)$qtyIn));
    $qty = preg_match('/^\d{1,10}(\.0+)?$/', $raw) ? (int)$raw : -1;
    if ($raw === '') {
        $errors['qty'] = "Please enter the new quantity.";
    } elseif ($qty < 0) {
        $errors['qty'] = "The quantity must be a whole number (0 or more).";
    }
    $split = null;
    if (!$errors) {
        if ($scheme !== '' && $qty === 0) {
            $errors['scheme'] = "A quantity of 0 can't have a scheme.";
        } else {
            $split = eppSoSplit(eppSoT($a['SITE_CODE']), $line['item'], (string)$a['ORD_ISO'], $qty, $scheme);
            if ($split === null) {
                $errors['scheme'] = "Scheme {$scheme} doesn't fit a quantity of {$qty}. Please choose another scheme or none.";
            }
        }
    }
    if ($split !== null) {
        if ($qty < $line['despC'] + $line['despF']) {
            $errors['qty'] = "The quantity can't be below the {$line['despatched']} already despatched.";
        } elseif ($split[0] < $line['despC']) {
            $errors['qty'] = "The chargeable quantity ({$split[0]}) can't be below the " . eppSoQty($line['despC']) . " chargeable already despatched.";
        } elseif ($split[1] < $line['despF']) {
            $errors['scheme'] = "The free quantity ({$split[1]}) can't be below the " . eppSoQty($line['despF']) . " free already despatched.";
        }
    }
    if ($env === '') {
        $errors['taxEnv'] = "Please select the tax environment.";
    } elseif (!in_array($env, array_column($line['taxEnvs'], 'value'), true)) {
        $errors['taxEnv'] = "Please select a valid tax environment.";
    }
    if ($errors) {
        apiResponse(false, reset($errors), null, 400, $errors);
    }
    return ['qty' => $qty, 'scheme' => $scheme, 'taxEnv' => $env, 'split' => $split];
}

/** Adds an order line to the amendment, or changes its line: in {lineId, qty, scheme, taxEnv}. */
function eppSamSaveLine(string $amdNo, string $site, array $in, string $empCode): void
{
    $a = eppSamEditable($amdNo, $site);
    $lineId = trim((string)($in['lineId'] ?? ''));
    $line = $lineId !== '' ? eppSamOrderLine($a, $lineId) : null;
    if (!$line) {
        apiResponse(false, "Please select the item.", null, 400, ['lineId' => "Please select the item."]);
    }
    $v = eppSamCheckLine($a, $line, $in['qty'] ?? '', trim((string)($in['scheme'] ?? '')), trim((string)($in['taxEnv'] ?? '')));
    if ((string)$v['qty'] === $line['qty'] && $v['scheme'] === $line['scheme'] && $v['taxEnv'] === $line['taxEnv']) {
        apiResponse(false, "Nothing is changed for {$line['item']}: give a new quantity, scheme or tax environment.", null, 400, ['qty' => "Nothing is changed."]);
    }
    $by = eppSoBy($empCode);
    $b = [
        ':p_no' => $amdNo, ':p_det' => $lineId, ':p_qty' => (string)$v['qty'], ':p_sch' => $v['scheme'] === '' ? null : $v['scheme'],
        ':p_env' => $v['taxEnv'], ':p_by' => $by,
    ];
    $exists = multiRec("SELECT 1 AS X FROM BCS_SO_AMD_DET WHERE AMD_NO = :p_no AND SO_DETID = TO_NUMBER(:p_det)", [':p_no' => $amdNo, ':p_det' => $lineId]);
    if ($exists) {
        eppTaskExec(
            "UPDATE BCS_SO_AMD_DET SET QUANTITY = TO_NUMBER(:p_qty), SCHEME_CODE = :p_sch, TAX_ENV = :p_env, CHG_DATE = SYSDATE, CHG_USER = :p_by
              WHERE AMD_NO = :p_no AND SO_DETID = TO_NUMBER(:p_det)",
            $b
        );
    } else {
        eppTaskExec(
            "INSERT INTO BCS_SO_AMD_DET (AMD_NO, LINE_NO, SALE_ORDER, LINE_NO_SORD, SITE_CODE, QUANTITY, QUANTITY_OLD, TAX_CLASS, TAX_CHAP,
                                         TAX_ENV, TAX_ENV_OLD, ITEM_CODE, UNIT, SCHEME_CODE, SCHEME_CODE_OLD, SO_DETID, CHG_DATE, CHG_USER)
             SELECT :p_no, '1', D.SALE_ORDER, '1', D.SITE_CODE, TO_NUMBER(:p_qty), D.QUANTITY, D.TAX_CLASS, D.TAX_CHAP,
                    :p_env, D.TAX_ENV, D.ITEM_CODE, D.UNIT, :p_sch, D.SCHEME_CODE, D.ID, SYSDATE, :p_by
               FROM BCS_SO_DETAILS D WHERE D.ID = TO_NUMBER(:p_det)",
            $b
        );
    }
    $hb = [':p_no' => $amdNo, ':p_by' => $by];
    eppTaskExec("UPDATE BCS_SO_AMD SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE AMD_NO = :p_no", $hb);
}

function eppSamDeleteLine(string $amdNo, string $site, string $id, string $empCode): void
{
    eppSamEditable($amdNo, $site);
    $b = [':p_no' => $amdNo, ':p_id' => $id];
    if (eppTaskExec("DELETE FROM BCS_SO_AMD_DET WHERE AMD_NO = :p_no AND ID = TO_NUMBER(:p_id)", $b) < 1) {
        apiResponse(false, "This item is no longer in the amendment. Please reload.", null, 404);
    }
    $hb = [':p_no' => $amdNo, ':p_by' => eppSoBy($empCode)];
    eppTaskExec("UPDATE BCS_SO_AMD SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE AMD_NO = :p_no", $hb);
}

/** Send For Authorization: the "so_amd" task, status T. */
function eppSamSend(string $amdNo, string $site, string $empCode): void
{
    $a = eppSamEditable($amdNo, $site);
    $lines = eppSamLines($a);
    if (!$lines) {
        apiResponse(false, "Please add the items to amend first.", null, 400);
    }
    $bad = array_column(array_filter($lines, fn($l) => !$l['fits']), 'itemCode');
    if ($bad) {
        apiResponse(false, "The scheme of " . implode(', ', $bad) . " no longer fits its quantity. Please change it first.", null, 400);
    }
    $desc = eppSoT($a['SALE_ORDER']) . ' - ' . eppSoT($a['CUST_CODE']) . ' - ' . eppSoT($a['CUST_NAME']);
    if (eppTaskRaise(EPP_SAM_TASK, $amdNo, $desc, $empCode) === null) {
        apiResponse(false, "The \"so_amd\" task isn't set up (BCS_TASK_MASTER). Please contact the administrator.", null, 400);
    }
    $b = [':p_no' => $amdNo];
    eppTaskExec("UPDATE BCS_SO_AMD SET STATUS = 'T', STATUS_DATE = SYSDATE WHERE AMD_NO = :p_no", $b);
}

/* ---------------------------------------------------------------- authorization */

/**
 * The second order of the SO-PO-SO chain: {po, so} ('' when none). The purchase order made from the order, and the
 * sale order made from that purchase order.
 */
function eppSamChain(string $soNo): array
{
    $po = eppSoT(multiRec("SELECT MAX(PURC_ORDER) AS P FROM BCS_PURCHASE_ORDER WHERE SALE_ORDER = :p_so", [':p_so' => $soNo])[0]['P'] ?? '');
    $next = $po === '' ? '' : eppSoT(multiRec("SELECT MAX(SALE_ORDER) AS S FROM BCS_SALES_ORDER WHERE PURC_ORDER = :p_po", [':p_po' => $po])[0]['S'] ?? '');
    return ['po' => $po, 'so' => $next];
}

/** The order's total quantity per item after the amendment: {item => qty}. */
function eppSamNewItemQty(array $a, array $lines): array
{
    $soNo = eppSoT($a['SALE_ORDER']);
    $byLine = [];
    foreach ($lines as $l) {
        $byLine[$l['soLineId']] = (float)$l['qty'];
    }
    $out = [];
    foreach (multiRec(
        "SELECT TO_CHAR(ID) AS ID, ITEM_CODE, " . eppSdpNumSql('NVL(QUANTITY, 0)') . " AS Q FROM BCS_SO_DETAILS WHERE SALE_ORDER = :p_so",
        [':p_so' => $soNo]
    ) ?: [] as $r) {
        $item = eppSoT($r['ITEM_CODE']);
        $out[$item] = ($out[$item] ?? 0) + ($byLine[(string)$r['ID']] ?? (float)eppPoNumText($r['Q']));
    }
    return $out;
}

/** Before deciding a "so_amd" task: pending, at the login site; to authorize, the order open and every line still fitting. */
function eppSamCheckDecide(string $amdNo, string $decision): void
{
    $a = eppSamRow($amdNo);
    if (!$a) {
        apiResponse(false, "This amendment no longer exists.", null, 404);
    }
    if ($a['ST'] !== 'T') {
        $what = EPP_SAM_STATUS[$a['ST']] ?? $a['ST'];
        apiResponse(false, "This amendment is {$what}, not pending authorization.", null, 409);
    }
    $site = eppSoT($a['SITE_CODE']);
    if ($site !== eppTaskSite()) {
        apiResponse(false, "This amendment belongs to {$site}. Please choose that company to authorize it.", null, 400);
    }
    if ($decision !== 'C') {
        return;
    }
    if ($a['SO_ST'] !== 'O') {
        apiResponse(false, "Sale order " . eppSoT($a['SALE_ORDER']) . " is no longer open, so the amendment can't be authorized. Please reject it.", null, 400);
    }
    $lines = eppSamLines($a);
    if (!$lines) {
        apiResponse(false, "This amendment has no items.", null, 400);
    }
    foreach ($lines as $l) {
        $line = eppSamOrderLine($a, $l['soLineId']);
        if (!$line) {
            apiResponse(false, "{$l['itemCode']} is no longer in sale order " . eppSoT($a['SALE_ORDER']) . ". Please reject the amendment.", null, 400);
        }
        $line['taxEnvs'][] = ['value' => $l['taxEnv'], 'label' => $l['taxEnv']]; // checked when it was added
        eppSamCheckLine($a, $line, $l['qty'], $l['scheme'], $l['taxEnv']);
    }
    // The second order can't go below what it despatched.
    $chain = eppSamChain(eppSoT($a['SALE_ORDER']));
    if ($chain['so'] !== '') {
        $newQty = eppSamNewItemQty($a, $lines);
        foreach (array_unique(array_column($lines, 'itemCode')) as $item) {
            $d = (float)eppPoNumText(multiRec(
                "SELECT " . eppSdpNumSql('NVL(SUM(QTY_DESP), 0)') . " AS Q FROM BCS_SO_ITEMS WHERE SALE_ORDER = :p_so AND ITEM_CODE = :p_i",
                [':p_so' => $chain['so'], ':p_i' => $item]
            )[0]['Q'] ?? '0');
            if (($newQty[$item] ?? 0) < $d) {
                apiResponse(false, "Sale order {$chain['so']} (made from this order's purchase order {$chain['po']}) has already despatched "
                    . eppSoQty($d) . " of {$item}, more than its new quantity " . eppSoQty($newQty[$item] ?? 0) . ".", null, 400);
            }
        }
    }
}

/** Moves the customer's S4 order total of the order month by an amount (when the S4 row exists). */
function eppSamS4(string $soNo, float $amount): void
{
    if (abs($amount) < 0.005) {
        return;
    }
    $o = multiRec(
        "SELECT O.CUST_CODE, O.SITE_CODE, (SELECT MAX(P.CODE) FROM BCS_PERIOD P WHERE O.ORDER_DATE BETWEEN P.FR_DATE AND P.TO_DATE) AS PRD
           FROM BCS_SALES_ORDER O WHERE O.SALE_ORDER = :p_so",
        [':p_so' => $soNo]
    )[0] ?? null;
    if (!$o || eppSoT($o['PRD']) === '') {
        return;
    }
    [$fe] = eppSoFin(eppSoT($o['SITE_CODE']));
    $b = [':p_amt' => (string)round($amount, 2), ':p_fe' => $fe, ':p_prd' => eppSoT($o['PRD']), ':p_cust' => eppSoT($o['CUST_CODE'])];
    eppTaskExec(
        "UPDATE BCS_S4_DATA SET TOT_ORDER = NVL(TOT_ORDER, 0) + " . eppItemNumSql(':p_amt') . "
          WHERE FIN_ENTITY = :p_fe AND PRD_CODE = :p_prd AND CUST_CODE = :p_cust",
        $b
    );
}

/** An item's MIS (trade) rate for the order's company. */
function eppSamMisRate(string $soNo, string $item): float
{
    $site = eppSoT(multiRec("SELECT SITE_CODE FROM BCS_SALES_ORDER WHERE SALE_ORDER = :p_so", [':p_so' => $soNo])[0]['SITE_CODE'] ?? '');
    [$fe] = eppSoFin($site);
    return (float)eppPoNumText(multiRec(
        "SELECT " . eppSdpNumSql(eppSoRateSql(':p_pl', ':p_item')) . " AS R FROM DUAL",
        [':p_pl' => eppSoMisList($fe), ':p_item' => $item]
    )[0]['R'] ?? '0');
}

/**
 * Sets a split row's quantity (and scheme) in place, keeping what was despatched; adds the row when missing; drops a
 * row going to 0 with nothing despatched.
 */
function eppSamSetSplit(string $soNo, string $site, string $lineId, string $item, string $unit, string $scheme, string $nature, int $qty): void
{
    if ($qty === 0) {
        $db = [':p_so' => $soNo, ':p_ref' => $lineId, ':p_nat' => $nature];
        eppTaskExec(
            "DELETE FROM BCS_SO_ITEMS WHERE SALE_ORDER = :p_so AND ITEM_REF = TO_NUMBER(:p_ref) AND NATURE = :p_nat AND NVL(QTY_DESP, 0) = 0",
            $db
        );
    }
    $b = [':p_so' => $soNo, ':p_ref' => $lineId, ':p_nat' => $nature, ':p_qty' => (string)$qty, ':p_sch' => $scheme === '' ? null : $scheme];
    $n = eppTaskExec(
        "UPDATE BCS_SO_ITEMS SET QUANTITY = TO_NUMBER(:p_qty), SCHEME_CODE = :p_sch
          WHERE SALE_ORDER = :p_so AND ITEM_REF = TO_NUMBER(:p_ref) AND NATURE = :p_nat",
        $b
    );
    if ($n === 0 && $qty > 0) {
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

/**
 * The "so_amd" task was decided (inside decideEppTask's transaction). Reject: back to New. Authorize: the order lines,
 * their split, S4, and the SO-PO-SO purchase order and second sale order.
 */
function eppSamDecided(string $amdNo, string $decision, string $empCode): void
{
    $b = [':p_no' => $amdNo];
    if ($decision !== 'C') {
        eppTaskExec("UPDATE BCS_SO_AMD SET CONFIRMED = 'N', CONF_DATE = SYSDATE, STATUS = 'N', STATUS_DATE = SYSDATE WHERE AMD_NO = :p_no", $b);
        return;
    }
    $a = eppSamRow($amdNo);
    $soNo = eppSoT($a['SALE_ORDER']);
    $site = eppSoT($a['SITE_CODE']);
    $lines = eppSamLines($a);
    $newQty = eppSamNewItemQty($a, $lines);
    $s4 = 0.0;
    foreach ($lines as $l) {
        $cur = multiRec(
            "SELECT " . eppSdpNumSql('NVL(QUANTITY, 0)') . " AS Q, UNIT FROM BCS_SO_DETAILS WHERE ID = TO_NUMBER(:p_id) FOR UPDATE",
            [':p_id' => $l['soLineId']]
        )[0] ?? null;
        $old = (float)eppPoNumText($cur['Q'] ?? '0');
        $qty = (int)$l['qty'];
        [$chg, $free] = eppSoSplit($site, $l['itemCode'], (string)$a['ORD_ISO'], $qty, $l['scheme']);
        $db = [':p_id' => $l['id'], ':p_old' => (string)$old];
        eppTaskExec("UPDATE BCS_SO_AMD_DET SET QUANTITY_OLD = " . eppItemNumSql(':p_old') . " WHERE ID = TO_NUMBER(:p_id)", $db);
        $ub = [
            ':p_id' => $l['soLineId'], ':p_amd' => $l['id'], ':p_qty' => (string)$qty, ':p_env' => $l['taxEnv'],
            ':p_sch' => $l['scheme'] === '' ? null : $l['scheme'],
        ];
        eppTaskExec(
            "UPDATE BCS_SO_DETAILS SET AMD_ID = TO_NUMBER(:p_amd), QUANTITY = TO_NUMBER(:p_qty), TAX_ENV = :p_env, SCHEME_CODE = :p_sch
              WHERE ID = TO_NUMBER(:p_id)",
            $ub
        );
        $unit = eppSoT($cur['UNIT'] ?? $l['unit']);
        eppSamSetSplit($soNo, $site, $l['soLineId'], $l['itemCode'], $unit, $l['scheme'], 'C', $chg);
        eppSamSetSplit($soNo, $site, $l['soLineId'], $l['itemCode'], $unit, $l['scheme'], 'F', $free);
        $s4 += ($qty - $old) * eppSamMisRate($soNo, $l['itemCode']);
    }
    eppSamS4($soNo, $s4);
    eppTaskExec("UPDATE BCS_SO_AMD SET CONFIRMED = 'Y', CONF_DATE = SYSDATE, STATUS = 'C', STATUS_DATE = SYSDATE WHERE AMD_NO = :p_no", $b);

    // ---- SO-PO-SO: the purchase order and the second sale order take each amended item's new total.
    $chain = eppSamChain($soNo);
    if ($chain['po'] === '') {
        return;
    }
    $items = array_values(array_unique(array_column($lines, 'itemCode')));
    $poRow = ['PURC_ORDER' => $chain['po'], 'ORD_ISO' => (string)$a['AMD_ISO']];
    foreach ($items as $item) {
        $qty = (string)($newQty[$item] ?? 0);
        foreach (multiRec(
            "SELECT TO_CHAR(ID) AS ID, " . eppSdpNumSql('NVL(STD_RATE, NVL(RATE, 0))') . " AS RATE, " . eppSdpNumSql('NVL(DLV_QTY, 0)') . " AS DLV,
                    TAX_CHAP, TAX_CLASS, TAX_ENV
               FROM BCS_PO_DETAILS WHERE PURC_ORDER = :p_po AND ITEM_CODE = :p_i ORDER BY ID",
            [':p_po' => $chain['po'], ':p_i' => $item]
        ) ?: [] as $i => $p) {
            if ($i > 0) {
                break; // one line per item (eppSoPoChain), as the old page
            }
            $rate = eppPoNumText($p['RATE']) ?: '0';
            $tb = [':p_po' => $chain['po'], ':p_i' => $item];
            eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_po AND ITEM_CODE = :p_i", $tb);
            $tax = ['tax' => '0', 'total' => '0'];
            if ((float)$qty > 0) {
                $tax = eppPoTax($poRow, $item, eppSoT($p['TAX_CHAP']), eppSoT($p['TAX_CLASS']), eppSoT($p['TAX_ENV']), $qty, $rate, (string)$p['ID'], $empCode);
                if (!$tax) {
                    throw new RuntimeException("eppSamDecided: tax calculation failed for {$item} on {$chain['po']}");
                }
            }
            $total = (string)round((float)$qty * (float)$rate + (float)$tax['tax'], 2);
            $pb = [
                ':p_id' => (string)$p['ID'], ':p_qty' => $qty, ':p_tax' => $tax['tax'], ':p_tot' => $total,
                ':p_st' => (float)eppPoNumText($p['DLV']) >= (float)$qty ? 'C' : 'O',
            ];
            eppTaskExec(
                "UPDATE BCS_PO_DETAILS SET QUANTITY = " . eppItemNumSql(':p_qty') . ", TAX_AMT = " . eppItemNumSql(':p_tax') . ",
                        TOT_AMT = " . eppItemNumSql(':p_tot') . ", STATUS = :p_st WHERE ID = TO_NUMBER(:p_id)",
                $pb
            );
        }
    }
    eppPoUpdateTotals($chain['po']);

    if ($chain['so'] === '') {
        return;
    }
    $s4Next = 0.0;
    foreach ($items as $item) {
        $qty = (string)($newQty[$item] ?? 0);
        $old = (float)eppPoNumText(multiRec(
            "SELECT " . eppSdpNumSql('NVL(SUM(QUANTITY), 0)') . " AS Q FROM BCS_SO_DETAILS WHERE SALE_ORDER = :p_so AND ITEM_CODE = :p_i",
            [':p_so' => $chain['so'], ':p_i' => $item]
        )[0]['Q'] ?? '0');
        $nb = [':p_so' => $chain['so'], ':p_i' => $item, ':p_qty' => $qty];
        eppTaskExec("UPDATE BCS_SO_DETAILS SET QUANTITY = " . eppItemNumSql(':p_qty') . " WHERE SALE_ORDER = :p_so AND ITEM_CODE = :p_i", $nb);
        $nb = [':p_so' => $chain['so'], ':p_i' => $item, ':p_qty' => $qty];
        eppTaskExec(
            "UPDATE BCS_SO_ITEMS SET QUANTITY = " . eppItemNumSql(':p_qty') . " WHERE SALE_ORDER = :p_so AND ITEM_CODE = :p_i AND NATURE = 'C'",
            $nb
        );
        $s4Next += ((float)$qty - $old) * eppSamMisRate($chain['so'], $item);
    }
    eppSamS4($chain['so'], $s4Next);
}
