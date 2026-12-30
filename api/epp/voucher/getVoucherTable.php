<?php
/*
 * The table view of the Accounts voucher / payment pages: the site's records of the EPP year
 * (Receivables: the site's opening bills, any year, as its page), with their main fields only.
 *
 * Request:  GET ?kind=<kind>  -> [{ id, date, party, ref, remarks, amount, status, statusText,
 *                                   changedOn, changedBy, changedKey }]
 *   Vouchers: jv Journal, mv Misc, av Advance, ip / ir IBCA Payable / Receivable, nj Netting JV,
 *             na Netting JV - Ac, bv Bulk, pv Purchase, ex Expense.
 *   Payments: mp Payment Voucher, dp Direct Payment, md / mc Misc Debit / Credit Note, pc Payment
 *             Dishonor / Cancel.
 *   Op. Balance: rcv Receivables (id = "<customer>|<tran id>", to open the bill on its customer).
 *
 * Each kind needs the access of its own page (as its get endpoint). The rows are the ones its
 * picker lists (same tables and filters), last changed first on the page.
 */

$kind = strtolower(trim((string)($_GET['kind'] ?? '')));
const EPP_VT_COMMON = [
    'jv' => 'journalCommon.php', 'mv' => 'miscCommon.php', 'av' => 'miscCommon.php', 'ip' => 'ibcaCommon.php',
    'ir' => 'ibcaCommon.php', 'nj' => 'nettingCommon.php', 'na' => 'nettingAcCommon.php', 'bv' => 'bulkCommon.php',
    'pv' => 'poVoucherCommon.php', 'ex' => 'expenseCommon.php',
    'mp' => '../payment/mpCommon.php', 'dp' => '../payment/dpCommon.php', 'md' => '../payment/mnCommon.php',
    'mc' => '../payment/mnCommon.php', 'pc' => '../payment/pcCommon.php', 'rcv' => '../accounts/opBalCommon.php',
];
require_once __DIR__ . '/' . (EPP_VT_COMMON[$kind] ?? 'voucherCommon.php');

/** Text of a column ("" for null). */
function eppVtT($v): string
{
    return trim((string)($v ?? ''));
}

/** SQL of the changed on / by / sort key of alias $a's columns $on / $by ($by null: none kept). */
function eppVtChgSql(string $a, string $on, ?string $by): string
{
    return "TO_CHAR({$a}.{$on}, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR({$a}.{$on}, 'YYYYMMDDHH24MISS') AS CHG_KEY, "
        . ($by ? "NVL(GET_EMP_NAME({$a}.{$by}), {$a}.{$by})" : "NULL") . " AS BY_NAME";
}

/**
 * The rows: $sql selects ID, DT, PARTY, REF, REM, AMT, ST (+ eppVtChgSql); $status maps ST to its text.
 * The year binds (:p_site, :p_from, :p_to) are added unless $binds are given.
 */
