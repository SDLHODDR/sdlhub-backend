<?php
/*
 * Voucher > Netting Off JV - Ac (old journal_knowking_ac.php / journal_knowking_sv.php *Ac):
 * a site's journal vouchers of JV_TYPE 'A' (BCS_JOURNAL) that net off one party's balances
 * between accounts: account lines (BCS_JOURNAL_DET) all stamped with the voucher's party.
 *
 *   New voucher: number from UTILITY_PROC.GET_TRANID(site, year, 'JV'), status N, TRAN_TYPE JV,
 *   REF_SER JOUR, the party in SUNDRY_TYPE/CODE_FROM and _TO. Picking a line's account fills in
 *   the party's balance on it (old getBalanceAc). The voucher's Dr / Cr are the lines' sums.
 *   Send for Authorization (lines there, Dr = Cr): raises the "jv_netting_ac" task, status T.
 *   Authorizing and posting are done in the old EPP.
 *
 * Changes to the old page:
 *   - an authorized (confirmed) voucher, or one dated in another year, can't be changed;
 *   - changing a voucher awaiting authorization closes its task (it goes back to New and is sent again);
 *   - changing the party moves the lines to the new party (the old page kept the old party on them);
 *   - the balance is the party's up to the voucher date in the EPP year chosen (as before) and is
 *     shown as Dr / Cr; the amount filled in is its size.
 */

require_once __DIR__ . "/journalCommon.php";
require_once __DIR__ . "/nettingCommon.php";

const EPP_NA_PROC = 'journal_knowking_ac.php';
const EPP_NA_NAME = 'Netting Off JV - Ac';
const EPP_NA_TASK = 'jv_netting_ac';
const EPP_NA_TYPES = ['S', 'C', 'E', 'T', 'X'];

/** 'edit' (the screen is in the user's menu) or 'view' (an authorizer of its task); stops otherwise. */
function eppNaAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_NA_PROC, EPP_NA_NAME, EPP_NA_TASK, $needEdit);
}

/** The site's vouchers of the year for the picker: [{value, label}], newest first. */
function eppNaList(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['TRAN_ID'],
        'label' => $r['TRAN_ID'] . ' - ' . $r['DT'] . (trim((string)$r['REMARKS']) !== '' ? ', ' . trim((string)$r['REMARKS']) : ''),
    ], multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TO_CHAR(TRAN_DATE, 'DD-MM-YYYY') AS DT, REMARKS FROM BCS_JOURNAL
          WHERE SITE_CODE = :p_site AND JV_TYPE = 'A'
            AND TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** A voucher of the site (raw columns), or null. */
function eppNaRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TO_CHAR(TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, REMARKS, TRIM(STATUS) AS STATUS,
                TRIM(CONFIRMED) AS CONFIRMED, TRAN_DOC_URL, TRIM(SUNDRY_TYPE_FROM) AS TF, TRIM(SUNDRY_CODE_FROM) AS CF
           FROM BCS_JOURNAL
          WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND JV_TYPE = 'A'",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
}

/** Whether a voucher (eppNaRow) may still be changed: New, or awaiting authorization; not confirmed. */
function eppNaEditable(array $jv): bool
{
    return in_array((string)$jv['STATUS'], ['', 'N', 'T'], true) && (string)$jv['CONFIRMED'] !== 'Y';
}

/** Whether the voucher is dated in the EPP year chosen (others open read-only). */
function eppNaInYear(array $jv, array $ctx): bool
{
    return $jv['TRAN_DATE'] >= $ctx['yearStart'] && $jv['TRAN_DATE'] <= $ctx['yearEnd'];
}

/**
 * Locks a voucher for a change and checks it may still be changed: the voucher (eppNaRow).
 * One awaiting authorization goes back to New and its task is closed ($reopen), or is refused.
 */
function eppNaLockForChange(string $tranId, array $ctx, string $empCode, bool $reopen = true): array
{
    $jv = eppNaRow($tranId, $ctx['site']);
    if (!$jv) {
        apiResponse(false, "This voucher isn't there any more. Please reload the page.", null, 404);
    }
    $b = [':p_id' => $jv['TRAN_ID'], ':p_site' => $ctx['site']];
    $locked = eppTaskExec(
        "UPDATE BCS_JOURNAL SET STATUS = STATUS
          WHERE TRAN_ID = :p_id AND SITE_CODE = :p_site AND JV_TYPE = 'A' AND NVL(STATUS, 'N') IN ('N', 'T') AND NVL(CONFIRMED, 'N') <> 'Y'",
        $b
    );
    $jv = eppNaRow($tranId, $ctx['site']);
    if ($locked !== 1 || !$jv || !eppNaEditable($jv)) {
        eppTsRollback();
        apiResponse(false, "Voucher {$tranId} is " . strtolower(eppVchStatusText((string)($jv['STATUS'] ?? ''), (string)($jv['CONFIRMED'] ?? ''))) . " and can't be changed.", null, 409);
    }
    if (!eppNaInYear($jv, $ctx)) {
        eppTsRollback();
        apiResponse(false, "Voucher {$tranId} is dated in another year. Please choose that year to change it.", null, 409);
    }
    if ($jv['STATUS'] === 'T' && !$reopen) {
        eppTsRollback();
        apiResponse(false, "Voucher {$jv['TRAN_ID']} was already sent for authorization.", null, 409);
    }
    if ($jv['STATUS'] === 'T') {
        eppTaskWithdraw(EPP_NA_TASK, $jv['TRAN_ID'], 'Voucher changed after it was sent', $empCode);
        $sb = [':p_id' => $jv['TRAN_ID']];
        eppTaskExec("UPDATE BCS_JOURNAL SET STATUS = 'N' WHERE TRAN_ID = :p_id", $sb);
        $jv['STATUS'] = 'N';
    }
    return $jv;
}

