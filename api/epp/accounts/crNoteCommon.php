<?php
/*
 * EPP > Accounts > Receipt > Misc Credit Note / Misc Debit Note (old misc_cr_customer.php / misc_dr_customer.php,
 * misc_drcr_details.php, misc_drcr_sv.php saveCustCr / saveCustDr, saveDet, saveAdj, delDrCrDet, sendAuth): a
 * customer's credit (kind C: TRAN_SER 'MDRCRC', series MC) or debit note (kind D: 'MDRCRD', series MD) at the site
 * (BCS_MISC_DRCR_RCP, DRCR_FLAG = the kind, SUNDRY_TYPE 'C'), its lines (BCS_MISC_DRCR_RCPDET: an 'O' account, cost
 * centre, analysis, amount) and, for a credit note only, the customer's bills it adjusts (BCS_MISC_DRCR_RCPADJ
 * against BCS_RECEIVABLES). EPP_CRN_KINDS holds what differs.
 *
 * As the old page:
 *   Save            TRAN_ID utility_proc.get_tranId(site, year, 'MC' / 'MD'), the site's company currency and rate,
 *                   TRAN_TYPE 'M', AMOUNT 0, CONFIRMED 'N'; the customer's AR account / cost centre offered; an
 *                   optional document (BCS_TRAN_DOC, the note's TRAN_SER).
 *   Add Details     a line; the note's AMOUNT = its lines' NET_AMT total (old updateAmount). A line can't be
 *                   deleted while bills are adjusted (as the old page).
 *   Invoice         (credit notes) the customer's (and its report group's) open bills of the site (S-INV, R-IBCA, DRNPAY,
 *                   MDRCRD), not on an unauthorized receipt; the ticked ones and their amounts replace the
 *                   adjustments. Adjusted in all: at most the note's amount.
 *   Send            with lines: CONFIRMED 'T' and the "misc_cr_note_rcp" / "misc_dr_note_rcp" task for the
 *                   first approver of BCS_AUTH_CONTROL (site, TRAN_SER, amount), or his transfer.
 *   Authorize       in the old EPP (as the receipts, 2026-12-25): its approval chain and the posting stay there.
 *                   decideEppTask.php refuses the task here.
 *   Print           an authorized note (old reports/pdfReport/misc_crdr_note.php), printCrNote.php.
 * Not carried over: what other credit notes awaiting authorization adjust is held back too (the old list only left
 * out bills on unauthorized receipts); the customer can't change while bills are adjusted; the old print added the
 * note's amount once per line (a two-line note printed twice its total).
 */

require_once __DIR__ . "/otherReceiptCommon.php";   // eppRcp*, eppOrcLineAccounts, eppVch*, eppOb*, eppTs*
require_once __DIR__ . "/../common/eppUpload.php";  // eppUploadStore, eppUploadSend, eppUploadAvailable

// What differs between the two notes. divsnSdl: the old credit page added SDL to the divisions, the debit page not.
const EPP_CRN_KINDS = [
    'C' => ['flag' => 'C', 'proc' => 'misc_cr_customer.php', 'screen' => 'Misc Credit Note', 'task' => 'misc_cr_note_rcp',
            'ser' => 'MDRCRC', 'ref' => 'MC', 'name' => 'Credit note', 'bills' => true, 'divsnSdl' => true],
    'D' => ['flag' => 'D', 'proc' => 'misc_dr_customer.php', 'screen' => 'Misc Debit Note', 'task' => 'misc_dr_note_rcp',
            'ser' => 'MDRCRD', 'ref' => 'MD', 'name' => 'Debit note', 'bills' => false, 'divsnSdl' => false],
];
const EPP_CRN_BILLS = ['S-INV', 'R-IBCA', 'DRNPAY', 'MDRCRD'];
const EPP_CRN_STATUS = ['N' => 'New', 'T' => 'Sent for authorization', 'C' => 'Authorized'];

/** The note kind ('C' credit, 'D' debit) of a request; stops on anything else. */
function eppCrnKind($kind): array
{
    $k = strtoupper(trim((string)($kind ?? '')));
    $kd = EPP_CRN_KINDS[$k === '' ? 'C' : $k] ?? null;
    if (!$kd) {
        apiResponse(false, "Invalid note kind.", null, 400);
    }
    return $kd;
}

