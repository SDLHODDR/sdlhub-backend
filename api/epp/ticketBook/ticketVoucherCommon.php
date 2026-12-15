<?php
/*
 * Ticket Booking Voucher (old ticket_voucher.php, ticket_voucher_det.php and
 * ticket_book_sv.php?saveVouch / saveVouchDet / getTax / auth / authDataPers / saveDoc).
 *
 * A supplier's bill for tickets of the EPP site (BCS_TRVL_BILLS, STATUS 'N' until posted, 'C'
 * after), type I = invoice or C = credit note, optionally "personal booking". Its lines
 * (BCS_TRVL_BILLS_DET) are the ticked tickets, each with a basic amount (account, cost centre,
 * analysis, HSN) and service charges (account, cost centre, analysis, tax environment, tax).
 * Tickets offered:
 *   I  booked tickets of the supplier (same personal flag, this site) not in another invoice,
 *   C  cancelled tickets of the supplier (same personal flag, this site) not in a posted credit note.
 *
 * Posting ("Create Voucher" / "Create Debit Note"), as the old page:
 *   I  misc. voucher BCS_MISC_VOUCHER (MV, UTILITY_PROC.GET_TRANID) with a line per basic and
 *      service amount (tax by UTILITY_PROC.GET_TAX 'M-VOUC') and the rounding line (cost centre
 *      CORP); task "misc_voucher_det"; the bill's VOUCHER_NO.
 *   C  debit note BCS_MISC_DRCR_RCP (MDRCRD, GET_TRANID 'MD') when there is a basic amount, with
 *      the basic amounts, the service charges and their taxes (from BCS_TAX_TRAN) negative and
 *      the rounding line; task "misc_dr_note_pay"; the bill's DEBIT_NOTE.
 *   Then the bill is 'C' and its tickets VOUCH_CREATED 'Y'.
 * Personal bookings are only confirmed (STATUS 'C'), nothing is posted.
 * Posted bills can't be changed (the old page let them be saved and posted again).
 */

require_once __DIR__ . "/ticketCommon.php";

const EPP_TKV_TYPES = ['I' => 'Invoice', 'C' => 'Credit Note'];

/** The ticket booking accounts of the company (BCS_FINENT_PARAMS TICKET_BOOK_ACCT). */
function eppTkvAccounts(string $fin): array
{
    $param = eppTktStr(multiRec(
        "SELECT PARAM_VALUE FROM BCS_FINENT_PARAMS WHERE PARAM_NAME = 'TICKET_BOOK_ACCT' AND FIN_ENTITY = :p_fin AND STATUS = 'A'",
        [':p_fin' => $fin]
    )[0]['PARAM_VALUE'] ?? '');
    $codes = array_values(array_filter(array_map('trim', explode(',', $param))));
    if (!$codes) {
        return [];
    }
    $binds = [];
    foreach ($codes as $i => $c) {
        $binds[":p_a{$i}"] = $c;
    }
    $rows = eppTktOpts(multiRec(
        "SELECT DISTINCT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' AND ACCT_CODE IN (" . implode(', ', array_keys($binds)) . ") ORDER BY 1",
        $binds
    ) ?: []);
    // Keep the parameter's order (the first one is the default).
    usort($rows, fn($a, $b) => array_search($a['value'], $codes) <=> array_search($b['value'], $codes));
    return $rows;
}

/** {acct: {cctrs, anals}} for the accounts. */
function eppTkvAcctLists(array $accounts): array
{
    $out = [];
    foreach ($accounts as $a) {
        $acct = $a['value'];
        $out[$acct] = [
            'cctrs' => eppTktOpts(multiRec(
                "SELECT A.CCTR_CODE AS V, C.DESCR AS D FROM BCS_COSTCTR C JOIN BCS_ACCT_CCTR A ON A.CCTR_CODE = C.CCTR_CODE
                  WHERE C.STATUS = 'A' AND A.ACCT_CODE = :p_acct ORDER BY 1",
                [':p_acct' => $acct]
            ) ?: []),
            'anals' => eppTktOpts(multiRec(
                "SELECT AN.ANAL_CODE AS V, A.DESCR AS D FROM BCS_ANALYSIS A JOIN BCS_ACCT_ANALYSIS AN ON AN.ANAL_CODE = A.ANAL_CODE
                  WHERE A.STATUS = 'A' AND AN.ACCT_CODE = :p_acct ORDER BY 2",
                [':p_acct' => $acct]
            ) ?: []),
        ];
    }
    return $out;
}

