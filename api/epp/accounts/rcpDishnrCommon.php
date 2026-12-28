<?php
/*
 * EPP > Accounts > Receipt > Receipt Dishonour (old receipt_dishnr.php / receipt_dishnr_sv.php): a bounced receipt
 * (BCS_RECEIPT_DISHNR) and the bills it reverses (BCS_RECEIPT_DISHNR_DET, copied from the receipt).
 *
 * As the old page:
 *   Receipt No      an authorized receipt of the site: a customer receipt (BCS_RECEIPT, CONFIRMED Y, STATUS C) or a
 *                   misc / other receipt (BCS_MISC_RECEIPT RCP / ORC, CONFIRMED Y), not on another dishonour.
 *   Save            TRAN_ID utility_proc.get_tranId(site, year, 'RD'); the receipt's party, bank, cheque (REF_NO /
 *                   REF_DATE), amount, mode, currency and rate are copied; TRAN_TYPE 'C', TRAN_SER = the receipt's
 *                   TRAN_TYPE (RCP for customer and misc receipts, ORC; NOT NULL), CONFIRMED 'N'. The details are the receipt's
 *                   bills (BCS_RECEIPT_DETAILS), its lines (BCS_MISC_RCPDET, REF_SER 'RCP') or the other receipt
 *                   itself (REF_SER 'ORC'); recopied only when the receipt changes.
 *   Details         the receipt's bills, Dr / Cr totals and the advance left (customer receipts).
 *   Send            CONFIRMED 'T' and the "recp_dishnr" task ("receipt - party").
 *   Authorize       in the old EPP (chosen with the user, 2026-12-25, as the receipts): it reverses the receipt (GL,
 *                   bank log, receivables / misc payables / advances, rounding, debit notes for cash discount credit
 *                   notes, IBCA). decideEppTask.php refuses the task here. The old page has no print.
 * Not carried over: a misc receipt's (RCP) lines were overwritten by the customer-receipt copy (so the dishonour got no
 * details); they are copied now, as the old authorization expects. SUNDRY_TYPE was always 'C' (now the misc receipt's
 * own type, which the old authorization's bank log uses). The Receipt Mode / Bank boxes could be changed but were
 * never saved (the receipt's were): they are shown read-only. The date can't be before the receipt's date.
 */

require_once __DIR__ . "/receiptCommon.php";     // eppRcp* helpers, eppVchContext, eppTs*, eppItem*

const EPP_RDH_PROC = 'receipt_dishnr.php';
const EPP_RDH_SCREEN = 'Receipt Dishonour';
const EPP_RDH_TASK = 'recp_dishnr';
const EPP_RDH_REF = 'RD';
const EPP_RDH_STATUS = ['N' => 'New', 'T' => 'Sent for authorization', 'Y' => 'Authorized'];
const EPP_RDH_MODES = ['C' => 'CASH', 'Q' => 'CHEQUE', 'D' => 'DEMAND DRAFT', 'E' => 'ELECTRONIC TRANSFER', 'Y' => 'PAY ORDER', 'T' => 'TRANSFER'];

function eppRdhStatus($confirmed): string
{
    $c = eppRcpT($confirmed);
    return isset(EPP_RDH_STATUS[$c]) ? $c : 'N';
}

/** {remarks}: size of the text input. */
function eppRdhSizes(): array
{
    $s = eppAcSizes(['BCS_RECEIPT_DISHNR'])['BCS_RECEIPT_DISHNR'] ?? [];
    return ['remarks' => is_int($s['REMARKS'] ?? null) && $s['REMARKS'] > 0 ? $s['REMARKS'] : 60];
}

