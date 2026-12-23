<?php
/*
 * Voucher > Expense Voucher (old exp_voucher.php): a site's expense bill of a kind set up in
 * BCS_EXP_SETUP ("Expense Description", e.g. electricity charges). Its account lines
 * (BCS_EXP_TRAN_DET: the kind's accounts / cost centres of BCS_EXP_SETUP_DET, tax by
 * UTILITY_PROC.GET_TAX 'M-VOUC' on the kind's tax environments), its detail rows
 * (BCS_EXP_TRAN_COL: the kind's columns of BCS_EXP_SETUP_COL, e.g. units consumed) and
 * documents (BCS_EXP_TRAN_DOC).
 *
 *   STATUS N (New) while it is entered; "Create Voucher" makes a Miscellaneous Voucher of it
 *   (number from GET_TRANID 'MV', its lines from the account lines) and sends that for
 *   authorization (task "misc_voucher_det", as the Misc. Voucher screen does); the expense
 *   voucher keeps its number (TRAN_ID) and becomes A. Kinds of EXP_TYPE 'E-PAY' (party
 *   "Other") are only confirmed (A, no voucher); 'M-VOUC-ADJ' kinds make the voucher New so its
 *   advances can be adjusted on the Misc. Voucher screen before it is sent.
 *   Authorizing and posting that voucher are done in the old EPP.
 *
 * Changes to the old page:
 *   - a voucher that was made into a misc. voucher (A) can't be changed any more (the old page let
 *     its lines be changed after the misc. voucher was made); the date must be within the EPP year;
 *   - saving the header keeps the amounts (the old save set them to 0 until a line changed), the
 *     due date is the bill date + the credit term's days (the old one was the day it was saved),
 *     and the kind can't be changed while the voucher has lines or detail rows;
 *   - the misc. voucher gets the lines' tax (the old one had the tax in its total only) and their
 *     HSN no; zero lines are left out, as before;
 *   - a detail row keeps its number when changed (the old page moved it to the end), and is
 *     entered one at a time; required columns (COL_REQ M or Y) are checked;
 *   - cost centres offered for a line are the account's, limited to those set up for the kind and
 *     account (the old list took the kind's from any account); tax environments are the kind's for
 *     the account (the old list took the account's from any kind);
 *   - documents are stored on this server (uploads/epp/expense_voucher); old ones open from the old
 *     EPP; removing one marks it deleted (D), as before.
 */

require_once __DIR__ . "/miscCommon.php";

const EPP_EX_PROC = 'exp_voucher.php';
const EPP_EX_NAME = 'Expense Voucher';
const EPP_EX_STATUS = ['N' => 'New', 'A' => 'Voucher Created'];
const EPP_EX_COL_TYPES = ['N' => 'number', 'D' => 'date', 'C' => 'text'];

/** 'edit' when the screen is in the user's menu; stops otherwise (no task of its own). */
function eppExAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_EX_PROC, EPP_EX_NAME, null, $needEdit);
}

/** The kinds (BCS_EXP_SETUP): [{value, label, expType}]. */
function eppExSetups(): array
{
    return array_map(fn($r) => ['value' => $r['V'], 'label' => trim((string)$r['D']), 'expType' => trim((string)$r['T'])], multiRec(
        "SELECT TO_CHAR(ID) AS V, DESCR AS D, EXP_TYPE AS T FROM BCS_EXP_SETUP ORDER BY ID"
    ) ?: []);
}

/** A kind's EXP_TYPE ('' when none / unknown). */
function eppExSetupType(string $setupId): string
{
    foreach (eppExSetups() as $s) {
        if ($s['value'] === $setupId) {
            return strtoupper($s['expType']);
        }
    }
    return '';
}

