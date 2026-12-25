<?php
/*
 * EPP > Accounts > Payment > Debit / Credit Note Pay (old drcr_notepay.php, drcr_note_details.php
 * FLAG=D and drcr_note_sv.php confirm): the site's debit notes to suppliers (BCS_DRCR_PAY 'DRNPAY',
 * made when a purchase return is authorized), by supplier. Confirm (as the old page, no task):
 *   - the note is confirmed (CONFIRMED Y) with the supplier's credit note no / date;
 *   - it is posted (bcs_gentran.gentran 'DRNPAY', item series and order type of the return's
 *     purchase order);
 *   - a payable is made for it (BCS_MISC_PAYABLES, number GET_TRANID(site, year, 'PP'), series
 *     DRNPAY, due after the order's credit term), which a Payment Voucher can then adjust.
 *
 * Changes to the old page:
 *   - a note dated in another year is confirmed in that year (its period comes from the year);
 *   - the quantities shown are the item's totals on the GRN and the return (the old page showed
 *     the first lot it found);
 *   - the debit note print (reports/pdfReport/cr_dr_note.php) stays in the old EPP.
 */

require_once __DIR__ . "/../voucher/voucherCommon.php";

const EPP_DN_PROC = 'drcr_notepay.php';
const EPP_DN_TITLE = 'Debit / Credit Note Pay';

function eppDnAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_DN_PROC, EPP_DN_TITLE, null, $needEdit);
}

/** The suppliers with notes at the site: [{value, label, pending}] ("NAME - CODE", as the old list). */
function eppDnSuppliers(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['V'], 'label' => trim((string)$r['N']) . ' - ' . $r['V'] . ((int)$r['P'] ? " ({$r['P']} to confirm)" : ''),
        'pending' => (int)$r['P'],
    ], multiRec(
        "SELECT TRIM(D.SUPP_CODE) AS V, MAX(S.SUPP_NAME) AS N, SUM(CASE WHEN NVL(D.CONFIRMED, 'N') = 'N' THEN 1 ELSE 0 END) AS P
           FROM BCS_DRCR_PAY D JOIN BCS_SUPPLIER S ON S.SUPP_CODE = D.SUPP_CODE
          WHERE D.SITE_CODE = :p_site
          GROUP BY TRIM(D.SUPP_CODE)
          ORDER BY 2, 1",
        [':p_site' => $ctx['site']]
    ) ?: []);
}

/** A supplier's notes at the site, newest first (the old list). */
function eppDnList(string $supp, array $ctx): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'date' => $r['DT'], 'returnNo' => (string)$r['RET'],
        'invoiceNo' => trim((string)$r['VNO']) === trim((string)$r['RET']) ? '' : trim((string)$r['VNO']),
        'grnNo' => trim((string)$r['GRN']), 'dcNo' => trim((string)$r['DC']), 'po' => trim((string)$r['PO']), 'effDate' => (string)$r['EFF'],
        'amount' => $r['AMT'], 'confirmed' => $r['C'] === 'Y',
    ], multiRec(
        "SELECT TRIM(D.TRAN_ID) AS ID, TO_CHAR(D.TRAN_DATE, 'DD-MM-YYYY') AS DT, TRIM(D.PARENT_TRAN_ID) AS RET, D.VOUCH_NO AS VNO,
                R.TRAN_ID_REF AS GRN, R.DC_NO AS DC, R.PURC_ORDER AS PO, TO_CHAR(D.EFF_DATE, 'DD-MM-YYYY') AS EFF,
                " . eppObAmtSql('D.AMOUNT') . " AS AMT, NVL(TRIM(D.CONFIRMED), 'N') AS C
           FROM BCS_DRCR_PAY D
           LEFT JOIN BCS_PO_RECEIPT R ON R.TRAN_ID = D.PARENT_TRAN_ID
          WHERE D.SITE_CODE = :p_site AND TRIM(D.SUPP_CODE) = :p_supp
          ORDER BY D.TRAN_DATE DESC, D.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_supp' => $supp]
    ) ?: []);
}

