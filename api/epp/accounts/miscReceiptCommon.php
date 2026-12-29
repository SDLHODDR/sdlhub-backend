<?php
/*
 * EPP > Accounts > Receipt > Misc Receipt (old misc_receipt.php / misc_receipt_sv.php): a receipt from any party
 * (sundry type + code) at the site (BCS_MISC_RECEIPT, TRAN_TYPE 'RCP'), and the party's advances / debit notes it
 * adjusts (BCS_MISC_RCPDET against BCS_MISC_PAYABLES 'M-ADV' / 'MDRCRD').
 *
 * As the old page:
 *   Save            TRAN_ID utility_proc.get_tranId(site, year, 'RV') (the Receipt's series), the site's company
 *                   currency and rate, the bank's balance account / cost centre, CONFIRMED 'N'.
 *   Adjustments     the ticked advances / debit notes become the detail rows (the payable's account / cost centre,
 *                   the receipt's remarks), with the rounding amount and account. Adjusted in all: at most the
 *                   receipt amount; Unadjusted = Amount - adjusted + Rounding, can't go below 0.
 *   Send            CONFIRMED 'T' and the "misc_receipt" task (the party's name).
 *   Authorize       in the old EPP (chosen with the user, 2026-12-25, as the Receipt): it posts the receipt (GL,
 *                   payable adjustments, employee loan recovery, the unadjusted amount as an R-ADV advance, bank log).
 *                   decideEppTask.php refuses the task here.
 *   Print           an authorized receipt (old reports/pdfReport/misc_receipt.php), printMiscReceipt.php.
 * Not carried over: the party's advances were matched by code only (now its sundry type too, as the Misc Voucher);
 * what other receipts awaiting authorization (not only New ones) adjust is held back; a receipt with adjustments
 * can't change its party, nor its amount below what is adjusted.
 */

require_once __DIR__ . "/receiptCommon.php";                // eppRcp* helpers, eppVchContext, eppTs*, eppOb*
require_once __DIR__ . "/../voucher/miscCommon.php";        // eppMvPartyInfo

const EPP_MRC_PROC = 'misc_receipt.php';
const EPP_MRC_SCREEN = 'Misc Receipt';
const EPP_MRC_TASK = 'misc_receipt';
const EPP_MRC_SERIES = ['M-ADV', 'MDRCRD'];
const EPP_MRC_STATUS = ['N' => 'New', 'T' => 'Sent for authorization', 'C' => 'Authorized'];

/** N new, T sent, C authorized (from CONFIRMED). */
function eppMrcStatus($confirmed): string
{
    $c = eppRcpT($confirmed);
    return $c === 'Y' ? 'C' : ($c === 'T' ? 'T' : 'N');
}

/** {remarks, refNo, partyBank}: sizes of the text inputs. */
function eppMrcSizes(): array
{
    $s = eppAcSizes(['BCS_MISC_RECEIPT'])['BCS_MISC_RECEIPT'] ?? [];
    $len = fn($c, $d) => is_int($s[$c] ?? null) && $s[$c] > 0 ? $s[$c] : $d;
    return ['remarks' => $len('REMARKS', 60), 'refNo' => $len('REF_NO', 20), 'partyBank' => $len('PARTY_BANK_REF', 40)];
}