/** The site's expense vouchers in the year for the picker: [{value, label}], newest first. */
function eppExList(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['ID'],
        'label' => $r['ID'] . ' - ' . $r['DT'] . ($r['BILL_NO'] !== null && trim((string)$r['BILL_NO']) !== '' ? ', ' . trim((string)$r['BILL_NO']) : '')
            . ' (' . trim((string)$r['PARTY']) . ')',
    ], multiRec(
        "SELECT TO_CHAR(T.ID) AS ID, TO_CHAR(T.TRAN_DATE, 'DD-MM-YYYY') AS DT, T.BILL_NO, " . eppVchPartySql('T') . " AS PARTY
           FROM BCS_EXP_TRAN T
           " . eppVchPartyJoins('T') . "
          WHERE T.SITE_CODE = :p_site
            AND T.TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY T.ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** An expense voucher of the site (raw columns), or null. */
function eppExRow(string $id, string $site): ?array
{
    if (!preg_match('/^\d{1,12}$/', $id)) {
        return null;
    }
    return multiRec(
        "SELECT TO_CHAR(T.ID) AS ID, TRIM(T.TRAN_ID) AS TRAN_ID, TO_CHAR(T.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TO_CHAR(T.SETUP_ID) AS SETUP_ID,
                TRIM(T.SUNDRY_TYPE) AS TYPE, TRIM(T.SUNDRY_CODE) AS CODE, " . eppVchPartySql('T') . " AS PARTY, T.BILL_NO,
                TO_CHAR(T.BILL_DATE, 'YYYY-MM-DD') AS BILL_DATE, TRIM(T.ACCT_CODE_AP) AS ACCT, TRIM(T.CCTR_CODE_AP) AS CCTR,
                TRIM(T.CR_TERM) AS CR_TERM, TO_CHAR(T.DUE_DATE, 'YYYY-MM-DD') AS DUE_DATE, T.REMARKS, NVL(TRIM(T.STATUS), 'N') AS STATUS,
                " . eppObAmtSql('T.AMOUNT') . " AS AMT, " . eppObAmtSql('T.TAX_AMT') . " AS TAX, " . eppObAmtSql('T.TOT_AMT') . " AS NET
           FROM BCS_EXP_TRAN T
           " . eppVchPartyJoins('T') . "
          WHERE T.ID = TO_NUMBER(:p_id) AND T.SITE_CODE = :p_site",
        [':p_id' => $id, ':p_site' => $site]
    )[0] ?? null;
}

/** Whether a voucher (eppExRow) may still be changed: New, dated in the EPP year. */
function eppExEditable(array $ex, array $ctx): bool
{
    return $ex['STATUS'] === 'N' && $ex['TRAN_DATE'] >= $ctx['yearStart'] && $ex['TRAN_DATE'] <= $ctx['yearEnd'];
}

/** Stops unless the voucher may be changed (404 / 409 with the reason). */
function eppExMustEdit(?array $ex, array $ctx): array
{
    if (!$ex) {
        apiResponse(false, "This expense voucher isn't there any more. Please reload the page.", null, 404);
    }
    if ($ex['STATUS'] !== 'N') {
        $made = $ex['TRAN_ID'] !== '' ? " (misc. voucher {$ex['TRAN_ID']})" : '';
        apiResponse(false, "Expense voucher {$ex['ID']} was already made into a voucher{$made} and can't be changed.", null, 409);
    }
    if (!eppExEditable($ex, $ctx)) {
        apiResponse(false, "Expense voucher {$ex['ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $ex;
}

/** Locks the voucher's row while it is New (else rolls back, 409): call before changing its lines / rows. */
function eppExLock(array $ex): void
{
    $b = [':p_id' => $ex['ID']];
    if (eppTaskExec("UPDATE BCS_EXP_TRAN SET STATUS = 'N' WHERE ID = TO_NUMBER(:p_id) AND NVL(STATUS, 'N') = 'N'", $b) !== 1) {
        eppTsRollback();
        apiResponse(false, "Expense voucher {$ex['ID']} was just made into a voucher by someone else. Please reload the page.", null, 409);
    }
}

/** Sets the voucher's amount / tax / net from its account lines (old updateTotal). */
function eppExTotals(string $id, string $empCode): void
{
    $b = [':p_id' => $id, ':p_by' => eppAcBy($empCode)];
    eppTaskExec(
        "UPDATE BCS_EXP_TRAN T
            SET (AMOUNT, TAX_AMT, TOT_AMT) = (SELECT NVL(SUM(D.AMOUNT), 0), NVL(SUM(D.TAX_AMT), 0), NVL(SUM(D.TOT_AMT), 0)
                                               FROM BCS_EXP_TRAN_DET D WHERE D.EXP_TRAN_ID = T.ID),
                CHG_ON = SYSDATE, CHG_BY = :p_by
          WHERE T.ID = TO_NUMBER(:p_id)",
        $b
    );
}

/** The kind's set-up rows (BCS_EXP_SETUP_DET): [{acct, cctr, envs[]}]. */
function eppExSetupRows(string $setupId): array
{
    return array_map(fn($r) => [
        'acct' => trim((string)$r['A']), 'cctr' => trim((string)$r['C']),
        'envs' => array_values(array_filter(array_map('trim', explode(',', (string)$r['E'])), 'strlen')),
    ], preg_match('/^\d{1,12}$/', $setupId) ? (multiRec(
        "SELECT TRIM(ACCT_CODE) AS A, TRIM(CCTR_CODE) AS C, TAX_ENV_LIST AS E FROM BCS_EXP_SETUP_DET WHERE SETUP_ID = TO_NUMBER(:p_id)",
        [':p_id' => $setupId]
    ) ?: []) : []);
}

/** The kind's line accounts (active), with $keep: [{value, label}]. */
function eppExLineAccounts(string $setupId, array $keep = []): array
{
    $codes = array_values(array_unique(array_filter(array_column(eppExSetupRows($setupId), 'acct'), 'strlen')));
    $all = eppTsActiveOrKept("SELECT TRIM(ACCT_CODE) AS V, DESCR AS D, STATUS FROM BCS_ACCOUNTS", "STATUS = 'A'", "TRIM(ACCT_CODE)", $keep);
    return array_values(array_filter($all, fn($o) => in_array($o['value'], $codes, true) || in_array($o['value'], $keep, true)));
}

/**
 * What a line of the kind offers for an account: {cctrs (the account's, limited to those set up
 * for the kind and account unless one of its rows has none), analyses, taxEnvs (the kind's for
 * the account)}; $keep*: a saved line's own values.
 */
function eppExLineOptions(string $setupId, string $acct, array $keepCctr = [], array $keepAnal = [], array $keepEnv = []): array
{
    $rows = array_values(array_filter(eppExSetupRows($setupId), fn($r) => $r['acct'] === $acct));
    $cctrs = eppObAcctCctrs($acct, $keepCctr);
    $set = array_column($rows, 'cctr');
    if ($rows && !in_array('', $set, true)) {
        $cctrs = array_values(array_filter($cctrs, fn($o) => in_array($o['value'], $set, true) || in_array($o['value'], $keepCctr, true)));
    }
    $envCodes = array_values(array_unique(array_merge(...array_map(fn($r) => $r['envs'], $rows ?: [['envs' => []]]))));
    $envs = $envCodes || $keepEnv ? array_values(array_filter(
        eppTsActiveOrKept("SELECT TRIM(TAX_ENV) AS V, DESCR AS D, STATUS FROM BCS_TAX_ENVIRONMENTS", "STATUS = 'A'", "TRIM(TAX_ENV)", $keepEnv),
        fn($o) => in_array($o['value'], $envCodes, true) || in_array($o['value'], $keepEnv, true)
    )) : [];
    return ['cctrs' => $cctrs, 'analyses' => eppVchAnalyses($acct, $keepAnal), 'taxEnvs' => $envs];
}

/** The kind's detail columns (BCS_EXP_SETUP_COL): [{id, seq, label, type (number|date|text), len, required}]. */
function eppExColumns(string $setupId): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'seq' => (int)$r['SEQ'], 'label' => trim((string)$r['LBL']),
        'type' => EPP_EX_COL_TYPES[strtoupper(trim((string)$r['T']))] ?? 'text',
        'len' => max(1, min(1000, (int)$r['LN'] ?: 100)), 'required' => in_array(strtoupper(trim((string)$r['REQ'])), ['M', 'Y'], true),
    ], preg_match('/^\d{1,12}$/', $setupId) ? (multiRec(
        "SELECT TO_CHAR(ID) AS ID, COL_SEQ AS SEQ, COL_LBL AS LBL, COL_TYPE AS T, COL_LN AS LN, COL_REQ AS REQ
           FROM BCS_EXP_SETUP_COL WHERE SETUP_ID = TO_NUMBER(:p_id) ORDER BY COL_SEQ, ID",
        [':p_id' => $setupId]
    ) ?: []) : []);
}

