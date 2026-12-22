<?php
/*
 * Voucher > Journal Voucher (old journal.php / journal_sv.php): a site's journal vouchers of the
 * EPP year (BCS_JOURNAL, JV_TYPE null: netting JVs are their own screens) and their lines
 * (BCS_JOURNAL_DET).
 *
 *   New voucher: number from UTILITY_PROC.GET_TRANID(site, year, 'JV'), status N, the company's
 *   currency and rate. Lines are added one by one; the voucher's Dr / Cr are their sums.
 *   Send for Authorization (lines there, Dr = Cr): raises the "journal_voucher" task, status T.
 *   Authorizing (status A, CONFIRMED Y, posting) is done in the old EPP.
 *
 * Changes to the old page:
 *   - an authorized (confirmed) voucher can't be changed any more (the old page let one save it
 *     back to New after it was posted);
 *   - changing a voucher awaiting authorization closes its task (it goes back to New and is sent
 *     again), so what was authorized is what was sent;
 *   - the voucher date must be within the EPP year; the reversal date (when reversible) on or
 *     after it;
 *   - the document is kept on this server (uploads/epp/jv); old EPP documents open only when
 *     EPP_OLD_ROOT is set. The task is created today (the old one was dated the voucher date).
 */

require_once __DIR__ . "/voucherCommon.php";

const EPP_JV_PROC = 'journal.php';
const EPP_JV_NAME = 'Journal Voucher';
const EPP_JV_TASK = 'journal_voucher';

/** 'edit' (the screen is in the user's menu) or 'view' (an authorizer of its task); stops otherwise. */
function eppJvAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_JV_PROC, EPP_JV_NAME, EPP_JV_TASK, $needEdit);
}

/** The site's journal vouchers of the year for the picker: [{value, label}], newest first. */
function eppJvList(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['TRAN_ID'],
        'label' => $r['TRAN_ID'] . ' - ' . $r['DT'] . (trim((string)$r['REMARKS']) !== '' ? ', ' . trim((string)$r['REMARKS']) : ''),
    ], multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TO_CHAR(TRAN_DATE, 'DD-MM-YYYY') AS DT, REMARKS FROM BCS_JOURNAL
          WHERE SITE_CODE = :p_site AND JV_TYPE IS NULL
            AND TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** A journal voucher of the site (raw columns), or null. */
function eppJvRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(REVERSIBLE) AS REVERSIBLE,
                TO_CHAR(REV_DATE, 'YYYY-MM-DD') AS REV_DATE, TRIM(AUTO_REV) AS AUTO_REV, REMARKS, TRIM(STATUS) AS STATUS,
                TRIM(CONFIRMED) AS CONFIRMED, TO_CHAR(CONF_DATE, 'DD-MM-YYYY') AS CONF_DATE, TRAN_DOC_URL, TRIM(EXCH_RATE) AS RATE,
                TRIM(CURR_CODE) AS CURR, " . eppObAmtSql('DR_AMT') . " AS DR, " . eppObAmtSql('CR_AMT') . " AS CR
           FROM BCS_JOURNAL
          WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND JV_TYPE IS NULL",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
}

/** Whether the voucher is dated in the EPP year chosen (others open read-only). */
function eppJvInYear(array $jv, array $ctx): bool
{
    return $jv['TRAN_DATE'] >= $ctx['yearStart'] && $jv['TRAN_DATE'] <= $ctx['yearEnd'];
}

/** Whether a voucher (eppJvRow) may still be changed: New, or awaiting authorization; not confirmed. */
function eppJvEditable(array $jv): bool
{
    return in_array((string)$jv['STATUS'], ['', 'N', 'T'], true) && (string)$jv['CONFIRMED'] !== 'Y';
}

/** The voucher's lines as the page shows them. */
function eppJvLines(string $tranId): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'type' => $r['TYPE'], 'typeName' => trim((string)$r['TYPE_NAME']), 'code' => $r['CODE'],
        'party' => trim((string)$r['PARTY']), 'acct' => $r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']),
        'cctr' => $r['CCTR'], 'cctrName' => trim((string)$r['CCTR_NAME']), 'anal' => (string)$r['ANAL'],
        'analName' => trim((string)$r['ANAL_NAME']), 'drcr' => $r['DRCR'], 'amount' => $r['AMOUNT'],
        'remarks' => trim((string)$r['REMARKS']),
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, TRIM(D.SUNDRY_TYPE) AS TYPE, ST.DESCR AS TYPE_NAME, TRIM(D.SUNDRY_CODE) AS CODE,
                " . eppVchPartySql('D') . " AS PARTY, TRIM(D.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_NAME,
                TRIM(D.CCTR_CODE) AS CCTR, C.DESCR AS CCTR_NAME, TRIM(D.ANAL_CODE) AS ANAL, AN.DESCR AS ANAL_NAME,
                TRIM(D.DRCR_FLAG) AS DRCR, " . eppObAmtSql('D.AMOUNT') . " AS AMOUNT, D.REMARKS
           FROM BCS_JOURNAL_DET D
           LEFT JOIN BCS_SUNDRY_TYPE ST ON TRIM(ST.SUNDRY_TYPE) = TRIM(D.SUNDRY_TYPE)
           LEFT JOIN BCS_ACCOUNTS A ON TRIM(A.ACCT_CODE) = TRIM(D.ACCT_CODE)
           LEFT JOIN BCS_COSTCTR C ON TRIM(C.CCTR_CODE) = TRIM(D.CCTR_CODE)
           LEFT JOIN BCS_ANALYSIS AN ON TRIM(AN.ANAL_CODE) = TRIM(D.ANAL_CODE)
           " . eppVchPartyJoins('D') . "
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $tranId]
    ) ?: []);
}

