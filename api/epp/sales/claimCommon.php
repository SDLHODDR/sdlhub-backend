<?php
/*
 * EPP > Sales > Transaction > Claims (menu 509 claims.php; old claims.php + claims_details.php + claims_sv.php).
 * Tasks (PROG_URL claims.php): 342 "stk_claim", 343 "stk_claim_item", 344 "stk_claim_item_conf", 345 "stk_claim_cr_note".
 *
 *   BCS_STK_CLAIM      a customer's stock claim, made by the TeamSDL field app (teamsdl.SFM_STK_CLAIM, CLAIM_ID = its ID):
 *                      CLAIM_TYPE (BR / ST / EX / DM / SR), CUST_CODE, SITE_CODE (claim site to), REMARKS (manager remarks),
 *                      NET_AMT / TAX_AMT (the Not Salable lines), SITE_CODE_REF (their one site), EMP_CODE_HO, receipt
 *                      (ITEM_RCP_DATE, LR_NO, LR_DATE, NO_ART, TRANS_CODE), CLAIM_FLAG (Y full settlement), CONF_DATE,
 *                      TRAN_ID_CRN (the credit note(s)), STATUS.
 *   BCS_STK_CLAIM_DET  its items (CLAIM_ID = BCS_STK_CLAIM.CLAIM_ID): invoice, lot, mfg / exp month, RATE (MRP), RATE_STDUOM
 *                      (rate), QUANTITY, scheme and its discount, tax chapter / class / environment, TAX_AMT, NET_AMT,
 *                      SITE_CODE, LOC_CODE / UNIT (the site item's), STATUS N not salable / X expired / D removed (store) /
 *                      S deleted (HO).
 *   BCS_STK_CLAIM_TAX  the items' tax rows (utility_proc.get_tax_inv_ins, tran ref CLAIM, TRAN_ID = BCS_STK_CLAIM.ID, TAX_ON
 *                      the item), moved here out of BCS_TAX_TRAN.
 *
 * Steps (status: task, who):
 *   N  stk_claim            HO: may change the items; Release to a store employee (picked) or Reject (claim X).
 *   T  stk_claim_item       store employee: items (site, invoice, lot, dates, MRP, rate, qty, scheme, tax), Add Item,
 *                           Remove (D) / Expired (X), receipt details; Send For Authorization.
 *   P  stk_claim_item_conf  store authorizer: Confirm, or Reject back to the store employee.
 *   Y  stk_claim_item_conf  HO (EMP_CODE_HO): items, Delete (S), Full Settlement; Confirm: with a value, the
 *                           "stk_claim_cr_note" task at SDLHO (SHLHO for an SHL site).
 *   C  stk_claim_cr_note    accounts: the credit note(s) issued; Close Task.
 * TeamSDL's claim (SFM_STK_CLAIM.STATUS) is set X on reject and C once confirmed, as before.
 *
 * A line's amounts, as the old page: scheme discount = qty x rate / (charged + free) x free; taxable = rate x qty less
 * that; tax = utility_proc.get_tax_inv_ins on the invoice's sale order date (today when none), quantity 1 and the
 * taxable amount; net = taxable + tax. No site: no amounts. Expiry: months from the claim month to the expiry month
 * (the line's, else the lot's stock, else mfg + shelf life - 1): above 0 fine, above -7 near expiry, else expired.
 * Saving at HO (N / Y) sets a line Expired or Not Salable from that; the store sets it by hand.
 *
 * Not carried over: the customer emails with the claim PDF (on confirming a claim of no value, and on closing the
 * credit note task) and the prints (claim, summary, destruction) - to come with the prints; the store employees are
 * still the old page's (EPP_CLM_STORE); the rejected claim's TeamSDL notice (its SQL was broken, it never went).
 * Old bugs not carried over: the store authorizer's reject went back to the creator of a task picked by the claim's
 * ID (now the one who sent it); the store's save took the client's amounts (now worked out here, as HO's save).
 */

require_once __DIR__ . "/soCommon.php";
require_once __DIR__ . "/despCommon.php"; // eppSdpTaxIns, eppSdpLotPrice, eppSdpScheme, eppSdpDisc, eppSdpN, eppSdpMoney, eppSdpNumSql

const EPP_CLM_PROC = 'claims.php';
const EPP_CLM_SCREEN = 'Claims';
const EPP_CLM_TAX_REF = 'CLAIM';
// Sales > Transaction > Claims - Expired (old claims_exp.php): closed claims (C) with Expired items, those items edited
const EPP_CLMX_PROC = 'claims_exp.php';
const EPP_CLMX_SCREEN = 'Claims - Expired';
/** Task group of each step. */
const EPP_CLM_TASKS = [
    'N' => 'stk_claim',
    'T' => 'stk_claim_item',
    'P' => 'stk_claim_item_conf',
    'Y' => 'stk_claim_item_conf',
    'C' => 'stk_claim_cr_note',
];
const EPP_CLM_STATUS = [
    'N' => 'HO Approval',
    'T' => 'Item Verification',
    'P' => 'Store Confirmation',
    'Y' => 'HO Confirmation',
    'C' => 'Confirmed',
    'X' => 'Rejected',
];
const EPP_CLM_TYPES = ['BR' => 'Breakage & Leakage', 'ST' => 'Shortage', 'EX' => 'Expired', 'DM' => 'Damage', 'SR' => 'Sale Return'];
const EPP_CLM_SITES = ['SDLPN' => 'Panvel Factory', 'SDLPD' => 'Banglore Factory'];
const EPP_CLM_LINE_STATUS = ['N' => 'Not Salable', 'X' => 'Expired', 'D' => 'Removed', 'S' => 'Deleted'];
/** Store employees a claim is released to, with their authorizer (as the old page). */
const EPP_CLM_STORE = ['03704' => '04772', '70224' => '70003'];
/** BCS_STK_CLAIM_TAX's columns (a copy of BCS_TAX_TRAN's). */
const EPP_CLM_TAX_COLS = 'ID, TRAN_REF, TRAN_ID, ITEM_CODE, TAX_SEQ, TAX_CODE, TAX_CLASS, TAX_CHAP, TAX_BASE, TAX_ENV, TAXABLE_AMT,
    TAX_PERC, TAX_AMT, CHG_STAT, TAX_SET, EFFECT, ACCT_CODE_RECO, CCTR_CODE_RECO, RECO_PERC, RECO_AMOUNT, ACCT_CODE, CCTR_CODE,
    RATE_TYPE, ROUND, ROUND_TO, TAX_FORM, POSTED, TAX_FORM_DATE, PAY_TAX, CURR_CODE_TAX, CURR_CODE_TRAN, TAX_AMT_TCURR,
    EXCH_RATE, EXCH_RATE_TRAN, CHG_ON, CHG_BY, TAX_ON, UNIT_RATE_TAX';
/** The tax environment the old page always offered. */
const EPP_CLM_EXTRA_ENV = '5S086';
const EPP_CLM_DOC_URL = 'https://teamsdl.in/';

/** Menu access ('edit' = the menu; 'view' = only a claim task). */
function eppClmAccess(string $empCode): string
{
    return eppItemAccess($empCode, EPP_CLM_PROC, EPP_CLM_SCREEN, 'stk_claim');
}

/** Menu access to Claims, or with $exp to Claims - Expired. */
function eppClmMenuAccess(string $empCode, bool $exp = false): string
{
    return $exp ? eppItemAccess($empCode, EPP_CLMX_PROC, EPP_CLMX_SCREEN) : eppClmAccess($empCode);
}

/** The claim task groups. */
function eppClmGroups(): array
{
    return array_values(array_unique(EPP_CLM_TASKS));
}

function eppClmNum(string $col): string
{
    return eppSdpNumSql($col);
}

/** YYYY-MM, or ''. */
function eppClmMonth($v): string
{
    $v = trim((string)$v);
    return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $v) ? $v : '';
}

/** Months from one YYYY-MM to another (b - a). */
function eppClmMonthsBetween(string $a, string $b): int
{
    return ((int)substr($b, 0, 4) * 12 + (int)substr($b, 5, 2)) - ((int)substr($a, 0, 4) * 12 + (int)substr($a, 5, 2));
}

/** YYYY-MM plus n months. */
function eppClmAddMonths(string $ym, int $n): string
{
    $t = (int)substr($ym, 0, 4) * 12 + (int)substr($ym, 5, 2) - 1 + $n;
    return sprintf('%04d-%02d', intdiv($t, 12), $t % 12 + 1);
}

/* ---------------------------------------------------------------- lists */

/** Claims of the EPP year for the picker (any site), latest first: [{value, label}]. */
function eppClmList(): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT TO_CHAR(C.ID) AS V, NVL(C.CLAIM_NO, C.ID) || ' - ' || C.CUST_CODE || ' - ' || CU.CUST_NAME AS D
           FROM BCS_STK_CLAIM C LEFT JOIN BCS_CUSTOMER CU ON CU.CUST_CODE = C.CUST_CODE
          WHERE C.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY C.ID DESC",
        [':p_fr' => $fr, ':p_to' => $to]
    );
}

/** Claims - Expired's picker: closed claims with Expired items (all years, as the old page). */
function eppClmxList(): array
{
    return eppPoOptions(
        "SELECT TO_CHAR(C.ID) AS V, NVL(C.CLAIM_NO, C.ID) || ' - ' || C.CUST_CODE || ' - ' || CU.CUST_NAME AS D
           FROM BCS_STK_CLAIM C LEFT JOIN BCS_CUSTOMER CU ON CU.CUST_CODE = C.CUST_CODE
          WHERE C.STATUS = 'C' AND EXISTS (SELECT 1 FROM BCS_STK_CLAIM_DET D WHERE D.CLAIM_ID = C.CLAIM_ID AND D.STATUS = 'X')
          ORDER BY C.ID DESC",
        []
    );
}

