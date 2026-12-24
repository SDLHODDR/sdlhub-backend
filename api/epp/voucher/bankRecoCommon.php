<?php
/*
 * Voucher > Bank Reconciliation (old banktran_log.php / banktran_log_sv.php): the site's bank book
 * entries (BCS_BANKTRAN_LOG) ticked off against the bank statement.
 *
 *   Listing: entries of a bank of the site up to To Date that are dated from From Date, are not
 *   reconciled yet (STATUS N), or were reconciled on a statement date from From Date; Type R =
 *   debit (money in), P = credit (money out).
 *   Reconcile: per entry ticked, a statement row (BCS_BANK_STATEMENT, AUTO_ENTRY A, STATUS R, the
 *   accounting period of the entry's date) and its link (BCS_BANKRECO_LOG), and the entry STATUS
 *   R. A debit is reconciled for all that is left on it; a credit for an amount up to that.
 *   Reverse: the entry back to STATUS N, its statement rows and links removed.
 *   Nothing here goes through authorization (as before): the save is final.
 *
 * Changes to the old page:
 *   - entries are told apart by their row (ID): a transfer between two cash books has two entries
 *     (debit and credit) with the same TRAN_ID, which the old page mixed up; their statement rows
 *     are told apart by TRAN_TYPE;
 *   - the statement date is required for each entry ticked, can't be after today, and an entry
 *     already reconciled in full can't be reconciled again (checked when saving too);
 *   - only the site's active banks; the description is cut to the statement's 100 characters;
 *   - a long list shows its newest EPP_BR_MAX rows (the cash books have years of open entries).
 */

require_once __DIR__ . "/voucherCommon.php";

const EPP_BR_PROC = 'banktran_log.php';
const EPP_BR_NAME = 'Bank Reconciliation';
const EPP_BR_TYPES = ['BOTH' => 'Both', 'R' => 'Debit', 'P' => 'Credit'];
const EPP_BR_MAX = 3000;

/** The user's access to Bank Reconciliation ('edit'); stops without it. No task opens it. */
function eppBrAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_BR_PROC, EPP_BR_NAME, null, $needEdit);
}

/** The site's active banks [{value, label}]. */
function eppBrBanks(array $ctx): array
{
    return array_map(fn($r) => ['value' => $r['V'], 'label' => $r['V'] . ' - ' . trim((string)$r['N'])], multiRec(
        "SELECT TRIM(BANK_CODE) AS V, BANK_NAME AS N FROM BCS_BANK WHERE SITE_CODE = :p_site AND STATUS = 'A' ORDER BY BANK_CODE",
        [':p_site' => $ctx['site']]
    ) ?: []);
}

/** The bank picked, when it is one of the site's active banks ('' otherwise). */
function eppBrBank(array $ctx, $value): string
{
    $bank = eppItemText($value);
    return $bank !== '' && eppTsIn($bank, eppBrBanks($ctx)) ? $bank : '';
}

/** What is reconciled of the bank's entries: SQL of (TRAN_ID_LOG, TRAN_TYPE, AMT, STAT_DATE). Binds :p_bank. */
function eppBrRecoSql(): string
{
    return "SELECT R.TRAN_ID_LOG, S.TRAN_TYPE, SUM(R.AMOUNT) AS AMT, MAX(S.REF_DATE) AS STAT_DATE
              FROM BCS_BANKRECO_LOG R JOIN BCS_BANK_STATEMENT S ON S.TRAN_ID = R.TRAN_ID_STAT
             WHERE S.BANK_CODE = :p_bank
             GROUP BY R.TRAN_ID_LOG, S.TRAN_TYPE";
}

/**
 * The entries to reconcile: {rows, total, more}. Row: {id, tranId, date, statDate, party, mode,
 * refNo, type, debit, credit, reconciled, left, status, done}. $type: 'R' | 'P' | '' (both).
 */
