<?php
/*
 * EPP > Accounts > Payment > Payment Dishonor / Cancel (old payment_dishonor.php /
 * payment_dishonor_sv.php): reverses an authorized payment voucher (BCS_MISC_PAYMENT) of the last
 * 18 months, in full or for some of its parties, as a dishonor (D) or a cancel (C) in
 * BCS_MISC_PAYMENT_CANC, the bills reversed in BCS_MISC_PAYMENT_CANC_DET.
 *
 *   New: number UTILITY_PROC.GET_TRANID(site, year, 'PC'), CONFIRMED N, with the payment's bank,
 *   mode, reference and accounts; the payment can't be changed afterwards (as the old page).
 *   Save Details: the bills ticked (a party's bills together, as the old page), copied from the
 *   payment's lines; the total is their payment amounts (debit notes and advances less).
 *   Send for Authorization: raises "payment_dishonor" (for anyone who may authorize it, as the
 *   old page), CONFIRMED T. Authorizing (the posting and the bills' amounts paid going back) is
 *   done in the old EPP.
 *
 * Changes to the old page:
 *   - a bill already in another dishonor / cancel of the same payment can't be ticked again (the
 *     old page let it be, and authorizing reversed it twice); a payment with none left can't be
 *     picked (saving says so);
 *   - the bill's party is copied from the payment's line (the old lookup left it empty for
 *     credit / debit notes, and their posting had no party);
 *   - an authorized one can't be changed; one awaiting authorization goes back to New when changed,
 *     and its task is closed; the date must be within the EPP year, on or after the payment's.
 */

require_once __DIR__ . "/paymentCommon.php";

const EPP_PC_PROC = 'payment_dishonor.php';
const EPP_PC_TITLE = 'Payment Dishonor / Cancel';
const EPP_PC_TASK = 'payment_dishonor';
const EPP_PC_STATUS = ['N' => 'New', 'T' => 'Awaiting Authorization', 'Y' => 'Authorized'];
const EPP_PC_TYPES = [['value' => 'D', 'label' => 'Dishonor'], ['value' => 'C', 'label' => 'Cancel']];
/** Bill series paid as a debit (taken off the payment): their amounts show and count negative. */
const EPP_PC_LESS = ['DRNPAY', 'P-ADV', 'M-ADV', 'MDRCRD'];
const EPP_PC_MONTHS = 18;

function eppPcAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_PC_PROC, EPP_PC_TITLE, EPP_PC_TASK, $needEdit);
}

function eppPcLessSql(): string
{
    return "'" . implode("', '", EPP_PC_LESS) . "'";
}

/** SQL for a payment's party as the old lists show it (alias $a): the name, else SALARY / VOUCHER / OTHER. */
function eppPcPartySql(string $a, string $none): string
{
    return "CASE WHEN {$a}.SUNDRY_CODE IS NULL THEN {$none} WHEN {$a}.SUNDRY_TYPE = 'O' THEN 'OTHER' ELSE " . eppVchPartySql($a) . " END";
}

/** The site's dishonors / cancels of the year for the picker: [{value, label}], newest first. */
function eppPcList(array $ctx): array
{
    return array_map(fn($r) => ['value' => $r['TRAN_ID'], 'label' => "{$r['TRAN_ID']} - {$r['DT']} (" . trim((string)$r['PARTY']) . ")"], multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'DD-MM-YYYY') AS DT,
                " . eppPcPartySql('M', "DECODE(M.SUNDRY_TYPE, 'E', 'SALARY', 'VOUCHER')") . " AS PARTY
           FROM BCS_MISC_PAYMENT_CANC M
           " . eppVchPartyJoins('M') . "
          WHERE M.SITE_CODE = :p_site AND M.TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY M.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/**
 * The payments that may be dishonored / cancelled (old list): authorized payments of the site of
 * the last 18 months, without another dishonor / cancel still open ($self: the one being changed).
 */
function eppPcPayments(array $ctx, string $self = ''): array
{
    return array_map(fn($r) => ['value' => $r['TRAN_ID'], 'label' => "{$r['TRAN_ID']} - " . trim((string)$r['PARTY'])], multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, " . eppPcPartySql('M', "'OTHER'") . " AS PARTY
           FROM BCS_MISC_PAYMENT M
           " . eppVchPartyJoins('M') . "
          WHERE M.CONFIRMED = 'Y' AND M.SITE_CODE = :p_site AND M.TRAN_DATE >= ADD_MONTHS(TRUNC(SYSDATE), -" . EPP_PC_MONTHS . ")
            AND NOT EXISTS (SELECT 1 FROM BCS_MISC_PAYMENT_CANC C
                             WHERE C.PAYMENT_NO = M.TRAN_ID AND NVL(C.CONFIRMED, 'N') IN ('N', 'T') AND C.TRAN_ID <> NVL(:p_self, '-'))
          ORDER BY M.TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_self' => $self === '' ? null : $self]
    ) ?: []);
}