function eppVtRows(string $sql, callable $status, array $ctx, ?array $binds = null): array
{
    $binds ??= [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']];
    return array_map(fn($r) => [
        'id' => eppVtT($r['ID']), 'date' => eppVtT($r['DT']), 'party' => eppVtT($r['PARTY'] ?? ''), 'ref' => eppVtT($r['REF'] ?? ''),
        'remarks' => eppVtT($r['REM'] ?? ''), 'amount' => eppVtT($r['AMT'] ?? ''), 'status' => eppVtT($r['ST'] ?? ''),
        'statusText' => $status(eppVtT($r['ST'] ?? '')),
        'changedOn' => eppVtT($r['CHG_TXT']), 'changedBy' => eppVtT($r['BY_NAME']), 'changedKey' => eppVtT($r['CHG_KEY']),
    ], multiRec($sql, $binds) ?: []);
}

const EPP_VT_YEAR = "TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')";

/** Journal vouchers (null JV_TYPE) / Netting JV (K, party From) / Netting JV - Ac (A, the voucher's party). */
function eppVtJournal(array $ctx, string $jvType): array
{
    $typeSql = $jvType === '' ? 'JV_TYPE IS NULL' : "JV_TYPE = '{$jvType}'";
    $party = $jvType === '' ? "NULL" : eppVchPartySql('M');
    $joins = $jvType === '' ? '' : eppVchPartyJoins('M');
    // The saved Dr can be empty on vouchers made elsewhere: their lines' sum then (netting lines are adjustments: as saved).
    $dr = $jvType === 'K' ? 'J.DR_AMT'
        : "NVL(J.DR_AMT, (SELECT SUM(D.AMOUNT) FROM BCS_JOURNAL_DET D WHERE D.TRAN_ID = J.TRAN_ID AND D.DRCR_FLAG = 'D'))";
    $status = $jvType === 'K'
        ? fn($s) => EPP_NJ_STATUS[substr($s, 0, 1)] ?? $s
        : fn($s) => eppVchStatusText(substr($s, 0, 1), substr($s, 1, 1));
    return eppVtRows(
        "SELECT TRIM(M.TRAN_ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT, {$party} AS PARTY, M.REMARKS AS REM,
                " . eppObAmtSql('M.DR_AMT') . " AS AMT, NVL(TRIM(M.STATUS), 'N') || NVL(TRIM(M.CONFIRMED), 'N') AS ST,
                " . eppVtChgSql('M', 'CHG_DATE', 'CHG_USER') . "
           FROM (SELECT J.TRAN_ID, J.TRAN_DATE, J.REMARKS, {$dr} AS DR_AMT, J.STATUS, J.CONFIRMED, J.CHG_DATE, J.CHG_USER,
                        J.SUNDRY_TYPE_FROM AS SUNDRY_TYPE, J.SUNDRY_CODE_FROM AS SUNDRY_CODE
                   FROM BCS_JOURNAL J WHERE J.SITE_CODE = :p_site AND J.{$typeSql} AND J." . EPP_VT_YEAR . ") M
           {$joins}
          ORDER BY M.TRAN_ID DESC",
        $status,
        $ctx
    );
}

try {
    $ctx = $kind === 'rcv' ? eppObContext() : eppVchContext();
    switch ($kind) {
        case 'jv':
            eppJvAccess($empCode);
            apiResponse(true, "", eppVtJournal($ctx, ''));
        case 'nj':
            eppNjAccess($empCode);
            apiResponse(true, "", eppVtJournal($ctx, 'K'));
        case 'na':
            eppNaAccess($empCode);
            apiResponse(true, "", eppVtJournal($ctx, 'A'));

        case 'mv':
        case 'av':
            $mk = strtoupper($kind);
            eppMvAccess($empCode, $mk);
            apiResponse(true, "", eppVtRows(
                "SELECT TRIM(M.TRAN_ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT, " . eppVchPartySql('M') . " AS PARTY,
                        M.BILL_NO AS REF, M.REMARKS AS REM, " . eppObAmtSql('M.BILL_AMT') . " AS AMT, NVL(TRIM(M.CONFIRMED), 'N') AS ST,
                        " . eppVtChgSql('M', 'CHG_ON', 'CHG_BY') . "
                   FROM BCS_MISC_VOUCHER M
                   " . eppVchPartyJoins('M') . "
                  WHERE M.SITE_CODE = :p_site AND M.TRAN_TYPE = :p_kind AND M." . EPP_VT_YEAR . "
                  ORDER BY M.TRAN_ID DESC",
                fn($s) => eppMvStatusText($s),
                $ctx,
                [':p_site' => $ctx['site'], ':p_kind' => $mk, ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
            ));

        case 'ip':
        case 'ir':
            $ik = strtoupper(substr($kind, 1));
            eppIbcaAccess($empCode, $ik);
            $table = eppIbcaCfg($ik)['table'];
            apiResponse(true, "", eppVtRows(
                "SELECT TRIM(M.TRAN_ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT, TRIM(M.SITE_CODE_TO) AS PARTY, M.REMARKS AS REM,
                        " . eppObAmtSql('M.AMOUNT') . " AS AMT, NVL(TRIM(M.CONFIRMED), 'N') AS ST, " . eppVtChgSql('M', 'CHG_ON', 'CHG_BY') . "
                   FROM {$table} M
                  WHERE M.SITE_CODE_FROM = :p_site AND M." . EPP_VT_YEAR . "
                  ORDER BY M.TRAN_ID DESC",
                fn($s) => EPP_IBCA_STATUS[$s] ?? $s,
                $ctx
            ));

        case 'bv':
            eppBvAccess($empCode);
            // party = the voucher type (Advance / Misc Voucher); amount = the employees' total.
            apiResponse(true, "", array_map(fn($r) => ['party' => EPP_BV_TYPES[$r['party']] ?? $r['party']] + $r, eppVtRows(
                "SELECT TO_CHAR(M.ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT, TRIM(M.VOUCH_TYPE) AS PARTY, M.REMARKS1 AS REM,
                        " . eppObAmtSql('(SELECT SUM(D.AMOUNT) FROM BCS_BULK_VOUCHER_DET D WHERE D.REF_ID = M.ID)') . " AS AMT,
                        NVL(TRIM(M.STATUS), 'N') AS ST, " . eppVtChgSql('M', 'CHG_ON', 'CHG_BY') . "
                   FROM BCS_BULK_VOUCHER M
                  WHERE M.SITE_CODE = :p_site AND M." . EPP_VT_YEAR . "
                  ORDER BY M.ID DESC",
                fn($s) => EPP_BV_STATUS[$s] ?? $s,
                $ctx
            )));

        case 'pv':
            eppPvAccess($empCode);
            apiResponse(true, "", eppVtRows(
                "SELECT TRIM(M.TRAN_ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT, NVL(S.SUPP_NAME, M.SUPP_CODE) AS PARTY,
                        M.BILL_NO AS REF, " . eppObAmtSql('M.NET_AMT') . " AS AMT, NVL(TRIM(M.CONFIRMED), 'N') AS ST,
                        " . eppVtChgSql('M', 'CHG_ON', 'CHG_BY') . "
                   FROM BCS_PO_VOUCHER M
                   LEFT JOIN BCS_SUPPLIER S ON S.SUPP_CODE = M.SUPP_CODE
                  WHERE M.SITE_CODE = :p_site AND M." . EPP_VT_YEAR . "
                  ORDER BY M.TRAN_ID DESC",
                fn($s) => eppPvStatusText($s),
                $ctx
            ));

        case 'ex':
            eppExAccess($empCode);
            apiResponse(true, "", eppVtRows(
                "SELECT TO_CHAR(M.ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT, " . eppVchPartySql('M') . " AS PARTY,
                        M.BILL_NO AS REF, E.DESCR AS REM, " . eppObAmtSql('M.TOT_AMT') . " AS AMT, NVL(TRIM(M.STATUS), 'N') AS ST,
                        " . eppVtChgSql('M', 'CHG_ON', 'CHG_BY') . "
                   FROM BCS_EXP_TRAN M
                   LEFT JOIN BCS_EXP_SETUP E ON E.ID = M.SETUP_ID
                   " . eppVchPartyJoins('M') . "
                  WHERE M.SITE_CODE = :p_site AND M." . EPP_VT_YEAR . "
                  ORDER BY M.ID DESC",
                fn($s) => EPP_EX_STATUS[$s] ?? $s,
                $ctx
            ));

        case 'mp':
            eppMpAccess($empCode);
            apiResponse(true, "", eppVtRows(
                "SELECT TRIM(M.TRAN_ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT, " . eppVchPartySql('M') . " AS PARTY,
                        M.REF_NO AS REF, B.BANK_NAME AS REM, " . eppObAmtSql('M.NET_AMT') . " AS AMT,
                        CASE WHEN M.CONFIRMED = 'Y' THEN 'Y' ELSE NVL(TRIM(M.STATUS), 'N') END AS ST, " . eppVtChgSql('M', 'CHG_ON', 'CHG_BY') . "
                   FROM BCS_MISC_PAYMENT M
                   LEFT JOIN BCS_BANK B ON TRIM(B.BANK_CODE) = TRIM(M.BANK_CODE)
                   " . eppVchPartyJoins('M') . "
                  WHERE M.SITE_CODE = :p_site AND M." . EPP_VT_YEAR . " AND NVL(M.STATUS, 'N') <> 'X' AND M.SUNDRY_CODE IS NOT NULL
                  ORDER BY M.TRAN_ID DESC",
                fn($s) => eppMpStatusText($s),
                $ctx
            ));

        case 'dp':
            eppDpAccess($empCode);
            apiResponse(true, "", eppVtRows(
                "SELECT TRIM(M.TRAN_ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT,
                        CASE WHEN M.SUNDRY_TYPE = 'O' THEN TRIM(M.SUNDRY_CODE || ' ' || M.CHQ_NAME) ELSE " . eppVchPartySql('M') . " END AS PARTY,
                        M.REF_NO AS REF, B.BANK_NAME AS REM, " . eppObAmtSql('M.NET_AMT') . " AS AMT, NVL(TRIM(M.CONFIRMED), 'N') AS ST,
                        " . eppVtChgSql('M', 'CHG_DATE', 'CHG_USER') . "
                   FROM BCS_PAYMENT_EXP M
                   LEFT JOIN BCS_BANK B ON TRIM(B.BANK_CODE) = TRIM(M.BANK_CODE)
                   " . eppVchPartyJoins('M') . "
                  WHERE M.SITE_CODE = :p_site AND M." . EPP_VT_YEAR . "
                  ORDER BY M.TRAN_ID DESC",
                fn($s) => eppDpStatusText($s),
                $ctx
            ));

        case 'md':
        case 'mc':
            $nk = eppMnKind(strtoupper(substr($kind, 1)));
            eppMnAccess($nk, $empCode);
            apiResponse(true, "", eppVtRows(
                "SELECT TRIM(M.TRAN_ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT, " . eppVchPartySql('M') . " AS PARTY,
                        M.REMARKS AS REM, " . eppObAmtSql('M.AMOUNT') . " AS AMT, NVL(TRIM(M.CONFIRMED), 'N') AS ST,
                        " . eppVtChgSql('M', 'CHG_DATE', 'CHG_USER') . "
                   FROM BCS_MISC_DRCR_RCP M
                   " . eppVchPartyJoins('M') . "
                  WHERE M.SITE_CODE = :p_site AND M." . EPP_VT_YEAR . "
                    AND M.DRCR_FLAG = :p_flag AND M.SUNDRY_TYPE IN (" . eppMnTypesSql($nk) . ")
                  ORDER BY M.ID DESC",
                fn($s) => eppMnStatusText($s),
                $ctx,
                [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd'], ':p_flag' => $nk['flag']]
            ));

        case 'pc':
            eppPcAccess($empCode);
            apiResponse(true, "", eppVtRows(
                "SELECT TRIM(M.TRAN_ID) AS ID, TO_CHAR(M.TRAN_DATE, 'DD-Mon-YYYY') AS DT,
                        " . eppPcPartySql('M', "DECODE(M.SUNDRY_TYPE, 'E', 'SALARY', 'VOUCHER')") . " AS PARTY,
                        TRIM(M.PAYMENT_NO) AS REF, M.REMARKS AS REM, " . eppObAmtSql('M.NET_AMT') . " AS AMT, NVL(TRIM(M.CONFIRMED), 'N') AS ST,
                        " . eppVtChgSql('M', 'CHG_ON', 'CHG_BY') . "
                   FROM BCS_MISC_PAYMENT_CANC M
                   " . eppVchPartyJoins('M') . "
                  WHERE M.SITE_CODE = :p_site AND M." . EPP_VT_YEAR . "
                  ORDER BY M.TRAN_ID DESC",
                fn($s) => eppPcStatusText($s),
                $ctx
            ));

        case 'rcv':
            eppObAccess($empCode, 'rcv');
            // Open bills: amount = total, ref = bill no, remarks = the adjusted amount; ST = the customer's code (no status).
            apiResponse(true, "", array_map(fn($r) => [
                'id' => "{$r['status']}|{$r['id']}", 'tranId' => $r['id'], 'cust' => $r['status'], 'adjusted' => $r['remarks'],
                'remarks' => '', 'status' => '',
            ] + $r, eppVtRows(
                "SELECT TRIM(B.TRAN_ID) AS ID, TO_CHAR(B.TRAN_DATE, 'DD-Mon-YYYY') AS DT, TRIM(B.CUST_CODE) || ' - ' || C.CUST_NAME AS PARTY,
                        B.REF_NO AS REF, " . eppObAmtSql('B.ADJ_AMT') . " AS REM, " . eppObAmtSql('B.TOT_AMT') . " AS AMT,
                        TRIM(B.CUST_CODE) AS ST, " . eppVtChgSql('B', 'CHG_ON', null) . "
                   FROM BCS_RECEIVABLES B
                   LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = B.CUST_CODE
                  WHERE B.SITE_CODE = :p_site AND B.REF_TYPE = 'OPN'
                  ORDER BY B.ID DESC",
                fn($s) => '',
                $ctx,
                [':p_site' => $ctx['site']]
            )));

        default:
            apiResponse(false, "Unknown list.", null, 400);
    }
} catch (Throwable $e) {
    eppAcFail($e, "getVoucherTable", "Unable to load the records.");
}
