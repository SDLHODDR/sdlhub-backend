<?php
/*
 * EPP > Accounts > Payment > Misc Debit Note (old misc_dr_supplier.php) and Misc Credit Note -
 * Supplier (old misc_cr_supplier.php), both saved by old misc_drcr_sv.php / misc_drcr_details.php.
 * A note to a supplier (credit: suppliers only; debit: suppliers or transporters) in
 * BCS_MISC_DRCR_RCP (DRCR_FLAG D / C, TRAN_TYPE 'M'), lines in BCS_MISC_DRCR_RCPDET, the document
 * in BCS_TRAN_DOC (TRAN_SER 'MDRCRD' / 'MDRCRC').
 *
 *   New note: number UTILITY_PROC.GET_TRANID(site, year, 'MD' / 'MC'), CONFIRMED N, amount 0;
 *   the note's amount is the sum of its lines (old updateAmount).
 *   The header has the party's own account / cost centre (filled in from the party, may be
 *   changed); each line an account of the sundry type Others, cost centre, optional analysis.
 *   Send for Authorization: raises "misc_dr_note_pay" / "misc_cr_note_pay" for the first approver
 *   BCS_AUTH_CONTROL names (series, site, amount), CONFIRMED T. Authorizing (and the posting) is
 *   done in the old EPP.
 *
 * Changes to the old pages:
 *   - an authorized note can't be changed (the old pages still let Save and the lines change
 *     it); one awaiting authorization goes back to New when changed, and its task is closed;
 *   - notes made elsewhere (travel bills etc., TRAN_TYPE not 'M') show read-only;
 *   - the date must be within the EPP year (and EFF_DATE follows it on a change, as on a new
 *     note); a line's amount can't be zero; Send for Authorization needs an amount above zero;
 *   - documents are kept on this server (uploads/epp/misc_note); old EPP documents open only
 *     when EPP_OLD_ROOT / EPP_OLD_URL is set;
 *   - the note print stays in the old EPP.
 */

require_once __DIR__ . "/paymentCommon.php";

const EPP_MN_KINDS = [
    'D' => [
        'proc' => 'misc_dr_supplier.php', 'title' => 'Misc Debit Note', 'task' => 'misc_dr_note_pay', 'ser' => 'MDRCRD',
        'num' => 'MD', 'types' => ['S', 'T'], 'noun' => 'debit note',
    ],
    'C' => [
        'proc' => 'misc_cr_supplier.php', 'title' => 'Misc Credit Note - Supplier', 'task' => 'misc_cr_note_pay', 'ser' => 'MDRCRC',
        'num' => 'MC', 'types' => ['S'], 'noun' => 'credit note',
    ],
];
const EPP_MN_STATUS = ['N' => 'New', 'T' => 'Awaiting Authorization', 'Y' => 'Authorized', 'X' => 'Rejected'];

/** The kind asked for ('D' / 'C'), or a 400. */
function eppMnKind($value): array
{
    $k = strtoupper(trim((string)$value));
    if (!isset(EPP_MN_KINDS[$k])) {
        apiResponse(false, "Please say which note: debit (D) or credit (C).", null, 400);
    }
    return EPP_MN_KINDS[$k] + ['flag' => $k];
}

function eppMnAccess(array $kind, string $empCode, bool $needEdit = false): string
{
    return eppItemAccess($empCode, $kind['proc'], $kind['title'], $kind['task'], $needEdit);
}

function eppMnTypesSql(array $kind): string
{
    return "'" . implode("', '", $kind['types']) . "'";
}

/** The site's notes of the kind and year for the picker (old search list): [{value, label}], newest first. */
function eppMnList(array $kind, array $ctx): array
{
    return array_map(fn($r) => ['value' => $r['TRAN_ID'], 'label' => "{$r['TRAN_ID']} - {$r['DT']} (" . trim((string)$r['PARTY']) . ")"], multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'DD-MM-YYYY') AS DT, " . eppVchPartySql('M') . " AS PARTY
           FROM BCS_MISC_DRCR_RCP M
           " . eppVchPartyJoins('M') . "
          WHERE M.SITE_CODE = :p_site AND M.TRAN_DATE BETWEEN TO_DATE(:p_from, 'YYYY-MM-DD') AND TO_DATE(:p_to, 'YYYY-MM-DD')
            AND M.DRCR_FLAG = :p_flag AND M.SUNDRY_TYPE IN (" . eppMnTypesSql($kind) . ")
          ORDER BY M.ID DESC",
        [':p_site' => $ctx['site'], ':p_from' => $ctx['yearStart'], ':p_to' => $ctx['yearEnd'], ':p_flag' => $kind['flag']]
    ) ?: []);
}

