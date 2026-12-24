<?php
/*
 * Voucher > Purchase Voucher (old po_voucher.php / po_voucher_sv.php): a supplier's bill at the
 * site (BCS_PO_VOUCHER) against its GRNs (BCS_PO_VOUCHER_DETAILS -> BCS_PO_RECEIPT 'P-RCP'),
 * less the advances and debit notes it adjusts (BCS_PO_VOUCHER_ADJ -> BCS_MISC_PAYABLES
 * 'M-ADV' / 'DRNPAY'), plus a rounding.
 *
 *   New voucher: number from UTILITY_PROC.GET_TRANID(site, year, 'PV'), CONFIRMED N.
 *   Amounts: BILL_AMT = the GRN lines, ADV_AMT = the adjustments, TOT_AMT = bill - adjusted,
 *   NET_AMT = bill - adjusted + rounding (what the old page showed as the net amount).
 *   Due date: bill date or voucher date + the credit term's days; or the latest GRN date
 *   ("G") / QC release date of its GRNs ("Q") + the days, worked out again when the GRNs change.
 *   Send for Authorization: raises "po_voucher" for the approver BCS_AUTH_CONTROL names
 *   ('VOUCH', the GRN's purchase order item series, the net amount; not the maker), CONFIRMED T.
 *   Authorizing (GRNs invoiced, payables, posting, IBCA) is done in the old EPP.
 *
 * Changes to the old page:
 *   - a voucher awaiting authorization goes back to New when changed, and its task is closed;
 *     an authorized one can't be changed; the date must be within the EPP year;
 *   - changing the supplier takes its GRNs and adjustments off (the old page kept the first
 *     supplier silently once there were GRNs);
 *   - the credit term picked is the one saved (a new voucher took the supplier's, whatever was
 *     picked); the bill no must not be on another of the supplier's vouchers of the year;
 *   - GRN amounts take 3 decimals (126 GRNs a year have them); unconfirmed returns count
 *     whatever their status (the old page looked for status O, which unconfirmed returns never have);
 *   - the rounding is at most 100 either way (the old page reset only more than +100);
 *   - the currency is the EPP's (every voucher of the last year is INR at rate 1).
 */

require_once __DIR__ . "/miscCommon.php";    // eppMvPartyInfo, eppMvCreditTerms
require_once __DIR__ . "/nettingCommon.php"; // eppNjAmt, eppNjAmtSql (3-decimal amounts)

const EPP_PV_PROC = 'po_voucher.php';
const EPP_PV_NAME = 'Purchase Voucher';
const EPP_PV_TASK = 'po_voucher';
const EPP_PV_DUE_ON = [
    ['value' => 'B', 'label' => 'Bill Date'],
    ['value' => 'T', 'label' => 'Transaction Date'],
    ['value' => 'G', 'label' => 'GRN Date'],
    ['value' => 'Q', 'label' => 'QC Conf. Date'],
];
const EPP_PV_ADJ_SERIES = ['M-ADV' => 'Advance', 'DRNPAY' => 'Debit Note'];
const EPP_PV_MAX_RND = 100;

/** 'edit' (the screen is in the user's menu) or 'view' (an authorizer of its task); stops otherwise. */
function eppPvAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PV_PROC, EPP_PV_NAME, EPP_PV_TASK, $needEdit);
}

/** Status text of CONFIRMED. */
function eppPvStatusText(string $confirmed): string
{
    return ['N' => 'New', 'T' => 'Awaiting Authorization', 'Y' => 'Authorized'][$confirmed] ?? $confirmed;
}

