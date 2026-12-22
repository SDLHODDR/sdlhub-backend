<?php
/*
 * Voucher > Fund Transfer (old fund_transfer.php): money moved from one of the site's banks to
 * another bank (BCS_FUND_TRANSFER, TRAN_TYPE 'F'), maybe at another site, with optional bank
 * charges (debited to the "A/c Bank Charges" account) and analysis.
 *
 *   New transfer: number from UTILITY_PROC.GET_TRANID(site, year, 'FT'), STATUS N. The From / To
 *   account and cost centre are the banks' own (BCS_BANK ACCT_CODE_BAL / CCTR_CODE_BAL); the net
 *   amount is amount + bank charges. A transfer between two sites needs their fund transfer
 *   setup (BCS_FUND_TRANSFER_CTRL), as before.
 *   Send for Authorization: raises "fund_tran" (no approver named, as before), STATUS T.
 *   Authorizing (STATUS C) and the posting (bcs_gentran F-XFR, bank transaction log) are done in
 *   the old EPP.
 *
 * Changes to the old page:
 *   - an authorized transfer can't be changed (the old page saved it again as New); one
 *     awaiting authorization goes back to New when changed, and its task is closed;
 *   - the date must be within the EPP year; the From / To accounts are always the banks' own;
 *   - bank charges can't be negative, and need their account and cost centre (as the old form).
 */

require_once __DIR__ . "/voucherCommon.php";

const EPP_FT_PROC = 'fund_transfer.php';
const EPP_FT_NAME = 'Fund Transfer';
const EPP_FT_TASK = 'fund_tran';
const EPP_FT_STATUS = ['N' => 'New', 'T' => 'Awaiting Authorization', 'C' => 'Authorized'];

/** The user's access to Fund Transfer ('view' | 'edit'); stops without it. */
function eppFtAccess(string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, EPP_FT_PROC, EPP_FT_NAME, EPP_FT_TASK, $needEdit);
}

/** The site's transfers of the year for the picker: [{value, label}], newest first. */
function eppFtList(array $ctx): array
{
    return array_map(fn($r) => [
        'value' => $r['TRAN_ID'],
        'label' => "{$r['TRAN_ID']} - {$r['DT']}, {$r['BF']} to {$r['BT']}" . ($r['SF'] !== $r['ST'] ? " ({$r['ST']})" : ''),
    ], multiRec(
        "SELECT TRIM(TRAN_ID) AS TRAN_ID, TO_CHAR(TRAN_DATE, 'DD-MM-YYYY') AS DT, TRIM(BANK_CODE_FROM) AS BF, TRIM(BANK_CODE_TO) AS BT,
                TRIM(SITE_CODE_FROM) AS SF, TRIM(SITE_CODE_TO) AS ST
           FROM BCS_FUND_TRANSFER
          WHERE SITE_CODE_FROM = :p_site AND TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
          ORDER BY TRAN_ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd']]
    ) ?: []);
}

/** A transfer of the site (any year), or null. */
function eppFtRow(string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    $r = multiRec(
        "SELECT TRIM(F.TRAN_ID) AS TRAN_ID, TO_CHAR(F.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, TRIM(F.XFR_MODE) AS XFR_MODE,
                TRIM(F.BANK_CODE_FROM) AS BANK_FROM, TRIM(F.SITE_CODE_FROM) AS SITE_FROM, TRIM(F.ACCT_CODE_FROM) AS ACCT_FROM,
                TRIM(F.CCTR_CODE_FROM) AS CCTR_FROM, TRIM(F.BANK_CODE_TO) AS BANK_TO, TRIM(F.SITE_CODE_TO) AS SITE_TO,
                TRIM(F.ACCT_CODE_TO) AS ACCT_TO, TRIM(F.CCTR_CODE_TO) AS CCTR_TO, F.REF_NO, TO_CHAR(F.REF_DATE, 'YYYY-MM-DD') AS REF_DATE,
                " . eppObAmtSql('F.AMOUNT') . " AS AMOUNT, " . eppObAmtSql('F.BANK_CHARGES') . " AS BANK_CHARGES,
                " . eppObAmtSql('NVL(F.NET_AMT, NVL(F.AMOUNT, 0) + NVL(F.BANK_CHARGES, 0))') . " AS NET_AMT,
                TRIM(F.ACCT_CODE_BC) AS ACCT_BC, TRIM(F.CCTR_CODE_BC) AS CCTR_BC, TRIM(F.ANAL_CODE) AS ANAL, F.REMARKS,
                NVL(TRIM(F.STATUS), 'N') AS STATUS
           FROM BCS_FUND_TRANSFER F
          WHERE F.TRAN_ID = :p_id AND F.SITE_CODE_FROM = :p_site",
        [':p_id' => $tranId, ':p_site' => $site]
    )[0] ?? null;
    return $r ?: null;
}