/** An authorized payment of the site as the page shows it (the facts copied onto a dishonor / cancel), or null. */
function eppPcPayment(string $payNo, string $site): ?array
{
    if ($payNo === '') {
        return null;
    }
    $r = multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(M.SUNDRY_TYPE) AS TYPE,
                TRIM(M.SUNDRY_CODE) AS CODE, " . eppPcPartySql('M', "'OTHER'") . " AS PARTY, TRIM(M.PAY_MODE) AS PAY_MODE, PM.PAYMOD_DESC AS MODE_NAME,
                TRIM(M.BANK_CODE) AS BANK, B.BANK_NAME, M.REF_NO, M.REMARKS, " . eppObAmtSql('M.BANK_CHARGES') . " AS BC,
                " . eppObAmtSql('M.RND_AMT') . " AS RND, " . eppObAmtSql('M.NET_AMT') . " AS NET, NVL(TRIM(M.CONFIRMED), 'N') AS STATE,
                CASE WHEN M.TRAN_DATE >= ADD_MONTHS(TRUNC(SYSDATE), -" . EPP_PC_MONTHS . ") THEN 1 ELSE 0 END AS RECENT
           FROM BCS_MISC_PAYMENT M
           LEFT JOIN BCS_BANK B ON TRIM(B.BANK_CODE) = TRIM(M.BANK_CODE)
           LEFT JOIN BCS_PAYMENT_MODE PM ON TRIM(PM.PAYMOD_CODE) = TRIM(M.PAY_MODE)
           " . eppVchPartyJoins('M') . "
          WHERE M.TRAN_ID = :p_id AND M.SITE_CODE = :p_site",
        [':p_id' => $payNo, ':p_site' => $site]
    )[0] ?? null;
    if (!$r) {
        return null;
    }
    $t = fn($k) => trim((string)($r[$k] ?? ''));
    return [
        'id' => $r['TRAN_ID'], 'date' => $r['TRAN_DATE'], 'type' => $t('TYPE'), 'code' => $t('CODE'), 'party' => $t('PARTY'),
        'payMode' => $t('PAY_MODE'), 'payModeName' => $t('MODE_NAME') ?: $t('PAY_MODE'), 'bank' => $t('BANK'),
        'bankName' => $t('BANK') . ($t('BANK_NAME') !== '' ? ' - ' . $t('BANK_NAME') : ''), 'refNo' => $t('REF_NO'), 'remarks' => $t('REMARKS'),
        'bankCharges' => $r['BC'], 'rounding' => $r['RND'], 'net' => $r['NET'], 'confirmed' => $r['STATE'] === 'Y', 'recent' => (string)$r['RECENT'] === '1',
    ];
}

/** A dishonor / cancel of the site (raw columns, any year), or null. STATE: NVL(CONFIRMED, 'N'). */
function eppPcRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(M.PAYMENT_NO) AS PAYMENT_NO,
                TRIM(M.SUNDRY_TYPE) AS TYPE, TRIM(M.SUNDRY_CODE) AS CODE, " . eppPcPartySql('M', "DECODE(M.SUNDRY_TYPE, 'E', 'SALARY', 'VOUCHER')") . " AS PARTY,
                TRIM(M.REV_TRAN) AS REV_TRAN, M.REMARKS, M.REF_NO, " . eppObAmtSql('M.NET_AMT') . " AS NET,
                NVL(TRIM(M.CONFIRMED), 'N') AS STATE, TO_CHAR(M.CONF_DATE, 'DD-MM-YYYY') AS CONF_DATE
           FROM BCS_MISC_PAYMENT_CANC M
           " . eppVchPartyJoins('M') . "
          WHERE M.TRAN_ID = :p_id AND M.SITE_CODE = :p_site",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
}

