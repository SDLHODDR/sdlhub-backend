<?php
/*
 * EPP > System > Data Process > GRN (old grn_correction.php, po_receipt_sv.php?reCalTax and
 * ?grnCorrection).
 *
 * Corrects a confirmed purchase receipt (BCS_PO_RECEIPT, series P-RCP) of the EPP site and year
 * that has no purchase voucher yet (VOUCH_CREATED 'N'), as the old page:
 * - a line's quantity, rate or tax environment is changed and saved at once: its tax is
 *   worked out again (utility_proc.get_tax, which replaces the line's BCS_TAX_TRAN rows), the
 *   line and the GRN totals are updated;
 * - "Process Transaction" posts the GRN to the GL again: the old posting is reversed
 *   (bcs_gentran.gentran_reverse) and made again from the current amounts (getInv_Param_Val,
 *   gentran).
 * Stock, QC and the purchase order are not changed (as before). Each step is one transaction.
 *
 * Access: users whose EPP profiles have the screen (grn_correction.php).
 */

require_once __DIR__ . "/../item/itemCommon.php";

const EPP_GRN_SER = 'P-RCP';

eppItemAccess($empCode, 'grn_correction.php', 'GRN correction');

/** The EPP site and year: [site, frDate, toDate, year]; stops when not chosen. */
function eppGrnContext(): array
{
    $ctx = $_SESSION['epp_context'] ?? [];
    $site = (string)($ctx['site'] ?? '');
    if ($site === '' || empty($ctx['frDate']) || empty($ctx['toDate']) || empty($ctx['year'])) {
        apiResponse(false, "Please choose your EPP year and site first.", null, 400);
    }
    return [$site, (string)$ctx['frDate'], (string)$ctx['toDate'], (string)$ctx['year']];
}

/** Conditions of a GRN that can be corrected (binds :p_site, :p_fr, :p_to). */
const EPP_GRN_OPEN = "R.SITE_CODE = :p_site AND R.TRAN_SER = 'P-RCP' AND R.CONFIRMED = 'Y' AND R.VOUCH_CREATED = 'N'
    AND R.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')";