/** Claims - Expired's table view: the EPP year's closed claims with Expired items. */
function eppClmxYearList(): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppClmRows(
        "C.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD') AND C.STATUS = 'C'
         AND EXISTS (SELECT 1 FROM BCS_STK_CLAIM_DET X WHERE X.CLAIM_ID = C.CLAIM_ID AND X.STATUS = 'X')",
        [':p_fr' => $fr, ':p_to' => $to],
        true,
        true
    );
}

/** A claim of Claims - Expired (closed, with Expired items), or null. */
function eppClmxRow(string $id): ?array
{
    $c = eppClmRow($id);
    if (!$c || eppSoT($c['ST']) !== 'C') {
        return null;
    }
    $x = multiRec(
        "SELECT 1 AS OK FROM BCS_STK_CLAIM_DET WHERE CLAIM_ID = :p_cid AND STATUS = 'X' AND ROWNUM = 1",
        [':p_cid' => eppSoT($c['CLAIM_ID'])]
    );
    return empty($x) ? null : $c;
}

/** Claims - Expired's claim: {claim, lines (Expired only), totals, expAmt}. */
function eppClmxLoad(string $id): ?array
{
    $c = eppClmxRow($id);
    if (!$c) {
        return null;
    }
    [$lines, $totals] = eppClmLines($c);
    $lines = array_values(array_filter($lines, fn($l) => $l['status'] === 'X'));
    $sum = array_sum(array_map(fn($l) => (float)$l['net'], $lines));
    return ['claim' => eppClmHeader($c), 'lines' => $lines, 'totals' => $totals, 'expAmt' => eppSdpMoney(round($sum))];
}

/**
 * The claim an expired-items action works on (Claims - Expired menu): the claim row. Stops with a 4xx when it isn't a
 * closed claim with Expired items.
 */
function eppClmxFor(string $id, string $empCode): array
{
    eppClmMenuAccess($empCode, true);
    $c = eppClmxRow($id);
    if (!$c) {
        apiResponse(false, "This claim isn't a closed claim with expired items.", null, 404);
    }
    return $c;
}

function eppClmStatusText(string $st, string $crn, float $net): string
{
    if ($st === 'C') {
        return $crn === '' && $net > 0 ? 'Credit Note Pending' : 'Closed';
    }
    return EPP_CLM_STATUS[$st] ?? $st;
}

/** Rows for the month list / table view. $expAmt: with each claim's Expired items' total (Claims - Expired). */
function eppClmRows(string $where, array $binds, bool $changed = false, bool $expAmt = false): array
{
    $exp = $expAmt
        ? ", " . eppClmNum("(SELECT NVL(SUM(D.NET_AMT), 0) FROM BCS_STK_CLAIM_DET D WHERE D.CLAIM_ID = C.CLAIM_ID AND D.STATUS = 'X')")
          . " AS EXP_AMT"
        : '';
    $chg = $changed
        ? ", TO_CHAR(C.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(C.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(C.CHG_BY), C.CHG_BY) AS BY_NAME"
        : '';
    return array_map(function ($r) use ($changed, $expAmt) {
        $st = eppSoT($r['ST']);
        $type = eppSoT($r['CLAIM_TYPE']);
        $net = (float)eppPoNumText($r['NET']);
        return [
            'id'         => (string)$r['ID'],
            'claimNo'    => eppSoT($r['CLAIM_NO']),
            'date'       => (string)$r['DT'],
            'type'       => EPP_CLM_TYPES[$type] ?? $type,
            'customer'   => eppSoT($r['CUST_NAME']) . ' (' . eppSoT($r['CUST_CODE']) . ')',
            'net'        => eppSdpMoney($net),
            'status'     => $st,
            'statusText' => eppClmStatusText($st, eppSoT($r['CRN']), $net),
        ] + ($expAmt ? ['expAmt' => eppSdpMoney(round((float)eppPoNumText($r['EXP_AMT'])))] : []) + ($changed ? [
            'changedOn'  => eppSoT($r['CHG_TXT'] ?? ''),
            'changedBy'  => eppSoT($r['BY_NAME'] ?? ''),
            'changedKey' => eppSoT($r['CHG_KEY'] ?? ''),
        ] : []);
    }, multiRec(
        "SELECT TO_CHAR(C.ID) AS ID, NVL(C.CLAIM_NO, C.ID) AS CLAIM_NO, TO_CHAR(C.TRAN_DATE, 'YYYY-MM-DD') AS DT, C.CLAIM_TYPE,
                C.CUST_CODE, CU.CUST_NAME, " . eppClmNum('NVL(C.NET_AMT, 0)') . " AS NET, NVL(TRIM(C.STATUS), 'N') AS ST,
                C.TRAN_ID_CRN AS CRN{$chg}{$exp}
           FROM BCS_STK_CLAIM C LEFT JOIN BCS_CUSTOMER CU ON CU.CUST_CODE = C.CUST_CODE
          WHERE {$where}
          ORDER BY C.ID DESC",
        $binds
    ) ?: []);
}

function eppClmMonthRows(string $month): array
{
    return eppClmRows("TRUNC(C.TRAN_DATE, 'MM') = TO_DATE(:p_mon, 'YYYY-MM')", [':p_mon' => $month]);
}

function eppClmYearList(): array
{
    [, $fr, $to] = eppPoYear();
    if ($fr === '' || $to === '') {
        return [];
    }
    return eppClmRows(
        "C.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')",
        [':p_fr' => $fr, ':p_to' => $to],
        true
    );
}

/* ---------------------------------------------------------------- the claim */

/** The claim (with TeamSDL's claim), or null. */
function eppClmRow(string $id): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $r = multiRec(
        "SELECT TO_CHAR(C.ID) AS ID, C.CLAIM_ID, NVL(S.CLAIM_NO, C.CLAIM_NO) AS CLAIM_NO, TO_CHAR(C.TRAN_DATE, 'YYYY-MM-DD') AS DT,
                NVL(TRIM(C.CLAIM_TYPE), S.CLAIM_TYPE) AS CLAIM_TYPE, C.CUST_CODE, CU.CUST_NAME, C.SITE_CODE, C.REMARKS,
                " . eppClmNum('NVL(C.NET_AMT, 0)') . " AS NET, " . eppClmNum('NVL(C.TAX_AMT, 0)') . " AS TAX,
                NVL(GET_EMP_NAME(C.EMP_CODE_APRV), C.EMP_CODE_APRV) AS APRV_NAME, C.EMP_CODE_HO, C.TRAN_ID_CRN,
                NVL(TRIM(C.STATUS), 'N') AS ST, NVL(TRIM(C.CLAIM_FLAG), 'N') AS FLAG,
                TO_CHAR(C.ITEM_RCP_DATE, 'YYYY-MM-DD') AS RCP, C.LR_NO, TO_CHAR(C.LR_DATE, 'YYYY-MM-DD') AS LR_DT,
                TO_CHAR(C.NO_ART) AS NO_ART, C.TRANS_CODE, T.TRAN_NAME, TO_CHAR(C.CONF_DATE, 'YYYY-MM-DD') AS CONF,
                S.CLAIM_BY, NVL(GET_EMP_NAME(S.CLAIM_BY), S.CLAIM_BY) AS CLAIM_BY_NAME, S.REMARK, TRIM(S.STATUS) AS SFM_ST,
                TO_CHAR(S.CLAIM_DATE, 'DD-Mon-YYYY') AS CLAIM_DT,
                (SELECT COUNT(*) FROM teamsdl.SFM_STK_CLAIM_DOC D WHERE TO_CHAR(D.CLAIM_ID) = C.CLAIM_ID) AS DOCS,
                TO_CHAR(C.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, NVL(GET_EMP_NAME(C.CHG_BY), C.CHG_BY) AS BY_NAME
           FROM BCS_STK_CLAIM C
           LEFT JOIN BCS_CUSTOMER CU ON CU.CUST_CODE = C.CUST_CODE
           LEFT JOIN teamsdl.SFM_STK_CLAIM S ON TO_CHAR(S.ID) = C.CLAIM_ID
           LEFT JOIN BCS_TRANSPORTER T ON T.TRAN_CODE = C.TRANS_CODE
          WHERE C.ID = TO_NUMBER(:p_id)",
        [':p_id' => $id]
    );
    return $r[0] ?? null;
}