function eppPcStatusText(string $state): string
{
    return EPP_PC_STATUS[$state] ?? "Status {$state}";
}

function eppPcEditable(array $pc, array $ctx): bool
{
    return in_array($pc['STATE'], ['N', 'T'], true) && $pc['TRAN_DATE'] >= $ctx['yearStart'] && $pc['TRAN_DATE'] <= $ctx['yearEnd'];
}

/** Stops unless the dishonor / cancel may be changed (404 / 409 with the reason). */
function eppPcMustEdit(?array $pc, array $ctx): array
{
    if (!$pc) {
        apiResponse(false, "This dishonor / cancel isn't there any more. Please reload the page.", null, 404);
    }
    if (!in_array($pc['STATE'], ['N', 'T'], true)) {
        apiResponse(false, "{$pc['TRAN_ID']} is " . strtolower(eppPcStatusText($pc['STATE'])) . " and can't be changed.", null, 409);
    }
    if (!eppPcEditable($pc, $ctx)) {
        apiResponse(false, "{$pc['TRAN_ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $pc;
}

/**
 * After a change: sets the total from the bills ticked ($lines: also when they changed) and takes
 * it back to New, only while it is New or awaiting authorization (else rolls back, 409). One that
 * was awaiting authorization has its task closed. Doesn't commit.
 */
function eppPcChanged(array $pc, string $empCode, bool $lines): void
{
    $b = [':p_id' => $pc['TRAN_ID'], ':p_by' => eppAcBy($empCode)];
    $net = $lines
        ? "NET_AMT = (SELECT NVL(SUM(CASE WHEN D.TRAN_SER IN (" . eppPcLessSql() . ") THEN -D.PAY_AMT ELSE D.PAY_AMT END), 0)
                        FROM BCS_MISC_PAYMENT_CANC_DET D WHERE D.TRAN_ID = P.TRAN_ID),"
        : "";
    $done = eppTaskExec(
        "UPDATE BCS_MISC_PAYMENT_CANC P SET {$net} CONFIRMED = 'N', CONF_DATE = NULL, CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE P.TRAN_ID = :p_id AND NVL(P.CONFIRMED, 'N') IN ('N', 'T')",
        $b
    );
    if ($done !== 1) {
        eppTsRollback();
        apiResponse(false, "{$pc['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
    }
    if ($pc['STATE'] === 'T') {
        eppTaskWithdraw(EPP_PC_TASK, $pc['TRAN_ID'], 'Dishonor / cancel changed after it was sent', $empCode);
    }
}

/**
 * The payment's bills (BCS_MISC_PAYMENT_DET) as the page shows them, with whether each is ticked
 * on $tranId and the other dishonor / cancel of the payment it is already in ("doneIn"). Debit
 * notes and advances show negative. A party's bills are ticked together (group: its party).
 */
function eppPcLines(string $payNo, string $tranId): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'vouchNo' => trim((string)$r['VOUCH_NO']), 'tranSer' => trim((string)$r['TRAN_SER']), 'date' => (string)$r['VDT'],
        'group' => trim((string)$r['TYPE']) . '|' . trim((string)$r['CODE']), 'party' => trim((string)$r['PARTY']),
        'net' => $r['NET'], 'pay' => $r['PAY'], 'ticked' => (string)$r['TICKED'] === '1', 'doneIn' => trim((string)$r['DONE_IN']),
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, D.VOUCH_NO, D.TRAN_SER, TO_CHAR(D.VOUCH_DATE, 'DD-MM-YYYY') AS VDT, D.SUNDRY_TYPE AS TYPE,
                D.SUNDRY_CODE AS CODE, " . eppVchPartySql('D') . " AS PARTY,
                " . eppObAmtSql("CASE WHEN D.TRAN_SER IN (" . eppPcLessSql() . ") THEN -D.NET_AMT ELSE D.NET_AMT END") . " AS NET,
                " . eppObAmtSql("CASE WHEN D.TRAN_SER IN (" . eppPcLessSql() . ") THEN -D.PAY_AMT ELSE D.PAY_AMT END") . " AS PAY,
                CASE WHEN EXISTS (SELECT 1 FROM BCS_MISC_PAYMENT_CANC_DET X
                                   WHERE X.TRAN_ID = :p_self AND X.VOUCH_NO = D.VOUCH_NO AND NVL(X.SUNDRY_CODE, D.SUNDRY_CODE) = D.SUNDRY_CODE)
                     THEN 1 ELSE 0 END AS TICKED,
                (SELECT MAX(O.TRAN_ID) FROM (SELECT C.TRAN_ID, X.VOUCH_NO, X.SUNDRY_CODE FROM BCS_MISC_PAYMENT_CANC C
                                               JOIN BCS_MISC_PAYMENT_CANC_DET X ON X.TRAN_ID = C.TRAN_ID
                                              WHERE C.PAYMENT_NO = :p_pay AND C.TRAN_ID <> NVL(:p_self, '-')) O
                  WHERE O.VOUCH_NO = D.VOUCH_NO AND NVL(O.SUNDRY_CODE, D.SUNDRY_CODE) = D.SUNDRY_CODE) AS DONE_IN
           FROM BCS_MISC_PAYMENT_DET D
           " . eppVchPartyJoins('D') . "
          WHERE D.TRAN_ID = :p_pay
          ORDER BY D.SUNDRY_CODE, D.DRCR_FLAG, D.ID",
        [':p_pay' => $payNo, ':p_self' => $tranId === '' ? null : $tranId]
    ) ?: []);
}