function eppBrRows(string $bank, string $from, string $to, string $type): array
{
    $b = [':p_bank' => $bank, ':p_from' => $from, ':p_to' => $to, ':p_type' => $type];
    // As the old page: in the dates, or still open, or reconciled on a statement from From Date.
    $ids = "SELECT A.ID FROM BCS_BANKTRAN_LOG A
             WHERE A.BANK_CODE = :p_bank AND A.TRAN_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
               AND (A.TRAN_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD') OR A.STATUS = 'N')
            UNION
            SELECT A.ID FROM BCS_BANKTRAN_LOG A
              JOIN BCS_BANKRECO_LOG R ON R.TRAN_ID_LOG = A.TRAN_ID
              JOIN BCS_BANK_STATEMENT S ON S.TRAN_ID = R.TRAN_ID_STAT AND S.BANK_CODE = A.BANK_CODE AND S.TRAN_TYPE = A.TRAN_TYPE
             WHERE A.BANK_CODE = :p_bank AND A.TRAN_DATE < TO_DATE(:p_to, 'YYYY-MM-DD') + 1
               AND S.REF_DATE >= TO_DATE(:p_from, 'YYYY-MM-DD')";
    $rows = multiRec(
        "SELECT * FROM (
            SELECT TO_CHAR(A.ID) AS ID, TRIM(A.TRAN_ID) AS TRAN_ID, TO_CHAR(A.TRAN_DATE, 'DD-MM-YYYY') AS DT,
                   TO_CHAR(X.STAT_DATE, 'YYYY-MM-DD') AS STAT_DATE, " . eppVchPartySql('A') . " AS PARTY,
                   NVL(M.PAYMOD_DESC, A.REF_MODE) AS MODE_D, TRIM(A.REF_NO) AS REF_NO, A.TRAN_TYPE, A.STATUS,
                   " . eppObAmtSql('A.AMOUNT') . " AS AMT, " . eppObAmtSql('X.AMT') . " AS RECO,
                   COUNT(*) OVER () AS TOTAL
              FROM BCS_BANKTRAN_LOG A
              JOIN ({$ids}) I ON I.ID = A.ID
              LEFT JOIN BCS_PAYMENT_MODE M ON M.PAYMOD_CODE = A.REF_MODE
              LEFT JOIN (" . eppBrRecoSql() . ") X ON X.TRAN_ID_LOG = A.TRAN_ID AND X.TRAN_TYPE = A.TRAN_TYPE
              " . eppVchPartyJoins('A') . "
             WHERE A.TRAN_TYPE = NVL(:p_type, A.TRAN_TYPE)
             ORDER BY A.TRAN_DATE DESC, A.ID DESC
         ) WHERE ROWNUM <= " . EPP_BR_MAX,
        $b
    ) ?: [];
    // The newest EPP_BR_MAX when there are more (a cash book's years of open entries), shown oldest first.
    $rows = array_reverse($rows);
    $total = (int)($rows[0]['TOTAL'] ?? 0);
    return [
        'rows' => array_map(function ($r) {
            $left = eppObSub($r['AMT'], $r['RECO']);
            $done = $r['STATUS'] === 'R' && (float)$left === 0.0;
            return [
                'id' => $r['ID'], 'tranId' => $r['TRAN_ID'], 'date' => (string)$r['DT'], 'statDate' => (string)$r['STAT_DATE'],
                'party' => trim((string)$r['PARTY']), 'mode' => trim((string)$r['MODE_D']), 'refNo' => (string)$r['REF_NO'],
                'type' => $r['TRAN_TYPE'], 'debit' => $r['TRAN_TYPE'] === 'R' ? $r['AMT'] : '0.00',
                'credit' => $r['TRAN_TYPE'] === 'P' ? $r['AMT'] : '0.00', 'reconciled' => $r['RECO'],
                'left' => number_format((float)$left, 2, '.', ''), 'status' => $r['STATUS'], 'done' => $done,
                'canReverse' => $r['STATUS'] === 'R',
            ];
        }, $rows),
        'total' => $total,
        'more' => $total > count($rows),
    ];
}

/** The filter of a request (GET or POST): [bank, from, to, type], with field errors. */
function eppBrFilter(array &$errors, array $in, array $ctx): array
{
    $bank = eppBrBank($ctx, $in['bank'] ?? '');
    if ($bank === '') {
        $errors['bank'] = "Please select a bank of {$ctx['site']}.";
    }
    $from = eppObDate($errors, 'from', $in['from'] ?? '', 'from date');
    $to = eppObDate($errors, 'to', $in['to'] ?? '', 'to date');
    if ($from !== '' && $to !== '' && !isset($errors['from']) && !isset($errors['to']) && $from > $to) {
        $errors['to'] = "The to date can't be before the from date.";
    }
    $type = strtoupper(trim((string)($in['type'] ?? 'BOTH')));
    if (!isset(EPP_BR_TYPES[$type])) {
        $errors['type'] = "Please select the type.";
    }
    return [$bank, $from, $to, $type === 'BOTH' ? '' : $type];
}

/** The page's data: {context, access, banks, types[, list]}. */
function eppBrPage(array $ctx, string $access, ?array $filter = null): array
{
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'banks' => eppBrBanks($ctx),
        'types' => array_map(fn($v, $l) => ['value' => $v, 'label' => $l], array_keys(EPP_BR_TYPES), EPP_BR_TYPES),
    ];
    if ($filter) {
        $out['list'] = eppBrRows(...$filter);
    }
    return $out;
}