/** The claim's header for the page. */
function eppClmHeader(array $c): array
{
    $st = eppSoT($c['ST']);
    $type = eppSoT($c['CLAIM_TYPE']);
    $site = eppSoT($c['SITE_CODE']);
    $net = (float)eppPoNumText($c['NET']);
    return [
        'id'          => (string)$c['ID'],
        'claimId'     => eppSoT($c['CLAIM_ID']),
        'claimNo'     => eppSoT($c['CLAIM_NO']),
        'date'        => (string)$c['DT'],
        'type'        => $type,
        'typeText'    => EPP_CLM_TYPES[$type] ?? $type,
        'customer'    => eppSoT($c['CUST_CODE']) . ' - ' . eppSoT($c['CUST_NAME']),
        'custCode'    => eppSoT($c['CUST_CODE']),
        'site'        => $site,
        'siteText'    => EPP_CLM_SITES[$site] ?? $site,
        'claimBy'     => eppSoT($c['CLAIM_BY_NAME']),
        'claimDate'   => eppSoT($c['CLAIM_DT']),
        'authorizedBy'=> eppSoT($c['APRV_NAME']),
        'remarks'     => eppSoT($c['REMARK']),
        'mgrRemarks'  => eppSoT($c['REMARKS']),
        'net'         => eppSdpMoney($net),
        'tax'         => eppSdpMoney($c['TAX']),
        'status'      => $st,
        'statusText'  => eppClmStatusText($st, eppSoT($c['TRAN_ID_CRN']), $net),
        'docPending'  => $st === 'N' && eppSoT($c['SFM_ST']) === 'U',
        'docs'        => (int)$c['DOCS'],
        'fullSettlement' => eppSoT($c['FLAG']) === 'Y',
        'receivedOn'  => (string)($c['RCP'] ?? ''),
        'lrNo'        => eppSoT($c['LR_NO']),
        'lrDate'      => (string)($c['LR_DT'] ?? ''),
        'articles'    => eppSoT($c['NO_ART']),
        'transporter' => eppSoT($c['TRANS_CODE']),
        'transporterText' => eppSoT($c['TRAN_NAME']),
        'creditNotes' => eppSoT($c['TRAN_ID_CRN']),
        'confirmedOn' => (string)($c['CONF'] ?? ''),
        'changedOn'   => eppSoT($c['CHG_TXT']),
        'changedBy'   => eppSoT($c['BY_NAME']),
    ];
}

/** The claim's item rows. */
function eppClmDetRows(string $claimId, string $detId = ''): array
{
    $one = $detId !== '' ? ' AND D.ID = TO_NUMBER(:p_det)' : '';
    $b = [':p_cid' => $claimId] + ($detId !== '' ? [':p_det' => $detId] : []);
    return multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.ITEM_CODE, I.DESCR, D.INVOICE_NO, " . eppClmNum('NVL(D.QUANTITY, 0)') . " AS QTY, D.LOT_NO,
                " . eppClmNum('D.RATE') . " AS MRP, " . eppClmNum('D.RATE_STDUOM') . " AS RT, D.SCHEME_CODE,
                " . eppClmNum('NVL(D.SCHEME_DISC, 0)') . " AS SD, D.TAX_CHAP, D.TAX_CLASS, D.TAX_ENV,
                " . eppClmNum('NVL(D.TAX_AMT, 0)') . " AS TX, " . eppClmNum('NVL(D.NET_AMT, 0)') . " AS NA,
                TO_CHAR(D.MFG_DATE, 'YYYY-MM') AS MFG, TO_CHAR(D.EXP_DATE, 'YYYY-MM') AS EXP, D.SITE_CODE,
                NVL(TRIM(D.STATUS), 'N') AS ST, TO_CHAR(NVL(I.SHELF_LIFE, 0)) AS SL,
                (SELECT TO_CHAR(MAX(B.MFG_DATE), 'YYYY-MM') FROM BCS_STOCK_BALANCE B
                  WHERE B.ITEM_CODE = D.ITEM_CODE AND B.LOT_NO = D.LOT_NO) AS SMFG,
                (SELECT TO_CHAR(MAX(B.EXP_DATE) KEEP (DENSE_RANK LAST ORDER BY B.MFG_DATE NULLS FIRST), 'YYYY-MM') FROM BCS_STOCK_BALANCE B
                  WHERE B.ITEM_CODE = D.ITEM_CODE AND B.LOT_NO = D.LOT_NO) AS SEXP,
                (SELECT MAX(V.SITE_CODE) FROM BCS_SO_INVOICE V WHERE V.INVOICE_ID = D.INVOICE_NO) AS INV_SITE
           FROM BCS_STK_CLAIM_DET D LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.CLAIM_ID = :p_cid{$one}
          ORDER BY D.INVOICE_NO, D.ID",
        $b
    ) ?: [];
}

/** The site a line's amounts are worked out at: a sale return's invoice site, else the line's. */
function eppClmLineSite(array $c, array $d): string
{
    return eppSoT($c['CLAIM_TYPE']) === 'SR' ? eppSoT($d['INV_SITE']) : eppSoT($d['SITE_CODE']);
}

/** A line's expiry month (the line's, the lot's stock, or mfg + shelf life - 1) and its months from the claim month. */
function eppClmExpiry(array $c, array $d, ?string $exp = null, ?string $mfg = null): array
{
    $exp = $exp ?? eppSoT($d['EXP']);
    $mfg = $mfg ?? eppSoT($d['MFG']);
    $eff = $exp !== '' ? $exp : eppSoT($d['SEXP']);
    if ($eff === '') {
        $m = $mfg !== '' ? $mfg : eppSoT($d['SMFG']);
        $eff = $m !== '' ? eppClmAddMonths($m, (int)$d['SL'] - 1) : '';
    }
    $months = $eff !== '' ? eppClmMonthsBetween(substr((string)$c['DT'], 0, 7), $eff) : null;
    // above 0: fine; above -7: near expiry; else (or no date, as the old page): expired
    $kind = $months === null ? 'expired' : ($months > 0 ? 'ok' : ($months > -7 ? 'near' : 'expired'));
    return [$eff, $months, $kind];
}

/** The MRP list price of a lot at a site (1GMRP, or 2GMRP for an SHL site). */
function eppClmListMrp(string $site, string $item, string $lot): string
{
    static $cache = [];
    if ($site === '' || $lot === '') {
        return '';
    }
    $pl = eppSoFin($site)[0] === 'SHL' ? '2GMRP' : '1GMRP';
    $k = "{$pl}|{$item}|{$lot}";
    if (!array_key_exists($k, $cache)) {
        $cache[$k] = eppSdpLotPrice($pl, $item, $lot);
    }
    return eppSdpN($cache[$k], 2);
}

/** The claim's lines for the page, with the amounts by kind (as the old page's totals). */
function eppClmLines(array $c): array
{
    $lines = [];
    $sum = ['near' => 0.0, 'expired' => 0.0, 'salable' => 0.0, 'deleted' => 0.0];
    $full = eppSoT($c['FLAG']) === 'Y';
    $siteItems = [];
    foreach (eppClmDetRows(eppSoT($c['CLAIM_ID'])) as $d) {
        $st = eppSoT($d['ST']);
        $site = eppClmLineSite($c, $d);
        $item = eppSoT($d['ITEM_CODE']);
        [$exp, $months, $kind] = eppClmExpiry($c, $d);
        $net = (float)eppPoNumText($d['NA']);
        if (in_array($st, ['D', 'S'], true)) {
            $sum['deleted'] += $net;
        } elseif ($kind === 'ok' || $full) {
            $sum['salable'] += $net;
        } elseif ($kind === 'near') {
            $sum['near'] += $net;
        } else {
            $sum['expired'] += $net;
        }
        $k = "{$site}|{$item}";
        if ($site !== '' && !array_key_exists($k, $siteItems)) {
            $siteItems[$k] = !empty(multiRec(
                "SELECT 1 AS OK FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site AND ROWNUM = 1",
                [':p_item' => $item, ':p_site' => $site]
            ));
        }
        $mrp = eppPoNumText($d['MRP']);
        $listMrp = eppClmListMrp($site, $item, eppSoT($d['LOT_NO']));
        $lines[] = [
            'id'         => (string)$d['ID'],
            'itemCode'   => $item,
            'descr'      => eppSoT($d['DESCR']),
            'invoice'    => eppSoT($d['INVOICE_NO']),
            'lot'        => eppSoT($d['LOT_NO']),
            'mfg'        => eppSoT($d['MFG']),
            'exp'        => $exp,
            'expSaved'   => eppSoT($d['EXP']) !== '',
            'months'     => $months,
            'expiry'     => $kind,
            'mrp'        => $mrp === '' ? '' : eppSdpN($mrp, 2),
            'listMrp'    => $listMrp,
            'mrpDiffers' => $mrp !== '' && $listMrp !== '' && abs((float)$mrp - (float)$listMrp) > 0.001,
            'rate'       => eppPoNumText($d['RT']) === '' ? '' : eppSdpN(eppPoNumText($d['RT']), 2),
            'qty'        => eppSdpQty(eppPoNumText($d['QTY'])),
            'scheme'     => eppSoT($d['SCHEME_CODE']),
            'schemeDisc' => eppSdpMoney(eppPoNumText($d['SD'])),
            'taxEnv'     => eppSoT($d['TAX_ENV']),
            'taxAmt'     => eppSdpMoney(eppPoNumText($d['TX'])),
            'net'        => eppSdpMoney($net),
            'site'       => $site,
            'lineSite'   => eppSoT($d['SITE_CODE']),
            'siteItem'   => $site === '' || ($siteItems["{$site}|{$item}"] ?? true),
            'status'     => $st,
            'statusText' => EPP_CLM_LINE_STATUS[$st] ?? $st,
        ];
    }
    return [$lines, array_map('eppSdpMoney', $sum)];
}

/** The claim for the page: {claim, lines, totals}. */
function eppClmLoad(string $id): ?array
{
    $c = eppClmRow($id);
    if (!$c) {
        return null;
    }
    [$lines, $totals] = eppClmLines($c);
    return ['claim' => eppClmHeader($c), 'lines' => $lines, 'totals' => $totals];
}