/** {remarks}: sizes of the text inputs. */
function eppCrnSizes(): array
{
    $s = eppAcSizes(['BCS_MISC_DRCR_RCP'])['BCS_MISC_DRCR_RCP'] ?? [];
    return ['remarks' => is_int($s['REMARKS'] ?? null) && $s['REMARKS'] > 0 ? $s['REMARKS'] : 100];
}

/** The dropdowns that don't depend on the customer. */
function eppCrnLists(array $kd): array
{
    return [
        // As the old pages: the customers' item divisions (and SDL on the credit note).
        'divisions' => eppRcpOptions(
            "SELECT V, V AS D FROM (SELECT DISTINCT TRIM(DIVSN) AS V FROM BCS_CUSTOMER_ITEM_DIVSN WHERE DIVSN IS NOT NULL"
            . ($kd['divsnSdl'] ? " UNION SELECT 'SDL' FROM DUAL" : '') . ") ORDER BY 1"
        ),
        'accounts' => eppRcpOptions(
            "SELECT TRIM(ACCT_CODE) AS V, TRIM(ACCT_CODE) || ' - ' || DESCR AS D FROM BCS_ACCOUNTS WHERE STATUS = 'A' ORDER BY 1"
        ),
        'lineAccounts' => eppOrcLineAccounts(),
    ];
}

/** The customer's AR account and cost centre (picking the customer), with the account's cost centres. */
function eppCrnCustomer(string $cust): array
{
    $r = multiRec(
        "SELECT TRIM(ACCT_CODE_AR) AS A, TRIM(CCTR_CODE_AR) AS C FROM BCS_CUSTOMER WHERE CUST_CODE = :p_cust",
        [':p_cust' => $cust]
    )[0] ?? [];
    $acct = eppRcpT($r['A'] ?? '');
    return ['acct' => $acct, 'cctr' => eppRcpT($r['C'] ?? ''), 'cctrs' => eppRcpCctrs($acct)];
}