/** The dropdowns that don't depend on the party, and the default rounding account (sys param acct_rnd). */
function eppMrcLists(string $site): array
{
    return [
        'types' => eppObSundryTypes(),
        'modes' => eppRcpOptions("SELECT TRIM(PAYMOD_CODE) AS V, PAYMOD_DESC AS D FROM BCS_PAYMENT_MODE ORDER BY PAYMOD_CODE"),
        // As the old page: the site's active banks (BCS_BANK_SITES), with their balance account / cost centre.
        'banks' => eppRcpOptions(
            "SELECT DISTINCT TRIM(B.BANK_CODE) AS V, TRIM(B.BANK_CODE) || ' - ' || B.BANK_NAME AS D,
                    TRIM(B.ACCT_CODE_BAL) AS A, TRIM(B.ACCT_CODE_BAL) || NVL2(A.DESCR, ' - ' || A.DESCR, '') AS AT,
                    TRIM(B.CCTR_CODE_BAL) AS C, TRIM(B.CCTR_CODE_BAL) || NVL2(C.DESCR, ' - ' || C.DESCR, '') AS CT
               FROM BCS_BANK B
               JOIN BCS_BANK_SITES S ON TRIM(S.BANK_CODE) = TRIM(B.BANK_CODE)
               LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(B.ACCT_CODE_BAL)
               LEFT JOIN BCS_COSTCTR C ON TRIM(C.CCTR_CODE) = TRIM(B.CCTR_CODE_BAL)
              WHERE B.STATUS = 'A' AND S.SITE_CODE = :p_site
              ORDER BY 1",
            [':p_site' => $site],
            ['acct' => 'A', 'acctText' => 'AT', 'cctr' => 'C', 'cctrText' => 'CT']
        ),
        'analysis' => eppRcpOptions(
            "SELECT TRIM(ANAL_CODE) AS V, TRIM(ANAL_CODE) || ' - ' || DESCR AS D FROM BCS_ANALYSIS WHERE STATUS = 'A' ORDER BY 1"
        ),
        'rndAccounts' => eppRcpOptions(
            "SELECT TRIM(ACCT_CODE) AS V, TRIM(ACCT_CODE) || ' - ' || DESCR AS D FROM BCS_ACCOUNTS
              WHERE STATUS = 'A' AND SUNDRY_TYPE = 'O' ORDER BY 1"
        ),
        'rndAcct' => eppRcpT(multiRec("SELECT VALUE FROM BCS_SYS_PARAMS WHERE KEY = 'acct_rnd' AND STATUS = 'A'")[0]['VALUE'] ?? ''),
    ];
}

/** The sundry type's active accounts (the receipt's A/c), as the old page: [{value, label}]. */
function eppMrcAccounts(string $type): array
{
    if ($type === '') {
        return [];
    }
    return eppRcpOptions(
        "SELECT TRIM(ACCT_CODE) AS V, TRIM(ACCT_CODE) || ' - ' || DESCR AS D FROM BCS_ACCOUNTS
          WHERE STATUS = 'A' AND SUNDRY_TYPE = :p_type ORDER BY 1",
        [':p_type' => $type]
    );
}

/** The type's parties at the site, with $code kept (even when no longer listed). */
function eppMrcParties(string $site, string $type, string $code = '', string $label = ''): array
{
    return $type === '' ? [] : eppMvKeepParty(eppObParties($site, $type), $code, $label);
}