/** NET_AMT / TAX_AMT of the Not Salable lines, and their one site (SITE_CODE_REF), as the old updateTotal. */
function eppClmUpdateTotal(array $c): void
{
    $cid = eppSoT($c['CLAIM_ID']);
    $sites = multiRec("SELECT DISTINCT SITE_CODE FROM BCS_STK_CLAIM_DET WHERE CLAIM_ID = :p_cid AND STATUS = 'N'", [':p_cid' => $cid]) ?: [];
    $b = [':p_cid' => $cid, ':p_cid2' => $cid, ':p_cid3' => $cid, ':p_ref' => count($sites) === 1 ? eppSoT($sites[0]['SITE_CODE']) : null];
    eppTaskExec(
        "UPDATE BCS_STK_CLAIM
            SET TAX_AMT = (SELECT NVL(SUM(TAX_AMT), 0) FROM BCS_STK_CLAIM_DET WHERE CLAIM_ID = :p_cid AND STATUS = 'N'),
                NET_AMT = (SELECT NVL(SUM(NET_AMT), 0) FROM BCS_STK_CLAIM_DET WHERE CLAIM_ID = :p_cid2 AND STATUS = 'N'),
                SITE_CODE_REF = :p_ref
          WHERE CLAIM_ID = :p_cid3",
        $b
    );
}

/** Marks the claim changed. */
function eppClmTouch(string $id, string $empCode): void
{
    $b = [':p_by' => eppSoBy($empCode), ':p_id' => $id];
    eppTaskExec("UPDATE BCS_STK_CLAIM SET CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $b);
}

/* ---------------------------------------------------------------- the step and its task */

/**
 * The open claim task the user works on, for an action of the page: [task, claim row, step]. Stops with a 4xx response
 * when the task isn't the user's, isn't open, or is out of step with the claim.
 */
function eppClmTaskFor(string $taskId, string $empCode, string $claimId = ''): array
{
    $task = eppTaskLoad($taskId, $empCode);
    if (!$task || !in_array($task['group'], eppClmGroups(), true)) {
        apiResponse(false, "This claim task wasn't found.", null, 404);
    }
    if ($claimId !== '' && $task['tranCode'] !== $claimId) {
        apiResponse(false, "This task is for another claim.", null, 400);
    }
    if ($task['status'] !== 'O') {
        apiResponse(false, "This task is already closed.", null, 409);
    }
    if (!$task['canDecide']) {
        apiResponse(false, "This claim task isn't yours.", null, 403);
    }
    $c = eppClmRow($task['tranCode']);
    if (!$c) {
        apiResponse(false, "This claim no longer exists.", null, 404);
    }
    $st = eppSoT($c['ST']);
    if ((EPP_CLM_TASKS[$st] ?? '') !== $task['group']) {
        $what = EPP_CLM_STATUS[$st] ?? $st;
        apiResponse(false, "This claim is at {$what} now, so this task is out of date.", null, 409);
    }
    return [$task, $c, $st];
}

/** The step's buttons for the page. */
function eppClmStepInfo(string $st): array
{
    return [
        'step'       => $st,
        'canEditLines' => in_array($st, ['N', 'T', 'Y'], true),
        'canAddItem' => $st === 'T',
        'canMark'    => $st === 'T',
        'canDelete'  => $st === 'Y',
        'canReceipt' => $st === 'T',
        'canSettle'  => $st === 'Y',
        'canReject'  => in_array($st, ['N', 'P'], true),
        'action'     => ['N' => 'Release', 'T' => 'Send For Authorization', 'P' => 'Confirm', 'Y' => 'Confirm', 'C' => 'Close Task'][$st] ?? '',
    ];
}

/** The store employees a claim can be released to: [{value, label}]. */
function eppClmStoreEmps(): array
{
    $out = [];
    foreach (array_keys(EPP_CLM_STORE) as $e) {
        $name = eppSoT(multiRec("SELECT GET_EMP_NAME(:p_e) AS N FROM DUAL", [':p_e' => (string)$e])[0]['N'] ?? '');
        $out[] = ['value' => (string)$e, 'label' => ($name !== '' ? $name : (string)$e) . " ({$e})"];
    }
    return $out;
}

/** The credit notes the accounts can pick (as the old page): the customer's notes, and the line sites' PO vouchers of a year. */
function eppClmCreditNotes(array $c): array
{
    $cust = eppSoT($c['CUST_CODE']);
    $sites = array_values(array_filter(array_map(
        fn($r) => eppSoT($r['SITE_CODE']),
        multiRec("SELECT DISTINCT SITE_CODE FROM BCS_STK_CLAIM_DET WHERE CLAIM_ID = :p_cid", [':p_cid' => eppSoT($c['CLAIM_ID'])]) ?: []
    )));
    $b = [':p_c1' => $cust, ':p_c2' => $cust];
    $vouch = '';
    if ($sites) {
        $names = [];
        foreach ($sites as $i => $s) {
            $names[] = ":p_s{$i}";
            $b[":p_s{$i}"] = $s;
        }
        $vouch = " UNION SELECT TRAN_ID FROM BCS_PO_VOUCHER WHERE SITE_CODE IN (" . implode(', ', $names) . ")
                     AND TRAN_DATE >= ADD_MONTHS(TRUNC(SYSDATE), -12)";
    }
    return eppPoOptions(
        "SELECT TRAN_ID AS V, TRAN_ID AS D FROM (
            SELECT TRAN_ID FROM BCS_MISC_DRCR_RCP WHERE SUNDRY_CODE = :p_c1 AND SUNDRY_TYPE = 'C'
            UNION SELECT TRAN_ID FROM BCS_DRCR_RCP WHERE CUST_CODE = :p_c2{$vouch}
         ) WHERE TRAN_ID IS NOT NULL ORDER BY 1 DESC",
        $b
    );
}

/** Transporters for the receipt: [{value, label}]. */
function eppClmTransporters(): array
{
    return eppPoOptions(
        "SELECT TRAN_CODE AS V, TRAN_CODE || ' - ' || TRAN_NAME AS D FROM BCS_TRANSPORTER WHERE STATUS = 'A' ORDER BY TRAN_NAME"
    );
}

/* ---------------------------------------------------------------- documents and log */

/** TeamSDL's documents of the claim: [{id, type, name, url}]. */
function eppClmDocs(array $c): array
{
    return array_map(fn($r) => [
        'id'   => (string)$r['ID'],
        'type' => eppSoT($r['DOC_TYPE']),
        'name' => eppSoT($r['DOC_NAME']),
        'url'  => eppSoT($r['DOC_PATH']) === '' ? '' : EPP_CLM_DOC_URL . ltrim(eppSoT($r['DOC_PATH']), '/'),
    ], multiRec(
        "SELECT TO_CHAR(ID) AS ID, DOC_TYPE, DOC_NAME, DOC_PATH FROM teamsdl.SFM_STK_CLAIM_DOC WHERE TO_CHAR(CLAIM_ID) = :p_cid ORDER BY ID",
        [':p_cid' => eppSoT($c['CLAIM_ID'])]
    ) ?: []);
}

/** The claim's log, latest first: EPP's task steps, TeamSDL's manager approvals, and the claim itself. */
function eppClmLog(array $c): array
{
    $out = [];
    $groups = eppClmGroups();
    $names = [];
    $b = [':p_id' => (string)$c['ID']];
    foreach ($groups as $i => $g) {
        $names[] = ":p_g{$i}";
        $b[":p_g{$i}"] = $g;
    }
    $acts = ['O' => 'Assigned', 'C' => 'Done', 'X' => 'Rejected'];
    foreach (multiRec(
        "SELECT TO_CHAR(L.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS DT, TO_CHAR(L.CHG_ON, 'YYYYMMDDHH24MISS') AS K,
                NVL(GET_EMP_NAME(L.CHG_BY), L.CHG_BY) AS NM, NVL(GET_EMP_NAME(L.EMP_CODE_FOR), L.EMP_CODE_FOR) AS TO_NM,
                L.REMARKS, L.STATUS, M.TASK_DESC
           FROM BCS_USER_TASKS_LOG L JOIN BCS_TASK_MASTER M ON M.ID = L.TASK_ID
          WHERE L.TRAN_CODE = :p_id AND LOWER(TRIM(M.TASK_GRP)) IN (" . implode(', ', $names) . ")
          ORDER BY L.CHG_ON DESC",
        $b
    ) ?: [] as $r) {
        $st = eppSoT($r['STATUS']);
        $out[] = [
            'on' => eppSoT($r['DT']), 'key' => eppSoT($r['K']), 'step' => eppSoT($r['TASK_DESC']),
            'action' => $acts[$st] ?? $st, 'by' => eppSoT($r['NM']), 'to' => eppSoT($r['TO_NM']), 'remarks' => eppSoT($r['REMARKS']),
        ];
    }
    foreach (multiRec(
        "SELECT TO_CHAR(T.TASK_DATE, 'DD-Mon-YYYY HH:MI AM') AS DT, TO_CHAR(T.TASK_DATE, 'YYYYMMDDHH24MISS') AS K,
                TRIM(E.FNAME || ' ' || E.LNAME) AS NM, TRIM(F.FNAME || ' ' || F.LNAME) AS TO_NM, T.REMARKS
           FROM teamsdl.SFM_USER_TASKS T
           LEFT JOIN teamsdl.SFM_EMPLOYEE_INFO E ON E.ID = T.EMP_ID
           LEFT JOIN teamsdl.SFM_EMPLOYEE_INFO F ON F.ID = T.EMP_ID_FOR
          WHERE TO_CHAR(T.TRAN_ID) = :p_cid AND T.TASK_GROUP = 'StkClaimAuth'
          ORDER BY T.ID DESC",
        [':p_cid' => eppSoT($c['CLAIM_ID'])]
    ) ?: [] as $r) {
        $out[] = [
            'on' => eppSoT($r['DT']), 'key' => eppSoT($r['K']), 'step' => 'TeamSDL Approval', 'action' => '',
            'by' => eppSoT($r['NM']), 'to' => eppSoT($r['TO_NM']), 'remarks' => eppSoT($r['REMARKS']),
        ];
    }
    usort($out, fn($a, $b) => strcmp($b['key'], $a['key']));
    $out[] = [
        'on' => eppSoT($c['CLAIM_DT']), 'key' => '', 'step' => 'Claim', 'action' => 'Submitted',
        'by' => eppSoT($c['CLAIM_BY_NAME']), 'to' => '', 'remarks' => eppSoT($c['REMARK']),
    ];
    return array_map(function ($r) {
        unset($r['key']);
        return $r;
    }, $out);
}