/** A dishonor / cancel as the page shows it; null when it isn't the site's. */
function eppPcView(string $tranId, array $ctx, string $access): ?array
{
    $pc = eppPcRow($tranId, $ctx['site']);
    if (!$pc) {
        return null;
    }
    $editable = $access === 'edit' && eppPcEditable($pc, $ctx);
    $lines = eppPcLines($pc['PAYMENT_NO'], $pc['TRAN_ID']);
    $ticked = count(array_filter($lines, fn($l) => $l['ticked']));
    $twice = array_values(array_filter($lines, fn($l) => $l['ticked'] && $l['doneIn'] !== ''));
    return [
        'id' => $pc['TRAN_ID'], 'date' => $pc['TRAN_DATE'], 'paymentNo' => $pc['PAYMENT_NO'], 'party' => trim((string)$pc['PARTY']),
        'revTran' => (string)$pc['REV_TRAN'], 'remarks' => trim((string)$pc['REMARKS']), 'refNo' => trim((string)$pc['REF_NO']), 'net' => $pc['NET'],
        'status' => $pc['STATE'], 'statusText' => eppPcStatusText($pc['STATE']), 'confirmed' => $pc['STATE'] === 'Y',
        'confDate' => (string)$pc['CONF_DATE'], 'editable' => $editable,
        'canSend' => $editable && $pc['STATE'] === 'N' && $ticked > 0 && !$twice, 'ticked' => $ticked,
        // Bills ticked here that another dishonor / cancel of the payment already has: they must be cleared first.
        'twice' => array_map(fn($l) => "{$l['vouchNo']} ({$l['doneIn']})", $twice),
        'payment' => eppPcPayment($pc['PAYMENT_NO'], $ctx['site']),
        // Read-only, only the bills it reverses (as the old page, for a payment of several parties).
        'lines' => $editable ? $lines : array_values(array_filter($lines, fn($l) => $l['ticked'])),
    ];
}

/** The page's data: {context, access, cancels, payments, revTypes[, cancel]}. */
function eppPcPage(array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppPcView($tranId, $ctx, $access) : null;
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'cancels' => eppPcList($ctx), 'revTypes' => EPP_PC_TYPES,
        'payments' => $access === 'edit' && !$view ? eppPcPayments($ctx) : [],
    ];
    if ($tranId !== '') {
        $out['cancel'] = $view;
    }
    return $out;
}