/** The site's misc receipts of the EPP year (picker, table view), latest first. $tranType: RCP | ORC (Other Receipt). */
function eppMrcList(array $ctx, string $tranType = 'RCP'): array
{
    $n = EPP_RCP_NUM;
    return array_map(function ($r) {
        $status = eppMrcStatus($r['CONFIRMED']);
        return [
            'id' => eppRcpT($r['TRAN_ID']), 'party' => eppRcpT($r['PARTY']), 'type' => eppRcpT($r['TYPE_TXT']),
            'date' => eppRcpT($r['DT']), 'amount' => eppRcpT($r['AMT']), 'status' => $status,
            'statusText' => EPP_MRC_STATUS[$status], 'changedOn' => eppRcpT($r['CHG_TXT']),
            'changedBy' => eppRcpT($r['BY_NAME']), 'changedKey' => eppRcpT($r['CHG_KEY']),
        ];
    }, multiRec(
        "SELECT A.TRAN_ID, " . eppVchPartySql('A') . " AS PARTY, NVL(T.DESCR, A.SUNDRY_TYPE) AS TYPE_TXT,
                TO_CHAR(A.TRAN_DATE, 'DD-Mon-YYYY') AS DT, TO_CHAR(A.NET_AMT, {$n}) AS AMT, TRIM(A.CONFIRMED) AS CONFIRMED,
                TO_CHAR(A.CHG_ON, 'DD-Mon-YYYY HH:MI AM') AS CHG_TXT, TO_CHAR(A.CHG_ON, 'YYYYMMDDHH24MISS') AS CHG_KEY,
                NVL(GET_EMP_NAME(A.CHG_BY), A.CHG_BY) AS BY_NAME
           FROM BCS_MISC_RECEIPT A
           LEFT JOIN BCS_SUNDRY_TYPE T ON TRIM(T.SUNDRY_TYPE) = TRIM(A.SUNDRY_TYPE)
           " . eppVchPartyJoins('A') . "
          WHERE A.TRAN_TYPE = :p_tt AND A.SITE_CODE = :p_site
            AND A.TRAN_DATE BETWEEN TO_DATE(:p_fr, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY A.TRAN_ID DESC",
        [':p_tt' => $tranType, ':p_site' => $ctx['site'], ':p_fr' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** One misc receipt of the site, as the form shows it, or null. $tranType: RCP | ORC (Other Receipt). */
function eppMrcRow(string $tranId, string $site, string $tranType = 'RCP'): ?array
{
    if ($tranId === '') {
        return null;
    }
    $n = EPP_RCP_NUM;
    $r = multiRec(
        "SELECT A.TRAN_ID, TO_CHAR(A.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(A.SUNDRY_TYPE) AS SUNDRY_TYPE,
                TRIM(A.SUNDRY_CODE) AS SUNDRY_CODE, " . eppVchPartySql('A') . " AS PARTY, TRIM(A.RCP_MODE) AS RCP_MODE,
                TRIM(A.BANK_CODE) AS BANK_CODE, TRIM(A.ACCT_CODE_BAL) AS ACCT_CODE_BAL, TRIM(A.CCTR_CODE_BAL) AS CCTR_CODE_BAL,
                TRIM(A.ACCT_CODE_AR) AS ACCT_CODE_AR, TRIM(A.CCTR_CODE_AR) AS CCTR_CODE_AR, A.PARTY_BANK_REF, A.REF_NO,
                TRIM(A.ANAL_CODE) AS ANAL_CODE, TO_CHAR(A.NET_AMT, {$n}) AS NET_AMT, A.REMARKS,
                TRIM(A.ACCT_CODE_RND) AS ACCT_CODE_RND, TO_CHAR(NVL(A.RND_AMT, 0), {$n}) AS RND_AMT,
                TRIM(A.CONFIRMED) AS CONFIRMED, TRIM(A.SITE_CODE) AS SITE_CODE, TRIM(A.CURR_CODE) AS CURR_CODE
           FROM BCS_MISC_RECEIPT A
           " . eppVchPartyJoins('A') . "
          WHERE A.TRAN_ID = :p_id AND A.SITE_CODE = :p_site AND A.TRAN_TYPE = :p_tt",
        [':p_id' => $tranId, ':p_site' => $site, ':p_tt' => $tranType]
    );
    if (empty($r)) {
        return null;
    }
    $t = fn($c) => eppRcpT($r[0][$c] ?? '');
    $status = eppMrcStatus($t('CONFIRMED'));
    return [
        'id' => $t('TRAN_ID'), 'date' => $t('TRAN_DATE'), 'type' => $t('SUNDRY_TYPE'), 'code' => $t('SUNDRY_CODE'),
        'party' => $t('PARTY'), 'mode' => $t('RCP_MODE'), 'bank' => $t('BANK_CODE'), 'acctBal' => $t('ACCT_CODE_BAL'),
        'cctrBal' => $t('CCTR_CODE_BAL'), 'acct' => $t('ACCT_CODE_AR'), 'cctr' => $t('CCTR_CODE_AR'),
        'partyBank' => $t('PARTY_BANK_REF'), 'refNo' => $t('REF_NO'), 'anal' => $t('ANAL_CODE'), 'amount' => $t('NET_AMT'),
        'remarks' => $t('REMARKS'), 'curr' => $t('CURR_CODE'), 'rndAcct' => $t('ACCT_CODE_RND'), 'rnd' => $t('RND_AMT'), 'site' => $t('SITE_CODE'),
        'confirmed' => $t('CONFIRMED') ?: 'N', 'status' => $status, 'statusText' => EPP_MRC_STATUS[$status],
    ];
}

/**
 * The party's advances / debit notes the receipt can adjust (or, once sent, those it adjusts):
 * [{key, refNo, date, series, total, adjusted (incl. other receipts awaiting authorization), max, amount, ticked}].
 */
function eppMrcAdvances(array $mrc, array $ctx, bool $editable): array
{
    $n = EPP_RCP_NUM;
    $rows = multiRec(
        "SELECT TRIM(P.TRAN_ID) AS K, P.REF_NO, TO_CHAR(P.TRAN_DATE, 'DD-Mon-YYYY') AS DT, TRIM(P.REF_SER_ORG) AS SER,
                TO_CHAR(NVL(P.TOT_AMT, 0), {$n}) AS TOT,
                TO_CHAR(NVL(P.ADJ_AMT, 0) + NVL((SELECT SUM(D.AMOUNT) FROM BCS_MISC_RCPDET D JOIN BCS_MISC_RECEIPT V ON V.TRAN_ID = D.TRAN_ID
                                                WHERE D.REF_NO = P.TRAN_ID AND D.TRAN_ID <> :p_tran
                                                  AND NVL(TRIM(V.CONFIRMED), 'N') IN ('N', 'T')), 0), {$n}) AS ADJ,
                TO_CHAR((SELECT SUM(D.AMOUNT) FROM BCS_MISC_RCPDET D WHERE D.TRAN_ID = :p_tran2 AND D.REF_NO = P.TRAN_ID), {$n}) AS MINE
           FROM BCS_MISC_PAYABLES P
          WHERE P.SITE_CODE = :p_site AND TRIM(P.SUNDRY_CODE) = :p_code AND NVL(TRIM(P.SUNDRY_TYPE), :p_type) = :p_type2
            AND P.REF_SER_ORG IN ('M-ADV', 'MDRCRD')
            AND (" . ($editable ? "NVL(P.TOT_AMT, 0) <> NVL(P.ADJ_AMT, 0) OR " : '') . "
                 EXISTS (SELECT 1 FROM BCS_MISC_RCPDET D WHERE D.TRAN_ID = :p_tran3 AND D.REF_NO = P.TRAN_ID))
          ORDER BY P.TRAN_DATE, P.TRAN_ID",
        [
            ':p_tran' => $mrc['id'], ':p_tran2' => $mrc['id'], ':p_tran3' => $mrc['id'], ':p_site' => $ctx['site'],
            ':p_code' => $mrc['code'], ':p_type' => $mrc['type'], ':p_type2' => $mrc['type'],
        ]
    ) ?: [];
    $out = [];
    foreach ($rows as $r) {
        $mine = eppRcpT($r['MINE']);
        $max = max(0.0, round((float)$r['TOT'] - (float)$r['ADJ'], 2));
        if ($mine === '' && $max <= 0) {
            continue; // all of it is on other receipts awaiting authorization
        }
        $out[] = [
            'key' => eppRcpT($r['K']), 'refNo' => eppRcpT($r['REF_NO']), 'date' => eppRcpT($r['DT']), 'series' => eppRcpT($r['SER']),
            'total' => eppRcpT($r['TOT']), 'adjusted' => eppRcpT($r['ADJ']), 'max' => eppRcpMoney($max),
            'amount' => $mine, 'ticked' => $mine !== '',
        ];
    }
    return $out;
}

/** What the receipt adjusts in all (its detail rows other than the advance row the old EPP adds when authorizing). */
function eppMrcAdjusted(string $tranId): float
{
    return (float)(multiRec(
        "SELECT NVL(SUM(AMOUNT), 0) AS T FROM BCS_MISC_RCPDET WHERE TRAN_ID = :p_id AND NVL(REF_NO, '#') <> TRAN_ID",
        [':p_id' => $tranId]
    )[0]['T'] ?? 0);
}

/** Amount - adjusted + Rounding. */
function eppMrcUnadjusted(array $mrc, float $adjusted): string
{
    return eppRcpMoney((float)$mrc['amount'] - $adjusted + (float)$mrc['rnd']);
}

/** The page's data. */
function eppMrcLoad(array $ctx, ?array $mrc, bool $canEdit, bool $withList = true): array
{
    $editable = $canEdit && (!$mrc || $mrc['status'] === 'N');
    $adjusted = $mrc ? eppMrcAdjusted($mrc['id']) : 0.0;
    return [
        'context'    => eppVchContextOut($ctx),
        'list'       => $withList ? eppMrcList($ctx) : [],
        'receipt'    => $mrc,
        'advances'   => $mrc ? eppMrcAdvances($mrc, $ctx, $editable) : [],
        'adjusted'   => eppRcpMoney($adjusted),
        'unadjusted' => $mrc ? eppMrcUnadjusted($mrc, $adjusted) : '0.00',
        'parties'    => $mrc ? eppMrcParties($ctx['site'], $mrc['type'], $mrc['code'], $mrc['party']) : [],
        'accounts'   => $mrc ? eppMrcAccounts($mrc['type']) : [],
        'cctrs'      => $mrc ? eppRcpCctrs($mrc['acct']) : [],
        'sizes'      => eppMrcSizes(),
        'canEdit'    => $editable,
        'canAdd'     => $canEdit,
        'canSend'    => $editable && $mrc !== null,
        'canPrint'   => $mrc !== null && $mrc['status'] === 'C',
    ] + eppMrcLists($ctx['site']);
}

/**
 * Saves a new misc receipt ($mrc null) or the open New one; returns its TRAN_ID. Doesn't commit.
 * Field errors: date, type, code, mode, bank, acct, cctr, partyBank, refNo, anal, amount, remarks.
 */
function eppMrcSave(?array $mrc, array $in, array $ctx, string $empCode): string
{
    if ($mrc && $mrc['status'] !== 'N') {
        eppRcpFail("Receipt {$mrc['id']} was sent for authorization; it can't be changed now.", [], 409);
    }
    $v = fn($k) => eppRcpT($in[$k] ?? '');
    $sizes = eppMrcSizes();
    $lists = eppMrcLists($ctx['site']);
    $in_ = fn($val, $list) => in_array($val, array_column($list, 'value'), true);
    $errors = [];

    $date = eppTsDate($v('date'));
    if (!$date) {
        $errors['date'] = $date === false ? "Please enter a valid date." : "Please enter the date.";
    } elseif ($date < $ctx['yearStart'] || ($ctx['yearEnd'] !== '' && $date > $ctx['yearEnd'])) {
        $errors['date'] = "The date must be within the EPP year {$ctx['year']}.";
    }
    $type = strtoupper($v('type'));
    $code = $v('code');
    if ($type === '') {
        $errors['type'] = "Please select the sundry type.";
    } elseif (!$in_($type, $lists['types'])) {
        $errors['type'] = "Please select the sundry type from the list.";
    }
    if ($code === '') {
        $errors['code'] = "Please select the sundry name.";
    } elseif (!isset($errors['type']) && !($mrc && $type === $mrc['type'] && $code === $mrc['code'])
              && !$in_($code, eppObParties($ctx['site'], $type))) {
        $errors['code'] = "Please select a party of your site from the list.";
    }
    $adjusted = $mrc ? eppMrcAdjusted($mrc['id']) : 0.0;
    if ($mrc && $adjusted > 0 && ($type !== $mrc['type'] || $code !== $mrc['code'])) {
        $errors['code'] = "This receipt adjusts the party's advances: untick them before changing the party.";
    }
    foreach (['mode' => ['modes', 'receipt mode'], 'bank' => ['banks', 'bank'], 'anal' => ['analysis', 'account analysis']] as $k => [$list, $what]) {
        if ($v($k) === '') {
            $errors[$k] = "Please select the {$what}.";
        } elseif (!$in_($v($k), $lists[$list]) && $v($k) !== ($mrc[$k] ?? null)) {
            $errors[$k] = "Please select the {$what} from the list.";
        }
    }
    $bank = null;
    foreach ($lists['banks'] as $o) {
        if ($o['value'] === $v('bank')) {
            $bank = $o;
        }
    }
    $acctBal = $bank['acct'] ?? ($v('bank') === ($mrc['bank'] ?? null) ? $mrc['acctBal'] : '');
    $cctrBal = $bank['cctr'] ?? ($v('bank') === ($mrc['bank'] ?? null) ? $mrc['cctrBal'] : '');
    if (!isset($errors['bank']) && ($acctBal === '' || $cctrBal === '')) {
        $errors['bank'] = "This bank has no balance account / cost center. Please set them in the Bank master.";
    }
    if ($v('acct') === '') {
        $errors['acct'] = "Please select the account.";
    } elseif (!isset($errors['type']) && !$in_($v('acct'), eppMrcAccounts($type)) && !($mrc && $v('acct') === $mrc['acct'])) {
        $errors['acct'] = "Please select an account of the sundry type.";
    }
    if ($v('cctr') === '') {
        $errors['cctr'] = "Please select the cost center.";
    } elseif ($v('acct') !== '' && !$in_($v('cctr'), eppRcpCctrs($v('acct')))) {
        $errors['cctr'] = "Please select a cost center of the account.";
    }
    if ($v('amount') === '' || !preg_match(EPP_RCP_AMOUNT_RE, $v('amount')) || (float)$v('amount') <= 0) {
        $errors['amount'] = "Please enter the amount (more than 0, 2 decimals).";
    } elseif ((float)$v('amount') + 0.001 < $adjusted) {
        $errors['amount'] = "The receipt adjusts " . eppRcpMoney($adjusted) . ": the amount can't be less.";
    }
    foreach (['remarks' => 'remarks', 'refNo' => 'reference no', 'partyBank' => 'sundry bank'] as $k => $what) {
        if (mb_strlen($v($k)) > $sizes[$k]) {
            $errors[$k] = "The {$what} can be at most {$sizes[$k]} characters.";
        }
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }

    $nul = fn($x) => $x === '' ? null : $x;
    $b = [
        ':p_date' => $date, ':p_type' => $type, ':p_code' => $code, ':p_anal' => $v('anal'), ':p_mode' => $v('mode'),
        ':p_bank' => $v('bank'), ':p_ref' => $nul($v('refNo')), ':p_rem' => $nul($v('remarks')), ':p_amt' => $v('amount'),
        ':p_curr' => $ctx['curr'], ':p_rate' => $ctx['rate'], ':p_fin' => $ctx['fin'], ':p_abal' => $acctBal,
        ':p_cbal' => $cctrBal, ':p_site' => $ctx['site'], ':p_pbank' => $nul($v('partyBank')), ':p_ar' => $v('acct'),
        ':p_arcc' => $v('cctr'), ':p_by' => eppItemBy($empCode, 'BCS_MISC_RECEIPT', 'CHG_BY'),
    ];
    $set = [
        'TRAN_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')", 'SUNDRY_TYPE' => ':p_type', 'SUNDRY_CODE' => ':p_code',
        'ANAL_CODE' => ':p_anal', 'RCP_MODE' => ':p_mode', 'BANK_CODE' => ':p_bank', 'REF_NO' => ':p_ref', 'REMARKS' => ':p_rem',
        'NET_AMT' => eppRcpN(':p_amt'), 'CURR_CODE' => ':p_curr', 'EXCH_RATE' => eppRcpN(':p_rate'), 'FIN_ENTITY' => ':p_fin',
        'ACCT_CODE_BAL' => ':p_abal', 'CCTR_CODE_BAL' => ':p_cbal', 'SITE_CODE' => ':p_site', 'CONFIRMED' => "'N'",
        'EFF_DATE' => "TO_DATE(:p_date, 'YYYY-MM-DD')", 'PARTY_BANK_REF' => ':p_pbank', 'ACCT_CODE_AR' => ':p_ar',
        'CCTR_CODE_AR' => ':p_arcc', 'CHG_ON' => 'SYSDATE', 'CHG_BY' => ':p_by',
    ];
    if ($mrc) {
        $b[':p_id'] = $mrc['id'];
        $count = eppTaskExec(
            "UPDATE BCS_MISC_RECEIPT SET " . implode(', ', array_map(fn($c, $x) => "{$c} = {$x}", array_keys($set), $set)) . "
              WHERE TRAN_ID = :p_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'",
            $b
        );
        if ($count !== 1) {
            eppRcpFail("Receipt {$mrc['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
        }
        return $mrc['id'];
    }
    $id = eppRcpNewId($ctx);
    $b[':p_id'] = $id;
    $set = ['TRAN_ID' => ':p_id', 'TRAN_TYPE' => "'RCP'"] + $set + ['RND_AMT' => '0'];
    eppTaskExec("INSERT INTO BCS_MISC_RECEIPT (" . implode(', ', array_keys($set)) . ") VALUES (" . implode(', ', $set) . ")", $b);
    return $id;
}

/**
 * Adjustments (old saveDet): the ticked advances / debit notes ({key: amount}) become the detail rows, with the
 * rounding amount and account. Field errors: adv.<key>, advances, rnd, rndAcct.
 */
function eppMrcSaveAdjust(array $mrc, array $ticks, string $rnd, string $rndAcct, array $ctx): void
{
    if ($mrc['status'] !== 'N') {
        eppRcpFail("Receipt {$mrc['id']} was sent for authorization; its adjustments can't be changed now.", [], 409);
    }
    $byKey = array_column(eppMrcAdvances($mrc, $ctx, true), null, 'key');
    $errors = [];
    $total = 0.0;
    $picked = [];
    foreach ($ticks as $key => $amount) {
        $key = eppRcpT($key);
        $amount = eppRcpT($amount);
        $a = $byKey[$key] ?? null;
        if (!$a) {
            $errors["adv.{$key}"] = "Advance {$key} can no longer be adjusted here (settled, or on another receipt). Please reload.";
            continue;
        }
        if (!preg_match(EPP_RCP_AMOUNT_RE, $amount) || (float)$amount <= 0) {
            $errors["adv.{$key}"] = "Please enter the amount for {$a['refNo']} (more than 0, 2 decimals).";
            continue;
        }
        if ((float)$amount > (float)$a['max'] + 0.001) {
            $errors["adv.{$key}"] = "{$a['refNo']}: at most {$a['max']} can be adjusted.";
            continue;
        }
        $total += (float)$amount;
        $picked[] = [$a, $amount];
    }
    if (!$errors && round($total, 2) > round((float)$mrc['amount'], 2)) {
        $errors['advances'] = "The amounts ticked (" . eppRcpMoney($total) . ") are more than the receipt amount ({$mrc['amount']}).";
    }
    $rnd = $rnd === '' ? '0' : $rnd;
    $rndAcct = eppRcpT($rndAcct);
    if (!preg_match('/^-?\d{1,12}(\.\d{1,2})?$/', $rnd)) {
        $errors['rnd'] = "Please enter the rounding as an amount (2 decimals).";
    } elseif ((float)$rnd != 0.0 && $rndAcct === '') {
        $errors['rndAcct'] = "Please select the rounding account.";
    } elseif (!isset($errors['advances']) && round((float)$mrc['amount'] - $total + (float)$rnd, 2) < 0) {
        $errors['rnd'] = "With this rounding the unadjusted amount would be below 0.";
    }
    if ($rndAcct !== '' && !in_array($rndAcct, array_column(eppMrcLists($ctx['site'])['rndAccounts'], 'value'), true)
        && $rndAcct !== $mrc['rndAcct']) {
        $errors['rndAcct'] = "Please select the rounding account from the list.";
    }
    if ($errors) {
        eppRcpFail(reset($errors), $errors);
    }

    $b = [':p_id' => $mrc['id']];
    eppTaskExec("DELETE FROM BCS_MISC_RCPDET WHERE TRAN_ID = :p_id", $b);
    foreach ($picked as [$a, $amount]) {
        $d = [':p_id' => $mrc['id'], ':p_rem' => $mrc['remarks'] === '' ? null : $mrc['remarks'], ':p_amt' => $amount, ':p_ref' => $a['key']];
        eppTaskExec(
            "INSERT INTO BCS_MISC_RCPDET (TRAN_ID, ACCT_CODE, CCTR_CODE, REMARKS, AMOUNT, NET_AMT, REF_NO)
             SELECT :p_id, P.ACCT_CODE, P.CCTR_CODE, :p_rem, " . eppRcpN(':p_amt') . ", " . eppRcpN(':p_amt') . ", P.TRAN_ID
               FROM BCS_MISC_PAYABLES P WHERE P.TRAN_ID = :p_ref",
            $d
        );
    }
    $r = [':p_id' => $mrc['id'], ':p_racct' => $rndAcct === '' ? null : $rndAcct, ':p_rnd' => $rnd];
    eppTaskExec("UPDATE BCS_MISC_RECEIPT SET ACCT_CODE_RND = :p_racct, RND_AMT = " . eppRcpN(':p_rnd') . " WHERE TRAN_ID = :p_id", $r);
}

/** Send For Authorization (old sendAuth): CONFIRMED 'T' and the "misc_receipt" task. Doesn't commit. */
function eppMrcSend(array $mrc, string $empCode): void
{
    if ($mrc['status'] !== 'N') {
        eppRcpFail("Receipt {$mrc['id']} was already sent for authorization.", [], 409);
    }
    if ((float)eppMrcUnadjusted($mrc, eppMrcAdjusted($mrc['id'])) < 0) {
        eppRcpFail("The adjustments and rounding are more than the receipt amount. Please change them first.");
    }
    $b = [':p_id' => $mrc['id']];
    if (eppTaskExec("UPDATE BCS_MISC_RECEIPT SET CONFIRMED = 'T' WHERE TRAN_ID = :p_id AND NVL(TRIM(CONFIRMED), 'N') = 'N'", $b) !== 1) {
        eppRcpFail("Receipt {$mrc['id']} was just sent or changed by someone else. Please reload the page.", [], 409);
    }
    $taskId = eppTaskRaise(EPP_MRC_TASK, $mrc['id'], $mrc['party'] !== '' ? $mrc['party'] : $mrc['code'], $empCode, null, $mrc['site']);
    if ($taskId === null) {
        eppRcpFail("The misc receipt authorization task isn't set up. Please contact IT.", [], 500);
    }
}