/* ---------------------------------------------------------------- an item's options and amounts */

/** The invoice's sale order line: {chap, class, env, scheme, orderIso}, or []. */
function eppClmInvoiceLine(string $invoice, string $item): array
{
    if ($invoice === '') {
        return [];
    }
    $r = multiRec(
        "SELECT * FROM (
            SELECT SD.TAX_CHAP, SD.TAX_CLASS, SD.TAX_ENV, SD.SCHEME_CODE, TO_CHAR(SO.ORDER_DATE, 'YYYY-MM-DD') AS ORD
              FROM BCS_DESPATCH_DETAILS DD
              JOIN BCS_SO_DETAILS SD ON SD.ID = DD.SODET_ID
              LEFT JOIN BCS_SALES_ORDER SO ON SO.SALE_ORDER = SD.SALE_ORDER
             WHERE DD.DESP_ID = :p_inv AND DD.ITEM_CODE = :p_item
         ) WHERE ROWNUM = 1",
        [':p_inv' => $invoice, ':p_item' => $item]
    )[0] ?? null;
    return $r ? [
        'chap' => eppSoT($r['TAX_CHAP']), 'class' => eppSoT($r['TAX_CLASS']), 'env' => eppSoT($r['TAX_ENV']),
        'scheme' => eppSoT($r['SCHEME_CODE']), 'orderIso' => (string)($r['ORD'] ?? ''),
    ] : [];
}

/** A line's tax chapter and class at a site: the sale return's invoice line first, else the site's, else the saved ones. */
function eppClmTaxKeys(array $c, array $d, string $site, string $invoice): array
{
    $item = eppSoT($d['ITEM_CODE']);
    $inv = eppClmInvoiceLine($invoice, $item);
    $siteChap = $site !== '' ? eppSoSiteItem($site, $item)['taxChap'] : '';
    $siteClass = $site !== '' ? eppSoTaxClass($site, eppSoT($c['CUST_CODE'])) : '';
    $sr = eppSoT($c['CLAIM_TYPE']) === 'SR';
    $pick = fn(array $vals) => array_values(array_filter($vals, fn($v) => $v !== ''))[0] ?? '';
    return [
        $sr ? $pick([$inv['chap'] ?? '', $siteChap, eppSoT($d['TAX_CHAP'])]) : $pick([$siteChap, eppSoT($d['TAX_CHAP']), $inv['chap'] ?? '']),
        $sr ? $pick([$inv['class'] ?? '', $siteClass, eppSoT($d['TAX_CLASS'])]) : $pick([$siteClass, eppSoT($d['TAX_CLASS']), $inv['class'] ?? '']),
        $inv,
    ];
}

/** Tax environments from the site's state to the customer's for the chapter / class, and 5S086 (as the old page). */
function eppClmTaxEnvs(array $c, string $site, string $chap, string $class): array
{
    if ($site === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT V, D FROM (
            SELECT DISTINCT E.TAX_ENV AS V, E.TAX_ENV || ' - ' || E.DESCR AS D
              FROM BCS_TAX_ENVIRONMENTS E JOIN BCS_TAX_ENV_STATE S ON S.TAX_ENV = E.TAX_ENV
             WHERE S.STATE_CODE_FR = (SELECT X.STATE_CODE FROM BCS_SITE X WHERE X.SITE_CODE = :p_site)
               AND S.STATE_CODE_TO = (SELECT U.STATE_CODE FROM BCS_CUSTOMER U WHERE U.CUST_CODE = :p_cust)
               AND S.TAX_CLASS = NVL(:p_cls, S.TAX_CLASS) AND S.TAX_CHAP = NVL(:p_chap, S.TAX_CHAP) AND E.STATUS = 'A'
            UNION
            SELECT E.TAX_ENV, E.TAX_ENV || ' - ' || E.DESCR FROM BCS_TAX_ENVIRONMENTS E WHERE E.TAX_ENV = :p_extra
         ) ORDER BY 1",
        [
            ':p_site' => $site, ':p_cust' => eppSoT($c['CUST_CODE']), ':p_cls' => $class === '' ? null : $class,
            ':p_chap' => $chap === '' ? null : $chap, ':p_extra' => EPP_CLM_EXTRA_ENV,
        ]
    );
}

/** The item's schemes at the site on the claim date (as the old page): [{value, label}]. */
function eppClmSchemes(array $c, string $site, string $item): array
{
    if ($site === '') {
        return [];
    }
    return eppPoOptions(
        "SELECT D.BOM_CODE AS V, D.BOM_CODE || ' - ' || MAX(M.DESCR) AS D
           FROM BCS_SCHEME_DETAILS D
           JOIN BCS_SCHEME_MASTER M ON M.BOM_CODE = D.BOM_CODE
           JOIN BCS_SCHEME_SITES S ON S.SCHEME_CODE = D.BOM_CODE AND S.SITE_CODE = :p_site
          WHERE D.ITEM_CODE = :p_item AND TO_DATE(:p_dt, 'YYYY-MM-DD') BETWEEN M.EFF_FROM AND M.VALID_UPTO
          GROUP BY D.BOM_CODE
          ORDER BY 1",
        [':p_site' => $site, ':p_item' => $item, ':p_dt' => (string)$c['DT']]
    );
}

/** The customer's invoices with the item and lot, latest first: [{value, label}]. */
function eppClmInvoices(array $c, string $item, string $lot): array
{
    return eppPoOptions(
        "SELECT V, V AS D FROM (
            SELECT I.INVOICE_ID AS V, MAX(I.ID) AS K
              FROM BCS_SO_INVOICE I JOIN BCS_DESPATCH_DETAILS D ON D.INVOICE_ID = I.INVOICE_ID
             WHERE I.CUST_CODE = :p_cust AND D.ITEM_CODE = :p_item AND (:p_lot IS NULL OR D.LOT_NO = :p_lot2)
             GROUP BY I.INVOICE_ID
         ) ORDER BY K DESC",
        [':p_cust' => eppSoT($c['CUST_CODE']), ':p_item' => $item, ':p_lot' => $lot === '' ? null : $lot, ':p_lot2' => $lot]
    );
}

/** The lot's mfg / exp month from the stock (latest mfg): [mfg, exp]. */
function eppClmLotDates(string $item, string $lot): array
{
    if ($lot === '') {
        return ['', ''];
    }
    $r = multiRec(
        "SELECT TO_CHAR(MAX(MFG_DATE), 'YYYY-MM') AS MFG,
                TO_CHAR(MAX(EXP_DATE) KEEP (DENSE_RANK LAST ORDER BY MFG_DATE NULLS FIRST), 'YYYY-MM') AS EXP
           FROM BCS_STOCK_BALANCE WHERE ITEM_CODE = :p_item AND LOT_NO = :p_lot",
        [':p_item' => $item, ':p_lot' => $lot]
    )[0] ?? [];
    return [eppSoT($r['MFG'] ?? ''), eppSoT($r['EXP'] ?? '')];
}

/** One item row of the claim, or a 404. */
function eppClmDet(array $c, string $detId): array
{
    $d = ctype_digit($detId) ? (eppClmDetRows(eppSoT($c['CLAIM_ID']), $detId)[0] ?? null) : null;
    if (!$d) {
        apiResponse(false, "This item is no longer in the claim.", null, 404);
    }
    return $d;
}

/**
 * The item form's options for a site / lot: {sites, invoices, schemes, taxEnvs, lotRate, listMrp, stockMfg, stockExp,
 * taxChap, taxClass, site, sr}. $site / $lot: what the form has now (null: the line's).
 */
function eppClmLineOptions(array $c, array $d, string $empCode, ?string $site = null, ?string $lot = null, ?string $invoice = null): array
{
    $sr = eppSoT($c['CLAIM_TYPE']) === 'SR';
    $item = eppSoT($d['ITEM_CODE']);
    $lot = $lot ?? eppSoT($d['LOT_NO']);
    $invoice = $invoice ?? eppSoT($d['INVOICE_NO']);
    if ($sr) {
        $site = eppSoT(multiRec("SELECT MAX(SITE_CODE) AS S FROM BCS_SO_INVOICE WHERE INVOICE_ID = :p_inv", [':p_inv' => $invoice])[0]['S'] ?? '');
    } else {
        $site = $site ?? eppSoT($d['SITE_CODE']);
    }
    [$chap, $class] = eppClmTaxKeys($c, $d, $site, $invoice);
    $pl = $site !== '' ? eppSoT(multiRec(
        "SELECT PRICE_LIST FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_cust AND SITE_CODE = :p_site",
        [':p_cust' => eppSoT($c['CUST_CODE']), ':p_site' => $site]
    )[0]['PRICE_LIST'] ?? '') : '';
    [$smfg, $sexp] = eppClmLotDates($item, $lot);
    return [
        'sr'       => $sr,
        'site'     => $site,
        'sites'    => $sr ? [] : eppVndUserSites($empCode),
        'invoices' => eppClmInvoices($c, $item, $lot),
        'schemes'  => eppClmSchemes($c, $site, $item),
        'taxEnvs'  => eppClmTaxEnvs($c, $site, $chap, $class),
        'taxChap'  => $chap,
        'taxClass' => $class,
        'lotRate'  => $pl !== '' && $lot !== '' ? eppSdpN(eppSdpLotPrice($pl, $item, $lot), 2) : '',
        'listMrp'  => eppClmListMrp($site, $item, $lot),
        'stockMfg' => $smfg,
        'stockExp' => $sexp,
    ];
}