/** The GL view for entries from $from: the archived ones too when it starts before the current GL. */
function eppNaGlView(string $from): string
{
    static $first = null;
    $first ??= (string)(multiRec("SELECT TO_CHAR(MIN(TRAN_DATE), 'YYYY-MM-DD') AS D FROM BCS_GL_TRACE")[0]['D'] ?? '');
    return ($first !== '' && $from < $first) ? 'VW_GL_TRACE_ALL' : 'VW_GL_TRACE';
}

/**
 * The voucher party's balance on an account up to the voucher date (old getBalanceAc): the year's
 * opening (BCS_SUNDRY_BALANCE before its first period) + the GL from the year start. Dr is +, 3 decimals.
 */
function eppNaBalance(array $jv, string $acct, array $ctx): string
{
    $b = [
        ':p_year' => $ctx['year'], ':p_site' => $ctx['site'], ':p_type' => $jv['TF'], ':p_code' => $jv['CF'], ':p_acct' => $acct,
        ':p_from' => $ctx['yearStart'], ':p_to' => $jv['TRAN_DATE'],
    ];
    return (string)(multiRec(
        "SELECT TO_CHAR(
                  NVL((SELECT SUM(NVL(B.DR_AMT, 0)) - SUM(NVL(B.CR_AMT, 0)) FROM BCS_SUNDRY_BALANCE B
                        WHERE B.ACCT_PRD = :p_year AND B.SITE_CODE = :p_site AND B.SUNDRY_TYPE = :p_type AND B.SUNDRY_CODE = :p_code
                          AND B.ACCT_CODE = :p_acct AND B.PRD_CODE <> 'zzzzzz'
                          AND B.PRD_CODE < (SELECT MIN(P.CODE) FROM BCS_PERIOD P WHERE P.ACCT_PRD = :p_year)), 0)
                + NVL((SELECT SUM(NVL(G.DR_AMT, 0)) - SUM(NVL(G.CR_AMT, 0)) FROM " . eppNaGlView($ctx['yearStart']) . " G
                        WHERE G.SITE_CODE = :p_site AND G.SUNDRY_TYPE = :p_type AND G.SUNDRY_CODE = :p_code AND G.ACCT_CODE = :p_acct
                          AND G.TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')), 0),
                  'FM99999999999999999990.000', 'NLS_NUMERIC_CHARACTERS=''.,''') AS BAL
           FROM DUAL",
        $b
    )[0]['BAL'] ?? '0.000');
}

/** A voucher as the page shows it, with its lines; null when it isn't the site's. */
function eppNaView(string $tranId, array $ctx, string $access): ?array
{
    $jv = eppNaRow($tranId, $ctx['site']);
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
    $editable = $access === 'edit' && eppNaEditable($jv) && eppNaInYear($jv, $ctx);
    $status = (string)$jv['STATUS'];
    return [
        'id' => $jv['TRAN_ID'], 'date' => $jv['TRAN_DATE'], 'remarks' => trim((string)$jv['REMARKS']),
        'type' => (string)$jv['TF'], 'code' => (string)$jv['CF'], 'party' => eppNjPartyName((string)$jv['TF'], (string)$jv['CF']),
        'dr' => substr($dr, 0, -1), 'cr' => substr($cr, 0, -1), 'status' => $status ?: 'N',
        'statusText' => eppVchStatusText($status, (string)$jv['CONFIRMED']), 'confirmed' => $jv['CONFIRMED'] === 'Y',
        'hasDoc' => eppUploadAvailable((string)$jv['TRAN_DOC_URL']), 'docSaved' => trim((string)$jv['TRAN_DOC_URL']) !== '',
        'editable' => $editable,
        'canSend' => $editable && $status !== 'T' && $lines && eppObSub($dr, $cr) === '0.000' && $dr !== '0.000',
        'lines' => $lines,
    ];
}

/** The page's data: {context, access, vouchers, sundryTypes, accounts[, voucher]}. */
function eppNaPage(array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppNaView($tranId, $ctx, $access) : null;
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'vouchers' => eppNaList($ctx),
        'sundryTypes' => eppNjTypes(EPP_NA_TYPES),
        'accounts' => eppTsAccounts($view ? array_values(array_unique(array_column($view['lines'], 'acct'))) : []),
    ];
    if ($tranId !== '') {
        $out['voucher'] = $view;
    }
    return $out;
}