/** A voucher as the page shows it, with its lines; null when it isn't the site's. */
function eppJvView(string $tranId, array $ctx, string $access): ?array
{
    $jv = eppJvRow($tranId, $ctx['site']);
    if (!$jv) {
        return null;
    }
    $lines = eppJvLines($jv['TRAN_ID']);
    $dr = '0.000';
    $cr = '0.000';
    foreach ($lines as $l) {
        if ($l['drcr'] === 'D') {
            $dr = eppObSub($dr, '-' . $l['amount']);
        } else {
            $cr = eppObSub($cr, '-' . $l['amount']);
        }
    }
    $editable = $access === 'edit' && eppJvEditable($jv) && eppJvInYear($jv, $ctx);
    $status = (string)$jv['STATUS'];
    return [
        'id' => $jv['TRAN_ID'], 'date' => $jv['TRAN_DATE'], 'reversible' => $jv['REVERSIBLE'] ?: 'N',
        'revDate' => (string)$jv['REV_DATE'], 'autoRev' => $jv['AUTO_REV'] ?: 'N', 'remarks' => trim((string)$jv['REMARKS']),
        // The lines' sums (the saved Dr / Cr can be empty on vouchers made elsewhere).
        'dr' => substr($dr, 0, -1), 'cr' => substr($cr, 0, -1), 'status' => $status ?: 'N',
        'statusText' => eppVchStatusText($status, (string)$jv['CONFIRMED']), 'confirmed' => $jv['CONFIRMED'] === 'Y',
        'confDate' => (string)$jv['CONF_DATE'], 'hasDoc' => eppUploadFullPath((string)$jv['TRAN_DOC_URL']) !== '',
        'docSaved' => trim((string)$jv['TRAN_DOC_URL']) !== '', 'curr' => (string)$jv['CURR'],
        'editable' => $editable,
        // Sent again once changed; the old page offered it whenever the lines balanced.
        'canSend' => $editable && $status !== 'T' && $lines && eppObSub($dr, $cr) === '0.000' && $dr !== '0.000',
        'lines' => $lines,
    ];
}

/**
 * Locks a voucher for a change and checks it may still be changed: the voucher (eppJvRow).
 * A voucher awaiting authorization goes back to New and its task is closed ($reopen), or is
 * refused (sending it again).
 */
function eppJvLockForChange(string $tranId, array $ctx, string $empCode, bool $reopen = true): array
{
    $jv = eppJvRow($tranId, $ctx['site']);
    if (!$jv) {
        apiResponse(false, "This voucher isn't there any more. Please reload the page.", null, 404);
    }
    $b = [':p_id' => $jv['TRAN_ID'], ':p_site' => $ctx['site']];
    $locked = eppTaskExec(
        "UPDATE BCS_JOURNAL SET STATUS = STATUS
          WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND NVL(STATUS, 'N') IN ('N', 'T') AND NVL(CONFIRMED, 'N') <> 'Y'",
        $b
    );
    $jv = eppJvRow($tranId, $ctx['site']);
    if ($jv && $locked === 1 && eppJvEditable($jv) && !eppJvInYear($jv, $ctx)) {
        eppTsRollback();
        apiResponse(false, "Voucher {$tranId} is dated in another year. Please choose that year to change it.", null, 409);
    }
    if ($locked !== 1 || !$jv || !eppJvEditable($jv)) {
        eppTsRollback();
        apiResponse(false, "Voucher {$tranId} is " . strtolower(eppVchStatusText((string)($jv['STATUS'] ?? ''), (string)($jv['CONFIRMED'] ?? ''))) . " and can't be changed.", null, 409);
    }
    if ($jv['STATUS'] === 'T' && !$reopen) {
        eppTsRollback();
        apiResponse(false, "Voucher {$jv['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    if ($jv['STATUS'] === 'T') {
        eppTaskWithdraw(EPP_JV_TASK, $jv['TRAN_ID'], 'Voucher changed after it was sent', $empCode);
        $sb = [':p_id' => $jv['TRAN_ID']];
        eppTaskExec("UPDATE BCS_JOURNAL SET STATUS = 'N' WHERE TRAN_ID = :p_id", $sb);
        $jv['STATUS'] = 'N';
    }
    return $jv;
}

/** Sets the voucher's Dr / Cr to the sums of its lines (old updateAmt). */
function eppJvTotals(string $tranId, string $by): void
{
    $b = [':p_id' => $tranId, ':p_by' => $by];
    eppTaskExec(
        "UPDATE BCS_JOURNAL J
            SET DR_AMT = (SELECT SUM(AMOUNT) FROM BCS_JOURNAL_DET D WHERE D.TRAN_ID = J.TRAN_ID AND D.DRCR_FLAG = 'D'),
                CR_AMT = (SELECT SUM(AMOUNT) FROM BCS_JOURNAL_DET D WHERE D.TRAN_ID = J.TRAN_ID AND D.DRCR_FLAG = 'C'),
                CHG_DATE = SYSDATE, CHG_USER = :p_by
          WHERE J.TRAN_ID = :p_id",
        $b
    );
}

/** The page's data: {context, vouchers, sundryTypes, accounts, access[, voucher]}. */
function eppJvPage(array $ctx, string $access, string $tranId = ''): array
{
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'vouchers' => eppJvList($ctx),
        'sundryTypes' => eppObSundryTypes(), 'accounts' => eppTsAccounts(),
    ];
    if ($tranId !== '') {
        $view = eppJvView($tranId, $ctx, $access);
        if ($view) {
            $keep = array_values(array_unique(array_column($view['lines'], 'acct')));
            if ($keep) {
                $out['accounts'] = eppTsAccounts($keep);
            }
        }
        $out['voucher'] = $view;
    }
    return $out;
}