/** Tax environments for the supplier's tax class at the site. */
function eppTkvTaxEnvs(string $supp, string $site): array
{
    $class = eppTktStr(multiRec(
        "SELECT NVL(A.TAX_CLASS, B.TAX_CLASS) AS TC FROM BCS_SITE_SUPPLIER A JOIN BCS_SUPPLIER B ON B.SUPP_CODE = A.SUPP_CODE
          WHERE A.SUPP_CODE = :p_supp AND A.SITE_CODE = :p_site",
        [':p_supp' => $supp, ':p_site' => $site]
    )[0]['TC'] ?? '');
    return eppTktOpts(multiRec(
        "SELECT DISTINCT A.TAX_ENV AS V, B.DESCR AS D FROM BCS_TAX_ENV_STATE A JOIN BCS_TAX_ENVIRONMENTS B ON B.TAX_ENV = A.TAX_ENV
          WHERE TRIM(A.TAX_CLASS) = NVL(:p_class, A.TAX_CLASS) AND B.STATUS = 'A' ORDER BY 1 DESC",
        [':p_class' => $class]
    ) ?: []);
}

/** Bills of the site in the EPP year, for the picker: [{value, label}]. */
function eppTkvBills(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => eppTktStr($r['ID']),
        'label' => (eppTktStr($r['TRAN_TYPE']) === 'I' ? 'INVOICE' : 'CREDIT NOTE') . ' ' . eppTktStr($r['TD']) . ' ' . eppTktStr($r['SUPP_NAME'])
            . ', BILL NO: ' . eppTktStr($r['REF_NO']) . ', AMT: ' . eppTktStr($r['NET_AMT'])
            . (eppTktStr($r['POSTED']) !== '' ? ', ' . eppTktStr($r['POSTED']) : (eppTktStr($r['STATUS']) === 'C' ? ', CONFIRMED' : '')),
    ], multiRec(
        "SELECT B.ID, B.TRAN_TYPE, TO_CHAR(B.TRAN_DATE, 'DD-Mon-YYYY') AS TD, S.SUPP_NAME, B.REF_NO, B.NET_AMT, B.STATUS,
                DECODE(B.TRAN_TYPE, 'I', B.VOUCHER_NO, B.DEBIT_NOTE) AS POSTED
           FROM BCS_TRVL_BILLS B JOIN BCS_SUPPLIER S ON S.SUPP_CODE = B.SUPP_CODE
          WHERE B.SITE_CODE = :p_site AND B.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY B.ID DESC",
        [':p_site' => $ctx['site'], ':p_fr' => $ctx['frDate'], ':p_to' => $ctx['toDate']]
    ) ?: []);
}

/** A bill of the site (row) or null. */
function eppTkvGetBill(string $id, string $site): ?array
{
    if (!ctype_digit($id)) {
        return null;
    }
    $r = multiRec(
        "SELECT ID, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, SUPP_CODE, TRAN_TYPE, REF_NO, TO_CHAR(REF_DATE, 'YYYY-MM-DD') AS REF_DATE,
                NVL(AMOUNT, 0) AS AMOUNT, NVL(SERV_AMT, 0) AS SERV_AMT, NVL(TAX_AMT, 0) AS TAX_AMT, NVL(NET_AMT, 0) AS NET_AMT,
                NVL(RND_AMT, 0) AS RND_AMT, ACCT_CODE_RND, REMARKS, STATUS, PERS_BOOK, VOUCHER_NO, DEBIT_NOTE,
                TO_CHAR(CHG_ON, 'DD-Mon-YYYY') AS CHG_ON, CHG_BY,
                (SELECT COUNT(*) FROM BCS_TRVL_BILLS_DET D WHERE D.BILL_ID = B.ID) AS LINES
           FROM BCS_TRVL_BILLS B WHERE ID = :p_id AND SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $site]
    );
    return $r ? array_map('eppTktStr', $r[0]) : null;
}