/** A note of the kind and site (raw columns, any year), or null. STATE: NVL(CONFIRMED, 'N'). */
function eppMnRow(array $kind, string $tranId, string $site): ?array
{
    if ($tranId === '') {
        return null;
    }
    return multiRec(
        "SELECT TRIM(M.TRAN_ID) AS TRAN_ID, TO_CHAR(M.TRAN_DATE, 'YYYY-MM-DD') AS TRAN_DATE, NVL(TRIM(M.TRAN_TYPE), '-') AS TRAN_TYPE,
                TRIM(M.SUNDRY_TYPE) AS TYPE, TRIM(M.SUNDRY_CODE) AS CODE, " . eppVchPartySql('M') . " AS PARTY, TRIM(M.DIVSN) AS DIVSN,
                TRIM(M.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(M.CCTR_CODE) AS CCTR, C.DESCR AS CCTR_NAME, M.REMARKS,
                " . eppObAmtSql('M.AMOUNT') . " AS AMT, NVL(TRIM(M.CONFIRMED), 'N') AS STATE, TO_CHAR(M.CONF_DATE, 'DD-MM-YYYY') AS CONF_DATE
           FROM BCS_MISC_DRCR_RCP M
           LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = M.ACCT_CODE
           LEFT JOIN BCS_COSTCTR C ON C.CCTR_CODE = M.CCTR_CODE
           " . eppVchPartyJoins('M') . "
          WHERE M.TRAN_ID = :p_id AND M.SITE_CODE = :p_site AND M.DRCR_FLAG = :p_flag AND M.SUNDRY_TYPE IN (" . eppMnTypesSql($kind) . ")",
        [':p_id' => $tranId, ':p_site' => $site, ':p_flag' => $kind['flag']]
    )[0] ?? null;
}

function eppMnStatusText(string $state): string
{
    return EPP_MN_STATUS[$state] ?? "Status {$state}";
}

function eppMnEditable(array $mn, array $ctx): bool
{
    return in_array($mn['STATE'], ['N', 'T'], true) && $mn['TRAN_TYPE'] === 'M'
        && $mn['TRAN_DATE'] >= $ctx['yearStart'] && $mn['TRAN_DATE'] <= $ctx['yearEnd'];
}

/** Stops unless the note may be changed (404 / 409 with the reason). */
function eppMnMustEdit(array $kind, ?array $mn, array $ctx): array
{
    if (!$mn) {
        apiResponse(false, "This {$kind['noun']} isn't there any more. Please reload the page.", null, 404);
    }
    $name = ucfirst($kind['noun']) . " {$mn['TRAN_ID']}";
    if (!in_array($mn['STATE'], ['N', 'T'], true)) {
        apiResponse(false, "{$name} is " . strtolower(eppMnStatusText($mn['STATE'])) . " and can't be changed.", null, 409);
    }
    if ($mn['TRAN_TYPE'] !== 'M') {
        apiResponse(false, "{$name} was made by another page and can't be changed here.", null, 409);
    }
    if (!eppMnEditable($mn, $ctx)) {
        apiResponse(false, "{$name} is dated in another year. Please choose that year to change it.", null, 409);
    }
    return $mn;
}

/**
 * After a change: sets the note's amount from its lines (old updateAmount) and takes it back to
 * New, only while it is New or awaiting authorization (else rolls back, 409). A note that was
 * awaiting authorization has its task closed. Doesn't commit.
 */
function eppMnChanged(array $kind, array $mn, string $empCode): void
{
    $b = [':p_id' => $mn['TRAN_ID'], ':p_by' => eppAcBy($empCode)];
    $done = eppTaskExec(
        "UPDATE BCS_MISC_DRCR_RCP P
            SET AMOUNT = (SELECT NVL(SUM(NVL(D.NET_AMT, D.AMOUNT)), 0) FROM BCS_MISC_DRCR_RCPDET D WHERE D.TRAN_ID = P.TRAN_ID),
                CONFIRMED = 'N', CHG_DATE = SYSDATE, CHG_USER = :p_by
          WHERE P.TRAN_ID = :p_id AND NVL(P.CONFIRMED, 'N') IN ('N', 'T')",
        $b
    );
    if ($done !== 1) {
        eppTsRollback();
        apiResponse(false, ucfirst($kind['noun']) . " {$mn['TRAN_ID']} was just authorized or changed by someone else. Please reload the page.", null, 409);
    }
    if ($mn['STATE'] === 'T') {
        eppTaskWithdraw($kind['task'], $mn['TRAN_ID'], 'Note changed after it was sent', $empCode);
    }
}

/** The parties of a sundry type the kind allows: suppliers of the site (credit notes: active ones, as the old page) or transporters. */
function eppMnParties(array $kind, string $type, array $ctx): array
{
    if (!in_array($type, $kind['types'], true)) {
        return [];
    }
    if ($type === 'S' && $kind['flag'] === 'C') {
        return array_map(fn($r) => ['value' => $r['V'], 'label' => "{$r['V']} - " . trim((string)$r['N'])], multiRec(
            "SELECT TRIM(P.SUPP_CODE) AS V, P.SUPP_NAME AS N FROM BCS_SUPPLIER P
               JOIN BCS_SITE_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE
              WHERE S.SITE_CODE = :p_site AND P.STATUS = 'A' AND NVL(P.BLACK_LIST, 'N') = 'N'
              ORDER BY P.SUPP_NAME",
            [':p_site' => $ctx['site']]
        ) ?: []);
    }
    return eppObParties($ctx['site'], $type);
}

/** The sundry types of the kind: [{value, label}] (BCS_SUNDRY_TYPE, active). */
function eppMnSundryTypes(array $kind): array
{
    return array_values(array_filter(eppObSundryTypes(), fn($o) => in_array($o['value'], $kind['types'], true)));
}

/** A party's own payable account / cost centre (old getSundryAcctCctr): {acct, cctr}. */
function eppMnPartyAcct(string $type, string $code, array $ctx): array
{
    $sql = [
        'S' => "SELECT TRIM(P.ACCT_CODE_AP) AS A, TRIM(P.CCTR_CODE_AP) AS C FROM BCS_SUPPLIER P
                  JOIN BCS_SITE_SUPPLIER S ON S.SUPP_CODE = P.SUPP_CODE WHERE TRIM(P.SUPP_CODE) = :p_code AND S.SITE_CODE = :p_site",
        'T' => "SELECT TRIM(ACCT_CODE_AP) AS A, TRIM(CCTR_CODE_AP) AS C FROM BCS_TRANSPORTER WHERE TRIM(TRAN_CODE) = :p_code AND :p_site IS NOT NULL",
    ][$type] ?? null;
    $r = $sql && $code !== '' ? (multiRec($sql, [':p_code' => $code, ':p_site' => $ctx['site']])[0] ?? []) : [];
    return ['acct' => (string)($r['A'] ?? ''), 'cctr' => (string)($r['C'] ?? '')];
}

/** The divisions (old list: the items' PHY_ATTRIB_4, and SDL), with $keep. */
function eppMnDivisions(array $keep = []): array
{
    $rows = array_column(multiRec(
        "SELECT D FROM (SELECT DISTINCT TRIM(PHY_ATTRIB_4) AS D FROM BCS_ITEM WHERE PHY_ATTRIB_4 IS NOT NULL UNION SELECT 'SDL' FROM DUAL) ORDER BY 1"
    ) ?: [], 'D');
    $out = array_map(fn($d) => ['value' => $d, 'label' => $d], array_values(array_filter($rows, 'strlen')));
    foreach ($keep as $k) {
        if ($k !== '' && !eppTsIn($k, $out)) {
            $out[] = ['value' => $k, 'label' => $k, 'kept' => true];
        }
    }
    return $out;
}

/** Line accounts: active accounts of the sundry type Others (as the old page), with $keep. */
function eppMnLineAccounts(array $keep = []): array
{
    return eppTsActiveOrKept("SELECT TRIM(ACCT_CODE) AS V, DESCR AS D, STATUS FROM BCS_ACCOUNTS", "STATUS = 'A' AND SUNDRY_TYPE = 'O'", "TRIM(ACCT_CODE)", $keep);
}

/** The note's lines as the page shows them. */
function eppMnLines(string $tranId): array
{
    return array_map(fn($r) => [
        'id' => $r['ID'], 'acct' => $r['ACCT'], 'acctName' => trim((string)$r['ACCT_NAME']), 'cctr' => (string)$r['CCTR'],
        'cctrName' => trim((string)$r['CCTR_NAME']), 'anal' => (string)$r['ANAL'], 'analName' => trim((string)$r['ANAL_NAME']),
        'amount' => $r['AMT'],
    ], multiRec(
        "SELECT TO_CHAR(D.ID) AS ID, TRIM(D.ACCT_CODE) AS ACCT, A.DESCR AS ACCT_NAME, TRIM(D.CCTR_CODE) AS CCTR, C.DESCR AS CCTR_NAME,
                TRIM(D.ANAL_CODE) AS ANAL, AN.DESCR AS ANAL_NAME, " . eppObAmtSql('NVL(D.NET_AMT, D.AMOUNT)') . " AS AMT
           FROM BCS_MISC_DRCR_RCPDET D
           LEFT JOIN BCS_ACCOUNTS A ON A.ACCT_CODE = D.ACCT_CODE
           LEFT JOIN BCS_COSTCTR C ON C.CCTR_CODE = D.CCTR_CODE
           LEFT JOIN BCS_ANALYSIS AN ON AN.ANAL_CODE = D.ANAL_CODE
          WHERE D.TRAN_ID = :p_id
          ORDER BY D.ID",
        [':p_id' => $tranId]
    ) ?: []);
}

/**
 * The note's documents: its own (BCS_TRAN_DOC of the series) first, then for a debit note the
 * travel bills' documents of its lines (old misc_dr_supplier.php, BCS_TRVL_BILLS_DOC):
 * [{name, path}] in this order (the index opens it).
 */
function eppMnDocs(array $kind, string $tranId): array
{
    $docs = array_map(fn($r) => ['name' => (string)$r['DOC_NAME'], 'path' => (string)$r['DOC_PATH']], multiRec(
        "SELECT DOC_NAME, DOC_PATH FROM BCS_TRAN_DOC WHERE TRAN_ID = :p_id AND TRAN_SER = :p_ser ORDER BY ID",
        [':p_id' => $tranId, ':p_ser' => $kind['ser']]
    ) ?: []);
    if ($kind['flag'] === 'D') {
        foreach (multiRec(
            "SELECT DOC_NAME, DOC_PATH FROM BCS_TRVL_BILLS_DOC
              WHERE TICKET_ID IN (SELECT B.TICKET_ID FROM BCS_TRVL_BILLS_DET B
                                   WHERE B.ID IN (SELECT CASE WHEN REGEXP_LIKE(TRIM(D.REF_NO), '^[0-9]+$') THEN TO_NUMBER(TRIM(D.REF_NO)) END
                                                    FROM BCS_MISC_DRCR_RCPDET D WHERE D.TRAN_ID = :p_id))
              ORDER BY ID",
            [':p_id' => $tranId]
        ) ?: [] as $r) {
            $docs[] = ['name' => (string)$r['DOC_NAME'], 'path' => (string)$r['DOC_PATH'], 'travel' => true];
        }
    }
    return $docs;
}

/** A note as the page shows it; null when it isn't the site's. */
function eppMnView(array $kind, string $tranId, array $ctx, string $access): ?array
{
    $mn = eppMnRow($kind, $tranId, $ctx['site']);
    if (!$mn) {
        return null;
    }
    $lines = eppMnLines($mn['TRAN_ID']);
    $editable = $access === 'edit' && eppMnEditable($mn, $ctx);
    $saved = eppMnDocs($kind, $mn['TRAN_ID']);
    $docs = array_map(fn($d, $i) => [
        'n' => $i, 'name' => basename($d['name']) ?: "Document " . ($i + 1), 'travel' => !empty($d['travel']), 'available' => eppUploadAvailable($d['path']),
    ], $saved, array_keys($saved));
    return [
        'id' => $mn['TRAN_ID'], 'date' => $mn['TRAN_DATE'], 'tranType' => $mn['TRAN_TYPE'], 'type' => $mn['TYPE'], 'code' => $mn['CODE'],
        'party' => trim((string)$mn['PARTY']), 'divsn' => (string)$mn['DIVSN'], 'acct' => (string)$mn['ACCT'],
        'acctName' => trim((string)$mn['ACCT_NAME']), 'cctr' => (string)$mn['CCTR'], 'cctrName' => trim((string)$mn['CCTR_NAME']),
        'remarks' => trim((string)$mn['REMARKS']), 'amount' => $mn['AMT'],
        'status' => $mn['STATE'], 'statusText' => eppMnStatusText($mn['STATE']), 'confirmed' => $mn['STATE'] === 'Y',
        'confDate' => (string)$mn['CONF_DATE'], 'otherPage' => $mn['TRAN_TYPE'] !== 'M', 'editable' => $editable,
        'canSend' => $editable && $mn['STATE'] === 'N' && $lines && (float)$mn['AMT'] > 0,
        'docs' => $docs, 'lines' => $lines,
    ];
}

/** The page's data: {kind, title, context, access, notes, sundryTypes, divisions, accounts, lineAccounts[, note, parties, cctrs]}. */
function eppMnPage(array $kind, array $ctx, string $access, string $tranId = ''): array
{
    $view = $tranId !== '' ? eppMnView($kind, $tranId, $ctx, $access) : null;
    $out = [
        'kind' => $kind['flag'], 'title' => $kind['title'], 'context' => eppVchContextOut($ctx), 'access' => $access,
        'notes' => eppMnList($kind, $ctx), 'sundryTypes' => eppMnSundryTypes($kind),
        'divisions' => eppMnDivisions(array_filter([$view['divsn'] ?? ''])), 'accounts' => eppTsAccounts(array_filter([$view['acct'] ?? ''])),
        'lineAccounts' => eppMnLineAccounts(array_column($view['lines'] ?? [], 'acct')),
    ];
    if ($tranId !== '') {
        $out['note'] = $view;
        if ($view) {
            $parties = eppMnParties($kind, $view['type'], $ctx);
            if ($view['code'] !== '' && !eppTsIn($view['code'], $parties)) {
                $parties[] = ['value' => $view['code'], 'label' => $view['party'] ?: $view['code'], 'kept' => true];
            }
            $out['parties'] = $parties;
        }
    }
    return $out;
}

/**
 * The approver of a note (old sendAuth): the first by sequence of the active rule of the series
 * for the site whose amount range holds the amount, or whom they hand over to
 * (BCS_AUTH_EMP_TRANSFER). '' when none (the task is then for anyone who may authorize it).
 */
function eppMnApprover(string $ser, string $site, string $amount): string
{
    $row = multiRec(
        "SELECT EMPCODE FROM (
            SELECT NVL((SELECT MAX(T.EMP_CODE_TO) FROM BCS_AUTH_EMP_TRANSFER T
                         WHERE T.TRAN_SER = C.TRAN_SER AND T.EMP_CODE_FROM = E.EMP_CODE
                           AND TRUNC(SYSDATE) BETWEEN TRUNC(T.EFFEC_FROM) AND TRUNC(T.EFFEC_TO)), E.EMP_CODE) AS EMPCODE
              FROM BCS_AUTH_CONTROL C JOIN BCS_AUTH_EMP E ON C.ID = E.AUTH_ID
             WHERE " . eppObN(':p_amt') . " BETWEEN C.MIN_AMT AND C.MAX_AMT AND C.SITE_CODE = :p_site
               AND C.TRAN_SER = :p_ser AND C.STATUS = 'A' AND E.STATUS = 'A'
             ORDER BY E.AUTH_SEQ)
          WHERE ROWNUM = 1",
        [':p_amt' => $amount, ':p_site' => $site, ':p_ser' => $ser]
    )[0] ?? null;
    return trim((string)($row['EMPCODE'] ?? ''));
}