/** GRNs that can be corrected, latest first: [{value, label}]. */
function eppGrnList(): array
{
    [$site, $fr, $to] = eppGrnContext();
    return array_map(fn($r) => [
        'value' => trim((string)$r['TRAN_ID']),
        'label' => trim((string)$r['TRAN_ID']) . ' - ' . trim((string)($r['SUPP_NAME'] ?? '')) . ' (' . trim((string)($r['PURC_ORDER'] ?? '')) . ')',
    ], multiRec(
        "SELECT R.TRAN_ID, R.PURC_ORDER, utility_proc.get_sundry_name('S', R.SUPP_CODE) AS SUPP_NAME
           FROM BCS_PO_RECEIPT R
          WHERE " . EPP_GRN_OPEN . "
          ORDER BY R.TRAN_ID DESC",
        [':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    ) ?: []);
}

/** Active tax environments (with a state row), as the old page: [{value, label}]. */
function eppGrnTaxEnvs(): array
{
    return eppItemOpts(multiRec(
        "SELECT DISTINCT A.TAX_ENV AS V, B.DESCR AS D FROM BCS_TAX_ENV_STATE A
           JOIN BCS_TAX_ENVIRONMENTS B ON B.TAX_ENV = A.TAX_ENV
          WHERE B.STATUS = 'A' ORDER BY 1"
    ));
}

/** Number as text without trailing zeros ("" for null). */
function eppGrnNum($v): string
{
    if ($v === null || $v === '') {
        return '';
    }
    $s = (string)$v;
    if (str_starts_with($s, '.')) {
        $s = '0' . $s;
    } elseif (str_starts_with($s, '-.')) {
        $s = '-0' . substr($s, 1);
    }
    return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
}

/**
 * One GRN that can be corrected, or null:
 * {tranId, date, purcOrder, poDate, suppCode, suppName, amount, tax, netAmt, glAmount, needsProcess,
 *  lines: [{id, itemCode, itemDescr, lotNo, quantity, rate, amount, taxEnv, taxAmt, netAmt}],
 *  taxes: [{descr, taxable, amount}], totals: {tax, net}}.
 */
function eppGrnGet(string $tranId): ?array
{
    [$site, $fr, $to] = eppGrnContext();
    $rows = multiRec(
        "SELECT R.TRAN_ID, TO_CHAR(R.TRAN_DATE, 'DD-Mon-YYYY') AS TRAN_TXT, R.PURC_ORDER, R.SUPP_CODE,
                utility_proc.get_sundry_name('S', R.SUPP_CODE) AS SUPP_NAME,
                TO_CHAR(P.ORD_DATE, 'DD-MON-YYYY') AS PO_DATE,
                R.AMOUNT, R.TAX, R.NET_AMT,
                (SELECT SUM(G.CR_AMT) FROM BCS_GL_TRACE G WHERE G.REF_ID = R.TRAN_ID AND G.REF_SER = 'P-RCP') AS GL_AMT
           FROM BCS_PO_RECEIPT R
           LEFT JOIN BCS_PURCHASE_ORDER P ON P.PURC_ORDER = R.PURC_ORDER
          WHERE R.TRAN_ID = :p_id AND " . EPP_GRN_OPEN,
        [':p_id' => $tranId, ':p_site' => $site, ':p_fr' => $fr, ':p_to' => $to]
    );
    if (empty($rows)) {
        return null;
    }
    $r = $rows[0];

    // The old page listed lines through the PO line with the same rate, so a line whose rate
    // had been corrected dropped off the list; lines are read from the receipt itself here.
    $lines = array_map(fn($d) => [
        'id'        => (string)$d['ID'],
        'itemCode'  => trim((string)$d['ITEM_CODE']),
        'itemDescr' => trim((string)($d['DESCR'] ?? '')),
        'lotNo'     => trim((string)($d['BATCH_NO'] ?? '')),
        'quantity'  => eppGrnNum($d['QUANTITY']),
        'rate'      => eppGrnNum($d['RATE']),
        'amount'    => eppGrnNum($d['LINE_AMT']),
        'taxEnv'    => trim((string)($d['TAX_ENV'] ?? '')),
        'taxAmt'    => eppGrnNum($d['TAX_AMT']),
        'netAmt'    => eppGrnNum($d['NET_AMT']),
    ], multiRec(
        "SELECT D.ID, D.ITEM_CODE, I.DESCR, D.BATCH_NO, D.QUANTITY, D.RATE, ROUND(D.QUANTITY * D.RATE, 2) AS LINE_AMT,
                D.TAX_ENV, D.TAX_AMT, D.NET_AMT
           FROM BCS_PO_RECEIPT_DETAILS D
           LEFT JOIN BCS_ITEM I ON I.ITEM_CODE = D.ITEM_CODE
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $tranId]
    ) ?: []);

    $taxes = array_map(fn($t) => [
        'descr'   => trim((string)($t['TAX_DESC'] ?? $t['TAX_CODE'])),
        'taxable' => eppGrnNum($t['TAXABLE_AMT']),
        'amount'  => eppGrnNum($t['TAX_AMT']),
    ], multiRec(
        "SELECT TAX_CODE, TAX_SEQ, GET_TAX_DESC(TAX_CODE) AS TAX_DESC,
                SUM(NVL(TAXABLE_AMT, 0)) AS TAXABLE_AMT, SUM(NVL(TAX_AMT, 0)) AS TAX_AMT
           FROM BCS_TAX_TRAN
          WHERE TRAN_ID = :p_id AND TRAN_REF = 'P-RCP'
          GROUP BY TAX_CODE, TAX_SEQ, GET_TAX_DESC(TAX_CODE)
          ORDER BY TO_NUMBER(TAX_SEQ)",
        [':p_id' => $tranId]
    ) ?: []);

    $netAmt = (float)($r['NET_AMT'] ?? 0);
    $gl = $r['GL_AMT'];
    return [
        'tranId'       => trim((string)$r['TRAN_ID']),
        'date'         => (string)$r['TRAN_TXT'],
        'purcOrder'    => trim((string)($r['PURC_ORDER'] ?? '')),
        'poDate'       => (string)($r['PO_DATE'] ?? ''),
        'suppCode'     => trim((string)($r['SUPP_CODE'] ?? '')),
        'suppName'     => trim((string)($r['SUPP_NAME'] ?? '')),
        'amount'       => eppGrnNum($r['AMOUNT']),
        'tax'          => eppGrnNum($r['TAX']),
        'netAmt'       => eppGrnNum($r['NET_AMT']),
        'glAmount'     => eppGrnNum($gl),
        // As the old page: the GL credit total doesn't match the GRN's net amount.
        'needsProcess' => $gl === null || abs((float)$gl - $netAmt) > 0.005,
        'lines'        => $lines,
        'taxes'        => $taxes,
        'totals'       => [
            'tax' => eppGrnNum(array_sum(array_map(fn($l) => (float)$l['taxAmt'], $lines))),
            'net' => eppGrnNum(array_sum(array_map(fn($l) => (float)$l['netAmt'], $lines))),
        ],
    ];
}

/**
 * Runs a PL/SQL block in the open transaction. $out: OUT bind names (read back as text).
 * Returns the binds after the call. Throws on an Oracle error.
 */
function eppGrnPlsql(string $sql, array $binds, array $out = []): array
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

/** Locks the GRN row for this transaction (two users correcting it at once wait for each other). */
function eppGrnLock(string $tranId): void
{
    $b = [':p_id' => $tranId];
    eppItemExec("UPDATE BCS_PO_RECEIPT SET TRAN_ID = TRAN_ID WHERE TRAN_ID = :p_id", $b);
}

/** Puts the GRN's totals back in step with its lines (old update_amt). */
function eppGrnUpdateTotals(string $tranId): void
{
    $b = [':p_id' => $tranId];
    eppItemExec(
        "UPDATE BCS_PO_RECEIPT R
            SET (AMOUNT, TAX, NET_AMT) = (SELECT SUM(D.QUANTITY * D.RATE), SUM(D.TAX_AMT), SUM(D.NET_AMT)
                                            FROM BCS_PO_RECEIPT_DETAILS D WHERE D.TRAN_ID = R.TRAN_ID)
          WHERE R.TRAN_ID = :p_id",
        $b
    );
}