/** The voucher's account lines as the page shows them. */
function eppExLines(string $id): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'acct' => $r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']), 'cctr' => (string)$r['CCTR'],
        'cctrName' => trim((string)$r['CCTR_NAME']), 'anal' => (string)$r['ANAL'], 'analName' => trim((string)$r['ANAL_NAME']),
        'env' => (string)$r['ENV'], 'envName' => trim((string)$r['ENV_NAME']), 'hsn' => trim((string)$r['HSN']),
        'remarks' => trim((string)$r['REMARKS']), 'amount' => $r['AMT'], 'tax' => $r['TAX'], 'net' => $r['NET'],
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, TRIM(D.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(D.CCTR_CODE) AS CCTR, C.DESCR AS CCTR_NAME,
                TRIM(D.ANAL_CODE) AS ANAL, AN.DESCR AS ANAL_NAME, TRIM(D.TAX_ENV) AS ENV, E.DESCR AS ENV_NAME, D.HSN_NO AS HSN, D.REMARKS,
                " . eppObAmtSql('D.AMOUNT') . " AS AMT, " . eppObAmtSql('D.TAX_AMT') . " AS TAX, " . eppObAmtSql('D.TOT_AMT') . " AS NET
           FROM BCS_EXP_TRAN_DET D
           LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = D.ACCT_CODE
           LEFT JOIN BCS_COSTCTR C ON C.CCTR_CODE = D.CCTR_CODE
           LEFT JOIN BCS_ANALYSIS AN ON AN.ANAL_CODE = D.ANAL_CODE
           LEFT JOIN BCS_TAX_ENVIRONMENTS E ON E.TAX_ENV = D.TAX_ENV
          WHERE D.EXP_TRAN_ID = TO_NUMBER(:p_id)
          ORDER BY TRIM(D.ACCT_CODE), D.ID",
        [':p_id' => $id]
    ) ?: []);
}