/** The site's notes of the kind and EPP year (picker, table view), latest first. */
function eppCrnList(array $ctx, array $kd): array
{
    $n = EPP_RCP_NUM;
    return array_map(function ($r) {
        $status = eppMrcStatus($r['CONFIRMED']);
        return [
            'id' => eppRcpT($r['TRAN_ID']), 'cust' => eppRcpT($r['CUST']), 'date' => eppRcpT($r['DT']),
            'amount' => eppRcpT($r['AMT']), 'status' => $status, 'statusText' => EPP_CRN_STATUS[$status],
            'changedOn' => eppRcpT($r['CHG_TXT']), 'changedBy' => eppRcpT($r['BY_NAME']), 'changedKey' => eppRcpT($r['CHG_KEY']),
        ];
    }, multiRec(
        "SELECT A.TRAN_ID, TRIM(A.SUNDRY_CODE) || ' - ' || C.CUST_NAME AS CUST, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT,
                TO_CHAR(NVL(A.AMOUNT, 0), {$n}) AS AMT, TRIM(A.CONFIRMED) AS CONFIRMED,
                TO_CHAR(A.CHG_DATE, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(A.CHG_DATE, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(A.CHG_USER), A.CHG_USER) AS BY_NAME
           FROM BCS_MISC_DRCR_RCP A
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = A.SUNDRY_CODE
          WHERE A.SITE_CODE = :p_site AND A.DRCR_FLAG = :p_flag AND A.TRAN_SER = :p_ser
            AND A.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY A.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_flag' => $kd['flag'], ':p_ser' => $kd['ser'], ':p_fr' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** One note of the kind at the site, as the form shows it (with its kind), or null. */
function eppCrnRow(string $tranId, string $site, array $kd): ?array
{
    if ($tranId === '') {
        return null;
    }
    $n = EPP_RCP_NUM;
    $r = multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(A.SUNDRY_CODE) AS CUST,
                TRIM(A.SUNDRY_CODE) || ' - ' || C.CUST_NAME AS CUST_TEXT, C.CUST_NAME, TRIM(A.DIVSN) AS DIVSN,
                TRIM(A.ACCT_CODE) AS ACCT_CODE, TRIM(A.CCTR_CODE) AS CCTR_CODE, TO_CHAR(NVL(A.AMOUNT, 0), {$n}) AS AMT,
                A.REMARKS, TRIM(A.CONFIRMED) AS CONFIRMED, TRIM(A.SITE_CODE) AS SITE_CODE,
                (SELECT MAX(D.DOC_NAME) FROM BCS_TRAN_DOC D WHERE D.TRAN_ID = A.TRAN_ID AND D.TRAN_SER = :p_ser2) AS DOC_NAME,
                (SELECT MAX(D.DOC_PATH) FROM BCS_TRAN_DOC D WHERE D.TRAN_ID = A.TRAN_ID AND D.TRAN_SER = :p_ser3) AS DOC_PATH
           FROM BCS_MISC_DRCR_RCP A
           LEFT JOIN BCS_CUSTOMER C ON C.CUST_CODE = A.SUNDRY_CODE
          WHERE A.TRAN_ID = :p_id AND A.SITE_CODE = :p_site AND A.DRCR_FLAG = :p_flag AND A.TRAN_SER = :p_ser",
        [':p_id' => $tranId, ':p_site' => $site, ':p_flag' => $kd['flag'], ':p_ser' => $kd['ser'], ':p_ser2' => $kd['ser'], ':p_ser3' => $kd['ser']]
    );
    if (empty($r)) {
        return null;
    }
    $t = fn($c) => eppRcpT($r[0][$c] ?? '');
    $status = eppMrcStatus($t('CONFIRMED'));
    return [
        'kind' => $kd['flag'], 'id' => $t('TRAN_ID'), 'date' => $t('TRAN_DATE'), 'cust' => $t('CUST'), 'custText' => $t('CUST_TEXT'),
        'custName' => $t('CUST_NAME'), 'divsn' => $t('DIVSN'), 'acct' => $t('ACCT_CODE'), 'cctr' => $t('CCTR_CODE'),
        'amount' => $t('AMT'), 'remarks' => $t('REMARKS'), 'site' => $t('SITE_CODE'), 'status' => $status,
        'statusText' => EPP_CRN_STATUS[$status], 'docSaved' => $t('DOC_PATH') !== '',
        'hasDoc' => $t('DOC_PATH') !== '' && eppUploadAvailable($t('DOC_PATH')),
        'docName' => $t('DOC_NAME') !== '' ? basename($t('DOC_NAME')) : '',
    ];
}

/** The note's lines: {rows: [{id, acct, cctr, anal, amount}], total}. */
function eppCrnLines(string $tranId): array
{
    $n = EPP_RCP_NUM;
    $rows = multiRec(
        "SELECT D.ID, TRIM(D.ACCT_CODE) || NVL2(A.DESCR, ' - ' || A.DESCR, '') AS ACCT,
                TRIM(D.CCTR_CODE) || NVL2(C.DESCR, ' - ' || C.DESCR, '') AS CCTR,
                TRIM(D.ANAL_CODE) || NVL2(N.DESCR, ' - ' || N.DESCR, '') AS ANAL, TO_CHAR(NVL(D.NET_AMT, D.AMOUNT), {$n}) AS AMT
           FROM BCS_MISC_DRCR_RCPDET D
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(D.ACCT_CODE)
           LEFT JOIN BCS_COSTCTR C ON TRIM(C.CCTR_CODE) = TRIM(D.CCTR_CODE)
           LEFT JOIN BCS_ANALYSIS N ON TRIM(N.ANAL_CODE) = TRIM(D.ANAL_CODE)
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $tranId]
    ) ?: [];
    $total = 0.0;
    $out = [];
    foreach ($rows as $r) {
        $total += (float)$r['AMT'];
        $out[] = ['id' => eppRcpT($r['ID']), 'acct' => eppRcpT($r['ACCT']), 'cctr' => eppRcpT($r['CCTR']), 'anal' => eppRcpT($r['ANAL']), 'amount' => eppRcpT($r['AMT'])];
    }
    return ['rows' => $out, 'total' => eppRcpMoney($total)];
}

/**
 * The customer's bills the note can adjust (or, once sent, those it adjusts):
 * [{key, series, seriesText, divsn, refNo, refDate, total, adjusted (incl. other notes awaiting authorization), max,
 *   amount, ticked}].
 */
function eppCrnBills(array $crn, array $ctx, bool $editable): array
{
    $n = EPP_RCP_NUM;
    $ser = [];
    foreach (EPP_CRN_BILLS as $i => $s) {
        $ser[":p_s{$i}"] = $s;
    }
    $rows = multiRec(
        "SELECT R.TRAN_ID, TRIM(R.REF_SER_ORG) AS SER, R.REF_NO, TO_CHAR(R.REF_DATE, 'DD-Mon-YYYY') AS DT, TRIM(R.DIVSN) AS DIVSN,
                TO_CHAR(R.TOT_AMT, {$n}) AS TOT,
                TO_CHAR(NVL(R.ADJ_AMT, 0) + NVL((SELECT SUM(J.ADJ_AMT) FROM BCS_MISC_DRCR_RCPADJ J JOIN BCS_MISC_DRCR_RCP V ON V.TRAN_ID = J.TRAN_ID
                                                WHERE J.REF_NO = R.TRAN_ID AND J.TRAN_ID <> :p_id
                                                  AND NVL(TRIM(V.CONFIRMED), 'N') IN ('N', 'T')), 0), {$n}) AS ADJ,
                TO_CHAR((SELECT SUM(J.ADJ_AMT) FROM BCS_MISC_DRCR_RCPADJ J WHERE J.TRAN_ID = :p_id2 AND J.REF_NO = R.TRAN_ID), {$n}) AS MINE,
                (SELECT UPPER(T.DESCR) FROM BCS_TRAN_REF T WHERE TRIM(T.TRAN_REF) = TRIM(R.REF_SER_ORG) AND ROWNUM = 1) AS SER_TXT
           FROM BCS_RECEIVABLES R
          WHERE R.SITE_CODE = :p_site AND R.REF_SER_ORG IN (" . implode(', ', array_keys($ser)) . ")
            AND R.CUST_CODE IN (SELECT CUST_CODE FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_cust
                                UNION
                                SELECT CUST_CODE FROM BCS_SITE_CUSTOMER
                                 WHERE REPT_GRP IN (SELECT REPT_GRP FROM BCS_SITE_CUSTOMER WHERE CUST_CODE = :p_cust2)
                                   AND SITE_CODE = :p_site2)
            AND ((" . ($editable ? "ROUND(R.TOT_AMT, 2) - NVL(ROUND(R.ADJ_AMT, 2), 0) > 0
                  AND NOT EXISTS (SELECT 1 FROM BCS_RECEIPT X JOIN BCS_RECEIPT_DETAILS Y ON Y.TRAN_ID = X.TRAN_ID
                                   WHERE Y.REF_NO = R.TRAN_ID AND NVL(X.CONFIRMED, 'N') <> 'Y')" : "1 = 0") . ")
                 OR EXISTS (SELECT 1 FROM BCS_MISC_DRCR_RCPADJ J WHERE J.TRAN_ID = :p_id3 AND J.REF_NO = R.TRAN_ID))
          ORDER BY R.REF_SER_ORG, R.DIVSN, R.TRAN_ID",
        $ser + [
            ':p_id' => $crn['id'], ':p_id2' => $crn['id'], ':p_id3' => $crn['id'], ':p_site' => $ctx['site'],
            ':p_site2' => $ctx['site'], ':p_cust' => $crn['cust'], ':p_cust2' => $crn['cust'],
        ]
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $mine = eppRcpT($r['MINE']);
        $max = max(0.0, round((float)$r['TOT'] - (float)$r['ADJ'], 2));
        if ($mine === '' && $max <= 0) {
            continue; // all of it is on other notes awaiting authorization
        }
        $out[] = [
            'key' => eppRcpT($r['TRAN_ID']), 'series' => eppRcpT($r['SER']), 'seriesText' => eppRcpT($r['SER_TXT']) ?: eppRcpT($r['SER']),
            'divsn' => eppRcpT($r['DIVSN']), 'refNo' => eppRcpT($r['REF_NO']), 'refDate' => eppRcpT($r['DT']),
            'total' => eppRcpT($r['TOT']), 'adjusted' => eppRcpT($r['ADJ']), 'max' => eppRcpMoney($max),
            'amount' => $mine, 'ticked' => $mine !== '',
        ];
    }
    return $out;
}

/** What the note adjusts in all. */
function eppCrnAdjusted(string $tranId): float
{
    return (float)(multiRec("SELECT NVL(SUM(ADJ_AMT), 0) AS T FROM BCS_MISC_DRCR_RCPADJ WHERE TRAN_ID = :p_id", [':p_id' => $tranId])[0]['T'] ?? 0);
}

/** The page's data. */
function eppCrnLoad(array $ctx, array $kd, ?array $crn, bool $canEdit, bool $withList = true): array
{
    $editable = $canEdit && (!$crn || $crn['status'] === 'N');
    $lines = $crn ? eppCrnLines($crn['id']) : ['rows' => [], 'total' => '0.00'];
    $adjusted = $crn ? eppCrnAdjusted($crn['id']) : 0.0;
    return [
        'context'  => eppVchContextOut($ctx),
        'kind'     => $kd['flag'],
        'list'     => $withList ? eppCrnList($ctx, $kd) : [],
        'note'     => $crn,
        'lines'    => $lines,
        'bills'    => $crn && $kd['bills'] ? eppCrnBills($crn, $ctx, $editable) : [],
        'adjusted' => eppRcpMoney($adjusted),
        'cctrs'    => $crn ? eppRcpCctrs($crn['acct']) : [],
        'sizes'    => eppCrnSizes(),
        'canEdit'  => $editable,
        'canAdd'   => $canEdit,
        'canSend'  => $editable && $crn !== null && $lines['rows'] && (float)$lines['total'] > 0,
        'canPrint' => $crn !== null && $crn['status'] === 'C',
    ] + eppCrnLists($kd);
}

function eppCrnMustBeNew(?array $crn): void
{
    if ($crn && $crn['status'] !== 'N') {
        eppRcpFail(EPP_CRN_KINDS[$crn['kind']]['name'] . " {$crn['id']} was sent for authorization; it can't be changed now.", [], 409);
    }
}

/** A new note number (series MC / MD of the site and year), or stops when the series isn't set up. */
function eppCrnNewId(array $ctx, array $kd): string
{
    $no = eppRcpT(multiRec(
        "SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ref) AS T FROM DUAL",
        [':p_site' => $ctx['site'], ':p_yr' => $ctx['year'], ':p_ref' => $kd['ref']]
    )[0]['T'] ?? '');
    if ($no === '') {
        error_log("eppCrnNewId: utility_proc.get_tranId('{$ctx['site']}', '{$ctx['year']}', '{$kd['ref']}') returned no number");
        eppRcpFail("The number series {$kd['ref']} isn't set up for {$ctx['site']} in year {$ctx['year']} (BCS_TRAN_SEQ). Please ask IT to add it.", [], 500);
    }
    return $no;
}

/**
 * Saves a new note of the kind ($crn null) or the open New one; returns its TRAN_ID. Doesn't commit (nor store the document).
 * Field errors: date, cust, divsn, acct, cctr, remarks.
 */
function eppCrnSave(array $kd, ?array $crn, array $in, array $ctx, string $empCode): string
{
    eppCrnMustBeNew($crn);
    $v = fn($k) => eppRcpT($in[$k] ?? '');
    $lists = eppCrnLists($kd);
    $in_ = fn($val, $list) => in_array($val, array_column($list, 'value'), true);
    $errors = [];

    $date = eppTsDate($v('date'));
    if (!$date) {
        $errors['date'] = $date === false ? "Please enter a valid date." : "Please enter the date.";
    } elseif ($date < $ctx['yearStart'] || ($ctx['yearEnd'] !== '' && $date > $ctx['yearEnd'])) {
        $errors['date'] = "The date must be within the EPP year {$ctx['year']}.";
    }
    $cust = $v('cust');
    if ($cust === '') {
        $errors['cust'] = "Please select the customer.";
    } elseif (!($crn && $cust === $crn['cust']) && !multiRec(
        "SELECT 1 AS OK FROM BCS_CUSTOMER A JOIN BCS_SITE_CUSTOMER B ON B.CUST_CODE = A.CUST_CODE AND B.SITE_CODE = :p_site
          WHERE A.CUST_CODE = :p_cust AND A.STATUS = 'A'",
        [':p_site' => $ctx['site'], ':p_cust' => $cust]
    )) {
        $errors['cust'] = "Please select a customer of your site from the list.";
    } elseif ($crn && $cust !== $crn['cust'] && eppCrnAdjusted($crn['id']) > 0) {
        $errors['cust'] = "This note adjusts the customer's bills: untick them under Invoice before changing the customer.";
    }
    if ($v('divsn') !== '' && !$in_($v('divsn'), $lists['divisions']) && $v('divsn') !== ($crn['divsn'] ?? null)) {
        $errors['divsn'] = "Please select the division from the list.";
    }
    if ($v('acct') === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!$in_($v('acct'), $lists['accounts']) && $v('acct') !== ($crn['acct'] ?? null)) {
        $errors['acct'] = "Please select the account from the list.";
    }
    if ($v('cctr') === '') {
        $errors['cctr'] = "Please select the cost center.";
    } elseif ($v('acct') !== '' && !$in_($v('cctr'), eppRcpCctrs($v('acct')))) {
        $errors['cctr'] = "Please select a cost center of the account.";
    }
    $max = eppCrnSizes()['remarks'];
    if (mb_strlen($v('remarks')) > $max) {
        $errors['remarks'] = "The remarks can be at most {$max} characters.";
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }

    $nul = fn($x) => $x === '' ? null : $x;
    $b = [
        ':p_date' => $date, ':p_div' => $nul($v('divsn')), ':p_cust' => $cust, ':p_acct' => $v('acct'), ':p_cctr' => $v('cctr'),
        ':p_rem' => $nul($v('remarks')), ':p_by' => eppItemBy($empCode, 'BCS_MISC_DRCR_RCP', 'CHG_USER'),
    ];
    $set = [
        'TRAN_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')", 'DIVSN' => ':p_div', 'SUNDRY_CODE' => ':p_cust', 'ACCT_CODE' => ':p_acct',
        'CCTR_CODE' => ':p_cctr', 'REMARKS' => ':p_rem', 'CHG_USER' => ':p_by', 'CHG_DATE' => 'SYSDATE',
    ];
    if ($crn) {
        // As the old update: the date, division, customer, account, cost centre and remarks.
        $b[':p_id'] = $crn['id'];
        $count = eppTaskExec(
            "UPDATE BCS_MISC_DRCR_RCP SET " . implode(', ', array_map(fn($c, $x) => "{$c} = {$x}", array_keys($set), $set)) . "
              WHERE TRAN_ID = :p_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'",
            $b
        );
        if ($count !== 1) {
            eppRcpFail("{$kd['name']} {$crn['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
        }
        return $crn['id'];
    }
    $id = eppCrnNewId($ctx, $kd);
    $b += [':p_id' => $id, ':p_ser' => $kd['ser'], ':p_flag' => $kd['flag'], ':p_fin' => $ctx['fin'], ':p_site' => $ctx['site'], ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate']];
    $set = ['TRAN_ID' => ':p_id', 'TRAN_SER' => ':p_ser', 'EFF_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')", 'FIN_ENTITY' => ':p_fin',
            'SITE_CODE' => ':p_site', 'AMOUNT' => '0', 'SUNDRY_TYPE' => "'C'", 'CURR_CODE' => ':p_curr',
            'EXCH_RATE' => eppRcpN(':p_rate'), 'DRCR_FLAG' => ':p_flag', 'CONFIRMED' => "'N'", 'TRAN_TYPE' => "'M'"] + $set;
    eppTaskExec("INSERT INTO BCS_MISC_DRCR_RCP (" . implode(', ', array_keys($set)) . ") VALUES (" . implode(', ', $set) . ")", $b);
    return $id;
}

/** The note's document (old DOC_PATH upload): replaces the saved one. Returns the stored path (to delete on failure) and the old paths. */
function eppCrnStoreDoc(array $kd, string $id, array $doc, string $empCode): array
{
    $old = array_column(multiRec(
        "SELECT DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser",
        [':p_id' => $id, ':p_ser' => $kd['ser']]
    ) ?: [], 'DOC_PATH');
    $stored = eppUploadStore($doc, $kd['flag'] === 'D' ? 'misc_dr_note' : 'misc_cr_note', strtolower($id) . '_');
    $db = [':p_id' => $id, ':p_ser' => $kd['ser']];
    eppTaskExec("DELETE FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser", $db);
    $db += [':p_name' => mb_substr(pathinfo($doc['name'], PATHINFO_FILENAME) ?: $id, 0, 500), ':p_path' => $stored, ':p_by' => eppItemBy($empCode, 'BCS_TRAN_DOC', 'CHG_BY')];
    eppTaskExec(
        "INSERT INTO BCS_TRAN_DOC (TRAN_ID, TRAN_SER, REF_ID, DOC_NAME, DOC_PATH, CHG_BY, CHG_ON)
         VALUES (:p_id, :p_ser, NULL, :p_name, :p_path, :p_by, SYSDATE)",
        $db
    );
    return [$stored, $old];
}

/** The note's AMOUNT: its lines' NET_AMT total (old updateAmount). */
function eppCrnTotal(string $tranId): void
{
    $b = [':p_id' => $tranId, ':p_id2' => $tranId];
    eppTaskExec(
        "UPDATE BCS_MISC_DRCR_RCP SET AMOUNT = (SELECT NVL(SUM(NET_AMT), 0) FROM BCS_MISC_DRCR_RCPDET WHERE TRAN_ID = :p_id2) WHERE TRAN_ID = :p_id",
        $b
    );
}

/** Add Details (old saveDet): a line, then the amount. Field errors: acct, cctr, anal, amount. Doesn't commit. */
function eppCrnAddLine(array $crn, array $in): void
{
    eppCrnMustBeNew($crn);
    $v = fn($k) => eppRcpT($in[$k] ?? '');
    $errors = [];
    if ($v('acct') === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!in_array($v('acct'), array_column(eppOrcLineAccounts(), 'value'), true)) {
        $errors['acct'] = "Please select the account from the list.";
    }
    $opts = $v('acct') !== '' ? eppVchAcctOptions($v('acct')) : ['cctrs' => [], 'analyses' => []];
    if ($v('cctr') === '') {
        $errors['cctr'] = "Please select the cost center.";
    } elseif (!in_array($v('cctr'), array_column($opts['cctrs'], 'value'), true)) {
        $errors['cctr'] = "Please select a cost center of the account.";
    }
    if ($v('anal') !== '' && !in_array($v('anal'), array_column($opts['analyses'], 'value'), true)) {
        $errors['anal'] = "Please select an analysis of the account.";
    }
    if (!preg_match(EPP_RCP_AMOUNT_RE, $v('amount')) || (float)$v('amount') <= 0) {
        $errors['amount'] = "Please enter the amount (more than 0, 2 decimals).";
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }
    $b = [':p_id' => $crn['id'], ':p_acct' => $v('acct'), ':p_cctr' => $v('cctr'), ':p_anal' => $v('anal') === '' ? null : $v('anal'), ':p_amt' => $v('amount')];
    eppTaskExec(
        "INSERT INTO BCS_MISC_DRCR_RCPDET (TRAN_ID, ACCT_CODE, CCTR_CODE, ANAL_CODE, AMOUNT, NET_AMT, LINE_NO)
         VALUES (:p_id, :p_acct, :p_cctr, :p_anal, " . eppRcpN(':p_amt') . ", " . eppRcpN(':p_amt') . ", '1')",
        $b
    );
    eppCrnTotal($crn['id']);
}

/** Deletes a line (old delDrCrDet), not while bills are adjusted; then the amount. Doesn't commit. */
function eppCrnDeleteLine(array $crn, string $lineId): void
{
    eppCrnMustBeNew($crn);
    if (eppCrnAdjusted($crn['id']) > 0) {
        eppRcpFail("This note adjusts the customer's bills: untick them under Invoice before deleting a detail.");
    }
    $b = [':p_line' => $lineId, ':p_id' => $crn['id']];
    if (eppTaskExec("DELETE FROM BCS_MISC_DRCR_RCPDET WHERE ID = " . eppRcpN(':p_line') . " AND TRAN_ID = :p_id", $b) !== 1) {
        eppRcpFail("This detail was already deleted. Please reload the page.", [], 409);
    }
    eppCrnTotal($crn['id']);
}

/** Invoice (old saveAdj): the ticked bills ({key: amount}) replace the adjustments. Field errors: bill.<key>, bills. */
function eppCrnSaveBills(array $crn, array $ticks, array $ctx, string $empCode): void
{
    eppCrnMustBeNew($crn);
    if (!EPP_CRN_KINDS[$crn['kind']]['bills']) {
        eppRcpFail("Only a credit note adjusts invoices.");
    }
    $byKey = array_column(eppCrnBills($crn, $ctx, true), null, 'key');
    $errors = [];
    $total = 0.0;
    $picked = [];
    foreach ($ticks as $key => $amount) {
        $key = eppRcpT($key);
        $amount = eppRcpT($amount);
        $bl = $byKey[$key] ?? null;
        if (!$bl) {
            $errors["bill.{$key}"] = "Bill {$key} can no longer be adjusted here (settled, or on another receipt / note). Please reload.";
            continue;
        }
        if (!preg_match(EPP_RCP_AMOUNT_RE, $amount) || (float)$amount <= 0) {
            $errors["bill.{$key}"] = "Please enter the amount for bill {$bl['refNo']} (more than 0, 2 decimals).";
            continue;
        }
        if ((float)$amount > (float)$bl['max'] + 0.001) {
            $errors["bill.{$key}"] = "Bill {$bl['refNo']}: at most {$bl['max']} can be adjusted.";
            continue;
        }
        $total += (float)$amount;
        $picked[] = [$key, $amount];
    }
    if (!$errors && round($total, 2) > round((float)$crn['amount'], 2)) {
        $errors['bills'] = "The bills ticked (" . eppRcpMoney($total) . ") are more than the note's amount ({$crn['amount']}).";
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }
    $b = [':p_id' => $crn['id']];
    eppTaskExec("DELETE FROM BCS_MISC_DRCR_RCPADJ WHERE TRAN_ID = :p_id", $b);
    $by = eppItemBy($empCode, 'BCS_MISC_DRCR_RCPADJ', 'CHG_BY');
    foreach ($picked as [$key, $amount]) {
        $d = [':p_id' => $crn['id'], ':p_ref' => $key, ':p_amt' => $amount, ':p_by' => $by];
        eppTaskExec(
            "INSERT INTO BCS_MISC_DRCR_RCPADJ (TRAN_ID, REF_SER, REF_NO, TOT_AMT, ADJ_AMT, CHG_BY, CHG_ON)
             SELECT :p_id, R.REF_SER_ORG, R.TRAN_ID, R.TOT_AMT, " . eppRcpN(':p_amt') . ", :p_by, SYSDATE
               FROM BCS_RECEIVABLES R WHERE R.TRAN_ID = :p_ref",
            $d
        );
    }
}

/** The first approver for the note's amount (BCS_AUTH_CONTROL of the site and its TRAN_SER), or his transfer; '' when none. */
function eppCrnApprover(array $crn): string
{
    return eppRcpT(multiRec(
        "SELECT EMPCODE FROM (
            SELECT NVL((SELECT MAX(T.EMP_CODE_TO) FROM BCS_AUTH_EMP_TRANSFER T
                         WHERE T.TRAN_SER = C.TRAN_SER AND T.EMP_CODE_FROM = E.EMP_CODE
                           AND TRUNC(SYSDATE) BETWEEN TRUNC(T.EFFEC_FROM) AND TRUNC(T.EFFEC_TO)), E.EMP_CODE) AS EMPCODE
              FROM BCS_AUTH_CONTROL C JOIN BCS_AUTH_EMP E ON C.ID = E.AUTH_ID
             WHERE " . eppRcpN(':p_amt') . " BETWEEN C.MIN_AMT AND C.MAX_AMT AND C.SITE_CODE = :p_site AND C.TRAN_SER = :p_ser
               AND C.STATUS = 'A' AND E.STATUS = 'A'
             ORDER BY E.AUTH_SEQ)
          WHERE ROWNUM = 1",
        [':p_amt' => $crn['amount'], ':p_site' => $crn['site'], ':p_ser' => EPP_CRN_KINDS[$crn['kind']]['ser']]
    )[0]['EMPCODE'] ?? '');
}

/** Send For Authorization (old sendAuth): with lines, CONFIRMED 'T' and the task for the first approver. Doesn't commit. */
function eppCrnSend(array $crn, string $empCode): void
{
    eppCrnMustBeNew($crn);
    $kd = EPP_CRN_KINDS[$crn['kind']];
    $lines = eppCrnLines($crn['id']);
    if (!$lines['rows'] || (float)$lines['total'] <= 0) {
        eppRcpFail("Please add the details first.");
    }
    $approver = eppCrnApprover(['amount' => $lines['total']] + $crn);
    if ($approver === '') {
        eppRcpFail("No approver is set up for " . strtolower($kd['name']) . "s of " . $lines['total'] . " at {$crn['site']} (Authorization Control, {$kd['ser']}). Please ask IT.", [], 400);
    }
    $b = [':p_id' => $crn['id']];
    if (eppTaskExec("UPDATE BCS_MISC_DRCR_RCP SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'", $b) !== 1) {
        eppRcpFail("{$kd['name']} {$crn['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
    }
    $desc = "{$crn['cust']} - " . ($crn['custName'] !== '' ? $crn['custName'] : $crn['cust']) . " - Rs." . $lines['total'];
    if (eppTaskRaise($kd['task'], $crn['id'], $desc, $empCode, $approver, $crn['site']) === null) {
        eppRcpFail("The " . strtolower($kd['name']) . " authorization task isn't set up. Please contact IT.", [], 500);
    }
}