/** Checks the item form: {site, invoice, lot, mfg, exp, mrp, rate, qty, scheme, taxEnv} cleaned; errors stop with a 400. */
function eppClmCheckLine(array $c, array $d, array $in, string $empCode): array
{
    $sr = eppSoT($c['CLAIM_TYPE']) === 'SR';
    $e = [];
    $v = [
        'site'    => $sr ? '' : mb_strtoupper(eppSoT($in['site'] ?? '')),
        'invoice' => mb_strtoupper(eppSoT($in['invoice'] ?? '')),
        'lot'     => mb_strtoupper(eppSoT($in['lot'] ?? '')),
        'mfg'     => eppSoT($in['mfg'] ?? ''),
        'exp'     => eppSoT($in['exp'] ?? ''),
        'scheme'  => eppSoT($in['scheme'] ?? ''),
        'taxEnv'  => eppSoT($in['taxEnv'] ?? ''),
    ];
    foreach (['mrp' => 'MRP', 'rate' => 'rate', 'qty' => 'quantity'] as $k => $label) {
        $raw = eppSoT($in[$k] ?? '');
        $n = $raw === '' ? '0' : eppPoNum($raw, $k === 'qty' ? 3 : 2);
        if ($n === '') {
            $e[$k] = "Please enter a valid {$label} (0 or more).";
        }
        $v[$k] = $n === '' ? '0' : $n;
    }
    foreach (['mfg' => 'mfg', 'exp' => 'expiry'] as $k => $label) {
        if ($v[$k] !== '' && eppClmMonth($v[$k]) === '') {
            $e[$k] = "Please choose a valid {$label} month.";
        }
    }
    if ($v['mfg'] !== '' && $v['exp'] !== '' && !$e && $v['exp'] < $v['mfg']) {
        $e['exp'] = "The expiry month can't be before the mfg month.";
    }
    if (mb_strlen($v['lot']) > 15) {
        $e['lot'] = "The lot number can be at most 15 characters.";
    }
    if (!$sr && $v['site'] !== '' && !in_array($v['site'], array_column(eppVndUserSites($empCode), 'value'), true)) {
        $e['site'] = "You don't work in site {$v['site']}.";
    }
    $opts = eppClmLineOptions($c, $d, $empCode, $v['site'], $v['lot'], $v['invoice']);
    if ($v['invoice'] !== '' && $v['invoice'] !== eppSoT($d['INVOICE_NO'])
        && !in_array($v['invoice'], array_column($opts['invoices'], 'value'), true)) {
        $e['invoice'] = "Invoice {$v['invoice']} of this customer doesn't have this item and lot.";
    }
    // no site: no amounts, so the scheme / tax environment aren't checked
    if ($opts['site'] !== '' && $v['scheme'] !== '' && $v['scheme'] !== eppSoT($d['SCHEME_CODE'])
        && !in_array($v['scheme'], array_column($opts['schemes'], 'value'), true)) {
        $e['scheme'] = "This scheme isn't open for the item at the site.";
    }
    if ($opts['site'] !== '' && $v['taxEnv'] !== '' && $v['taxEnv'] !== eppSoT($d['TAX_ENV'])
        && !in_array($v['taxEnv'], array_column($opts['taxEnvs'], 'value'), true)) {
        $e['taxEnv'] = "This tax environment isn't set up from the site to the customer.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    return [$v, $opts];
}

/**
 * Works out and saves an item's amounts and tax rows (BCS_STK_CLAIM_TAX); returns {schemeDisc, taxAmt, net, error}.
 * The caller rolls back when it's only a preview.
 */
function eppClmAmounts(array $c, array $d, array $v, array $opts, string $empCode, bool $taxToday = false): array
{
    $id = (string)$c['ID'];
    $detId = (string)$d['ID'];
    $item = eppSoT($d['ITEM_CODE']);
    $site = $opts['site'];
    $b = [':p_id' => $id, ':p_det' => $detId];
    eppTaskExec("DELETE FROM BCS_STK_CLAIM_TAX WHERE TRAN_ID = :p_id AND TAX_ON = :p_det", $b);
    $b = [':p_id' => $id, ':p_ref' => EPP_CLM_TAX_REF, ':p_det' => $detId];
    eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id AND TRAN_REF = :p_ref AND TAX_ON = :p_det", $b);

    $qty = (float)$v['qty'];
    $rate = (float)$v['rate'];
    if ($site === '') {
        return ['schemeDisc' => 0.0, 'taxAmt' => 0.0, 'net' => 0.0, 'error' => ''];
    }
    [$factor, $perF] = eppSdpScheme($v['scheme'], $item);
    $disc = eppSdpDisc($qty, $rate, $factor, $perF);
    $taxable = round($rate * $qty - $disc, 2);
    $tax = 0.0;
    $error = '';
    if ($v['taxEnv'] !== '' && $qty > 0 && $rate > 0) {
        // Claims - Expired works the tax out on today, as the old page
        $orderIso = $taxToday ? '' : (eppClmInvoiceLine($v['invoice'], $item)['orderIso'] ?? '');
        $t = eppSdpTaxIns(
            $id, $orderIso !== '' ? $orderIso : date('Y-m-d'), $item, $v['lot'], $site, $opts['taxChap'], $opts['taxClass'],
            $v['taxEnv'], $taxable, $taxable, $detId, eppSoBy($empCode), EPP_CLM_TAX_REF
        );
        if ($t === null) {
            $error = "The tax of {$item} couldn't be worked out for this tax environment.";
        } else {
            $tax = $t;
            $b = [':p_id' => $id, ':p_ref' => EPP_CLM_TAX_REF, ':p_det' => $detId];
            eppTaskExec(
                "INSERT INTO BCS_STK_CLAIM_TAX (" . EPP_CLM_TAX_COLS . ")
                 SELECT " . EPP_CLM_TAX_COLS . " FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id AND TRAN_REF = :p_ref AND TAX_ON = :p_det",
                $b
            );
            $b = [':p_id' => $id, ':p_ref' => EPP_CLM_TAX_REF, ':p_det' => $detId];
            eppTaskExec("DELETE FROM BCS_TAX_TRAN WHERE TRAN_ID = :p_id AND TRAN_REF = :p_ref AND TAX_ON = :p_det", $b);
        }
    }
    return ['schemeDisc' => $disc, 'taxAmt' => $tax, 'net' => round($taxable + $tax, 2), 'error' => $error];
}

/**
 * Saves an item of the claim (steps N / T / Y). HO's save (N / Y) also sets it Expired / Not Salable by its expiry.
 * $st 'E' (Claims - Expired): an Expired item of a closed claim; it stays Expired and the claim's total isn't changed
 * (only Not Salable items count in it), as the old page.
 */
function eppClmSaveLine(array $c, string $st, string $detId, array $in, string $empCode): void
{
    $d = eppClmDet($c, $detId);
    if ($st === 'E' && eppSoT($d['ST']) !== 'X') {
        apiResponse(false, "Only the expired items are changed here.", null, 400);
    }
    [$v, $opts] = eppClmCheckLine($c, $d, $in, $empCode);
    $a = eppClmAmounts($c, $d, $v, $opts, $empCode, $st === 'E');
    if ($a['error'] !== '') {
        apiResponse(false, $a['error'], null, 400, ['taxEnv' => $a['error']]);
    }
    $status = eppSoT($d['ST']);
    if (!in_array($st, ['T', 'E'], true) && !in_array($status, ['D', 'S'], true)) {
        [, , $kind] = eppClmExpiry($c, $d, $v['exp'], $v['mfg']);
        $status = $kind === 'expired' ? 'X' : 'N';
    }
    $site = $opts['site'];
    $item = eppSoT($d['ITEM_CODE']);
    $si = $site !== '' ? multiRec(
        "SELECT LOC_CODE_APRV, UNIT FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    )[0] ?? [] : [];
    $num = fn($bind) => eppItemNumSql($bind);
    $b = [
        ':p_inv' => $v['invoice'] === '' ? null : $v['invoice'], ':p_lot' => $v['lot'] === '' ? null : $v['lot'],
        ':p_qty' => $v['qty'], ':p_mrp' => $v['mrp'], ':p_rt' => $v['rate'],
        ':p_chap' => $opts['taxChap'] === '' ? null : $opts['taxChap'], ':p_cls' => $opts['taxClass'] === '' ? null : $opts['taxClass'],
        ':p_env' => $v['taxEnv'] === '' ? null : $v['taxEnv'], ':p_sch' => $v['scheme'] === '' ? null : $v['scheme'],
        ':p_sd' => eppSdpN($a['schemeDisc'], 2), ':p_tx' => eppSdpN($a['taxAmt'], 2), ':p_na' => eppSdpN($a['net'], 2),
        ':p_site' => eppSoT($c['CLAIM_TYPE']) === 'SR' ? (eppSoT($d['SITE_CODE']) ?: null) : ($site === '' ? null : $site),
        ':p_loc' => eppSoT($si['LOC_CODE_APRV'] ?? '') ?: null, ':p_unit' => eppSoT($si['UNIT'] ?? '') ?: null,
        ':p_mfg' => $v['mfg'] === '' ? null : $v['mfg'], ':p_exp' => $v['exp'] === '' ? null : $v['exp'],
        ':p_st' => $status, ':p_by' => eppSoBy($empCode), ':p_det' => (string)$d['ID'],
    ];
    eppTaskExec(
        "UPDATE BCS_STK_CLAIM_DET
            SET INVOICE_NO = :p_inv, LOT_NO = :p_lot, QUANTITY = {$num(':p_qty')}, RATE = {$num(':p_mrp')}, RATE_STDUOM = {$num(':p_rt')},
                TAX_CHAP = :p_chap, TAX_CLASS = :p_cls, TAX_ENV = :p_env, SCHEME_CODE = :p_sch, SCHEME_DISC = {$num(':p_sd')},
                TAX_AMT = {$num(':p_tx')}, NET_AMT = {$num(':p_na')}, SITE_CODE = :p_site, LOC_CODE = :p_loc, UNIT = :p_unit,
                MFG_DATE = TO_DATE(:p_mfg, 'YYYY-MM'), EXP_DATE = TO_DATE(:p_exp, 'YYYY-MM'), STATUS = :p_st,
                CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE ID = TO_NUMBER(:p_det)",
        $b
    );
    if ($st !== 'E') {
        eppClmUpdateTotal($c);
    }
    eppClmTouch((string)$c['ID'], $empCode);
}

/** The amounts the item form would save (worked out, then rolled back by the caller). */
function eppClmPreview(array $c, string $detId, array $in, string $empCode, bool $taxToday = false): array
{
    $d = eppClmDet($c, $detId);
    [$v, $opts] = eppClmCheckLine($c, $d, $in, $empCode);
    $a = eppClmAmounts($c, $d, $v, $opts, $empCode, $taxToday);
    [, $months, $kind] = eppClmExpiry($c, $d, $v['exp'], $v['mfg']);
    return [
        'schemeDisc' => eppSdpMoney($a['schemeDisc']), 'taxAmt' => eppSdpMoney($a['taxAmt']), 'net' => eppSdpMoney($a['net']),
        'error' => $a['error'], 'expiry' => $kind, 'months' => $months,
    ];
}

/* ---------------------------------------------------------------- store: add / remove / expired; HO: delete */

/** Items despatched to anyone, for Add Item (as the old page): [{value, label}]. */
function eppClmAddItems(): array
{
    return eppPoOptions(
        "SELECT I.ITEM_CODE AS V, I.ITEM_CODE || ' - ' || I.DESCR AS D FROM BCS_ITEM I
          WHERE I.ITEM_CODE IN (SELECT DISTINCT ITEM_CODE FROM BCS_DESPATCH_DETAILS)
          ORDER BY I.DESCR"
    );
}

/** Lots of an item despatched (on an invoice, when given): [{value, label}]. */
function eppClmAddLots(string $item, string $invoice): array
{
    return eppPoOptions(
        "SELECT DISTINCT LOT_NO AS V, LOT_NO AS D FROM BCS_DESPATCH_DETAILS
          WHERE ITEM_CODE = :p_item AND DESP_ID = NVL(:p_inv, DESP_ID) AND LOT_NO IS NOT NULL ORDER BY 1",
        [':p_item' => $item, ':p_inv' => $invoice === '' ? null : $invoice]
    );
}

/** Store: adds an item (as the old Add Item: the login site, the invoice line's tax and scheme, MRP x qty, Not Salable). */
function eppClmAddItem(array $c, array $in, string $empCode): void
{
    $item = mb_strtoupper(eppSoT($in['item'] ?? ''));
    $lot = mb_strtoupper(eppSoT($in['lot'] ?? ''));
    $invoice = mb_strtoupper(eppSoT($in['invoice'] ?? ''));
    $mfg = eppSoT($in['mfg'] ?? '');
    $e = [];
    if ($item === '' || empty(multiRec("SELECT 1 AS OK FROM BCS_ITEM WHERE ITEM_CODE = :p_item", [':p_item' => $item]))) {
        $e['item'] = "Please select the item.";
    }
    $qty = eppPoNum($in['qty'] ?? '', 3, true);
    if ($qty === '') {
        $e['qty'] = "Please enter the quantity (more than 0).";
    }
    $mrp = eppSoT($in['mrp'] ?? '') === '' ? '0' : eppPoNum($in['mrp'], 2);
    if ($mrp === '') {
        $e['mrp'] = "Please enter a valid MRP (0 or more).";
    }
    if ($mfg !== '' && eppClmMonth($mfg) === '') {
        $e['mfg'] = "Please choose a valid mfg month.";
    }
    if (mb_strlen($lot) > 15) {
        $e['lot'] = "The lot number can be at most 15 characters.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    $site = eppTaskSite();
    $inv = eppClmInvoiceLine($invoice, $item);
    $si = multiRec(
        "SELECT LOC_CODE_APRV, UNIT FROM BCS_SITE_ITEMS WHERE ITEM_CODE = :p_item AND SITE_CODE = :p_site",
        [':p_item' => $item, ':p_site' => $site]
    )[0] ?? [];
    $num = fn($bind) => eppItemNumSql($bind);
    $b = [
        ':p_cid' => eppSoT($c['CLAIM_ID']), ':p_item' => $item, ':p_inv' => $invoice === '' ? null : $invoice,
        ':p_qty' => $qty, ':p_lot' => $lot === '' ? null : $lot, ':p_mrp' => $mrp,
        ':p_cls' => ($inv['class'] ?? '') ?: null, ':p_chap' => ($inv['chap'] ?? '') ?: null, ':p_env' => ($inv['env'] ?? '') ?: null,
        ':p_sch' => ($inv['scheme'] ?? '') ?: null, ':p_na' => eppSdpN((float)$qty * (float)$mrp, 2),
        ':p_site' => $site === '' ? null : $site, ':p_loc' => eppSoT($si['LOC_CODE_APRV'] ?? '') ?: null,
        ':p_unit' => eppSoT($si['UNIT'] ?? '') ?: null, ':p_mfg' => $mfg === '' ? null : $mfg, ':p_by' => eppSoBy($empCode),
    ];
    eppTaskExec(
        "INSERT INTO BCS_STK_CLAIM_DET (CLAIM_ID, ITEM_CODE, INVOICE_NO, QUANTITY, LOT_NO, RATE, TAX_CLASS, TAX_CHAP, TAX_ENV,
                                        SCHEME_CODE, NET_AMT, SITE_CODE, LINE_NO, STATUS, LOC_CODE, UNIT, MFG_DATE, CHG_ON, CHG_BY)
         VALUES (:p_cid, :p_item, :p_inv, {$num(':p_qty')}, :p_lot, {$num(':p_mrp')}, :p_cls, :p_chap, :p_env,
                 :p_sch, {$num(':p_na')}, :p_site, 0, 'N', :p_loc, :p_unit, TO_DATE(:p_mfg, 'YYYY-MM'), SYSDATE, :p_by)",
        $b
    );
    eppClmUpdateTotal($c);
    eppClmTouch((string)$c['ID'], $empCode);
}

/** Sets the ticked items' status: store D (remove) / X (expired) at T; HO S (delete) at Y. */
function eppClmMark(array $c, array $ids, string $status, string $empCode): int
{
    $ids = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), $ids), 'ctype_digit')));
    if (!$ids) {
        apiResponse(false, "Please tick the items first.", null, 400);
    }
    $n = 0;
    foreach ($ids as $detId) {
        $b = [':p_st' => $status, ':p_by' => eppSoBy($empCode), ':p_det' => $detId, ':p_cid' => eppSoT($c['CLAIM_ID'])];
        $n += eppTaskExec(
            "UPDATE BCS_STK_CLAIM_DET SET STATUS = :p_st, CHG_ON = SYSDATE, CHG_BY = :p_by
              WHERE ID = TO_NUMBER(:p_det) AND CLAIM_ID = :p_cid",
            $b
        );
    }
    eppClmUpdateTotal($c);
    eppClmTouch((string)$c['ID'], $empCode);
    return $n;
}