/** Whether a transfer can be changed: New / awaiting authorization, dated in the EPP year. */
function eppFtEditable(array $ft, array $ctx): bool
{
    return in_array($ft['STATUS'], ['N', 'T'], true) && $ft['TRAN_DATE'] >= $ctx['yearStart'] && $ft['TRAN_DATE'] <= $ctx['yearEnd'];
}

/** Stops unless the transfer may be changed (409 with the reason). */
function eppFtMustEdit(?array $ft, array $ctx): array
{
    if (!$ft) {
        apiResponse(false, "This transfer isn't there any more. Please reload the page.", null, 404);
    }
    if (!in_array($ft['STATUS'], ['N', 'T'], true)) {
        $s = strtolower(EPP_FT_STATUS[$ft['STATUS']] ?? $ft['STATUS']);
        apiResponse(false, "Transfer {$ft['TRAN_ID']} is {$s} and can't be changed.", null, 409);
    }
    if (!eppFtEditable($ft, $ctx)) {
        apiResponse(false, "Transfer {$ft['TRAN_ID']} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $ft;
}

/** Transfer modes (BCS_PAYMENT_MODE): [{value, label}]. */
function eppFtModes(): array
{
    return array_map(
        fn($r) => ['value' => $r['V'], 'label' => trim((string)$r['D']) ?: $r['V']],
        multiRec("SELECT TRIM(PAYMOD_CODE) AS V, PAYMOD_DESC AS D FROM BCS_PAYMENT_MODE ORDER BY 2") ?: []
    );
}

/** "Bank From": the active banks of the site, with $keep. */
function eppFtBanksFrom(string $site, array $keep = []): array
{
    return eppTsActiveOrKept(
        "SELECT TRIM(B.BANK_CODE) AS V, B.BANK_NAME AS D, B.STATUS FROM BCS_BANK B",
        "B.STATUS = 'A' AND EXISTS (SELECT 1 FROM BCS_BANK_SITES S WHERE S.BANK_CODE = B.BANK_CODE AND S.SITE_CODE = '"
            . str_replace("'", "''", $site) . "')",
        "TRIM(B.BANK_CODE)",
        $keep
    );
}

/** "Bank To": the active banks of the financial entity, with $keep. */
function eppFtBanksTo(string $fin, array $keep = []): array
{
    return eppTsActiveOrKept(
        "SELECT TRIM(B.BANK_CODE) AS V, B.BANK_NAME AS D, B.STATUS FROM BCS_BANK B",
        "B.STATUS = 'A' AND B.FIN_ENTITY = '" . str_replace("'", "''", $fin) . "'",
        "TRIM(B.BANK_CODE)",
        $keep
    );
}

/**
 * A bank's details for the form: {sites: [{value, label}], acct, acctName, cctr, cctrName (its
 * balance account), acctBc, cctrBc (its bank charges account)}; null when there's no such bank.
 */
function eppFtBank(string $bank): ?array
{
    if ($bank === '') {
        return null;
    }
    $b = multiRec(
        "SELECT TRIM(B.ACCT_CODE_BAL) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(B.CCTR_CODE_BAL) AS CCTR, C.DESCR AS CCTR_NAME,
                TRIM(B.ACCT_CODE_BC) AS ACCT_BC, TRIM(B.CCTR_CODE_BC) AS CCTR_BC
           FROM BCS_BANK B
           LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = B.ACCT_CODE_BAL
           LEFT JOIN BCS_COSTCTR C ON C.CCTR_CODE = B.CCTR_CODE_BAL
          WHERE B.BANK_CODE = :p_bank",
        [':p_bank' => $bank]
    )[0] ?? null;
    if (!$b) {
        return null;
    }
    $sites = array_map(
        fn($r) => ['value' => $r['V'], 'label' => $r['V']],
        multiRec("SELECT DISTINCT TRIM(SITE_CODE) AS V FROM BCS_BANK_SITES WHERE BANK_CODE = :p_bank ORDER BY 1", [':p_bank' => $bank]) ?: []
    );
    return [
        'sites' => $sites, 'acct' => (string)$b['ACCT'], 'acctName' => trim((string)$b['ACCT_NAME']), 'cctr' => (string)$b['CCTR'],
        'cctrName' => trim((string)$b['CCTR_NAME']), 'acctBc' => (string)$b['ACCT_BC'], 'cctrBc' => (string)$b['CCTR_BC'],
    ];
}

/** Whether the fund transfer setup has the two sites (needed for a transfer between sites). */
function eppFtCtrlExists(string $siteFrom, string $siteTo): bool
{
    return (bool)multiRec(
        "SELECT 1 AS OK FROM BCS_FUND_TRANSFER_CTRL WHERE SITE_CODE_FROM = :p_from AND SITE_CODE_TO = :p_to AND ROWNUM = 1",
        [':p_from' => $siteFrom, ':p_to' => $siteTo]
    );
}

/** Active analysis codes (any account, as the old page), with $keep. */
function eppFtAnalyses(array $keep = []): array
{
    return eppTsActiveOrKept("SELECT TRIM(ANAL_CODE) AS V, DESCR AS D, STATUS FROM BCS_ANALYSIS", "STATUS = 'A'", "TRIM(ANAL_CODE)", $keep);
}

/** A transfer as the page shows it; null when it isn't the site's. */
function eppFtView(string $tranId, array $ctx, string $access): ?array
{
    $ft = eppFtRow($tranId, $ctx['site']);
    if (!$ft) {
        return null;
    }
    $from = eppFtBank($ft['BANK_FROM']);
    $to = eppFtBank($ft['BANK_TO']);
    $editable = $access === 'edit' && eppFtEditable($ft, $ctx);
    return [
        'id' => $ft['TRAN_ID'], 'date' => $ft['TRAN_DATE'], 'mode' => (string)$ft['XFR_MODE'],
        'bankFrom' => $ft['BANK_FROM'], 'siteFrom' => (string)$ft['SITE_FROM'], 'bankTo' => $ft['BANK_TO'], 'siteTo' => (string)$ft['SITE_TO'],
        'acctFrom' => (string)$ft['ACCT_FROM'], 'cctrFrom' => (string)$ft['CCTR_FROM'], 'acctTo' => (string)$ft['ACCT_TO'],
        'cctrTo' => (string)$ft['CCTR_TO'], 'sitesFrom' => $from['sites'] ?? [], 'sitesTo' => $to['sites'] ?? [],
        'refNo' => trim((string)$ft['REF_NO']), 'refDate' => (string)$ft['REF_DATE'], 'amount' => $ft['AMOUNT'],
        'bankCharges' => $ft['BANK_CHARGES'], 'net' => $ft['NET_AMT'], 'acctBc' => (string)$ft['ACCT_BC'], 'cctrBc' => (string)$ft['CCTR_BC'],
        'anal' => (string)$ft['ANAL'], 'remarks' => trim((string)$ft['REMARKS']), 'status' => $ft['STATUS'],
        'statusText' => EPP_FT_STATUS[$ft['STATUS']] ?? $ft['STATUS'], 'confirmed' => $ft['STATUS'] === 'C', 'editable' => $editable,
        'canSend' => $editable && $ft['STATUS'] === 'N',
    ];
}

/**
 * The page's data: {context, access, transfers, modes, banksFrom, banksTo, bcAccounts,
 * analyses[, transfer]}. Account / cost centre names for the From / To accounts come in
 * `names` ({code: "CODE - NAME"}).
 */
function eppFtPage(array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppFtView($tranId, $ctx, $access) : null;
    $accts = array_filter([$view['acctFrom'] ?? '', $view['acctTo'] ?? '', $view['acctBc'] ?? '']);
    $out = [
        'context' => eppVchContextOut($ctx), 'access' => $access, 'transfers' => eppFtList($ctx), 'modes' => eppFtModes(),
        'banksFrom' => eppFtBanksFrom($ctx['site'], array_filter([$view['bankFrom'] ?? ''])),
        'banksTo' => eppFtBanksTo($ctx['fin'], array_filter([$view['bankTo'] ?? ''])),
        'bcAccounts' => eppTsAccounts(array_filter([$view['acctBc'] ?? ''])),
        'analyses' => eppFtAnalyses(array_filter([$view['anal'] ?? ''])),
    ];
    if ($tranId !== '') {
        $out['transfer'] = $view;
        if ($view) {
            $names = [];
            foreach (eppTsActiveOrKept("SELECT TRIM(ACCT_CODE) AS V, DESCR AS D, STATUS FROM BCS_ACCOUNTS", "1 = 0", "TRIM(ACCT_CODE)", $accts) as $o) {
                $names['acct'][$o['value']] = $o['label'];
            }
            $cctrs = array_filter([$view['cctrFrom'], $view['cctrTo'], $view['cctrBc']]);
            foreach (eppTsActiveOrKept("SELECT TRIM(CCTR_CODE) AS V, DESCR AS D, STATUS FROM BCS_COSTCTR", "1 = 0", "TRIM(CCTR_CODE)", $cctrs) as $o) {
                $names['cctr'][$o['value']] = $o['label'];
            }
            $out['names'] = $names;
            $out['bcCctrs'] = $view['acctBc'] !== '' ? eppObAcctCctrs($view['acctBc'], array_filter([$view['cctrBc']])) : [];
        }
    }
    return $out;
}