/** Tickets offered for a bill, with the bill's line for each (old ticket_voucher.php). */
function eppTkvTickets(array $bill, string $site): array
{
    $binds = [':p_supp' => $bill['SUPP_CODE'], ':p_pers' => $bill['PERS_BOOK'], ':p_site' => $site, ':p_bill' => $bill['ID']];
    $mine = "SELECT TICKET_ID FROM BCS_TRVL_BILLS_DET WHERE BILL_ID = :p_bill AND TICKET_ID IS NOT NULL";
    if ($bill['TRAN_TYPE'] === 'C') {
        $where = "T.TRVL_CANCEL = 'Y'
                  AND (T.ID NOT IN (SELECT D.TICKET_ID FROM BCS_TRVL_BILLS_DET D JOIN BCS_TRVL_BILLS B ON B.ID = D.BILL_ID
                                     WHERE B.DEBIT_NOTE IS NOT NULL AND B.SUPP_CODE = :p_supp AND D.TICKET_ID IS NOT NULL)
                       OR T.ID IN ({$mine}))";
    } else {
        $where = "(T.ID NOT IN (SELECT D.TICKET_ID FROM BCS_TRVL_BILLS_DET D JOIN BCS_TRVL_BILLS B ON B.ID = D.BILL_ID
                                 WHERE B.TRAN_TYPE = 'I' AND D.TICKET_ID IS NOT NULL)
                   OR T.ID IN ({$mine}))";
    }
    if ($bill['STATUS'] === 'C') {
        $where = "T.ID IN ({$mine})"; // posted: only its own lines
    }
    return multiRec(
        "SELECT T.ID, T.EMP_CODE, T.PERSON_NAME, T.TRVL_LOC_FROM, T.TRVL_LOC, T.TRVL_TFNO, T.TRVL_PNR,
                TO_CHAR(T.TRVL_DPAR, 'DD-Mon-YYYY HH24:MI') AS TRVL_DT,
                D.ID AS DET_ID, D.ACCT_CODE, D.CCTR_CODE, D.ANAL_CODE, D.HSN_NO, D.ACCT_CODE_SERV, D.CCTR_CODE_SERV,
                D.ANAL_CODE_SERV, D.TAX_ENV_SERV, NVL(D.AMOUNT, 0) AS AMOUNT, NVL(D.SERV_AMT, 0) AS SERV_AMT,
                NVL(D.TAX_AMT, 0) AS TAX_AMT
           FROM BCS_TRVL_TICKET T
           LEFT JOIN BCS_TRVL_BILLS_DET D ON D.BILL_ID = :p_bill AND D.TICKET_ID = T.ID
          WHERE T.STATUS = 'A' AND T.SUPP_CODE = :p_supp AND NVL(T.PERS_BOOK, 'EPP') = NVL(:p_pers, 'EPP')
            AND T.SITE_CODE = :p_site AND {$where}
          ORDER BY T.BOOK_DATE, T.ID",
        $binds
    ) ?: [];
}