/** Store: the receipt (Material Received Date, LR No / Date, Number of Articles, Transporter). */
function eppClmSaveReceipt(array $c, array $in, string $empCode): void
{
    $e = [];
    $rcp = eppSoT($in['receivedOn'] ?? '');
    $lrDate = eppSoT($in['lrDate'] ?? '');
    foreach (['receivedOn' => [$rcp, 'material received'], 'lrDate' => [$lrDate, 'LR']] as $k => [$val, $label]) {
        if ($val !== '' && eppPoDate($val) === '') {
            $e[$k] = "Please choose a valid {$label} date.";
        } elseif ($val > date('Y-m-d')) {
            $e[$k] = "The {$label} date can't be after today.";
        }
    }
    $lrNo = mb_strtoupper(eppSoT($in['lrNo'] ?? ''));
    if (mb_strlen($lrNo) > 50) {
        $e['lrNo'] = "The LR number can be at most 50 characters.";
    }
    $art = eppSoT($in['articles'] ?? '');
    if ($art !== '' && !preg_match('/^\d{1,6}$/', $art)) {
        $e['articles'] = "The number of articles must be a whole number.";
    }
    $trans = eppSoT($in['transporter'] ?? '');
    if ($trans !== '' && !in_array($trans, array_column(eppClmTransporters(), 'value'), true)) {
        $e['transporter'] = "Please select a transporter from the list.";
    }
    if ($e) {
        apiResponse(false, reset($e), null, 400, $e);
    }
    $b = [
        ':p_rcp' => $rcp === '' ? null : $rcp, ':p_lr' => $lrNo === '' ? null : $lrNo, ':p_lrd' => $lrDate === '' ? null : $lrDate,
        ':p_art' => $art === '' ? null : $art, ':p_tr' => $trans === '' ? null : $trans, ':p_by' => eppSoBy($empCode),
        ':p_id' => (string)$c['ID'],
    ];
    eppTaskExec(
        "UPDATE BCS_STK_CLAIM SET ITEM_RCP_DATE = TO_DATE(:p_rcp, 'YYYY-MM-DD'), LR_NO = :p_lr, LR_DATE = TO_DATE(:p_lrd, 'YYYY-MM-DD'),
                NO_ART = TO_NUMBER(:p_art), TRANS_CODE = :p_tr, CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE ID = TO_NUMBER(:p_id)",
        $b
    );
}