/** The site's dishonours of the EPP year (picker, table view), latest first. */
function eppRdhList(array $ctx): array
{
    $n = EPP_RCP_NUM;
    return array_map(function ($r) {
        $status = eppRdhStatus($r['CONFIRMED']);
        return [
            'id' => eppRcpT($r['TRAN_ID']), 'receiptNo' => eppRcpT($r['RECEIPT_NO']), 'party' => eppRcpT($r['PARTY']) ?: 'OTHER',
            'date' => eppRcpT($r['DT']), 'amount' => eppRcpT($r['AMT']), 'status' => $status, 'statusText' => EPP_RDH_STATUS[$status],
            'changedOn' => eppRcpT($r['CHG_TXT']), 'changedBy' => eppRcpT($r['BY_NAME']), 'changedKey' => eppRcpT($r['CHG_KEY']),
        ];
    }, multiRec(
        "SELECT A.TRAN_ID, A.RECEIPT_NO, " . eppVchPartySql('A') . " AS PARTY, TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT,
                TO_CHAR(A.NET_AMT, {$n}) AS AMT, TRIM(A.CONFIRMED) AS CONFIRMED,
                TO_CHAR(A.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(A.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME
           FROM BCS_RECEIPT_DISHNR A
           " . eppVchPartyJoins('A') . "
          WHERE A.SITE_CODE = :p_site
            AND A.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY A.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_fr' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** One dishonour of the site, as the form shows it, or null. */
function eppRdhRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    $n = EPP_RCP_NUM;
    $r = multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(A.RECEIPT_NO) AS RECEIPT_NO, TRIM(A.RCP_MODE) AS RCP_MODE,
                TO_CHAR(A.NET_AMT, {$n}) AS NET_AMT, TRIM(A.BANK_CODE) AS BANK_CODE, B.BANK_NAME, A.REMARKS, TRIM(A.CONFIRMED) AS CONFIRMED,
                TRIM(A.TRAN_SER) AS TRAN_SER, (SELECT COUNT(*) FROM BCS_RECEIPT R WHERE R.TRAN_ID = A.RECEIPT_NO) AS IS_CUST,
                " . eppVchPartySql('A') . " AS PARTY, TRIM(A.SITE_CODE) AS SITE_CODE
           FROM BCS_RECEIPT_DISHNR A
           LEFT JOIN BCS_BANK B ON TRIM(B.BANK_CODE) = TRIM(A.BANK_CODE)
           " . eppVchPartyJoins('A') . "
          WHERE A.TRAN_ID = :p_id AND A.SITE_CODE = :p_site",
        [':p_id' => $tranId, ':p_site' => $site]
    );
    if (empty($r)) {
        return null;
    }
    $t = fn($c) => eppRcpT($r[0][$c] ?? '');
    $status = eppRdhStatus($t('CONFIRMED'));
    return [
        'id' => $t('TRAN_ID'), 'date' => $t('TRAN_DATE'), 'receiptNo' => $t('RECEIPT_NO'), 'mode' => $t('RCP_MODE'),
        'modeText' => EPP_RDH_MODES[$t('RCP_MODE')] ?? $t('RCP_MODE'), 'amount' => $t('NET_AMT'), 'bank' => $t('BANK_CODE'),
        'bankText' => $t('BANK_CODE') . ($t('BANK_NAME') !== '' ? ' - ' . $t('BANK_NAME') : ''), 'remarks' => $t('REMARKS'),
        'series' => $t('TRAN_SER'), 'kind' => (int)$t('IS_CUST') > 0 ? 'R' : 'M', 'party' => $t('PARTY') ?: 'OTHER', 'site' => $t('SITE_CODE'),
        'status' => $status, 'statusText' => EPP_RDH_STATUS[$status],
    ];
}

/**
 * The authorized receipts of the site a dishonour can be for (not on another dishonour than $ownId), latest first:
 * [{value, label, mode, modeText, amount, bank, bankText, date}].
 */
function eppRdhReceipts(string $site, string $ownId = ''): array
{
    $n = EPP_RCP_NUM;
    $rows = multiRec(
        "SELECT R.*, B.BANK_NAME FROM (
            SELECT A.TRAN_ID, TRIM(A.TRAN_ID) || ' - ' || C.CUST_NAME AS D, TRIM(A.RCP_MODE) AS RCP_MODE, TO_CHAR(A.NET_AMT, {$n}) AS AMT,
                   TRIM(A.BANK_CODE) AS BANK_CODE, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT
              FROM BCS_RECEIPT A JOIN BCS_CUSTOMER C ON C.CUST_CODE = A.CUST_CODE
             WHERE A.SITE_CODE = :p_site AND A.CONFIRMED = 'Y' AND A.STATUS = 'C'
            UNION ALL
            SELECT A.TRAN_ID, TRIM(A.TRAN_ID) || ' - ' || NVL(" . eppVchPartySql('A') . ", 'OTHER') AS D, TRIM(A.RCP_MODE) AS RCP_MODE,
                   TO_CHAR(A.NET_AMT, {$n}) AS AMT, TRIM(A.BANK_CODE) AS BANK_CODE, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT
              FROM BCS_MISC_RECEIPT A
              " . eppVchPartyJoins('A') . "
             WHERE A.SITE_CODE = :p_site2 AND A.TRAN_TYPE IN ('RCP', 'ORC') AND A.CONFIRMED = 'Y'
         ) R
         LEFT JOIN BCS_BANK B ON TRIM(B.BANK_CODE) = R.BANK_CODE
         WHERE NOT EXISTS (SELECT 1 FROM BCS_RECEIPT_DISHNR X WHERE X.RECEIPT_NO = R.TRAN_ID AND X.TRAN_ID <> NVL(:p_own, '-'))
         ORDER BY R.TRAN_ID DESC",
        [':p_site' => $site, ':p_site2' => $site, ':p_own' => $ownId === '' ? null : $ownId]
    ) ?: [];
    return array_map(fn($r) => [
        'value' => eppRcpT($r['TRAN_ID']), 'label' => eppRcpT($r['D']), 'mode' => eppRcpT($r['RCP_MODE']),
        'modeText' => EPP_RDH_MODES[eppRcpT($r['RCP_MODE'])] ?? eppRcpT($r['RCP_MODE']), 'amount' => eppRcpT($r['AMT']),
        'bank' => eppRcpT($r['BANK_CODE']),
        'bankText' => eppRcpT($r['BANK_CODE']) . (eppRcpT($r['BANK_NAME'] ?? '') !== '' ? ' - ' . eppRcpT($r['BANK_NAME']) : ''),
        'date' => eppRcpT($r['DT']),
    ], $rows);
}

/**
 * The receipt the dishonour copies, as the old save read it (SELECT *, so a column a table lacks is just null):
 * a customer receipt first, then a misc / other one. Adds KIND (R customer | M misc), SERIES (the TRAN_TYPE: RCP | ORC),
 * PARTY_TYPE, PARTY_CODE.
 */
function eppRdhSource(string $receiptNo): ?array
{
    $r = multiRec("SELECT A.*, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT_ISO, TO_CHAR(A.REF_DATE, 'YYYY-MM-DD') AS REF_ISO FROM BCS_RECEIPT A WHERE A.TRAN_ID = :p_id", [':p_id' => $receiptNo]);
    if (!empty($r)) {
        return $r[0] + ['KIND' => 'R', 'SERIES' => eppRcpT($r[0]['TRAN_TYPE'] ?? '') ?: 'RCP', 'PARTY_TYPE' => 'C', 'PARTY_CODE' => eppRcpT($r[0]['CUST_CODE'] ?? '')];
    }
    $r = multiRec(
        "SELECT A.*, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS DT_ISO, TO_CHAR(A.REF_DATE, 'YYYY-MM-DD') AS REF_ISO FROM BCS_MISC_RECEIPT A WHERE A.TRAN_ID = :p_id AND A.TRAN_TYPE IN ('RCP', 'ORC')",
        [':p_id' => $receiptNo]
    );
    if (empty($r)) {
        return null;
    }
    return $r[0] + [
        'KIND' => 'M', 'SERIES' => eppRcpT($r[0]['TRAN_TYPE'] ?? ''), 'PARTY_TYPE' => eppRcpT($r[0]['SUNDRY_TYPE'] ?? '') ?: 'C',
        'PARTY_CODE' => eppRcpT($r[0]['SUNDRY_CODE'] ?? ''),
    ];
}

/**
 * The dishonour's details table, as the old page: the receipt's bills (customer receipts, with the advance left)
 * or its lines (misc / other receipts): {rows: [{series, refNo, refDate, divsn, billAmt, acct, dr, cr}], dr, cr, advance}.
 */
function eppRdhLines(?array $rdh): array
{
    if (!$rdh) {
        return ['rows' => [], 'dr' => '0.00', 'cr' => '0.00', 'advance' => ''];
    }
    if ($rdh['kind'] === 'R') {
        return eppRcpLines($rdh['receiptNo']);
    }
    $n = EPP_RCP_NUM;
    $dr = 0.0;
    $cr = 0.0;
    $out = [];
    foreach (multiRec(
        "SELECT D.REF_NO, TO_CHAR(D.AMOUNT, {$n}) AS AMT, TRIM(D.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_DESC
           FROM BCS_MISC_RCPDET D LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(D.ACCT_CODE)
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $rdh['receiptNo']]
    ) ?: [] as $r) {
        $amt = (float)$r['AMT'];
        $amt < 0 ? $dr += -$amt : $cr += $amt;
        $out[] = [
            'series' => $rdh['series'], 'refNo' => $rdh['series'] === 'ORC' ? '' : eppRcpT($r['REF_NO']), 'refDate' => '', 'divsn' => '',
            'billAmt' => eppRcpMoney(abs($amt)),
            'acct' => eppRcpT($r['ACCT']) . (eppRcpT($r['ACCT_DESC']) !== '' ? ' - ' . eppRcpT($r['ACCT_DESC']) : ''),
            'dr' => $amt < 0 ? eppRcpMoney(-$amt) : '', 'cr' => $amt < 0 ? '' : eppRcpMoney($amt),
        ];
    }
    return ['rows' => $out, 'dr' => eppRcpMoney($dr), 'cr' => eppRcpMoney($cr), 'advance' => ''];
}

/** The page's data. */
function eppRdhLoad(array $ctx, ?array $rdh, bool $canEdit, bool $withList = true): array
{
    $editable = $canEdit && (!$rdh || $rdh['status'] === 'N');
    return [
        'context'  => eppVchContextOut($ctx),
        'list'     => $withList ? eppRdhList($ctx) : [],
        'dishonour' => $rdh,
        'lines'    => eppRdhLines($rdh),
        'receipts' => $editable ? eppRdhReceipts($ctx['site'], $rdh['id'] ?? '') : [],
        'sizes'    => eppRdhSizes(),
        'canEdit'  => $editable,
        'canAdd'   => $canEdit,
        'canSend'  => $editable && $rdh !== null,
    ];
}

/** A new dishonour number (series RD of the site and year), or stops when the series isn't set up. */
function eppRdhNewId(array $ctx): string
{
    $no = eppRcpT(multiRec(
        "SELECT utility_proc.get_tranId(:p_site, :p_yr, :p_ref) AS T FROM DUAL",
        [':p_site' => $ctx['site'], ':p_yr' => $ctx['year'], ':p_ref' => EPP_RDH_REF]
    )[0]['T'] ?? '');
    if ($no === '') {
        error_log("eppRdhNewId: utility_proc.get_tranId('{$ctx['site']}', '{$ctx['year']}', 'RD') returned no number");
        eppRcpFail("The number series RD isn't set up for {$ctx['site']} in year {$ctx['year']} (BCS_TRAN_SEQ). Please ask IT to add it.", [], 500);
    }
    return $no;
}

/** Stops unless the dishonour can still be changed. */
function eppRdhMustBeNew(?array $rdh): void
{
    if ($rdh && $rdh['status'] !== 'N') {
        eppRcpFail("Dishonour {$rdh['id']} was sent for authorization; it can't be changed now.", [], 409);
    }
}

/** Copies the receipt's details into BCS_RECEIPT_DISHNR_DET (old save, without its RCP overwrite). */
function eppRdhCopyDetails(string $id, string $receiptNo, string $kind, string $series): void
{
    $d = [':p_id' => $id];
    eppTaskExec("DELETE FROM BCS_RECEIPT_DISHNR_DET WHERE TRAN_ID = :p_id", $d);
    $b = [':p_id' => $id, ':p_rcp' => $receiptNo];
    if ($kind === 'R') {
        $sql = "SELECT :p_id, REF_SER, REF_NO, NVL(RCP_AMT, 0), REF_DATE FROM BCS_RECEIPT_DETAILS
                 WHERE TRAN_ID = :p_rcp AND REF_SER IS NOT NULL AND REF_NO IS NOT NULL";
    } elseif ($series === 'RCP') {
        $sql = "SELECT :p_id, 'RCP', REF_NO, NVL(AMOUNT, 0), NULL FROM BCS_MISC_RCPDET WHERE TRAN_ID = :p_rcp AND REF_NO IS NOT NULL";
    } elseif ($series === 'ORC') {
        $sql = "SELECT :p_id, 'ORC', TRAN_ID, NVL(NET_AMT, 0), NULL FROM BCS_MISC_RECEIPT WHERE TRAN_ID = :p_rcp";
    } else {
        return;
    }
    eppTaskExec("INSERT INTO BCS_RECEIPT_DISHNR_DET (TRAN_ID, REF_SER, REF_NO, RCP_AMT, REF_DATE) {$sql}", $b);
}

/** Saves a new dishonour ($rdh null) or the open New one; returns its TRAN_ID. Field errors: date, receiptNo, remarks. */
function eppRdhSave(?array $rdh, array $in, array $ctx, string $empCode): string
{
    eppRdhMustBeNew($rdh);
    $v = fn($k) => eppRcpT($in[$k] ?? '');
    $errors = [];
    $receiptNo = $v('receiptNo');
    $src = null;
    if ($receiptNo === '') {
        $errors['receiptNo'] = "Please select the receipt.";
    } elseif (!in_array($receiptNo, array_column(eppRdhReceipts($ctx['site'], $rdh['id'] ?? ''), 'value'), true)) {
        $errors['receiptNo'] = "Please select an authorized receipt of your site that isn't on another dishonour.";
    } else {
        $src = eppRdhSource($receiptNo);
        if (!$src) {
            $errors['receiptNo'] = "This receipt wasn't found. Please reload the page.";
        } elseif ($src['PARTY_CODE'] === '') {
            // CUST_CODE is NOT NULL.
            $errors['receiptNo'] = "This receipt has no party code, so it can't be dishonoured here.";
        }
    }
    $date = eppTsDate($v('date'));
    if (!$date) {
        $errors['date'] = $date === false ? "Please enter a valid date." : "Please enter the dishonour date.";
    } elseif ($date < $ctx['yearStart'] || ($ctx['yearEnd'] !== '' && $date > $ctx['yearEnd'])) {
        $errors['date'] = "The date must be within the EPP year {$ctx['year']}.";
    } elseif ($src && eppRcpT($src['DT_ISO'] ?? '') !== '' && $date < $src['DT_ISO']) {
        $errors['date'] = "The date can't be before the receipt's date (" . date('d-M-Y', strtotime($src['DT_ISO'])) . ").";
    }
    $max = eppRdhSizes()['remarks'];
    if ($v('remarks') === '') {
        $errors['remarks'] = "Please enter the remark.";
    } elseif (mb_strlen($v('remarks')) > $max) {
        $errors['remarks'] = "The remark can be at most {$max} characters.";
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }

    $s = fn($c) => ($x = eppRcpT($src[$c] ?? '')) === '' ? null : $x;
    $b = [
        ':p_date' => $date, ':p_rcp' => $receiptNo, ':p_cust' => $src['PARTY_CODE'] ?: null, ':p_bank' => $s('BANK_CODE'),
        ':p_ref' => $s('REF_NO'), ':p_refdt' => $s('REF_ISO'), ':p_amt' => $s('NET_AMT'), ':p_curr' => $ctx['curr'],
        ':p_mode' => $s('RCP_MODE'), ':p_currbc' => $s('CURR_CODE') ?? $ctx['curr'], ':p_rem' => $v('remarks'), ':p_rate' => $s('EXCH_RATE') ?? (string)$ctx['rate'],
        ':p_site' => $ctx['site'], ':p_site2' => $ctx['site'], ':p_ratebc' => $s('EXCH_RATE') ?? (string)$ctx['rate'], ':p_fin' => $ctx['fin'],
        ':p_acf' => $s('ACCT_CODE_CF'), ':p_ccf' => $s('CCTR_CODE_CF'), ':p_diff' => $s('DIFF_AMT_EXCH'), ':p_ser' => $src['SERIES'],
        ':p_stype' => $src['PARTY_TYPE'], ':p_scode' => $src['PARTY_CODE'] ?: null,
        ':p_by' => eppItemBy($empCode, 'BCS_RECEIPT_DISHNR', 'CHG_BY'),
    ];
    $set = [
        'TRAN_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')", 'EFF_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')", 'TRAN_TYPE' => "'C'",
        'RECEIPT_NO' => ':p_rcp', 'CUST_CODE' => ':p_cust', 'BANK_CODE' => ':p_bank', 'REF_NO' => ':p_ref',
        'REF_DATE' => "TO_DATE(:p_refdt, 'YYYY-MM-DD')", 'NET_AMT' => eppRcpN(':p_amt'), 'CURR_CODE' => ':p_curr', 'RCP_MODE' => ':p_mode',
        'CURR_CODE_BC' => ':p_currbc', 'REMARKS' => ':p_rem', 'EXCH_RATE' => eppRcpN(':p_rate'), 'CONFIRMED' => "'N'",
        'CONF_DATE' => 'SYSDATE', 'SITE_CODE' => ':p_site', 'SITE_CODE_FOR' => ':p_site2', 'EXCH_RATE_BC' => eppRcpN(':p_ratebc'),
        'FIN_ENTITY' => ':p_fin', 'ACCT_CODE_CF' => ':p_acf', 'CCTR_CODE_CF' => ':p_ccf', 'DIFF_AMT_EXCH' => eppRcpN(':p_diff'),
        'TRAN_SER' => ':p_ser', 'SUNDRY_TYPE' => ':p_stype', 'SUNDRY_CODE' => ':p_scode', 'CHG_ON' => 'SYSDATE', 'CHG_BY' => ':p_by',
    ];
    if ($rdh) {
        $b[':p_id'] = $rdh['id'];
        $count = eppTaskExec(
            "UPDATE BCS_RECEIPT_DISHNR SET " . implode(', ', array_map(fn($c, $x) => "{$c} = {$x}", array_keys($set), $set)) . "
              WHERE TRAN_ID = :p_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'",
            $b
        );
        if ($count !== 1) {
            eppRcpFail("Dishonour {$rdh['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
        }
        if ($rdh['receiptNo'] !== $receiptNo) {
            eppRdhCopyDetails($rdh['id'], $receiptNo, $src['KIND'], $src['SERIES']);
        }
        return $rdh['id'];
    }
    $id = eppRdhNewId($ctx);
    $b[':p_id'] = $id;
    $set = ['TRAN_ID' => ':p_id'] + $set;
    eppTaskExec("INSERT INTO BCS_RECEIPT_DISHNR (" . implode(', ', array_keys($set)) . ") VALUES (" . implode(', ', $set) . ")", $b);
    eppRdhCopyDetails($id, $receiptNo, $src['KIND'], $src['SERIES']);
    return $id;
}

/** Send For Authorization: CONFIRMED 'T' and the "recp_dishnr" task ("receipt - party"). Doesn't commit. */
function eppRdhSend(array $rdh, string $empCode): void
{
    eppRdhMustBeNew($rdh);
    $b = [':p_id' => $rdh['id']];
    if (eppTaskExec("UPDATE BCS_RECEIPT_DISHNR SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'", $b) !== 1) {
        eppRcpFail("Dishonour {$rdh['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
    }
    $taskId = eppTaskRaise(EPP_RDH_TASK, $rdh['id'], "{$rdh['receiptNo']} - {$rdh['party']}", $empCode, null, $rdh['site']);
    if ($taskId === null) {
        eppRcpFail("The receipt dishonour authorization task isn't set up. Please contact IT.", [], 500);
    }
}