/** A note of the site (raw), or null. */
function eppDnRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(D.TRAN_ID) AS TRAN_ID, TO_CHAR(D.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(D.SUPP_CODE) AS SUPP, S.SUPP_NAME,
                TRIM(D.PARENT_TRAN_ID) AS RET, R.TRAN_ID_REF AS GRN, R.PURC_ORDER AS PO, D.BILL_NO, TO_CHAR(D.BILL_DATE, 'YYYY-MM-DD') AS BILL_DATE,
                TRIM(D.CR_TERM) AS CR_TERM, T.SH_DESCR AS CR_TERM_NAME, D.REMARKS, NVL(TRIM(D.CONFIRMED), 'N') AS C,
                TO_CHAR(D.CONF_DATE, 'DD-MM-YYYY') AS CONF_DATE, D.SUPP_CR_NOTE, TO_CHAR(D.SUPP_CR_NOTE_DATE, 'YYYY-MM-DD') AS NOTE_DATE,
                " . eppObAmtSql('D.AMOUNT') . " AS AMT, TRIM(D.ACCT_CODE) AS ACCT, TRIM(D.CCTR_CODE) AS CCTR, TRIM(D.CURR_CODE) AS CURR,
                TRIM(PO.ITEM_SER) AS ITEM_SER, TRIM(PO.PORD_TYPE) AS PORD_TYPE, TRIM(PO.CR_TERM) AS PO_CR_TERM
           FROM BCS_DRCR_PAY D
           LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = D.SUPP_CODE
           LEFT JOIN BCS_PO_RECEIPT R ON R.TRAN_ID = D.PARENT_TRAN_ID
           LEFT JOIN BCS_PURCHASE_ORDER PO ON PO.PURC_ORDER = R.PURC_ORDER
           LEFT JOIN BCS_CREDIT_TERMS T ON T.CR_TERM = D.CR_TERM
          WHERE D.TRAN_ID = :p_id AND D.SITE_CODE = :p_site",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
}

/** A note with its lines, as the details popup shows it. */
function eppDnView(array $dn, string $access, array $ctx): array
{
    $lines = array_map(fn($r) => [
        'id' => $r['ID'], 'item' => $r['ITEM'], 'itemName' => trim((string)$r['DESCR']), 'rcpQty' => (string)$r['RCP'], 'retQty' => (string)$r['RET'],
        'taxClass' => trim((string)$r['TC']), 'taxChap' => trim((string)$r['TCH']), 'taxEnv' => trim((string)$r['TE']),
        'amount' => $r['AMT'], 'tax' => $r['TAX'], 'net' => $r['NET'],
    ], multiRec(
        "SELECT ROWNUM AS ID, X.* FROM (
            SELECT TRIM(D.ITEM_CODE) AS ITEM, I.DESCR, TRIM(D.TAX_CLASS) AS TC, TRIM(D.TAX_CHAP) AS TCH, TRIM(D.TAX_ENV) AS TE,
                   " . eppObAmtSql('D.DRCR_AMT') . " AS AMT, " . eppObAmtSql('D.TAX_AMT') . " AS TAX, " . eppObAmtSql('D.NET_AMT') . " AS NET,
                   (SELECT TO_CHAR(SUM(G.QUANTITY)) FROM BCS_PO_RECEIPT_DETAILS G WHERE G.TRAN_ID = :p_grn AND G.ITEM_CODE = D.ITEM_CODE) AS RCP,
                   (SELECT TO_CHAR(SUM(N.QUANTITY)) FROM BCS_PO_RECEIPT_DETAILS N WHERE N.TRAN_ID = :p_ret AND N.ITEM_CODE = D.ITEM_CODE) AS RET
              FROM BCS_DRCR_PAY_DET D
              LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
             WHERE D.TRAN_ID = :p_id
             ORDER BY D.ITEM_CODE) X",
        [':p_id' => $dn['TRAN_ID'], ':p_grn' => trim((string)$dn['GRN']), ':p_ret' => (string)$dn['RET']]
    ) ?: []);
    $inYear = $dn['TRAN_DATE'] >= $ctx['yearStart'] && $dn['TRAN_DATE'] <= $ctx['yearEnd'];
    return [
        'id' => $dn['TRAN_ID'], 'date' => $dn['TRAN_DATE'], 'supp' => $dn['SUPP'], 'suppName' => trim((string)$dn['SUPP_NAME']),
        'returnNo' => (string)$dn['RET'], 'grnNo' => trim((string)$dn['GRN']), 'po' => trim((string)$dn['PO']), 'amount' => $dn['AMT'],
        'billNo' => trim((string)$dn['BILL_NO']), 'crTerm' => trim((string)$dn['CR_TERM_NAME']) ?: (string)$dn['CR_TERM'],
        'remarks' => trim((string)$dn['REMARKS']), 'confirmed' => $dn['C'] === 'Y', 'confDate' => (string)$dn['CONF_DATE'],
        'suppNote' => trim((string)$dn['SUPP_CR_NOTE']), 'suppNoteDate' => (string)$dn['NOTE_DATE'], 'inYear' => $inYear,
        'canConfirm' => $access === 'edit' && $dn['C'] === 'N' && $inYear, 'lines' => $lines,
    ];
}

/** The page's data: {context, access, suppliers[, supp, notes]}. */
function eppDnPage(array $ctx, string $access, string $supp = ''): array
{
    $out = ['context' => eppVchContextOut($ctx), 'access' => $access, 'suppliers' => eppDnSuppliers($ctx)];
    if ($supp !== '') {
        $out['supp'] = $supp;
        $out['notes'] = eppDnList($supp, $ctx);
    }
    return $out;
}