/** The site's vouchers of the year for the picker: [{value, label}], newest first. */
function eppPvList(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['TRAN_ID'],
        'label' => $r['TRAN_ID'] . ' - ' . $r['DT'] . ($r['BILL_NO'] !== null && trim((string)$r['BILL_NO']) !== '' ? ', ' . trim((string)$r['BILL_NO']) : '')
            . ' (' . trim((string)$r['NAME']) . ')',
    ], multiRec(
        "SELECT TRIM(V.TRAN_ID) AS TRAN_ID, TO_CHAR(V.TRAN_DATE, 'DD-MM-YYYY') AS DT, V.BILL_NO, NVL(S.SUPP_NAME, V.SUPP_CODE) AS NAME
           FROM BCS_PO_VOUCHER V
           LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = V.SUPP_CODE
          WHERE V.SITE_CODE = :p_site AND V.TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY V.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** Suppliers a voucher can be for (old list): active, not black-listed, of the site, with a purchase order of the site. */
function eppPvSuppliers(string $site): array
{
    return array_map(fn($r) => [
        'value' => $r['CODE'], 'label' => $r['CODE'] . ' - ' . trim((string)$r['NAME']) . (trim((string)$r['CITY']) !== '' ? ' (' . trim((string)$r['CITY']) . ')' : ''),
    ], multiRec(
        "SELECT TRIM(A.SUPP_CODE) AS CODE, A.SUPP_NAME AS NAME, A.CITY
           FROM BCS_SUPPLIER A JOIN BCS_SITE_SUPPLIER B ON B.SUPP_CODE = A.SUPP_CODE
          WHERE B.SITE_CODE = :p_site AND A.STATUS = 'A' AND NVL(A.BLACK_LIST, 'N') = 'N'
            AND EXISTS (SELECT 1 FROM BCS_PURCHASE_ORDER P WHERE P.SITE_CODE_ORD = B.SITE_CODE AND P.SUPP_CODE = B.SUPP_CODE)
          ORDER BY A.SUPP_NAME, A.SUPP_CODE",
        [':p_site' => $site]
    ) ?: []);
}

/** A voucher of the site (raw columns), or null. */
function eppPvRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(V.TRAN_ID) AS TRAN_ID, TO_CHAR(V.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(V.SUPP_CODE) AS SUPP,
                S.SUPP_NAME, S.CITY, V.BILL_NO, TO_CHAR(V.BILL_DATE, 'YYYY-MM-DD') AS BILL_DATE, TRIM(V.CR_TERM) AS CR_TERM,
                V.CREDIT_DAYS, TRIM(V.DUE_DATE_ON) AS DUE_ON, TO_CHAR(V.DUE_DATE, 'YYYY-MM-DD') AS DUE_DATE,
                TRIM(V.BILL_SUBMT_BY) AS SUBMT_BY, TO_CHAR(V.BILL_SUBMT_DATE, 'YYYY-MM-DD') AS SUBMT_DATE, V.REMARKS,
                TRIM(V.ACCT_CODE_RND) AS RND_ACCT, " . eppObAmtSql('V.RND_AMT') . " AS RND,
                " . eppNjAmtSql('V.BILL_AMT') . " AS BILL, " . eppObAmtSql('V.ADV_AMT') . " AS ADV, " . eppNjAmtSql('V.NET_AMT') . " AS NET,
                NVL(TRIM(V.CONFIRMED), 'N') AS CONFIRMED, TO_CHAR(V.CONF_DATE, 'DD-MM-YYYY') AS CONF_DATE
           FROM BCS_PO_VOUCHER V
           LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = V.SUPP_CODE
          WHERE V.TRAN_ID = :p_id AND V.SITE_CODE = :p_site",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
}

/** Whether a voucher (eppPvRow) may still be changed: New or awaiting authorization, dated in the EPP year. */
function eppPvEditable(array $pv, array $ctx): bool
{
    return in_array($pv['CONFIRMED'], ['N', 'T'], true) && $pv['TRAN_DATE'] >= $ctx['yearStart'] && $pv['TRAN_DATE'] <= $ctx['yearEnd'];
}

/**
 * Locks a voucher to change it (stops with 404 / 409 unless it can be). A voucher awaiting
 * authorization goes back to New and its task is closed, unless $reopen is false (then 409).
 */
function eppPvLockForChange(string $tranId, array $ctx, string $empCode, bool $reopen = true): array
{
    $b = [':p_id' => $tranId, ':p_site' => $ctx['site']];
    $locked = $tranId === '' ? 0 : eppTaskExec(
        "UPDATE BCS_PO_VOUCHER SET CONFIRMED = CONFIRMED WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND NVL(CONFIRMED, 'N') IN ('N', 'T')",
        $b
    );
    $pv = eppPvRow($tranId, $ctx['site']);
    if (!$pv) {
        eppTsRollback();
        apiResponse(false, "This voucher isn't there any more. Please reload the page.", null, 404);
    }
    if ($locked !== 1) {
        eppTsRollback();
        apiResponse(false, "Voucher {$pv['TRAN_ID']} is " . strtolower(eppPvStatusText($pv['CONFIRMED'])) . " and can't be changed.", null, 409);
    }
    if (!eppPvEditable($pv, $ctx)) {
        eppTsRollback();
        apiResponse(false, "Voucher {$pv['TRAN_ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    if ($pv['CONFIRMED'] === 'T' && !$reopen) {
        eppTsRollback();
        apiResponse(false, "Voucher {$pv['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    if ($pv['CONFIRMED'] === 'T') {
        eppTaskWithdraw(EPP_PV_TASK, $pv['TRAN_ID'], 'Voucher changed after it was sent', $empCode);
        $sb = [':p_id' => $pv['TRAN_ID']];
        eppTaskExec("UPDATE BCS_PO_VOUCHER SET CONFIRMED = 'N' WHERE TRAN_ID = :p_id", $sb);
        $pv['CONFIRMED'] = 'N';
    }
    return $pv;
}

/**
 * Sets a voucher's amounts from its GRN lines, adjustments and rounding, and (due on GRN / QC
 * date) its due date from its GRNs.
 */
function eppPvRetotal(string $tranId, string $empCode): void
{
    $bill = "NVL((SELECT SUM(D.AMOUNT) FROM BCS_PO_VOUCHER_DETAILS D WHERE D.TRAN_ID = V.TRAN_ID), 0)";
    $adv = "NVL((SELECT SUM(A.ADJ_AMT) FROM BCS_PO_VOUCHER_ADJ A WHERE A.TRAN_ID = V.TRAN_ID), 0)";
    $b = [':p_id' => $tranId, ':p_by' => eppAcBy($empCode)];
    eppTaskExec(
        "UPDATE BCS_PO_VOUCHER V
            SET BILL_AMT = {$bill}, ADV_AMT = {$adv}, TOT_AMT = {$bill} - {$adv}, NET_AMT = {$bill} - {$adv} + NVL(V.RND_AMT, 0),
                DUE_DATE = CASE TRIM(V.DUE_DATE_ON)
                    WHEN 'G' THEN (SELECT MAX(R.TRAN_DATE) FROM BCS_PO_VOUCHER_DETAILS D JOIN BCS_PO_RECEIPT R ON R.TRAN_ID = D.TRAN_ID_RCP
                                    WHERE D.TRAN_ID = V.TRAN_ID) + NVL(V.CREDIT_DAYS, 0)
                    WHEN 'Q' THEN (SELECT MAX(Q.REL_DATE) FROM BCS_PO_VOUCHER_DETAILS D JOIN BCS_QC_ORDER Q ON Q.PORCP_NO = D.TRAN_ID_RCP
                                    WHERE D.TRAN_ID = V.TRAN_ID AND Q.QORDER_TYPE = 'I') + NVL(V.CREDIT_DAYS, 0)
                    ELSE V.DUE_DATE END,
                CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE V.TRAN_ID = :p_id",
        $b
    );
}

/**
 * GRNs held by the site's other vouchers not yet authorized (SQL of TRAN_ID_RCP, binds :p_site,
 * :p_tran). Outer-joined, not NOT IN: inside an OR Oracle runs a NOT IN once per GRN (no index on
 * the details' columns), minutes for a busy supplier.
 */
function eppPvHeldGrnsSql(): string
{
    return "SELECT DISTINCT HD.TRAN_ID_RCP FROM BCS_PO_VOUCHER HV JOIN BCS_PO_VOUCHER_DETAILS HD ON HD.TRAN_ID = HV.TRAN_ID
             WHERE HV.SITE_CODE = :p_site AND NVL(HV.CONFIRMED, 'N') <> 'Y' AND HV.TRAN_ID <> :p_tran AND HD.TRAN_ID_RCP IS NOT NULL";
}

/**
 * The GRNs a voucher can take: while it can be changed the supplier's open GRNs at the site
 * (confirmed, not fully adjusted or returned, not on another voucher not yet authorized) and
 * those it has; otherwise only those it has. Grouped by item series / order type as the old page.
 * Each: {id, po, date, dcNo, ordType, ordTypeName, itemSer, cctr, cctrName, anal, analName, total,
 * returned, adjusted, unconfReturns, debitNotes, left (what can still be taken), amount (this voucher's, '' if not)}.
 */
function eppPvGrns(array $pv, array $ctx, bool $editable): array
{
    $tot = "NVL(R.AMOUNT, 0) + NVL(R.TAX, 0)";
    $ret = "(SELECT NVL(SUM(NVL(N.AMOUNT, 0) + NVL(N.TAX, 0)), 0) FROM BCS_PO_RECEIPT N WHERE N.TRAN_ID_REF = R.TRAN_ID AND N.CONFIRMED = 'Y')";
    $unret = "(SELECT NVL(SUM(NVL(N.AMOUNT, 0) + NVL(N.TAX, 0)), 0) FROM BCS_PO_RECEIPT N WHERE N.TRAN_ID_REF = R.TRAN_ID AND NVL(N.CONFIRMED, 'N') <> 'Y')";
    $open = $editable // the cheap test first: the returns are looked up only for GRNs not fully adjusted
        ? "OR (H.TRAN_ID_RCP IS NULL AND {$tot} > NVL(R.ADJ_AMT, 0) AND {$tot} > NVL(R.ADJ_AMT, 0) + {$ret})"
        : '';
    $held = $editable ? "LEFT JOIN (" . eppPvHeldGrnsSql() . ") H ON H.TRAN_ID_RCP = R.TRAN_ID" : '';
    $rows = multiRec(
        "SELECT TRIM(R.TRAN_ID) AS ID, TRIM(R.PURC_ORDER) AS PO, TO_CHAR(R.TRAN_DATE, 'DD-MM-YYYY') AS DT, R.DC_NO,
                TRIM(PO.PORD_TYPE) AS ORD_TYPE, PT.PORD_DESC AS ORD_TYPE_NAME, TRIM(PO.ITEM_SER) AS ITEM_SER,
                TRIM(R.CCTR) AS CCTR, C.DESCR AS CCTR_NAME, TRIM(R.ANAL_CODE) AS ANAL, AN.DESCR AS ANAL_NAME,
                " . eppNjAmtSql($tot) . " AS TOT, " . eppNjAmtSql($ret) . " AS RET, " . eppNjAmtSql('R.ADJ_AMT') . " AS ADJ,
                " . eppNjAmtSql($unret) . " AS UNRET,
                " . eppNjAmtSql("(SELECT SUM(DN.AMOUNT) FROM BCS_PO_RECEIPT N JOIN BCS_DRCR_PAY DN ON DN.PARENT_TRAN_ID = N.TRAN_ID
                                   WHERE N.TRAN_ID_REF = R.TRAN_ID AND DN.CONFIRMED = 'Y' AND DN.SITE_CODE = R.SITE_CODE)") . " AS DRN,
                CASE WHEN M.TRAN_ID_RCP IS NULL THEN NULL ELSE " . eppNjAmtSql('M.AMT') . " END AS MINE
           FROM (SELECT R0.*, (SELECT MIN(RD.CCTR_CODE_DR) FROM BCS_PO_RECEIPT_DETAILS RD WHERE RD.TRAN_ID = R0.TRAN_ID) AS CCTR
                   FROM BCS_PO_RECEIPT R0
                  WHERE R0.SITE_CODE = :p_site AND R0.SUPP_CODE = :p_supp AND R0.TRAN_SER = 'P-RCP' AND R0.CONFIRMED = 'Y' AND R0.STATUS = 'C') R
           JOIN BCS_PURCHASE_ORDER PO ON PO.PURC_ORDER = R.PURC_ORDER
           LEFT JOIN BCS_PORD_TYPES PT ON PT.PORD_CODE = PO.PORD_TYPE
           LEFT JOIN (SELECT D.TRAN_ID_RCP, SUM(D.AMOUNT) AS AMT FROM BCS_PO_VOUCHER_DETAILS D WHERE D.TRAN_ID = :p_tran GROUP BY D.TRAN_ID_RCP) M
                  ON M.TRAN_ID_RCP = R.TRAN_ID
           {$held}
           LEFT JOIN BCS_COSTCTR C ON C.CCTR_CODE = R.CCTR
           LEFT JOIN BCS_ANALYSIS AN ON AN.ANAL_CODE = R.ANAL_CODE
          WHERE (M.TRAN_ID_RCP IS NOT NULL {$open})
          ORDER BY PO.ITEM_SER, PO.PORD_TYPE, R.TRAN_DATE, R.TRAN_ID",
        [':p_tran' => $pv['TRAN_ID'], ':p_site' => $ctx['site'], ':p_supp' => $pv['SUPP']]
    ) ?: [];
    return array_map(function ($r) {
        $left = eppObSub(eppObSub($r['TOT'], $r['ADJ']), $r['UNRET']);
        return [
            'id' => $r['ID'], 'po' => (string)$r['PO'], 'date' => $r['DT'], 'dcNo' => trim((string)$r['DC_NO']),
            'ordType' => (string)$r['ORD_TYPE'], 'ordTypeName' => trim((string)$r['ORD_TYPE_NAME']), 'itemSer' => (string)$r['ITEM_SER'],
            'cctr' => (string)$r['CCTR'], 'cctrName' => trim((string)$r['CCTR_NAME']), 'anal' => (string)$r['ANAL'],
            'analName' => trim((string)$r['ANAL_NAME']), 'total' => $r['TOT'], 'returned' => $r['RET'], 'adjusted' => $r['ADJ'],
            'unconfReturns' => $r['UNRET'], 'debitNotes' => $r['DRN'],
            'left' => str_starts_with($left, '-') ? '0.000' : $left, 'amount' => $r['MINE'] === null ? '' : $r['MINE'],
        ];
    }, $rows);
}

/**
 * Returns against the GRNs (old "Confirm / Unconfirm Return", whose status filters matched no
 * return: confirmed ones are status O): [{id, grn, date, amount, confirmed, debitNote, debitNoteStatus}].
 */
function eppPvReturns(array $grnIds, string $site): array
{
    if (!$grnIds) {
        return [];
    }
    $b = [':p_site' => $site];
    $in = [];
    foreach (array_values(array_slice($grnIds, 0, 500)) as $i => $g) {
        $b[":g{$i}"] = $g;
        $in[] = ":g{$i}";
    }
    return array_map(fn($r) => [
        'id' => $r['ID'], 'grn' => $r['GRN'], 'date' => $r['DT'], 'amount' => $r['AMT'], 'confirmed' => $r['C'] === 'Y',
        'debitNote' => (string)$r['DN'], 'debitNoteStatus' => $r['DN'] ? ($r['DNC'] === 'Y' ? 'Authorized' : 'Not authorized') : '',
    ], multiRec(
        "SELECT TRIM(N.TRAN_ID) AS ID, TRIM(N.TRAN_ID_REF) AS GRN, TO_CHAR(N.TRAN_DATE, 'DD-MM-YYYY') AS DT,
                " . eppNjAmtSql('NVL(N.AMOUNT, 0) + NVL(N.TAX, 0)') . " AS AMT, NVL(N.CONFIRMED, 'N') AS C,
                (SELECT MIN(TRIM(DN.TRAN_ID)) FROM BCS_DRCR_PAY DN WHERE DN.PARENT_TRAN_ID = N.TRAN_ID) AS DN,
                (SELECT MAX(DN.CONFIRMED) FROM BCS_DRCR_PAY DN WHERE DN.PARENT_TRAN_ID = N.TRAN_ID) AS DNC
           FROM BCS_PO_RECEIPT N
          WHERE N.TRAN_ID_REF IN (" . implode(', ', $in) . ") AND N.SITE_CODE = :p_site
          ORDER BY N.TRAN_DATE, N.TRAN_ID",
        $b
    ) ?: []);
}

/** The supplier's GRNs at the site waiting for QC (old "QC Pending For Following GRNs"), at most 20. */
function eppPvQcPending(string $supp, string $site): array
{
    return array_map(fn($r) => ['id' => $r['ID'], 'po' => (string)$r['PO'], 'date' => $r['DT'], 'total' => $r['TOT']], multiRec(
        "SELECT * FROM (
            SELECT TRIM(R.TRAN_ID) AS ID, TRIM(R.PURC_ORDER) AS PO, TO_CHAR(R.TRAN_DATE, 'DD-MM-YYYY') AS DT,
                   " . eppNjAmtSql('NVL(R.AMOUNT, 0) + NVL(R.TAX, 0)') . " AS TOT
              FROM BCS_PO_RECEIPT R
             WHERE R.SUPP_CODE = :p_supp AND R.SITE_CODE = :p_site AND R.CONFIRMED = 'Y' AND R.TRAN_SER = 'P-RCP' AND R.STATUS = 'C'
               AND R.INVOICE_NO IS NULL AND EXISTS (SELECT 1 FROM BCS_QC_ORDER Q WHERE Q.PORCP_NO = R.TRAN_ID AND Q.STATUS = 'U')
             ORDER BY R.TRAN_ID)
          WHERE ROWNUM <= 20",
        [':p_supp' => $supp, ':p_site' => $site]
    ) ?: []);
}

/**
 * The supplier's advances and debit notes at the site a voucher can adjust: while it can be
 * changed the open ones (not on another voucher not yet authorized) and those it adjusts;
 * otherwise only those it adjusts. Each: {payId, ref, ser, serName, date, tot, adjusted, left, amount ('' if not)}.
 */
function eppPvAdjustments(array $pv, array $ctx, bool $editable): array
{
    $ref = "NVL(P.REF_NO, P.BILL_NO)";
    $open = $editable
        ? "OR (H.TRAN_ID_ADJ IS NULL AND P.TOT_AMT <> P.ADJ_AMT AND LENGTH({$ref}) <= 10)"
        : '';
    $held = $editable // as eppPvHeldGrnsSql: outer-joined; any site, as the old page (the references are the company's)
        ? "LEFT JOIN (SELECT DISTINCT HA.TRAN_ID_ADJ FROM BCS_PO_VOUCHER HV JOIN BCS_PO_VOUCHER_ADJ HA ON HA.TRAN_ID = HV.TRAN_ID
                       WHERE NVL(HV.CONFIRMED, 'N') <> 'Y' AND HV.TRAN_ID <> :p_tran) H ON H.TRAN_ID_ADJ = {$ref}"
        : '';
    $rows = multiRec(
        "SELECT TRIM(P.TRAN_ID) AS PAY_ID, TRIM({$ref}) AS REF, TRIM(P.REF_SER_ORG) AS SER, TO_CHAR(P.REF_DATE, 'DD-MM-YYYY') AS DT,
                " . eppObAmtSql('P.TOT_AMT') . " AS TOT, " . eppObAmtSql('P.ADJ_AMT') . " AS ADJ,
                " . eppObAmtSql('ABS(NVL(P.TOT_AMT, 0)) - ABS(NVL(P.ADJ_AMT, 0))') . " AS LEFT_AMT,
                CASE WHEN A.TRAN_ID_ADJ IS NULL THEN NULL ELSE " . eppObAmtSql('A.AMT') . " END AS MINE
           FROM BCS_MISC_PAYABLES P
           LEFT JOIN (SELECT TRAN_ID_ADJ, SUM(ADJ_AMT) AS AMT FROM BCS_PO_VOUCHER_ADJ WHERE TRAN_ID = :p_tran GROUP BY TRAN_ID_ADJ) A
                  ON A.TRAN_ID_ADJ = {$ref}
           {$held}
          WHERE P.SITE_CODE = :p_site AND P.SUNDRY_TYPE = 'S' AND P.SUNDRY_CODE = :p_supp AND P.REF_SER_ORG IN ('M-ADV', 'DRNPAY')
            AND (A.TRAN_ID_ADJ IS NOT NULL {$open})
          ORDER BY P.REF_SER_ORG DESC, P.REF_DATE, P.TRAN_ID",
        [':p_tran' => $pv['TRAN_ID'], ':p_site' => $ctx['site'], ':p_supp' => $pv['SUPP']]
    ) ?: [];
    $out = [];
    $seen = [];
    foreach ($rows as $r) {
        if (isset($seen[$r['REF']])) { // one row per reference: the adjustment is kept by reference
            continue;
        }
        $seen[$r['REF']] = true;
        $out[] = [
            'payId' => $r['PAY_ID'], 'ref' => $r['REF'], 'ser' => $r['SER'], 'serName' => EPP_PV_ADJ_SERIES[$r['SER']] ?? $r['SER'],
            'date' => (string)$r['DT'], 'tot' => $r['TOT'], 'adjusted' => $r['ADJ'],
            'left' => str_starts_with($r['LEFT_AMT'], '-') ? '0.00' : $r['LEFT_AMT'], 'amount' => $r['MINE'] === null ? '' : $r['MINE'],
        ];
    }
    return $out;
}

/** A voucher as the page shows it; null when it isn't the site's. */
function eppPvView(string $tranId, array $ctx, string $access): ?array
{
    $pv = eppPvRow($tranId, $ctx['site']);
    if (!$pv) {
        return null;
    }
    $editable = $access === 'edit' && eppPvEditable($pv, $ctx);
    $grns = eppPvGrns($pv, $ctx, $editable);
    $adj = eppPvAdjustments($pv, $ctx, $editable);
    $mine = array_values(array_filter($grns, fn($g) => $g['amount'] !== ''));
    $hasLines = (bool)$mine;
    $net = (float)$pv['NET'];
    $info = eppMvPartyInfo('S', $pv['SUPP'], $ctx);
    return [
        'id' => $pv['TRAN_ID'], 'date' => $pv['TRAN_DATE'], 'supp' => $pv['SUPP'],
        'suppName' => $pv['SUPP'] . ' - ' . trim((string)$pv['SUPP_NAME']) . (trim((string)$pv['CITY']) !== '' ? ' (' . trim((string)$pv['CITY']) . ')' : ''),
        'billNo' => trim((string)$pv['BILL_NO']), 'billDate' => (string)$pv['BILL_DATE'], 'crTerm' => (string)$pv['CR_TERM'],
        'creditDays' => $pv['CREDIT_DAYS'] === null ? '' : (string)$pv['CREDIT_DAYS'], 'dueOn' => (string)$pv['DUE_ON'],
        'dueDate' => (string)$pv['DUE_DATE'], 'submitBy' => (string)$pv['SUBMT_BY'], 'submitDate' => (string)$pv['SUBMT_DATE'],
        'remarks' => trim((string)$pv['REMARKS']), 'rndAcct' => (string)$pv['RND_ACCT'], 'rndAmt' => $pv['RND'],
        'bill' => $pv['BILL'], 'adjusted' => $pv['ADV'], 'net' => $pv['NET'],
        'status' => $pv['CONFIRMED'], 'statusText' => eppPvStatusText($pv['CONFIRMED']), 'confirmed' => $pv['CONFIRMED'] === 'Y',
        'confDate' => (string)$pv['CONF_DATE'], 'editable' => $editable,
        'canSend' => $editable && $pv['CONFIRMED'] === 'N' && $hasLines && (float)$pv['BILL'] > 0 && $net >= 0,
        'paidTillDate' => $info['paidTillDate'], 'msme' => $info['msme'],
        'grns' => $grns, 'adjustments' => $adj,
        'returns' => $pv['CONFIRMED'] === 'Y' ? [] : eppPvReturns(array_column($mine ?: $grns, 'id'), $ctx['site']),
        'qcPending' => $pv['CONFIRMED'] === 'Y' ? [] : eppPvQcPending($pv['SUPP'], $ctx['site']),
    ];
}

/** The site's rounding account (BCS_SYS_PARAMS acct_rnd), '' if none. */
function eppPvDefaultRndAcct(): string
{
    return trim((string)(multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'acct_rnd' AND STATUS = 'A'")[0]['VALUE'] ?? ''));
}

/** The page's data: {context, access, vouchers, suppliers, creditTerms, dueOn, employees, accounts, rndAcct[, voucher]}. */
function eppPvPage(array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppPvView($tranId, $ctx, $access) : null;
    $suppliers = eppPvSuppliers($ctx['site']);
    if ($view && !in_array($view['supp'], array_column($suppliers, 'value'), true)) {
        $suppliers[] = ['value' => $view['supp'], 'label' => $view['suppName']];
    }
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'vouchers' => eppPvList($ctx), 'suppliers' => $suppliers,
        'creditTerms' => eppMvCreditTerms(array_filter([$view['crTerm'] ?? ''])), 'dueOn' => EPP_PV_DUE_ON,
        'employees' => eppTsEmployees(array_filter([$view['submitBy'] ?? ''])),
        'accounts' => array_values(array_filter(eppTsAccounts(array_filter([$view['rndAcct'] ?? ''])), fn($a) => strlen($a['value']) <= 6)),
        'rndAcct' => eppPvDefaultRndAcct(),
    ];
    if ($tranId !== '') {
        $out['voucher'] = $view;
    }
    return $out;
}

/** A GRN of the site as its popup shows it (old po_vouch_details.php), or null. */
function eppPvGrnDetail(string $grn, string $site): ?array
{
    $h = multiRec(
        "SELECT TRIM(R.TRAN_ID) AS ID, TRIM(R.PURC_ORDER) AS PO, " . eppNjAmtSql('PO.ORD_AMT') . " AS ORD_AMT,
                TO_CHAR(R.TRAN_DATE, 'DD-MM-YYYY') AS DT, TRIM(R.SUPP_CODE) AS SUPP, S.SUPP_NAME, R.LR_NO, R.LORRY_NO,
                TO_CHAR(R.LR_DATE, 'DD-MM-YYYY') AS LR_DT, R.DC_NO, " . eppNjAmtSql('R.AMOUNT') . " AS AMT, " . eppNjAmtSql('R.TAX') . " AS TAX,
                " . eppNjAmtSql('NVL(R.AMOUNT, 0) + NVL(R.TAX, 0)') . " AS TOT
           FROM BCS_PO_RECEIPT R
           LEFT JOIN BCS_PURCHASE_ORDER PO ON PO.PURC_ORDER = R.PURC_ORDER
           LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = R.SUPP_CODE
          WHERE R.TRAN_ID = :p_id AND R.SITE_CODE = :p_site",
        [':p_id' => $grn, ':p_site' => $site]
    )[0] ?? null;
    if (!$h) {
        return null;
    }
    $items = array_map(fn($r) => [
        'id' => $r['ID'], 'item' => trim((string)$r['ITEM']), 'descr' => trim((string)$r['DESCR']), 'rate' => (string)$r['RATE'],
        'qty' => (string)$r['QTY'], 'tax' => $r['TAX'], 'net' => $r['NET'], 'lot' => trim((string)$r['LOT_NO']),
        'mfgDate' => (string)$r['MFG'], 'expiryDate' => (string)$r['EXP'],
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.ITEM_CODE AS ITEM, I.DESCR,
                TO_CHAR(D.RATE, 'FM99999999999990.0000', 'NLS_NUMERIC_CHARACTERS=''.,''') AS RATE,
                TO_CHAR(D.QUANTITY, 'FM99999999999990.999', 'NLS_NUMERIC_CHARACTERS=''.,''') AS QTY,
                " . eppNjAmtSql('D.TAX_AMT') . " AS TAX, " . eppNjAmtSql('D.NET_AMT') . " AS NET, D.LOT_NO,
                TO_CHAR(D.MFG_DATE, 'DD-MM-YYYY') AS MFG, TO_CHAR(D.EXPIRY_DATE, 'DD-MM-YYYY') AS EXP
           FROM BCS_PO_RECEIPT_DETAILS D
           LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $h['ID']]
    ) ?: []);
    return [
        'id' => $h['ID'], 'po' => (string)$h['PO'], 'orderAmount' => $h['ORD_AMT'], 'date' => $h['DT'],
        'supplier' => $h['SUPP'] . ' - ' . trim((string)$h['SUPP_NAME']), 'lrNo' => trim((string)$h['LR_NO']),
        'lorryNo' => trim((string)$h['LORRY_NO']), 'lrDate' => (string)$h['LR_DT'], 'dcNo' => trim((string)$h['DC_NO']),
        'gross' => $h['AMT'], 'tax' => $h['TAX'], 'total' => $h['TOT'], 'items' => $items,
    ];
}

/**
 * Whom a voucher's authorization task is for (old sendAuth): the first (by sequence) employee
 * of the company's active 'VOUCH' rule for the item series of its first GRN's purchase order
 * whose range holds the net amount, other than the maker, or whom they hand over to
 * (BCS_AUTH_EMP_TRANSFER). '' when none (the task is then for anyone who may authorize).
 */
function eppPvApprover(string $tranId, string $net, string $fin, string $empCode): string
{
    $row = multiRec(
        "SELECT EMPCODE FROM (
            SELECT NVL((SELECT MAX(T.EMP_CODE_TO) FROM BCS_AUTH_EMP_TRANSFER T
                         WHERE T.TRAN_SER = C.TRAN_SER AND T.EMP_CODE_FROM = E.EMP_CODE
                           AND TRUNC(SYSDATE) BETWEEN TRUNC(T.EFFEC_FROM) AND TRUNC(T.EFFEC_TO)), E.EMP_CODE) AS EMPCODE
              FROM BCS_AUTH_CONTROL C JOIN BCS_AUTH_EMP E ON C.ID = E.AUTH_ID
             WHERE " . eppObN(':p_net') . " BETWEEN C.MIN_AMT AND C.MAX_AMT AND C.FIN_ENTITY = :p_fin AND C.TRAN_SER = 'VOUCH'
               AND C.BANK_CODE = (SELECT MIN(PO.ITEM_SER) KEEP (DENSE_RANK FIRST ORDER BY D.ID)
                                    FROM BCS_PO_VOUCHER_DETAILS D JOIN BCS_PURCHASE_ORDER PO ON PO.PURC_ORDER = D.PURC_ORDER
                                   WHERE D.TRAN_ID = :p_tran)
               AND C.STATUS = 'A' AND E.STATUS = 'A' AND E.EMP_CODE <> :p_me
             ORDER BY E.AUTH_SEQ)
          WHERE ROWNUM = 1",
        [':p_net' => $net, ':p_fin' => $fin, ':p_tran' => $tranId, ':p_me' => $empCode]
    )[0] ?? null;
    return trim((string)($row['EMPCODE'] ?? ''));
}