/**
 * The voucher's detail rows: {columns (the kind's, and any other a saved row has), rows: [{line,
 * values: {seq: text}}]}.
 */
function eppExDetails(string $id, string $setupId): array
{
    $cols = eppExColumns($setupId);
    $seqs = array_column($cols, 'seq');
    $rows = [];
    foreach (multiRec(
        "SELECT LINE_NO AS L, COL_SEQ AS S, COL_LBL AS LBL, DESCR AS D FROM BCS_EXP_TRAN_COL
          WHERE EXP_TRAN_ID = TO_NUMBER(:p_id) ORDER BY LINE_NO, COL_SEQ",
        [':p_id' => $id]
    ) ?: [] as $r) {
        $line = (int)$r['L'];
        $seq = (int)$r['S'];
        $rows[$line] = $rows[$line] ?? ['line' => (string)$line, 'values' => []];
        $rows[$line]['values'][(string)$seq] = trim((string)$r['D']);
        if (!in_array($seq, $seqs, true)) { // a column no longer set up for the kind: shown, not asked
            $cols[] = ['id' => '', 'seq' => $seq, 'label' => trim((string)$r['LBL']), 'type' => 'text', 'len' => 1000, 'required' => false, 'old' => true];
            $seqs[] = $seq;
        }
    }
    usort($cols, fn($a, $b) => $a['seq'] <=> $b['seq']);
    return ['columns' => $cols, 'rows' => array_values($rows)];
}