/** HO: Full Settlement; on, removed / deleted items count again (Not Salable), as the old page's save. */
function eppClmSaveSettlement(array $c, bool $full, string $empCode): void
{
    $b = [':p_fl' => $full ? 'Y' : null, ':p_by' => eppSoBy($empCode), ':p_id' => (string)$c['ID']];
    eppTaskExec("UPDATE BCS_STK_CLAIM SET CLAIM_FLAG = :p_fl, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $b);
    if ($full) {
        $b = [':p_by' => eppSoBy($empCode), ':p_cid' => eppSoT($c['CLAIM_ID'])];
        eppTaskExec(
            "UPDATE BCS_STK_CLAIM_DET SET STATUS = 'N', CHG_ON = SYSDATE, CHG_BY = :p_by WHERE CLAIM_ID = :p_cid AND STATUS IN ('D', 'S')",
            $b
        );
    }
    eppClmUpdateTotal($c);
}

/* ---------------------------------------------------------------- the task decisions */

function eppClmTaskDesc(array $c): string
{
    return eppSoT($c['CLAIM_NO']) . ' - ' . eppSoT($c['CUST_CODE']) . ' - ' . eppSoT($c['CUST_NAME']);
}

/**
 * Before a claim task is decided (tasks/decideEppTask.php): the claim at the task's step, a reject only where the step
 * has one, Release with the store employee, Close Task with the credit note(s). Returns what eppClmDecided needs.
 */
function eppClmCheckDecide(array $task, string $decision, array $extra): array
{
    $c = eppClmRow($task['tranCode']);
    if (!$c) {
        apiResponse(false, "This claim no longer exists.", null, 404);
    }
    $st = eppSoT($c['ST']);
    if ((EPP_CLM_TASKS[$st] ?? '') !== $task['group']) {
        $what = EPP_CLM_STATUS[$st] ?? $st;
        apiResponse(false, "This claim is at {$what} now, so this task is out of date.", null, 409);
    }
    if ($decision === 'X' && !in_array($st, ['N', 'P'], true)) {
        apiResponse(false, "This step can't be rejected.", null, 400);
    }
    $out = ['claim' => $c, 'step' => $st, 'storeEmp' => '', 'creditNotes' => ''];
    if ($decision !== 'C') {
        return $out;
    }
    if ($st === 'N') {
        $emp = eppSoT($extra['storeEmp'] ?? '');
        if (!array_key_exists($emp, EPP_CLM_STORE)) {
            apiResponse(false, "Please select who verifies the material.", null, 400, ['storeEmp' => "Please select who verifies the material."]);
        }
        $out['storeEmp'] = $emp;
    }
    if ($st === 'C') {
        $picked = array_values(array_unique(array_filter(array_map(fn($x) => mb_strtoupper(eppSoT($x)), (array)($extra['creditNotes'] ?? [])))));
        if (!$picked) {
            apiResponse(false, "Please select the credit note(s).", null, 400, ['creditNotes' => "Please select the credit note(s)."]);
        }
        $allowed = array_column(eppClmCreditNotes($c), 'value');
        foreach ($picked as $p) {
            if (!in_array($p, $allowed, true)) {
                apiResponse(false, "Credit note {$p} isn't one of this customer's.", null, 400, ['creditNotes' => "Credit note {$p} isn't one of this customer's."]);
            }
        }
        $joined = implode(',', $picked);
        if (mb_strlen($joined) > 100) {
            apiResponse(false, "Too many credit notes (at most 100 characters in all).", null, 400, ['creditNotes' => "Too many credit notes."]);
        }
        $out['creditNotes'] = $joined;
    }
    return $out;
}

/** TeamSDL's claim status (as the old page: X rejected, C confirmed). */
function eppClmSfmStatus(array $c, string $status, bool $byNo = false): void
{
    if ($byNo) {
        $b = [':p_st' => $status, ':p_no' => eppSoT($c['CLAIM_NO'])];
        eppTaskExec("UPDATE teamsdl.SFM_STK_CLAIM SET STATUS = :p_st WHERE CLAIM_NO = :p_no", $b);
    } else {
        $b = [':p_st' => $status, ':p_cid' => eppSoT($c['CLAIM_ID'])];
        eppTaskExec("UPDATE teamsdl.SFM_STK_CLAIM SET STATUS = :p_st WHERE TO_CHAR(ID) = :p_cid", $b);
    }
}

function eppClmSetStatus(array $c, string $status, string $empCode, string $extraSet = ''): void
{
    $b = [':p_st' => $status, ':p_by' => eppSoBy($empCode), ':p_id' => (string)$c['ID']];
    eppTaskExec("UPDATE BCS_STK_CLAIM SET STATUS = :p_st, CHG_ON = SYSDATE, CHG_BY = :p_by{$extraSet} WHERE ID = TO_NUMBER(:p_id)", $b);
}

/** The HO employee who confirms (EMP_CODE_HO, else who approved the claim at HO). */
function eppClmHoEmp(array $c): string
{
    $ho = eppSoT($c['EMP_CODE_HO']);
    if ($ho !== '') {
        return $ho;
    }
    $m = eppTaskMaster(EPP_CLM_TASKS['N']);
    if (!$m) {
        return '';
    }
    return eppSoT(multiRec(
        "SELECT MAX(AUTH_BY) KEEP (DENSE_RANK LAST ORDER BY AUTH_ON NULLS FIRST) AS E FROM BCS_USER_TASKS
          WHERE TASK_ID = :p_tid AND TRAN_CODE = :p_id AND STATUS = 'C'",
        [':p_tid' => $m['ID'], ':p_id' => (string)$c['ID']]
    )[0]['E'] ?? '');
}

/** A claim task was decided (inside decideEppTask's transaction): the claim moves to its next step. */
function eppClmDecided(array $checked, string $decision, array $task, string $empCode): void
{
    $c = $checked['claim'];
    $st = $checked['step'];
    $desc = eppClmTaskDesc($c);
    $id = (string)$c['ID'];
    if ($st === 'N') {
        if ($decision === 'X') {
            eppClmSetStatus($c, 'X', $empCode);
            eppClmSfmStatus($c, 'X', true);
            return;
        }
        eppTaskRaise(EPP_CLM_TASKS['T'], $id, $desc, $empCode, $checked['storeEmp']);
        eppClmSetStatus($c, 'T', $empCode);
    } elseif ($st === 'T') {
        eppTaskRaise(EPP_CLM_TASKS['P'], $id, $desc, $empCode, EPP_CLM_STORE[mb_strtoupper($empCode)] ?? null);
        eppClmSetStatus($c, 'P', $empCode);
    } elseif ($st === 'P') {
        if ($decision === 'X') {
            eppTaskRaise(EPP_CLM_TASKS['T'], $id, $desc, $empCode, $task['createdBy'] ?: null);
            eppClmSetStatus($c, 'T', $empCode);
            return;
        }
        // the same task type again, now for HO: a new task row, so the store authorizer's stays decided
        eppTaskRaise(EPP_CLM_TASKS['Y'], $id, $desc, $empCode, eppClmHoEmp($c) ?: null, null, true);
        eppClmSetStatus($c, 'Y', $empCode, ', CONF_DATE = SYSDATE');
    } elseif ($st === 'Y') {
        if ((float)eppPoNumText($c['NET']) > 0) {
            $site = eppSoT(multiRec(
                "SELECT MAX(SITE_CODE) AS S FROM BCS_STK_CLAIM_DET WHERE CLAIM_ID = :p_cid AND STATUS = 'N' AND SITE_CODE IS NOT NULL",
                [':p_cid' => eppSoT($c['CLAIM_ID'])]
            )[0]['S'] ?? '');
            $ho = $site !== '' && eppSoFin($site)[0] === 'SHL' ? 'SHLHO' : 'SDLHO';
            eppTaskRaise(EPP_CLM_TASKS['C'], $id, $desc, $empCode, null, $ho);
        }
        eppClmSfmStatus($c, 'C');
        eppClmSetStatus($c, 'C', $empCode);
    } elseif ($st === 'C') {
        $b = [':p_crn' => $checked['creditNotes'], ':p_by' => eppSoBy($empCode), ':p_id' => $id];
        eppTaskExec("UPDATE BCS_STK_CLAIM SET TRAN_ID_CRN = :p_crn, CHG_ON = SYSDATE, CHG_BY = :p_by WHERE ID = TO_NUMBER(:p_id)", $b);
        eppClmSfmStatus($c, 'C');
    }
}

/** The decide endpoint's message for a claim step. */
function eppClmDoneText(string $st, string $decision): string
{
    if ($decision === 'X') {
        return $st === 'P' ? "Rejected; the claim went back to the store." : "Claim rejected.";
    }
    return [
        'N' => "Released for material verification.",
        'T' => "Sent for authorization.",
        'P' => "Confirmed; the claim went to HO.",
        'Y' => "Claim confirmed.",
        'C' => "Task closed.",
    ][$st] ?? "Saved.";
}