/** The bill for the page: header, totals, lines and the lists the lines need. */
function eppTkvRecord(array $bill, array $ctx): array
{
    $accounts = eppTkvAccounts($ctx['fin']);
    $defAcct = $accounts[0]['value'] ?? '';
    $taxEnvs = eppTkvTaxEnvs($bill['SUPP_CODE'], $ctx['site']);
    $defEnv = $taxEnvs[0]['value'] ?? ''; // the old list had no empty choice: the first one showed
    $lines = [];
    $tickets = array_map(fn($t) => array_map('eppTktStr', $t), eppTkvTickets($bill, $ctx['site']));
    // Documents and the employees' analysis codes, in one query each.
    $docs = [];
    $ids = array_column($tickets, 'ID');
    foreach (array_chunk($ids, 900) as $chunk) {
        $binds = [];
        foreach ($chunk as $i => $tid) {
            $binds[":p_t{$i}"] = $tid;
        }
        foreach (multiRec(
            "SELECT ID, TICKET_ID, NVL(DOC_NAME, DOC_PATH) AS NM, BILL_ID FROM BCS_TRVL_BILLS_DOC
              WHERE DOC_PATH IS NOT NULL AND TICKET_ID IN (" . implode(', ', array_keys($binds)) . ") ORDER BY ID",
            $binds
        ) ?: [] as $d) {
            $docs[eppTktStr($d['TICKET_ID'])][] = [
                'id' => eppTktStr($d['ID']),
                'name' => basename(str_replace('\\', '/', eppTktStr($d['NM']))) ?: 'Document',
                'billId' => eppTktStr($d['BILL_ID']),
            ];
        }
    }
    $anals = [];
    foreach (multiRec(
        "SELECT AN.ACCT_CODE, EN.EMP_CODE, MIN(AN.ANAL_CODE) AS A
           FROM BCS_ACCT_ANALYSIS AN JOIN BCS_EMP_ANALYSIS EN ON EN.ANAL_CODE = AN.ANAL_CODE
          WHERE EN.EMP_CODE IN (SELECT T.EMP_CODE FROM BCS_TRVL_TICKET T WHERE T.SUPP_CODE = :p_supp AND T.SITE_CODE = :p_site)
          GROUP BY AN.ACCT_CODE, EN.EMP_CODE",
        [':p_supp' => $bill['SUPP_CODE'], ':p_site' => $ctx['site']]
    ) ?: [] as $a) {
        $anals[eppTktStr($a['ACCT_CODE']) . '|' . eppTktStr($a['EMP_CODE'])] = eppTktStr($a['A']);
    }
    foreach ($tickets as $t) {
        $acct = $t['ACCT_CODE'] ?: $defAcct;
        $acctServ = $t['ACCT_CODE_SERV'] ?: $defAcct;
        $anal = $t['EMP_CODE'] !== '' ? ($anals[$acct . '|' . $t['EMP_CODE']] ?? '') : '';
        $lines[] = [
            'ticketId'   => $t['ID'],
            'on'         => $t['DET_ID'] !== '',
            'person'     => trim(($t['EMP_CODE'] !== '' ? $t['EMP_CODE'] . ' - ' : '') . $t['PERSON_NAME']),
            'place'      => "{$t['TRVL_LOC_FROM']} - {$t['TRVL_LOC']} - {$t['TRVL_TFNO']}",
            'travelDate' => $t['TRVL_DT'],
            'pnr'        => $t['TRVL_PNR'],
            'docs'       => $docs[$t['ID']] ?? [],
            'values'     => [
                'AMOUNT' => number_format((float)$t['AMOUNT'], 2, '.', ''), 'ACCT_CODE' => $acct,
                'CCTR_CODE' => $t['CCTR_CODE'], 'ANAL_CODE' => $t['ANAL_CODE'] ?: $anal, 'HSN_NO' => $t['HSN_NO'],
                'SERV_AMT' => number_format((float)$t['SERV_AMT'], 2, '.', ''), 'ACCT_CODE_SERV' => $acctServ,
                'CCTR_CODE_SERV' => $t['CCTR_CODE_SERV'], 'ANAL_CODE_SERV' => $t['ANAL_CODE_SERV'] ?: $anal,
                'TAX_ENV_SERV' => $t['TAX_ENV_SERV'] ?: ($t['DET_ID'] === '' ? $defEnv : ''), 'TAX_AMT' => number_format((float)$t['TAX_AMT'], 2, '.', ''),
            ],
        ];
    }
    $posted = $bill['TRAN_TYPE'] === 'C' ? $bill['DEBIT_NOTE'] : $bill['VOUCHER_NO'];
    return [
        'code'      => $bill['ID'],
        'status'    => $bill['STATUS'],
        'locked'    => $bill['STATUS'] === 'C',
        'persBook'  => $bill['PERS_BOOK'] === 'Y',
        'posted'    => $posted,
        'postedLabel' => $posted !== '' ? ($bill['TRAN_TYPE'] === 'C' ? 'Credit Note' : 'Voucher No') : '',
        'changedOn' => $bill['CHG_ON'],
        'changedBy' => $bill['CHG_BY'],
        'lineCount' => (int)$bill['LINES'],
        'values'    => [
            'TRAN_DATE' => $bill['TRAN_DATE'], 'SUPP_CODE' => $bill['SUPP_CODE'], 'REF_NO' => $bill['REF_NO'],
            'REF_DATE' => $bill['REF_DATE'], 'TRAN_TYPE' => $bill['TRAN_TYPE'], 'REMARKS' => $bill['REMARKS'],
            'PERS_BOOK' => $bill['PERS_BOOK'] === 'Y' ? 'Y' : 'N',
        ],
        'totals'    => [
            'AMOUNT' => $bill['AMOUNT'], 'SERV_AMT' => $bill['SERV_AMT'], 'TAX_AMT' => $bill['TAX_AMT'],
            'NET_AMT' => $bill['NET_AMT'], 'RND_AMT' => $bill['RND_AMT'],
        ],
        'rndAcct'   => $bill['ACCT_CODE_RND'] ?: eppTkvRoundingAcct(),
        'lines'     => $lines,
        'options'   => [
            'accounts' => $accounts,
            'acctLists' => eppTkvAcctLists($accounts),
            'taxEnvs'  => $taxEnvs,
            'defaultTaxEnv' => $taxEnvs[0]['value'] ?? '',
        ],
    ];
}