/** The voucher's documents: [{id, name, deleted, available}]. */
function eppExDocs(string $id): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'name' => basename((string)($r['LBL'] ?: $r['DOC_PATH'])), 'deleted' => trim((string)$r['STATUS']) === 'D',
        'available' => trim((string)$r['STATUS']) !== 'D' && eppUploadAvailable((string)$r['DOC_PATH']),
    ], multiRec(
        "SELECT TO_CHAR(ID) AS ID, NVL(DOC_LBL, DOC_PATH) AS LBL, DOC_PATH, STATUS FROM BCS_EXP_TRAN_DOC
          WHERE EXP_TRAN_ID = TO_NUMBER(:p_id) ORDER BY ID",
        [':p_id' => $id]
    ) ?: []);
}

/** The misc. voucher made of it: {id, statusText} or null. */
function eppExMiscVoucher(string $tranId): ?array
{
    if ($tranId === '') {
        return null;
    }
    $r = multiRec("SELECT NVL(TRIM(CONFIRMED), 'N') AS C FROM BCS_MISC_VOUCHER WHERE TRAN_ID = :p_id", [':p_id' => $tranId])[0] ?? null;
    return ['id' => $tranId, 'statusText' => $r ? eppMvStatusText($r['C']) : 'Not found'];
}

/** A voucher as the page shows it; null when it isn't the site's. */
function eppExView(string $id, array $ctx, string $access): ?array
{
    $ex = eppExRow($id, $ctx['site']);
    if (!$ex) {
        return null;
    }
    $editable = $access === 'edit' && eppExEditable($ex, $ctx);
    $lines = eppExLines($ex['ID']);
    $details = eppExDetails($ex['ID'], $ex['SETUP_ID']);
    $expType = eppExSetupType($ex['SETUP_ID']);
    $ePay = $expType === 'E-PAY';
    return [
        'id' => $ex['ID'], 'date' => $ex['TRAN_DATE'], 'setup' => $ex['SETUP_ID'], 'expType' => $expType, 'type' => $ex['TYPE'],
        'code' => $ex['CODE'], 'party' => trim((string)$ex['PARTY']), 'billNo' => trim((string)$ex['BILL_NO']),
        'billDate' => (string)$ex['BILL_DATE'], 'acct' => $ex['ACCT'], 'cctr' => $ex['CCTR'], 'crTerm' => (string)$ex['CR_TERM'],
        'dueDate' => (string)$ex['DUE_DATE'], 'remarks' => trim((string)$ex['REMARKS']), 'amount' => $ex['AMT'], 'tax' => $ex['TAX'],
        'net' => $ex['NET'], 'status' => $ex['STATUS'], 'statusText' => EPP_EX_STATUS[$ex['STATUS']] ?? $ex['STATUS'],
        'misc' => eppExMiscVoucher((string)$ex['TRAN_ID']), 'editable' => $editable,
        'docsEditable' => $access === 'edit' && $ex['TRAN_DATE'] >= $ctx['yearStart'] && $ex['TRAN_DATE'] <= $ctx['yearEnd'],
        'canCreate' => $editable && !$ePay && $lines && (float)$ex['NET'] != 0.0,
        'canConfirm' => $editable && $ePay && $details['rows'],
        'lines' => $lines, 'columns' => $details['columns'], 'rows' => $details['rows'], 'docs' => eppExDocs($ex['ID']),
    ];
}

/** The page's data: {context, access, vouchers, setups, sundryTypes, creditTerms[, voucher, accounts, parties, lineAccounts]}. */
function eppExPage(array $ctx, string $access, string $id = ''): array
{
    $view = $id !== '' ? eppExView($id, $ctx, $access) : null;
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'vouchers' => eppExList($ctx), 'setups' => eppExSetups(),
        'sundryTypes' => eppObSundryTypes(), 'creditTerms' => eppMvCreditTerms(array_filter([$view['crTerm'] ?? ''])),
    ];
    if ($id !== '') {
        $out['voucher'] = $view;
        if ($view) {
            $out['accounts'] = eppMvHeaderAccounts('AV', $view['type'], [$view['acct']]);
            $out['parties'] = eppMvKeepParty(eppObParties($ctx['site'], $view['type']), $view['code'], $view['party']);
            $out['lineAccounts'] = eppExLineAccounts($view['setup'], array_column($view['lines'], 'acct'));
        }
    }
    return $out;
}