/** The rounding account (BCS_SYS_PARAMS acct_rnd). */
function eppTkvRoundingAcct(): string
{
    return eppTktStr(multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'acct_rnd' AND STATUS = 'A'")[0]['VALUE'] ?? '');
}

/** Rounding accounts (active, sundry type O): [{value, label}]. */
function eppTkvRoundingAccounts(): array
{
    return eppTktOpts(multiRec("SELECT ACCT_CODE AS V, DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' AND SUNDRY_TYPE = 'O' ORDER BY 1") ?: []);
}

/** Runs a PL/SQL block in the open transaction; returns the binds (out ones filled). */
function eppTkvPlsql(string $sql, array $binds, array $out = []): array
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

/**
 * UTILITY_PROC.GET_TAX for service charges ('M-VOUC'): [tax, gross amount].
 * $tranId is also the item code (as the old page); $taxOn the voucher line (or null).
 */
function eppTkvGetTax(string $tranId, string $tranDate, string $env, string $amount, string $empCode, ?string $taxOn): array
{
    $r = eppTkvPlsql(
        "DECLARE vtax NUMBER; vamt NUMBER; vedit VARCHAR2(10); vret NUMBER;
         BEGIN
           utility_proc.get_tax(:p_tran, TO_DATE(:p_date, 'YYYY-MM-DD'), :p_tran, 'M-VOUC', NULL, NULL, :p_env,
                                TO_NUMBER(:p_amt, '999999999999999D99', 'NLS_NUMERIC_CHARACTERS=''.,'''), 1, NULL, :p_user, :p_on,
                                vtax, vamt, vedit, vret);
           :o_ret := TO_CHAR(vret);
           :o_tax := TO_CHAR(NVL(vtax, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
           :o_amt := TO_CHAR(NVL(vamt, 0), 'TM9', 'NLS_NUMERIC_CHARACTERS=''.,''');
         END;",
        [':p_tran' => $tranId, ':p_date' => $tranDate, ':p_env' => $env, ':p_amt' => $amount,
         ':p_user' => mb_substr(mb_strtoupper($empCode), 0, 10), ':p_on' => $taxOn],
        [':o_ret', ':o_tax', ':o_amt']
    );
    if ((string)$r[':o_ret'] === '-1') {
        throw new RuntimeException("get_tax failed for {$tranId} / {$env}");
    }
    return [(float)$r[':o_tax'], (float)$r[':o_amt']];
}

/** Bill totals from its lines (old updateAmt): NET_AMT = lines + rounding. */
function eppTkvUpdateTotals(string $id): void
{
    $b = [':p_id' => $id];
    eppItemExec(
        "UPDATE BCS_TRVL_BILLS B SET
            (AMOUNT, SERV_AMT, TAX_AMT, NET_AMT) = (
              SELECT SUM(D.AMOUNT), SUM(D.SERV_AMT), SUM(D.TAX_AMT), NVL(SUM(D.NET_AMT), 0) + NVL(B.RND_AMT, 0)
                FROM BCS_TRVL_BILLS_DET D WHERE D.BILL_ID = B.ID)
          WHERE B.ID = :p_id",
        $b
    );
}

/** Locks the bill row for this transaction. */
function eppTkvLock(string $id): void
{
    $b = [':p_id' => $id];
    eppItemExec("UPDATE BCS_TRVL_BILLS SET ID = ID WHERE ID = :p_id", $b);
}

/**
 * The service charges' tax worked out without keeping anything (GET_TAX writes BCS_TAX_TRAN):
 * [tax, gross]. Uses a savepoint, so it can run inside a save.
 */
function eppTkvPreviewTax(string $billId, string $tranDate, string $env, float $amount, string $empCode): array
{
    if ($amount <= 0) {
        return [0.0, 0.0];
    }
    if ($env === '') {
        return [0.0, $amount];
    }
    $none = [];
    eppItemExec("SAVEPOINT EPP_TKV_TAX", $none);
    try {
        $r = eppTkvGetTax($billId, $tranDate, $env, number_format($amount, 2, '.', ''), $empCode, null);
    } finally {
        eppItemExec("ROLLBACK TO SAVEPOINT EPP_TKV_TAX", $none);
    }
    return $r;
}
